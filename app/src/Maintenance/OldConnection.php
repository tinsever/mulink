<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Storage\Connection;

/**
 * Liest eine Datenbank, deren Tabellen noch einer älteren Version entsprechen. Tabellen, die es noch nicht gibt,
 * gelten als leer. Geschrieben wird hier nie.
 */
final class OldConnection implements Connection
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function all(string $sql, array $params = []): array
    {
        try {
            return $this->db->all($sql, $params);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1146 || \str_contains($e->getMessage(), 'no such table')) {
                return [];
            }
            throw $e;
        }
    }

    public function one(string $sql, array $params = []): ?array
    {
        return $this->all($sql, $params)[0] ?? null;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $row = $this->one($sql, $params);

        return $row === null ? null : \reset($row);
    }

    public function run(string $sql, array $params = []): int
    {
        throw new \LogicException('Diese Verbindung ist nur zum Lesen da.');
    }

    public function insert(string $table, array $row): int
    {
        return $this->run('');
    }

    public function insertIfMissing(string $table, array $row): bool
    {
        return $this->run('') > 0;
    }

    public function update(string $table, array $set, array $where): int
    {
        return $this->run('');
    }

    public function delete(string $table, array $where): int
    {
        return $this->run('');
    }

    public function transaction(callable $work): mixed
    {
        return $work();
    }

    public function snapshot(callable $work): mixed
    {
        return $this->db->snapshot($work);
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
        return $this->db->driver();
    }

    public function table(string $name): string
    {
        return $this->db->table($name);
    }
}
