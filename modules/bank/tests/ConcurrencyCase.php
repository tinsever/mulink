<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Mehrere Prozesse zahlen im selben Augenblick, siehe concurrent.php. Ein Modul, das darauf aufbaut, nennt in `ADDON` eigene Aufgaben. */
abstract class ConcurrencyCase extends TestCase
{
    protected const WORKERS = 5;

    /** Datei mit weiteren Modulen und Aufgaben */
    protected const ADDON = '';

    private ?string $file = null;

    /** @var array<string, mixed> */
    private array $target;

    /** @var list<array<string, string>> Navaria und Marodien */
    protected array $states;

    protected function setUp(): void
    {
        $url = (string)\getenv('MULINK_TEST_MYSQL');
        if ($url === '') {
            $this->file = \tempnam(\sys_get_temp_dir(), 'mulink-bank-') ?: throw new \RuntimeException('Keine Datei.');
            $this->target = ['sqlite' => $this->file];
        } else {
            $p = \parse_url($url);
            $this->target = ['mysql' => [$p['host'], (string)World::database()->value('SELECT DATABASE()'), $p['user'], $p['pass'] ?? '', $p['port'] ?? 3306]];
        }
        $this->target['addon'] = static::ADDON;
        $this->states = $this->finish($this->start('setup', []));
    }

    protected function tearDown(): void
    {
        \array_map(\unlink(...), $this->file === null ? [] : \glob($this->file . '*'));
    }

    /** @param array<string, mixed> $input @return array{resource, array<int, resource>} */
    private function start(string $task, array $input): array
    {
        $pipes = [];
        $process = \proc_open([\PHP_BINARY, __DIR__ . '/concurrent.php', \json_encode($this->target), $task, \json_encode($input)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    /** @param array{resource, array<int, resource>} $started */
    private function finish(array $started): mixed
    {
        [$process, $pipes] = $started;
        $output = (string)\stream_get_contents($pipes[1]);
        $error = (string)\stream_get_contents($pipes[2]);
        \proc_close($process);
        self::assertSame('', $error);

        return \json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
    }

    /** Alle Prozesse tun dasselbe zur selben Zeit. @param array<string, mixed> $input @return list<string> Ergebnisse, sortiert */
    protected function race(string $task, array $input): array
    {
        $input['start'] = (string)(\microtime(true) + 0.5);
        $workers = \array_map(fn (): array => $this->start($task, $input), \range(1, self::WORKERS));
        $results = \array_map($this->finish(...), $workers);
        \usort($results, static fn (string $a, string $b): int => [$a !== 'gebucht', $a] <=> [$b !== 'gebucht', $b]);

        return $results;
    }

    protected function assertAccount(int $side, string $account, string $amount, string $asset = ''): void
    {
        $input = ['state' => $this->states[$side]['state'], 'account' => $account] + ($asset === '' ? [] : ['asset' => $asset]);
        self::assertSame(['amount' => $amount, 'held' => '0', 'audit' => []], $this->finish($this->start('check', $input)));
    }
}
