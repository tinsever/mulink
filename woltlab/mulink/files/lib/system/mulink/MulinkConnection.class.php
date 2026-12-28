<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Storage\SqlConnection;
use wcf\system\database\exception\DatabaseException;
use wcf\system\database\exception\DatabaseQueryExecutionException;
use wcf\system\database\statement\PreparedStatement;
use wcf\system\WCF;

/**
 * Verbindung der Bibliothek über die Datenbank des Forums.
 */
final class MulinkConnection extends SqlConnection
{
    private int $depth = 0;

    #[\Override]
    protected function prefix(): string
    {
        return self::tablePrefix();
    }

    public static function tablePrefix(): string
    {
        return 'wcf' . WCF_N . '_mulink_';
    }

    #[\Override]
    public function driver(): string
    {
        return 'mysql';
    }

    /** @param list<mixed> $params */
    private function execute(string $sql, array $params): PreparedStatement
    {
        $statement = WCF::getDB()->prepareUnmanaged($this->sql($sql));
        $statement->execute(self::bindable($params));

        return $statement;
    }

    #[\Override]
    public function run(string $sql, array $params = []): int
    {
        return $this->execute($sql, $params)->getAffectedRows();
    }

    #[\Override]
    public function all(string $sql, array $params = []): array
    {
        return $this->execute($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
    }

    #[\Override]
    public function insert(string $table, array $row): int
    {
        $this->run($this->insertSql('INSERT', $table, $row), \array_values($row));

        return (int)WCF::getDB()->getInsertID($this->table($table), 'id');
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Läuft schon eine Transaktion des Forums, wird sie mitbenutzt (Sicherungspunkt). Eine Wiederholung nach einer
     * Verklemmung ist dann nicht möglich, weil die Datenbank auch die äußere Transaktion verworfen hat.
     */
    #[\Override]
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

        for ($attempt = 1;; $attempt++) {
            $nested = !$this->isolate('READ COMMITTED');
            WCF::getDB()->beginTransaction();
            $this->depth = 1;
            try {
                $result = $work();
                WCF::getDB()->commitTransaction();

                return $result;
            } catch (\Throwable $e) {
                try {
                    WCF::getDB()->rollBackTransaction();
                } catch (DatabaseException) {
                    // Die Datenbank hat die Transaktion schon verworfen.
                }
                if (!$nested && self::isLockFailure($e) && self::again($attempt)) {
                    continue;
                }

                throw $e;
            } finally {
                $this->depth = 0;
            }
        }
    }

    #[\Override]
    public function snapshot(callable $work): mixed
    {
        if ($this->depth > 0 || !$this->isolate('REPEATABLE READ')) {
            return $work();
        }
        WCF::getDB()->beginTransaction();
        $this->depth = 1;
        try {
            return $work();
        } finally {
            $this->depth = 0;
            WCF::getDB()->rollBackTransaction();
        }
    }

    /** Gilt nur für die nächste Transaktion. Falsch, wenn schon eine offen ist. */
    private function isolate(string $level): bool
    {
        try {
            WCF::getDB()->prepareUnmanaged("SET TRANSACTION ISOLATION LEVEL {$level}")->execute();
        } catch (DatabaseQueryExecutionException $e) {
            if ((int)$e->getDriverCode() === 1568) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    private static function isLockFailure(\Throwable $e): bool
    {
        return $e instanceof DatabaseQueryExecutionException && \in_array((int)$e->getDriverCode(), [1205, 1213], true);
    }
}
