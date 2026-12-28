<?php

declare(strict_types=1);

namespace MuLink\Standalone\Accounts;

final class Account
{
    /** @param list<string> $gameMasterOf */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $email,
        public readonly bool $isOperator,
        public readonly string $status,
        public readonly string $note,
        public readonly bool $hasPassword,
        public readonly bool $hasSecondFactor,
        public readonly int $recoveryCodes,
        public readonly bool $notify,
        public readonly array $gameMasterOf,
        public readonly int $createdAt,
        public readonly ?int $lastLoginAt,
    ) {
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function statusTitle(): string
    {
        return match ($this->status) {
            'active' => $this->hasPassword ? 'Aktiv' : 'Ohne Kennwort',
            'waiting' => 'Wartet auf Freigabe',
            'unconfirmed' => 'E-Mail nicht bestätigt',
            default => 'Gesperrt',
        };
    }
}
