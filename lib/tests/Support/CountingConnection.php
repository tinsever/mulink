<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Storage\Connection;

/** Zählt jede Abfrage. Auf Webspace steht die Datenbank oft auf einem anderen Rechner, dann kostet jede einzelne Zeit. */
final class CountingConnection implements Connection
{
    public static int $count = 0;

    /** @var array<string, int> */
    public static array $seen = [];

    public function __construct(private readonly Connection $inner)
    {
    }

    private static function count(string $sql): void
    {
        self::$count++;
        self::$seen[$sql] = (self::$seen[$sql] ?? 0) + 1;
    }

    public function run(string $sql, array $params = []): int
    {
        self::count($sql);

        return $this->inner->run($sql, $params);
    }

    public function all(string $sql, array $params = []): array
    {
        self::count($sql);

        return $this->inner->all($sql, $params);
    }

    public function one(string $sql, array $params = []): ?array
    {
        self::count($sql);

        return $this->inner->one($sql, $params);
    }

    public function value(string $sql, array $params = []): mixed
    {
        self::count($sql);

        return $this->inner->value($sql, $params);
    }

    public function insert(string $table, array $row): int
    {
        self::count("insert {$table}");

        return $this->inner->insert($table, $row);
    }

    public function insertIfMissing(string $table, array $row): bool
    {
        self::count("insert {$table}");

        return $this->inner->insertIfMissing($table, $row);
    }

    public function update(string $table, array $set, array $where): int
    {
        self::count("update {$table}");

        return $this->inner->update($table, $set, $where);
    }

    public function delete(string $table, array $where): int
    {
        self::count("delete {$table}");

        return $this->inner->delete($table, $where);
    }

    public function transaction(callable $work): mixed
    {
        return $this->inner->transaction($work);
    }

    public function snapshot(callable $work): mixed
    {
        return $this->inner->snapshot($work);
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }

    public function lock(string $name): void
    {
        self::count('lock');
        $this->inner->lock($name);
    }

    public function driver(): string
    {
        return $this->inner->driver();
    }

    public function table(string $name): string
    {
        return $this->inner->table($name);
    }
}
