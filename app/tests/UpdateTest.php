<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\App;
use MuLink\Standalone\Maintenance\Package;
use MuLink\Standalone\Maintenance\Updater;
use MuLink\Standalone\Paths;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Support\UserError;
use MuLink\Version;
use PHPUnit\Framework\TestCase;

final class UpdateTest extends TestCase
{
    /** Kleinstes gültiges Paket. @param array<string, string|null> $change @return array<string, string> */
    private static function files(string $version, array $change = []): array
    {
        return \array_filter($change + [
            '.htaccess' => "# Regeln {$version}\n", 'index.php' => "<?php // {$version}\n", 'src/bootstrap.php' => "<?php // {$version}\n", 'src/Bleibt.php' => "<?php // gleich\n", 'assets/app.css' => "/* {$version} */\n",
            'lib/src/Version.php' => "<?php\nfinal class Version { public const NUMBER = '{$version}'; }\n",
            'paket.json' => (string)\json_encode(['name' => 'mulink-standalone', 'version' => $version, 'php' => '8.1.2']),
        ], static fn (?string $c): bool => $c !== null);
    }

    /** @param array<string, string> $files */
    private static function sums(array $files): string
    {
        return \implode('', \array_map(static fn (string $f, string $c): string => \hash('sha256', $c) . '  ' . $f . "\n", \array_keys($files), $files));
    }

    /** @param array<string, string> $files */
    private static function zip(array $files, ?string $sums = null, string $prefix = 'mulink/'): string
    {
        $path = Instance::folder() . '/paket.zip';
        if (\class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            $zip->open($path, \ZipArchive::CREATE);
        } else {
            $zip = new \PharData($path);
        }
        foreach ($files + ['pruefsummen.txt' => $sums ?? self::sums($files)] as $name => $content) {
            $zip->addFromString($prefix . $name, $content);
        }
        if ($zip instanceof \ZipArchive) {
            $zip->close();
        }
        unset($zip);

        return (string)\file_get_contents($path);
    }

    /** Instanz, deren Programmordner aus einem kleinen Paket besteht. */
    private static function installed(): App
    {
        $root = Instance::folder();
        $files = self::files(Version::NUMBER, ['src/Alt.php' => "<?php // fällt weg\n"]);
        foreach ($files + ['pruefsummen.txt' => self::sums($files)] as $name => $content) {
            @\mkdir(\dirname($root . '/' . $name), 0755, true);
            \file_put_contents($root . '/' . $name, $content);
        }

        return Instance::create([], 'https://navaria.example', new Paths($root, $root . '/daten', \dirname(__DIR__, 2) . '/lib'))->app;
    }

    /** @return array<string, string> */
    private static function snapshot(App $app): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($app->paths->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = \substr($file->getPathname(), \strlen($app->paths->root) + 1);
            if (!\str_starts_with($name, 'daten/') && $name !== 'rueckweg.php') {
                $files[$name] = (string)\file_get_contents($file->getPathname());
            }
        }
        \ksort($files);

        return $files;
    }

    public function testUpdateAndWayBack(): void
    {
        $app = self::installed();
        \file_put_contents($app->paths->root . '/.htaccess', "# eigene Regeln\n");
        @\mkdir($app->paths->root . '/module/eigenes', 0755, true);
        \file_put_contents($app->paths->root . '/module/eigenes/module.json', '{}');
        $before = self::snapshot($app);

        $id = $app->updater()->stageUpload(self::zip(self::files('99.0.1', ['src/Neu.php' => "<?php // neu\n"])));
        $info = $app->updater()->inspect($id);
        self::assertSame(['99.0.1', 1, ['.htaccess']], [$info['version'], $info['removed'], $info['kept']]);
        self::assertSame($before, self::snapshot($app), 'Das Prüfen ändert noch nichts.');

        $app->updater()->apply($id, 'geheimer-link');
        $after = self::snapshot($app);
        self::assertSame('99.0.1', Package::version($app->paths->root));
        self::assertArrayHasKey('src/Neu.php', $after);
        self::assertArrayNotHasKey('src/Alt.php', $after);
        self::assertArrayNotHasKey('.aktualisierung', $after);
        self::assertSame("# eigene Regeln\n", $after['.htaccess']);
        self::assertArrayHasKey('module/eigenes/module.json', $after);
        self::assertSame([], Package::differences($app->paths->root));
        self::assertSame(['aktualisierung'], \array_column($app->backups()->list(), 'reason'), 'Vorher entsteht eine Sicherung.');
        $undo = (string)\file_get_contents($app->paths->root . '/rueckweg.php');
        self::assertStringNotContainsString('geheimer-link', $undo);

        $app->updater()->rollback($id);
        self::assertSame($before, self::snapshot($app));
        self::assertFileDoesNotExist($app->paths->root . '/rueckweg.php');
    }

    /** Die Datei für den Rückweg muss ohne die Klassen der Anwendung laufen. */
    public function testWayBackWorksWithoutTheApplication(): void
    {
        $app = self::installed();
        $before = self::snapshot($app);
        $id = $app->updater()->stageUpload(self::zip(self::files('99.0.1')));
        $app->updater()->apply($id, 'geheimer-link');
        $run = static function (string $token) use ($app): string {
            $code = '$_SERVER["REQUEST_METHOD"] = "POST"; $_POST = ["t" => ' . \var_export($token, true) . ']; include ' . \var_export($app->paths->root . '/rueckweg.php', true) . ';';

            return (string)\shell_exec(\escapeshellarg(\PHP_BINARY) . ' -r ' . \escapeshellarg($code));
        };
        self::assertStringContainsString('ungültig', $run('falsch'));
        self::assertNotSame($before, self::snapshot($app));
        self::assertStringContainsString('wiederhergestellt', $run('geheimer-link'));
        self::assertSame($before, self::snapshot($app));
        self::assertFileDoesNotExist($app->paths->root . '/rueckweg.php');
    }

    public function testBrokenPackagesAreRefused(): void
    {
        $app = self::installed();
        $before = self::snapshot($app);
        $good = self::files('99.0.1');
        $cases = [
            'kein lesbares ZIP' => 'das ist kein Archiv',
            'kein Paket von µLink' => self::zip(['liesmich.txt' => 'Hallo']),
            'beschädigt' => self::zip(['index.php' => '<?php // verändert'] + $good, self::sums($good)),
            'nicht in seiner Liste' => self::zip(['src/Fremd.php' => '<?php'] + $good, self::sums($good)),
            'Datenordner' => self::zip($bad = ['daten/config.php' => '<?php'] + $good, self::sums($bad)),
            'unvollständig' => self::zip(self::files('99.0.1', ['src/bootstrap.php' => null])),
            'Installiert ist schon' => self::zip(self::files('0.0.1')),
            'braucht PHP' => self::zip(self::files('99.0.1', ['paket.json' => '{"name":"mulink-standalone","version":"99.0.1","php":"99.0"}'])),
        ];
        foreach ($cases as $message => $content) {
            try {
                $app->updater()->stageUpload($content);
                self::fail("Erwartet: {$message}");
            } catch (UserError $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        self::assertSame($before, self::snapshot($app));
        self::assertSame([], \glob($app->paths->data('aktualisierung') . '/*', \GLOB_ONLYDIR), 'Verworfene Pakete bleiben nicht liegen.');
    }

    public function testPathsOutOfThePackageAreRefused(): void
    {
        if (!\class_exists(\ZipArchive::class)) {
            self::markTestSkipped('PharData lässt solche Archive gar nicht erst entstehen.');
        }
        $app = self::installed();
        $this->expectException(UserError::class);
        $this->expectExceptionMessage('unzulässige Pfade');
        $app->updater()->stageUpload(self::zip(['../boese.php' => '<?php'] + self::files('99.0.1'), null, ''));
    }

    public function testFailedExchangeIsUndone(): void
    {
        $app = self::installed();
        $before = self::snapshot($app);
        // Im Weg der neuen Datei liegt ein Ordner. Das fällt erst mitten im Austausch auf.
        $id = $app->updater()->stageUpload(self::zip(self::files('99.0.1', ['zuletzt/Neu.php' => '<?php'])));
        \mkdir($app->paths->root . '/zuletzt/Neu.php/x', 0755, true);
        try {
            $app->updater()->apply($id, 'geheimer-link');
            self::fail('Der Austausch hätte scheitern müssen.');
        } catch (UserError $e) {
            self::assertStringContainsString('zurückgenommen', $e->getMessage());
        }
        Updater::remove($app->paths->root . '/zuletzt');
        self::assertSame($before, self::snapshot($app));
    }

    public function testMigrationBacksUpFirst(): void
    {
        $instance = Instance::create();
        $app = $instance->app;
        self::assertFalse($app->migration()->isNeeded());
        $app->connection()->run('ALTER TABLE {user} DROP COLUMN notified_at');
        $app->options()->set('version', '0.8.0');
        $app->options()->set('schema', 'alt');

        $app = $instance->reopen();
        self::assertTrue($app->migration()->isNeeded());
        self::assertTrue($app->migration()->run());
        $app = $instance->reopen();
        self::assertFalse($app->migration()->isNeeded());
        self::assertSame(Version::NUMBER, $app->options()->text('version'));
        self::assertSame(['aktualisierung'], \array_column($app->backups()->list(), 'reason'));
        self::assertArrayHasKey('notified_at', (array)$app->connection()->one('SELECT * FROM {user}'));
        self::assertSame('Leitung', $app->accounts()->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1')->name);
    }

    public function testOlderFilesDoNotTouchNewerData(): void
    {
        $instance = Instance::create();
        $instance->app->options()->set('version', '99.0.0');
        $instance->app->options()->set('schema', 'neuer');
        $this->expectException(UserError::class);
        $this->expectExceptionMessage('aus Version 99.0.0');
        $instance->reopen()->migration()->run();
    }

    public function testHalfUploadedFilesStopTheMigration(): void
    {
        $app = self::installed();
        $app->options()->set('schema', 'alt');
        \file_put_contents($app->paths->root . '/index.php', '<?php // halb');
        $this->expectException(UserError::class);
        $this->expectExceptionMessage('index.php');
        (new App($app->paths))->migration()->run();
    }
}
