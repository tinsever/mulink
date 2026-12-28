<?php

declare(strict_types=1);

/**
 * Erzeugt die Beispiele in spec/examples.
 *
 * Schlüssel, Kennungen und Uhr stehen fest, deshalb entstehen bei jedem Lauf dieselben Bytes. Was ein Staat verschickt,
 * baut dieses Skript selbst. Was die Gegenseite antwortet, stammt von den echten Endpunkten der Bibliothek.
 *
 * Aufruf: php scripts/build-examples.php [--check]
 */

use MuLink\Cases\Cases;
use MuLink\Config;
use MuLink\Crypto\Jws;
use MuLink\Crypto\KeyLog;
use MuLink\Federation\Address;
use MuLink\Federation\State;
use MuLink\Http\Client;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Storage\PdoConnection;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Urls;

require_once dirname(__DIR__) . '/lib/vendor/autoload.php';

/** Netz der Beispiele: Es kennt nur die hinterlegten Dokumente, alles andere ist nicht erreichbar. */
final class ExampleNet implements Client
{
    /** @var array<string, string> */
    public array $documents = [];

    public function send(string $method, string $url, string $body = '', array $headers = [], int $maxBytes = 1048576): Response
    {
        if ($method === 'GET' && isset($this->documents[$url])) {
            return new Response(200, $this->documents[$url], ['Content-Type' => 'application/json']);
        }
        throw new ProtocolError('unavailable', 'Nicht Teil der Beispiele.');
    }
}

final class ExampleUrls implements Urls
{
    public function __construct(private readonly string $address)
    {
    }

    public function endpoint(string $name, State $state): string
    {
        return "https://{$this->address}/mulink/{$name}";
    }

    public function page(string $route, State $state, array $params = []): string
    {
        return Url::with("https://{$this->address}/" . $route, $params);
    }
}

/** Ein Staat der Beispiele mit festen Schlüsseln. */
final class ExampleState
{
    public readonly string $id;

    public readonly string $rootSecret;

    public readonly string $rootPublic;

    public readonly string $secret;

    public readonly string $public;

    public readonly string $keyEntry;

    public readonly string $profile;

    public ?Node $node = null;

    public function __construct(public readonly string $name, public readonly string $address, private readonly string $since, string $color, string $description)
    {
        $root = sodium_crypto_sign_seed_keypair(self::seed('root'));
        $key = sodium_crypto_sign_seed_keypair(self::seed('k1'));
        $this->rootSecret = sodium_crypto_sign_secretkey($root);
        $this->rootPublic = sodium_crypto_sign_publickey($root);
        $this->secret = sodium_crypto_sign_secretkey($key);
        $this->public = sodium_crypto_sign_publickey($key);
        $this->id = KeyLog::stateId($this->rootPublic);
        $this->keyEntry = KeyLog::entry($this->id, 0, $since, null, $this->rootPublic, [
            ['kid' => 'k1', 'public' => Codec::b64($this->public), 'status' => 'active', 'since' => $since],
        ], $this->rootSecret);
        $endpoints = [];
        foreach (['inbox', 'entities', 'events', 'status', 'services', 'registers', 'definitions', 'authorize', 'token', 'jwks'] as $endpoint) {
            $endpoints[$endpoint] = "https://{$address}/mulink/{$endpoint}";
        }
        $this->profile = $this->sign(Jws::PROFILE, [
            'mulink' => '1.0', 'id' => $this->id, 'revision' => 1, 'time' => $since, 'status' => 'active', 'address' => $address, 'name' => $name, 'description' => $description, 'language' => 'de', 'endpoints' => $endpoints,
            'capabilities' => [
                ['id' => 'mail', 'versions' => [1]], ['id' => 'events', 'versions' => [1]], ['id' => 'credentials', 'versions' => [1]], ['id' => 'login', 'versions' => [1]], ['id' => 'cases.generic', 'versions' => [1]],
                ['id' => 'visa.application', 'versions' => [1], 'title' => 'Visum'], ['id' => 'treaty', 'versions' => [1], 'title' => 'Vertrag'],
                ['id' => 'securities.order', 'versions' => [1], 'title' => 'Wertpapierauftrag'],
            ],
            'limits' => ['maxMessageBytes' => 4194304], 'peers' => [], 'keyLog' => [$this->keyEntry], 'color' => $color,
        ]);
    }

    public function seed(string $key): string
    {
        return hash('sha256', "mulink-beispiel:{$this->address}:{$key}", true);
    }

    /** @param array<string, mixed> $payload */
    public function sign(string $type, array $payload): string
    {
        return Jws::sign($type, $this->id . '#k1', $payload, $this->secret);
    }

    /** @return array<string, mixed> */
    public function hostDocument(): array
    {
        return [
            'mulink' => '1.0', 'software' => ['name' => 'Beispiel', 'version' => '1.0'],
            'states' => [['id' => $this->id, 'address' => $this->address, 'handle' => strtolower($this->name), 'name' => $this->name, 'default' => true, 'profile' => $this->profile]],
        ];
    }

    /** @return array{id: string, name: string, address: string, kind: string} */
    public function entity(string $localName, string $name, string $kind): array
    {
        $local = $kind === 'state' ? 'state' : Codec::b32(substr(hash('sha256', "mulink-beispiel:{$this->address}:{$localName}", true), 0, 10));

        return ['id' => "{$this->id}.{$local}", 'name' => $name, 'address' => "{$localName}@{$this->address}", 'kind' => $kind];
    }

    /** Echte Instanz mit genau diesen Schlüsseln. @param list<array<string, string>> $entities */
    public function start(ExampleNet $net, Clock $clock, array $entities): Node
    {
        $node = new Node(PdoConnection::sqlite(':memory:'), new Config($this->address, str_repeat('beispiel', 5), new ExampleUrls($this->address)), $net, $clock, static function (Throwable $e): void {
            throw $e;
        });
        $node->migrate();
        $node->boot();
        $since = Clock::parse($this->since);
        $node->db->insert('state', [
            'id' => $this->id, 'handle' => strtolower($this->name), 'name' => $this->name, 'is_default' => true, 'profile' => [], 'status' => 'active', 'root_public' => Codec::b64($this->rootPublic),
            'root_secret' => $node->vault->seal($this->rootSecret), 'revision' => 1, 'profile_jws' => $this->profile, 'key_log' => [$this->keyEntry], 'successor' => null, 'created_at' => $since,
        ]);
        $node->db->insert('state_key', ['state_id' => $this->id, 'kid' => 'k1', 'public' => Codec::b64($this->public), 'secret' => $node->vault->seal($this->secret), 'status' => 'active', 'since' => $since, 'until' => null]);
        foreach ($entities as $e) {
            $node->db->insert('entity', [
                'id' => $e['id'], 'state_id' => $this->id, 'local_name' => explode('@', $e['address'])[0], 'kind' => $e['kind'], 'name' => $e['name'], 'profile' => [],
                'listed' => true, 'status' => 'active', 'created_at' => $since, 'updated_at' => $since,
            ]);
        }

        return $this->node = $node;
    }

    public function state(): State
    {
        return $this->node->states()->get($this->id);
    }
}

final class ExampleBuilder
{
    private const START = '2027-01-15T10:00:00Z';

    private ExampleNet $net;

    private Clock $clock;

    private ExampleState $navaria;

    private ExampleState $sorben;

    private ExampleState $delmara;

    /** @var array<string, string> */
    private array $clara;

    /** @var array<string, string> */
    private array $milan;

    /** @var array<string, string> */
    private array $office;

    /** @var array<string, string> */
    private array $market;

    /** @var array<string, string> */
    private array $navariaState;

    /** @var array<string, string> */
    private array $sorbenState;

    /** @var array<string, array<string, mixed>> */
    private array $files = [];

    /** @var list<array<string, mixed>> */
    private array $exchanges = [];

    /** Eine Kennung, die aus ihrem Zweck folgt. Echte Kennungen sind zufällig. */
    public static function uuid(string $label): string
    {
        $h = hash('sha256', 'mulink-beispiel:' . $label);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-8' . substr($h, 13, 3) . '-a' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    /** @return array<string, string> Dateiname → Inhalt */
    public function files(): array
    {
        $this->files = [];
        $this->net = new ExampleNet();
        $this->clock = new Clock(0, Clock::parse(self::START));
        $this->navaria = new ExampleState('Navaria', 'navaria.example', '2027-01-01T00:00:00Z', '#1f5f8b', 'Republik an der Küste.');
        $this->sorben = new ExampleState('Sorben', 'sorben.example', '2027-01-02T00:00:00Z', '#7a3b2e', 'Königreich im Hochland.');
        $this->delmara = new ExampleState('Delmara', 'delmara.example', '2027-01-03T00:00:00Z', '#3f7d4f', 'Inselstaat ohne Verbindung zu Sorben.');
        $this->clara = $this->navaria->entity('clara.degen', 'Clara Degen', 'person');
        $this->milan = $this->sorben->entity('milan.horn', 'Milan Horn', 'person');
        $this->office = $this->sorben->entity('einwanderungsamt', 'Einwanderungsamt', 'institution');
        $this->market = $this->sorben->entity('boerse', 'Börse Neustadt', 'institution');
        $this->navariaState = $this->navaria->entity('staat', 'Navaria', 'state');
        $this->sorbenState = $this->sorben->entity('staat', 'Sorben', 'state');
        foreach ([$this->navaria, $this->sorben, $this->delmara] as $state) {
            $this->net->documents["https://{$state->address}/.well-known/mulink.json"] = Codec::json($state->hostDocument());
        }
        $this->navaria->start($this->net, $this->clock, [$this->navariaState, $this->clara]);
        $this->sorben->start($this->net, $this->clock, [$this->sorbenState, $this->milan, $this->office, $this->market]);
        // Den Wertpapierauftrag bringt sonst das Modul der Börse mit.
        foreach ([$this->navaria, $this->sorben] as $state) {
            $state->node->definitions()->register(self::type('securities.order'), 'core');
        }

        $this->keys();
        $this->jws();
        $this->values();
        $this->keyChange();
        $this->connection();
        $this->visa();
        $this->treaty();
        $this->order();
        $this->mail();
        $this->events();
        $this->login();
        $this->errors();

        $pretty = \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR;

        return array_map(static fn (array $data): string => json_encode($data, $pretty) . "\n", $this->files);
    }

    // Werkzeuge

    private function now(): string
    {
        return $this->clock->iso();
    }

    /** Inhalt eines JWS mit allen darin enthaltenen JWS, zum Lesen. */
    private static function decode(string $jws): stdClass
    {
        [$head, $body] = explode('.', $jws);
        $payload = json_decode(Codec::unb64($body), false, 64, \JSON_THROW_ON_ERROR);

        return (object)['header' => json_decode(Codec::unb64($head), false, 8, \JSON_THROW_ON_ERROR), 'payload' => $payload];
    }

    /** Sammelt alle JWS aus einem Wert. @return array<string, stdClass> */
    private static function unfold(mixed $value, string $path = ''): array
    {
        if (is_string($value)) {
            if (preg_match('/^eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $value) !== 1) {
                return [];
            }
            $decoded = self::decode($value);

            return [$path => $decoded] + self::unfold($decoded->payload, $path);
        }
        $found = [];
        foreach (is_object($value) || is_array($value) ? (array)$value : [] as $key => $item) {
            $found += self::unfold($item, $path === '' ? (string)$key : "{$path}.{$key}");
        }

        return $found;
    }

    /** Schickt eine Anfrage an einen echten Endpunkt und hält beide Seiten fest. */
    private function exchange(string $note, ExampleState $to, string $method, string $endpoint, mixed $body = null, array $query = [], string $type = 'application/json'): Response
    {
        $url = $endpoint === '.well-known' ? "https://{$to->address}/.well-known/mulink.json" : Url::with("https://{$to->address}/mulink/{$endpoint}", $query);
        $raw = $body === null ? '' : ($type === 'application/json' ? Codec::json($body) : http_build_query($body));
        $request = new Request($method, '/' . $endpoint, $query, $type === 'application/json' ? [] : (array)$body, $raw, ['content-type' => $type], '192.0.2.1');
        $response = $endpoint === '.well-known' ? $to->node->endpoint()->wellKnown() : $to->node->endpoint()->handle($to->state(), $endpoint, $request);
        // Das Hostdokument der echten Instanz nennt deren Software. Im Beispiel steht der neutrale Text.
        $text = $endpoint === '.well-known' ? Codec::json($to->hostDocument()) : $response->body;
        $headers = array_intersect_key($response->headers, ['Content-Type' => 1, 'Cache-Control' => 1, 'Access-Control-Allow-Origin' => 1, 'Retry-After' => 1, 'WWW-Authenticate' => 1]);
        $answer = json_decode($text, false, 64, \JSON_THROW_ON_ERROR);
        $item = [
            'note' => $note, 'time' => $this->now(),
            'request' => ['method' => $method, 'url' => $url] + ($raw === '' ? [] : ['headers' => ['Content-Type' => $type], 'body' => $raw]),
            'response' => ['status' => $response->status, 'headers' => $headers, 'body' => $text],
        ];
        $item['decoded'] = array_filter(['request' => $type === 'application/json' ? self::unfold($body) : [], 'response' => self::unfold($answer)], static fn (array $d): bool => $d !== []) ?: new stdClass();
        $this->exchanges[] = $item;

        return new Response($response->status, $text, $response->headers);
    }

    /** @param array<string, mixed> $body @param array<string, mixed> $override */
    private function message(ExampleState $from, ExampleState $to, string $type, array $body, string $label, array $override = []): string
    {
        return $from->sign(Jws::MESSAGE, $override + [
            'mulink' => '1.0', 'id' => self::uuid('nachricht:' . $label), 'type' => $type, 'from' => $from->id, 'to' => $to->id, 'time' => $this->now(),
            'expires' => $this->clock->iso($this->clock->now() + 30 * 86400), 'body' => $body === [] ? new stdClass() : $body,
        ]);
    }

    /** Schickt eine Nachricht, die angenommen werden muss. @return array{message: string, receipt: string, result: array<string, mixed>} */
    private function send(string $note, ExampleState $from, ExampleState $to, string $type, array $body, string $label): array
    {
        $message = $this->message($from, $to, $type, $body, $label);
        $response = $this->exchange($note, $to, 'POST', 'inbox', ['message' => $message]);
        $receipt = $response->decode()['receipt'] ?? null;
        $payload = is_string($receipt) ? Jws::parse($receipt, Jws::RECEIPT)->payload : [];
        if (($payload['status'] ?? '') !== 'accepted') {
            throw new RuntimeException("{$note}: {$response->body} " . json_encode($payload, \JSON_UNESCAPED_UNICODE));
        }

        return ['message' => $message, 'receipt' => $receipt, 'result' => $payload['result']];
    }

    private function transcript(string $file, string $title, array $more = []): void
    {
        $this->files[$file] = ['title' => $title, 'keys' => 'schluessel.json'] + $more + ['exchanges' => $this->exchanges];
        $this->exchanges = [];
    }

    /** @param array<string, mixed> $actor */
    private function step(ExampleState $author, array $definition, string $case, string $action, string $role, array $party, array $actor, array $data, ?string $base, array $more = []): string
    {
        return $author->sign(Jws::STEP, [
            'mulink' => '1.0', 'case' => $case, 'step' => self::uuid("schritt:{$case}:{$action}:{$party['id']}:" . ($base ?? '')), 'type' => $definition['type'], 'version' => $definition['version'], 'action' => $action, 'author' => $author->id,
            'role' => $role, 'party' => $party['id'], 'actor' => $actor, 'time' => $this->now(), 'base' => $base === null ? null : ['seq' => Jws::parse($base, Jws::ENTRY)->payload['seq'], 'digest' => Codec::digest($base)],
            'data' => $data === [] ? new stdClass() : $data,
        ] + $more);
    }

    /** Der protokollführende Staat nimmt einen eigenen Schritt auf. */
    private function append(ExampleState $host, string $step): string
    {
        $append = new ReflectionMethod(Cases::class, 'append');

        return $host->node->db->transaction(fn (): string => $append->invoke($host->node->cases(), $host->state(), Jws::parse($step, Jws::STEP))['jws']);
    }

    /** @return array<string, mixed> */
    private static function type(string $name): array
    {
        return Codec::object((string)file_get_contents(dirname(__DIR__) . "/spec/types/{$name}.json"));
    }

    // Dateien

    private function keys(): void
    {
        $states = [];
        foreach ([$this->navaria, $this->sorben, $this->delmara] as $s) {
            $states[$s->address] = [
                'id' => $s->id, 'name' => $s->name, 'fingerprint' => KeyLog::fingerprint($s->id),
                'root' => ['kid' => $s->id . '#root', 'seedHex' => bin2hex($s->seed('root')), 'publicHex' => bin2hex($s->rootPublic), 'public' => Codec::b64($s->rootPublic)],
                'k1' => ['kid' => $s->id . '#k1', 'seedHex' => bin2hex($s->seed('k1')), 'publicHex' => bin2hex($s->public), 'public' => Codec::b64($s->public)],
                'keyLog' => [$s->keyEntry], 'profile' => $s->profile, 'decoded' => self::decode($s->profile),
            ];
        }
        $this->files['schluessel.json'] = [
            'title' => 'Schlüssel der Beispiele',
            'warning' => 'TESTMATERIAL. Diese geheimen Schlüssel sind öffentlich. Verwende sie niemals für einen echten Staat.',
            'note' => 'seedHex ist der geheime Schlüssel nach RFC 8032 (32 Byte). Alle anderen Beispiele sind damit unterschrieben.',
            'states' => $states,
            'entities' => [$this->clara, $this->milan, $this->office, $this->market, $this->navariaState, $this->sorbenState],
        ];
    }

    private function jws(): void
    {
        $s = $this->navaria;
        $payload = ['mulink' => '1.0', 'credential' => self::uuid('jws'), 'issuer' => $s->id, 'status' => 'valid', 'checkedAt' => $this->now()];
        $header = ['alg' => 'EdDSA', 'kid' => $s->id . '#k1', 'typ' => Jws::STATUS];
        $compact = $s->sign(Jws::STATUS, $payload);
        [$head, $body, $signature] = explode('.', $compact);
        $this->files['jws.json'] = [
            'title' => 'Unterschrift Schritt für Schritt',
            'steps' => [
                ['step' => 1, 'what' => 'Kopf als JSON-Text', 'value' => Codec::json($header)],
                ['step' => 2, 'what' => 'Kopf in Base64url', 'value' => $head],
                ['step' => 3, 'what' => 'Inhalt als JSON-Text', 'value' => Codec::json($payload)],
                ['step' => 4, 'what' => 'Inhalt in Base64url', 'value' => $body],
                ['step' => 5, 'what' => 'Zu unterschreibende Zeichenkette (ASCII)', 'value' => "{$head}.{$body}"],
                ['step' => 6, 'what' => 'Geheimer Schlüssel k1 von Navaria (hexadezimal)', 'value' => bin2hex($s->seed('k1'))],
                ['step' => 7, 'what' => 'Ed25519-Unterschrift (hexadezimal)', 'value' => bin2hex(Codec::unb64($signature))],
                ['step' => 8, 'what' => 'Unterschrift in Base64url', 'value' => $signature],
                ['step' => 9, 'what' => 'JWS in Kompaktform', 'value' => $compact],
                ['step' => 10, 'what' => 'Prüfsumme des JWS', 'value' => Codec::digest($compact)],
            ],
        ];
    }

    private function values(): void
    {
        $s = $this->navaria;
        $hash = hash('sha256', $s->rootPublic, true);
        $try = static function (callable $work): mixed {
            try {
                return $work();
            } catch (ProtocolError | UserError) {
                return null;
            }
        };
        $list = static fn (array $inputs, callable $work): array => array_map(static fn (string $input): array => ['input' => $input, 'result' => $try(static fn (): mixed => $work($input))], $inputs);
        $field = static fn (string $type, array $more = []): array => ['name' => 'wert', 'type' => $type, 'title' => 'Wert'] + $more;
        $fields = [];
        foreach ([
            [$field('decimal'), ['0', '-12.50', '999999999999999.99999999', '007', '1.', '.5', '1e3', '+1']],
            [$field('decimal', ['max' => '10']), ['10', '10.00000000', '10.00000001']],
            [$field('integer', ['min' => 1]), [1, 9007199254740991, 0, 9007199254740992, '1']],
            [$field('text', ['max' => 3]), ['äöü', '🙂🙂🙂', 'abcd', 5]],
            [$field('date'), ['2028-02-29', '2027-02-29', '2027-1-1']],
            [$field('money'), [['amount' => '12.5000', 'currency' => 'NAV', 'issuer' => $s->id], ['amount' => '-1', 'currency' => 'NAV', 'issuer' => $s->id], ['amount' => '1', 'currency' => 'nav', 'issuer' => $s->id]]],
            [$field('choice', ['options' => [['value' => 'ja', 'title' => 'Ja']]]), ['ja', 'nein']],
        ] as [$spec, $values]) {
            foreach ($values as $value) {
                $fields[] = ['field' => $spec, 'value' => $value, 'valid' => $try(static fn (): array => \MuLink\Cases\Fields::check([$spec], ['wert' => $value])) !== null];
            }
        }
        $this->files['werte.json'] = [
            'title' => 'Prüfwerte für Kennungen, Adressen, Zeiten und Felder',
            'note' => 'result null bedeutet: Die Eingabe ist ungültig.',
            'stateId' => ['rootPublicHex' => bin2hex($s->rootPublic), 'sha256Hex' => bin2hex($hash), 'first20BytesHex' => bin2hex(substr($hash, 0, 20)), 'base32' => Codec::b32(substr($hash, 0, 20)), 'stateId' => $s->id],
            'base32' => array_map(static fn (string $t): array => ['ascii' => $t, 'result' => Codec::b32($t)], ['f', 'fo', 'foo', 'foob', 'fooba', 'foobar']),
            'fingerprint' => ['stateId' => $s->id, 'hashed' => 'mulink-fingerprint:' . $s->id, 'first12BytesHex' => substr(hash('sha256', 'mulink-fingerprint:' . $s->id), 0, 24), 'fingerprint' => KeyLog::fingerprint($s->id)],
            'stateAddresses' => $list(['navaria.example', 'https://Navaria.Example/', 'navaria.example/index.php', 'https://host.example/Forum/?x=1#y', 'navaria.example:8443', 'navaria.example:443', 'https://navaria.example/.well-known/mulink.json', 'navaria example', 'host.example/a//b', 'host.example/ä', 'host.example/../forum'], Address::state(...)),
            'entityAddresses' => $list(['clara.degen@navaria.example', '@Clara.Degen@navaria.example', 'clara@host.example/forum', 'clara', '.clara@navaria.example', 'clara degen@navaria.example'], static fn (string $a): string => implode('@', Address::split($a))),
            'times' => $list([
                '2027-01-15T10:00:00Z', '2027-01-15T12:00:00+02:00', '2027-01-15T10:00:00.999999999Z', '2028-02-29T00:00:00Z', '2027-02-29T00:00:00Z', '2027-01-15T24:00:00Z', '2027-01-15T10:00:60Z', '2027-01-15t10:00:00z', '2027-01-15 10:00:00Z', '2027-01-15T10:00:00', '2027-01-15',
            ], Clock::parse(...)),
            'fields' => $fields,
        ];
    }

    private function keyChange(): void
    {
        $id = $this->navaria->id;
        $pair = fn (string $name): string => sodium_crypto_sign_seed_keypair($this->navaria->seed($name));
        $public = static fn (string $pair): string => Codec::b64(sodium_crypto_sign_publickey($pair));
        $k1 = ['kid' => 'k1', 'public' => Codec::b64($this->navaria->public), 'status' => 'active', 'since' => '2027-01-01T00:00:00Z'];
        $k2 = ['kid' => 'k2', 'public' => $public($pair('k2')), 'status' => 'active', 'since' => '2027-02-01T00:00:00Z'];
        $k3 = ['kid' => 'k3', 'public' => $public($pair('k3')), 'status' => 'active', 'since' => '2027-03-01T00:00:00Z'];
        $retired = array_merge($k1, ['status' => 'retired', 'until' => '2027-02-01T00:00:00Z']);
        $revoked = array_merge($k2, ['status' => 'revoked', 'until' => '2027-03-01T00:00:00Z']);
        $root = $this->navaria->rootPublic;
        $newRoot = sodium_crypto_sign_publickey($pair('root2'));
        $log = [$this->navaria->keyEntry];
        $log[] = KeyLog::entry($id, 1, '2027-02-01T00:00:00Z', $log[0], $root, [$retired, $k2], $this->navaria->rootSecret);
        $log[] = KeyLog::entry($id, 2, '2027-03-01T00:00:00Z', $log[1], $root, [$retired, $revoked, $k3], $this->navaria->rootSecret);
        $log[] = KeyLog::entry($id, 3, '2027-04-01T00:00:00Z', $log[2], $newRoot, [$retired, $revoked, $k3], $this->navaria->rootSecret);
        $verified = KeyLog::verify($id, $log);
        $checks = [];
        foreach ([
            ['k1', '2027-01-20T00:00:00Z', false, 'Alte Unterschrift mit dem ausgemusterten Schlüssel'],
            ['k1', '2027-02-01T00:10:00Z', false, 'Noch innerhalb der Uhrtoleranz von 600 Sekunden'],
            ['k1', '2027-02-01T00:10:01Z', false, 'Nach dem Ende des Schlüssels'],
            ['k2', '2027-01-31T23:50:00Z', false, 'Noch innerhalb der Uhrtoleranz vor dem Beginn'],
            ['k2', '2027-01-31T23:49:59Z', false, 'Vor dem Beginn des Schlüssels'],
            ['k2', '2027-02-10T00:00:00Z', false, 'Gespeicherter Beleg mit einem später widerrufenen Schlüssel: gilt mit Vorbehalt'],
            ['k2', '2027-02-10T00:00:00Z', true, 'Neu eintreffende Nachricht mit demselben Schlüssel: Der Zeitpunkt kann gefälscht sein'],
            ['k3', '2027-05-01T00:00:00Z', true, 'Aktueller Schlüssel'],
            ['k9', '2027-05-01T00:00:00Z', true, 'Unbekannter Schlüssel'],
        ] as [$kid, $time, $fresh, $why]) {
            $jws = Jws::sign(Jws::STATUS, "{$id}#{$kid}", ['mulink' => '1.0', 'credential' => self::uuid('jws'), 'issuer' => $id, 'status' => 'valid', 'checkedAt' => $time], sodium_crypto_sign_secretkey($kid === 'k1' ? sodium_crypto_sign_seed_keypair($this->navaria->seed('k1')) : $pair($kid)));
            $checks[] = ['why' => $why, 'time' => $time, 'fresh' => $fresh, 'jws' => $jws, 'result' => self::outcome(static fn () => $verified->check(Jws::parse($jws, Jws::STATUS), Clock::parse($time), $fresh))];
        }
        $wrong = [];
        foreach ([
            'Der erste Stammschlüssel gehört zu einer anderen Kennung' => [$this->sorben->keyEntry],
            'Ein Eintrag fehlt' => [$log[0], $log[2]],
            'Ein alter Schlüssel ist verschwunden' => [$log[0], KeyLog::entry($id, 1, '2027-02-01T00:00:00Z', $log[0], $root, [$k2], $this->navaria->rootSecret)],
            'Ein widerrufener Schlüssel ist wieder aktiv' => [$log[0], $log[1], $log[2], KeyLog::entry($id, 3, '2027-04-01T00:00:00Z', $log[2], $root, [$retired, $k2, $k3], $this->navaria->rootSecret)],
            'Mit dem neuen statt dem vorigen Stammschlüssel unterschrieben' => [$log[0], $log[1], $log[2], KeyLog::entry($id, 3, '2027-04-01T00:00:00Z', $log[2], $newRoot, [$retired, $revoked, $k3], sodium_crypto_sign_secretkey($pair('root2')))],
        ] as $why => $bad) {
            $wrong[] = ['why' => $why, 'state' => $id, 'keyLog' => $bad, 'result' => self::outcome(static fn () => KeyLog::verify($id, $bad))];
        }
        $this->files['schluesselwechsel.json'] = [
            'title' => 'Schlüsselakte mit Wechsel, Widerruf und neuem Stammschlüssel',
            'secrets' => ['warning' => 'TESTMATERIAL', 'k2SeedHex' => bin2hex($this->navaria->seed('k2')), 'k3SeedHex' => bin2hex($this->navaria->seed('k3')), 'root2SeedHex' => bin2hex($this->navaria->seed('root2'))],
            'state' => $id, 'keyLog' => $log, 'decoded' => array_map(self::decode(...), $log), 'checks' => $checks, 'invalidKeyLogs' => $wrong,
        ];
    }

    private static function outcome(callable $work): string
    {
        try {
            $work();

            return 'ok';
        } catch (ProtocolError $e) {
            return $e->errorCode;
        }
    }

    private function connection(): void
    {
        $a = $this->navaria;
        $b = $this->sorben;
        $this->exchange('Navaria ruft das Hostdokument unter der Adresse sorben.example ab.', $b, 'GET', '.well-known');
        $a->node->peers()->request($a->state(), $b->address);
        $this->send('Navaria fragt eine Verbindung an. Sorben prüft das mitgeschickte Profil, ruft das Hostdokument von navaria.example ab und antwortet mit einer unterschriebenen Quittung.', $a, $b, 'link.request', ['address' => $a->address, 'profile' => $a->profile, 'note' => 'Guten Tag aus Navaria.'], 'anfrage');
        $this->clock->advance(3600);
        $b->node->peers()->accept($b->state(), $a->id);
        $this->send('Der Betreiber von Sorben hat zugestimmt. Ab jetzt sind beide Staaten verbunden.', $b, $a, 'link.accept', ['address' => $b->address, 'profile' => $b->profile], 'zusage');
        $this->transcript('verbindung.json', 'Zwei Staaten verbinden sich');
    }

    private function visa(): void
    {
        $a = $this->navaria;
        $b = $this->sorben;
        $type = self::type('visa.application');
        $case = self::uuid('visum');
        $clara = ['id' => $this->clara['id'], 'address' => $this->clara['address'], 'name' => $this->clara['name']];
        $milan = ['id' => $this->milan['id'], 'address' => $this->milan['address'], 'name' => $this->milan['name'], 'office' => 'Visabeamter'];
        $receipts = [];

        $this->clock->advance(3600);
        $this->exchange('Navaria schlägt das Einwanderungsamt nach.', $b, 'GET', 'entities', null, ['name' => 'einwanderungsamt']);
        $invitation = 'Einladung zum Staatsbesuch';
        $open = $this->step($a, $type, $case, 'open', 'applicant', $this->clara, $clara, [
            'purpose' => 'Staatsbesuch', 'arrival' => '2027-02-10', 'departure' => '2027-02-14',
            'documents' => [['name' => 'einladung.txt', 'mediaType' => 'text/plain', 'size' => strlen($invitation), 'digest' => Codec::digest($invitation), 'content' => base64_encode($invitation)]],
        ], null, [
            'title' => 'Visum: Staatsbesuch',
            'parties' => ['applicant' => [['state' => $a->id] + $this->clara], 'authority' => [['state' => $b->id] + $this->office]],
        ]);
        $receipts[] = $this->send('Clara Degen beantragt ein Visum. Sorben führt das Protokoll, weil die Rolle authority dort zu Hause ist. Die Quittung enthält Eintrag 1.', $a, $b, 'case.step', ['step' => $open], 'visum-1');
        $e1 = end($receipts)['result']['entry'];
        $a->node->cases()->ingest($a->state(), $e1);

        $this->clock->advance(1800);
        $e2 = $this->append($b, $this->step($b, $type, $case, 'ask', 'authority', $this->office, $milan, ['question' => 'Wer hat Sie eingeladen?'], $e1));
        $this->send('Das Amt stellt eine Rückfrage. Der protokollführende Staat nimmt eigene Schritte selbst auf und verteilt den Eintrag.', $b, $a, 'case.entry', ['entry' => $e2], 'visum-2');

        $this->clock->advance(1800);
        $answer = $this->step($a, $type, $case, 'answer', 'applicant', $this->clara, $clara, ['answer' => 'Die Kanzlei des Königs.'], $e2);
        $receipts[] = $this->send('Clara Degen antwortet.', $a, $b, 'case.step', ['step' => $answer], 'visum-3');
        $e3 = end($receipts)['result']['entry'];
        $a->node->cases()->ingest($a->state(), $e3);

        $this->clock->advance(1800);
        $credentialId = self::uuid('nachweis');
        $credential = $b->sign(Jws::CREDENTIAL, [
            'mulink' => '1.0', 'id' => $credentialId, 'kind' => 'visa', 'title' => 'Visum', 'issuer' => ['state' => $b->id, 'id' => $this->office['id'], 'name' => $this->office['name']],
            'subject' => ['id' => $this->clara['id'], 'name' => $this->clara['name'], 'address' => $this->clara['address']], 'claims' => ['purpose' => 'Staatsbesuch', 'conditions' => 'Keine Erwerbstätigkeit'],
            'validFrom' => '2027-02-10', 'issuedAt' => $this->now(), 'statusUrl' => "https://{$b->address}/mulink/status", 'validUntil' => '2027-02-14', 'case' => $case,
        ]);
        $e4 = $this->append($b, $this->step($b, $type, $case, 'grant', 'authority', $this->office, $milan, ['validFrom' => '2027-02-10', 'validUntil' => '2027-02-14', 'conditions' => 'Keine Erwerbstätigkeit', 'credential' => $credential], $e3));
        $this->send('Das Amt erteilt das Visum. Der Nachweis steckt im Feld credential des Schritts.', $b, $a, 'case.entry', ['entry' => $e4], 'visum-4');
        $this->exchange('Ein Dritter fragt den Status des Nachweises ab.', $b, 'GET', 'status', null, ['id' => $credentialId]);

        $this->clock->advance(86400);
        $e5 = $this->append($b, $this->step($b, $type, $case, 'revoke', 'authority', $this->office, $milan, ['reason' => 'Die Einladung wurde zurückgezogen.'], $e4));
        $this->send('Das Amt widerruft das Visum.', $b, $a, 'case.entry', ['entry' => $e5], 'visum-5');
        $status = $b->node->credentials()->statusJws($b->state(), $credentialId);
        $this->send('Sorben meldet den neuen Status zusätzlich an den Heimatstaat des Inhabers.', $b, $a, 'credential.status', ['status' => $status], 'visum-status');
        $this->exchange('Die nächste Statusabfrage zeigt den Widerruf.', $b, 'GET', 'status', null, ['id' => $credentialId]);
        $this->send('Navaria gleicht den Vorgang ab, zum Beispiel nach einer Rücksicherung. Sorben schickt alle Einträge nach Nummer 3.', $a, $b, 'case.sync', ['case' => $case, 'after' => 3], 'visum-abgleich');
        $this->transcript('visum.json', 'Visum mit Rückfrage, Erteilung und Widerruf', ['case' => $case, 'credential' => $credential]);

        $evidence = $a->node->cases()->evidence($a->state(), $case);
        $evidence['receipts'] = array_map(static fn (array $r): array => ['message' => $r['message'], 'receipt' => $r['receipt']], $receipts);
        $this->files['beleg-visum.json'] = $evidence;
    }

    private function treaty(): void
    {
        $a = $this->navaria;
        $b = $this->sorben;
        $type = self::type('treaty');
        $case = self::uuid('vertrag');
        $clara = ['id' => $this->clara['id'], 'address' => $this->clara['address'], 'name' => $this->clara['name'], 'office' => 'Außenministerin'];
        $milan = ['id' => $this->milan['id'], 'address' => $this->milan['address'], 'name' => $this->milan['name'], 'office' => 'Gesandter', 'mandate' => 'Vollmacht vom 10. Januar 2027'];
        $name = 'Freundschaftsvertrag';
        $text = "# Artikel 1\n\nNavaria und Sorben leben in Frieden.\n\n# Artikel 2\n\nBeide Staaten öffnen ihre Grenzen.";
        $pins = ['pins' => ['name' => Codec::digest($name), 'text' => Codec::digest($text)]];

        $this->clock->advance(3600);
        $open = $this->step($a, $type, $case, 'open', 'party', $this->navariaState, $clara, ['name' => $name, 'text' => "# Artikel 1\n\nNavaria und Sorben leben in Frieden."], null, [
            'title' => 'Vertrag: Freundschaftsvertrag', 'parties' => ['party' => [['state' => $a->id] + $this->navariaState, ['state' => $b->id] + $this->sorbenState]],
        ]);
        $head = $this->append($a, $open);
        $this->send('Navaria schlägt einen Vertrag vor. Bei Verträgen führt der eröffnende Staat das Protokoll, deshalb schickt Navaria gleich Eintrag 1.', $a, $b, 'case.entry', ['entry' => $head], 'vertrag-1');
        $this->clock->advance(600);
        $head = $this->send('Sorben schlägt eine neue Fassung vor.', $b, $a, 'case.step', ['step' => $this->step($b, $type, $case, 'revise', 'party', $this->sorbenState, $milan, ['name' => $name, 'text' => $text], $head)], 'vertrag-2')['result']['entry'];
        $b->node->cases()->ingest($b->state(), $head);
        foreach (['agree' => 'stimmt der Fassung zu', 'sign' => 'unterzeichnet', 'ratify' => 'ratifiziert'] as $action => $words) {
            $this->clock->advance(600);
            $head = $this->append($a, $this->step($a, $type, $case, $action, 'party', $this->navariaState, $clara, [], $head, $pins));
            $this->send("Navaria {$words}. pins nennt die Prüfsummen von Name und Text.", $a, $b, 'case.entry', ['entry' => $head], "vertrag-{$action}-navaria");
            $this->clock->advance(600);
            $head = $this->send("Sorben {$words}. Damit haben alle Parteien gehandelt und der Zustand wechselt.", $b, $a, 'case.step', ['step' => $this->step($b, $type, $case, $action, 'party', $this->sorbenState, $milan, [], $head, $pins)], "vertrag-{$action}-sorben")['result']['entry'];
            $b->node->cases()->ingest($b->state(), $head);
        }
        $this->send('Sorben fragt, welche gemeinsamen Vorgänge Navaria kennt.', $b, $a, 'case.list', [], 'liste');
        $this->transcript('vertrag.json', 'Vertrag zwischen zwei Staaten bis zur Ratifikation', ['case' => $case]);
    }

    private function order(): void
    {
        $a = $this->navaria;
        $b = $this->sorben;
        $type = self::type('securities.order');
        $case = self::uuid('wertpapierauftrag');
        $clara = ['id' => $this->clara['id'], 'address' => $this->clara['address'], 'name' => $this->clara['name']];
        $program = ['name' => 'Börse', 'automated' => true];
        $money = static fn (string $amount): array => ['amount' => $amount, 'currency' => 'SOK', 'issuer' => $b->id];
        $report = function (string $action, array $data, string $base) use ($b, $type, $case, $program): string {
            return $this->append($b, $this->step($b, $type, $case, $action, 'exchange', $this->market, $program, $data, $base));
        };

        $this->clock->advance(3600);
        $open = $this->step($a, $type, $case, 'open', 'client', $this->clara, $clara, [
            'symbol' => 'BRAU', 'side' => 'buy', 'quantity' => 15, 'limit' => $money('10.00'), 'validUntil' => '2027-02-01T00:00:00Z', 'account' => 'SO12 0001 0000 4711', 'depot' => 'SO85 0001 0000 4712',
        ], null, [
            'title' => 'Wertpapierauftrag: BRAU', 'parties' => ['client' => [['state' => $a->id] + $this->clara], 'exchange' => [['state' => $b->id] + $this->market]],
        ]);
        $e1 = $this->send('Clara Degen will 15 Stück BRAU zu höchstens 10 Kronen kaufen. Konto und Depot hat sie in Sorben schon. Eintrag 1 bestätigt nur den Eingang.', $a, $b, 'case.step', ['step' => $open], 'auftrag-1')['result']['entry'];
        $a->node->cases()->ingest($a->state(), $e1);

        $this->clock->advance(60);
        $first = ['id' => self::uuid('ausfuehrung-1'), 'quantity' => 10, 'price' => $money('10.00'), 'fee' => $money('1.00'), 'time' => $this->now()];
        $e2 = $report('report', ['filled' => 10, 'executions' => [$first]], $e1);
        $this->send('10 Stück sind gekauft, der Rest steht im Orderbuch.', $b, $a, 'case.entry', ['entry' => $e2], 'auftrag-2');

        $this->clock->advance(600);
        $second = ['id' => self::uuid('ausfuehrung-2'), 'quantity' => 2, 'price' => $money('9.00'), 'fee' => $money('0.18'), 'time' => $this->now()];
        $e3 = $report('report', ['filled' => 12, 'executions' => [$first, $second]], $e2);
        // Eintrag 3 ist noch unterwegs. Der nächste Schritt bezieht sich deshalb auf Eintrag 2.
        $cancel = $this->step($a, $type, $case, 'requestCancel', 'client', $this->clara, $clara, [], $e2);
        $e4 = $this->send('Clara Degen verlangt die Streichung. Navaria kennt erst Eintrag 2. Weil requestCancel in der Vorgangsart concurrent ist, nimmt Sorben den Schritt trotzdem als Eintrag 4 auf.', $a, $b, 'case.step', ['step' => $cancel], 'auftrag-3')['result']['entry'];
        $this->send('Der verspätete Eintrag 3 kommt an: 2 weitere Stück, zu einem besseren Preis. executions nennt auch die frühere Ausführung noch einmal.', $b, $a, 'case.entry', ['entry' => $e3], 'auftrag-4');
        $a->node->cases()->ingest($a->state(), $e4);

        $this->clock->advance(60);
        $e5 = $report('end', ['filled' => 12, 'reason' => 'Gestrichen auf Wunsch des Auftraggebers.'], $e4);
        $this->send('Die Börse streicht die übrigen 3 Stück. Die 12 gekauften bleiben im Depot.', $b, $a, 'case.entry', ['entry' => $e5], 'auftrag-5');
        $this->transcript('wertpapierauftrag.json', 'Kaufauftrag an eine Börse im Ausland, teilweise ausgeführt und dann gestrichen', ['case' => $case]);
    }

    private function mail(): void
    {
        $this->clock->advance(3600);
        $content = "Programm\n10. Februar: Ankunft\n";
        $id = self::uuid('post');
        $mail = [
            'id' => $id, 'thread' => $id, 'from' => $this->clara, 'to' => [$this->milan, $this->office], 'subject' => 'Programm des Besuchs', 'text' => "Guten Tag,\n\nim Anhang steht das **Programm**.\n\nClara Degen", 'official' => false, 'sentAt' => $this->now(),
            'attachments' => [['name' => 'programm.txt', 'mediaType' => 'text/plain', 'size' => strlen($content), 'digest' => Codec::digest($content), 'content' => base64_encode($content)]],
        ];
        $unknown = $this->sorben->entity('niemand', 'Niemand', 'person')['id'];
        $sent = $this->send('Clara Degen schreibt an zwei Empfänger in Sorben. Eine dritte Kennung ist dort unbekannt und steht in unknown.', $this->navaria, $this->sorben, 'mail.send', ['mail' => $mail, 'recipients' => [$this->milan['id'], $this->office['id'], $unknown]], 'post');
        $this->clock->advance(600);
        $reply = [
            'id' => self::uuid('antwort'), 'thread' => $id, 'from' => $this->office + ['actor' => ['name' => $this->milan['name'], 'id' => $this->milan['id'], 'address' => $this->milan['address'], 'office' => 'Visabeamter']],
            'to' => [$this->clara], 'subject' => 'Re: Programm des Besuchs', 'text' => 'Das Amt hat das Programm erhalten.', 'official' => true, 'sentAt' => $this->now(), 'replyTo' => $id,
        ];
        $this->send('Das Amt antwortet. Amtliche Post nennt in actor, wer sie geschrieben hat.', $this->sorben, $this->navaria, 'mail.send', ['mail' => $reply, 'recipients' => [$this->clara['id']]], 'antwort');
        $this->transcript('post.json', 'Post mit Anhang und amtliche Antwort');
        $this->files['beleg-post.json'] = [
            'mulink' => '1.0', 'kind' => 'evidence', 'title' => $mail['subject'], 'exportedAt' => $this->now(), 'exportedBy' => $this->navaria->id, 'entries' => [],
            'keyLogs' => [$this->navaria->id => [$this->navaria->keyEntry], $this->sorben->id => [$this->sorben->keyEntry]], 'receipts' => [['message' => $sent['message'], 'receipt' => $sent['receipt']]],
        ];
    }

    private function events(): void
    {
        $a = $this->navaria;
        $b = $this->sorben;
        $this->clock->advance(3600);
        foreach (['news.*', 'diplomacy.*', 'exchange.*'] as $topic) {
            $a->node->events()->subscribe($a->state(), $b->id, $topic);
        }
        $this->send('Navaria abonniert alle Nachrichten von Sorben und die Meldungen der Börse.', $a, $b, 'event.subscribe', ['topics' => ['news.*', 'diplomacy.*', 'exchange.*']], 'abo');
        $publish = function (array $source, string $topic, string $title, string $summary, array $data, array $options) use ($b): string {
            $id = $b->node->events()->publish($b->state(), Actor::system(), $b->node->entities()->local($source['id']), $topic, $title, $summary, $data, $options);

            return (string)$b->node->db->value('SELECT jws FROM {event} WHERE event_id = ?', [$id]);
        };
        $article = $publish($this->sorbenState, 'news.article', 'Besuch aus Navaria', 'Clara Degen kommt im Februar.', [], ['id' => self::uuid('ereignis'), 'body' => 'Das Königreich bereitet einen **Staatsbesuch** vor.']);
        $this->send('Sorben veröffentlicht eine Nachricht.', $b, $a, 'event.publish', ['event' => $article], 'ereignis');
        $this->clock->advance(600);
        $recognition = $publish($this->sorbenState, 'diplomacy.recognition', 'Sorben erkennt Navaria an', '', ['state' => $a->id, 'status' => 'recognized'], ['id' => self::uuid('anerkennung')]);
        $this->send('Sorben erkennt Navaria an. Dieses Ereignis geht auch ohne Abo an den betroffenen Staat.', $b, $a, 'event.publish', ['event' => $recognition], 'anerkennung');
        $this->clock->advance(600);
        $withdrawal = $publish($this->sorbenState, 'news.article', 'Zurückgezogen: Besuch aus Navaria', 'Der Herausgeber hat diese Nachricht zurückgezogen.', [], ['id' => self::uuid('rueckzug'), 'replaces' => self::uuid('ereignis')]);
        $this->send('Sorben zieht die Nachricht zurück. replaces nennt das frühere Ereignis.', $b, $a, 'event.publish', ['event' => $withdrawal], 'rueckzug');
        $this->clock->advance(600);
        $money = static fn (string $amount): array => ['amount' => $amount, 'currency' => 'SOK', 'issuer' => $b->id];
        $issuer = $b->entity('brauerei', 'Brauerei Neustadt', 'company');
        $listing = $publish($this->market, 'exchange.listing', 'Neue Emission: Brauerei Neustadt', '500 Stück zu 9,50 SOK.', [
            'event' => 'issue', 'issue' => self::uuid('emission'), 'price' => $money('9.50'), 'quantity' => 500, 'closesAt' => '2027-01-31T12:00:00Z',
            'security' => self::uuid('wertpapier-brau'), 'symbol' => 'BRAU', 'name' => 'Brauerei Neustadt', 'kind' => 'share', 'currency' => ['code' => 'SOK', 'issuer' => $b->id],
        ], ['id' => self::uuid('emission-meldung'), 'visibility' => 'partners']);
        $this->send('Die Börse meldet eine Emission. Sichtbar ist sie nur für Partner.', $b, $a, 'event.publish', ['event' => $listing], 'emission');
        $this->clock->advance(5 * 3600);
        $prices = $publish($this->market, 'exchange.prices', 'Schlusskurse vom 16.01.2027', '', ['day' => '2027-01-16', 'exchange' => $this->market, 'currency' => ['code' => 'SOK', 'issuer' => $b->id], 'securities' => [
            ['id' => self::uuid('wertpapier-brau'), 'symbol' => 'BRAU', 'name' => 'Brauerei Neustadt', 'kind' => 'share', 'issuer' => $issuer, 'status' => 'listed', 'price' => $money('9.00'), 'priceDay' => '2027-01-16', 'change' => '-10', 'volume' => 12, 'issuePrice' => $money('9.50')],
            ['id' => self::uuid('wertpapier-anleihe'), 'symbol' => 'SOR29', 'name' => 'Staatsanleihe 2029', 'kind' => 'bond', 'issuer' => $this->sorbenState, 'status' => 'listed'],
        ]], ['id' => self::uuid('kursliste'), 'visibility' => 'partners']);
        $this->send('Nach Mitternacht veröffentlicht die Börse die Kursliste des vergangenen Handelstags. Die Anleihe wurde noch nie gehandelt, deshalb fehlen dort Kurs und Umsatz.', $b, $a, 'event.publish', ['event' => $prices], 'kursliste');
        $this->exchange('Jeder kann öffentliche Ereignisse nachladen. Das zurückgezogene fehlt, ebenso die beiden Meldungen der Börse nur für Partner.', $b, 'GET', 'events', null, ['topic' => '*', 'limit' => 10]);
        $this->transcript('ereignis.json', 'Abo, Nachricht, Anerkennung, Rückzug, Börse und Nachladen');
    }

    private function login(): void
    {
        $a = $this->navaria;
        $b = $this->sorben;
        $this->clock->advance(3600);
        $client = $b->node->login()->clientDocument($b->state());
        $this->net->documents[$client['client_id']] = Codec::json($client);
        $verifier = Codec::b64($b->seed('verifier'));
        $code = Codec::b64($a->seed('code'));
        $query = [
            'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => $client['redirect_uris'][0], 'scope' => 'openid profile', 'state' => Codec::b64(substr($b->seed('state'), 0, 24)), 'nonce' => Codec::b64(substr($b->seed('nonce'), 0, 24)),
            'code_challenge' => Codec::b64(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        ];
        $login = $a->node->login();
        $request = $login->request($query);
        $back = $login->approve($a->state(), $a->node->entities()->local($this->clara['id']), $request, ['profile']);
        // Der echte Code ist zufällig. Für das Beispiel gilt ein fester.
        $a->node->db->run('UPDATE {login_code} SET code_hash = ?', [hash('sha256', $code)]);
        parse_str((string)parse_url($back, \PHP_URL_QUERY), $answer);
        $back = Url::with($client['redirect_uris'][0], ['code' => $code] + $answer);
        $this->exchange('Der Dienst (hier Sorben) tauscht den Code gegen den Ausweis.', $a, 'POST', 'token', [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client['client_id'], 'redirect_uri' => $client['redirect_uris'][0], 'code_verifier' => $verifier,
        ], [], 'application/x-www-form-urlencoded');
        $token = $this->exchanges[0]['response'];
        $data = json_decode($token['body'], true, 16, \JSON_THROW_ON_ERROR);
        $data['access_token'] = 'zufaelliger-wert-ohne-funktion';
        $this->exchanges[0]['response']['body'] = Codec::json($data);
        $this->exchange('Der Dienst prüft den Ausweis mit den Schlüsseln des Heimatstaats. Dieselben Schlüssel stehen im Staatsprofil.', $a, 'GET', 'jwks');
        $this->transcript('anmeldung.json', 'Clara Degen meldet sich bei einem Dienst in Sorben an', [
            'clientMetadata' => $client, 'issuerMetadata' => $login->metadata($a->state()), 'codeVerifier' => $verifier,
            'authorizationRequest' => Url::with("https://{$a->address}/mulink/authorize", $query), 'authorizationResponse' => $back,
            'authorizationDenied' => Url::with($client['redirect_uris'][0], ['error' => 'access_denied'] + array_diff_key($answer, ['code' => 1])),
        ]);
    }

    private function errors(): void
    {
        $a = $this->navaria;
        $b = $this->sorben;
        $d = $this->delmara;
        $this->clock->advance(3600);
        $type = self::type('visa.application');
        $clara = ['id' => $this->clara['id'], 'address' => $this->clara['address'], 'name' => $this->clara['name']];
        $parties = ['parties' => ['applicant' => [['state' => $a->id] + $this->clara], 'authority' => [['state' => $b->id] + $this->office]], 'title' => 'Visum: Urlaub'];
        $good = ['purpose' => 'Urlaub', 'arrival' => '2027-06-01'];
        $cases = [];
        $add = function (string $name, string $why, ExampleState $to, string $message) use (&$cases): array {
            $this->exchange($why, $to, 'POST', 'inbox', ['message' => $message]);
            $item = array_pop($this->exchanges);
            $body = json_decode($item['response']['body'], true, 64, \JSON_THROW_ON_ERROR);
            $receipt = isset($body['receipt']) ? Jws::parse($body['receipt'], Jws::RECEIPT)->payload : null;
            $error = $receipt['error'] ?? $body['error'] ?? null;
            $cases[] = ['name' => $name, 'why' => $why, 'to' => $to->address, 'time' => $item['time'], 'expected' => ['status' => $item['response']['status'], 'code' => $error['code'] ?? null, 'signed' => $receipt !== null]] + array_intersect_key($item, ['request' => 1, 'response' => 1, 'decoded' => 1]);

            return ['receipt' => $body['receipt'] ?? null, 'result' => $receipt['result'] ?? []];
        };
        $mail = ['mail' => ['id' => self::uuid('fehler-post'), 'thread' => self::uuid('fehler-post'), 'from' => $this->clara, 'to' => [$this->milan], 'subject' => 'Test', 'text' => 'Test', 'official' => false, 'sentAt' => $this->now()], 'recipients' => [$this->milan['id']]];
        $message = $this->message($a, $b, 'mail.send', $mail, 'fehler');
        [$head, $body, $signature] = explode('.', $message);
        $raw = static fn (array $header, string $payload, string $secret): string => ($input = Codec::b64(Codec::json($header)) . '.' . $payload) . '.' . Codec::b64(sodium_crypto_sign_detached($input, $secret));

        $first = $add('gueltig', 'Zum Vergleich: Diese Nachricht ist in Ordnung.', $b, $message);
        $second = $add('wiederholt', 'Dieselbe Nachricht noch einmal. Die Quittung ist Byte für Byte dieselbe.', $b, $message);
        if ($first['receipt'] !== $second['receipt']) {
            throw new RuntimeException('Die Wiederholung bekommt eine andere Quittung.');
        }
        $add('kein-jws', 'Der Wert von message ist kein JWS.', $b, 'hallo');
        $add('falscher-typ', 'Ein Ereignis steht dort, wo eine Nachricht erwartet wird.', $b, $raw(['alg' => 'EdDSA', 'kid' => $a->id . '#k1', 'typ' => Jws::EVENT], $body, $a->secret));
        $add('verfahren-none', 'Der Kopf nennt ein anderes Verfahren als EdDSA.', $b, Codec::b64(Codec::json(['alg' => 'none', 'kid' => $a->id . '#k1', 'typ' => Jws::MESSAGE])) . '.' . $body . '.' . $signature);
        $add('kopf-crit', 'Der Kopf enthält crit.', $b, $raw(['alg' => 'EdDSA', 'kid' => $a->id . '#k1', 'typ' => Jws::MESSAGE, 'crit' => ['exp']], $body, $a->secret));
        $add('geaenderte-bytes', 'Der Inhalt wurde nach der Unterschrift geändert.', $b, $head . '.' . Codec::b64(str_replace('"subject":"Test"', '"subject":"Text"', Codec::unb64($body))) . '.' . $signature);
        $add('falscher-schluessel', 'Unterschrieben hat ein anderer Schlüssel als der genannte.', $b, $raw(['alg' => 'EdDSA', 'kid' => $a->id . '#k1', 'typ' => Jws::MESSAGE], $body, $d->secret));
        $add('fremder-schluessel', 'Der Schlüssel gehört einem anderen Staat als dem Absender in from.', $b, $raw(['alg' => 'EdDSA', 'kid' => $d->id . '#k1', 'typ' => Jws::MESSAGE], $body, $d->secret));
        $add('unbekannter-schluessel', 'Der Schlüssel k9 steht nicht in der Schlüsselakte.', $b, $raw(['alg' => 'EdDSA', 'kid' => $a->id . '#k9', 'typ' => Jws::MESSAGE], $body, $a->secret));
        $add('version', 'Die Protokollversion 2.0 ist nicht vereinbar.', $b, $this->message($a, $b, 'mail.send', $mail, 'fehler-version', ['mulink' => '2.0']));
        $add('falscher-empfaenger', 'Die Nachricht ist an einen anderen Staat gerichtet.', $b, $this->message($a, $d, 'mail.send', $mail, 'fehler-empfaenger'));
        $add('zukunft', 'Der Zeitpunkt liegt mehr als 600 Sekunden in der Zukunft.', $b, $this->message($a, $b, 'mail.send', $mail, 'fehler-zukunft', ['time' => $this->clock->iso($this->clock->now() + 601)]));
        $add('abgelaufen', 'expires liegt in der Vergangenheit.', $b, $this->message($a, $b, 'mail.send', $mail, 'fehler-ablauf', ['time' => $this->clock->iso($this->clock->now() - 7200), 'expires' => $this->clock->iso($this->clock->now() - 1)]));
        $add('nicht-verbunden', 'Delmara hat keine Verbindung zu Sorben und ist dort unbekannt.', $b, $this->message($d, $b, 'case.list', [], 'fehler-delmara'));
        $add('unbekannte-nachricht', 'Diesen Nachrichtentyp kennt Sorben nicht.', $b, $this->message($a, $b, 'fischerei.example:quota.ask', [], 'fehler-art'));
        $add('kennung-doppelt', 'Die Nachrichtenkennung wurde schon für einen anderen Inhalt verwendet.', $b, $this->message($a, $b, 'case.list', [], 'fehler'));
        $add('post-unbekannt', 'Keiner der Empfänger ist bekannt.', $b, $this->message($a, $b, 'mail.send', ['recipients' => [$b->entity('niemand', 'Niemand', 'person')['id']]] + $mail, 'fehler-niemand'));
        $add('post-falscher-absender', 'Der Absender der Post gehört nicht zum sendenden Staat.', $b, $this->message($a, $b, 'mail.send', ['mail' => ['from' => $this->milan] + $mail['mail'], 'recipients' => [$this->milan['id']]], 'fehler-absender'));
        $add('nicht-abonniert', 'Navaria hat dieses Thema nicht abonniert.', $a, $this->message($b, $a, 'event.publish', ['event' => $b->sign(Jws::EVENT, [
            'mulink' => '1.0', 'id' => self::uuid('fehler-ereignis'), 'topic' => 'fischerei.example:quota.changed', 'origin' => $b->id, 'source' => $this->sorbenState, 'time' => $this->now(), 'title' => 'Neue Quote', 'visibility' => 'public', 'data' => new stdClass(),
        ])], 'fehler-ereignis'));

        $case = self::uuid('fehler-visum');
        $step = fn (string $action, array $data, ?string $base, array $more = []): string => $this->step($a, $type, $case, $action, 'applicant', $this->clara, $clara, $data, $base, $more);
        $add('pflichtfeld', 'Im Antrag fehlt das Pflichtfeld arrival.', $b, $this->message($a, $b, 'case.step', ['step' => $step('open', ['purpose' => 'Urlaub'], null, $parties)], 'fehler-feld'));
        $add('vorgangsart', 'Diese Vorgangsart ohne Namensraum kennt Sorben nicht.', $b, $this->message($a, $b, 'case.step', ['step' => $this->step($a, ['type' => 'raumfahrt', 'version' => 1], $case, 'open', 'applicant', $this->clara, $clara, $good, null, $parties)], 'fehler-vorgangsart'));
        $add('schritt-unbekannt', 'Der Schritt gehört zu einem Vorgang, den Sorben nicht kennt.', $b, $this->message($a, $b, 'case.step', ['step' => $step('withdraw', [], $b->sign(Jws::ENTRY, ['seq' => 1]))], 'fehler-vorgang'));
        $e1 = $add('antrag', 'Ein gültiger Antrag als Grundlage der nächsten Fälle.', $b, $this->message($a, $b, 'case.step', ['step' => $step('open', $good, null, $parties)], 'fehler-antrag'))['result']['entry'];
        $add('falsche-rolle', 'Die Antragstellerin darf ihr Visum nicht selbst erteilen.', $b, $this->message($a, $b, 'case.step', ['step' => $step('grant', ['validFrom' => '2027-06-01', 'validUntil' => '2027-07-01'], $e1)], 'fehler-rolle'));
        $add('falscher-zustand', 'Ohne Rückfrage gibt es nichts zu beantworten.', $b, $this->message($a, $b, 'case.step', ['step' => $step('answer', ['answer' => 'Ja'], $e1)], 'fehler-zustand'));
        $milan = ['id' => $this->milan['id'], 'address' => $this->milan['address'], 'name' => $this->milan['name'], 'office' => 'Visabeamter'];
        $office = fn (string $action, array $data, string $base): string => $this->step($b, $type, $case, $action, 'authority', $this->office, $milan, $data, $base);
        $e2 = $this->append($b, $office('ask', ['question' => 'Wie lange bleiben Sie?'], $e1));
        $add('veralteter-stand', 'Clara zieht zurück und kennt die Rückfrage noch nicht. Die Quittung enthält den fehlenden Eintrag.', $b, $this->message($a, $b, 'case.step', ['step' => $step('withdraw', [], $e1)], 'fehler-stand'));
        $a->node->cases()->ingest($a->state(), $e1);
        $e3 = $this->append($b, $office('refuse', ['reason' => 'Keine Antwort.'], $e2));
        $add('luecke', 'Navaria fehlt Eintrag 2. Der Fehler ist vorübergehend, Navaria fragt mit case.sync nach.', $a, $this->message($b, $a, 'case.entry', ['entry' => $e3], 'fehler-luecke'));
        $a->node->cases()->ingest($a->state(), $e2);
        $other = $b->sign(Jws::ENTRY, ['status' => 'refused', 'step' => $office('refuse', ['reason' => 'Andere Begründung.'], $e2), 'time' => $this->now()] + Jws::parse($e3, Jws::ENTRY)->payload);
        $a->node->cases()->ingest($a->state(), $e3);
        $add('zwei-fassungen', 'Sorben unterschreibt für Eintrag 3 zwei verschiedene Fassungen. Navaria lehnt ab und hält den Vorgang an.', $a, $this->message($b, $a, 'case.entry', ['entry' => $other], 'fehler-fassung'));

        $this->files['fehler.json'] = [
            'title' => 'Fehlerfälle mit erwarteter Antwort',
            'note' => 'Navaria und Sorben sind verbunden, Delmara ist bei Sorben unbekannt. Die Uhr des Empfängers zeigt time. signed sagt, ob der Fehler in einer unterschriebenen Quittung steht.',
            'cases' => $cases,
        ];
    }
}

/** Übersicht aller Vorgangsarten für `spec/12-vorgangsarten.md`. */
final class TypeOverview
{
    private const CATEGORIES = ['administration' => 'Verwaltung', 'documents' => 'Schriftstücke', 'diplomacy' => 'Diplomatie', 'economy' => 'Wirtschaft'];

    /** Ersetzt den Text zwischen den beiden Marken. */
    public static function fill(string $chapter, string $dir): string
    {
        $parts = preg_split('/(<!-- ANFANG .*? -->\n).*?(<!-- ENDE -->)/s', $chapter, 2, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts) || count($parts) !== 4) {
            throw new RuntimeException('In spec/12-vorgangsarten.md fehlen die Marken ANFANG und ENDE.');
        }

        return $parts[0] . $parts[1] . self::text($dir) . "\n" . $parts[2] . $parts[3];
    }

    private static function text(string $dir): string
    {
        $groups = array_fill_keys(array_keys(self::CATEGORIES), []);
        foreach (glob("{$dir}/*.json") ?: [] as $file) {
            $type = json_decode((string)file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
            $groups[$type['category'] ?? ''][$type['type']] = $type;
        }
        $list = "\n| Vorgangsart | Version | Bezeichnung | Eröffnet | Protokoll |\n| --- | --- | --- | --- | --- |\n";
        $body = '';
        foreach ($groups as $category => $types) {
            ksort($types);
            $body .= $types === [] ? '' : "\n### " . (self::CATEGORIES[$category] ?? 'Weitere') . "\n";
            foreach ($types as $name => $type) {
                $host = $type['host'] === 'opener' ? 'wer eröffnet' : "`{$type['host']}`";
                $list .= "| [`{$name}`](types/{$name}.json) | {$type['version']} | " . self::cell($type['title']) . " | `{$type['opener']}` | {$host} |\n";
                $body .= self::type($type);
            }
        }

        return $list . $body;
    }

    /** @param array<string, mixed> $type */
    private static function type(array $type): string
    {
        $text = "\n#### `{$type['type']}`: {$type['title']}\n\n" . (isset($type['description']) ? $type['description'] . "\n\n" : '');
        $text .= "Eröffnet von `{$type['opener']}`. Das Protokoll führt der Staat " . ($type['host'] === 'opener' ? 'des Eröffnenden' : "von `{$type['host']}`") . ".\n\n| Rolle | Bezeichnung | Arten | Anzahl |\n| --- | --- | --- | --- |\n";
        foreach ($type['roles'] as $name => $role) {
            $min = $role['min'] ?? (($role['optional'] ?? false) ? 0 : 1);
            $count = ($role['many'] ?? false) ? "{$min} bis 50" : ($min === 0 ? '0 oder 1' : '1');
            $text .= "| `{$name}` | " . self::cell($role['title']) . ' | ' . (isset($role['kinds']) ? self::names($role['kinds']) : 'alle') . " | {$count} |\n";
        }
        $states = [];
        foreach ($type['states'] as $name => $state) {
            $states[] = "`{$name}` {$state['title']}" . (($state['final'] ?? false) ? ' (Ende)' : '') . (isset($state['deadline']) ? " (Frist `{$state['deadline']['field']}`, dann `{$state['deadline']['action']}`)" : '');
        }
        $text .= "\nZustände: " . implode(', ', $states) . ".\n\n| Aktion | Wer | Von | Nach | Felder |\n| --- | --- | --- | --- | --- |\n";
        $fields = [];
        $notes = '';
        foreach ($type['actions'] as $name => $action) {
            $list = [];
            foreach ($action['fields'] ?? [] as $field) {
                $list[] = ($field['required'] ?? false) ? "**{$field['name']}**" : $field['name'];
                self::field($fields, $field, '');
            }
            $text .= "| `{$name}` {$action['title']} | " . self::names((array)($action['by'] ?? [$type['opener']])) . ' | ' . self::names((array)($action['from'] ?? [])) . ' | ' . self::names((array)($action['to'] ?? [])) . ' | ' . implode(', ', $list) . " |\n";
            $special = self::special($action);
            $notes .= $special === [] ? '' : "- `{$name}`: " . implode('. ', $special) . ".\n";
        }
        $text .= $notes === '' ? '' : "\nBesonderheiten:\n\n{$notes}";
        if ($fields !== []) {
            $text .= "\n| Feld | Typ | Bezeichnung |\n| --- | --- | --- |\n";
            foreach ($fields as $name => $field) {
                $required = count(array_filter($field['required']));
                $mark = !str_contains($name, '.') || $required === 0 ? '' : ($required === count($field['required']) ? ' (Pflicht)' : ' (teils Pflicht)');
                $text .= "| `{$name}` | " . self::cell(implode(' / ', array_unique($field['types']))) . ' | ' . self::cell(implode(' / ', array_unique($field['titles']))) . "{$mark} |\n";
            }
        }

        return $text;
    }

    /** @param array<string, mixed> $action @return list<string> */
    private static function special(array $action): array
    {
        $special = [];
        if (($action['when'] ?? '') === 'all') {
            $special[] = 'Alle Beteiligten dieser Rollen müssen handeln';
        }
        foreach (['pins' => 'Bestätigt', 'resets' => 'Zustimmungen verfallen:', 'clears' => 'Leert'] as $key => $title) {
            if (isset($action[$key])) {
                $special[] = $title . ' ' . self::names($action[$key]);
            }
        }
        if ($action['concurrent'] ?? false) {
            $special[] = 'Auch bei veraltetem Stand möglich';
        }
        if (isset($action['issues'])) {
            $special[] = "Stellt einen Nachweis `{$action['issues']['kind']}` für `{$action['issues']['subject']}` aus" . (($action['issues']['claims'] ?? []) === [] ? '' : ' mit ' . self::names($action['issues']['claims']));
        }
        if (isset($action['credentialStatus'])) {
            $special[] = "Setzt den Nachweis auf `{$action['credentialStatus']}`";
        }
        if ($action['internal'] ?? false) {
            $special[] = 'Nur für Fristen und Programme';
        }

        return $special;
    }

    /** @param array<string, array{types: list<string>, titles: list<string>, required: list<bool>}> $fields @param array<string, mixed> $field */
    private static function field(array &$fields, array $field, string $prefix): void
    {
        $name = $prefix . $field['name'];
        $limits = [];
        foreach (['min' => 'ab', 'max' => 'höchstens'] as $key => $word) {
            if (isset($field[$key])) {
                $limits[] = "{$word} {$field[$key]}" . match ($field['type']) {
                    'text', 'longtext' => ' Zeichen',
                    'list' => ' Zeilen',
                    default => '',
                };
            }
        }
        if (isset($field['options'])) {
            $limits[] = self::names(array_column($field['options'], 'value'));
        }
        $fields[$name]['types'][] = '`' . $field['type'] . '`' . ($limits === [] ? '' : ', ' . implode(', ', $limits));
        $fields[$name]['titles'][] = $field['title'];
        $fields[$name]['required'][] = $field['required'] ?? false;
        foreach ($field['type'] === 'list' ? $field['fields'] : [] as $column) {
            self::field($fields, $column, "{$name}.");
        }
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        return implode(', ', array_map(static fn (string $n): string => "`{$n}`", $names));
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $check = in_array('--check', $argv, true);
    $dir = dirname(__DIR__) . '/spec/examples';
    $files = (new ExampleBuilder())->files();
    $wrong = 0;
    foreach ($files as $name => $content) {
        if (is_file("{$dir}/{$name}") && file_get_contents("{$dir}/{$name}") === $content) {
            continue;
        }
        $wrong++;
        echo ($check ? 'Abweichung: ' : 'Aktualisiert: ') . "spec/examples/{$name}\n";
        if (!$check) {
            file_put_contents("{$dir}/{$name}", $content);
        }
    }
    foreach (glob("{$dir}/*.json") ?: [] as $file) {
        if (!isset($files[basename($file)])) {
            $wrong++;
            echo 'Gehört nicht zu den Beispielen: spec/examples/' . basename($file) . "\n";
        }
    }
    $chapter = dirname(__DIR__) . '/spec/12-vorgangsarten.md';
    $before = (string)file_get_contents($chapter);
    $after = TypeOverview::fill($before, dirname(__DIR__) . '/spec/types');
    if ($before !== $after) {
        $wrong++;
        echo ($check ? 'Abweichung: ' : 'Aktualisiert: ') . "spec/12-vorgangsarten.md\n";
        if (!$check) {
            file_put_contents($chapter, $after);
        }
    }
    exit($check && $wrong > 0 ? 1 : 0);
}
