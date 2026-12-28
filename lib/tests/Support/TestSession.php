<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Ui\Session;

/** Sitzung für Tests der Oberfläche. */
final class TestSession implements Session
{
    /** @var array<string, mixed> */
    private array $values = [];

    public function __construct(private readonly ?string $account, private readonly bool $operator = false, private readonly bool $gameMaster = false)
    {
    }

    public function accountId(): ?string
    {
        return $this->account;
    }

    public function accountName(): string
    {
        return $this->account ?? 'Gast';
    }

    public function isOperator(): bool
    {
        return $this->operator;
    }

    public function isGameMaster(string $stateId): bool
    {
        return $this->gameMaster;
    }

    public function mayCreateFigures(): bool
    {
        return $this->account !== null;
    }

    public function csrfToken(): string
    {
        return 'csrf';
    }

    public function checkCsrf(string $token): bool
    {
        return $token === 'csrf';
    }

    public function csrfField(): string
    {
        return 't';
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function loginUrl(string $returnUrl): string
    {
        return 'https://test.example/anmelden?zurueck=' . \rawurlencode($returnUrl);
    }

    public function namesOfAccounts(array $accountIds): array
    {
        $known = \array_filter($accountIds, static fn (string $id): bool => \str_starts_with($id, 'konto-'));

        return \array_combine($known, \array_map(static fn (string $id): string => \ucfirst(\substr($id, 6)), $known));
    }

    public function findAccount(string $name): ?string
    {
        return $name === '' ? null : 'konto-' . \mb_strtolower($name);
    }
}
