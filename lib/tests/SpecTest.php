<?php

declare(strict_types=1);

namespace MuLink\Tests;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use MuLink\Cases\Definition;
use MuLink\Cases\Fields;
use MuLink\Crypto\Jws;
use MuLink\Crypto\KeyLog;
use MuLink\Federation\Address;
use MuLink\Identity\Actor;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../scripts/build-examples.php';

/** Spezifikation, Schemas, Beispiele und Bibliothek sagen dasselbe. */
final class SpecTest extends TestCase
{
    private const SPEC = __DIR__ . '/../../spec';

    private const BASE = 'https://schemas.invalid/';

    private const PAYLOADS = [
        Jws::KEYS => 'key-entry', Jws::PROFILE => 'profile', Jws::ENTITY => 'entity', Jws::MESSAGE => 'message', Jws::RECEIPT => 'receipt', Jws::STEP => 'step', Jws::ENTRY => 'entry',
        Jws::EVENT => 'event', Jws::CREDENTIAL => 'credential', Jws::STATUS => 'credential-status', 'JWT' => 'id-token',
    ];

    private static ?Validator $validator = null;

    /** @var array<string, int> */
    private array $seen = [];

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            self::$validator = new Validator();
            self::$validator->resolver()->registerPrefix(self::BASE, self::SPEC . '/schemas');
        }

        return self::$validator;
    }

    /** @return string leer, wenn der Wert passt */
    private static function problem(mixed $value, string $schema): string
    {
        [$file, $part] = \explode('#', $schema . '#');
        $error = self::validator()->validate($value, self::BASE . $file . '.schema.json' . ($part === '' ? '' : '#/$defs/' . $part))->error();

        return $error === null ? '' : Codec::json((new ErrorFormatter())->format($error, false));
    }

    private function assertMatches(mixed $value, string $schema, string $where): void
    {
        self::assertSame('', self::problem($value, $schema), "{$where} passt nicht zu {$schema}.");
        $this->seen[$schema] = ($this->seen[$schema] ?? 0) + 1;
    }

    private static function json(string $text): mixed
    {
        return \json_decode($text, false, 64, \JSON_THROW_ON_ERROR);
    }

    /** Prüft ein JWS und alles, was darin steckt. */
    private function checkJws(string $compact, string $where): \stdClass
    {
        [$head, $body] = \explode('.', $compact);
        $header = self::json(Codec::unb64($head));
        $payload = self::json(Codec::unb64($body));
        $this->assertMatches($compact, 'common#jws', $where);
        $this->assertMatches($header, 'jws-header', "{$where}, Kopf");
        $this->assertMatches($payload, self::PAYLOADS[$header->typ], "{$where}, {$header->typ}");
        $this->checkInside($payload, $where);

        return $payload;
    }

    private function checkInside(mixed $value, string $where): void
    {
        if (\is_string($value) && \preg_match('/^eyJ[\w-]+\.[\w-]+\.[\w-]+$/', $value) === 1) {
            $this->checkJws($value, $where);
        } elseif (\is_array($value) || \is_object($value)) {
            foreach ((array)$value as $key => $item) {
                $this->checkInside($item, "{$where}.{$key}");
            }
        }
    }

    /** Nachricht und Quittung: Das Ergebnis muss zum Nachrichtentyp passen. */
    private function checkReceipt(\stdClass $message, \stdClass $receipt, string $where): void
    {
        $schema = $receipt->status === 'accepted' ? $message->type : ($receipt->error->code === 'conflict' && $message->type === 'case.step' && isset($receipt->result->entries) ? 'case.step.conflict' : null);
        if ($schema !== null) {
            $this->assertMatches($receipt->result, 'receipt#' . $schema, "{$where}, Ergebnis zu {$message->type}");
        }
    }

    /** @return array<string, mixed> */
    private static function example(string $name): array
    {
        return Codec::object((string)\file_get_contents(self::SPEC . "/examples/{$name}.json"));
    }

    public function testExamplesComeFromTheScript(): void
    {
        $files = (new \ExampleBuilder())->files();
        foreach ($files as $name => $content) {
            self::assertStringEqualsFile(self::SPEC . "/examples/{$name}", $content, "Bitte php scripts/build-examples.php aufrufen: {$name}");
        }
        self::assertSame([], \array_diff(\array_map('basename', \glob(self::SPEC . '/examples/*.json') ?: []), \array_keys($files)));
    }

    public function testExamplesMatchTheSchemas(): void
    {
        foreach (['verbindung', 'visum', 'vertrag', 'wertpapierauftrag', 'post', 'ereignis', 'anmeldung'] as $name) {
            foreach (self::json((string)\file_get_contents(self::SPEC . "/examples/{$name}.json"))->exchanges as $i => $x) {
                $this->checkExchange($x, "{$name}.json, Austausch {$i}");
            }
        }
        foreach (self::json((string)\file_get_contents(self::SPEC . '/examples/fehler.json'))->cases as $case) {
            $answer = self::json($case->response->body);
            if (isset($answer->error)) {
                $this->assertMatches($answer, 'responses#error', $case->name);
                $error = $answer->error;
            } else {
                $error = $this->checkJws($answer->receipt, $case->name)->error ?? null;
            }
            self::assertSame($case->expected->code, $error->code ?? null, $case->name);
            self::assertSame($case->expected->signed, isset($answer->receipt), $case->name);
            self::assertSame($case->expected->status, $case->response->status, $case->name);
        }
        foreach (['beleg-visum', 'beleg-post'] as $name) {
            $file = self::json((string)\file_get_contents(self::SPEC . "/examples/{$name}.json"));
            $this->assertMatches($file, 'evidence', $name);
            $this->checkInside($file, $name);
        }
        $this->checkInside(self::json((string)\file_get_contents(self::SPEC . '/examples/schluessel.json')), 'schluessel.json');
        $this->checkInside(self::json((string)\file_get_contents(self::SPEC . '/examples/schluesselwechsel.json'))->keyLog, 'schluesselwechsel.json');
        $this->assertMatches(self::json((string)\file_get_contents(self::SPEC . '/examples/anmeldung.json'))->clientMetadata, 'client-metadata', 'anmeldung.json');
        foreach (self::PAYLOADS as $schema) {
            self::assertArrayHasKey($schema, $this->seen, "Kein Beispiel zeigt {$schema}.");
        }
    }

    private function checkExchange(\stdClass $x, string $where): void
    {
        $answer = self::json($x->response->body);
        $endpoint = \basename((string)\parse_url($x->request->url, \PHP_URL_PATH), '.json');
        if ($endpoint === 'inbox') {
            $message = $this->checkJws(self::json($x->request->body)->message, $where);
            $this->assertMatches($answer, 'responses#receipt', $where);
            $this->checkReceipt($message, $this->checkJws($answer->receipt, $where), $where);
        } elseif ($endpoint === 'mulink') {
            $this->assertMatches($answer, 'host-document', $where);
            $this->checkInside($answer, $where);
        } elseif ($endpoint === 'token') {
            $this->checkJws($answer->id_token, $where);
        } else {
            $this->assertMatches($answer, 'responses#' . ($endpoint === 'entities' && isset($answer->entity) ? 'entity' : $endpoint), $where);
            $this->checkInside($answer, $where);
        }
    }

    public function testCaseTypesMatchTheSchema(): void
    {
        $schema = self::json((string)\file_get_contents(self::SPEC . '/schemas/case-type.schema.json'));
        $known = static fn (string $part): array => \array_keys((array)$schema->{'$defs'}->{$part}->properties);
        $only = static function (object $value, array $keys, string $where): void {
            self::assertSame([], \array_diff(\array_keys((array)$value), $keys), "{$where} enthält Schlüssel, die der Standard nicht kennt.");
        };
        $files = \glob(self::SPEC . '/types/*.json') ?: [];
        self::assertNotSame([], $files);
        foreach ($files as $file) {
            $name = \basename($file, '.json');
            $type = self::json((string)\file_get_contents($file));
            $this->assertMatches($type, 'case-type', $name);
            self::assertSame($name, $type->type);
            self::assertSame($name, Definition::from(Codec::object((string)\file_get_contents($file)))->type());
            $only($type, \array_keys((array)$schema->properties), $name);
            foreach (['role' => $type->roles, 'state' => $type->states, 'action' => $type->actions] as $part => $items) {
                foreach ((array)$items as $key => $item) {
                    $only($item, $known($part), "{$name}.{$key}");
                    foreach ($item->fields ?? [] as $field) {
                        $only($field, $known('field'), "{$name}.{$key}.{$field->name}");
                    }
                }
            }
        }
        $chapter = (string)\file_get_contents(self::SPEC . '/12-vorgangsarten.md');
        self::assertSame(\TypeOverview::fill($chapter, self::SPEC . '/types'), $chapter, 'Bitte „php scripts/build-examples.php“ aufrufen: Kapitel 12 passt nicht zu spec/types.');
    }

    public function testRealTrafficMatchesTheSchemas(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $c = $w->node('delmara.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $dc = $w->state('', 'Delmara', $c);
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $amt = World::office($b, $sb, 'Einwanderungsamt', 'Beamter', $milan, ['*']);
        $w->connect($a, $na, $b, $sb);
        $c->peers()->request($dc, $sb->address, 'Hallo');
        $b->peers()->decline($sb, $dc->id, 'Zurzeit nicht');
        $w->run();
        $operator = Actor::system();

        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$amt->id]], [
            'purpose' => 'Urlaub', 'arrival' => '2027-02-10', 'documents' => [['name' => 'pass.txt', 'mediaType' => 'text/plain', 'digest' => Codec::digest('Pass'), 'content' => \base64_encode('Pass')]],
        ]);
        $b->cases()->act($sb, $case->id, Actor::figure($milan), $amt->id, 'grant', ['validFrom' => '2027-02-10', 'validUntil' => '2027-03-10']);
        $w->run();
        $b->cases()->act($sb, $case->id, Actor::figure($milan), $amt->id, 'revoke', ['reason' => 'Irrtum']);
        $treaty = $a->cases()->open($na, $operator, 'treaty', $na->entityId(), ['party' => [$na->entityId(), $sb->entityId()]], ['name' => 'Freundschaft', 'text' => 'Frieden.']);
        $w->run();
        $b->cases()->act($sb, $treaty->id, $operator, $sb->entityId(), 'agree');
        $a->mailbox()->send($na, Actor::figure($clara), $clara, [$milan, $amt], 'Gruß', 'Hallo');
        $b->mailbox()->send($sb, Actor::figure($milan), $amt, [$clara], 'Bescheid', 'Hallo');
        $b->credentials()->issue($sb, Actor::figure($milan), $amt, $clara, 'certificate', 'Urkunde', ['Verdienst' => 'Fischerei']);
        $b->events()->publish($sb, $operator, $b->entities()->local($sb->entityId()), 'news.article', 'Neues', 'Kurz');
        $b->diplomacy()->declare($sb, $operator, $na->id, 'recognized', 'Gute Nachbarn');
        $w->run(3, 60);
        $a->events()->unsubscribe($na, $sb->id, 'news.*');
        $a->cases()->requestSync($na, $a->cases()->get($na, $case->id));
        $a->cases()->reconcile($na, $sb->id);
        $a->states()->rotateKey($na, true);
        $w->run(3, 60);
        $a->peers()->end($na, $sb->id, 'Bis bald');
        $w->run();
        self::assertSame([], $w->errors);

        $types = [];
        foreach ($w->nodes as $node) {
            foreach ($node->db->all("SELECT jws, receipt, status FROM {message} WHERE direction = 'out'") as $row) {
                $message = $this->checkJws($row['jws'], 'Nachricht');
                $types[$message->type] = true;
                self::assertContains($row['status'], ['delivered', 'cancelled'], "{$message->type} kam nicht an.");
                if ($row['receipt'] !== null) {
                    $this->checkReceipt($message, $this->checkJws($row['receipt'], "Quittung zu {$message->type}"), $message->type);
                }
            }
            $state = \array_values($node->states()->all())[0];
            $request = static fn (string $endpoint, array $query = []): \stdClass => self::json($node->endpoint()->handle($state, $endpoint, new \MuLink\Http\Request('GET', '/', $query))->body);
            $this->assertMatches(self::json($node->endpoint()->wellKnown()->body), 'host-document', 'Hostdokument');
            $this->checkJws($node->states()->profileJws($state), 'Profil');
            foreach (['entities', 'events', 'services', 'registers', 'definitions', 'jwks'] as $endpoint) {
                $answer = $request($endpoint);
                $this->assertMatches($answer, 'responses#' . $endpoint, $endpoint);
                $this->checkInside($answer, $endpoint);
            }
            $this->assertMatches(self::json(Codec::json($node->login()->clientDocument($state))), 'client-metadata', 'Dienstbeschreibung');
        }
        foreach ([[$a, $na], [$b, $sb]] as [$node, $state]) {
            $file = self::json(Codec::json($node->cases()->evidence($state, $case->id)));
            $this->assertMatches($file, 'evidence', 'Beleg');
            $this->checkInside($file, 'Beleg');
        }
        $spec = self::json((string)\file_get_contents(self::SPEC . '/schemas/message.schema.json'));
        $all = \array_filter(\array_keys((array)$spec->{'$defs'}), static fn (string $t): bool => \str_contains($t, '.'));
        self::assertSame([], \array_values(\array_diff($all, \array_keys($types))), 'Diese Nachrichten kamen im Ablauf nicht vor.');
        self::assertSame([], \array_values(\array_diff($a->messenger()->types(), $all)), 'Diese Nachrichten fehlen im Schema.');
    }

    public function testExampleEvidenceHoldsWithoutTheServers(): void
    {
        $w = new World();
        $node = $w->node('pruefer.example');
        $file = self::example('beleg-visum');
        $result = $node->evidence()->verify($file);
        self::assertSame([], $result['problems']);
        self::assertTrue($result['valid']);
        self::assertSame('revoked', $result['status']);
        self::assertCount(5, $result['steps']);
        self::assertSame(2, $result['receipts']);
        self::assertTrue($node->evidence()->verify(self::example('beleg-post'))['valid']);
        \array_splice($file['entries'], 1, 1);
        self::assertFalse($node->evidence()->verify($file)['valid']);
    }

    public function testIdTokenWorksWithACommonLibrary(): void
    {
        $file = self::example('anmeldung');
        $token = Codec::object($file['exchanges'][0]['response']['body'])['id_token'];
        $keys = JWK::parseKeySet(Codec::object($file['exchanges'][1]['response']['body']));
        JWT::$timestamp = Clock::parse($file['exchanges'][0]['time']);
        try {
            $claims = JWT::decode($token, $keys);
        } finally {
            JWT::$timestamp = null;
        }
        \parse_str((string)\parse_url($file['authorizationRequest'], \PHP_URL_QUERY), $request);
        \parse_str((string)\parse_url($file['authorizationResponse'], \PHP_URL_QUERY), $response);
        self::assertSame($file['issuerMetadata']['issuer'], $claims->iss);
        self::assertSame($claims->iss, $response['iss']);
        self::assertSame($request['nonce'], $claims->nonce);
        self::assertSame($request['client_id'], $claims->aud);
        self::assertSame($request['code_challenge'], Codec::b64(\hash('sha256', $file['codeVerifier'], true)));
    }

    public function testValuesInTheSchemasAndTheLibraryAgree(): void
    {
        $values = self::example('werte');
        foreach ($values['stateAddresses'] as ['result' => $result]) {
            if ($result !== null) {
                self::assertSame($result, Address::state($result));
                $this->assertMatches($result, 'common#stateAddress', $result);
            }
        }
        foreach ($values['times'] as ['input' => $input, 'result' => $result]) {
            // Ob es den Tag im Kalender gibt, kann ein Muster nicht prüfen.
            if ($result !== null || !\str_contains($input, '02-29')) {
                self::assertSame($result !== null, self::problem($input, 'common#time') === '', $input);
            }
        }
        foreach ($values['fields'] as $case) {
            $valid = false;
            try {
                Fields::check([$case['field']], ['wert' => $case['value']]);
                $valid = true;
            } catch (\MuLink\Support\ProtocolError) {
            }
            self::assertSame($case['valid'], $valid);
        }
        foreach (self::example('schluesselwechsel')['checks'] as $check) {
            $log = KeyLog::verify(self::example('schluesselwechsel')['state'], self::example('schluesselwechsel')['keyLog']);
            $code = 'ok';
            try {
                $log->check(Jws::parse($check['jws'], Jws::STATUS), Clock::parse($check['time']), $check['fresh']);
            } catch (\MuLink\Support\ProtocolError $e) {
                $code = $e->errorCode;
            }
            self::assertSame($check['result'], $code, $check['why']);
        }
    }

    public function testSchemasRejectBrokenContent(): void
    {
        $file = self::json((string)\file_get_contents(self::SPEC . '/examples/visum.json'));
        $message = self::json(Codec::unb64(\explode('.', self::json($file->exchanges[1]->request->body)->message)[1]));
        self::assertSame('', self::problem($message, 'message'));
        foreach (['id' => 'x', 'to' => 'mn_KLEIN', 'expires' => null, 'body' => (object)['step' => 5], 'mulink' => '2.0'] as $key => $value) {
            $wrong = clone $message;
            $wrong->{$key} = $value;
            self::assertNotSame('', self::problem($wrong, 'message'), $key);
        }
        $step = self::json(Codec::unb64(\explode('.', $message->body->step)[1]));
        unset($step->parties);
        self::assertNotSame('', self::problem($step, 'step'));
        // Unbekannte Felder sind erlaubt, sonst könnte der Standard nicht wachsen.
        $message->neu = ['x' => 1];
        self::assertSame('', self::problem($message, 'message'));
    }
}
