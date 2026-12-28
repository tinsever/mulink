<?php

declare(strict_types=1);

namespace MuLink\Cases;

use MuLink\Support\Codec;

/**
 * Akte eines Vorgangs, wie sie ein Staat gespeichert hat.
 *
 * In Listen stehen Beschreibung und lange Angaben nur als Verweis da und werden bei jedem Zugriff nachgeladen. Sonst
 * könnte ein Partner mit vielen langen Vorgängen jede Seite über die Speichergrenze bringen.
 *
 * @property-read Definition $definition
 * @property-read array<string, list<array<string, string>>> $parties
 * @property-read array<string, mixed> $record
 * @property-read array<string, list<string>> $progress
 */
final class CaseFile
{
    /**
     * @param Definition|\Closure(): Definition $describe
     * @param array<string, list<array<string, string>>>|\Closure(): array<string, list<array<string, string>>> $members
     * @param array<string, mixed>|\Closure(): array<string, mixed> $contents
     * @param array<string, list<string>>|\Closure(): array<string, list<string>> $done
     * @param array<string, mixed>|null $pending
     */
    public function __construct(
        public readonly string $stateId,
        public readonly string $id,
        private readonly Definition|\Closure $describe,
        public readonly string $title,
        public readonly string $status,
        public readonly bool $final,
        public readonly string $hostId,
        public readonly bool $isHost,
        private readonly array|\Closure $members,
        private readonly array|\Closure $contents,
        private readonly array|\Closure $done,
        public readonly int $headSeq,
        public readonly string $headDigest,
        public readonly ?array $pending,
        public readonly ?string $frozen,
        public readonly ?string $related,
        public readonly int $openedAt,
        public readonly int $updatedAt,
        /** Länge des Inhalts. Nur in Listen bekannt, sonst 0 */
        public readonly int $size = 0,
    ) {
    }

    public function __get(string $name): mixed
    {
        $value = match ($name) {
            'definition' => $this->describe,
            'parties' => $this->members,
            'record' => $this->contents,
            'progress' => $this->done,
            default => throw new \LogicException("Eine Akte hat kein Feld {$name}."),
        };

        return $value instanceof \Closure ? $value() : $value;
    }

    public function __isset(string $name): bool
    {
        return \in_array($name, ['definition', 'parties', 'record', 'progress'], true);
    }

    /**
     * @param array<string, mixed> $row
     * @param Definition|\Closure(): Definition $describe
     * @param (\Closure(string): array<string, mixed>)|null $load lädt eine Spalte, die in der Zeile null ist
     */
    public static function fromRow(array $row, Definition|\Closure $describe, ?\Closure $load = null): self
    {
        $part = static fn (string $column): array|\Closure => $row[$column] === null && $load !== null ? static fn (): array => $load($column) : Codec::stored($row[$column]);

        return new self(
            $row['state_id'],
            $row['id'],
            $describe,
            $row['title'],
            $row['status'],
            (bool)$row['final'],
            $row['host_id'],
            (bool)$row['is_host'],
            $part('parties'),
            // Gelesen wird der Inhalt in Listen selten. Er bleibt bis dahin Text.
            $load === null ? Codec::stored($row['record']) : static fn (): array => $row['record'] === null ? $load('record') : Codec::stored($row['record']),
            $part('progress'),
            (int)$row['head_seq'],
            $row['head_digest'],
            $row['pending'] === null ? null : Codec::stored($row['pending']),
            $row['frozen'],
            $row['related'],
            (int)$row['opened_at'],
            (int)$row['updated_at'],
            (int)($row['size'] ?? 0)
        );
    }

    public function type(): string
    {
        return $this->definition->type();
    }

    public function statusTitle(): string
    {
        return (string)$this->definition->state($this->status)['title'];
    }

    public function tone(): string
    {
        return $this->definition->tone($this->status);
    }

    /** Erster Beteiligter einer Rolle. @return array<string, string>|null */
    public function party(string $role): ?array
    {
        return $this->parties[$role][0] ?? null;
    }

    public function partyId(string $role): string
    {
        return $this->parties[$role][0]['id'] ?? '';
    }

    /**
     * Rolle eines Teilnehmers. Wer mehrere Rollen hat, etwa eine Bank als Zahler, bekommt zuerst eine der bevorzugten.
     *
     * @param list<string> $preferred
     */
    public function roleOf(string $entityId, array $preferred = []): ?string
    {
        $found = [];
        foreach ($this->parties as $role => $members) {
            if (\in_array($entityId, \array_column($members, 'id'), true)) {
                $found[] = $role;
            }
        }

        return \array_values(\array_intersect($found, $preferred))[0] ?? $found[0] ?? null;
    }

    /** Beteiligte, deren Heimat dieser Staat ist. @return list<array{role: string, id: string, name: string}> */
    public function ownParties(): array
    {
        $own = [];
        foreach ($this->parties as $role => $members) {
            foreach ($members as $member) {
                if ($member['state'] === $this->stateId) {
                    $own[] = ['role' => $role, 'id' => $member['id'], 'name' => $member['name']];
                }
            }
        }

        return $own;
    }

    /** @return list<string> */
    public function states(): array
    {
        $states = [];
        foreach ($this->parties as $members) {
            foreach ($members as $member) {
                $states[$member['state']] = true;
            }
        }

        return \array_keys($states);
    }

    /**
     * Aktionen, die ein Beteiligter jetzt ausführen könnte. Befugnisse prüft `Cases::act()`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function actionsFor(string $role, string $partyId): array
    {
        if ($this->frozen !== null || $this->pending !== null) {
            return [];
        }

        return \array_filter(
            $this->definition->actionsIn($this->status, $role),
            fn (array $action, string $name): bool => ($action['when'] ?? '') !== 'all' || !\in_array($partyId, $this->progress[$name] ?? [], true),
            \ARRAY_FILTER_USE_BOTH
        );
    }

    public function value(string $field, mixed $default = null): mixed
    {
        return $this->record[$field] ?? $default;
    }
}
