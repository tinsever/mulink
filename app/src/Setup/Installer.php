<?php

declare(strict_types=1);

namespace MuLink\Standalone\Setup;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Modules\Extent;
use MuLink\Node;
use MuLink\Standalone\Accounts\Tables;
use MuLink\Standalone\App;
use MuLink\Standalone\Configuration;
use MuLink\Standalone\Maintenance\SelfTest;
use MuLink\Standalone\Paths;
use MuLink\Standalone\Ui\Color;
use MuLink\Storage\Schema;
use MuLink\Support\UserError;

/**
 * Legt eine Instanz an. Einrichtung im Browser und Kommandozeile gehen denselben Weg.
 */
final class Installer
{
    public function __construct(private readonly Paths $paths)
    {
    }

    /** SQLite mit einem Namen, den niemand erraten kann. @return array<string, mixed> */
    public static function sqlite(): array
    {
        return ['driver' => 'sqlite', 'file' => 'db-' . \bin2hex(\random_bytes(16)) . '.sqlite', 'prefix' => 'mulink_'];
    }

    /** @return array<string, mixed> */
    public static function mysql(string $host, int $port, string $name, string $user, string $password, string $prefix): array
    {
        $prefix = \strtolower(\trim($prefix));
        // Manche Anbieter nennen den Port zusammen mit dem Rechnernamen.
        if (\preg_match('/^([^:\/]+):(\d{1,5})$/', $host, $m) === 1) {
            [$host, $port] = [$m[1], (int)$m[2]];
        }
        foreach (['host' => [$host, '/^[A-Za-z0-9._-]{1,200}$/', 'Bitte gib den Server an, oft localhost.'], 'dbname' => [$name, '/^[^\0;\/\\\\`]{1,64}$/', 'Bitte gib den Namen der Datenbank an.'], 'user' => [$user, '/^.{1,80}$/', 'Bitte gib den Benutzer an.'], 'prefix' => [$prefix, '/^[a-z0-9_]{0,20}$/', 'Der Vorsatz darf nur Kleinbuchstaben, Ziffern und Unterstriche enthalten.']] as $field => [$value, $pattern, $message]) {
            if (\preg_match($pattern, $value) !== 1) {
                throw new UserError($message, $field);
            }
        }

        return ['driver' => 'mysql', 'host' => $host, 'port' => $port < 1 || $port > 65535 ? 3306 : $port, 'name' => $name, 'user' => $user, 'password' => $password, 'prefix' => $prefix];
    }

    /** Prüft Verbindung, Version und Rechte. @param array<string, mixed> $database */
    public function testDatabase(array $database): void
    {
        if (!\in_array($database['driver'], \PDO::getAvailableDrivers(), true)) {
            throw new UserError('Auf dem Server fehlt die PHP-Erweiterung pdo_' . $database['driver'] . '.', 'driver');
        }
        try {
            $db = App::connect($database, $this->paths);
        } catch (\PDOException $e) {
            throw match (true) {
                $database['driver'] === 'sqlite' => new UserError('SQLite kann im Datenordner keine Datenbank anlegen. Prüfe die Schreibrechte.'),
                \in_array((int)$e->getCode(), [1045, 1698], true) => new UserError('Benutzer oder Kennwort der Datenbank stimmen nicht.', 'dbpassword'),
                \in_array((int)$e->getCode(), [1044, 1049], true) => new UserError('Diese Datenbank gibt es nicht, oder der Benutzer darf sie nicht verwenden.', 'dbname'),
                \in_array((int)$e->getCode(), [2002, 2003, 2005, 2006], true) => new UserError('Der Datenbankserver antwortet nicht. Stimmen Server und Port?', 'host'),
                default => new UserError('Die Datenbank meldet einen Fehler (Nummer ' . (int)$e->getCode() . ').', 'host'),
            };
        }
        if ($database['driver'] === 'mysql') {
            $version = (string)$db->value('SELECT VERSION()');
            $maria = \stripos($version, 'mariadb') !== false;
            $number = \preg_match('/(\d+\.\d+\.\d+)/', $maria ? (string)\preg_replace('/^5\.5\.5-/', '', $version) : $version, $m) === 1 ? $m[1] : '0';
            if (\version_compare($number, $maria ? '10.3.0' : '5.7.8', '<')) {
                throw new UserError(($maria ? 'MariaDB ' : 'MySQL ') . $number . ' ist zu alt. µLink braucht MySQL 5.7.8 oder MariaDB 10.3.', 'host');
            }
            if ($db->all("SHOW TABLES LIKE '" . \str_replace('_', '\\_', $database['prefix']) . "%'") !== [] && $this->hasTables($database)) {
                throw new UserError("In dieser Datenbank liegen schon Tabellen mit dem Vorsatz {$database['prefix']}. Wähle einen anderen Vorsatz.", 'prefix');
            }
        }
        try {
            foreach (['CREATE TABLE {pruefung} (id INTEGER PRIMARY KEY, text VARCHAR(20))', 'ALTER TABLE {pruefung} ADD COLUMN zusatz VARCHAR(20)', "INSERT INTO {pruefung} (id, text) VALUES (1, 'ä')", 'DELETE FROM {pruefung} WHERE id = 1', 'DROP TABLE {pruefung}'] as $sql) {
                $db->run($sql);
            }
        } catch (\PDOException) {
            throw new UserError('Der Benutzer darf in dieser Datenbank keine Tabellen anlegen und ändern.', 'user');
        }
    }

    /** @param array<string, mixed> $database */
    private function hasTables(array $database): bool
    {
        $db = App::connect($database, $this->paths);
        $existing = \array_map(static fn (array $row): string => \strtolower((string)\reset($row)), $db->all('SHOW TABLES'));
        foreach (\array_keys(Schema::core() + Tables::all()) as $table) {
            if (\in_array($database['prefix'] . $table, $existing, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Schreibt die Konfiguration und legt die Tabellen an.
     *
     * @param array<string, mixed> $database
     * @param array<string, mixed> $more Weitere Werte der Konfiguration
     */
    public function prepare(string $url, array $database, array $more = []): App
    {
        $this->paths->prepareData();
        $this->testDatabase($database);
        $config = Configuration::load($this->paths);
        if ($config->isInstalled()) {
            throw new UserError('Die Anwendung ist schon eingerichtet.');
        }
        $config->save($more + Configuration::fresh(['url' => \rtrim($url, '/'), 'database' => $database]));
        try {
            $app = new App($this->paths);
            $app->migration()->install();
        } catch (\Throwable $e) {
            $this->discard();
            throw $e;
        }
        if ($database['driver'] === 'sqlite') {
            @\chmod($this->paths->data((string)$database['file']), 0640);
        }

        return $app;
    }

    /** Verwirft eine unfertige Einrichtung samt ihrer Datenbank. */
    public function discard(): void
    {
        $config = Configuration::load($this->paths);
        if ($config->isInstalled() || !$config->exists()) {
            return;
        }
        $database = $config->database();
        if (($database['driver'] ?? '') === 'sqlite') {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @\unlink($this->paths->data(\basename((string)$database['file'])) . $suffix);
            }
        } elseif ($database !== []) {
            try {
                $db = App::connect($database, $this->paths);
                foreach (\array_keys(Schema::core() + (new App($this->paths))->node()->modules()->tables() + Tables::all()) as $table) {
                    $db->run("DROP TABLE IF EXISTS {{$table}}");
                }
            } catch (\PDOException) {
                // Ohne Verbindung bleiben die leeren Tabellen liegen.
            }
        }
        @\unlink($this->paths->data('config.php'));
        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($this->paths->data('config.php'), true);
        }
    }

    /**
     * @param list<string> $modules im kleinen Umfang die Bausteine: bank, flughafen, post, dazu boerse
     * @param string $extent siehe `Extent`. Leer: Der Betreiber wählt danach im Browser.
     */
    public function createState(App $app, string $name, string $handle, string $description, string $color, array $modules, string $extent = Extent::WHOLE): State
    {
        if (\mb_strlen($description) > 3000) {
            throw new UserError('Die Beschreibung darf höchstens 3000 Zeichen lang sein.', 'description');
        }
        if ($extent !== '' && !isset(Extent::ALL[$extent])) {
            throw new UserError('Bitte wähle, was du einrichten möchtest: ' . \implode(', ', \array_keys(Extent::ALL)) . '.', 'extent');
        }
        $node = $app->node();

        return $node->db->transaction(function () use ($node, $name, $handle, $description, $color, $modules, $extent): State {
            $state = $node->states()->create($name, $handle, ['description' => $description, 'color' => Color::clean($color)]);
            if ($extent !== Extent::WHOLE) {
                $node->extent()->begin($state);
            }
            match ($extent) {
                '' => null,
                Extent::WHOLE => \array_map(static fn (string $id): array => $node->modules()->enable($state, $id), \array_intersect(\array_keys($node->modules()->all()), $modules)),
                default => $this->startKits($node, $state, $extent, $modules),
            };

            return $node->states()->get($state->id);
        });
    }

    /** Richtet die Bausteine mit ihren Vorschlägen ein, wie es im Browser mit „Weiter“ geschieht. @param list<string> $chosen */
    private function startKits(Node $node, State $state, string $extent, array $chosen): void
    {
        $node->extent()->change($state, $extent);
        $chosen = $chosen === [] ? ['bank', 'flughafen'] : $chosen;
        $actor = Actor::system('Einrichtung');
        foreach ($node->extent()->kits() as $id => $kit) {
            if (\in_array($id, $chosen, true) || ($id === 'bank' && $extent === Extent::ECONOMY)) {
                $kit->start($state, $actor, $kit->defaults($state));
            }
        }
        if ($extent === Extent::ECONOMY) {
            $economy = $node->extent()->economy() ?? throw new UserError('Dafür fehlt das Modul Wirtschaft.', 'extent');
            $economy->start($state, $actor, ['wirtschaft_exchange' => \in_array('boerse', $chosen, true) ? '1' : ''] + $economy->defaults($state));
        }
        $node->extent()->finish($state);
    }

    /** Schließt die Einrichtung ab. Ab jetzt ist die Instanz erreichbar. */
    public function complete(App $app, ?bool $rewriteSeen): App
    {
        $detected = SelfTest::detectsRewrite($app);
        $app->config->save(['rewrite' => $detected ?? ($rewriteSeen === true), 'installed_at' => \gmdate('c')]);
        $fresh = new App($this->paths, null, $rewriteSeen);
        foreach ($fresh->node()->states()->all() as $state) {
            // Das Profil nennt die Adressen der Seiten, und die stehen erst jetzt fest.
            $fresh->node()->states()->publish($state->id);
        }
        $fresh->options()->set('backup_last', $fresh->node()->clock->now());
        (new SetupCode($this->paths))->remove();
        $fresh->wellKnown()->install();

        return $fresh;
    }
}
