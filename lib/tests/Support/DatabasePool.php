<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Storage\PdoConnection;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Datenbanken auf einem MySQL-Server für die Tests. Nach jedem Test werden sie geleert und wieder verwendet, denn das
 * Anlegen aller Tabellen dauert dort viel länger als der Test selbst.
 */
final class DatabasePool implements Extension
{
    /** @var list<PdoConnection> */
    private static array $free = [];

    /** @var list<PdoConnection> */
    private static array $used = [];

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class () implements FinishedSubscriber {
            public function notify(Finished $event): void
            {
                DatabasePool::release();
            }
        });
    }

    public static function take(string $url): PdoConnection
    {
        $connection = \array_pop(self::$free) ?? self::create($url);
        self::$used[] = $connection;

        return $connection;
    }

    private static function create(string $url): PdoConnection
    {
        $p = \parse_url($url);
        $name = 'mulink_' . \bin2hex(\random_bytes(5));
        $pdo = new \PDO("mysql:host={$p['host']};port=" . ($p['port'] ?? 3306), $p['user'], $p['pass'] ?? '');
        $pdo->exec("CREATE DATABASE {$name} CHARACTER SET utf8mb4");
        \register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE {$name}"));

        return PdoConnection::mysql($p['host'], $name, $p['user'], $p['pass'] ?? '', $p['port'] ?? 3306);
    }

    public static function release(): void
    {
        foreach (self::$used as $connection) {
            if ($connection->inTransaction()) {
                continue; // Der Test ist mittendrin gescheitert.
            }
            $tables = $connection->pdo()->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
            if ($tables !== []) {
                $connection->pdo()->exec(\implode(';', \array_map(static fn (string $t): string => "DELETE FROM `{$t}`", $tables)));
                // Alle Ergebnisse abholen, sonst bleibt die Verbindung belegt.
                $connection->pdo()->query('SELECT 1')->fetchAll();
            }
            self::$free[] = $connection;
        }
        self::$used = [];
    }
}
