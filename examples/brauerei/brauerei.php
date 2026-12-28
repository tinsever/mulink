<?php

declare(strict_types=1);

/**
 * Eine automatische Brauerei über die Anwendungsschnittstelle (spec/10-anwendungen.md).
 *
 * Aufruf, etwa jede Minute per Cronjob: php brauerei.php [einstellungen.json]
 *
 * Das Programm merkt sich keinen Gesprächsverlauf. Bei jedem Lauf liest es die offenen Bestellungen und tut, was beim
 * jetzigen Stand als Nächstes dran ist. Ein abgebrochener Lauf schadet deshalb nicht.
 */
final class Brauerei
{
    /** @var array{id: string} */
    private array $staat;

    private string $ich;

    /** @var array{gebraut: int, tag: string, vergeben: array<string, int>} */
    private array $lager;

    /** @var list<string> */
    public array $protokoll = [];

    /**
     * @param callable(string, string, ?array<string, mixed>): array{int, array<string, mixed>} $schnittstelle
     * @param array<string, mixed> $einstellungen
     */
    public function __construct(private $schnittstelle, private readonly array $einstellungen, private readonly string $lagerdatei, private readonly int $jetzt)
    {
    }

    public function lauf(): void
    {
        // Zwei Läufe gleichzeitig würden dieselben Kisten zweimal vergeben.
        $sperre = \fopen($this->lagerdatei . '.sperre', 'c');
        if ($sperre === false || !\flock($sperre, \LOCK_EX | \LOCK_NB)) {
            return;
        }
        $wer = $this->frage('GET', 'me');
        $this->staat = $wer['state'];
        $this->ich = $wer['actsFor'][0]['id'];
        $this->braue();
        foreach ($this->frage('GET', 'cases&type=trade.order&open=1&limit=200')['cases'] as $bestellung) {
            if (($bestellung['parties']['seller'][0]['id'] ?? null) !== $this->ich || $bestellung['pending'] !== null || $bestellung['frozen'] !== null) {
                continue; // Eigene Einkäufe, Unbestätigtes und Angehaltenes lässt das Programm in Ruhe.
            }
            try {
                match ($bestellung['status']) {
                    'submitted' => $this->beantworte($bestellung),
                    'confirmed' => $this->liefere($bestellung),
                    'in_delivery' => $this->schliesseAb($bestellung),
                    default => null, // Angebot offen oder Reklamation: Da ist ein Mensch gefragt.
                };
            } catch (RuntimeException $e) {
                // Eine Bestellung mit Problemen hält die übrigen nicht auf. Der nächste Lauf versucht es wieder.
                $this->melde($bestellung, 'Später noch einmal: ' . $e->getMessage());
            }
        }
        $this->raeumeAuf();
    }

    // Lager

    /** Jeden Tag kommt eine feste Menge dazu, höchstens bis das Lager voll ist. */
    private function braue(): void
    {
        $heute = \gmdate('Y-m-d', $this->jetzt);
        $this->lager = \is_file($this->lagerdatei)
            ? \json_decode((string)\file_get_contents($this->lagerdatei), true, 16, \JSON_THROW_ON_ERROR)
            : ['gebraut' => (int)$this->einstellungen['anfangsbestand'], 'tag' => $heute, 'vergeben' => []];
        $tage = \intdiv((int)\strtotime($heute . ' UTC') - (int)\strtotime($this->lager['tag'] . ' UTC'), 86400);
        if ($tage > 0) {
            $platz = \max(0, (int)$this->einstellungen['lagergroesse'] - $this->frei());
            $this->lager['gebraut'] += \min($tage * (int)$this->einstellungen['kistenJeTag'], $platz);
            $this->lager['tag'] = $heute;
        }
        $this->speichere();
    }

    private function frei(): int
    {
        return $this->lager['gebraut'] - \array_sum($this->lager['vergeben']);
    }

    /** Erst schreiben, dann umbenennen: Bricht der Server ab, bleibt die alte Datei heil. */
    private function speichere(): void
    {
        \file_put_contents($this->lagerdatei . '.neu', \json_encode($this->lager, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR));
        \rename($this->lagerdatei . '.neu', $this->lagerdatei);
    }

    /** Versandte Kisten verlassen das Lager. Stornierte Bestellungen geben ihre Kisten zurück. */
    private function raeumeAuf(): void
    {
        foreach ($this->lager['vergeben'] as $id => $kisten) {
            $bestellung = $this->frage('GET', "cases/{$id}");
            $versandt = isset($bestellung['data']['shipped']);
            if ($versandt) {
                $this->lager['gebraut'] -= $kisten;
            }
            if ($versandt || $bestellung['final']) {
                unset($this->lager['vergeben'][$id]);
            }
        }
        $this->speichere();
    }

    // Bestellungen

    /** @param array<string, mixed> $b */
    private function beantworte(array $b): void
    {
        $preis = $this->cent((string)$this->einstellungen['preis']);
        $kisten = 0;
        $passt = true;
        $posten = [];
        foreach ($b['data']['items'] as $p) {
            if (\mb_strtolower(\trim($p['name'])) !== \mb_strtolower($this->einstellungen['ware']) || !\ctype_digit($p['quantity']) || $p['unit'] !== $this->einstellungen['einheit']) {
                $this->handle($b, 'refuse', ['reason' => "Wir verkaufen nur ganze {$this->einstellungen['einheit']} {$this->einstellungen['ware']}."]);

                return;
            }
            $kisten += (int)$p['quantity'];
            $geboten = $p['unitPrice'] ?? null;
            $passt = $passt && $geboten !== null && $geboten['currency'] === $this->einstellungen['waehrung'] && $geboten['issuer'] === $this->staat['id'] && $this->cent($geboten['amount']) === $preis;
            $posten[] = ['name' => $p['name'], 'quantity' => $p['quantity'], 'unit' => $p['unit'], 'unitPrice' => $this->geld($preis)];
        }
        if ($kisten < 1 || $kisten > (int)$this->einstellungen['lagergroesse']) {
            $this->handle($b, 'refuse', ['reason' => "Wir liefern höchstens {$this->einstellungen['lagergroesse']} {$this->einstellungen['einheit']} je Bestellung."]);

            return;
        }
        // Fehlt etwas, wird zuerst gebraut. Der Liefertermin ergibt sich aus dem Rückstand.
        $rueckstand = \max(0, $kisten - $this->frei());
        $tage = 1 + (int)\ceil($rueckstand / \max(1, (int)$this->einstellungen['kistenJeTag']));
        $termin = \gmdate('Y-m-d', $this->jetzt + $tage * 86400);
        if (!$passt) {
            // Ohne Preis oder mit einem anderen Preis gibt es ein Angebot. Der Käufer nimmt es an oder nicht.
            $this->handle($b, 'quote', ['items' => $posten, 'netTotal' => $this->geld($preis * $kisten), 'validUntil' => \gmdate('Y-m-d', $this->jetzt + 7 * 86400), 'deliveryDate' => $termin]);

            return;
        }
        $this->reserviere($b['id'], $kisten);
        $this->handle($b, 'confirm', ['deliveryDate' => $termin, 'terms' => 'Lieferung nach Zahlungseingang.']);
    }

    /** Bestätigt: Rechnung stellen, auf das Geld warten, versenden. @param array<string, mixed> $b */
    private function liefere(array $b): void
    {
        $kisten = (int)\array_sum(\array_column($b['data']['items'], 'quantity'));
        $this->reserviere($b['id'], $kisten); // Nach einem angenommenen Angebot steht hier noch nichts.
        $rechnung = $this->rechnung($b) ?? $this->stelleRechnung($b);
        if ($rechnung['status'] === 'reported' && ($this->einstellungen['zahlungsmeldungenGlauben'] ?? false) === true) {
            // Ohne angeschlossene Bank kann das Programm den Eingang nicht prüfen. Der Betreiber entscheidet, ob es vertraut.
            $rechnung = $this->handle($rechnung, 'confirmPayment', ['receivedAmount' => $rechnung['data']['paidAmount'], 'receivedOn' => \gmdate('Y-m-d', $this->jetzt)]);
        }
        if ($rechnung['status'] !== 'paid') {
            return;
        }
        if ($this->lager['gebraut'] < $kisten) {
            $this->melde($b, 'Bezahlt, aber noch nicht genug gebraut.');

            return;
        }
        $this->handle($b, 'ship', [
            'deliveryNote' => 'LS-' . \substr($b['id'], 0, 8),
            'shipped' => \array_map(static fn (int $i, array $p): array => ['position' => $i + 1, 'quantity' => $p['quantity']], \array_keys($b['data']['items']), $b['data']['items']),
            'carrier' => $this->einstellungen['spedition'] ?? 'Eigener Fuhrpark',
        ]);
        $this->raeumeAuf();
    }

    /** @param array<string, mixed> $b */
    private function schliesseAb(array $b): void
    {
        $offen = \array_column($b['data']['items'], 'quantity');
        foreach ($this->frage('GET', "cases/{$b['id']}")['entries'] as $eintrag) {
            foreach ($eintrag['action'] === 'receive' ? $eintrag['data']['received'] : [] as $teil) {
                $offen[$teil['position'] - 1] -= (int)$teil['quantity'];
            }
        }
        if (\max($offen) <= 0) {
            $this->handle($b, 'complete', []);
        }
    }

    // Rechnungen

    /** @param array<string, mixed> $b @return array<string, mixed>|null */
    private function rechnung(array $b): ?array
    {
        foreach ($this->frage('GET', "cases&type=trade.invoice&related={$b['id']}")['cases'] as $r) {
            if ($r['parties']['issuer'][0]['id'] === $this->ich && $r['status'] !== 'cancelled') {
                return $r;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $b @return array<string, mixed> */
    private function stelleRechnung(array $b): array
    {
        $satz = (int)($this->einstellungen['steuersatz'] ?? 0);
        $netto = 0;
        $posten = [];
        foreach ($b['data']['items'] as $i => $p) {
            $summe = $this->cent($p['unitPrice']['amount']) * (int)$p['quantity'];
            $netto += $summe;
            $posten[] = ['position' => $i + 1, 'name' => $p['name'], 'quantity' => $p['quantity'], 'unit' => $p['unit'], 'unitPrice' => $p['unitPrice'], 'net' => $this->geld($summe), 'taxRate' => (string)$satz];
        }
        $steuer = (int)\round($netto * $satz / 100);
        $rechnung = $this->frage('POST', 'cases', [
            'type' => 'trade.invoice', 'related' => $b['id'], 'step' => self::uuid("rechnung:{$b['id']}"), 'parties' => ['recipient' => [$b['parties']['buyer'][0]['id']]],
            'data' => [
                'number' => 'R-' . \substr($b['id'], 0, 8), 'order' => $b['id'], 'invoiceDate' => \gmdate('Y-m-d', $this->jetzt), 'dueDate' => \gmdate('Y-m-d', $this->jetzt + 14 * 86400), 'items' => $posten,
                'netTotal' => $this->geld($netto), 'taxes' => [['rate' => (string)$satz, 'base' => $this->geld($netto), 'amount' => $this->geld($steuer)]], 'taxTotal' => $this->geld($steuer), 'total' => $this->geld($netto + $steuer),
            ] + (isset($this->einstellungen['konto']) ? ['payeeAccount' => $this->einstellungen['konto']] : []),
        ]);
        $this->melde($b, 'Rechnung gestellt über ' . $this->geld($netto + $steuer)['amount'] . ' ' . $this->einstellungen['waehrung']);

        return $rechnung;
    }

    // Werkzeug

    private function reserviere(string $id, int $kisten): void
    {
        $this->lager['vergeben'][$id] = $kisten;
        $this->speichere();
    }

    /** @param array<string, mixed> $vorgang @param array<string, mixed> $daten @return array<string, mixed> */
    private function handle(array $vorgang, string $aktion, array $daten): array
    {
        // `seq` verhindert, dass wir auf einen veralteten Stand antworten. `step` macht eine Wiederholung unschädlich.
        $neu = $this->frage('POST', "cases/{$vorgang['id']}/actions", [
            'action' => $aktion, 'data' => $daten === [] ? new stdClass() : $daten, 'seq' => $vorgang['seq'], 'step' => self::uuid("{$aktion}:{$vorgang['id']}:{$vorgang['seq']}"),
        ]);
        $this->melde($vorgang, $aktion);

        return $neu;
    }

    /** @param array<string, mixed>|null $daten @return array<string, mixed> */
    private function frage(string $methode, string $pfad, ?array $daten = null): array
    {
        [$status, $antwort] = ($this->schnittstelle)($methode, $pfad, $daten);
        if ($status >= 300) {
            throw new RuntimeException($antwort['error']['message'] ?? "Der Server antwortet mit HTTP {$status}.");
        }

        return $antwort;
    }

    /** Geld nie als Kommazahl rechnen. */
    private function cent(string $betrag): int
    {
        if (\preg_match('/^(\d{1,12})(?:\.(\d{1,2})0*)?$/D', $betrag, $m) !== 1) {
            return -1;
        }

        return (int)$m[1] * 100 + (int)\str_pad($m[2] ?? '', 2, '0');
    }

    /** @return array{amount: string, currency: string, issuer: string} */
    private function geld(int $cent): array
    {
        return ['amount' => \sprintf('%d.%02d', \intdiv($cent, 100), $cent % 100), 'currency' => $this->einstellungen['waehrung'], 'issuer' => $this->staat['id']];
    }

    /** Aus demselben Text wird immer dieselbe UUID (Version 8). */
    private static function uuid(string $text): string
    {
        $hex = \substr(\hash('sha256', 'brauerei:' . $text), 0, 32);
        $hex[12] = '8';
        $hex[16] = \dechex(8 | (\hexdec($hex[16]) & 3));

        return \implode('-', [\substr($hex, 0, 8), \substr($hex, 8, 4), \substr($hex, 12, 4), \substr($hex, 16, 4), \substr($hex, 20)]);
    }

    /** @param array<string, mixed> $vorgang */
    private function melde(array $vorgang, string $text): void
    {
        $this->protokoll[] = \gmdate('Y-m-d H:i:s', $this->jetzt) . " {$vorgang['id']} {$text}";
    }
}

/** Ruft die Schnittstelle über HTTP auf. */
function brauereiHttp(string $adresse, string $schluessel): Closure
{
    return static function (string $methode, string $pfad, ?array $daten) use ($adresse, $schluessel): array {
        $antwort = @\file_get_contents($adresse . (\str_contains($adresse, '?') ? '&' : '?') . 'path=' . $pfad, false, \stream_context_create(['http' => [
            'method' => $methode, 'header' => "Authorization: Bearer {$schluessel}\r\nContent-Type: application/json\r\n", 'content' => $daten === null ? '' : \json_encode($daten, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            'ignore_errors' => true, 'timeout' => 20, 'follow_location' => 0,
        ]]));
        if ($antwort === false) {
            throw new RuntimeException('Der Server ist nicht erreichbar.');
        }
        \preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $m);

        return [(int)($m[1] ?? 500), \json_decode($antwort, true) ?? []];
    };
}

if (\realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $datei = $argv[1] ?? __DIR__ . '/einstellungen.json';
    $einstellungen = \json_decode((string)\file_get_contents($datei), true, 16, \JSON_THROW_ON_ERROR);
    $brauerei = new Brauerei(brauereiHttp($einstellungen['schnittstelle'], $einstellungen['zugangsschluessel']), $einstellungen, \dirname($datei) . '/lager.json', \time());
    try {
        $brauerei->lauf();
    } finally {
        echo \implode("\n", $brauerei->protokoll), $brauerei->protokoll === [] ? '' : "\n";
    }
}
