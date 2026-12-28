<?php

declare(strict_types=1);

namespace MuLink\Beispiele;

use Beispielbank\Bank;
use Beispielbank\Stoerung;
use MuLink\Bank\Keeper;
use MuLink\Bank\Money;
use MuLink\Cases\Cases;
use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Tests\Support\DatabasePool;
use MuLink\Tests\Support\World;
use PDO;

require_once \dirname(__DIR__) . '/bank.php';

/** Staaten mit echten µLink-Knoten. Einige führen ihre Bank mit der Beispiel-App, andere mit dem eingebauten Kontobuch. */
final class Bankwelt
{
    public readonly World $w;

    /** @var list<string> */
    private array $ordner = [];

    public function __construct()
    {
        $this->w = new World([\dirname(__DIR__, 3) . '/modules/bank']);
    }

    /**
     * Schaltet das Fachmodul ein. Alles, was an seinem Namen und seinen Einstellungen hängt, steht nur hier.
     *
     * @param bool $app true: Die eigene Bank-App führt die Konten, false: das eingebaute Kontobuch
     */
    private static function schalteBankEin(Node $node, State $state, bool $app, string $waehrung): ?Entity
    {
        $node->modules()->setActive($state, 'bank', true);
        $modul = $node->modules()->find('bank');
        if ($app) {
            $modul->keeper()->change($state, Keeper::APP, "https://bank.{$state->address}/");

            return null;
        }
        $modul->banks()->setUp($state, Actor::system(), ['code' => $waehrung, 'name' => $waehrung, 'decimals' => 2, 'bank' => "Zentralbank {$state->name}", 'treasury' => '0', 'households' => '0', 'step' => 'test']);

        return $modul->banks()->central($state);
    }

    /** @return array{Node, State} */
    private function staat(string $name): array
    {
        $node = $this->w->node(\strtolower($name) . '.example');

        return [$node, $this->w->state('', $name, $node)];
    }

    public function app(string $name, string $waehrung): Bankstaat
    {
        [$node, $state] = $this->staat($name);
        self::schalteBankEin($node, $state, true, $waehrung);
        $this->ordner[] = $ordner = \sys_get_temp_dir() . '/mulink-bank-' . \bin2hex(\random_bytes(6));
        \mkdir($ordner);

        $bank = $node->entities()->create($state, 'institution', "Hafenbank {$name}");
        $node->modules()->find('bank')->banks()->create($state, $bank);

        return new Bankstaat($this, $node, $state, $bank, $waehrung, $ordner);
    }

    public function eingebaut(string $name, string $waehrung): Bankstaat
    {
        [$node, $state] = $this->staat($name);

        return new Bankstaat($this, $node, $state, self::schalteBankEin($node, $state, false, $waehrung), $waehrung);
    }

    public function verbinde(Bankstaat ...$staaten): void
    {
        foreach ($staaten as $i => $a) {
            foreach (\array_slice($staaten, $i + 1) as $b) {
                $this->w->connect($a->node, $a->state, $b->node, $b->state);
            }
        }
        $this->w->run(3, 2);
    }

    /** Einige Runden: Jeder Server arbeitet im Hintergrund, jede Bank-App hat ihren Cronjob. */
    public function laeuft(Bankstaat ...$staaten): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->w->clock->advance(60);
            foreach ($this->w->nodes as $node) {
                $node->run();
            }
            foreach ($staaten as $s) {
                $s->lauf();
            }
        }
        if ($this->w->errors !== []) {
            throw $this->w->errors[0];
        }
    }

    public function raeumeAuf(): void
    {
        while (($ordner = \array_pop($this->ordner)) !== null) {
            \array_map(\unlink(...), \glob($ordner . '/*') ?: []);
            \rmdir($ordner);
        }
        // Ein Test mit vielen Welten braucht sonst mehr Verbindungen, als der Datenbankserver zulässt.
        DatabasePool::release();
    }
}

/** Ein Staat mit seiner Bank. */
final class Bankstaat
{
    /** @var array<string, mixed> */
    public array $einstellungen = [];

    /** Nach so vielen Schritten bricht das Programm ab: Anfragen an µLink und Befehle an die Datenbank. */
    public ?int $abbruchNach = null;

    public int $schritte = 0;

    public bool $abgebrochen = false;

    /** Läuft nach jeder Antwort von µLink. `false`: Die Antwort geht verloren. Liste: Stattdessen kommt diese. @var (\Closure(string, string): (array{int, string}|false|null))|null */
    public ?\Closure $nachAntwort = null;

    public string $adresse;

    public function __construct(private readonly Bankwelt $welt, public readonly Node $node, public readonly State $state, public readonly Entity $bank, public readonly string $waehrung, private readonly string $ordner = '')
    {
        $this->adresse = "https://{$state->address}/{$state->handle}/mulink/api";
        if ($ordner === '') {
            return;
        }
        $zugang = $node->apps()->create($state, $bank, 'Bank-App', ['payment.transfer.*', 'payment.settlement.*', 'bank.account.*'], ['case.payment.transfer', 'case.payment.settlement', 'case.bank.account', 'case.rejected'], "https://bank.{$state->address}/meldung");
        $this->einstellungen = [
            'schnittstelle' => $this->adresse, 'zugangsschluessel' => $zugang['token'], 'webhookGeheimnis' => $zugang['secret'], 'datenbank' => $ordner . '/bank.sqlite', 'bank' => $bank->address, 'kuerzel' => \strtoupper(\substr($state->handle, 0, 4)),
            'waehrungen' => [$waehrung => ['staat' => '', 'stellen' => 2]], 'limits' => ['*' => [$waehrung => '1000.00']], 'kurse' => [],
        ];
        $welt->w->network->services["https://bank.{$state->address}/meldung"] = function (string $koerper, array $kopf): Response {
            try {
                return new Response($this->bank()->klingel($koerper, $kopf['X-MuLink-Time'], $kopf['X-MuLink-Signature']) && $this->lauf() !== null ? 204 : 403, '');
            } catch (Abbruch) {
                return new Response(502, '');
            }
        };
    }

    /** Nimmt die Währung eines Partners an. */
    public function nimmt(Bankstaat $partner, string $limit = '1000.00', string $als = ''): self
    {
        $als = $als ?: $partner->waehrung;
        $this->einstellungen['waehrungen'][$als] = ['staat' => $partner->state->id, 'stellen' => 2, 'kuerzel' => $partner->waehrung];
        $this->einstellungen['limits']['*'][$als] = $limit;

        return $this;
    }

    /** Eine frisch gestartete App. Alles, was sie weiß, steht in ihrer Datenbank. */
    public function bank(): Bank
    {
        $db = new BrechendePdo('sqlite:' . $this->einstellungen['datenbank']);
        $bank = new Bank($db, $this->einstellungen, $this->rufe(...), $this->welt->w->clock->now(...));
        $db->schritt = $this->schritt(...);

        return $bank;
    }

    public function lauf(): ?bool
    {
        return $this->ordner === '' ? null : $this->bank()->lauf();
    }

    /** @param array<string, string> $kopf @return array{int, string} */
    private function rufe(string $methode, string $ziel, string $koerper, array $kopf): array
    {
        $this->schritt();
        try {
            $antwort = $this->welt->w->network->send($methode, $ziel, $koerper, $kopf);
        } catch (ProtocolError) {
            throw new Stoerung('Der Server deines Staates ist nicht erreichbar.');
        }
        // Hier hat der Server schon gehandelt, und die App weiß es noch nicht.
        $this->schritt();
        $ersatz = $this->nachAntwort === null ? null : ($this->nachAntwort)($methode, $ziel);
        if ($ersatz === false) {
            throw new Stoerung('Verbindung abgebrochen.');
        }
        if ($ersatz !== null) {
            return $ersatz;
        }

        return [$antwort->status, $antwort->body];
    }

    private function schritt(): void
    {
        $this->schritte++;
        if ($this->abbruchNach !== null && $this->schritte > $this->abbruchNach) {
            $this->abgebrochen = true;
            throw new Abbruch('Strom weg.');
        }
    }

    /** Figur mit Konto bei der eigenen Bank. @return array{Entity, string} Figur und Kontonummer */
    public function kunde(string $name, string $guthaben = '0'): array
    {
        $figur = World::figure($this->node, $this->state, $name);
        if ($this->ordner === '') {
            $modul = $this->node->modules()->find('bank');
            $konto = $modul->banks()->openAccount($this->state, $this->bank->id, $figur);
            if ($guthaben !== '0') {
                $modul->currencies()->issue($this->state, Actor::system(), $modul->currencies()->main($this->state), $konto->number, $guthaben, 'Startgeld');
            }

            return [$figur, $konto->number];
        }
        $nummer = $this->bank()->kontoAnlegen($figur->address);
        if ($guthaben !== '0') {
            $this->bank()->einzahlen($nummer, $guthaben, $this->waehrung);
        }

        return [$figur, $nummer];
    }

    /**
     * Wer an der Beispiel-Bank vorbei handelt. Führt eine App die Konten, nimmt µLink Schritte einer Bank nur von einem Zugang
     * dieser Bank an. Hier ist es ein zweiter, den die Beispiel-Bank nicht kennt.
     */
    private function handelnder(Entity $wer): Actor
    {
        return $this->ordner === '' || $wer->stateId !== $this->state->id ? Actor::system('Test') : Actor::app($wer, 'Bank-App', ['*']);
    }

    /** Eröffnet einen Vorgang an der Bank-App vorbei. @param array<string, list<string>> $rollen @param array<string, mixed> $daten */
    public function eroeffne(string $art, Entity $wer, array $rollen, array $daten): string
    {
        foreach ($rollen as $kennungen) {
            \array_map($this->node->entities()->resolve(...), $kennungen);
        }

        $bank = $this->node->entities()->resolve($rollen['payerBank'][0] ?? $wer->id);

        return $this->node->cases()->open($this->state, $this->handelnder($bank->stateId === $this->state->id ? $bank : $wer), $art, $wer->id, $rollen, $daten)->id;
    }

    /** @param array<string, mixed> $daten */
    public function handle(string $vorgang, Entity $wer, string $aktion, array $daten = []): void
    {
        $this->node->cases()->act($this->state, $vorgang, $this->handelnder($wer), $wer->id, $aktion, $daten);
    }

    public function stand(string $vorgang): string
    {
        return $this->node->cases()->get($this->state, $vorgang)->status;
    }

    /** @return array{amount: string, currency: string, issuer: string} */
    public function geld(string $betrag): array
    {
        return ['amount' => $betrag, 'currency' => $this->waehrung, 'issuer' => $this->state->id];
    }

    /** Schulden gegenüber einer Partnerbank in kleinsten Einheiten. Minus: Die andere Seite schuldet uns. */
    public function verrechnung(Bankstaat $partner, Bankstaat $herausgeber): int
    {
        if ($this->ordner !== '') {
            foreach ($this->einstellungen['waehrungen'] as $w => $angaben) {
                if (($angaben['staat'] ?: $this->state->id) === $herausgeber->state->id) {
                    return $this->bank()->saldo('verrechnung:' . $partner->bank->id, (string)$w);
                }
            }
        }
        $modul = $this->node->modules()->find('bank');
        $betrag = $modul->ledger()->balance($this->state, $modul->banks()->clearing($this->state, $this->bank->id, $partner->bank->id)->number, $modul->currencies()->main($herausgeber->state) ?: "{$herausgeber->waehrung}@{$herausgeber->state->id}")['amount'];

        return (int)\round((float)$betrag * 100);
    }

    /** Kontostand beim eingebauten Kontobuch. */
    public function guthaben(string $konto, Bankstaat $herausgeber): string
    {
        $modul = $this->node->modules()->find('bank');

        return \number_format((float)$modul->ledger()->balance($this->state, $konto, Money::asset($herausgeber->geld('1')))['amount'], 2, '.', '');
    }

    /** Ein Staat mit veränderter Software: Seine fachlichen Prüfungen sind abgeschaltet. */
    public function betruegt(): void
    {
        foreach (['guards', 'effects', 'preparers'] as $name) {
            (new \ReflectionProperty(Cases::class, $name))->setValue($this->node->cases(), []);
        }
    }

    /** @return array<string, list<array<string, mixed>>> Der ganze Inhalt des Kontobuchs, ohne Zeiten und laufende Nummern */
    public function kontobuch(): array
    {
        $db = new PDO('sqlite:' . $this->einstellungen['datenbank']);

        return \array_map(static fn (string $sql): array => $db->query($sql)->fetchAll(PDO::FETCH_NUM), [
            'posten' => 'SELECT k.art, k.name, p.waehrung, p.betrag, b.text FROM posten p JOIN buchung b ON b.nr = p.buchung JOIN konto k ON k.nummer = p.konto ORDER BY 1, 2, 3, 4, 5',
            'vormerkungen' => 'SELECT konto, waehrung, betrag, richtung FROM vormerkung ORDER BY 1, 2, 3',
            'auftraege' => "SELECT aktion, stand, COUNT(*) FROM auftrag GROUP BY 1, 2 ORDER BY 1, 2",
        ]);
    }

    /** @return string alle offenen Hinweise */
    public function hinweise(): string
    {
        return \implode("\n", \array_column($this->bank()->lage()['hinweise'], 'text'));
    }
}

/** Das Programm endet mitten in der Arbeit. Kein `catch` der App fängt das ab. */
final class Abbruch extends \Error
{
}

/** Datenbank, bei der vor jedem Befehl der Strom ausfallen kann. Danach geht auch kein ROLLBACK mehr. */
final class BrechendePdo extends PDO
{
    public ?\Closure $schritt = null;

    private bool $offen = false;

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        // Lesen ändert nichts, und vor dem COMMIT gilt nichts davon. MULINK_JEDER_SCHRITT=1 prüft trotzdem jeden Befehl.
        if ($this->schritt !== null && ((!$this->offen && !\str_starts_with($query, 'SELECT')) || \getenv('MULINK_JEDER_SCHRITT') === '1')) {
            ($this->schritt)();
        }

        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        $this->schritt === null || ($this->schritt)();
        $this->offen = $statement === 'BEGIN IMMEDIATE';

        return parent::exec($statement);
    }
}
