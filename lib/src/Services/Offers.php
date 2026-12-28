<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Federation\State;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Leistungen der Behörden: Welche Stelle bearbeitet welche Anträge?
 */
final class Offers
{
    public function __construct(private readonly Node $node)
    {
    }

    /** @param string|null $newId Kennung für eine neue Leistung, sonst eine zufällige */
    public function save(State $state, ?string $id, Entity $institution, string $type, string $title, string $description, bool $active = true, ?string $newId = null): string
    {
        $definition = $this->node->definitions()->get($type);
        $title = \trim($title) ?: $definition->title();
        if (\mb_strlen($title) > 150) {
            throw new UserError('Der Titel darf höchstens 150 Zeichen lang sein.', 'title');
        }
        $row = ['institution_id' => $institution->id, 'type' => $type, 'title' => $title, 'description' => \mb_substr($description, 0, 3000), 'active' => $active];
        if ($id !== null) {
            $this->node->db->update('service', $row, ['id' => $id, 'state_id' => $state->id]);

            return $id;
        }
        if ($newId !== null && $this->node->db->value('SELECT 1 FROM {service} WHERE id = ?', [$newId]) !== null) {
            throw new UserError('Diese Kennung ist schon vergeben.', 'id', 409);
        }
        $id = $newId ?? Codec::uuid();
        $this->node->db->insert('service', ['id' => $id, 'state_id' => $state->id, 'sort' => 0] + $row);

        return $id;
    }

    /** @param bool $onlyActive nur, was der Staat gerade wirklich anbietet @return list<array<string, mixed>> */
    public function list(State $state, bool $onlyActive = true): array
    {
        if ($onlyActive && $this->node->areas()->isOff($state, 'services')) {
            return [];
        }
        $rows = $this->node->db->all(
            'SELECT s.*, e.name AS institution_name FROM {service} s JOIN {entity} e ON e.id = s.institution_id WHERE s.state_id = ?' . ($onlyActive ? ' AND s.active = 1' : '') . ' ORDER BY s.sort, s.title',
            [$state->id]
        );

        return !$onlyActive ? $rows : \array_values(\array_filter($rows, fn (array $r): bool => $this->node->definitions()->isActive($state, $r['type'])));
    }

    public function remove(State $state, string $id): void
    {
        $this->node->db->delete('service', ['id' => $id, 'state_id' => $state->id]);
    }

    /**
     * Leistungen eines Partners.
     *
     * @return list<array{type: string, title: string, description: string, institution: array{id: string, name: string, address: string}}>
     */
    public function remote(string $stateId): array
    {
        $data = $this->node->discovery()->query($stateId, 'services', [])->decode();
        $found = [];
        foreach ((array)($data['services'] ?? []) as $item) {
            if (\is_array($item) && \is_string($item['type'] ?? null) && Entity::isId($item['institution']['id'] ?? null) && Entity::stateOf($item['institution']['id']) === $stateId) {
                $found[] = [
                    'type' => $item['type'], 'title' => \mb_substr((string)($item['title'] ?? $item['type']), 0, 150), 'description' => \mb_substr((string)($item['description'] ?? ''), 0, 3000),
                    'institution' => ['id' => $item['institution']['id'], 'name' => \mb_substr((string)($item['institution']['name'] ?? ''), 0, 120), 'address' => \mb_substr((string)($item['institution']['address'] ?? ''), 0, 255)],
                ];
                $this->node->entities()->mention($item['institution']['id'], (string)($item['institution']['name'] ?? ''), (string)($item['institution']['address'] ?? ''), (string)($item['institution']['kind'] ?? 'institution'));
            }
        }

        return $found;
    }
}
