<?php

/**
 * Misst Zeit und Arbeitsspeicher von Sicherung und Rücksicherung mit einer großen erzeugten Datenbank.
 *
 * Aufruf: php scripts/measure-backup.php [MB]   Umfang der Daten, Vorgabe 300
 * Mit MULINK_TEST_MYSQL=mysql://nutzer:kennwort@host:port gegen MySQL oder MariaDB, sonst eine Datei mit SQLite.
 */

declare(strict_types=1);

use MuLink\Config;
use MuLink\Node;
use MuLink\Storage\BackupFile;
use MuLink\Storage\PdoConnection;
use MuLink\Support\Codec;
use MuLink\Tests\Support\Network;
use MuLink\Tests\Support\TestUrls;
use MuLink\Tests\Support\World;

require __DIR__ . '/../lib/vendor/autoload.php';
ini_set('memory_limit', '-1');

$megabytes = max(1, (int)($argv[1] ?? 300));
$folder = sys_get_temp_dir() . '/mulink-messung-' . bin2hex(random_bytes(6));
mkdir($folder);
register_shutdown_function(static function () use ($folder): void {
    array_map('unlink', glob($folder . '/*') ?: []);
    rmdir($folder);
});
$db = getenv('MULINK_TEST_MYSQL') ? World::database() : PdoConnection::sqlite($folder . '/daten.sqlite');
$node = new Node($db, new Config('navaria.example', str_repeat('x', 40), new TestUrls('navaria.example')), new Network());
$node->migrate();
$node->boot();
$node->states()->create('Navaria', 'navaria');

$measure = static function (string $name, callable $work): mixed {
    gc_collect_cycles();
    $before = memory_get_usage();
    // Vor PHP 8.2 bleibt der Höchststand des ganzen Laufs stehen.
    function_exists('memory_reset_peak_usage') && memory_reset_peak_usage();
    $start = microtime(true);
    $result = $work();
    printf("%-12s %6.1f s   zusätzlich %5.1f MB\n", $name, microtime(true) - $start, (memory_get_peak_usage() - $before) / 1048576);

    return $result;
};

// Je MB ein halbes MB Anhänge, die sich nicht packen lassen, und 700 kurze Zeilen mit Text.
$measure('Erzeugen', static function () use ($node, $db, $megabytes): void {
    for ($i = 0; $i < $megabytes; $i++) {
        $db->transaction(static function () use ($node, $db, $i): void {
            if ($i % 5 === 0) {
                $node->blobs()->store(random_bytes(1966080), 'application/octet-stream');
            }
            for ($part = 0; $part < 7; $part++) {
                $values = [];
                for ($n = 0; $n < 100; $n++) {
                    array_push($values, "s{$i}", "{$part}.{$n}", Codec::json(implode(' ', array_map(static fn (): string => base_convert((string)random_int(0, 99999), 10, 36), range(1, 130)))));
                }
                $db->run('INSERT INTO {setting} (state_id, name, value) VALUES ' . implode(', ', array_fill(0, 100, '(?, ?, ?)')), $values);
            }
        });
    }
});
$db->driver() === 'sqlite' || $db->all('ANALYZE TABLE {blob}, {setting}');
printf("PHP %s, %s %s, Daten %d MB\n", PHP_VERSION, $db->driver(), $db->value($db->driver() === 'sqlite' ? 'SELECT sqlite_version()' : 'SELECT VERSION()'), intdiv($node->backup()->capacity()->size(), 1048576));

$measure('Schreiben', static fn () => $node->backup()->save($folder . '/a.mu', 'ein langes Kennwort'));
$backup = $measure('Prüfen', static fn () => BackupFile::open($folder . '/a.mu', 'ein langes Kennwort'));
$measure('Einspielen', static fn () => $node->backup()->restore($backup));
printf("Datei %d MB, %d Zeilen\n", intdiv((int)filesize($folder . '/a.mu'), 1048576), $backup->count);
