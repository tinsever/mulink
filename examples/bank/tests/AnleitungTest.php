<?php

declare(strict_types=1);

namespace MuLink\Beispiele;

use MuLink\Http\Response;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Bankwelt.php';

/** Führt die Aufrufe aus docs/BANKANBINDUNG.md wirklich mit curl aus und vergleicht die Antworten. */
final class AnleitungTest extends TestCase
{
    private const KENNUNG = '/^(mn_[a-z2-7]{32}(\.[a-z2-7]+)?|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12})$/';

    /** @var array<string, string> Kennung in der Anleitung => Kennung im Test */
    private array $gleich = [];

    private Bankwelt $welt;

    protected function setUp(): void
    {
        $this->welt = new Bankwelt();
    }

    protected function tearDown(): void
    {
        $this->welt->raeumeAuf();
    }

    public function testEveryRequestOfTheGuideWorks(): void
    {
        [$merow, $sorben] = [$this->welt->app('Merow', 'MER'), $this->welt->app('Sorben', 'SOK')];
        $this->welt->verbinde($merow, $sorben);
        $merow->lauf();
        $sorben->lauf();
        [$ina, $inaKonto] = $merow->kunde('Ina Berg');
        [$milan, $milanKonto] = $sorben->kunde('Milan Horn');
        self::assertSame(['MERO000001', 'SORB000001'], [$inaKonto, $milanKonto]);
        // Ab hier entscheidet die Anleitung und nicht mehr die Beispiel-App.
        foreach ([$merow, $sorben] as $staat) {
            $this->welt->w->network->services["https://bank.{$staat->state->address}/meldung"] = static fn (): Response => new Response(204, '');
        }
        $bank = $merow->node->apps()->create($merow->state, $merow->bank, 'Bank', ['payment.transfer.*', 'payment.settlement.*'], ['case.payment.transfer', 'case.payment.settlement', 'case.rejected'])['token'];
        $konten = (string)$merow->einstellungen['zugangsschluessel'];
        $zahle = function (string $betrag, string $konto) use ($merow, $sorben, $ina, $milan): string {
            $id = $sorben->eroeffne('payment.transfer', $milan, ['payerBank' => [$sorben->bank->address], 'payeeBank' => [$merow->bank->address], 'payee' => [$ina->address]], ['amount' => $sorben->geld($betrag), 'payerAccount' => 'SORB000001', 'payeeAccount' => $konto, 'purpose' => 'Hafengebühr']);
            $this->welt->w->run();

            return $id;
        };
        $drueben = function (string $doc, string $aktion, array $daten = []) use ($sorben): void {
            $this->welt->w->run();
            $sorben->handle($this->gleich[$doc], $sorben->bank, $aktion, $daten);
            $this->welt->w->run();
        };
        // Was die andere Seite vor dem Aufruf tut. Was sie eröffnet, bekommt hier die Kennung aus der Anleitung.
        $vorher = [
            'stream' => fn (): string => $zahle('12.50', 'MERO000001'),
            'reject' => fn (): string => $this->gleich['81c1a0c6-6a3c-4c39-9d4e-6d3c5d3f0a02'] = $zahle('3', 'MERO999999'),
            'done' => fn () => $drueben('5b7e3f10-2c64-4f0e-9a7b-c0a1de2f7703', 'credit'),
            'rejected' => function () use ($merow, $sorben, $ina, $milan): void {
                // Eine Überweisung über 0 lehnt schon der Server der anderen Seite ab.
                $this->gleich['9d0c2a55-7f1b-4d0a-8c3e-1b2f3a4c5d04'] = $merow->eroeffne('payment.transfer', $ina, ['payerBank' => [$merow->bank->address], 'payeeBank' => [$sorben->bank->address], 'payee' => [$milan->address]], ['amount' => $merow->geld('0'), 'payerAccount' => 'MERO000001', 'payeeAccount' => 'SORB000001', 'purpose' => 'Netze']);
                $this->welt->w->run();
            },
            'authorize' => function () use ($merow, $sorben, $milan): void {
                $this->gleich['c3a8e1d4-0b6f-4b57-b1f9-5e6d7c8b9a05'] = $sorben->eroeffne('payment.transfer', $milan, ['payerBank' => [$merow->bank->address], 'payeeBank' => [$sorben->bank->address], 'payee' => [$sorben->bank->address]], ['amount' => $merow->geld('5.00'), 'payerAccount' => 'MERO000002', 'payeeAccount' => 'SORB000001', 'purpose' => 'Kaution']);
                $this->welt->w->run();
            },
            'confirm' => function () use ($merow, $sorben): void {
                $this->gleich['e7f1b2c3-4d5e-4f60-8a7b-6c5d4e3f2a06'] = $sorben->eroeffne('payment.settlement', $sorben->bank, ['creditorBank' => [$merow->bank->address]], ['amount' => $sorben->geld('12.50'), 'method' => 'reserve']);
                $this->welt->w->run();
            },
            'approve' => function () use ($merow, $sorben, $milan): void {
                $this->gleich['0a1b2c3d-5e6f-4a7b-8c9d-0e1f2a3b4c07'] = $sorben->eroeffne('bank.account', $milan, ['bank' => [$merow->bank->address]], ['accountKind' => 'current', 'currency' => 'MER', 'purpose' => 'Handel']);
                $this->welt->w->run();
            },
        ];
        $anleitung = (string)\file_get_contents(\dirname(__DIR__, 3) . '/docs/BANKANBINDUNG.md');
        \preg_match_all('/```sh\n(curl .+?)```\n\nAntwort mit Status (\d+):\n\n```json\n(.+?)\n```/s', $anleitung, $aufrufe, \PREG_SET_ORDER);
        $namen = ['me', 'stream', 'case', 'credit', 'reject', 'open', 'done', 'rejected', 'authorize', 'confirm', 'approve', 'stale'];
        self::assertCount(\count($namen), $aufrufe);
        self::assertSame(\count($namen), \substr_count($anleitung, "```sh\n"), 'Jeder Aufruf steht mit seiner Antwort da.');
        foreach ($aufrufe as $n => $a) {
            $name = $namen[$n];
            isset($vorher[$name]) && $vorher[$name]();
            // Für Kundenkonten kommt eine Befugnis dazu.
            $rufe = fn (string $befehl): array => $this->curl(\strtr($befehl, $this->gleich), ['API' => "{$merow->adresse}?path=", 'SCHLUESSEL' => $name === 'approve' ? $konten : $bank]);
            [$status, $antwort] = $rufe($a[1]);
            self::assertSame((int)$a[2], $status, $name);
            if ($name === 'stream') {
                // In einer wiederverwendeten Datenbank zählen die Meldungen nicht ab 1.
                $versatz = $antwort['events'][0]['id'] - 1;
                $antwort['head'] -= $versatz;
                foreach ($antwort['events'] as &$meldung) {
                    $meldung['id'] -= $versatz;
                }
                unset($meldung);
            }
            $this->vergleiche(\json_decode($a[3], true, 32, \JSON_THROW_ON_ERROR), $antwort, $name);
            // Die Anleitung verspricht, dass eine Wiederholung mit derselben `step` nichts Neues bewirkt.
            if (\str_contains($a[1], '"step"') && $status < 300) {
                $nochmal = $rufe($a[1]);
                self::assertSame([$antwort['id'], $antwort['seq']], [$nochmal[1]['id'], $nochmal[1]['seq']], $name);
            }
        }
        $this->welt->w->run();
        self::assertSame([], $this->welt->w->errors);
    }

    /** Das SQL-Beispiel bucht einmal. Beim zweiten Mal scheitert es am Schlüssel und ändert nichts. */
    public function testTheTransactionOfTheGuideBooksOnce(): void
    {
        self::assertSame(1, \preg_match('/```sql\n(.+?)```/s', (string)\file_get_contents(\dirname(__DIR__, 3) . '/docs/BANKANBINDUNG.md'), $m));
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE buchung (nr INTEGER PRIMARY KEY, schluessel TEXT UNIQUE, zeit INTEGER, text TEXT); CREATE TABLE posten (buchung INTEGER, konto TEXT, waehrung TEXT, betrag INTEGER); CREATE TABLE vorgang (id TEXT, seq INTEGER)');
        $db->exec($m[1]);
        try {
            $db->exec($m[1]);
            self::fail('Die zweite Buchung ging durch.');
        } catch (\PDOException) {
            $db->exec('ROLLBACK');
        }
        self::assertSame([[1, -1250], [1, 1250]], $db->query('SELECT buchung, betrag FROM posten ORDER BY betrag')->fetchAll(\PDO::FETCH_NUM));
    }

    /** „…“ als Feld heißt: Hier darf mehr stehen. Kennungen und Zeiten sind andere, aber immer dieselben an derselben Stelle. */
    private function vergleiche(mixed $soll, mixed $ist, string $ort): void
    {
        if (\is_array($soll)) {
            self::assertIsArray($ist, $ort);
            if (isset($soll['…'])) {
                unset($soll['…']);
                $ist = \array_intersect_key($ist, $soll);
            }
            self::assertSame(\array_keys($soll), \array_keys($ist), $ort);
            foreach ($soll as $feld => $wert) {
                $this->vergleiche($wert, $ist[$feld], "{$ort}.{$feld}");
            }
        } elseif (\is_string($soll) && \preg_match(self::KENNUNG, $soll) === 1) {
            self::assertMatchesRegularExpression(self::KENNUNG, (string)$ist, $ort);
            self::assertSame($this->gleich[$soll] ??= $ist, $ist, $ort);
        } elseif (\is_string($soll) && \preg_match('/^\d{4}-\d\d-\d\dT[\d:]+Z$/', $soll) === 1) {
            self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT[\d:]+Z$/', (string)$ist, $ort);
        } else {
            self::assertSame($soll, $ist, $ort);
        }
    }

    /**
     * Startet den Befehl in einer Shell. Ein kleiner Server auf einem freien Port reicht die Anfrage an den µLink-Knoten im Test weiter.
     *
     * @param array<string, string> $umgebung
     * @return array{int, array<string, mixed>}
     */
    private function curl(string $befehl, array $umgebung): array
    {
        $server = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        \preg_match('#^https://[^/]+#', $umgebung['API'], $m);
        $umgebung['API'] = \str_replace($m[0], 'http://' . \stream_socket_get_name($server, false), $umgebung['API']);
        $prozess = \proc_open(['sh', '-c', \rtrim(\str_replace('curl "', 'curl -sS --noproxy "*" -m 20 -w "\n%{http_code}" "', $befehl))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre, null, $umgebung + ['PATH' => (string)\getenv('PATH')]);
        self::assertIsResource($prozess);
        $verbindung = @\stream_socket_accept($server, 10);
        self::assertIsResource($verbindung, 'curl hat nichts geschickt: ' . ($verbindung === false ? \stream_get_contents($rohre[2]) : ''));
        [$methode, $ziel] = \explode(' ', (string)\fgets($verbindung));
        $kopf = [];
        while (($zeile = \trim((string)\fgets($verbindung))) !== '') {
            [$feld, $wert] = \explode(':', $zeile, 2);
            $kopf[$feld] = \trim($wert);
        }
        $laenge = (int)($kopf['Content-Length'] ?? 0);
        $antwort = $this->welt->w->network->send($methode, $m[0] . $ziel, $laenge > 0 ? (string)\stream_get_contents($verbindung, $laenge) : '', $kopf);
        \fwrite($verbindung, "HTTP/1.1 {$antwort->status} OK\r\nContent-Type: application/json\r\nContent-Length: " . \strlen($antwort->body) . "\r\nConnection: close\r\n\r\n{$antwort->body}");
        \fclose($verbindung);
        $ausgabe = (string)\stream_get_contents($rohre[1]);
        $fehler = (string)\stream_get_contents($rohre[2]);
        self::assertSame(0, \proc_close($prozess), $fehler);
        $ende = (int)\strrpos($ausgabe, "\n");

        return [(int)\substr($ausgabe, $ende + 1), \json_decode(\substr($ausgabe, 0, $ende), true, 32, \JSON_THROW_ON_ERROR)];
    }
}
