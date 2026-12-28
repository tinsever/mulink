<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\Accounts\Totp;
use MuLink\Standalone\App;
use MuLink\Standalone\Maintenance\Backups;
use MuLink\Standalone\Setup\Installer;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Storage\Backup;
use MuLink\Storage\BackupFile;
use MuLink\Support\UserError;
use PHPUnit\Framework\TestCase;

final class BackupTest extends TestCase
{
    private static function restore(App $app, string $content, string $password): void
    {
        $app->node()->backup()->restore(Backup::read($content, $password));
    }

    public function testMoveToAnotherServer(): void
    {
        $old = Instance::create();
        $app = $old->app;
        $accounts = $app->accounts();
        $player = $accounts->create('Spieler', 'spieler@navaria.example', Instance::PASSWORD);
        $secret = Totp::newSecret();
        $codes = $accounts->enableSecondFactor($player, $secret, Totp::code($secret, \intdiv($old->clock->now(), 30)));
        $accounts->setGameMasterOf($player, [$old->state->id]);
        $figure = $app->node()->entities()->create($old->state, 'person', 'Mira Salm', null, [], true, $player->id);
        $app->options()->set('registration', 'open');
        $app->mailer()->save(['transport' => 'smtp', 'from' => 'amt@navaria.example', 'host' => 'mail.example', 'port' => 587, 'encryption' => 'tls', 'user' => 'amt', 'password' => 'mail-geheim']);
        $name = $app->backups()->create('hand');
        $content = (string)\file_get_contents($app->backups()->path($name));
        foreach (['Mira Salm', 'spieler@navaria.example', 'mail-geheim', $secret] as $private) {
            self::assertStringNotContainsString($private, $content);
        }

        $paths = Instance::paths();
        $new = (new Installer($paths))->prepare('https://neu.example/staat', Instance::database());
        self::restore($new, $content, $app->config->text('backup_password'));
        $new = new App($paths, null, null, $old->clock);
        self::assertSame($old->state->id, $new->node()->states()->default()?->id);
        $again = $new->accounts()->authenticate('Spieler', Instance::PASSWORD, '192.0.2.1');
        self::assertSame([$player->id, [$old->state->id]], [$again->id, $again->gameMasterOf]);
        self::assertSame([$player->id], $new->node()->entities()->accountsOf($figure->id));
        $old->clock->advance(60);
        self::assertTrue($new->accounts()->checkSecondFactor($again, Totp::code($secret, \intdiv($old->clock->now(), 30))), 'Der zweite Faktor zieht mit um.');
        self::assertTrue($new->accounts()->checkSecondFactor($again, $codes[0]));
        self::assertSame('open', $new->options()->get('registration'));
        self::assertSame('mail-geheim', $new->mailer()->settings()['password']);
        self::assertFalse($new->migration()->isNeeded());
        self::assertSame(['Leitung'], \array_map(static fn (string $id): string => $new->accounts()->get($id)->name, $new->accounts()->operators()));
    }

    /** Datei vom 28. Dezember 2026, noch am Stück verschlüsselt. */
    public function testFileOfAnEarlierVersion(): void
    {
        $paths = Instance::paths();
        $new = (new Installer($paths))->prepare('https://neu.example/staat', Instance::database());
        $new->node()->backup()->restore(BackupFile::open(\dirname(__DIR__, 2) . '/lib/tests/Support/sicherung-1.mu', 'kennwort-von-damals'));
        $new = new App($paths);
        self::assertTrue($new->accounts()->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1')->isOperator);
        $player = $new->accounts()->authenticate('spieler@navaria.example', Instance::PASSWORD, '192.0.2.1');
        self::assertSame([$new->node()->states()->default()->id], $player->gameMasterOf);
        self::assertSame('mail-geheim', $new->mailer()->settings()['password']);
        self::assertSame('open', $new->options()->get('registration'));
        self::assertSame(1, (int)$new->node()->db->value("SELECT COUNT(*) FROM {entity} WHERE name = 'Mira Größler'"));
    }

    public function testLeftoversOfAnInterruptedRunDisappear(): void
    {
        $app = Instance::create()->app;
        $folder = \dirname($app->backups()->path($app->backups()->create('hand')));
        \file_put_contents($folder . '/alt.mu.teil', 'x');
        \touch($folder . '/alt.mu.teil', \time() - 10000);
        \file_put_contents($folder . '/laeuft.mu.teil', 'x');
        $app->backups()->create('hand');
        self::assertSame(['laeuft.mu.teil'], \array_map('basename', \glob($folder . '/*.teil') ?: []), 'Ein anderer Lauf schreibt vielleicht noch.');
        self::assertCount(2, $app->backups()->list());
    }

    public function testWrongPassword(): void
    {
        $app = Instance::create()->app;
        $content = (string)\file_get_contents($app->backups()->path($app->backups()->create('hand')));
        $this->expectException(UserError::class);
        Backup::read($content, 'ganz-anderes-kennwort');
    }

    public function testAccountsFromAForum(): void
    {
        $instance = Instance::create();
        $accounts = $instance->app->accounts();
        $operator = $accounts->operators()[0];
        $accounts->restore([
            ['id' => 17, 'name' => 'Leitung', 'email' => 'jemand@forum.example', 'operator' => true],
            ['id' => '18', 'name' => 'Hafen<b>meister', 'email' => 'hafen@forum.example'],
            ['id' => '19', 'name' => 'Zweite', 'email' => 'hafen@forum.example', 'password' => 'kein-hash'],
            ['name' => 'ohne Kennung'], 'unsinn',
        ]);
        self::assertSame([$operator], $accounts->operators(), 'Ohne Kennwort wird aus der Sicherung niemand Betreiber.');
        self::assertSame('Leitung', $accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1')->name);
        self::assertSame(4, $accounts->count());
        $moved = $accounts->get('17');
        self::assertNotSame('Leitung', $moved->name);
        self::assertFalse($moved->isOperator);
        self::assertFalse($moved->hasPassword);
        self::assertStringNotContainsString('<', $accounts->get('18')->name);
        self::assertNull($accounts->get('19')->email);
        $this->expectException(UserError::class);
        $accounts->authenticate('Zweite', 'kein-hash', '192.0.2.1');
    }

    public function testAutomaticBackupsAreLimited(): void
    {
        $instance = Instance::create();
        $app = $instance->app;
        $app->options()->set('backup_keep', 3);
        $app->backups()->runIfDue();
        self::assertSame([], $app->backups()->list(), 'Am ersten Tag ist noch nichts fällig.');
        $kept = $app->backups()->create('hand');
        for ($day = 0; $day < 5; $day++) {
            $instance->clock->advance(86400);
            $app->backups()->runIfDue();
            $app->backups()->runIfDue();
        }
        $reasons = \array_count_values(\array_column($app->backups()->list(), 'reason'));
        self::assertSame(['automatisch' => 3, 'hand' => 1], [...['automatisch' => 0, 'hand' => 0], ...$reasons]);
        self::assertFileExists($app->backups()->path($kept));
        $app->options()->set('backup_interval', 'off');
        $instance->clock->advance(864000);
        $app->backups()->runIfDue();
        self::assertCount(4, $app->backups()->list());
    }

    public function testSizeLimitsAreReadable(): void
    {
        $old = (string)\ini_get('memory_limit');
        try {
            foreach (['1536M' => '1.536 MB', '2G' => '2.048 MB', (string)(300 * 1048576 + 524288) => '300,5 MB', '-1' => '1.024 MB'] as $value => $text) {
                \ini_set('memory_limit', (string)$value);
                self::assertSame($text, Backups::limit('memory_limit'), (string)$value);
            }
        } finally {
            \ini_set('memory_limit', $old);
        }
    }

    public function testNamesOfBackupsCannotLeaveTheFolder(): void
    {
        $app = Instance::create()->app;
        foreach (['../config.php', '../../x.mu', 'a/b.mu', '.htaccess', ''] as $name) {
            try {
                $app->backups()->path($name);
                self::fail($name);
            } catch (UserError $e) {
                self::assertSame(404, $e->status);
            }
        }
    }

    public function testBackgroundRunBacksUpAndNeverRunsTwice(): void
    {
        $instance = Instance::create();
        $app = $instance->app;
        $instance->clock->advance(90000);
        $app->accounts()->create('Vergessen', 'x@navaria.example', Instance::PASSWORD, false, 'unconfirmed');
        $instance->clock->advance(4 * 86400);
        self::assertNotNull($app->backgroundRun()->run('cli', 5));
        self::assertCount(1, $app->backups()->list());
        self::assertNull($app->accounts()->byLogin('Vergessen'), 'Nie bestätigte Konten verfallen.');
        $run = $app->options()->get('run');
        self::assertSame(['cli', ''], [$run['source'], $run['error']]);
        $lock = \fopen($app->paths->data('lauf.lock'), 'c');
        self::assertNotFalse($lock);
        self::assertTrue(\flock($lock, \LOCK_EX | \LOCK_NB));
        self::assertNull($app->backgroundRun()->run('http', 5));
        \fclose($lock);
    }
}
