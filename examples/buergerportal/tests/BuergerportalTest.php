<?php

declare(strict_types=1);

namespace MuLink\Beispiele;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Areas;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__) . '/buergerportal.php';

/** Das Beispielportal führt Bürger und Ausweise von Merow. Sorben merkt davon nichts. */
final class BuergerportalTest extends TestCase
{
    private const PORTAL = 'https://portal.merow.example/index.php/';

    private World $w;

    private Node $a;

    private Node $b;

    private State $merow;

    private State $sorben;

    private Entity $amt;

    private Entity $ina;

    private Entity $milan;

    private string $ordner;

    private \Buergerportal $portal;

    private \PDO $db;

    /** Steht der Server des Portals? */
    private bool $an = true;

    private int $geklingelt = 0;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->a = $this->w->node('merow.example');
        $this->b = $this->w->node('sorben.example');
        $this->merow = $this->w->state('', 'Merow', $this->a);
        $this->sorben = $this->w->state('', 'Sorben', $this->b);
        $this->w->connect($this->a, $this->merow, $this->b, $this->sorben);
        $this->ina = World::figure($this->a, $this->merow, 'Ina Falk');
        $this->milan = World::figure($this->b, $this->sorben, 'Milan Horn');
        $this->amt = $this->a->entities()->create($this->merow, 'institution', 'Bürgeramt');
        $eigenes = ['mode' => Areas::PORTAL, 'title' => 'Bürgerportal', 'url' => self::PORTAL];
        $this->a->areas()->save($this->merow, ['citizens' => $eigenes, 'visa' => $eigenes]);

        // Mehr als diese Befugnisse und Themen braucht das Portal nicht.
        $zugang = $this->a->apps()->create($this->merow, $this->amt, 'Bürgerportal', ['credential.issue', 'visa.application.*'], ['person.*', 'case.visa.application'], self::PORTAL . 'meldung', portal: true);
        $this->ordner = \sys_get_temp_dir() . '/mulink-buergerportal-' . \bin2hex(\random_bytes(4));
        \mkdir($this->ordner);
        $einstellungen = [
            'adresse' => \rtrim(self::PORTAL, '/'), 'datenbank' => $this->ordner . '/portal.sqlite', 'schnittstelle' => "https://merow.example/{$this->merow->handle}/mulink/api", 'zugangsschluessel' => $zugang['token'], 'webhookGeheimnis' => $zugang['secret'],
        ] + \json_decode((string)\file_get_contents(\dirname(__DIR__) . '/einstellungen-beispiel.json'), true);
        $this->db = new \PDO('sqlite:' . $einstellungen['datenbank']);
        $this->portal = new \Buergerportal($this->db, $einstellungen, $this->rufe(...), $this->w->clock->now(...));

        $this->w->network->services[self::PORTAL . 'meldung'] = function (string $koerper, array $kopf): Response {
            if (!$this->an) {
                return new Response(502, '');
            }
            self::assertTrue($this->portal->klingel($koerper, $kopf['X-MuLink-Time'], $kopf['X-MuLink-Signature']));
            self::assertFalse($this->portal->klingel($koerper . ' ', $kopf['X-MuLink-Time'], $kopf['X-MuLink-Signature']));
            $this->geklingelt++;

            return new Response(204, '');
        };
        $this->w->network->services[self::PORTAL . 'client'] = fn (): Response => Response::json($this->portal->dienst());
        // Dieses Dokument liefert im Betrieb die Hülle aus.
        $this->w->network->static["https://{$this->merow->address}/.well-known/openid-configuration"] = Response::json($this->a->login()->metadata($this->merow));
    }

    protected function tearDown(): void
    {
        \array_map(\unlink(...), \glob($this->ordner . '/*') ?: []);
        \rmdir($this->ordner);
    }

    /** @param array<string, string> $kopf @return array{int, string} */
    private function rufe(string $methode, string $ziel, string $koerper, array $kopf): array
    {
        self::assertStringStartsWith('https://', $ziel);
        try {
            $antwort = $this->w->network->send($methode, $ziel, $koerper, $kopf);
        } catch (ProtocolError) {
            throw new \Stoerung('Der Server deines Staates ist nicht erreichbar.');
        }

        return [$antwort->status, $antwort->body];
    }

    private function neuerBuerger(string $name = 'Ina Falk', string $figur = ''): string
    {
        return $this->portal->buergerAnlegen($name, '1990-04-12', 'Merow Hafen', $figur)['nummer'];
    }

    private function in(int $jahre): string
    {
        return \gmdate('Y-m-d', $this->w->clock->now() + $jahre * 365 * 86400);
    }

    private function browser(): Browser
    {
        return new Browser($this->a, $this->merow, new TestSession('konto-ina falk'));
    }

    /** @return array<string, mixed> der einzige Ausweis dieses Bürgers im Portal */
    private function ausweis(string $buerger): array
    {
        return $this->portal->ausweise($buerger)[0];
    }

    /** So sieht Sorben den Ausweis, den jemand vorzeigt. */
    private function pruefung(string $kennung): string
    {
        $ergebnis = $this->b->credentials()->verify($this->sorben, $this->a->credentials()->get($this->merow, $kennung, 'issued')['jws']);
        self::assertTrue($ergebnis['authentic']);

        return $ergebnis['status'];
    }

    private function visum(): string
    {
        return $this->b->cases()->open($this->sorben, Actor::figure($this->milan), 'visa.application', $this->milan->id, ['authority' => [$this->b->entities()->resolve($this->amt->address)->id]], ['purpose' => 'Hafenfest', 'arrival' => '2027-06-01'])->id;
    }

    private function standInSorben(string $antrag): string
    {
        return $this->b->cases()->get($this->sorben, $antrag)->status;
    }

    public function testFromFirstCitizenToOutageAndReturn(): void
    {
        // Das Amt legt eine Bürgerin an und stellt einen Ausweis aus. Draußen gilt er erst, wenn sie zugestimmt hat.
        $nummer = $this->neuerBuerger('Ina Falk', $this->ina->address);
        $karte = $this->portal->ausweisAusstellen($nummer, 'identity', $this->in(5));
        self::assertTrue($this->portal->abgleich());
        self::assertSame(['asked', 0], [$this->portal->buerger($nummer)['verknuepfung'], $this->ausweis($nummer)['gemeldet']]);
        $ina = $this->browser();
        $ina->get('figuren/' . $this->ina->id);
        $ina->submit('Zustimmen');
        $this->w->run();
        self::assertSame(1, $this->geklingelt);
        $this->portal->abgleich();
        self::assertSame('linked', $this->portal->buerger($nummer)['verknuepfung']);

        // Der Ausweis liegt bei der Figur. Geburtstag und Wohnort sind im Portal geblieben.
        $nachweise = $this->a->credentials()->list($this->merow, 'held', [$this->ina->id]);
        self::assertCount(1, $nachweise);
        $kennung = $this->ausweis($nummer)['kennung'];
        self::assertSame($kennung, $nachweise[0]['id']);
        $jws = $this->a->credentials()->get($this->merow, $kennung, 'issued')['jws'];
        $inhalt = \json_decode((string)\base64_decode(\strtr(\explode('.', $jws)[1], '-_', '+/'), true), true);
        self::assertSame(['fullName' => 'Ina Falk', 'number' => $karte], $inhalt['claims']);
        self::assertStringNotContainsString('1990', \json_encode($inhalt, \JSON_THROW_ON_ERROR));
        self::assertSame('valid', $this->pruefung($kennung));

        // Aussetzen, freigeben, umbenennen, widerrufen: Sorben sieht jedes Mal den Stand des Portals.
        $this->portal->ausweisStand($karte, 'suspended', 'Verloren gemeldet');
        $this->portal->abgleich();
        self::assertSame('suspended', $this->pruefung($kennung));
        $this->portal->ausweisStand($karte, 'valid');
        $this->portal->abgleich();
        self::assertSame('valid', $this->pruefung($kennung));
        $this->portal->buergerAendern($nummer, 'Ina Brandt', 'Merow Hafen');
        $this->portal->abgleich();
        $neu = $this->ausweis($nummer)['kennung'];
        self::assertSame(['revoked', 'valid'], [$this->pruefung($kennung), $this->pruefung($neu)]);
        $this->portal->ausweisStand($karte, 'revoked', 'Eingezogen');
        $this->portal->abgleich();
        self::assertSame('revoked', $this->pruefung($neu));
        self::assertSame(['kontakt' => $this->w->clock->now(), 'stoerung' => '', 'offen' => 0], $this->portal->lage());

        // Ein Visumsantrag aus Sorben. Entschieden wird im Portal.
        $antrag = $this->visum();
        $this->w->run();
        $this->portal->abgleich();
        $offen = $this->portal->antraege()[0];
        self::assertSame([$antrag, 1, 'Milan Horn', 'Hafenfest', '01.06.2027', 'Eingereicht'], [$offen['id'], $offen['offen'], $offen['vorgang']['parties']['applicant'][0]['name'], $offen['angaben']['Zweck der Reise'], $offen['angaben']['Geplante Einreise'], $offen['stand']]);
        $this->portal->entscheiden($antrag, 'grant', ['validFrom' => '2027-06-01', 'validUntil' => '2027-06-20'], $offen['seq']);
        $this->portal->abgleich();
        $this->w->run();
        self::assertSame('granted', $this->standInSorben($antrag));
        $visum = $this->b->credentials()->list($this->sorben, 'held', [$this->milan->id]);
        self::assertSame(['visa', 'valid'], [$visum[0]['kind'], $visum[0]['status']]);
        self::assertSame(['Erteilt', 0], [$this->portal->antrag($antrag)['stand'], $this->portal->antrag($antrag)['offen']]);

        // Das Portal fällt aus. In µLink bleibt der letzte Stand, neue Anträge warten, der Betreiber sieht die Störung.
        $zweite = $this->portal->ausweisAusstellen($nummer, 'passport', $this->in(10));
        $this->portal->abgleich();
        $pass = $this->portal->ausweise($nummer)[0];
        self::assertSame($zweite, $pass['nummer']);
        $this->an = false;
        $wartet = $this->visum();
        for ($i = 0; $i < 8; $i++) {
            $this->w->clock->advance(3600);
            $this->w->run(1);
        }
        self::assertSame(['valid', 'submitted'], [$this->pruefung($pass['kennung']), $this->standInSorben($wartet)]);
        self::assertContains('„Bürgerportal“ ist nicht erreichbar', \array_column($this->a->alerts()->all($this->merow), 'title'));

        // Es kommt zurück und macht dort weiter, wo es aufgehört hat.
        $this->an = true;
        self::assertTrue($this->portal->abgleich());
        $this->portal->entscheiden($wartet, 'refuse', ['reason' => 'Das Fest fällt aus.'], $this->portal->antrag($wartet)['seq']);
        $this->portal->abgleich();
        $this->w->run();
        self::assertSame('refused', $this->standInSorben($wartet));
        self::assertNotContains('„Bürgerportal“ ist nicht erreichbar', \array_column($this->a->alerts()->all($this->merow), 'title'));
        self::assertSame([], $this->w->errors);
    }

    /** Ist µLink weg, arbeitet das Amt weiter. Danach geht alles genau einmal hinaus. */
    public function testOfficeKeepsWorkingWithoutMuLink(): void
    {
        $nummer = $this->neuerBuerger();
        $this->a->portals()->assign($this->merow, $this->amt, 'Bürgerportal', [[$nummer, $this->ina]]);
        $karte = $this->portal->ausweisAusstellen($nummer, 'identity', $this->in(5));
        $antrag = $this->visum();
        $this->w->run();
        self::assertTrue($this->portal->abgleich());
        $this->w->network->down['merow.example'] = true;
        $this->portal->ausweisStand($karte, 'suspended', 'Verloren');
        $this->portal->entscheiden($antrag, 'grant', ['validFrom' => '2027-06-01', 'validUntil' => '2027-06-20'], 1);
        self::assertFalse($this->portal->abgleich());
        self::assertSame(['Der Server deines Staates ist nicht erreichbar.', 2], [$this->portal->lage()['stoerung'], $this->portal->lage()['offen']]);
        $this->w->network->down = [];

        // Antworten gehen verloren, nachdem µLink den Aufruf schon verarbeitet hat.
        for ($i = 0; $i < 6; $i++) {
            $this->w->network->loseResponses['merow.example'] = 1;
            $this->portal->abgleich();
            $this->w->network->loseResponses = [];
            $this->portal->abgleich();
        }
        self::assertSame(['', 0], [$this->portal->lage()['stoerung'], $this->portal->lage()['offen']]);
        self::assertSame('suspended', $this->pruefung($this->ausweis($nummer)['kennung']));
        self::assertCount(1, $this->a->credentials()->list($this->merow, 'held', [$this->ina->id]));
        $this->w->run();
        self::assertSame('granted', $this->standInSorben($antrag));
        self::assertCount(1, $this->b->credentials()->list($this->sorben, 'held', [$this->milan->id]));
        self::assertSame([], $this->w->errors);
    }

    /** Wer sich im Portal schon angemeldet hat, verknüpft seine Figur selbst und meldet sich später mit ihr an. */
    public function testLoginWithTheFigure(): void
    {
        ['nummer' => $nummer, 'kennwort' => $kennwort] = $this->portal->buergerAnlegen('Ina Falk', '1990-04-12', 'Merow Hafen');
        self::assertTrue($this->portal->anmelden($nummer, $kennwort));
        self::assertFalse($this->portal->anmelden($nummer, 'falsch'));

        $beginn = $this->portal->anmeldungBeginnen();
        $figur = $this->portal->anmeldungAbschliessen($this->freigabe($beginn['url']), $beginn['gemerkt']);
        self::assertSame([$this->ina->id, 'Ina Falk'], [$figur['sub'], $figur['name']]);
        self::assertNull($this->portal->buergerDerFigur($figur['sub']), 'Noch kennt das Portal diese Figur nicht.');
        $this->portal->verknuepfen($nummer, $figur['ausweis']);
        self::assertSame(['linked', $this->ina->address], [$this->portal->buerger($nummer)['verknuepfung'], $this->portal->buerger($nummer)['figur']]);
        self::assertSame($nummer, $this->portal->buergerDerFigur($figur['sub']));

        // Untergeschobene Antworten: fremder Browser, falscher Staat, falsche Nonce, derselbe Code noch einmal, Abbruch.
        $beginn = $this->portal->anmeldungBeginnen();
        $antwort = $this->freigabe($beginn['url']);
        $faelle = [
            [$antwort, []], [$antwort, ['state' => 'x'] + $beginn['gemerkt']], [['iss' => 'https://sorben.example'] + $antwort, $beginn['gemerkt']], [['state' => ['x']] + $antwort, $beginn['gemerkt']],
            [$antwort, ['nonce' => 'x'] + $beginn['gemerkt']], [$antwort, $beginn['gemerkt']], [['error' => 'access_denied'] + \array_diff_key($antwort, ['code' => 1]), $beginn['gemerkt']],
        ];
        foreach ($faelle as $i => [$anfrage, $gemerkt]) {
            try {
                $this->portal->anmeldungAbschliessen($anfrage, $gemerkt);
                self::fail("Fall {$i} hätte scheitern müssen.");
            } catch (\InvalidArgumentException | \Ablehnung) {
                self::addToAssertionCount(1);
            }
        }
        for ($i = 0; $i < 4; $i++) {
            $this->portal->anmelden($nummer, 'geraten');
        }
        $this->expectExceptionMessage('Zu viele Versuche');
        $this->portal->anmelden($nummer, $kennwort);
    }

    /** Im Forum von WoltLab steht der Weg zur Freigabe schon hinter einem Fragezeichen. */
    public function testLoginAddressMayAlreadyCarryAQuery(): void
    {
        $ort = "https://{$this->merow->address}/.well-known/openid-configuration";
        $angaben = $this->a->login()->metadata($this->merow);
        foreach (['https://merow.example/freigabe' => 'https://merow.example/freigabe?response_type=code&', 'https://merow.example/index.php?mulink/freigabe/' => 'https://merow.example/index.php?mulink/freigabe/&response_type=code&'] as $adresse => $anfang) {
            $this->w->network->static[$ort] = Response::json(['authorization_endpoint' => $adresse] + $angaben);
            self::assertStringStartsWith($anfang, $this->portal->anmeldungBeginnen()['url']);
        }
    }

    /** Ina gibt die Anmeldung in µLink frei. @return array<string, string> Parameter des Rücksprungs */
    private function freigabe(string $url): array
    {
        \parse_str((string)\parse_url($url, \PHP_URL_QUERY), $anfrage);
        $ina = $this->browser();
        $ina->get('anmeldung/freigabe', $anfrage);
        self::assertStringContainsString('eigenes Portal', $ina->html);
        $ina->submit('Freigeben und anmelden');
        $ziel = $ina->response?->headers['Location'] ?? '';
        self::assertStringStartsWith(self::PORTAL . 'zurueck?', $ziel);
        \parse_str((string)\parse_url($ziel, \PHP_URL_QUERY), $antwort);

        return $antwort;
    }

    public function testFirstSyncOfManyCitizens(): void
    {
        $paare = [];
        for ($i = 1; $i <= 230; $i++) {
            // Der Bestand ist schon da. 230 Kennwörter zu berechnen, dauert nur unnötig lange.
            $nummer = "N-{$i}";
            $this->db->prepare("INSERT INTO buerger (nummer, name, geboren, wohnort, kennwort) VALUES (?, ?, '1990-04-12', 'Merow Hafen', '')")->execute([$nummer, "Person {$i}"]);
            $this->portal->ausweisAusstellen($nummer, 'identity', $this->in(5));
            $paare[] = [$nummer, $this->a->entities()->create($this->merow, 'person', "Person {$i}")];
        }
        self::assertSame([], $this->a->portals()->assign($this->merow, $this->amt, 'Bürgerportal', $paare));
        self::assertTrue($this->portal->abgleich());
        self::assertSame(0, $this->portal->lage()['offen']);
        $status = \array_count_values(\array_map(fn (array $p): string => $this->ausweis($p[0])['kennung'] === '' ? 'fehlt' : 'da', $paare));
        self::assertSame(['da' => 230], $status);
        $vorher = \count($this->w->network->log);
        self::assertTrue($this->portal->abgleich());
        self::assertSame(1, \count($this->w->network->log) - $vorher, 'Ohne Änderung fragt das Portal nur einmal nach Meldungen.');
    }

    public function testFigureChanges(): void
    {
        $nummer = $this->neuerBuerger();
        $this->a->portals()->assign($this->merow, $this->amt, 'Bürgerportal', [[$nummer, $this->ina]]);
        $this->portal->ausweisAusstellen($nummer, 'identity', $this->in(5));
        $this->portal->abgleich();
        $alt = $this->ausweis($nummer)['kennung'];
        $this->a->entities()->update($this->ina, 'Ina Sommer', [], true);
        $this->a->entities()->setStatus($this->ina, 'retired');
        $this->portal->abgleich();
        $b = $this->portal->buerger($nummer);
        self::assertSame(['Ina Falk', 'Ina Sommer', 'retired'], [$b['name'], $b['figur_name'], $b['figur_stand']], 'Den Namen im Portal ändert nur das Amt.');

        // Die Spielerin hat eine neue Figur. Der Ausweis zieht um, der alte gilt nicht mehr.
        $this->portal->figurLoesen($nummer);
        $this->portal->abgleich();
        self::assertSame('ended', $this->portal->buerger($nummer)['verknuepfung']);
        $neu = World::figure($this->a, $this->merow, 'Ina Neu', 'konto-ina falk');
        $this->portal->figurFragen($nummer, $neu->address);
        $this->portal->abgleich();
        $this->a->portals()->answer($this->merow, $neu, $this->a->portals()->ofFigure($neu->id)[0]['id'], true);
        $this->portal->abgleich();
        self::assertSame(['revoked', 'valid'], [$this->pruefung($alt), $this->pruefung($this->ausweis($nummer)['kennung'])]);
        self::assertSame([$this->ausweis($nummer)['kennung']], \array_column($this->a->credentials()->list($this->merow, 'held', [$neu->id]), 'id'));

        // Ein Tippfehler in der Adresse fällt beim Bürger auf, nicht im ganzen Abgleich.
        $anderer = $this->neuerBuerger('Jon Beck', 'jon.bekc@merow.example');
        self::assertTrue($this->portal->abgleich());
        self::assertSame('Diese Figur gibt es hier nicht.', $this->portal->buerger($anderer)['fehler']);
    }

    /** Auch die eigenen Leute können einen Antrag stellen. Zurückziehen dürfen nur sie selbst. */
    public function testOnlyTheOfficesOwnSteps(): void
    {
        $id = $this->a->cases()->open($this->merow, Actor::figure($this->ina), 'visa.application', $this->ina->id, ['authority' => [$this->amt->id]], ['purpose' => 'Test', 'arrival' => '2027-06-01'])->id;
        $this->portal->abgleich();
        self::assertSame(['ask', 'grant', 'refuse'], \array_column($this->portal->antrag($id)['vorgang']['actions'], 'action'));
        $this->expectExceptionMessage('Diese Entscheidung ist gerade nicht möglich.');
        $this->portal->entscheiden($id, 'withdraw', [], 1);
    }

    /** Der Antragsteller zieht zurück, während die Entscheidung noch unterwegs ist. */
    public function testDecisionMeetsWithdrawnApplication(): void
    {
        $antrag = $this->visum();
        $this->w->run();
        $this->portal->abgleich();
        $this->portal->entscheiden($antrag, 'grant', ['validFrom' => '2027-06-01', 'validUntil' => '2027-06-20'], 1);
        $this->b->cases()->act($this->sorben, $antrag, Actor::figure($this->milan), $this->milan->id, 'withdraw');
        $this->w->run();
        self::assertTrue($this->portal->abgleich());
        $a = $this->portal->antrag($antrag);
        self::assertSame(['Zurückgezogen', 0, null], [$a['stand'], $a['offen'], $a['entscheidung']]);
        self::assertNotSame('', $a['fehler']);
        self::assertSame('withdrawn', $this->standInSorben($antrag));
        $this->expectExceptionMessage('Der Antrag hat sich inzwischen geändert');
        $this->portal->entscheiden($antrag, 'grant', [], 1);
    }

    /** Die Seiten laufen auf einem echten Server. µLink ist dabei nicht erreichbar, das Amt arbeitet trotzdem. */
    public function testWebPages(): void
    {
        $platz = \stream_socket_server('tcp://127.0.0.1:0');
        $adresse = 'http://' . \stream_socket_get_name($platz, false) . '/index.php';
        \fclose($platz);
        $datei = $this->ordner . '/einstellungen.json';
        \file_put_contents($datei, \json_encode(['adresse' => $adresse, 'datenbank' => 'web.sqlite', 'kennwortAmt' => \password_hash('hafen', \PASSWORD_BCRYPT, ['cost' => 4]), 'schnittstelle' => 'http://127.0.0.1:9/api'] + \json_decode((string)\file_get_contents(\dirname(__DIR__) . '/einstellungen-beispiel.json'), true), \JSON_THROW_ON_ERROR));
        $server = \proc_open([\PHP_BINARY, '-S', \substr($adresse, 7, -10), '-t', \dirname(__DIR__) . '/web'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', $this->ordner . '/server.log', 'w']], $rohre, null, ['PORTAL_EINSTELLUNGEN' => $datei] + \getenv());
        self::assertIsResource($server);
        try {
            $keks = '';
            $rufe = static function (string $seite, ?array $felder = null) use ($adresse, &$keks): string {
                $strom = @\fopen("{$adresse}/{$seite}", 'r', false, \stream_context_create(['http' => ['method' => $felder === null ? 'GET' : 'POST', 'header' => "Cookie: {$keks}\r\nContent-Type: application/x-www-form-urlencoded\r\n", 'content' => \http_build_query($felder ?? []), 'follow_location' => 0, 'ignore_errors' => true]]));
                if ($strom === false) {
                    return '';
                }
                foreach (\stream_get_meta_data($strom)['wrapper_data'] as $zeile) {
                    $keks = \preg_match('/^Set-Cookie: ([^;]+)/i', $zeile, $m) === 1 ? $m[1] : $keks;
                    $ziel = \preg_match('/^Location: (.+)$/i', $zeile, $m) === 1 ? $m[1] : ($ziel ?? '');
                }

                return $ziel . "\n" . \stream_get_contents($strom);
            };
            for ($i = 0; $i < 50 && ($start = $rufe('')) === ''; $i++) {
                \usleep(100000);
            }
            $schutz = static fn (string $html): array => ['schutz' => \preg_match('/name="schutz" value="([0-9a-f]+)"/', $html, $m) === 1 ? $m[1] : ''];
            self::assertStringContainsString('Mit Figur anmelden', $start);
            self::assertStringContainsString('Hier arbeitet das Bürgeramt', $rufe('amt'));
            self::assertStringContainsString('zu lange offen', $rufe('anmelden-amt', ['kennwort' => 'hafen']));
            self::assertStringContainsString('Das Kennwort stimmt nicht', $rufe('anmelden-amt', ['kennwort' => 'falsch'] + $schutz($start)));
            self::assertStringStartsWith("{$adresse}/amt\n", $rufe('anmelden-amt', ['kennwort' => 'hafen'] + $schutz($start)));
            $liste = $rufe('amt');
            self::assertStringContainsString('Noch kein Abgleich', $liste);
            $ziel = \explode("\n", $rufe('amt/neu', ['name' => '<b>Ina</b> Falk', 'geboren' => '1990-04-12', 'wohnort' => 'Merow Hafen', 'figur' => ''] + $schutz($liste)))[0];
            self::assertStringEndsWith('amt/buerger?nummer=B-00001', $ziel);
            $seite = $rufe('amt/buerger?nummer=B-00001');
            self::assertStringContainsString('&lt;b&gt;Ina&lt;/b&gt; Falk', $seite);
            self::assertStringNotContainsString('<b>Ina', $seite);
            self::assertSame(1, \preg_match('/Kennwort ([0-9a-f]{10})\./', $seite, $kennwort));
            $rufe('amt/ausweis', ['buerger' => 'B-00001', 'art' => 'identity', 'bis' => '2099-01-01'] + $schutz($seite));
            self::assertStringContainsString('noch nicht weitergegeben', $rufe('amt/buerger?nummer=B-00001'));
            self::assertStringContainsString('µLink ist gerade nicht verbunden', $rufe('amt'));
            self::assertStringContainsString('Es liegt nichts vor', $rufe('amt/antraege'));
            $rufe('abmelden', $schutz($seite));
            self::assertStringStartsWith("{$adresse}/ich\n", $rufe('anmelden', ['nummer' => 'B-00001', 'kennwort' => $kennwort[1]] + $schutz($rufe(''))));
            self::assertStringContainsString('PA-00001', $rufe('ich'));
            self::assertStringContainsString('Melde dich dafür als Mitarbeiter an', $rufe('amt/buerger?nummer=B-00001'));
            self::assertSame("{$adresse}/client", \json_decode($rufe('client'), true)['client_id']);
            $rufe('meldung', ['x' => 1]);
            self::assertStringNotContainsString('Warning', (string)\file_get_contents($this->ordner . '/server.log'));
            self::assertStringNotContainsString('Fatal', (string)\file_get_contents($this->ordner . '/server.log'));
        } finally {
            \proc_terminate($server);
            \proc_close($server);
        }
    }
}
