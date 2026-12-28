<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Storage\Like;
use MuLink\Storage\Portions;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Frei anlegbare Register, etwa Gesetze, Verträge oder Firmen.
 */
final class Registers
{
    public function __construct(private readonly Node $node)
    {
    }

    public function create(State $state, string $slug, string $title, string $description = '', bool $public = true): string
    {
        $title = \trim($title);
        if ($title === '' || \mb_strlen($title) > 120) {
            throw new UserError('Bitte gib einen Titel mit höchstens 120 Zeichen an.', 'title');
        }
        $slug = \str_replace('.', '-', \MuLink\Federation\Address::slug($slug ?: $title));
        if ($this->bySlug($state, $slug) !== null) {
            throw new UserError('Ein Register mit diesem Namen gibt es schon.', 'title');
        }
        $id = Codec::uuid();
        $this->node->db->insert('register', ['id' => $id, 'state_id' => $state->id, 'slug' => $slug, 'title' => $title, 'description' => \mb_substr($description, 0, 2000), 'public' => $public, 'created_at' => $this->node->clock->now()]);

        return $id;
    }

    /** Liefert ein Register und legt es bei Bedarf an. Für Module. */
    public function ensure(State $state, string $slug, string $title, string $description = ''): string
    {
        return $this->bySlug($state, $slug)['id'] ?? $this->create($state, $slug, $title, $description);
    }

    public function update(State $state, string $id, string $title, string $description, bool $public): void
    {
        $this->node->db->update('register', ['title' => \mb_substr(\trim($title), 0, 120), 'description' => \mb_substr($description, 0, 2000), 'public' => $public, 'changed_at' => $this->node->clock->now()], ['id' => $id, 'state_id' => $state->id]);
    }

    /** @return array<string, mixed>|null */
    public function bySlug(State $state, string $slug): ?array
    {
        return $this->node->db->one('SELECT * FROM {register} WHERE state_id = ? AND slug = ?', [$state->id, $slug]);
    }

    /** @return list<array<string, mixed>> */
    public function list(State $state, bool $onlyPublic = false): array
    {
        return $this->node->db->all(
            'SELECT r.*, (SELECT COUNT(*) FROM {register_item} i WHERE i.register_id = r.id) AS items FROM {register} r WHERE r.state_id = ?' . ($onlyPublic ? ' AND r.public = 1' : '') . ' ORDER BY r.title',
            [$state->id]
        );
    }

    /**
     * Legt einen Eintrag an oder ändert ihn. Mit `source` bleibt die Übernahme aus einem Vorgang einmalig.
     *
     * @param array{number?: string, title: string, status?: string, body?: string, data?: array<string, mixed>, source?: string|null, effective_at?: int|null} $item
     * @param string|null $newId Kennung für einen neuen Eintrag, sonst eine zufällige
     */
    public function put(State $state, string $registerId, array $item, ?string $itemId = null, ?string $newId = null): string
    {
        $title = \trim($item['title']);
        if ($title === '' || \mb_strlen($title) > 200) {
            throw new UserError('Bitte gib einen Titel mit höchstens 200 Zeichen an.', 'title');
        }
        $now = $this->node->clock->now();
        $row = [
            'number' => \mb_substr((string)($item['number'] ?? ''), 0, 100), 'title' => $title, 'status' => $item['status'] ?? 'active', 'body' => (string)($item['body'] ?? ''),
            'data' => ($item['data'] ?? []) ?: '{}', 'effective_at' => $item['effective_at'] ?? null, 'updated_at' => $now,
        ];
        $this->node->db->update('register', ['changed_at' => $now], ['id' => $registerId, 'state_id' => $state->id]);
        if ($itemId === null && isset($item['source'])) {
            $itemId = $this->node->db->value('SELECT id FROM {register_item} WHERE register_id = ? AND source = ?', [$registerId, $item['source']]);
        }
        if ($itemId !== null) {
            $this->node->db->update('register_item', $row, ['id' => $itemId, 'state_id' => $state->id]);

            return $itemId;
        }
        $id = $newId ?? Codec::uuid();
        $this->node->db->insert('register_item', ['id' => $id, 'state_id' => $state->id, 'register_id' => $registerId, 'source' => $item['source'] ?? null, 'created_at' => $now] + $row);

        return $id;
    }

    /** Einträge ohne ihren Text. @return list<array<string, mixed>> */
    public function items(string $registerId, string $search = '', int $limit = 100, int $offset = 0, bool $newest = false): array
    {
        return \array_map(self::row(...), $this->select('id, state_id, register_id, number, title, status, data, source, effective_at, created_at, updated_at', $registerId, $search, 'ORDER BY ' . ($newest ? 'number DESC, title DESC, id DESC' : 'number, title, id') . " LIMIT {$limit} OFFSET {$offset}"));
    }

    /** Einträge mit Text, nach und nach geladen. @return \Generator<int, array<string, mixed>> */
    public function each(string $registerId, string $search = '', int $limit = 100, int $offset = 0): \Generator
    {
        foreach (Portions::read($this->node->db, 'register_item', $this->select('id, LENGTH(body) + LENGTH(data) AS size', $registerId, $search, "ORDER BY number, title, id LIMIT {$limit} OFFSET {$offset}")) as $row) {
            yield self::row($row);
        }
    }

    public function count(string $registerId, string $search = ''): int
    {
        return (int)$this->select('COUNT(*) AS n', $registerId, $search)[0]['n'];
    }

    /** @return list<array<string, mixed>> */
    private function select(string $columns, string $registerId, string $search, string $tail = ''): array
    {
        $params = [$registerId];
        $where = 'register_id = ?';
        if ($search !== '') {
            $where .= " AND (LOWER(title) LIKE ? ESCAPE '!' OR LOWER(number) LIKE ? ESCAPE '!' OR LOWER(body) LIKE ? ESCAPE '!')";
            $like = Like::contains($search);
            \array_push($params, $like, $like, $like);
        }

        return $this->node->db->all("SELECT {$columns} FROM {register_item} WHERE {$where} {$tail}", $params);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function row(array $row): array
    {
        return ['data' => Codec::stored($row['data'])] + $row;
    }

    /** Zuletzt geänderte Einträge zuerst, mit Text, nach und nach geladen. @return \Generator<int, array<string, mixed>> */
    public function recent(string $registerId, int $limit): \Generator
    {
        return Portions::read($this->node->db, 'register_item', $this->node->db->all("SELECT id, LENGTH(body) + LENGTH(data) AS size FROM {register_item} WHERE register_id = ? ORDER BY updated_at DESC, id LIMIT {$limit}", [$registerId]));
    }

    /** @return array<string, mixed>|null */
    public function item(string $id): ?array
    {
        $row = $this->node->db->one('SELECT i.*, r.slug, r.title AS register_title, r.public FROM {register_item} i JOIN {register} r ON r.id = i.register_id WHERE i.id = ?', [$id]);

        return $row === null ? null : self::row($row);
    }

    /** Eintrag, den ein Modul mit dieser Herkunft angelegt hat. @return array<string, mixed>|null */
    public function bySource(string $registerId, string $source): ?array
    {
        $id = $this->node->db->value('SELECT id FROM {register_item} WHERE register_id = ? AND source = ?', [$registerId, $source]);

        return $id === null ? null : $this->item($id);
    }

    public function remove(State $state, string $itemId): void
    {
        $this->node->db->run('UPDATE {register} SET changed_at = ? WHERE id = (SELECT register_id FROM {register_item} WHERE id = ? AND state_id = ?)', [$this->node->clock->now(), $itemId, $state->id]);
        $this->node->db->delete('register_item', ['id' => $itemId, 'state_id' => $state->id]);
    }
}
