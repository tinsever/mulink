<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\App;
use MuLink\Standalone\Paths;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Standalone\Tests\Support\Server;
use MuLink\Standalone\Tests\Support\Visitor;
use MuLink\Version;
use PHPUnit\Framework\TestCase;

/** Bedient die laufende Anwendung über HTTP. */
final class ServerTest extends TestCase
{
    private static function start(Paths $paths): Server
    {
        return new Server($paths->root, $paths->data);
    }

    /** @param array<string, mixed> $config @return array{Instance, Visitor} */
    private static function instance(array $config = []): array
    {
        $paths = Instance::paths();
        $server = self::start($paths);
        $instance = Instance::create($config + ['allow_insecure' => true], $server->url, $paths);

        return [$instance, new Visitor($server->url, $server)];
    }

    public function testSetupInTheBrowser(): void
    {
        $paths = Instance::paths();
        $server = self::start($paths);
        $owner = new Visitor($server->url);
        self::assertStringContainsString('µLink einrichten', $owner->get('/'));
        self::assertStringContainsString("frame-ancestors 'none'", $owner->headers['content-security-policy']);
        self::assertStringContainsString('gerade eingerichtet', $owner->get('/index.php?x=mulink'));
        $owner->get('/');
        // Wer zuerst kommt, dem gehört die Instanz noch lange nicht: Den Code sieht nur, wer Zugang zum Webspace hat.
        $stranger = new Visitor($server->url);
        $stranger->get('/');
        $code = Instance::setupCode($paths);
        self::assertStringNotContainsString($code, $stranger->html);
        foreach (['', 'ab3d-ef5h-jk7m', '*'] as $wrong) {
            $stranger->submit('Beginnen', ['way' => 'neu', 'code' => $wrong]);
            self::assertSame(422, $stranger->status);
            self::assertStringContainsString('Der Einrichtungscode stimmt nicht', $stranger->text());
        }
        $owner->submit('Beginnen', ['way' => 'neu', 'code' => " einrichtungscode-{$code}.txt "]);
        self::assertStringContainsString('Wo sollen die Daten liegen?', $owner->text());

        self::assertStringContainsString('In einem anderen Browser', $stranger->get('/'));
        $stranger->post('/index.php?r=datenbank', ['driver' => 'sqlite']);
        self::assertStringContainsString('In einem anderen Browser', $stranger->get('/'));
        self::assertFileDoesNotExist($paths->data('config.php'));
        self::assertSame($code, Instance::setupCode($paths));

        $owner->submit('Prüfen und weiter', ['driver' => 'sqlite']);
        self::assertStringContainsString('Dein Konto als Betreiber', $owner->text());
        $owner->submit('Weiter', ['name' => 'Leitung', 'password' => Instance::PASSWORD, 'repeat' => 'anders']);
        self::assertSame(422, $owner->status);
        self::assertStringContainsString('Die beiden Kennwörter sind verschieden.', $owner->text());
        self::assertStringNotContainsString(Instance::PASSWORD, $owner->html);
        $owner->submit('Weiter', ['name' => 'Leitung', 'password' => Instance::PASSWORD, 'repeat' => Instance::PASSWORD]);
        self::assertStringContainsString('Schaltet auch ein:', $owner->text(), 'Bei der Börse steht, was sie mitbringt.');
        $owner->submit('Staat gründen', ['name' => 'Republik Navaria', 'handle' => 'navaria', 'description' => 'Ein Inselstaat.', 'color' => '#1d5c63', 'modules' => ['flughafen']]);
        self::assertStringContainsString('Zwei Dinge für deinen Tresor', $owner->text());
        $owner->submit('Einrichtung abschließen', ['sure' => '1']);
        self::assertStringContainsString('lade zuerst die Wiederherstellungsdatei herunter', $owner->text());
        $before = $owner->html;
        $file = \json_decode($owner->get('/index.php?r=wiederherstellungsdatei'), true);
        self::assertIsArray($file);
        self::assertStringContainsString('attachment', $owner->headers['content-disposition']);
        $owner->html = $before;
        $owner->submit('Einrichtung abschließen', ['sure' => '1']);
        self::assertStringEndsWith('verwaltung/server/start', $owner->url);
        self::assertStringContainsString('Verwaltung aufbauen', $owner->text(), 'Der neue Staat hat noch keine Behörden.');
        self::assertSame(200, $owner->status);
        self::assertStringContainsString('Republik Navaria', $owner->text());

        self::assertFileDoesNotExist($paths->data('einrichtung.php'));
        self::assertSame([], \glob($paths->data('einrichtungscode-*')));
        self::assertStringNotContainsString('einrichten', $stranger->get('/index.php?r=start'));
        self::assertSame(404, $stranger->status, 'Nach dem Abschluss ist die Einrichtung gesperrt.');
        $document = \json_decode($stranger->get('/.well-known/mulink.json'), true);
        self::assertSame((new App($paths))->node()->states()->default()?->id, $document['states'][0]['id']);
    }

    public function testRestoreInsteadOfNewState(): void
    {
        $old = Instance::create();
        $old->app->accounts()->create('Spieler', '', Instance::PASSWORD);
        $backup = $old->app->backups();
        $content = (string)\file_get_contents($backup->path($backup->create('hand')));
        $paths = Instance::paths();
        $server = self::start($paths);
        $visitor = new Visitor($server->url);
        $visitor->get('/');
        $visitor->submit('Beginnen', ['way' => 'sicherung', 'code' => Instance::setupCode($paths)]);
        $visitor->submit('Prüfen und weiter', ['driver' => 'sqlite']);
        $visitor->submit('Einspielen', ['password' => 'falsches-kennwort'], ['file' => ['staat.mu', $content]]);
        self::assertSame(422, $visitor->status);
        $visitor->submit('Einspielen', ['password' => $old->app->config->text('backup_password')], ['file' => ['staat.mu', $content]]);
        self::assertStringContainsString('Kennwort der neuen Sicherungen', $visitor->text());
        $visitor->submit('Einrichtung abschließen', ['sure' => '1']);
        self::assertStringContainsString('/anmelden', $visitor->url);
        $visitor->submit('Anmelden', ['login' => 'Leitung', 'password' => Instance::PASSWORD]);
        self::assertStringEndsWith('verwaltung/server/start', $visitor->url);
        self::assertSame($old->state->id, (new App($paths))->node()->states()->default()?->id);
    }

    public function testRestoreFromAForumAsksForAnOperator(): void
    {
        $old = Instance::create();
        $node = $old->app->node();
        $node->backup()->setHost(static fn (): array => ['host' => 'woltlab', 'accounts' => [['id' => '7', 'name' => 'Forumsmitglied', 'email' => 'mitglied@forum.example']]], static function (): void {
        });
        $paths = Instance::paths();
        $paths->prepareData('sicherungen');
        \file_put_contents($paths->data('sicherungen/forum.mu'), $node->backup()->export('kennwort-der-sicherung'));
        $server = self::start($paths);
        $visitor = new Visitor($server->url);
        $visitor->get('/');
        $visitor->submit('Beginnen', ['way' => 'sicherung', 'code' => Instance::setupCode($paths)]);
        $visitor->submit('Prüfen und weiter', ['driver' => 'sqlite']);
        $visitor->submit('Einspielen', ['stored' => 'forum.mu', 'password' => 'kennwort-der-sicherung']);
        self::assertStringContainsString('Dein Konto als Betreiber', $visitor->text());
        $visitor->submit('Weiter', ['name' => 'Leitung', 'password' => Instance::PASSWORD, 'repeat' => Instance::PASSWORD]);
        $visitor->submit('Einrichtung abschließen', ['sure' => '1']);
        self::assertStringEndsWith('verwaltung/server/start', $visitor->url);
        $accounts = (new App($paths))->accounts();
        self::assertSame(2, $accounts->count());
        self::assertFalse($accounts->get('7')->hasPassword);
    }

    public function testCookiesAndHeaders(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/anmelden');
        self::assertStringContainsString('HttpOnly', $visitor->cookieHeaders[0]);
        self::assertStringContainsString('SameSite=Lax', $visitor->cookieHeaders[0]);
        $before = $visitor->cookies['mulink'];
        $policy = $visitor->headers['content-security-policy'];
        self::assertStringNotContainsString('unsafe-inline', (string)\preg_replace('/style-src[^;]*/', '', $policy));
        self::assertStringContainsString("frame-ancestors 'none'", $policy);
        self::assertMatchesRegularExpression("/form-action 'self' https:/", $policy, 'Die Freigabe leitet nach einem POST zu fremden Diensten weiter.');
        self::assertSame('nosniff', $visitor->headers['x-content-type-options']);
        self::assertArrayNotHasKey('strict-transport-security', $visitor->headers);
        self::assertStringContainsString('no-store', $visitor->headers['cache-control']);

        $visitor->submit('Anmelden', ['login' => 'Leitung', 'password' => Instance::PASSWORD], [], false);
        self::assertSame(303, $visitor->status);
        self::assertNotSame($before, $visitor->cookies['mulink']);
        $visitor->get('/verwaltung/konten');
        self::assertSame(200, $visitor->status);
        self::assertStringContainsString('Leitung', $visitor->text());

        $old = new Visitor($instance->app->config->url());
        $old->cookies['mulink'] = $before;
        $old->get('/verwaltung/konten');
        self::assertStringContainsString('/anmelden', $old->url);
    }

    public function testForgedFormIsRefused(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->login('Leitung');
        $visitor->post('/verwaltung/konten/neu', ['name' => 'Eindringling', 'operator' => '1', '_schluessel' => 'geraten']);
        self::assertSame(1, $instance->app->accounts()->count());
    }

    public function testPlayersStayOutOfTheAdministration(): void
    {
        [$instance, $visitor] = self::instance();
        $instance->app->accounts()->create('Spieler', '', Instance::PASSWORD);
        $visitor->login('Spieler');
        foreach (['/verwaltung/konten', '/verwaltung/server', '/verwaltung/server/sicherungen', '/verwaltung/server/aktualisierung', '/verwaltung/server/selbsttest', '/verwaltung/server/start', '/verwaltung/sicherung'] as $path) {
            $visitor->get($path);
            self::assertContains($visitor->status, [403, 404], $path);
        }
        $guest = new Visitor($instance->app->config->url());
        $guest->get('/verwaltung/server/mail');
        self::assertStringContainsString('/anmelden?zurueck=verwaltung', $guest->url);
    }

    public function testPagesWithoutRewriting(): void
    {
        [$instance, $visitor] = self::instance(['rewrite' => false]);
        $base = $instance->app->config->url();
        $visitor->get('/index.php?r=anmelden');
        $visitor->submit('Anmelden', ['login' => 'Leitung', 'password' => Instance::PASSWORD]);
        self::assertSame($base . '/', $visitor->url);
        $links = [];
        foreach ($visitor->dom()->query('//a[@href]') as $a) {
            $links[] = $a->getAttribute('href');
        }
        $own = \array_filter($links, static fn (string $l): bool => \str_starts_with($l, $base . '/'));
        self::assertGreaterThan(5, \count($own));
        foreach (\array_unique($own) as $link) {
            self::assertMatchesRegularExpression('#^' . \preg_quote($base, '#') . '/(index\.php\?[rx]=.+|\#.*)?$#', $link);
            $visitor->get($link);
            self::assertSame(200, $visitor->status, $link);
        }
    }

    public function testInternalFilesAreNotServed(): void
    {
        [$instance, $visitor] = self::instance();
        foreach (['/daten/config.php', '/lib/src/Version.php', '/src/App.php', '/bin/console', '/.htaccess', '/composer.json'] as $path) {
            $visitor->get($path);
            self::assertSame(404, $visitor->status, $path);
        }
        $visitor->get('/gibt-es-nicht');
        self::assertSame(404, $visitor->status);
        self::assertStringContainsString('Nicht gefunden', $visitor->text());
        $visitor->get('/index.php?x=pruefung&t=geraten');
        self::assertSame(404, $visitor->status);
        $answer = \json_decode($visitor->get((string)\substr($instance->app->pingUrl(), \strlen($instance->app->config->url()))), true);
        self::assertSame(Version::NUMBER, $answer['version']);
    }

    public function testMaintenanceKeepsEndpointsOpen(): void
    {
        [$instance, $visitor] = self::instance();
        $instance->app->options()->set('maintenance', true);
        $visitor->get('/');
        self::assertSame(503, $visitor->status);
        $visitor->get('/.well-known/mulink.json');
        self::assertSame(200, $visitor->status);
        $visitor->login('Leitung');
        self::assertSame(200, $visitor->status, 'Betreiber arbeiten weiter.');

        $instance->app->options()->set('schema', 'alt');
        $visitor->get('/.well-known/mulink.json');
        self::assertSame(503, $visitor->status, 'Während der Datenmigration ruhen auch die Endpunkte.');
        $visitor->get('/');
        self::assertSame(200, $visitor->status, 'Der erste Seitenaufruf bringt die Daten auf den neuen Stand.');
        $visitor->get('/.well-known/mulink.json');
        self::assertSame(200, $visitor->status);
    }

    public function testCronNeedsItsKey(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/cron.php?key=falsch');
        self::assertSame(403, $visitor->status);
        self::assertSame(0, $instance->app->options()->get('cron_seen'));
        $visitor->get('/cron.php?key=' . $instance->app->config->text('cron_key'));
        self::assertSame(200, $visitor->status, $visitor->html);
        self::assertGreaterThan(0, (int)$instance->reopen()->options()->get('cron_seen'));
    }

    public function testRegistrationWithApproval(): void
    {
        [$instance, $visitor] = self::instance();
        self::assertStringContainsString('nur auf Einladung', $visitor->get('/registrieren'));
        $instance->app->options()->set('registration', 'open');
        $visitor->get('/registrieren');
        $visitor->submit('Konto anlegen', ['name' => 'Neuling', 'password' => Instance::PASSWORD, 'repeat' => Instance::PASSWORD]);
        self::assertStringContainsString('prüfen dein Konto', $visitor->text());
        $visitor->login('Neuling');
        self::assertStringContainsString('wartet noch auf die Freigabe', $visitor->text());
        $operator = new Visitor($instance->app->config->url());
        $operator->login('Leitung');
        $account = $instance->app->accounts()->byLogin('Neuling');
        self::assertNotNull($account);
        $operator->get('/verwaltung/konten/' . $account->id);
        $operator->submit('Freigeben');
        self::assertStringNotContainsString('wartet noch', $visitor->login('Neuling'));
    }

    public function testInvitationWorksOnce(): void
    {
        [$instance, $operator] = self::instance();
        $operator->login('Leitung');
        $operator->get('/verwaltung/konten/einladungen');
        $operator->submit('Einladung erstellen', ['label' => 'Für die Gilde']);
        self::assertSame(1, \preg_match('#' . \preg_quote($instance->app->config->url(), '#') . '/einladung/[A-Za-z0-9_-]+#', $operator->html, $m), $operator->text());
        $link = $m[0];
        $visitor = new Visitor($instance->app->config->url());
        $visitor->get($link);
        $visitor->submit('Konto anlegen', ['name' => 'Gast', 'password' => 'kurz', 'repeat' => 'kurz']);
        self::assertStringContainsString('mindestens 10 Zeichen', $visitor->text());
        $visitor->submit('Konto anlegen', ['name' => 'Mitspieler', 'password' => Instance::PASSWORD, 'repeat' => Instance::PASSWORD]);
        self::assertNotNull($instance->app->accounts()->byLogin('Mitspieler'));
        $second = new Visitor($instance->app->config->url());
        $second->get($link);
        self::assertSame(404, $second->status);
    }

    public function testEmergencyAccessNeedsAFile(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/notzugang');
        self::assertSame(404, $visitor->status);
        $file = $instance->app->paths->data('notzugang.txt');
        \file_put_contents($file, "kurz\n");
        $visitor->get('/notzugang');
        self::assertSame(404, $visitor->status);
        \file_put_contents($file, "mein-eigener-code-4711\n");
        $visitor->get('/notzugang');
        $visitor->submit('Kennwort setzen', ['code' => 'geraten-geraten', 'password' => 'Neuer-Hafen-2027', 'repeat' => 'Neuer-Hafen-2027']);
        self::assertStringContainsString('stimmt nicht mit der Datei überein', $visitor->text());
        $visitor->submit('Kennwort setzen', ['code' => 'mein-eigener-code-4711', 'password' => 'Neuer-Hafen-2027', 'repeat' => 'Neuer-Hafen-2027']);
        self::assertFileDoesNotExist($file);
        $visitor->login('Leitung', 'Neuer-Hafen-2027');
        self::assertStringNotContainsString('/anmelden', $visitor->url);
    }

    public function testErrorPageShowsOnlyANumber(): void
    {
        [$instance, $visitor] = self::instance();
        $database = $instance->app->config->database();
        $instance->app->config->save(['database' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'name' => 'staat', 'user' => 'nutzer', 'password' => 'streng-geheim', 'prefix' => 'mulink_']]);
        $visitor->get('/');
        self::assertSame(503, $visitor->status);
        self::assertStringContainsString('Die Datenbank antwortet nicht', $visitor->text());
        self::assertStringNotContainsString('streng-geheim', $visitor->html . \file_get_contents($instance->app->paths->data('protokoll.php')));
        self::assertDoesNotMatchRegularExpression('/PDO|SQLSTATE|\.php/', $visitor->text());
        $instance->app->config->save(['database' => $database]);
    }
}
