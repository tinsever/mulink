<?php

declare(strict_types=1);

namespace MuLink\Ui;

/** Sieht eine Seite wie ein Besucher ohne Konto, für Vorschauen. */
final class VisitorSession implements Session
{
    public function __construct(private readonly Session $real)
    {
    }

    public function accountId(): ?string
    {
        return null;
    }

    public function accountName(): string
    {
        return '';
    }

    public function isOperator(): bool
    {
        return false;
    }

    public function isGameMaster(string $stateId): bool
    {
        return false;
    }

    public function mayCreateFigures(): bool
    {
        return false;
    }

    public function csrfToken(): string
    {
        return $this->real->csrfToken();
    }

    public function checkCsrf(string $token): bool
    {
        return false;
    }

    public function get(string $key): mixed
    {
        return null;
    }

    public function set(string $key, mixed $value): void
    {
    }

    public function csrfField(): string
    {
        return $this->real->csrfField();
    }

    public function loginUrl(string $returnUrl): string
    {
        return $this->real->loginUrl($returnUrl);
    }

    public function namesOfAccounts(array $accountIds): array
    {
        return [];
    }

    public function findAccount(string $name): ?string
    {
        return null;
    }
}
