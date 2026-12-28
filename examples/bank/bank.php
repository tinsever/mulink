<?php

declare(strict_types=1);

namespace Beispielbank;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Eine kleine Bank mit eigenem Kontobuch, die sich über die Anwendungsschnittstelle anschließt (spec/10-anwendungen.md).
 *
 * Drei Regeln tragen alles andere:
 *
 * 1. Gebucht wird nur, was als Eintrag im Vorgang steht. Buchung und Lesestand (`case` und `seq`) stehen in derselben Transaktion.
 * 2. Was die Bank selbst will, schreibt sie zuerst als Auftrag samt Vormerkung in ihre Datenbank. Erst danach geht er hinaus.
 * 3. Beträge sind ganze kleinste Einheiten, etwa Cent. Kommazahlen gibt es nirgends.
 *
 * Aufruf, etwa jede Minute per Cronjob: php bank.php lauf. Alle Befehle nennt php bank.php.
 */
final class Bank
{
    private const ARTEN = ['payment.transfer', 'payment.settlement', 'bank.account'];

    private const TAG = 86400;

    private bool $inArbeit = false;

    /**
     * @param array<string, mixed> $einstellungen
     * @param callable(string, string, string, array<string, string>): array{int, string} $netz Methode, Adresse, Körper, Kopfzeilen
     * @param callable(): int $uhr
     */
    public function __construct(private readonly PDO $db, private readonly array $einstellungen, private $netz, private $uhr)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA busy_timeout = 10000');
        // `art` ist kunde, verrechnung, reserve, tausch, ausgabe, ergebnis oder klaerung. Ein Plus heißt: Die Bank schuldet dieses Geld.
        $db->exec("CREATE TABLE IF NOT EXISTS konto (
            nummer TEXT PRIMARY KEY, art TEXT NOT NULL, inhaber TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', stand TEXT NOT NULL DEFAULT 'offen', vorgang TEXT NOT NULL DEFAULT ''
        )");
        // `schluessel` ist bei einem Vorgang `case:seq`. Deshalb bucht derselbe Eintrag nie zweimal.
        $db->exec('CREATE TABLE IF NOT EXISTS buchung (nr INTEGER PRIMARY KEY AUTOINCREMENT, schluessel TEXT NOT NULL UNIQUE, text TEXT NOT NULL, gegenseite TEXT NOT NULL, zeit INTEGER NOT NULL)');
        $db->exec("CREATE TABLE IF NOT EXISTS posten (
            buchung INTEGER NOT NULL REFERENCES buchung (nr), konto TEXT NOT NULL REFERENCES konto (nummer), waehrung TEXT NOT NULL, betrag INTEGER NOT NULL CHECK (typeof(betrag) = 'integer')
        )");
        $db->exec('CREATE INDEX IF NOT EXISTS posten_konto ON posten (konto, waehrung)');
        // Postausgang. `stand`: offen, gesendet (die Antwort fehlt noch), erledigt, verworfen.
        $db->exec("CREATE TABLE IF NOT EXISTS auftrag (
            nr INTEGER PRIMARY KEY AUTOINCREMENT, step TEXT NOT NULL UNIQUE, titel TEXT NOT NULL, vorgang TEXT NOT NULL, seq INTEGER NOT NULL, aktion TEXT NOT NULL, inhalt TEXT NOT NULL, stand TEXT NOT NULL DEFAULT 'offen', fehler TEXT NOT NULL DEFAULT ''
        )");
        // `abgang` mindert, was verfügbar ist. `zugang` ist ein Ausgleich, dem die Bank schon zugestimmt hat.
        $db->exec("CREATE TABLE IF NOT EXISTS vormerkung (
            auftrag TEXT NOT NULL REFERENCES auftrag (step), konto TEXT NOT NULL REFERENCES konto (nummer), waehrung TEXT NOT NULL, betrag INTEGER NOT NULL CHECK (typeof(betrag) = 'integer' AND betrag > 0), richtung TEXT NOT NULL DEFAULT 'abgang'
        )");
        $db->exec('CREATE TABLE IF NOT EXISTS vorgang (id TEXT PRIMARY KEY, art TEXT NOT NULL, seq INTEGER NOT NULL, stand TEXT NOT NULL, offen INTEGER NOT NULL, inhalt TEXT NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS hinweis (nr INTEGER PRIMARY KEY AUTOINCREMENT, schluessel TEXT NOT NULL UNIQUE, text TEXT NOT NULL, zeit INTEGER NOT NULL, erledigt INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE IF NOT EXISTS merker (name TEXT PRIMARY KEY, wert TEXT NOT NULL)');
        foreach ($einstellungen['waehrungen'] as $w => $angaben) {
            // Aus 100 Cent dürfen nicht nachträglich 100 Mark werden.
            $fest = "{$this->kuerzel($w)} {$angaben['staat']} {$angaben['stellen']}";
            $this->setze('INSERT INTO merker (name, wert) VALUES (?, ?) ON CONFLICT (name) DO NOTHING', ['waehrung:' . $w, $fest]);
            if ($this->gemerkt('waehrung:' . $w) !== $fest) {
                throw new InvalidArgumentException("Die Währung {$w} ist schon mit anderen Angaben in Gebrauch. Lege eine neue an, statt sie zu ändern.");
            }
        }
        $this->pruefeKurse();
    }

    // Kunden

    /** Konto für einen Teilnehmer des eigenen Staates. Wer in einem anderen Staat wohnt, stellt einen Antrag. */
    public function kontoAnlegen(string $adresse): string
    {
        $kunde = $this->frage('GET', 'entities?address=' . \rawurlencode($adresse));
        if (self::staatVon($kunde['id']) !== $this->wer()['staat']) {
            throw new InvalidArgumentException('Hier geht das nur für Teilnehmer deines eigenen Staates.');
        }

        return $this->zusammen(fn (): string => $this->neuesKonto($kunde['id'], $kunde['name'], 'offen', ''));
    }

    private function neuesKonto(string $inhaber, string $name, string $stand, string $vorgang): string
    {
        $zahl = (int)$this->gemerkt('kontonummer') + 1;
        $this->merke('kontonummer', (string)$zahl);
        $nummer = self::nummer($this->einstellungen['kuerzel'] . \str_pad((string)$zahl, 6, '0', \STR_PAD_LEFT));
        $this->setze("INSERT INTO konto (nummer, art, inhaber, name, stand, vorgang) VALUES (?, 'kunde', ?, ?, ?, ?)", [$nummer, $inhaber, $name, $stand, $vorgang]);

        return $nummer;
    }

    /** Eigenes Geld entsteht mit dieser Buchung. Fremdes muss die Bank vorher wirklich bekommen haben. */
    public function einzahlen(string $konto, string $betrag, string $waehrung, string $text = 'Einzahlung'): void
    {
        [$w, $summe] = $this->eingabe($betrag, $waehrung);
        $this->zusammen(function () use ($konto, $w, $summe, $text): void {
            $nummer = $this->offenesKonto($konto)['nummer'];
            $gegen = $this->buchkonto($this->einstellungen['waehrungen'][$w]['staat'] === '' ? 'ausgabe' : 'reserve');
            $this->buche('bar:' . self::zufall(), $text, '', [[$nummer, $w, $summe], [$gegen, $w, -$summe]]);
        });
    }

    /** Tauscht zum eigenen Kurs. Abgerundet wird zugunsten der Bank, sonst ließe sich an vielen kleinen Beträgen verdienen. */
    public function umtauschen(string $konto, string $betrag, string $von, string $nach): string
    {
        [$w, $summe] = $this->eingabe($betrag, $von);
        $ziel = $this->fuehrt($nach);
        $erhaelt = $this->tausche($summe, $w, $ziel) ?? throw new InvalidArgumentException("Für {$w} nach {$ziel} hat die Bank keinen Kurs.");
        if ($erhaelt < 1) {
            throw new InvalidArgumentException('Der Betrag ist zu klein zum Tauschen.');
        }
        $this->zusammen(function () use ($konto, $w, $summe, $ziel, $erhaelt): void {
            $nummer = $this->offenesKonto($konto)['nummer'];
            $this->verlangeGuthaben($nummer, $w, $summe);
            $tausch = $this->buchkonto('tausch');
            $this->buche('tausch:' . self::zufall(), "Umtausch {$w} in {$ziel}", '', [[$nummer, $w, -$summe], [$tausch, $w, $summe], [$tausch, $ziel, -$erhaelt], [$nummer, $ziel, $erhaelt]]);
        });

        return self::text($erhaelt, $this->stellen($ziel));
    }

    /**
     * Überweist Geld. Im eigenen Haus wird sofort gebucht. Ins Ausland merkt die Bank den Betrag vor und schickt `open` beim
     * nächsten Lauf. Gebucht wird erst, wenn die andere Bank gutgeschrieben hat.
     *
     * @param string $bank Bank des Empfängers als Adresse oder Kennung, leer: dieselbe Bank
     * @param string $kennung Derselbe Aufruf mit derselben Kennung wirkt nur einmal
     */
    public function ueberweisen(string $konto, string $betrag, string $waehrung, string $nach, string $zweck, string $bank = '', string $empfaenger = '', string $kennung = ''): string
    {
        [$w, $summe] = $this->eingabe($betrag, $waehrung);
        $zweck = \trim($zweck);
        if ($zweck === '' || \mb_strlen($zweck) > 200) {
            throw new InvalidArgumentException('Gib einen Verwendungszweck mit höchstens 200 Zeichen an.');
        }
        $ich = $this->wer();
        $step = self::uuid(\implode("\n", ['ueberweisung', $kennung === '' ? self::zufall() : $kennung, $konto, (string)$summe, $w, $nach, $zweck, $bank, $empfaenger]));

        return $this->zusammen(function () use ($ich, $step, $konto, $w, $summe, $nach, $zweck, $bank, $empfaenger): string {
            if ($this->alle('SELECT 1 FROM auftrag WHERE step = ? UNION SELECT 1 FROM buchung WHERE schluessel = ?', [$step, 'intern:' . $step]) !== []) {
                return $step;
            }
            $zahler = $this->offenesKonto($konto);
            $this->verlangeGuthaben($zahler['nummer'], $w, $summe);
            if ($bank === '' || \in_array($bank, [$ich['bank'], $this->einstellungen['bank']], true)) {
                $ziel = $this->offenesKonto($nach);
                $this->buche('intern:' . $step, $zweck, "{$zahler['name']} an {$ziel['name']}", [[$zahler['nummer'], $w, -$summe], [$ziel['nummer'], $w, $summe]]);

                return $step;
            }
            if ($empfaenger === '') {
                throw new InvalidArgumentException('Nenne den Empfänger, etwa milan@sorben.example.');
            }
            $this->beauftrage($step, '', 0, 'open', [
                'type' => 'payment.transfer', 'party' => $zahler['inhaber'], 'title' => self::titel('Überweisung', $step),
                'parties' => ['payerBank' => [$ich['bank']], 'payeeBank' => [$bank], 'payee' => [$empfaenger]],
                'data' => ['amount' => $this->geld($summe, $w), 'payerAccount' => $zahler['nummer'], 'payeeAccount' => \trim($nach), 'purpose' => $zweck],
            ], [[$zahler['nummer'], $w, $summe, 'abgang']]);

            return $step;
        });
    }

    /**
     * Umsätze und Stände eines Kontos in der Form aus Kapitel 08, Abschnitt 7. Beide Tage gehören dazu.
     *
     * @return array<string, mixed>
     */
    public function auszug(string $konto, string $von, string $bis): array
    {
        $ab = self::tag($von);
        $ende = self::tag($bis) + self::TAG;
        $nummer = ($this->kunde($konto) ?? throw new InvalidArgumentException('Dieses Konto gibt es hier nicht.'))['nummer'];
        $stand = fn (int $zeit): array => \array_column($this->alle('SELECT p.waehrung, SUM(p.betrag) AS n FROM posten p JOIN buchung b ON b.nr = p.buchung WHERE p.konto = ? AND b.zeit < ? GROUP BY p.waehrung', [$nummer, $zeit]), 'n', 'waehrung');
        [$vorher, $nachher] = [$stand($ab), $stand($ende)];
        $zeilen = $this->alle('SELECT b.zeit, b.text, b.gegenseite, p.waehrung, p.betrag FROM posten p JOIN buchung b ON b.nr = p.buchung WHERE p.konto = ? AND b.zeit >= ? AND b.zeit < ? ORDER BY b.nr DESC LIMIT 200', [$nummer, $ab, $ende]);

        return [
            'periodFrom' => $von, 'periodTo' => $bis,
            'balances' => \array_map(fn (string $w): array => $this->wert($w) + ['opening' => self::text($vorher[$w] ?? 0, $this->stellen($w)), 'closing' => self::text($nachher[$w], $this->stellen($w))], \array_map(\strval(...), \array_keys($nachher))),
            'entries' => \array_map(fn (array $z): array => $this->wert($z['waehrung']) + [
                'date' => \gmdate('Y-m-d', $z['zeit']), 'text' => \mb_substr($z['text'], 0, 200), 'counterparty' => \mb_substr($z['gegenseite'], 0, 120), 'amount' => self::text($z['betrag'], $this->stellen($z['waehrung'])),
            ], \array_reverse($zeilen)),
        ];
    }

    // Andere Banken

    /** Bietet einer Partnerbank an, Schulden auszugleichen. Mehr als die eigene Schuld geht nicht. */
    public function ausgleichen(string $partner, string $betrag, string $waehrung, string $art, string $gegenwert = '', string $gegenwaehrung = ''): string
    {
        [$w, $summe] = $this->eingabe($betrag, $waehrung);
        if (!\in_array($art, ['reserve', 'exchange', 'waiver'], true) || ($art === 'exchange') !== ($gegenwert !== '')) {
            throw new InvalidArgumentException('Die Art ist reserve, exchange oder waiver. Nur bei exchange nennst du einen Gegenwert.');
        }
        $gibt = $art === 'exchange' ? $this->eingabe($gegenwert, $gegenwaehrung) : ($art === 'reserve' ? [$w, $summe] : null);
        $step = self::uuid('ausgleich' . self::zufall());
        $this->zusammen(function () use ($partner, $w, $summe, $art, $gibt, $step): void {
            $konto = 'verrechnung:' . $partner;
            if ($this->alle('SELECT 1 FROM konto WHERE nummer = ?', [$konto]) === [] || $this->verfuegbar($konto, $w) < $summe) {
                throw new InvalidArgumentException('So viel schuldet deine Bank dieser Bank nicht.');
            }
            if ($gibt !== null && $this->einstellungen['waehrungen'][$gibt[0]]['staat'] !== '' && -$this->saldo('RESERVE', $gibt[0]) < $gibt[1]) {
                throw new InvalidArgumentException("So viel {$gibt[0]} hat deine Bank nicht in Reserve.");
            }
            $this->beauftrage($step, '', 0, 'open', [
                'type' => 'payment.settlement', 'party' => $this->wer()['bank'], 'title' => self::titel('Bankenausgleich', $step), 'parties' => ['creditorBank' => [$partner]],
                'data' => ['amount' => $this->geld($summe, $w), 'method' => $art] + ($art === 'exchange' ? ['counterAmount' => $this->geld($gibt[1], $gibt[0])] : []),
            ], [[$konto, $w, $summe, 'abgang']]);
        });

        return $step;
    }

    /** Entscheidung einer Person. Es gelten dieselben Prüfungen wie für die Automatik. */
    public function entscheiden(string $id, string $aktion, string $grund = ''): void
    {
        $this->zusammen(function () use ($id, $aktion, $grund): void {
            $v = \json_decode($this->alle('SELECT inhalt FROM vorgang WHERE id = ? AND offen = 1', [$id])[0]['inhalt'] ?? throw new InvalidArgumentException('Diesen offenen Vorgang gibt es hier nicht.'), true);
            [$daten, $vormerken, $fehler] = match ("{$v['type']}/{$aktion}") {
                'payment.transfer/authorize' => [[], [$this->belastung($v)], $this->pruefeBelastung($v)],
                'payment.transfer/credit' => [[], $this->eingangsVormerkung($v), $this->pruefeEingang($v)],
                'payment.settlement/confirm' => [[], [$this->ausgleichsVormerkung($v)], $this->pruefeAusgleich($v)],
                'bank.account/approve' => [['accountNumber' => ''], [], ($v['data']['accountKind'] ?? '') === 'current' ? null : 'Diese Bank führt nur Girokonten.'],
                'bank.account/close' => [$grund === '' ? [] : ['reason' => $grund], [], $this->istLeer($id) ? null : 'Auf dem Konto ist noch Geld, oder es ist etwas vorgemerkt.'],
                'payment.transfer/decline', 'payment.transfer/reject', 'payment.settlement/refuse', 'bank.account/refuse' => [['reason' => $grund], [], $grund === '' ? 'Nenne einen Grund.' : null],
                'payment.settlement/withdraw' => [[], [], null],
                default => throw new InvalidArgumentException('Diese Entscheidung gibt es hier nicht.'),
            };
            if ($fehler !== null) {
                throw new InvalidArgumentException($fehler);
            }
            if ($aktion === 'approve') {
                $daten['accountNumber'] = $this->alle("SELECT nummer FROM konto WHERE vorgang = ? AND art = 'kunde'", [$id])[0]['nummer'] ?? $this->neuesKonto($v['parties']['customer'][0]['id'], $v['parties']['customer'][0]['name'], 'beantragt', $id);
            }
            // Was der Server schon einmal abgelehnt hat, darf ein Mensch noch einmal versuchen.
            $this->setze("DELETE FROM auftrag WHERE step = ? AND stand = 'verworfen'", [self::uuid("{$aktion}:{$id}:{$v['seq']}")]);
            $this->handle($v, $aktion, $daten, $vormerken);
        });
    }

    /** Zieht eine eigene Zahlung oder einen Ausgleich zurück, auch wenn die andere Bank gerade nicht antwortet. */
    public function zurueckziehen(string $id): void
    {
        $v = $this->frage('GET', "cases/{$id}");
        if ($v['pending'] !== null) {
            // Die Vormerkung endet erst, wenn die Gegenseite bestätigt, dass der Schritt nie galt.
            $this->frage('POST', "cases/{$id}/withdraw", []);
            $this->lies($id);

            return;
        }
        // Für den Zahler darf die Bank nur beauftragen. Zurückziehen heißt für sie: Sie gibt die Zahlung nicht frei.
        $v['type'] === 'payment.transfer' ? $this->entscheiden($id, 'decline', 'Zurückgezogen.') : $this->entscheiden($id, 'withdraw');
    }

    // Abgleich mit µLink

    /** Schickt Aufträge, liest Neues, entscheidet und bucht. Bricht ein Lauf ab, macht der nächste dort weiter. */
    public function lauf(): bool
    {
        // Ein zweiter Lauf wäre nur überflüssig. Dass nichts doppelt gebucht wird, sichert die Datenbank.
        $sperre = \fopen($this->einstellungen['datenbank'] . '.sperre', 'c');
        if ($sperre === false || !\flock($sperre, \LOCK_EX | \LOCK_NB)) {
            return false;
        }
        try {
            $this->stelleDichVor();
            $this->sende();
            $this->hole();
            $this->sende();
        } catch (Stoerung | Ablehnung | Spaeter $e) {
            $this->merke('stoerung', $e->getMessage());

            return false;
        }
        $this->merke('stoerung', '');
        $this->merke('kontakt', (string)$this->jetzt());

        return true;
    }

    /** Merkt sich eigenen Staat und eigene Bank. Ein Schlüssel für eine andere Bank darf dieses Kontobuch nie anfassen. */
    private function stelleDichVor(): void
    {
        $antwort = $this->frage('GET', 'me');
        $bank = \array_column($antwort['actsFor'], 'id', 'address')[$this->einstellungen['bank']] ?? throw new Stoerung("Der Zugang handelt nicht für {$this->einstellungen['bank']}.");
        $wer = self::json(['staat' => $antwort['state']['id'], 'bank' => $bank]);
        $this->setze("INSERT INTO merker (name, wert) VALUES ('wer', ?) ON CONFLICT (name) DO NOTHING", [$wer]);
        if ($this->gemerkt('wer') !== $wer) {
            throw new Stoerung('Dieses Kontobuch gehört einer anderen Bank.');
        }
    }

    /** @return array{staat: string, bank: string} */
    private function wer(): array
    {
        return \json_decode($this->gemerkt('wer'), true) ?? throw new InvalidArgumentException('Die Bank kennt ihren Staat noch nicht. Rufe zuerst „lauf“ auf.');
    }

    /** Leert den Postausgang. Was dabei neu entsteht, geht gleich mit hinaus. Jeder Auftrag bekommt je Aufruf einen Versuch. */
    private function sende(): void
    {
        $versucht = [];
        while (($a = \array_values(\array_filter($this->alle("SELECT * FROM auftrag WHERE stand = 'offen' ORDER BY nr", []), static fn (array $a): bool => !isset($versucht[$a['step']])))[0] ?? null) !== null) {
            $versucht[$a['step']] = true;
            try {
                // Dieselbe `step` bei jeder Wiederholung: Kam der Auftrag schon an, liefert der Server nur den Stand.
                $id = $this->frage('POST', $a['aktion'] === 'open' ? 'cases' : "cases/{$a['vorgang']}/actions", \json_decode($a['inhalt'], true) + ['step' => $a['step']])['id'];
                $fehler = '';
            } catch (Spaeter) {
                continue; // Etwa weil die Adresse des Empfängers gerade nicht antwortet. Die übrigen Aufträge warten nicht darauf.
            } catch (Ablehnung $e) {
                $id = $a['aktion'] === 'open' ? $this->suche($a['titel']) : $a['vorgang'];
                $fehler = $e->getMessage();
            }
            $id === null ? $this->zusammen(fn () => $this->verwirf($a, $fehler)) : $this->lies($id, $a['step'], $fehler);
        }
    }

    /** Ging die Antwort auf einen früheren Versuch verloren, gibt es den Vorgang trotz der Ablehnung schon. */
    private function suche(string $titel): ?string
    {
        foreach ($this->frage('GET', 'cases?limit=200&q=' . \rawurlencode($titel))['cases'] as $v) {
            if ($v['title'] === $titel && $v['status'] !== '_rejected') {
                return $v['id'];
            }
        }

        return null;
    }

    /** Liest neue Meldungen. Beim ersten Mal und dann täglich sieht die Bank alle offenen Vorgänge durch, falls doch einmal eine fehlt. */
    private function hole(): void
    {
        $nach = $this->gemerkt('meldung');
        $seite = $this->frage('GET', 'stream?limit=500&after=' . ($nach === '' ? '0' : $nach));
        $neustart = $nach === '' || $seite['head'] < (int)$nach;
        if ($neustart || (int)$this->gemerkt('ganz') <= $this->jetzt() - self::TAG) {
            if ($neustart && $nach !== '' && $seite['head'] > 0) {
                $this->hinweis("neustart:{$nach}:{$seite['head']}", 'Der Server zählt seine Meldungen neu, vermutlich nach einer Rücksicherung. Vergleiche die letzten Buchungen mit den Vorgängen in µLink.');
            }
            $offen = \array_column($this->alle('SELECT id FROM vorgang WHERE offen = 1', []), 'id');
            for ($ab = 0; $ab !== null; $ab = $liste['nextOffset'] ?? null) {
                $liste = $this->frage('GET', "cases?open=1&limit=200&offset={$ab}");
                \array_push($offen, ...\array_column(\array_filter($liste['cases'], static fn (array $v): bool => \in_array($v['type'], self::ARTEN, true)), 'id'));
            }
            \array_map($this->liesWennSichtbar(...), \array_unique($offen));
            $this->merke('ganz', (string)$this->jetzt());
        }
        if ($neustart) {
            $this->merke('meldung', (string)$seite['head']);

            return;
        }
        while ($seite['events'] !== []) {
            // Die Meldung sagt nur, dass sich etwas getan hat. Den Stand liest die Bank immer am Vorgang selbst.
            $meldungen = \array_filter($seite['events'], static fn (array $m): bool => \in_array($m['data']['type'] ?? '', self::ARTEN, true));
            \array_map($this->liesWennSichtbar(...), \array_unique(\array_column(\array_column($meldungen, 'data'), 'case')));
            $nach = \end($seite['events'])['id'];
            $this->merke('meldung', (string)$nach);
            $seite = $this->frage('GET', "stream?limit=500&after={$nach}");
        }
    }

    private function liesWennSichtbar(string $id): void
    {
        try {
            $this->lies($id);
        } catch (Ablehnung) {
            // Den Vorgang gibt es für diesen Zugang nicht oder nicht mehr.
        }
    }

    /**
     * Holt alle neuen Einträge eines Vorgangs. Buchungen, Vormerkungen, nächster Auftrag und Lesestand gelten zusammen oder gar nicht.
     *
     * @param string $step Auftrag, der gerade hinausging
     * @param string $fehler Antwort des Servers, wenn er ihn abgelehnt hat
     */
    private function lies(string $id, string $step = '', string $fehler = ''): void
    {
        $nach = (int)($this->alle('SELECT seq FROM vorgang WHERE id = ?', [$id])[0]['seq'] ?? 0);
        $eintraege = [];
        do {
            $v = $this->frage('GET', "cases/{$id}?after={$nach}");
            $eintraege += \array_column($v['entries'], null, 'seq');
            $nach = $v['next'] ?? $nach;
        } while (isset($v['next']));
        unset($v['entries'], $v['actions']);
        if (!\in_array($v['type'], self::ARTEN, true) || !\in_array($this->wer()['bank'], \array_column(\array_merge(...\array_values($v['parties'])), 'id'), true)) {
            return; // Etwa wenn ein Kunde bei einer anderen Bank zahlt.
        }
        $this->zusammen(function () use ($id, $v, $eintraege, $step, $fehler): void {
            $alt = $this->alle('SELECT seq, inhalt FROM vorgang WHERE id = ?', [$id])[0] ?? null;
            $gelesen = (int)($alt['seq'] ?? 0);
            if ($v['seq'] < $gelesen) {
                $this->hinweis("zurueck:{$id}:{$v['seq']}", "„{$v['title']}“ ist in µLink älter als in deinem Kontobuch, vermutlich nach einer Rücksicherung. Gebucht bleibt, was hier steht.");

                return;
            }
            if ($step === '' && $gelesen === 0) {
                // Kam die Antwort auf einen Auftrag nicht an, findet die Bank ihren Vorgang am Titel wieder.
                $step = $this->alle("SELECT step FROM auftrag WHERE titel = ? AND stand = 'offen' AND aktion = 'open'", [$v['title']])[0]['step'] ?? '';
            }
            $v['freigegeben'] = \in_array('authorize', \array_column($eintraege, 'action'), true) || (\json_decode($alt['inhalt'] ?? '', true)['freigegeben'] ?? false);
            $this->setze("UPDATE auftrag SET vorgang = ?, stand = 'gesendet', fehler = ? WHERE step = ? AND stand = 'offen'", [$id, $fehler, $step]);
            for ($seq = $gelesen + 1; $seq <= $v['seq']; $seq++) {
                $this->wirke($v, $eintraege[$seq] ?? throw new Stoerung('Der Server liefert den Vorgang unvollständig.'));
            }
            $this->setze(
                'INSERT INTO vorgang (id, art, seq, stand, offen, inhalt) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (id) DO UPDATE SET seq = excluded.seq, stand = excluded.stand, offen = excluded.offen, inhalt = excluded.inhalt',
                [$id, $v['type'], $v['seq'], $v['status'], (int)!$v['final'], self::json($v)]
            );
            foreach ($v['pending'] === null ? $this->alle("SELECT * FROM auftrag WHERE vorgang = ? AND stand IN ('offen', 'gesendet')", [$id]) : [] as $a) {
                $eintrag = $eintraege[$a['seq'] + 1]['action'] ?? null;
                $geschehen = match ($a['aktion']) {
                    'open' => $v['status'] !== '_rejected',
                    'statement' => $a['stand'] === 'gesendet' ? $a['fehler'] === '' : null,
                    default => $eintrag !== null ? $eintrag === $a['aktion'] : ($a['stand'] === 'gesendet' ? false : null),
                };
                $geschehen === false ? $this->verwirf($a, $a['fehler'] ?: ($v['data']['_error'] ?? 'Der Schritt galt nicht mehr.')) : $this->setze('UPDATE auftrag SET stand = ? WHERE step = ?', [$geschehen === null ? $a['stand'] : 'erledigt', $a['step']]);
            }
            if ($v['frozen'] !== null) {
                $this->hinweis("angehalten:{$id}:{$v['seq']}", "„{$v['title']}“ ist angehalten: {$v['frozen']}");
            } elseif ($v['final']) {
                $this->setze('DELETE FROM vormerkung WHERE auftrag IN (SELECT step FROM auftrag WHERE vorgang = ?)', [$id]);
            } elseif ($v['pending'] === null) {
                $this->entscheideSelbst($v, $eintraege);
            }
        });
    }

    // Folgen eines Eintrags

    /** @param array<string, mixed> $v Vorgang, @param array<string, mixed> $eintrag */
    private function wirke(array $v, array $eintrag): void
    {
        match ("{$v['type']}/{$eintrag['action']}") {
            'payment.transfer/credit' => $this->bucheUeberweisung($v, $eintrag['seq']),
            'payment.settlement/confirm' => $this->bucheAusgleich($v, $eintrag['seq']),
            'bank.account/approve' => $this->eroeffne($v, $eintrag['data']),
            'bank.account/close' => $this->schliesse($v),
            default => null, // Alles andere bewegt kein Geld.
        };
    }

    /** Beide Banken buchen dasselbe, jede in ihrem Buch: hier das Konto des Kunden gegen die Verrechnung mit der anderen Bank. @param array<string, mixed> $v */
    private function bucheUeberweisung(array $v, int $seq): void
    {
        $p = self::beteiligte($v);
        $ich = $this->wer();
        [$w, $summe] = $this->lese($v['data']['amount']) ?? [null, 0];
        $wirZahlen = $p['payerBank'] === $ich['bank'];
        $wirEmpfangen = $p['payeeBank'] === $ich['bank'];
        // Dass die andere Seite gutschreibt, genügt nie. Der eigene Staat muss die Zahlung beauftragt oder freigegeben haben.
        $gewollt = $wirEmpfangen || self::staatVon($p['payer']) === $ich['staat'] || $v['freigegeben'];
        if ($w === null || !$gewollt) {
            $this->hinweis("ungebucht:{$v['id']}", "„{$v['title']}“ ist gutgeschrieben, aber nicht gebucht: " . ($w === null ? 'Diese Währung führt die Bank nicht.' : 'Deine Bank hat die Zahlung nie freigegeben.') . ' Kläre das mit der anderen Bank.');

            return;
        }
        $soll = $wirZahlen ? $this->kundenkonto($v['data']['payerAccount'] ?? '', $p['payer']) : $this->verrechnung($v['parties']['payerBank'][0]);
        $haben = $wirEmpfangen ? $this->kundenkonto($v['data']['payeeAccount'], $p['payee']) : $this->verrechnung($v['parties']['payeeBank'][0]);
        $selbst = $this->alle("SELECT 1 FROM auftrag WHERE vorgang = ? AND aktion IN ('open', 'authorize', 'credit') AND stand <> 'verworfen'", [$v['id']]) !== [];
        $this->buche("{$v['id']}:{$seq}", $v['data']['purpose'], "{$v['parties']['payer'][0]['name']} an {$v['parties']['payee'][0]['name']}", [[$soll ?? $this->buchkonto('klaerung'), $w, -$summe], [$haben ?? $this->buchkonto('klaerung'), $w, $summe]]);
        if (!$selbst || $soll === null || $haben === null) {
            // Der eigene Staat hat an der Bank vorbei gehandelt, etwa über einen zweiten Zugang. Die Schuld besteht trotzdem.
            $this->hinweis("vorbei:{$v['id']}", "„{$v['title']}“ kam ohne Prüfung dieser Bank zustande und ist gebucht" . ($soll === null || $haben === null ? ', auf das Konto KLAERUNG. Ein passendes Kundenkonto fehlt.' : '. Prüfe, ob das Konto jetzt im Minus ist.'));
        }
    }

    /** @param array<string, mixed> $v */
    private function bucheAusgleich(array $v, int $seq): void
    {
        [$w, $summe] = $this->lese($v['data']['amount']) ?? [null, 0];
        $gegen = isset($v['data']['counterAmount']) && $v['data']['method'] === 'exchange' ? $this->lese($v['data']['counterAmount']) : null;
        $schuldner = self::beteiligte($v)['debtorBank'] === $this->wer()['bank'];
        if ($w === null || ($v['data']['method'] === 'exchange' && $gegen === null)) {
            $this->hinweis("ungebucht:{$v['id']}", "„{$v['title']}“ ist bestätigt, aber nicht gebucht: Eine Währung führt die Bank nicht.");

            return;
        }
        $n = $schuldner ? $summe : -$summe;
        $posten = [[$this->verrechnung($v['parties'][$schuldner ? 'creditorBank' : 'debtorBank'][0]), $w, -$n], [$this->buchkonto(['reserve' => 'reserve', 'exchange' => 'tausch', 'waiver' => 'ergebnis'][$v['data']['method']]), $w, $n]];
        if ($gegen !== null) {
            $m = $schuldner ? $gegen[1] : -$gegen[1];
            \array_push($posten, [$this->buchkonto('tausch'), $gegen[0], -$m], [$this->buchkonto('reserve'), $gegen[0], $m]);
        }
        $this->buche("{$v['id']}:{$seq}", 'Ausgleich', $v['parties'][$schuldner ? 'creditorBank' : 'debtorBank'][0]['name'], $posten);
    }

    /** @param array<string, mixed> $v @param array<string, mixed> $daten */
    private function eroeffne(array $v, array $daten): void
    {
        $nummer = self::nummer($daten['accountNumber']);
        $kunde = $v['parties']['customer'][0];
        $this->setze("INSERT INTO konto (nummer, art, inhaber, name, vorgang) VALUES (?, 'kunde', ?, ?, ?) ON CONFLICT (nummer) DO UPDATE SET stand = 'offen' WHERE vorgang = excluded.vorgang", [$nummer, $kunde['id'], $kunde['name'], $v['id']]);
        if (($this->kunde($nummer)['vorgang'] ?? '') !== $v['id']) {
            $this->hinweis("nummer:{$v['id']}", "In µLink wurde {$kunde['name']} die Nummer {$nummer} zugesagt. Sie gehört hier schon jemand anderem.");
        }
    }

    /** @param array<string, mixed> $v */
    private function schliesse(array $v): void
    {
        $leer = $this->istLeer($v['id']);
        $this->setze("UPDATE konto SET stand = 'geschlossen' WHERE vorgang = ? AND art = 'kunde'", [$v['id']]);
        if (!$leer) {
            $this->hinweis("rest:{$v['id']}", "Das Konto von {$v['parties']['customer'][0]['name']} ist geschlossen, aber nicht leer. Kläre den Rest mit dem Kunden.");
        }
    }

    // Entscheidungen

    /** Was die Bank ohne Rückfrage tut. @param array<string, mixed> $v @param array<int, array<string, mixed>> $eintraege */
    private function entscheideSelbst(array $v, array $eintraege): void
    {
        $p = self::beteiligte($v);
        $ich = $this->wer();
        if ($v['type'] === 'payment.transfer') {
            $wirZahlen = $p['payerBank'] === $ich['bank'];
            if ($p['payeeBank'] === $ich['bank']) {
                $braucht = !$wirZahlen && (self::staatVon($p['payer']) !== self::staatVon($p['payerBank']) || self::staatVon($p['payerBank']) === $ich['staat']);
                if ($braucht && $v['status'] === 'submitted') {
                    return; // Zuerst muss die Bank des Zahlers freigeben.
                }
                $fehler = $this->pruefeEingang($v);
                $fehler === null ? $this->handle($v, 'credit', [], $this->eingangsVormerkung($v)) : $this->handle($v, 'reject', ['reason' => $fehler]);
            } elseif ($wirZahlen && $v['status'] === 'submitted' && $this->alle("SELECT 1 FROM auftrag WHERE vorgang = ? AND aktion = 'open'", [$v['id']]) === []) {
                $fehler = $this->pruefeBelastung($v);
                $fehler === null ? $this->handle($v, 'authorize', [], [$this->belastung($v)]) : $this->handle($v, 'decline', ['reason' => $fehler]);
            }
        } elseif ($v['type'] === 'payment.settlement' && $p['creditorBank'] === $ich['bank'] && $v['status'] === 'proposed') {
            $fehler = $this->pruefeAusgleich($v);
            if ($fehler !== null) {
                $this->handle($v, 'refuse', ['reason' => $fehler]);
            } elseif ($v['data']['method'] === 'reserve' && $v['data']['amount']['issuer'] === self::staatVon($p['debtorBank'])) {
                // Eigenes Geld kann der Partnerstaat immer übergeben. Alles andere muss ein Mensch sehen.
                $this->handle($v, 'confirm', [], [$this->ausgleichsVormerkung($v)]);
            } else {
                $this->hinweis("ausgleich:{$v['id']}", "{$v['parties']['debtorBank'][0]['name']} schlägt einen Ausgleich vor ({$v['data']['method']}, {$v['data']['amount']['amount']} {$v['data']['amount']['currency']}). Hast du den Gegenwert? Dann: entscheiden {$v['id']} confirm");
            }
        } elseif ($v['type'] === 'bank.account' && $p['bank'] === $ich['bank']) {
            if ($v['status'] === 'applied') {
                $this->hinweis("antrag:{$v['id']}", "{$v['parties']['customer'][0]['name']} möchte ein Konto. Eröffnen: entscheiden {$v['id']} approve");
            }
            $gefragt = \array_keys(\array_filter($eintraege, static fn (array $e): bool => $e['action'] === 'requestStatement'));
            $beantwortet = \array_keys(\array_filter($eintraege, static fn (array $e): bool => $e['action'] === 'statement'));
            if ($gefragt !== [] && \max($gefragt) > \max([0, ...$beantwortet])) {
                $this->schickeAuszug($v, $eintraege[\max($gefragt)]['data']);
            }
        }
    }

    /** @param array<string, mixed> $v @param array<string, mixed> $wunsch */
    private function schickeAuszug(array $v, array $wunsch): void
    {
        $konto = $this->alle("SELECT nummer FROM konto WHERE vorgang = ? AND art = 'kunde'", [$v['id']])[0]['nummer'] ?? null;
        if ($konto !== null) {
            $heute = \gmdate('Y-m-d', $this->jetzt());
            $tage = [$wunsch['requestedFrom'] ?? \gmdate('Y-m-d', $this->jetzt() - 30 * self::TAG), $wunsch['requestedTo'] ?? $heute];
            $this->handle($v, 'statement', $this->auszug($konto, \min($tage), \max($tage)));
        }
    }

    /** Prüfung bei der Empfängerbank nach Kapitel 08, Abschnitt 5.1. Sanktionen prüft µLink. @param array<string, mixed> $v @return string|null Grund der Ablehnung */
    private function pruefeEingang(array $v): ?string
    {
        $geld = $this->lese($v['data']['amount']);
        $konto = $this->kunde($v['data']['payeeAccount']);
        $p = self::beteiligte($v);
        $intern = $p['payerBank'] === $this->wer()['bank'];

        return match (true) {
            $geld === null => 'Diese Währung nimmt die Bank nicht an, oder der Betrag hat zu viele Nachkommastellen.',
            $geld[1] < 1 => 'Der Betrag muss größer als null sein.',
            // Ein Grund für alle Fälle. Sonst ließe sich abfragen, wem welche Nummer gehört.
            $konto === null || $konto['stand'] !== 'offen' || $konto['inhaber'] !== $p['payee'] => 'Dieses Konto gibt es für diesen Empfänger hier nicht.',
            $intern => $this->pruefeBelastung($v),
            $this->schulden(self::staatVon($p['payerBank']), $geld[0]) > $this->limit(self::staatVon($p['payerBank']), $geld[0]) - $geld[1] => 'Das Verrechnungslimit für diesen Staat ist erreicht. Die Banken müssen zuerst ausgleichen.',
            default => null,
        };
    }

    /** Darf diese Zahlung ein Konto dieser Bank belasten? @param array<string, mixed> $v @return string|null Grund der Ablehnung, ohne fremde Guthaben zu verraten */
    private function pruefeBelastung(array $v): ?string
    {
        $geld = $this->lese($v['data']['amount']);
        $konto = $this->kunde($v['data']['payerAccount'] ?? '');

        return match (true) {
            $geld === null || $geld[1] < 1 => 'Diesen Betrag kann die Bank nicht zahlen.',
            $konto === null || $konto['stand'] !== 'offen' || $konto['inhaber'] !== self::beteiligte($v)['payer'] => 'Dieses Konto gibt es für diesen Zahler hier nicht.',
            $this->verfuegbar($konto['nummer'], $geld[0]) < $geld[1] => 'Das Guthaben reicht nicht.',
            default => null,
        };
    }

    /** @param array<string, mixed> $v @return string|null Grund der Ablehnung */
    private function pruefeAusgleich(array $v): ?string
    {
        $geld = $this->lese($v['data']['amount']);
        $gegen = \is_array($v['data']['counterAmount'] ?? null) ? $this->lese($v['data']['counterAmount']) : null;

        return match (true) {
            $geld === null || $geld[1] < 1 => 'Diesen Betrag kann die Bank nicht ausgleichen.',
            $v['data']['method'] === 'exchange' && ($gegen === null || $gegen[1] < 1 || $gegen[0] === $geld[0]) => 'Nenne einen Gegenwert in einer anderen Währung, die diese Bank führt.',
            $this->forderung($this->verrechnung($v['parties']['debtorBank'][0]), $geld[0]) < $geld[1] => 'So hoch ist unsere Forderung nicht.',
            default => null,
        };
    }

    /** @param array<string, mixed> $v @return array{string, string, int, string} */
    private function belastung(array $v): array
    {
        [$w, $summe] = $this->lese($v['data']['amount']) ?? ['', 0];

        return [self::nummer($v['data']['payerAccount'] ?? ''), $w, $summe, 'abgang'];
    }

    /** Bis zur Buchung zählt ein Eingang schon als Schuld der anderen Bank. @param array<string, mixed> $v @return list<array{string, string, int, string}> */
    private function eingangsVormerkung(array $v): array
    {
        if (self::beteiligte($v)['payerBank'] === $this->wer()['bank']) {
            return [$this->belastung($v)];
        }
        [$w, $summe] = $this->lese($v['data']['amount']) ?? ['', 0];

        return [[$this->verrechnung($v['parties']['payerBank'][0]), $w, $summe, 'abgang']];
    }

    /** @param array<string, mixed> $v @return array{string, string, int, string} */
    private function ausgleichsVormerkung(array $v): array
    {
        [$w, $summe] = $this->lese($v['data']['amount']) ?? ['', 0];

        return [$this->verrechnung($v['parties']['debtorBank'][0]), $w, $summe, 'zugang'];
    }

    /** @param array<string, mixed> $v @param array<string, mixed> $daten @param list<array{string, string, int, string}> $vormerken */
    private function handle(array $v, string $aktion, array $daten, array $vormerken = []): void
    {
        // Aus demselben Stand wird immer dieselbe `step`. `seq` verhindert, dass die Entscheidung auf einen neueren Stand trifft.
        $this->beauftrage(self::uuid("{$aktion}:{$v['id']}:{$v['seq']}"), $v['id'], $v['seq'], $aktion, ['action' => $aktion, 'party' => $this->wer()['bank'], 'seq' => $v['seq'], 'data' => $daten], $vormerken);
    }

    /** @param array<string, mixed> $inhalt @param list<array{string, string, int, string}> $vormerken Konto, Währung, Betrag, Richtung */
    private function beauftrage(string $step, string $vorgang, int $seq, string $aktion, array $inhalt, array $vormerken): void
    {
        if ($this->setze('INSERT INTO auftrag (step, titel, vorgang, seq, aktion, inhalt) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (step) DO NOTHING', [$step, $inhalt['title'] ?? '', $vorgang, $seq, $aktion, self::json($inhalt)]) === 1) {
            foreach ($vormerken as $zeile) {
                $this->setze('INSERT INTO vormerkung (auftrag, konto, waehrung, betrag, richtung) VALUES (?, ?, ?, ?, ?)', [$step, ...$zeile]);
            }
        }
    }

    /** Der Auftrag gilt nicht. Das Geld ist wieder frei. @param array<string, mixed> $a */
    private function verwirf(array $a, string $grund): void
    {
        $this->setze("UPDATE auftrag SET stand = 'verworfen', fehler = ? WHERE step = ?", [$grund, $a['step']]);
        $this->setze('DELETE FROM vormerkung WHERE auftrag = ?', [$a['step']]);
        $this->hinweis("verworfen:{$a['step']}", ($a['titel'] ?: "{$a['aktion']} im Vorgang {$a['vorgang']}") . " kam nicht zustande: {$grund}");
    }

    // Kontobuch

    /**
     * Schreibt eine Buchung. Alle Zeilen zusammen ergeben je Währung null, sonst wäre Geld entstanden oder verschwunden.
     *
     * @param list<array{string, string, int}> $posten Konto, Währung, Betrag
     */
    private function buche(string $schluessel, string $text, string $gegenseite, array $posten): void
    {
        $summen = [];
        foreach ($posten as [, $w, $betrag]) {
            $summen[$w] = ($summen[$w] ?? 0) + $betrag;
        }
        if (\array_filter($summen, static fn (int|float $s): bool => $s !== 0) !== []) {
            throw new LogicException('Diese Buchung geht nicht auf.');
        }
        if ($this->setze('INSERT INTO buchung (schluessel, text, gegenseite, zeit) VALUES (?, ?, ?, ?) ON CONFLICT (schluessel) DO NOTHING', [$schluessel, $text, $gegenseite, $this->jetzt()]) === 1) {
            $nr = (int)$this->db->lastInsertId();
            foreach ($posten as $zeile) {
                $this->setze('INSERT INTO posten (buchung, konto, waehrung, betrag) VALUES (?, ?, ?, ?)', [$nr, ...$zeile]);
            }
        }
    }

    public function saldo(string $konto, string $w): int
    {
        return $this->alle('SELECT COALESCE(SUM(betrag), 0) AS n FROM posten WHERE konto = ? AND waehrung = ?', [$konto, $w])[0]['n'];
    }

    private function vorgemerkt(string $konto, string $w, string $richtung): int
    {
        return $this->alle('SELECT COALESCE(SUM(betrag), 0) AS n FROM vormerkung WHERE konto = ? AND waehrung = ? AND richtung = ?', [$konto, $w, $richtung])[0]['n'];
    }

    public function verfuegbar(string $konto, string $w): int
    {
        return $this->saldo($konto, $w) - $this->vorgemerkt($konto, $w, 'abgang');
    }

    /** Was eine andere Bank dieser schuldet, ohne Ausgleiche, denen die Bank schon zugestimmt hat. */
    private function forderung(string $konto, string $w): int
    {
        return -$this->saldo($konto, $w) - $this->vorgemerkt($konto, $w, 'zugang');
    }

    /** Schulden aller Banken eines Staates zusammen. Das Guthaben einer Bank gleicht die Schulden einer anderen nicht aus. */
    public function schulden(string $staat, string $w): int
    {
        $summe = 0;
        foreach ($this->alle("SELECT nummer, inhaber FROM konto WHERE art = 'verrechnung'", []) as $konto) {
            $summe += self::staatVon($konto['inhaber']) === $staat ? \max(0, -$this->verfuegbar($konto['nummer'], $w)) : 0;
        }

        return $summe;
    }

    /** Ohne Angabe ist das Limit 0. Dann nimmt die Bank von diesem Staat nichts an. */
    private function limit(string $staat, string $w): int
    {
        return $this->kleinste((string)($this->einstellungen['limits'][$staat][$w] ?? $this->einstellungen['limits']['*'][$w] ?? '0'), $this->stellen($w)) ?? throw new InvalidArgumentException("Das Limit für {$w} ist kein gültiger Betrag.");
    }

    /** @return array<string, mixed>|null */
    private function kunde(string $nummer): ?array
    {
        return $this->alle("SELECT * FROM konto WHERE nummer = ? AND art = 'kunde'", [self::nummer($nummer)])[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function offenesKonto(string $nummer): array
    {
        $konto = $this->kunde($nummer);

        return $konto !== null && $konto['stand'] === 'offen' ? $konto : throw new InvalidArgumentException("Das Konto {$nummer} gibt es hier nicht, oder es ist nicht offen.");
    }

    /** Nummer, wenn das Konto diesem Teilnehmer gehört. */
    private function kundenkonto(string $nummer, string $inhaber): ?string
    {
        $konto = $this->kunde($nummer);

        return $konto !== null && $konto['inhaber'] === $inhaber ? $konto['nummer'] : null;
    }

    /** Verrechnungskonto mit einer anderen Bank. Plus: wir schulden. Minus: sie schuldet uns. @param array<string, string> $bank */
    private function verrechnung(array $bank): string
    {
        $this->setze("INSERT INTO konto (nummer, art, inhaber, name) VALUES (?, 'verrechnung', ?, ?) ON CONFLICT (nummer) DO UPDATE SET name = excluded.name", ['verrechnung:' . $bank['id'], $bank['id'], $bank['name']]);

        return 'verrechnung:' . $bank['id'];
    }

    private function buchkonto(string $art): string
    {
        $this->setze('INSERT INTO konto (nummer, art) VALUES (?, ?) ON CONFLICT (nummer) DO NOTHING', [\strtoupper($art), $art]);

        return \strtoupper($art);
    }

    private function istLeer(string $vorgang): bool
    {
        return $this->alle(
            "SELECT 1 FROM konto k WHERE k.vorgang = ? AND k.art = 'kunde' AND (EXISTS (SELECT 1 FROM vormerkung v WHERE v.konto = k.nummer) OR EXISTS (SELECT 1 FROM posten p WHERE p.konto = k.nummer GROUP BY p.waehrung HAVING SUM(p.betrag) <> 0))",
            [$vorgang]
        ) === [];
    }

    private function verlangeGuthaben(string $konto, string $w, int $summe): void
    {
        if ($this->verfuegbar($konto, $w) < $summe) {
            throw new InvalidArgumentException('Das Guthaben reicht nicht.');
        }
    }

    // Auskunft

    /** @return array{konten: list<array<string, mixed>>, vorgaenge: list<array<string, mixed>>, hinweise: list<array<string, mixed>>, stoerung: string, kontakt: int, offen: int} */
    public function lage(): array
    {
        return [
            'konten' => \array_map(fn (array $k): array => ['stand' => $k['stand'], 'nummer' => $k['nummer'], 'name' => $k['name'], 'waehrung' => $k['waehrung'], 'saldo' => self::text($k['saldo'], $this->stellen($k['waehrung'])), 'verfuegbar' => self::text($this->verfuegbar($k['nummer'], $k['waehrung']), $this->stellen($k['waehrung']))], $this->alle(
                "SELECT k.nummer, k.name, k.stand, COALESCE(p.waehrung, ?) AS waehrung, COALESCE(SUM(p.betrag), 0) AS saldo FROM konto k LEFT JOIN posten p ON p.konto = k.nummer GROUP BY k.nummer, p.waehrung ORDER BY k.art, k.nummer, p.waehrung",
                [\array_key_first($this->einstellungen['waehrungen'])]
            )),
            'vorgaenge' => $this->alle('SELECT id, art, stand FROM vorgang WHERE offen = 1 ORDER BY id', []),
            'hinweise' => $this->alle('SELECT nr, text FROM hinweis WHERE erledigt = 0 ORDER BY nr', []),
            'stoerung' => $this->gemerkt('stoerung'), 'kontakt' => (int)$this->gemerkt('kontakt'), 'offen' => $this->alle("SELECT COUNT(*) AS n FROM auftrag WHERE stand IN ('offen', 'gesendet')", [])[0]['n'],
        ];
    }

    /** Rechnet das Kontobuch nach. @return list<string> Fehler */
    public function pruefen(): array
    {
        $fehler = \array_map(static fn (array $z): string => "Buchung {$z['buchung']} geht in {$z['waehrung']} nicht auf.", $this->alle('SELECT buchung, waehrung FROM posten GROUP BY buchung, waehrung HAVING SUM(betrag) <> 0', []));
        $ohne = $this->alle("SELECT v.auftrag FROM vormerkung v LEFT JOIN auftrag a ON a.step = v.auftrag LEFT JOIN vorgang g ON g.id = a.vorgang WHERE a.step IS NULL OR a.stand = 'verworfen' OR g.offen = 0", []);

        return [...$fehler, ...\array_map(static fn (array $z): string => "Die Vormerkung zu {$z['auftrag']} gehört zu nichts mehr.", $ohne)];
    }

    public function erledigt(int $nr): void
    {
        $this->setze('UPDATE hinweis SET erledigt = 1 WHERE nr = ?', [$nr]);
    }

    private function hinweis(string $schluessel, string $text): void
    {
        $this->setze('INSERT INTO hinweis (schluessel, text, zeit) VALUES (?, ?, ?) ON CONFLICT (schluessel) DO NOTHING', [$schluessel, $text, $this->jetzt()]);
    }

    /** Prüft einen Webhook. Er ist nur der Wecker: Danach holt `lauf()` alles Neue selbst ab. Was darin steht, bucht nichts. */
    public function klingel(string $koerper, string $zeit, string $unterschrift): bool
    {
        $soll = 'sha256=' . \hash_hmac('sha256', "{$zeit}.{$koerper}", (string)$this->einstellungen['webhookGeheimnis']);

        return \ctype_digit($zeit) && \abs($this->jetzt() - (int)$zeit) <= 600 && \hash_equals($soll, $unterschrift);
    }

    // Beträge

    /** Liest einen Geldbetrag aus einem Vorgang. Eine Währung ist Kürzel und Herausgeber zusammen. @param array<string, mixed> $geld @return array{string, int}|null */
    private function lese(array $geld): ?array
    {
        foreach ($this->einstellungen['waehrungen'] as $w => $angaben) {
            if ($this->kuerzel($w) === $geld['currency'] && ($angaben['staat'] ?: $this->wer()['staat']) === $geld['issuer']) {
                $summe = $this->kleinste((string)$geld['amount'], $angaben['stellen']);

                return $summe === null ? null : [$w, $summe];
            }
        }

        return null;
    }

    /** @return array{amount: string, currency: string, issuer: string} */
    private function geld(int $summe, string $w): array
    {
        $wert = $this->wert($w);

        return ['amount' => self::text($summe, $this->stellen($w)), 'currency' => $wert['asset'], 'issuer' => $wert['issuer']];
    }

    /** @return array{asset: string, issuer: string} */
    private function wert(string $w): array
    {
        return ['asset' => $this->kuerzel($w), 'issuer' => $this->einstellungen['waehrungen'][$w]['staat'] ?: $this->wer()['staat']];
    }

    /** Geben zwei Staaten einen „TAL“ heraus, nennt `kuerzel` den Namen im Vorgang und der Schlüssel den Namen in dieser Bank. */
    private function kuerzel(string $w): string
    {
        return $this->einstellungen['waehrungen'][$w]['kuerzel'] ?? $w;
    }

    private function stellen(string $w): int
    {
        return $this->einstellungen['waehrungen'][$w]['stellen'];
    }

    private function fuehrt(string $w): string
    {
        return isset($this->einstellungen['waehrungen'][$w]) ? $w : throw new InvalidArgumentException("Die Währung {$w} führt diese Bank nicht.");
    }

    /** @return array{string, int} */
    private function eingabe(string $betrag, string $waehrung): array
    {
        $summe = $this->kleinste(\str_replace(',', '.', $betrag), $this->stellen($this->fuehrt($waehrung)));

        return $summe !== null && $summe > 0 ? [$waehrung, $summe] : throw new InvalidArgumentException("„{$betrag}“ ist kein Betrag in {$waehrung}.");
    }

    /** Aus "12.50" wird 1250. Was nicht genau passt, ist kein Betrag. */
    private function kleinste(string $text, int $stellen): ?int
    {
        if (\preg_match('/^(\d{1,12})(?:\.(\d+))?$/D', $text, $m) !== 1) {
            return null;
        }
        $rest = \rtrim($m[2] ?? '', '0');

        return \strlen($rest) > $stellen ? null : (int)($m[1] . \str_pad($rest, $stellen, '0'));
    }

    /** Aus 1250 wird "12.50". */
    private static function text(int $summe, int $stellen): string
    {
        $ziffern = \str_pad((string)\abs($summe), $stellen + 1, '0', \STR_PAD_LEFT);

        return ($summe < 0 ? '-' : '') . ($stellen === 0 ? $ziffern : \substr($ziffern, 0, -$stellen) . '.' . \substr($ziffern, -$stellen));
    }

    /** Wie viel es für einen Betrag in der anderen Währung gibt, abgerundet. */
    private function tausche(int $summe, string $von, string $nach): ?int
    {
        foreach ($this->einstellungen['kurse'] ?? [] as $kurs) {
            if ($kurs['von'] === $von && $kurs['nach'] === $nach) {
                // "0.5" wird 5000 von 10000. Danach rechnet alles mit ganzen Zahlen.
                $oben = $summe * ($this->kleinste((string)$kurs['kurs'], 4) ?? throw new InvalidArgumentException('Ein Kurs hat höchstens 4 Nachkommastellen.')) * 10 ** \max(0, $this->stellen($nach) - $this->stellen($von));
                $unten = 10000 * 10 ** \max(0, $this->stellen($von) - $this->stellen($nach));

                return \is_int($oben) ? \intdiv($oben, $unten) : throw new InvalidArgumentException('Dieser Betrag ist zu groß zum Tauschen.');
            }
        }

        return null;
    }

    /** Wer hin und zurück tauscht, darf danach nicht mehr haben als vorher. */
    private function pruefeKurse(): void
    {
        foreach ($this->einstellungen['kurse'] ?? [] as $a) {
            foreach ($this->einstellungen['kurse'] as $b) {
                if ($a['von'] === $b['nach'] && $a['nach'] === $b['von'] && ($this->kleinste((string)$a['kurs'], 4) ?? 0) * ($this->kleinste((string)$b['kurs'], 4) ?? 0) > 10 ** 8) {
                    throw new InvalidArgumentException("Bei den Kursen zwischen {$a['von']} und {$a['nach']} bringt Hin- und Hertauschen Gewinn.");
                }
            }
        }
    }

    // Werkzeug

    /** @param array<string, mixed>|null $daten @return array<string, mixed> */
    private function frage(string $methode, string $pfad, ?array $daten = null): array
    {
        // Der Pfad steht im Parameter `path`, weitere Parameter folgen danach.
        $ziel = $this->einstellungen['schnittstelle'] . (\str_contains($this->einstellungen['schnittstelle'], '?') ? '&' : '?') . 'path=' . \preg_replace('/\?/', '&', $pfad, 1);
        [$status, $text] = ($this->netz)($methode, $ziel, $daten === null ? '' : self::json($daten), ['Authorization' => 'Bearer ' . $this->einstellungen['zugangsschluessel'], 'Content-Type' => 'application/json']);
        $antwort = \json_decode($text, true);
        if ($status >= 200 && $status < 300 && \is_array($antwort)) {
            return $antwort;
        }
        $kuerzel = $antwort['error']['code'] ?? '';
        $grund = $antwort['error']['message'] ?? "Der Server antwortet mit HTTP {$status}.";
        // Nur eine klare Absage des Servers beendet einen Auftrag. Alles andere heißt: noch einmal versuchen.
        throw match (true) {
            \in_array($kuerzel, ['unavailable', 'gap'], true) => new Spaeter($grund),
            $kuerzel === '' || $status < 400 || $status >= 500 || \in_array($status, [401, 429], true) => new Stoerung($grund),
            default => new Ablehnung($grund),
        };
    }

    /**
     * Alles darin gilt zusammen oder gar nicht. IMMEDIATE sperrt sofort: Zwischen Prüfen und Buchen kommt kein anderer Lauf dazwischen.
     *
     * @template T
     * @param callable(): T $arbeit
     * @return T
     */
    private function zusammen(callable $arbeit): mixed
    {
        if ($this->inArbeit) {
            return $arbeit();
        }
        $this->db->exec('BEGIN IMMEDIATE');
        $this->inArbeit = true;
        try {
            $ergebnis = $arbeit();
            $this->db->exec('COMMIT');

            return $ergebnis;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        } finally {
            $this->inArbeit = false;
        }
    }

    /** @param list<mixed> $werte @return list<array<string, mixed>> */
    private function alle(string $sql, array $werte): array
    {
        $abfrage = $this->db->prepare($sql);
        $abfrage->execute($werte);

        return $abfrage->fetchAll();
    }

    /** @param list<mixed> $werte */
    private function setze(string $sql, array $werte): int
    {
        $abfrage = $this->db->prepare($sql);
        $abfrage->execute($werte);

        return $abfrage->rowCount();
    }

    private function gemerkt(string $name): string
    {
        return (string)($this->alle('SELECT wert FROM merker WHERE name = ?', [$name])[0]['wert'] ?? '');
    }

    private function merke(string $name, string $wert): void
    {
        $this->setze('INSERT INTO merker (name, wert) VALUES (?, ?) ON CONFLICT (name) DO UPDATE SET wert = excluded.wert', [$name, $wert]);
    }

    private function jetzt(): int
    {
        return ($this->uhr)();
    }

    /** Leerzeichen, Punkte, Bindestriche und Kleinschreibung sind bei Kontonummern egal. */
    private static function nummer(string $text): string
    {
        return \mb_strtoupper((string)\preg_replace('/[\s.\-]+/u', '', $text));
    }

    /** Der Staat steht vorn in jeder Kennung. */
    private static function staatVon(string $kennung): string
    {
        return \explode('.', $kennung)[0];
    }

    /** @param array<string, mixed> $v @return array<string, string> Rolle → Kennung */
    private static function beteiligte(array $v): array
    {
        return \array_map(static fn (array $mitglieder): string => $mitglieder[0]['id'], $v['parties']);
    }

    /** Am Titel erkennt die Bank ihren Auftrag wieder. */
    private static function titel(string $wort, string $step): string
    {
        return $wort . ' ' . \strtoupper(\substr(\str_replace('-', '', $step), 0, 12));
    }

    private static function tag(string $tag): int
    {
        $zeit = DateTimeImmutable::createFromFormat('!Y-m-d', $tag, new \DateTimeZone('UTC'));

        return $zeit !== false && $zeit->format('Y-m-d') === $tag ? $zeit->getTimestamp() : throw new InvalidArgumentException("„{$tag}“ ist kein Tag. Schreibe ihn so: 2027-01-31.");
    }

    private static function zufall(): string
    {
        return \bin2hex(\random_bytes(16));
    }

    private static function json(mixed $wert): string
    {
        return \json_encode($wert, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /** Aus demselben Text wird immer dieselbe UUID (Version 8). */
    private static function uuid(string $text): string
    {
        $hex = \substr(\hash('sha256', 'beispielbank:' . $text), 0, 32);
        $hex[12] = '8';
        $hex[16] = \dechex(8 | (\hexdec($hex[16]) & 3));

        return \implode('-', [\substr($hex, 0, 8), \substr($hex, 8, 4), \substr($hex, 12, 4), \substr($hex, 16, 4), \substr($hex, 20)]);
    }
}

/** Der Server ist nicht erreichbar oder antwortet nicht richtig. Alles bleibt liegen und geht beim nächsten Lauf hinaus. */
final class Stoerung extends RuntimeException
{
}

/** Nur dieser eine Auftrag geht gerade nicht. */
final class Spaeter extends RuntimeException
{
}

/** Der Server hat diesen einen Aufruf endgültig abgelehnt. */
final class Ablehnung extends RuntimeException
{
}

/** @param array<string, string> $kopf @return array{int, string} */
function netz(string $methode, string $ziel, string $koerper, array $kopf): array
{
    // Der Zugangsschlüssel geht nie unverschlüsselt über das Netz. Der eigene Rechner ist zum Ausprobieren erlaubt.
    if (\preg_match('#^(https://|http://(127\.0\.0\.1|localhost)[:/])#', $ziel) !== 1) {
        throw new Stoerung('Die Adresse muss mit https:// beginnen.');
    }
    $strom = @\fopen($ziel, 'r', false, \stream_context_create(['http' => [
        'method' => $methode, 'header' => \implode('', \array_map(static fn (string $n, string $w): string => "{$n}: {$w}\r\n", \array_keys($kopf), $kopf)), 'content' => $koerper, 'ignore_errors' => true, 'timeout' => 20, 'follow_location' => 0,
    ]]));
    if ($strom === false) {
        throw new Stoerung('Der Server deines Staates ist nicht erreichbar.');
    }
    \preg_match('/^HTTP\/\S+ (\d{3})/', (string)(\stream_get_meta_data($strom)['wrapper_data'][0] ?? ''), $m);

    return [(int)($m[1] ?? 500), (string)\stream_get_contents($strom)];
}

function bank(string $datei): Bank
{
    $einstellungen = \json_decode((string)\file_get_contents($datei), true, 16, \JSON_THROW_ON_ERROR);
    $einstellungen['datenbank'] = \dirname($datei) . '/' . $einstellungen['datenbank'];

    return new Bank(new PDO('sqlite:' . $einstellungen['datenbank']), $einstellungen, netz(...), \time(...));
}

/** Adresse für Meldungen. Rufe die Funktion aus einer kleinen Datei im Webordner auf, siehe README. */
function meldung(Bank $bank): void
{
    $echt = $bank->klingel((string)\file_get_contents('php://input'), $_SERVER['HTTP_X_MULINK_TIME'] ?? '', $_SERVER['HTTP_X_MULINK_SIGNATURE'] ?? '');
    \http_response_code($echt ? 204 : 403);
    if (\function_exists('fastcgi_finish_request')) {
        \fastcgi_finish_request(); // Erst antworten, dann arbeiten.
    }
    if ($echt) {
        $bank->lauf();
    }
}

/** @param list<string> $a Befehl und Angaben */
function befehl(Bank $bank, array $a): int
{
    $heute = \gmdate('Y-m-d');
    $zeige = static fn (array $zeilen): string => \implode('', \array_map(static fn (array $z): string => \implode("\t", $z) . "\n", $zeilen));
    echo match ([$a[0] ?? '', \count($a) - 1]) {
        ['lauf', 0] => $bank->lauf() ? '' : ($bank->lage()['stoerung'] ?: 'Ein anderer Lauf ist noch dabei.') . "\n",
        ['konto', 1] => $bank->kontoAnlegen($a[1]) . "\n",
        ['einzahlen', 3], ['einzahlen', 4] => $bank->einzahlen(...\array_slice($a, 1)),
        ['ueberweisen', 5], ['ueberweisen', 7], ['ueberweisen', 8] => $bank->ueberweisen(...\array_slice($a, 1)) . "\n",
        ['umtauschen', 4] => $bank->umtauschen(...\array_slice($a, 1)) . "\n",
        ['ausgleichen', 4], ['ausgleichen', 6] => $bank->ausgleichen(...\array_slice($a, 1)) . "\n",
        ['entscheiden', 2], ['entscheiden', 3] => $bank->entscheiden(...\array_slice($a, 1)),
        ['zurueckziehen', 1] => $bank->zurueckziehen($a[1]),
        ['auszug', 1], ['auszug', 3] => \json_encode($bank->auszug($a[1], $a[2] ?? \substr($heute, 0, 8) . '01', $a[3] ?? $heute), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n",
        ['lage', 0] => "Konten (Stand, Nummer, Name, Währung, Saldo, verfügbar)\n" . $zeige($bank->lage()['konten']) . "\nOffene Vorgänge\n" . $zeige($bank->lage()['vorgaenge']) . "\nHinweise\n" . $zeige($bank->lage()['hinweise']),
        ['erledigt', 1] => $bank->erledigt((int)$a[1]),
        ['pruefen', 0] => \implode("\n", $bank->pruefen() ?: ['Das Kontobuch stimmt.']) . "\n",
        default => <<<'HILFE'
            php bank.php [--einstellungen=Datei] Befehl

              lauf                                                      Abgleich mit µLink, etwa jede Minute
              lage                                                      Konten, offene Vorgänge, Hinweise
              konto <adresse>                                           Konto für jemanden im eigenen Staat
              einzahlen <konto> <betrag> <währung> [text]
              ueberweisen <konto> <betrag> <währung> <zielkonto> <zweck> [<bank> <empfänger> [<kennung>]]
              umtauschen <konto> <betrag> <von> <nach>
              ausgleichen <kennung der bank> <betrag> <währung> reserve|exchange|waiver [<gegenwert> <währung>]
              entscheiden <vorgang> <aktion> [grund]
              zurueckziehen <vorgang>
              auszug <konto> [<von> <bis>]
              erledigt <nummer des hinweises>
              pruefen                                                   Rechnet das Kontobuch nach

            HILFE,
    };

    return ($a[0] ?? '') === 'lauf' && $bank->lage()['stoerung'] !== '' ? 1 : 0;
}

if (\PHP_SAPI === 'cli' && \realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $angaben = \array_slice($argv, 1);
    $datei = \str_starts_with($angaben[0] ?? '', '--einstellungen=') ? \substr((string)\array_shift($angaben), 16) : __DIR__ . '/einstellungen.json';
    try {
        exit(befehl(bank(\realpath($datei) ?: throw new InvalidArgumentException('Es fehlt die Datei mit den Einstellungen.')), $angaben));
    } catch (InvalidArgumentException | Stoerung | Ablehnung | Spaeter $e) {
        \fwrite(\STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
