<?php

declare(strict_types=1);

namespace MuLink\Federation;

use MuLink\Support\Codec;

/**
 * Ein Staat, den diese Instanz beheimatet.
 */
final class State
{
    /** @param array<string, mixed> $profile */
    public function __construct(
        public readonly string $id,
        public readonly string $handle,
        public readonly string $name,
        public readonly bool $isDefault,
        public readonly array $profile,
        public readonly string $status,
        public readonly int $revision,
        public readonly string $address,
        public readonly bool $hasRootSecret,
        public readonly ?string $successor,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row, string $baseAddress): self
    {
        return new self(
            $row['id'],
            $row['handle'],
            $row['name'],
            (bool)$row['is_default'],
            Codec::stored($row['profile']),
            $row['status'],
            (int)$row['revision'],
            $row['is_default'] ? $baseAddress : $baseAddress . '/' . $row['handle'],
            ($row['root_secret'] ?? '') !== '',
            $row['successor']
        );
    }

    /** Kennung des Staates als Teilnehmer. */
    public function entityId(): string
    {
        return $this->id . '.state';
    }

    public function text(string $field): string
    {
        return (string)($this->profile[$field] ?? '');
    }
}
