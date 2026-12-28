<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Storage\Portions;
use MuLink\Support\Codec;

/**
 * Fortlaufender Strom aller Ereignisse eines Staates für angeschlossene Anwendungen.
 */
final class Stream
{
    /** So viel Inhalt liefert ein Abruf höchstens. Ein einzelnes Ereignis darf größer sein. */
    private const MAX_WEIGHT = 4194304;

    public function __construct(private readonly Node $node)
    {
    }

    /**
     * @param list<string> $entityIds Teilnehmer, die das Ereignis betrifft. Leer: für alle Anwendungen des Staates.
     * @param array<string, mixed> $data
     */
    public function add(State $state, string $topic, array $entityIds, array $data): void
    {
        $this->node->db->insert('stream', [
            'state_id' => $state->id, 'topic' => $topic, 'entity_ids' => \array_values(\array_unique($entityIds)), 'data' => $data, 'at' => $this->node->clock->now(),
        ]);
    }

    /**
     * @param list<string> $topics Muster wie `case.*`. Eine leere Liste heißt: keine Meldungen.
     * @param list<string>|null $entityIds Teilnehmer, für die die Anwendung handeln darf
     * @return list<array<string, mixed>> bei langen Inhalten weniger als `$limit`, aber mindestens ein passendes Ereignis
     */
    public function read(State $state, int $after, array $topics, ?array $entityIds, int $limit = 100): array
    {
        if ($topics === []) {
            return [];
        }
        $found = [];
        $weight = 0;
        foreach (Portions::read($this->node->db, 'stream', $this->matching($state, $after, $topics, $entityIds, $limit)) as $row) {
            $weight += Codec::weight($row['data']);
            if ($found !== [] && $weight > self::MAX_WEIGHT) {
                break;
            }
            $found[] = ['id' => (int)$row['id'], 'topic' => $row['topic'], 'time' => $this->node->clock->iso((int)$row['at']), 'entities' => Codec::stored($row['entity_ids']), 'data' => \json_decode($row['data'])];
        }

        return $found;
    }

    /** @param list<string> $topics @param list<string>|null $entityIds @return \Generator<int, array<string, mixed>> */
    private function matching(State $state, int $cursor, array $topics, ?array $entityIds, int $limit): \Generator
    {
        $count = 0;
        $exists = [];
        do {
            $rows = $this->node->db->all('SELECT id, topic, entity_ids, LENGTH(data) AS size FROM {stream} WHERE state_id = ? AND id > ? ORDER BY id LIMIT 500', [$state->id, $cursor]);
            foreach ($rows as $row) {
                $cursor = (int)$row['id'];
                // Meldungen aus der Zeit vor dem Abschalten bleiben liegen, bis es den Bereich wieder gibt.
                if (!($exists[$row['topic']] ??= $this->node->areas()->hasTopic($state, $row['topic']))) {
                    continue;
                }
                $entities = Codec::stored($row['entity_ids']);
                if (self::matches($topics, $row['topic']) && ($entityIds === null || $entities === [] || \array_intersect($entities, $entityIds) !== [])) {
                    yield $row;
                    if (++$count >= $limit) {
                        return;
                    }
                }
            }
        } while (\count($rows) === 500);
    }

    /** @param list<string> $patterns */
    public static function matches(array $patterns, string $topic): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === '*' || $pattern === $topic || (\str_ends_with($pattern, '.*') && \str_starts_with($topic, \substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Schaltet Bereiche oder Module um. Was ein Webhook aus einem abgeschalteten Bereich noch nicht hatte, bekommt er nach
     * dem Einschalten. Sein Stand wandert dafür zurück, dazwischen Zugestelltes kommt noch einmal mit derselben Kennung.
     */
    public function switching(State $state, callable $change): void
    {
        $topics = \array_column($this->node->db->all('SELECT DISTINCT topic FROM {stream} WHERE state_id = ?', [$state->id]), 'topic');
        $existing = fn (): array => \array_filter($topics, fn (string $topic): bool => $this->node->areas()->hasTopic($state, $topic));
        $before = $existing();
        $change();
        $after = $existing();
        $held = $old = (array)$this->node->settings->get($state->id, 'webhooks_held', []);
        $gone = \array_diff($before, $after);
        foreach ($gone === [] ? [] : $this->node->db->all('SELECT id, topics, webhook_cursor FROM {app} WHERE state_id = ? AND active = 1 AND webhook_url IS NOT NULL', [$state->id]) as $app) {
            foreach ($this->node->db->all('SELECT topic, MIN(id) AS first FROM {stream} WHERE state_id = ? AND id > ? GROUP BY topic', [$state->id, (int)$app['webhook_cursor']]) as $row) {
                if (\in_array($row['topic'], $gone, true) && self::matches(Codec::stored($app['topics']), $row['topic'])) {
                    $held[$row['topic']][$app['id']] = \min($held[$row['topic']][$app['id']] ?? \PHP_INT_MAX, (int)$row['first'] - 1);
                }
            }
        }
        foreach (\array_intersect(\array_keys($held), $after) as $topic) {
            foreach ($held[$topic] as $app => $cursor) {
                $this->node->db->run('UPDATE {app} SET webhook_cursor = ? WHERE id = ? AND state_id = ? AND webhook_cursor > ?', [$cursor, $app, $state->id, $cursor]);
            }
            unset($held[$topic]);
        }
        if ($held !== $old) {
            $this->node->settings->set($state->id, 'webhooks_held', $held === [] ? new \stdClass() : $held);
        }
    }

    public function head(State $state): int
    {
        return (int)$this->node->db->value('SELECT MAX(id) FROM {stream} WHERE state_id = ?', [$state->id]);
    }

    public function cleanup(int $days = 60): void
    {
        $this->node->db->run('DELETE FROM {stream} WHERE at < ?', [$this->node->clock->now() - $days * 86400]);
    }
}
