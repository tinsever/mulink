<?php

declare(strict_types=1);

namespace MuLink\Storage;

/**
 * Gemeinsame Teile der Verbindungen.
 */
abstract class SqlConnection implements Connection
{
    /** @var array<string, string> */
    private array $prepared = [];

    abstract protected function prefix(): string;

    public function table(string $name): string
    {
        return $this->prefix() . $name;
    }

    protected function sql(string $sql): string
    {
        return $this->prepared[$sql] ??= (string)\preg_replace_callback(
            '/\{([a-z][a-z0-9_]*)\}/',
            fn (array $m): string => $this->quote($this->table($m[1])),
            $sql
        );
    }

    protected function quote(string $name): string
    {
        return '`' . $name . '`';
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

    public function insertIfMissing(string $table, array $row): bool
    {
        $verb = $this->driver() === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';

        return $this->run($this->insertSql($verb, $table, $row), \array_values($row)) > 0;
    }

    /** @param array<string, mixed> $row */
    protected function insertSql(string $verb, string $table, array $row): string
    {
        return $verb . ' INTO {' . $table . '} (' . \implode(', ', \array_map($this->quote(...), \array_keys($row))) . ') VALUES ('
            . \implode(', ', \array_fill(0, \count($row), '?')) . ')';
    }

    public function update(string $table, array $set, array $where): int
    {
        if ($set === []) {
            return 0;
        }
        [$condition, $params] = $this->condition($where);
        $assign = \implode(', ', \array_map(fn (string $c): string => $this->quote($c) . ' = ?', \array_keys($set)));

        return $this->run("UPDATE {{$table}} SET {$assign} WHERE {$condition}", [...\array_values($set), ...$params]);
    }

    public function delete(string $table, array $where): int
    {
        [$condition, $params] = $this->condition($where);

        return $this->run("DELETE FROM {{$table}} WHERE {$condition}", $params);
    }

    /**
     * @param array<string, mixed> $where
     * @return array{string, list<mixed>}
     */
    private function condition(array $where): array
    {
        if ($where === []) {
            throw new \LogicException('Änderungen ohne Bedingung sind nicht erlaubt.');
        }
        $parts = [];
        $params = [];
        foreach ($where as $column => $value) {
            if ($value === null) {
                $parts[] = $this->quote($column) . ' IS NULL';
            } else {
                $parts[] = $this->quote($column) . ' = ?';
                $params[] = $value;
            }
        }

        return [\implode(' AND ', $parts), $params];
    }

    public function lock(string $name): void
    {
        if (!$this->inTransaction()) {
            throw new \LogicException('Sperren gelten nur in einer Transaktion.');
        }
        if (\strlen($name) > 100) {
            throw new \LogicException('Der Name einer Sperre hat höchstens 100 Zeichen.');
        }
        if ($this->driver() === 'sqlite') {
            // Schreibende Transaktionen laufen in SQLite ohnehin nacheinander.
            return;
        }
        // Sperrt die Zeile sofort ausschließlich. INSERT IGNORE sperrt sie erst geteilt, und mehrere Wartende verklemmen sich dann.
        $this->run('INSERT INTO {lock} (name) VALUES (?) ON DUPLICATE KEY UPDATE name = name', [$name]);
    }

    /** Nach einer Verklemmung: kurz warten und sagen, ob sich ein weiterer Versuch lohnt. */
    protected static function again(int $attempt): bool
    {
        if ($attempt >= 8) {
            return false;
        }
        \usleep(\random_int(10000, 40000 * $attempt));

        return true;
    }

    /** @param list<mixed> $params */
    protected static function bindable(array $params): array
    {
        return \array_map(static fn (mixed $v): mixed => match (true) {
            \is_bool($v) => (int)$v,
            \is_array($v) || $v instanceof \stdClass => \MuLink\Support\Codec::json($v),
            default => $v,
        }, $params);
    }
}
