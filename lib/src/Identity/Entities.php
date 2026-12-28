<?php

declare(strict_types=1);

namespace MuLink\Identity;

use MuLink\Crypto\Jws;
use MuLink\Federation\Address;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Storage\Like;
use MuLink\Storage\Portions;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\Readable;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Eigene Teilnehmer und das Adressbuch fremder Teilnehmer.
 */
final class Entities
{
    /** Ein Bild kann mehrere hundert Kilobyte haben. Listen und Zwischenspeicher nehmen Bilder nur bis zu diesem Umfang auf, in Byte. */
    private const IMAGES = 2097152;

    /** Kurze Profile kommen gleich mit der Liste. */
    private const SHORT = 2048;

    /** So viele Ämter zeigt ein fremdes Profil. */
    private const MAX_OFFICES = 50;

    /** So viele Adressen fragt eine Seite einzeln nach, bevor sie nimmt, was schon bekannt ist. */
    private const SINGLE = 3;

    /** @var array<string, Entity|null> */
    private array $cache = [];

    /** @var array<string, bool> Staaten, deren Liste dieser Seitenaufruf schon geholt hat */
    private array $listed = [];

    private int $cached = 0;

    public function __construct(private readonly Node $node)
    {
    }

    /**
     * @param array<string, mixed> $profile description, image, website
     */
    public function create(State $state, string $kind, string $name, ?string $localName = null, array $profile = [], bool $listed = true, ?string $accountId = null): Entity
    {
        if (!isset(Entity::KINDS[$kind]) || $kind === 'state') {
            throw new UserError('Diese Art von Teilnehmer gibt es nicht.', 'kind');
        }
        $name = $this->validName($name);
        $this->checkFree($state->id, $kind, $name);
        $local = $localName === null || $localName === '' ? $this->freeName($state, \rtrim(Address::slug($name), '-.')) : \strtolower(\trim($localName));
        if (\preg_match(Address::LOCAL, $local) !== 1) {
            throw new UserError('Die Adresse darf nur Kleinbuchstaben, Ziffern, Punkt und Bindestrich enthalten.', 'local_name');
        }
        if ($this->byName($state, $local) !== null) {
            throw new UserError('Diese Adresse ist schon vergeben.', 'local_name');
        }
        $now = $this->node->clock->now();
        $id = $state->id . '.' . Codec::localId();
        $this->node->db->transaction(function () use ($id, $state, $local, $kind, $name, $profile, $listed, $now, $accountId): void {
            $this->node->db->insert('entity', [
                'id' => $id, 'state_id' => $state->id, 'local_name' => $local, 'kind' => $kind, 'name' => $name, 'profile' => self::cleanProfile($profile),
                'listed' => $listed, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($accountId !== null) {
                $this->node->db->insert('controller', ['entity_id' => $id, 'account_id' => $accountId, 'since' => $now]);
            }
        });

        return $this->local($id);
    }

    private function validName(string $name): string
    {
        $name = Readable::name($name);
        if ($name === '' || \mb_strlen($name) > 120) {
            throw new UserError('Bitte gib einen Namen mit höchstens 120 Zeichen an.', 'name');
        }

        return $name;
    }

    /** Figuren, Firmen und Vereine heißen nicht wie der Staat, eine Behörde oder eines ihrer Ämter. */
    private function checkFree(string $stateId, string $kind, string $name): void
    {
        if (\in_array($kind, Entity::AUTHORITIES, true)) {
            return;
        }
        $kinds = "('" . \implode("', '", Entity::AUTHORITIES) . "')";
        $taken = $this->node->db->all(
            "SELECT name FROM {entity} WHERE state_id = ? AND kind IN {$kinds} AND status = 'active' UNION SELECT p.title FROM {position} p JOIN {entity} e ON e.id = p.institution_id WHERE p.state_id = ? AND p.closed_at IS NULL AND e.kind IN {$kinds} AND e.status = 'active'",
            [$stateId, $stateId]
        );
        $key = Readable::key($name);
        if ($key !== '' && \in_array($key, \array_map(static fn (array $r): string => Readable::key((string)$r['name']), $taken), true)) {
            throw new UserError("„{$name}“ heißt hier schon eine Behörde oder ein Amt. Bitte wähle einen anderen Namen.", 'name');
        }
    }

    private function freeName(State $state, string $wanted): string
    {
        $name = $wanted;
        for ($i = 2; $this->byName($state, $name) !== null; $i++) {
            $name = $wanted . $i;
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private static function cleanProfile(array $profile): array
    {
        $clean = [];
        foreach (['description' => 5000, 'image' => 400000, 'website' => 500, 'title' => 120, 'pronouns' => 40, 'successor' => 200] as $field => $max) {
            if (\is_string($profile[$field] ?? null) && \trim($profile[$field]) !== '') {
                $clean[$field] = \mb_substr(\trim($profile[$field]), 0, $max);
            }
        }

        return $clean;
    }

    /** @param array<string, mixed> $profile */
    public function update(Entity $entity, string $name, array $profile, bool $listed): Entity
    {
        $name = $this->validName($name);
        if ($name !== $entity->name) {
            $this->checkFree($entity->stateId, $entity->kind, $name);
        }
        $this->node->db->update('entity', [
            'name' => $name, 'profile' => self::cleanProfile($profile), 'listed' => $listed, 'updated_at' => $this->node->clock->now(),
        ], ['id' => $entity->id]);
        unset($this->cache[$entity->id]);
        if ($name !== $entity->name) {
            $this->node->fire('entity.changed', ['state' => $entity->stateId, 'entity' => $entity->id]);
        }

        return $this->local($entity->id);
    }

    public function setStatus(Entity $entity, string $status): void
    {
        if (!\in_array($status, ['active', 'retired'], true)) {
            throw new \InvalidArgumentException('Unbekannter Status.');
        }
        // Nach dem Schließen handelt eine Behörde nicht mehr für den Staat. Wer sie wieder eröffnet, entscheidet darüber nicht mit.
        $this->node->db->update('entity', ['status' => $status, 'updated_at' => $this->node->clock->now()] + ($status === 'active' ? [] : ['acts_for_state' => false]), ['id' => $entity->id]);
        unset($this->cache[$entity->id]);
        $this->node->fire('entity.changed', ['state' => $entity->stateId, 'entity' => $entity->id]);
    }

    /** Lässt die Ämter einer Behörde auch für den Staat gelten. Wer das darf, prüft `Authority::mayDelegateState()`. */
    public function setActsForState(Entity $entity, bool $acts): void
    {
        if ($acts && ($entity->kind !== 'institution' || $entity->status !== 'active')) {
            throw new UserError('Für den Staat handeln können nur Behörden, die geöffnet sind.', 'acts_for_state');
        }
        $this->node->db->update('entity', ['acts_for_state' => $acts, 'updated_at' => $this->node->clock->now()], ['id' => $entity->id]);
        unset($this->cache[$entity->id]);
    }

    /**
     * Umzug zu einer neuen Heimat. Beide Profile müssen aufeinander zeigen, sonst gilt der Umzug nicht.
     */
    public function moveTo(Entity $entity, ?string $newId): void
    {
        $this->node->db->update('entity', ['moved_to' => $newId, 'status' => $newId === null ? 'active' : 'moved', 'acts_for_state' => false, 'updated_at' => $this->node->clock->now()], ['id' => $entity->id]);
        unset($this->cache[$entity->id]);
        $this->node->fire('entity.changed', ['state' => $entity->stateId, 'entity' => $entity->id]);
    }

    public function movedFrom(Entity $entity, ?string $oldId): void
    {
        $this->node->db->update('entity', ['moved_from' => $oldId, 'updated_at' => $this->node->clock->now()], ['id' => $entity->id]);
        unset($this->cache[$entity->id]);
    }

    public function findLocal(string $id): ?Entity
    {
        $row = $this->node->db->one('SELECT * FROM {entity} WHERE id = ?', [$id]);

        return $row === null ? null : Entity::fromRow($row, $this->node->states()->get($row['state_id'])->address);
    }

    public function local(string $id): Entity
    {
        return $this->findLocal($id) ?? throw UserError::notFound('Dieser Teilnehmer');
    }

    public function byName(State $state, string $localName): ?Entity
    {
        $row = $this->node->db->one('SELECT * FROM {entity} WHERE state_id = ? AND local_name = ?', [$state->id, $localName]);

        return $row === null ? null : Entity::fromRow($row, $state->address);
    }

    /**
     * Bilder fehlen, wenn sie zusammen zu groß wären. Vollständig ist erst `find()`.
     *
     * @param list<string>|null $kinds
     * @return list<Entity>
     */
    public function listLocal(State $state, ?array $kinds = null, bool $onlyListed = false, string $search = ''): array
    {
        $sql = 'FROM {entity} e WHERE e.state_id = ?';
        $params = [$state->id];
        if ($kinds !== null) {
            $sql .= ' AND e.kind IN (' . \implode(',', \array_fill(0, \count($kinds), '?')) . ')';
            \array_push($params, ...$kinds);
        }
        if ($onlyListed) {
            $sql .= " AND e.listed = 1 AND e.status = 'active'";
        }
        if ($search !== '') {
            $sql .= " AND (LOWER(e.name) LIKE ? ESCAPE '!' OR e.local_name LIKE ? ESCAPE '!')";
            $like = Like::contains($search);
            \array_push($params, $like, $like);
        }

        return \array_map(
            static fn (array $row): Entity => Entity::fromRow($row, $state->address),
            $this->short('entity', 'e.id, e.state_id, e.local_name, e.kind, e.name, e.status, e.listed, e.moved_to, e.moved_from, e.acts_for_state', $sql . ' ORDER BY e.name, e.id', $params)
        );
    }

    /**
     * Zeilen für eine Liste. Lange Profile stecken voller Bilddaten und kommen nur mit, solange sie zusammen in `IMAGES` passen.
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function short(string $table, string $columns, string $from, array $params): array
    {
        $rows = $this->node->db->all("SELECT {$columns}, CASE WHEN LENGTH(e.profile) <= " . self::SHORT . " THEN e.profile ELSE '' END AS profile, LENGTH(e.profile) AS size {$from}", $params);
        $index = [];
        $bytes = 0;
        foreach ($rows as $row) {
            if ((int)$row['size'] > self::SHORT && $bytes + (int)$row['size'] <= self::IMAGES) {
                $bytes += (int)$row['size'];
                $index[] = $row;
            }
        }
        $profiles = [];
        foreach (Portions::read($this->node->db, $table, $index) as $row) {
            $profiles[$row['id']] = $row['profile'];
        }

        return \array_map(static fn (array $row): array => ['profile' => $profiles[$row['id']] ?? $row['profile']] + $row, $rows);
    }

    /** Figuren und Institutionen, die ein Konto führt. @return list<Entity> */
    public function controlledBy(string $accountId, ?State $state = null): array
    {
        $rows = $this->node->db->all(
            'SELECT e.* FROM {entity} e JOIN {controller} c ON c.entity_id = e.id WHERE c.account_id = ?' . ($state === null ? '' : ' AND e.state_id = ?') . ' ORDER BY e.name, e.id',
            $state === null ? [$accountId] : [$accountId, $state->id]
        );

        return \array_map(fn (array $row): Entity => Entity::fromRow($row, $this->node->states()->get($row['state_id'])->address), $rows);
    }

    public function isController(string $entityId, string $accountId): bool
    {
        return $this->node->db->value('SELECT 1 FROM {controller} WHERE entity_id = ? AND account_id = ?', [$entityId, $accountId]) !== null;
    }

    /** @return list<string> */
    public function accountsOf(string $entityId): array
    {
        return \array_column($this->node->db->all('SELECT account_id FROM {controller} WHERE entity_id = ?', [$entityId]), 'account_id');
    }

    /**
     * Konten zu mehreren Figuren, mit einer Abfrage.
     *
     * @param list<string> $entityIds
     * @return array<string, list<string>>
     */
    public function accountsByEntity(array $entityIds): array
    {
        $accounts = [];
        foreach ($entityIds === [] ? [] : $this->node->db->all('SELECT entity_id, account_id FROM {controller} WHERE entity_id IN (' . \implode(',', \array_fill(0, \count($entityIds), '?')) . ') ORDER BY since, account_id', $entityIds) as $row) {
            $accounts[$row['entity_id']][] = $row['account_id'];
        }

        return $accounts;
    }

    public function addController(Entity $entity, string $accountId): void
    {
        $this->node->db->insertIfMissing('controller', ['entity_id' => $entity->id, 'account_id' => $accountId, 'since' => $this->node->clock->now()]);
    }

    public function removeController(Entity $entity, string $accountId): void
    {
        $this->node->db->delete('controller', ['entity_id' => $entity->id, 'account_id' => $accountId]);
    }

    /** Signiertes öffentliches Profil. Es nennt weder Konto noch andere Figuren desselben Spielers. */
    public function signedProfile(State $state, Entity $entity): string
    {
        $offices = [];
        foreach ($entity->kind === 'person' ? $this->node->authority()->officesOf($entity->id) : [] as $office) {
            $offices[] = [
                'institution' => ['id' => $office['principal_id'], 'name' => $office['principal_name']],
                'title' => $office['title'],
                'since' => $this->node->clock->iso((int)$office['since']),
            ];
        }
        $payload = [
            'mulink' => Version::PROTOCOL, 'id' => $entity->id, 'state' => $state->id, 'address' => $entity->address, 'kind' => $entity->kind, 'name' => $entity->name,
            'status' => $entity->status, 'listed' => $entity->listed, 'time' => $this->node->clock->iso(), 'profile' => $entity->profile === [] ? new \stdClass() : $entity->profile, 'offices' => $offices,
        ];
        if ($entity->movedTo !== null) {
            $payload['movedTo'] = $entity->movedTo;
        }
        if ($entity->movedFrom !== null) {
            $payload['movedFrom'] = $entity->movedFrom;
        }

        return $this->node->states()->sign($state, Jws::ENTITY, $payload);
    }

    /** Übernimmt ein signiertes Profil in das Adressbuch. */
    public function remember(string $stateId, mixed $compact): Entity
    {
        $jws = Jws::parse($compact, Jws::ENTITY);
        $p = $jws->payload;
        $this->node->discovery()->get($stateId)->keys->check($jws, Clock::parse($p['time'] ?? null), true);
        if (
            !Entity::isId($p['id'] ?? null) || Entity::stateOf($p['id']) !== $stateId || !\is_string($p['name'] ?? null) || \trim($p['name']) === '' || !\is_string($p['address'] ?? null)
            || \preg_match(Address::LOCAL, \explode('@', $p['address'])[0]) !== 1
        ) {
            throw new ProtocolError('invalid_data', 'Das Profil des Teilnehmers ist unvollständig.');
        }
        $kind = Codec::text($p['kind'] ?? null, 40);
        $row = [
            'state_id' => $stateId, 'address' => $this->trustedAddress($stateId, $p['address']), 'kind' => isset(Entity::KINDS[$kind]) ? $kind : 'person', 'name' => \mb_substr($p['name'], 0, 120),
            'profile' => self::cleanForeign((\is_array($p['profile'] ?? null) ? $p['profile'] : []) + $p), 'fetched_at' => $this->node->clock->now(),
        ];
        if (!$this->node->db->insertIfMissing('known_entity', ['id' => $p['id']] + $row)) {
            $this->node->db->update('known_entity', $row, ['id' => $p['id']]);
        }
        unset($this->cache[$p['id']]);

        return $this->find($p['id']);
    }

    /**
     * Angaben eines fremden Teilnehmers. Was nicht die erwartete Form hat, fällt weg.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed> `status` steht vorn, danach sucht `search()`
     */
    private static function cleanForeign(array $p): array
    {
        $offices = [];
        foreach (\is_array($p['offices'] ?? null) ? \array_slice($p['offices'], 0, self::MAX_OFFICES) : [] as $office) {
            $title = \is_array($office) ? Codec::text($office['title'] ?? null, 120) : '';
            if ($title !== '') {
                $body = $office['institution'] ?? null;
                $offices[] = [
                    'title' => $title, 'institution' => \is_array($body) && Entity::isId($body['id'] ?? null) ? ['id' => $body['id'], 'name' => Codec::text($body['name'] ?? null, 120)] : null,
                    'since' => Clock::isTime($office['since'] ?? null) ? $office['since'] : null,
                ];
            }
        }

        return [
            'status' => \in_array($p['status'] ?? null, ['retired', 'moved'], true) ? $p['status'] : 'active', 'listed' => ($p['listed'] ?? false) === true, 'offices' => $offices,
            'movedTo' => Entity::isId($p['movedTo'] ?? null) ? $p['movedTo'] : null, 'movedFrom' => Entity::isId($p['movedFrom'] ?? null) ? $p['movedFrom'] : null,
        ] + self::cleanProfile($p);
    }

    /** @param array<string, mixed> $row Zeile aus `known_entity` */
    private static function foreign(array $row): Entity
    {
        $profile = self::cleanForeign(Codec::stored($row['profile']));

        return new Entity($row['id'], $row['state_id'], $row['kind'], $row['name'], $row['address'], $profile, $profile['status'], $profile['listed'], false, \explode('@', $row['address'])[0], $profile['movedTo'], $profile['movedFrom']);
    }

    /** Der Teil hinter dem @ kommt immer aus dem geprüften Profil, damit sich niemand mit fremden Adressen schmückt. */
    public function trustedAddress(string $stateId, string $address): string
    {
        $home = $this->node->discovery()->known($stateId)?->address;
        $local = \explode('@', $address)[0];

        return $home === null || \preg_match(Address::LOCAL, $local) !== 1 ? '' : \mb_substr($local . '@' . $home, 0, 255);
    }

    /** Eigener oder bekannter fremder Teilnehmer. */
    public function find(string $id): ?Entity
    {
        if (!\array_key_exists($id, $this->cache)) {
            $entity = $this->findLocal($id);
            if ($entity === null) {
                $row = $this->node->db->one('SELECT * FROM {known_entity} WHERE id = ?', [$id]);
                $entity = $row === null ? null : self::foreign($row);
            }
            $this->cached += \strlen($entity?->text('image') ?? '');
            if ($this->cached > self::IMAGES) {
                $this->forget();
            }
            $this->cache[$id] = $entity;
        }

        return $this->cache[$id];
    }

    /** Merkt sich Namen aus geprüften Nachrichten, ohne ein vollständiges Profil zu überschreiben. */
    public function mention(string $id, string $name, string $address, string $kind = 'person'): void
    {
        if (Entity::isId($id) && $this->node->states()->find(Entity::stateOf($id)) === null && isset(Entity::KINDS[$kind])) {
            $this->node->db->insertIfMissing('known_entity', [
                'id' => $id, 'state_id' => Entity::stateOf($id), 'address' => $address === '' ? '' : $this->trustedAddress(Entity::stateOf($id), $address), 'kind' => $kind, 'name' => \mb_substr($name, 0, 120), 'profile' => '{}', 'fetched_at' => 0,
            ]);
            unset($this->cache[$id]);
        }
    }

    /** Löst eine Adresse wie clara@navaria.example oder eine Kennung auf, bei Bedarf beim Heimatstaat. */
    public function resolve(string $input): Entity
    {
        $input = \trim($input);
        if (Entity::isId($input)) {
            $known = $this->find($input);
            if ($known !== null && ($known->isLocal || $known->address !== '')) {
                return $known;
            }

            return $this->fetch(Entity::stateOf($input), ['id' => $input]);
        }
        if (!\str_contains($input, '@')) {
            $address = Address::state($input);
            $local = $this->node->states()->byAddress($address);
            $stateId = $local->id ?? $this->stateByAddress($address);

            return $this->find($stateId . '.state') ?? $this->fetch($stateId, ['id' => $stateId . '.state']);
        }
        [$name, $address] = Address::split($input);
        $local = $this->node->states()->byAddress($address);
        if ($local !== null) {
            return $this->byName($local, $name) ?? throw new UserError("Unter {$input} ist niemand bekannt.", 'address');
        }
        $stateId = $this->stateByAddress($address);
        if ($this->node->http->requests() >= self::SINGLE) {
            // Viele Adressen auf einer Seite, etwa 50 Empfänger: Dann genügt, was hier schon über sie steht.
            $known = $this->stored($stateId, $input) ?? $this->fromList($stateId, $input);
            if ($known !== null) {
                return $known;
            }
        }
        try {
            return $this->fetch($stateId, ['name' => $name]);
        } catch (ProtocolError $e) {
            $row = $this->node->db->one('SELECT id FROM {known_entity} WHERE state_id = ? AND address = ?', [$stateId, $name . '@' . $address]);
            if ($row !== null && $e->errorCode === 'unavailable') {
                return $this->find($row['id']);
            }
            throw $e->errorCode === 'not_found' || $e->errorCode === 'unknown_recipient' ? new UserError("Unter {$input} ist niemand bekannt.", 'address') : $e;
        }
    }

    private function stored(string $stateId, string $address): ?Entity
    {
        $id = $this->node->db->value('SELECT id FROM {known_entity} WHERE state_id = ? AND address = ?', [$stateId, \strtolower(\ltrim($address, '@'))]);

        return $id === null ? null : $this->find($id);
    }

    /** Fragt einmal je Seitenaufruf nach der Liste eines Staates. Das ersetzt bis zu 50 einzelne Abrufe. */
    private function fromList(string $stateId, string $address): ?Entity
    {
        if (isset($this->listed[$stateId]) || !$this->node->http->mayAsk()) {
            return null;
        }
        $this->listed[$stateId] = true;
        try {
            $this->syncDirectory($stateId, null, 0, 1);
        } catch (ProtocolError) {
            return null; // Dann eben einzeln.
        }

        return $this->stored($stateId, $address);
    }

    /** Holt den aktuellen Stand eines fremden Teilnehmers. */
    public function refresh(Entity $entity): Entity
    {
        return $entity->isLocal ? $this->local($entity->id) : $this->fetch($entity->stateId, ['id' => $entity->id]);
    }

    private function stateByAddress(string $address): string
    {
        $row = $this->node->db->one('SELECT id FROM {known_state} WHERE address = ? ORDER BY fetched_at DESC LIMIT 1', [$address]);

        return $row['id'] ?? $this->node->discovery()->find($address)->id;
    }

    /** @param array<string, string> $params */
    private function fetch(string $stateId, array $params): Entity
    {
        $response = $this->node->discovery()->query($stateId, 'entities', $params);
        $data = $response->data();
        if ($response->status !== 200 || !isset($data['entity'])) {
            throw new ProtocolError($response->status >= 500 ? 'unavailable' : 'not_found', 'Der Teilnehmer wurde beim Heimatstaat nicht gefunden.');
        }
        $found = Jws::parse($data['entity'], Jws::ENTITY)->payload;
        if (isset($params['id']) ? ($found['id'] ?? null) !== $params['id'] : \explode('@', Codec::text($found['address'] ?? null, 255))[0] !== ($params['name'] ?? '')) {
            throw new ProtocolError('invalid_data', 'Der Heimatstaat hat einen anderen Teilnehmer geschickt.');
        }
        try {
            return $this->remember($stateId, $data['entity']);
        } catch (ProtocolError $e) {
            if ($e->errorCode !== 'unknown_key') {
                throw $e;
            }
            $this->node->discovery()->refresh($stateId);

            return $this->remember($stateId, $data['entity']);
        }
    }

    /**
     * Lädt die öffentlich gelisteten Teilnehmer eines Partners.
     *
     * @return array{after: ?string, page: int}|null wo es weitergeht, wenn der Partner langsam antwortet
     */
    public function syncDirectory(string $stateId, ?string $after = null, int $page = 0, int $pages = 20): ?array
    {
        if ($this->node->discovery()->get($stateId)->endpoint('entities') === null) {
            return null;
        }
        $start = \microtime(true);
        for (; $page < $pages; $page++) {
            if (\microtime(true) - $start > 5) {
                return ['after' => $after, 'page' => $page];
            }
            $data = $this->node->discovery()->query($stateId, 'entities', ['listed' => 1, 'after' => $after], 4194304)->decode();
            // Eine Seite hat höchstens 50 Einträge.
            foreach (\is_array($data['entities'] ?? null) ? \array_slice($data['entities'], 0, 50) : [] as $compact) {
                $this->remember($stateId, $compact);
            }
            $after = $data['next'] ?? null;
            if (!\is_string($after) || $after === '') {
                break;
            }
        }

        return null;
    }

    /**
     * Suche im internationalen Adressbuch: eigene gelistete und bekannte fremde Teilnehmer.
     *
     * @param list<string>|null $kinds
     * @return list<Entity>
     */
    public function search(State $state, string $term = '', ?array $kinds = null, ?string $stateId = null, int $limit = 100): array
    {
        $found = $stateId === null || $stateId === $state->id ? $this->listLocal($state, $kinds, true, $term) : [];
        if ($stateId !== $state->id) {
            $sql = "FROM {known_entity} e JOIN {peer} p ON p.peer_id = e.state_id AND p.state_id = ? AND p.status = 'connected' WHERE e.profile NOT LIKE '{\"status\":\"retired\"%' AND e.profile NOT LIKE '{\"status\":\"moved\"%'";
            $params = [$state->id];
            if ($stateId !== null) {
                $sql .= ' AND e.state_id = ?';
                $params[] = $stateId;
            }
            if ($kinds !== null) {
                $sql .= ' AND e.kind IN (' . \implode(',', \array_fill(0, \count($kinds), '?')) . ')';
                \array_push($params, ...$kinds);
            }
            if ($term !== '') {
                $sql .= " AND (LOWER(e.name) LIKE ? ESCAPE '!' OR e.address LIKE ? ESCAPE '!')";
                $like = Like::contains($term);
                \array_push($params, $like, $like);
            }
            foreach ($this->short('known_entity', 'e.id, e.state_id, e.kind, e.name, e.address', $sql . ' ORDER BY e.name, e.id LIMIT ' . $limit, $params) as $row) {
                $entity = self::foreign($row);
                if ($entity->status === 'active') {
                    $found[] = $entity;
                }
            }
            // Staaten auf demselben Host brauchen keinen Zwischenspeicher.
            foreach ($this->node->states()->all() as $other) {
                if ($other->id !== $state->id && ($stateId === null || $stateId === $other->id) && $this->node->peers()->isConnected($state, $other->id)) {
                    \array_push($found, ...$this->listLocal($other, $kinds, true, $term));
                }
            }
        }
        \usort($found, static fn (Entity $a, Entity $b): int => \strcasecmp($a->name, $b->name));

        return \array_slice($found, 0, $limit);
    }

    public function name(string $id): string
    {
        return $this->find($id)->name ?? 'Unbekannt';
    }

    /** @param list<string> $kinds */
    public function isKind(string $id, array $kinds): bool
    {
        return \in_array($this->find($id)?->kind, $kinds, true);
    }

    public function forget(): void
    {
        $this->cache = [];
        $this->cached = 0;
        $this->listed = [];
    }
}
