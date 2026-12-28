<?php

declare(strict_types=1);

namespace MuLink\Storage;

/**
 * Verbindung über PDO für SQLite, MySQL und MariaDB.
 */
final class PdoConnection extends SqlConnection
{
    private int $depth = 0;

    public function __construct(private readonly \PDO $pdo, private readonly string $prefix = 'mulink_')
    {
        if (\preg_match('/^[a-z0-9_]{0,20}$/', $prefix) !== 1) {
            throw new \InvalidArgumentException('Ungültiger Tabellenvorsatz.');
        }
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        if ($this->driver() === 'sqlite') {
            $pdo->exec('PRAGMA busy_timeout = 15000');
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
            // Das eingebaute LOWER lässt Umlaute groß.
            $lower = static fn (?string $text): ?string => $text === null ? null : \mb_strtolower($text);
            \method_exists($pdo, 'createFunction') ? $pdo->createFunction('LOWER', $lower, 1) : @$pdo->sqliteCreateFunction('LOWER', $lower, 1);
        } else {
            $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        }
    }

    public static function sqlite(string $file, string $prefix = 'mulink_'): self
    {
        return new self(\class_exists(\Pdo\Sqlite::class) ? new \Pdo\Sqlite('sqlite:' . $file) : new \PDO('sqlite:' . $file), $prefix);
    }

    public static function mysql(string $host, string $name, string $user, string $password, int $port = 3306, string $prefix = 'mulink_'): self
    {
        return new self(
            new \PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $password, [\PDO::ATTR_TIMEOUT => 10]),
            $prefix
        );
    }

    protected function prefix(): string
    {
        return $this->prefix;
    }

    public function driver(): string
    {
        return $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'sqlite' : 'mysql';
    }

    private function execute(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($this->sql($sql));
        foreach (self::bindable($params) as $i => $value) {
            $statement->bindValue($i + 1, $value, match (true) {
                \is_int($value) => \PDO::PARAM_INT,
                $value === null => \PDO::PARAM_NULL,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();

        return $statement;
    }

    public function run(string $sql, array $params = []): int
    {
        return $this->execute($sql, $params)->rowCount();
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->execute($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function insert(string $table, array $row): int
    {
        $this->run($this->insertSql('INSERT', $table, $row), \array_values($row));

        return (int)$this->pdo->lastInsertId();
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    public function transaction(callable $work): mixed
    {
        if ($this->depth > 0) {
            $this->depth++;
            try {
                return $work();
            } finally {
                $this->depth--;
            }
        }
        for ($attempt = 1; ; $attempt++) {
            $this->begin();
            $this->depth = 1;
            try {
                $result = $work();
                $this->pdo->exec('COMMIT');

                return $result;
            } catch (\Throwable $e) {
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (\PDOException) {
                    // Die Datenbank hat die Transaktion schon verworfen.
                }
                // Verklemmung oder Zeitüberschreitung beim Sperren: noch einmal von vorn.
                if ($e instanceof \PDOException && \in_array($e->errorInfo[1] ?? 0, [1205, 1213, 5, 6], true) && self::again($attempt)) {
                    continue;
                }
                throw $e;
            } finally {
                $this->depth = 0;
            }
        }
    }

    public function snapshot(callable $work): mixed
    {
        // Ohne WAL hielte ein langes Lesen in SQLite alle Schreibenden auf.
        if ($this->depth > 0 || ($this->driver() === 'sqlite' && $this->value('PRAGMA journal_mode') !== 'wal')) {
            return $work();
        }
        if ($this->driver() === 'sqlite') {
            $this->pdo->exec('BEGIN');
        } else {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        }
        $this->depth = 1;
        try {
            return $work();
        } finally {
            $this->depth = 0;
            $this->pdo->exec('ROLLBACK');
        }
    }

    private function begin(): void
    {
        if ($this->driver() === 'sqlite') {
            $this->pdo->exec('BEGIN IMMEDIATE');
        } else {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->pdo->exec('START TRANSACTION');
        }
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }
}
