<?php

declare(strict_types=1);

namespace MuLink\Apps;

use MuLink\Cases\Definition;
use MuLink\Federation\State;
use MuLink\Http\Outbound;
use MuLink\Http\Url;
use MuLink\Identity\Actor;
use MuLink\Identity\Authority;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Services\Stream;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Angeschlossene Anwendungen: Zugangsschlüssel mit begrenzten Befugnissen und Zustellung per Webhook.
 */
final class Apps
{
    /** Anfragen je Minute: ohne eigene Angabe, wenigstens und höchstens */
    public const RATE = 600;
    public const RATE_MIN = 10;
    public const RATE_MAX = 6000;

    /** So viele Sekunden wartet der Server auf die Antwort eines Webhooks, bei Anwendungen von Behörden länger. */
    private const PATIENCE = 5;
    private const PATIENCE_OFFICIAL = 10;

    /** Ab so vielen Sekunden gilt eine Antwort als langsam. So oft hintereinander, dann ruht die Zustellung. */
    private const SLOW = 3;
    public const SLOW_TIMES = 10;

    public function __construct(private readonly Node $node)
    {
    }

    /**
     * @param list<string> $scopes Befugnisse wie bei Ämtern, dazu `api.read`
     * @param list<string> $topics Themen, die die Anwendung lesen darf
     * @param bool $readOnly Der Schlüssel darf nur lesen, auch wenn die Befugnisse mehr zulassen
     * @param int $rate Anfragen je Minute
     * @param bool $portal Eigenes Portal des Staates. Das legt nur ein Betreiber fest.
     * @param string|null $accountId Konto, das sie anschließt. Wird es gesperrt, ruht eine Anwendung, die keiner Behörde gehört.
     * @return array{id: string, token: string, secret: string} Schlüssel und Geheimnis gibt es nur dieses eine Mal
     */
    public function create(State $state, Entity $entity, string $name, array $scopes, array $topics, string $webhook = '', bool $readOnly = false, int $rate = self::RATE, bool $portal = false, ?string $accountId = null): array
    {
        $name = \trim($name);
        if ($name === '' || \mb_strlen($name) > 100) {
            throw new UserError('Bitte gib einen Namen mit höchstens 100 Zeichen an.', 'name');
        }
        $this->checkWebhook($webhook);
        $this->checkPortal($portal, $entity);
        $id = Codec::uuid();
        $token = 'mulink_' . Codec::token();
        $secret = Codec::token();
        $row = [
            'id' => $id, 'state_id' => $state->id, 'entity_id' => $entity->id, 'name' => $name, 'token_hash' => \hash('sha256', $token), 'scopes' => \array_values($scopes) ?: '[]', 'topics' => \array_values($topics) ?: '[]',
            'webhook_url' => $webhook ?: null, 'webhook_secret' => $this->node->vault->seal($secret), 'webhook_cursor' => $this->node->stream()->head($state), 'active' => true, 'created_at' => $this->node->clock->now(),
            'read_only' => $readOnly, 'rate_limit' => self::rate($rate), 'portal' => $portal, 'account_id' => $accountId, 'webhook_at' => 0, 'webhook_slow' => 0, 'webhook_paused' => false,
        ];
        $this->node->db->transaction(function () use ($row, $entity, $accountId): void {
            $this->node->quotas()->room($entity->isOfficial() ? null : $accountId, 'apps', fn (): int => \count(\array_filter(
                $this->node->db->all('SELECT entity_id FROM {app} WHERE account_id = ?', [$accountId]),
                fn (array $r): bool => $this->node->entities()->findLocal($r['entity_id'])?->isOfficial() !== true
            )));
            $this->node->db->insert('app', $row);
        });

        return ['id' => $id, 'token' => $token, 'secret' => $secret];
    }

    private static function rate(int $rate): int
    {
        return \max(self::RATE_MIN, \min(self::RATE_MAX, $rate));
    }

    private function checkWebhook(string $url): void
    {
        if ($url !== '' && !Url::isWeb($url, $this->node->config->allowInsecure)) {
            throw new UserError('Die Adresse für Meldungen muss mit https:// beginnen.', 'webhook');
        }
    }

    /** Ein Portal spricht für den Staat. Das kann keine Figur und kein Unternehmen. */
    private function checkPortal(bool $portal, Entity $entity): void
    {
        if ($portal && !$entity->isAuthority()) {
            throw new UserError('Ein Portal des Staates handelt für den Staat oder eine Behörde.', 'portal');
        }
    }

    /**
     * @param list<string> $scopes
     * @param list<string> $topics
     * @param bool|null $readOnly null: bleibt, wie es ist
     * @param int|null $rate null: bleibt, wie es ist
     * @param bool|null $portal null: bleibt, wie es ist
     */
    public function update(State $state, string $id, string $name, array $scopes, array $topics, string $webhook, bool $active, ?bool $readOnly = null, ?int $rate = null, ?bool $portal = null): void
    {
        $this->checkWebhook($webhook);
        $app = $this->get($state, $id);
        $this->checkPortal($portal === true, $this->node->entities()->local($app['entity_id']));
        $set = ['name' => \mb_substr(\trim($name) ?: $app['name'], 0, 100), 'scopes' => \array_values($scopes) ?: '[]', 'topics' => \array_values($topics) ?: '[]', 'webhook_url' => $webhook ?: null, 'active' => $active, 'webhook_failures' => 0, 'webhook_next_at' => null, 'webhook_error' => null, 'webhook_slow' => 0, 'webhook_paused' => false]
            + ($readOnly === null ? [] : ['read_only' => $readOnly]) + ($rate === null ? [] : ['rate_limit' => self::rate($rate)]) + ($portal === null ? [] : ['portal' => $portal]);
        if ($webhook !== '' && $webhook !== $app['webhook_url']) {
            $set['webhook_cursor'] = $this->node->stream()->head($state);
        }
        $this->node->db->update('app', $set, ['id' => $id, 'state_id' => $state->id]);
    }

    public function renewToken(State $state, string $id): string
    {
        $token = 'mulink_' . Codec::token();
        $this->node->db->update('app', ['token_hash' => \hash('sha256', $token)], ['id' => $id, 'state_id' => $state->id]);

        return $token;
    }

    public function remove(State $state, string $id): void
    {
        $this->node->db->delete('app', ['id' => $id, 'state_id' => $state->id]);
    }

    /** @return list<array<string, mixed>> */
    public function list(State $state): array
    {
        $rows = $this->rows($state);
        if (\array_filter($rows, static fn (array $row): bool => $row['portal'] === null) !== []) {
            $this->node->portals()->adopt($state, \array_map(self::row(...), $rows));
            $rows = $this->rows($state);
        }

        return \array_map(self::row(...), $rows);
    }

    /** @return list<array<string, mixed>> */
    private function rows(State $state): array
    {
        return $this->node->db->all('SELECT a.*, e.name AS entity_name, e.kind AS entity_kind FROM {app} a JOIN {entity} e ON e.id = a.entity_id WHERE a.state_id = ? ORDER BY a.name', [$state->id]);
    }

    /** @return array<string, mixed> */
    public function get(State $state, string $id): array
    {
        foreach ($this->list($state) as $app) {
            if ($app['id'] === $id) {
                return $app;
            }
        }
        throw UserError::notFound('Die Anwendung');
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function row(array $row): array
    {
        $row['scopes'] = Codec::stored($row['scopes']);
        $row['topics'] = Codec::stored($row['topics']);
        $row['read_only'] = (bool)$row['read_only'];
        $row['portal'] = (bool)$row['portal'];
        // Bei Anwendungen aus älteren Fassungen steht hier 0.
        $row['rate_limit'] = (int)$row['rate_limit'] ?: self::RATE;

        return $row;
    }

    /** @return array{app: array<string, mixed>, actor: Actor, entities: list<string>} */
    public function authenticate(State $state, string $authorization): array
    {
        if (\preg_match('/^Bearer\s+(mulink_[A-Za-z0-9_-]{20,100})$/i', $authorization, $m) !== 1) {
            throw new ProtocolError('invalid_signature', 'Es fehlt ein gültiger Zugangsschlüssel (Authorization: Bearer …).');
        }
        $row = $this->node->db->one('SELECT * FROM {app} WHERE token_hash = ? AND state_id = ? AND active = 1', [\hash('sha256', $m[1]), $state->id])
            ?? throw new ProtocolError('invalid_signature', 'Der Zugangsschlüssel ist ungültig.');
        $app = self::row($row);
        if ($this->isBlocked($app)) {
            throw new ProtocolError('not_allowed', 'Das Konto hinter dieser Anwendung ist gesperrt oder gelöscht.');
        }
        if (!$this->node->limiter()->allow('app:' . $app['id'], $app['rate_limit'], 60)) {
            $wait = $this->node->limiter()->wait('app:' . $app['id']);
            throw new ProtocolError('rate_limited', "Zu viele Anfragen dieser Anwendung. Erlaubt sind {$app['rate_limit']} je Minute. Bitte versuche es in {$wait} Sekunden noch einmal.", ['retryAfter' => $wait]);
        }
        if ((int)$app['last_used_at'] < $this->node->clock->now() - 60) {
            // Meldet sich eine Anwendung nach einer Pause zurück, bekommt sie Verpasstes gleich und nicht erst nach der langen Wartezeit.
            $back = $app['webhook_next_at'] !== null && (int)$app['last_used_at'] < $this->node->clock->now() - 600;
            $this->node->db->update('app', ['last_used_at' => $this->node->clock->now()] + ($back ? ['webhook_next_at' => null] : []), ['id' => $app['id']]);
        }
        $entity = $this->node->entities()->local($app['entity_id']);
        $actor = Actor::app($entity, $app['name'], $app['scopes'], $this->accounts($app)[0] ?? null);
        $official = $entity->isOfficial();
        // Mehrere Anwendungen eines Kontos teilen sich dessen Grenzen.
        $this->node->http->identify($official ? Outbound::TRUSTED : Outbound::ACCOUNT, $official ? $entity->id : $this->accounts($app)[0] ?? $entity->id);

        return ['app' => $app, 'actor' => $actor, 'entities' => $this->reach($actor)];
    }

    /** Teilnehmer, für die eine Anwendung sprechen darf. @return list<string> */
    private function reach(Actor $actor): array
    {
        return \array_map(static fn (Entity $e): string => $e->id, $this->node->authority()->principals($actor));
    }

    /**
     * Aktive Anwendung, die für einen Teilnehmer mit dieser Befugnis handeln darf.
     *
     * @param string $scope mit einem Punkt am Ende genügt irgendeine Befugnis dieses Anfangs
     * @param bool $acts ohne: Auch eine Anwendung, die nur lesen darf, zählt
     * @param bool $portal Nur Portale zählen. Andere Anwendungen helfen den Menschen im Amt, sie ersetzen sie nicht.
     * @return array<string, mixed>|null
     */
    public function handling(State $state, string $entityId, string $scope, bool $acts = true, bool $portal = true): ?array
    {
        return $this->node->authority()->once("app {$state->id} {$entityId} {$scope} " . (int)$acts . (int)$portal, fn (): ?array => $this->findHandling($state, $entityId, $scope, $acts, $portal));
    }

    /** @return array<string, mixed>|null */
    private function findHandling(State $state, string $entityId, string $scope, bool $acts, bool $portal): ?array
    {
        foreach ($this->list($state) as $app) {
            $covers = Authority::covers($app['scopes'], $scope) || (\str_ends_with($scope, '.') && \array_filter($app['scopes'], static fn (mixed $s): bool => \str_starts_with((string)$s, $scope)) !== []);
            if ($covers && (bool)$app['active'] && ($app['portal'] || !$portal) && !($acts && $app['read_only']) && \in_array($entityId, $this->reach(Actor::app($this->node->entities()->local($app['entity_id']), $app['name'], $app['scopes'])), true)) {
                return $app;
            }
        }

        return null;
    }

    /** Wer die Meldungen zu einer Vorgangsart bekommt, darf auch die Vorgänge lesen. @param array<string, mixed> $auth */
    public function hasTopic(array $auth, Definition $definition): bool
    {
        return Stream::matches($auth['app']['topics'], 'case.' . $definition->type());
    }

    /** Ruht die Anwendung, weil das Konto dahinter gesperrt oder gelöscht ist? Anwendungen von Behörden gehören dem Staat und laufen weiter. @param array<string, mixed> $app */
    public function isBlocked(array $app): bool
    {
        $accounts = $this->accounts($app);

        return $accounts !== [] && !$this->node->accounts()->anyActive($accounts);
    }

    /** Konten, denen die Anwendung gehört, leer bei Behörden. @param array<string, mixed> $app @return list<string> */
    private function accounts(array $app): array
    {
        $entity = $this->node->entities()->local($app['entity_id']);
        if ($entity->isOfficial()) {
            return [];
        }

        return !$entity->isPersonal() && ($app['account_id'] ?? null) !== null ? [$app['account_id']] : $this->node->accounts()->behind($entity);
    }

    /** Nimmt die Zustellung wieder auf, nachdem sie wegen einer langsamen Adresse ausgesetzt war. Verpasstes folgt. */
    public function resume(State $state, string $id): void
    {
        $this->node->db->update('app', ['webhook_paused' => false, 'webhook_slow' => 0, 'webhook_failures' => 0, 'webhook_next_at' => null, 'webhook_error' => null], ['id' => $id, 'state_id' => $state->id]);
    }

    /**
     * Stellt neue Ereignisse an Webhooks zu. Reihum: Zuerst kommt, wer in diesem Lauf am wenigsten Zeit gebraucht hat.
     * Alle Anwendungen eines Kontos zählen dabei zusammen, sonst hielte ein Spieler mit vielen langsamen alle anderen auf.
     */
    public function deliverWebhooks(int $seconds = 15): void
    {
        $start = \microtime(true);
        $now = $this->node->clock->now();
        $waiting = $spent = [];
        // Nur die Kennungen. Bei einem langen Lauf ändert sich der Rest zwischendurch.
        foreach ($this->node->db->all('SELECT id, state_id, entity_id, account_id FROM {app} WHERE active = 1 AND webhook_paused = 0 AND webhook_url IS NOT NULL AND (webhook_next_at IS NULL OR webhook_next_at <= ?) ORDER BY webhook_at, id', [$now]) as $row) {
            $accounts = $this->accounts($row);
            if ($accounts !== [] && !$this->node->accounts()->anyActive($accounts)) {
                // Wird das Konto wieder frei, geht es bald weiter.
                $this->node->db->update('app', ['webhook_next_at' => $now + 3600], ['id' => $row['id']]);
                continue;
            }
            $owner = $accounts === [] ? "entity {$row['entity_id']}" : "account {$accounts[0]}";
            $spent[$owner] = 0.0;
            // Der Staat hat bei Gleichstand Vorrang.
            $waiting[$owner] = ['first' => $accounts === [] ? 0 : 1, 'rows' => [...$waiting[$owner]['rows'] ?? [], $row]];
        }
        while ($waiting !== [] && \microtime(true) - $start < $seconds && $this->node->http->hasTime(1)) {
            $owners = \array_keys($waiting);
            \usort($owners, static fn (string $a, string $b): int => [$spent[$a], $waiting[$a]['first']] <=> [$spent[$b], $waiting[$b]['first']]);
            $owner = $owners[0];
            $row = \array_shift($waiting[$owner]['rows']);
            if ($waiting[$owner]['rows'] === []) {
                unset($waiting[$owner]);
            }
            $began = \microtime(true);
            $this->deliverTo($row['id'], $now, $owner);
            // Auch ohne Wartezeit kommt danach erst ein anderer dran.
            $spent[$owner] += \max(0.001, \microtime(true) - $began);
        }
    }

    private function deliverTo(string $id, int $now, string $owner): void
    {
        $row = $this->node->db->one('SELECT * FROM {app} WHERE id = ? AND active = 1 AND webhook_paused = 0 AND webhook_url IS NOT NULL', [$id]);
        $state = $row === null ? null : $this->node->states()->find($row['state_id']);
        if ($row === null || $state === null) {
            return;
        }
        $app = self::row($row);
        $entity = $this->node->entities()->local($app['entity_id']);
        $events = $this->node->stream()->read($state, (int)$app['webhook_cursor'], $app['topics'], $this->reach(Actor::app($entity, $app['name'], $app['scopes'])), 50);
        if ($events === []) {
            return;
        }
        $body = Codec::json(['state' => $state->id, 'app' => $app['id'], 'events' => $events]);
        $time = (string)$now;
        $signature = \hash_hmac('sha256', $time . '.' . $body, $this->node->vault->open($app['webhook_secret']));
        $official = $entity->isOfficial();
        $began = \microtime(true);
        try {
            $response = $this->node->http->send('POST', $app['webhook_url'], $body, ['Content-Type' => 'application/json', 'X-MuLink-Time' => $time, 'X-MuLink-Signature' => 'sha256=' . $signature], 65536, $official ? self::PATIENCE_OFFICIAL : self::PATIENCE);
            if ($response->status < 200 || $response->status >= 300) {
                throw new ProtocolError('unavailable', "HTTP {$response->status}");
            }
            $this->node->db->run(
                'UPDATE {app} SET webhook_cursor = ?, webhook_failures = 0, webhook_next_at = NULL, webhook_error = NULL WHERE id = ? AND webhook_cursor = ?',
                [\end($events)['id'], $app['id'], $app['webhook_cursor']]
            );
        } catch (ProtocolError $e) {
            $failures = (int)$app['webhook_failures'] + 1;
            $this->node->db->update('app', ['webhook_failures' => $failures, 'webhook_next_at' => $now + \min(21600, 30 * 2 ** \min($failures, 10)), 'webhook_error' => \mb_substr($e->detail(), 0, 500)], ['id' => $app['id']]);
        }
        $slow = \microtime(true) - $began >= self::SLOW ? (int)$app['webhook_slow'] + 1 : 0;
        $pause = !$official && $slow >= self::SLOW_TIMES;
        $this->node->db->update('app', ['webhook_at' => $now, 'webhook_slow' => $slow] + ($pause ? ['webhook_paused' => true] : []), ['id' => $app['id']]);
        if ($pause) {
            foreach ($this->accounts($app) as $account) {
                $this->node->notifications()->account($account, $state->id, 'app', "Meldungen an „{$app['name']}“ ruhen", 'Die Adresse für Meldungen hat ' . self::SLOW_TIMES . ' Mal hintereinander zu langsam geantwortet. Beschleunige sie und nimm die Zustellung dann wieder auf. Verpasste Meldungen folgen.', 'anwendungen/' . $app['id'], $entity->id);
            }
        }
    }
}
