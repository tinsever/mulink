<?php

declare(strict_types=1);

namespace MuLink\Standalone\Setup;

use MuLink\Storage\Connection;

/** Leere Datenbank für die Seiten der Einrichtung, solange es noch keine echte gibt. */
final class NullConnection implements Connection
{
    public function run(string $sql, array $params = []): int
    {
        return 0;
    }

    public function all(string $sql, array $params = []): array
    {
        return [];
    }

    public function one(string $sql, array $params = []): ?array
    {
        return null;
    }

    public function value(string $sql, array $params = []): mixed
    {
        return null;
    }

    public function insert(string $table, array $row): int
    {
        return 0;
    }

    public function insertIfMissing(string $table, array $row): bool
    {
        return true;
    }

    public function update(string $table, array $set, array $where): int
    {
        return 0;
    }

    public function delete(string $table, array $where): int
    {
        return 0;
    }

    public function transaction(callable $work): mixed
    {
        return $work();
    }

    public function snapshot(callable $work): mixed
    {
        return $work();
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function lock(string $name): void
    {
    }

    public function driver(): string
    {
        return 'sqlite';
    }

    public function table(string $name): string
    {
        return $name;
    }
}
