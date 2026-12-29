<?php

declare(strict_types=1);

namespace MuLink\Federation;

use MuLink\Crypto\Jws;
use MuLink\Crypto\KeyLog;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\Readable;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Verwaltet die Staaten dieser Instanz, ihre Schlüssel und ihre Profile.
 */
final class States
{
    /** Ab so vielen Betriebsschlüsseln sind Wechsel ohne Anlass nicht mehr möglich. */
    private const ROUTINE_KEYS = 16;

    /** @var array<string, State>|null */
    private ?array $states = null;

    /** @var array<string, array{string, string}> */
    private array $signing = [];

    public function __construct(private readonly Node $node)
    {
    }

    /** @return array<string, State> */
    public function all(): array
    {
        if ($this->states === null) {
            $this->states = [];
            foreach ($this->node->db->all('SELECT * FROM {state} ORDER BY is_default DESC, created_at, id') as $row) {
                $this->states[$row['id']] = State::fromRow($row, $this->node->config->address);
            }
        }

        return $this->states;
    }

    public function find(string $id): ?State
    {
        return $this->all()[$id] ?? null;
    }

    public function get(string $id): State
    {
        return $this->find($id) ?? throw UserError::notFound('Der Staat');
    }

    public function byHandle(string $handle): ?State
    {
        foreach ($this->all() as $state) {
            if ($state->handle === $handle) {
                return $state;
            }
        }

        return null;
    }

    public function byAddress(string $address): ?State
    {
        foreach ($this->all() as $state) {
            if ($state->address === $address || (!$state->isDefault ? false : $state->address . '/' . $state->handle === $address)) {
                return $state;
            }
        }

        return null;
    }

    public function default(): ?State
    {
        return \array_values($this->all())[0] ?? null;
    }

    /** Wörter, die im Kürzel nichts beitragen */
    private const COMMON = '/^(das|der|die|freie[rs]?|gro(ss|ß)?herzogtum|herzogtum|f(ue|ü)rstentum|k(oe|ö)nigreich|kaiserreich|republik|bundesrepublik|staat|stadtstaat|union|von|und)$/iu';

    /** Name ohne Staatsform: „Freie Republik Navaria“ wird zu „Navaria“. */
    public static function shortName(string $name): string
    {
        $words = \preg_split('/\s+/u', \trim($name)) ?: [];

        return \implode(' ', \array_filter($words, static fn (string $word): bool => \preg_match(self::COMMON, $word) !== 1) ?: $words);
    }

    /** Kürzel aus dem Namen des Staates: „Republik Navaria“ wird zu „navaria“. */
    public static function suggestHandle(string $name): string
    {
        $handle = \strtr(\mb_strtolower(self::shortName($name)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ç' => 'c', 'ñ' => 'n']);
        $handle = \trim(\substr(\trim((string)\preg_replace('/[^a-z0-9]+/', '-', $handle), '-'), 0, 40), '-');

        return $handle === '' ? 'staat' : $handle;
    }

    /** @param array<string, mixed> $profile description, flag, website, contact, language, color */
    public function create(string $name, string $handle, array $profile = []): State
    {
        $name = Readable::name($name);
        $handle = \strtolower(\trim($handle));
        if ($name === '' || \mb_strlen($name) > 120) {
            throw new UserError('Bitte gib einen Namen mit höchstens 120 Zeichen an.', 'name');
        }
        if (\preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/', $handle) !== 1) {
            throw new UserError('Das Kürzel darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten.', 'handle');
        }
        if ($this->byHandle($handle) !== null) {
            throw new UserError('Dieses Kürzel ist schon vergeben.', 'handle');
        }
        $rootPair = \sodium_crypto_sign_keypair();
        $rootPublic = \sodium_crypto_sign_publickey($rootPair);
        $rootSecret = \sodium_crypto_sign_secretkey($rootPair);
        $id = KeyLog::stateId($rootPublic);
        $now = $this->node->clock->now();

        return $this->node->db->transaction(function () use ($id, $name, $handle, $profile, $rootPublic, $rootSecret, $now): State {
            $public = $this->addKey($id, 'k1', $now);
            $log = [KeyLog::entry($id, 0, $this->node->clock->iso($now), null, $rootPublic, [
                ['kid' => 'k1', 'public' => Codec::b64($public), 'status' => 'active', 'since' => $this->node->clock->iso($now)],
            ], $rootSecret)];
            $this->node->db->insert('state', [
                'id' => $id, 'handle' => $handle, 'name' => $name, 'is_default' => $this->all() === [], 'profile' => $profile, 'status' => 'active',
                'root_public' => Codec::b64($rootPublic), 'root_secret' => $this->node->vault->seal($rootSecret), 'revision' => 0, 'profile_jws' => '',
                'key_log' => $log, 'successor' => null, 'created_at' => $now,
            ]);
            $this->states = null;
            $this->node->db->insert('entity', [
                'id' => $id . '.state', 'state_id' => $id, 'local_name' => 'staat', 'kind' => 'state', 'name' => $name, 'profile' => [],
                'listed' => true, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->publish($id);

            return $this->get($id);
        });
    }

    private function addKey(string $stateId, string $kid, int $since): string
    {
        $pair = \sodium_crypto_sign_keypair();
        $public = \sodium_crypto_sign_publickey($pair);
        $this->node->db->insert('state_key', [
            'state_id' => $stateId, 'kid' => $kid, 'public' => Codec::b64($public),
            'secret' => $this->node->vault->seal(\sodium_crypto_sign_secretkey($pair)), 'status' => 'active', 'since' => $since, 'until' => null,
        ]);

        return $public;
    }

    /** @param array<string, mixed> $payload */
    public function sign(State $state, string $type, array $payload): string
    {
        if (!isset($this->signing[$state->id])) {
            $row = $this->node->db->one(
                "SELECT kid, secret FROM {state_key} WHERE state_id = ? AND status = 'active' ORDER BY since DESC, kid DESC",
                [$state->id]
            ) ?? throw new \RuntimeException('Der Staat hat keinen aktiven Schlüssel.');
            $this->signing[$state->id] = [$state->id . '#' . $row['kid'], $this->node->vault->open($row['secret'])];
        }
        [$kid, $secret] = $this->signing[$state->id];

        return Jws::sign($type, $kid, $payload, $secret);
    }

    /** @param array<string, mixed> $profile */
    public function update(State $state, string $name, array $profile): State
    {
        $name = Readable::name($name);
        if ($name === '' || \mb_strlen($name) > 120) {
            throw new UserError('Bitte gib einen Namen mit höchstens 120 Zeichen an.', 'name');
        }
        $this->node->db->update('state', ['name' => $name, 'profile' => $profile + $state->profile], ['id' => $state->id]);
        $this->node->db->update('entity', ['name' => $name, 'updated_at' => $this->node->clock->now()], ['id' => $state->entityId()]);
        $this->publish($state->id);
        $this->node->peers()->announceProfile($this->get($state->id));

        return $this->get($state->id);
    }

    /** Erneuert das signierte Profil. */
    public function publish(string $stateId): void
    {
        $this->node->db->transaction(function () use ($stateId): void {
            $this->node->db->lock('state:' . $stateId);
            $row = $this->node->db->one('SELECT * FROM {state} WHERE id = ?', [$stateId]);
            $this->states = null;
            $state = State::fromRow($row, $this->node->config->address);
            $endpoints = [];
            foreach (['inbox', 'entities', 'events', 'status', 'services', 'registers', 'definitions', 'authorize', 'token', 'jwks'] as $name) {
                if ($this->node->areas()->hasEndpoint($state, $name)) {
                    $endpoints[$name] = $this->node->config->urls->endpoint($name, $state);
                }
            }
            $endpoints['compose'] = $this->node->config->urls->page('neu', $state);
            $payload = [
                'mulink' => Version::PROTOCOL,
                'id' => $state->id,
                'revision' => $state->revision + 1,
                'time' => $this->node->clock->iso(),
                'status' => $state->status,
                'address' => $state->address,
                'name' => $state->name,
                'description' => $state->text('description'),
                'language' => $state->text('language') ?: 'de',
                'endpoints' => $endpoints,
                'capabilities' => $this->node->modules()->capabilities($state),
                'limits' => ['maxMessageBytes' => $this->node->config->maxMessageBytes],
                'peers' => $this->node->settings->get($stateId, 'share_peers', true) ? $this->node->peers()->publicList($state) : [],
                'keyLog' => Codec::stored($row['key_log']),
            ];
            foreach (['flag', 'website', 'contact', 'color'] as $field) {
                if ($state->text($field) !== '') {
                    $payload[$field] = $state->text($field);
                }
            }
            if ($state->successor !== null) {
                $payload['successor'] = $state->successor;
            }
            $this->node->db->update('state', ['revision' => $state->revision + 1, 'profile_jws' => $this->fitting($state, $payload)], ['id' => $stateId]);
            $this->states = null;
        });
        $this->node->discovery()->forget($stateId);
        $this->node->fire('profile.published', ['state' => $stateId]);
    }

    /**
     * Unterschreibt das Profil. Passt es nicht in die erlaubte Größe, entfällt Freiwilliges, das Größte zuerst.
     *
     * @param array<string, mixed> $payload
     */
    private function fitting(State $state, array $payload): string
    {
        foreach (['', 'flag', 'peers', 'description'] as $field) {
            unset($payload[$field]);
            $jws = $this->sign($state, Jws::PROFILE, $payload);
            if (\strlen($jws) <= Profile::MAX_BYTES) {
                return $jws;
            }
        }
        throw new UserError('Die Schlüsselakte ist zu lang geworden. Andere Staaten nähmen das Profil nicht mehr an.');
    }

    public function profileJws(State $state): string
    {
        return (string)$this->node->db->value('SELECT profile_jws FROM {state} WHERE id = ?', [$state->id]);
    }

    /** Inhalt von `/.well-known/mulink.json`. @return array<string, mixed> */
    public function hostDocument(): array
    {
        $states = [];
        foreach ($this->all() as $state) {
            $states[] = [
                'id' => $state->id,
                'address' => $state->address,
                'handle' => $state->handle,
                'name' => $state->name,
                'default' => $state->isDefault,
                'profile' => $this->profileJws($state),
            ];
        }

        return [
            'mulink' => Version::PROTOCOL,
            'software' => ['name' => $this->node->config->software, 'version' => $this->node->config->version],
            'states' => $states,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function keys(State $state): array
    {
        return $this->node->db->all('SELECT kid, public, status, since, until FROM {state_key} WHERE state_id = ? ORDER BY since DESC, kid DESC', [$state->id]);
    }

    /**
     * Ersetzt den Betriebsschlüssel.
     *
     * @param bool $compromised Der alte Schlüssel gilt als widerrufen und nicht nur als ersetzt.
     * @param string|null $recovery Inhalt der Wiederherstellungsdatei, wenn der Stammschlüssel nicht auf dem Server liegt
     * @param bool $older Auch alle früheren Schlüssel sind widerrufen, etwa weil eine alte Sicherung in fremde Hände geraten ist.
     */
    public function rotateKey(State $state, bool $compromised = false, ?string $recovery = null, bool $older = false): void
    {
        $rootSecret = $this->rootSecret($state, $recovery);
        // Jeder Wechsel verlängert das Profil, und dessen Größe ist begrenzt. Für den Notfall bleibt Platz.
        if (!$compromised && \count($this->keys($state)) >= self::ROUTINE_KEYS) {
            throw new UserError('Dieser Staat hat seinen Schlüssel schon ' . (self::ROUTINE_KEYS - 1) . ' Mal gewechselt. Weitere Wechsel sind nur noch möglich, wenn der Schlüssel in fremde Hände geraten ist.');
        }
        $this->node->db->transaction(function () use ($state, $compromised, $older, $rootSecret): void {
            $this->node->db->lock('state:' . $state->id);
            $now = $this->node->clock->now();
            if ($compromised && $older) {
                $this->node->db->update('state_key', ['status' => 'revoked'], ['state_id' => $state->id, 'status' => 'retired']);
            }
            $count = (int)$this->node->db->value('SELECT COUNT(*) FROM {state_key} WHERE state_id = ?', [$state->id]);
            $this->node->db->update('state_key', ['status' => $compromised ? 'revoked' : 'retired', 'until' => $now, 'secret' => ''], ['state_id' => $state->id, 'status' => 'active']);
            $this->addKey($state->id, 'k' . ($count + 1), $now);
            $this->appendKeyLog($state, $rootSecret, \sodium_crypto_sign_publickey_from_secretkey($rootSecret));
        });
        unset($this->signing[$state->id]);
        $this->publish($state->id);
        if ($compromised) {
            $this->node->messenger()->resign($this->get($state->id));
        }
        $this->node->peers()->announceProfile($this->get($state->id));
    }

    /** Ersetzt den Stammschlüssel. Die Kennung des Staates bleibt gleich. */
    public function rotateRoot(State $state, ?string $recovery = null): void
    {
        $old = $this->rootSecret($state, $recovery);
        $pair = \sodium_crypto_sign_keypair();
        $this->node->db->transaction(function () use ($state, $old, $pair): void {
            $this->node->db->lock('state:' . $state->id);
            $this->appendKeyLog($state, $old, \sodium_crypto_sign_publickey($pair));
            $this->node->db->update('state', [
                'root_public' => Codec::b64(\sodium_crypto_sign_publickey($pair)),
                'root_secret' => $this->node->vault->seal(\sodium_crypto_sign_secretkey($pair)),
            ], ['id' => $state->id]);
        });
        $this->publish($state->id);
        $this->node->peers()->announceProfile($this->get($state->id));
    }

    private function appendKeyLog(State $state, string $signingRoot, string $newRootPublic): void
    {
        $log = Codec::stored($this->node->db->value('SELECT key_log FROM {state} WHERE id = ?', [$state->id]));
        $keys = [];
        foreach (\array_reverse($this->keys($state)) as $row) {
            $key = ['kid' => $row['kid'], 'public' => $row['public'], 'status' => $row['status'], 'since' => $this->node->clock->iso((int)$row['since'])];
            if ($row['until'] !== null) {
                $key['until'] = $this->node->clock->iso((int)$row['until']);
            }
            $keys[] = $key;
        }
        $log[] = KeyLog::entry($state->id, \count($log), $this->node->clock->iso(), \end($log), $newRootPublic, $keys, $signingRoot);
        KeyLog::verify($state->id, $log);
        $this->node->db->update('state', ['key_log' => $log], ['id' => $state->id]);
        $this->states = null;
    }

    private function rootSecret(State $state, ?string $recovery): string
    {
        $row = $this->node->db->one('SELECT root_secret, root_public FROM {state} WHERE id = ?', [$state->id]);
        if (($row['root_secret'] ?? '') !== '') {
            return $this->node->vault->open($row['root_secret']);
        }
        if ($recovery === null || \trim($recovery) === '') {
            throw new UserError('Der Stammschlüssel liegt nicht auf dem Server. Bitte wähle deine Wiederherstellungsdatei aus.', 'recovery');
        }
        $data = Codec::stored($recovery);
        $secret = \base64_decode((string)($data['rootSecret'] ?? ''), true);
        if (
            $secret === false || \strlen($secret) !== \SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            || Codec::b64(\sodium_crypto_sign_publickey_from_secretkey($secret)) !== $row['root_public']
        ) {
            throw new UserError('Diese Wiederherstellungsdatei gehört nicht zum aktuellen Stammschlüssel des Staates.', 'recovery');
        }

        return $secret;
    }

    public function recoveryFile(State $state): string
    {
        return (string)\json_encode([
            'mulink' => Version::PROTOCOL,
            'kind' => 'recovery',
            'state' => $state->id,
            'name' => $state->name,
            'address' => $state->address,
            'hinweis' => 'Diese Datei beweist, dass dir der Staat gehört. Bewahre sie sicher auf und gib sie niemandem.',
            'rootSecret' => \base64_encode($this->rootSecret($state, null)),
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /** Entfernt den Stammschlüssel vom Server, nachdem die Datei gesichert ist. */
    public function removeRootSecret(State $state): void
    {
        $this->node->db->update('state', ['root_secret' => null], ['id' => $state->id]);
        $this->states = null;
    }

    /** Kündigt das Ende an (`closing`), schließt den Staat (`closed`) oder nimmt beides zurück (`active`). */
    /** Ein umgezogener Staat handelt nur noch am neuen Ort. Zwei Server mit denselben Schlüsseln kämen sich in die Quere. */
    public function requireHere(State $state): void
    {
        if ($this->get($state->id)->status === 'moved') {
            throw new UserError($state->name . ' ist umgezogen. Bitte verwende die neue Adresse.');
        }
    }

    public function setStatus(State $state, string $status, ?string $successor = null): void
    {
        if (!\in_array($status, ['active', 'closing', 'closed', 'moved'], true)) {
            throw new \InvalidArgumentException('Unbekannter Status.');
        }
        $this->node->db->update('state', ['status' => $status, 'successor' => $successor ?: null], ['id' => $state->id]);
        $this->publish($state->id);
        $this->node->peers()->announceProfile($this->get($state->id));
    }

    public function forget(): void
    {
        $this->states = null;
        $this->signing = [];
    }
}
