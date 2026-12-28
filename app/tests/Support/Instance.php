<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests\Support;

use MuLink\Federation\State;
use MuLink\Standalone\App;
use MuLink\Standalone\Maintenance\Updater;
use MuLink\Standalone\Paths;
use MuLink\Standalone\Setup\Installer;
use MuLink\Support\Clock;

/**
 * Fertige Instanz in einem eigenen Ordner.
 *
 * Mit MULINK_TEST_MYSQL=mysql://nutzer:kennwort@host:port/datenbank laufen dieselben Tests gegen MySQL oder MariaDB.
 */
final class Instance
{
    public const PASSWORD = 'Leuchtturm-Hafen-7';

    /** @var list<string> */
    private static array $folders = [];

    private function __construct(public readonly App $app, public readonly State $state, public readonly Clock $clock)
    {
    }

    /** Leerer Ordner, der am Ende der Tests verschwindet. */
    public static function folder(): string
    {
        if (self::$folders === []) {
            \register_shutdown_function(static fn () => \array_map(Updater::remove(...), self::$folders));
        }
        $folder = (string)\realpath(\sys_get_temp_dir()) . '/mulink-test-' . \bin2hex(\random_bytes(6));
        \mkdir($folder, 0750);

        return self::$folders[] = $folder;
    }

    public static function paths(?string $folder = null): Paths
    {
        return Paths::detect(($folder ?? self::folder()) . '/daten');
    }

    /** Liest den Einrichtungscode ab, wie ein Betreiber mit FTP-Zugang. */
    public static function setupCode(Paths $paths): string
    {
        return \substr(\basename((\glob($paths->data('einrichtungscode-*.txt')) ?: [''])[0], '.txt'), 17);
    }

    /** @return array<string, mixed> */
    public static function database(): array
    {
        $url = \getenv('MULINK_TEST_MYSQL');
        if (!\is_string($url) || $url === '') {
            return Installer::sqlite();
        }
        $p = \parse_url($url);

        return Installer::mysql($p['host'], $p['port'] ?? 3306, \trim($p['path'] ?? '', '/'), $p['user'], $p['pass'] ?? '', 't' . \bin2hex(\random_bytes(4)) . '_');
    }

    /** @param array<string, mixed> $config */
    public static function create(array $config = [], string $url = 'https://navaria.example', ?Paths $paths = null): self
    {
        $paths ??= self::paths();
        $installer = new Installer($paths);
        $app = $installer->prepare($url, self::database(), $config);
        $app->accounts()->create('Leitung', 'leitung@navaria.example', self::PASSWORD, true);
        $state = $installer->createState($app, 'Republik Navaria', 'navaria', 'Ein Inselstaat.', '#1d5c63', []);
        $app->config->save(['rewrite' => $config['rewrite'] ?? true, 'installed_at' => \gmdate('c')]);
        $clock = new Clock();
        $app = new App($paths, null, null, $clock);
        $app->node()->states()->publish($state->id);
        $app->options()->set('backup_last', $clock->now());

        return new self($app, $app->node()->states()->get($state->id), $clock);
    }

    /** Dieselbe Instanz, frisch von der Platte gelesen. */
    public function reopen(): App
    {
        return new App($this->app->paths, null, null, $this->clock);
    }
}
