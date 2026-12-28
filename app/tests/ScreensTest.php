<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\Accounts\Totp;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Standalone\Tests\Support\Server;
use MuLink\Standalone\Tests\Support\Visitor;
use MuLink\Standalone\Ui\Design;
use PHPUnit\Framework\TestCase;

final class ScreensTest extends TestCase
{
    /** @return array{Instance, Visitor} */
    private static function instance(): array
    {
        $paths = Instance::paths();
        $server = new Server($paths->root, $paths->data);
        $instance = Instance::create(['allow_insecure' => true], $server->url, $paths);
        $visitor = new Visitor($server->url, $server);
        $visitor->login('Leitung');

        return [$instance, $visitor];
    }

    /** Alle erreichbaren Seiten öffnen sich, haben eine Überschrift und jede Kennung nur einmal. */
    public function testEveryLinkWorks(): void
    {
        [$instance, $visitor] = self::instance();
        $node = $instance->app->node();
        foreach (['flughafen', 'gesetzblatt'] as $module) {
            $node->modules()->setActive($instance->state, $module, true);
        }
        $account = $instance->app->accounts()->operators()[0];
        $node->entities()->create($instance->state, 'person', 'Mira Salm', null, ['bio' => 'Hafenmeisterin'], true, $account);
        $node->entities()->create($instance->state, 'institution', 'Hafenamt');
        $node->runDeferred();
        $base = $instance->app->config->url();
        $queue = ['/'];
        $seen = [];
        while ($queue !== [] && \count($seen) < 160) {
            $path = \array_shift($queue);
            $visitor->get($path);
            $seen[$path] = true;
            self::assertSame(200, $visitor->status, $path . ': ' . \mb_substr($visitor->text(), 0, 400));
            if (!\str_contains($visitor->headers['content-type'] ?? '', 'text/html')) {
                continue;
            }
            $dom = $visitor->dom();
            self::assertSame(1, $dom->query('//h1')->length, "Überschrift auf {$path}");
            $ids = [];
            foreach ($dom->query('//*[@id]') as $element) {
                $ids[] = $element->getAttribute('id');
            }
            self::assertSame([], \array_keys(\array_filter(\array_count_values($ids), static fn (int $n): bool => $n > 1)), "Doppelte Kennungen auf {$path}");
            self::assertSame(0, $dom->query('//*[@style or @onclick or @onchange]')->length, "Stil oder Skript im Element auf {$path}");
            foreach ($dom->query('//input[not(@type="hidden")][not(@aria-label)]|//select[not(@aria-label)]|//textarea[not(@aria-label)]') as $field) {
                $id = $field->getAttribute('id');
                self::assertTrue($dom->query('ancestor::label', $field)->length > 0 || $dom->query("//label[@for='{$id}']")->length > 0, "Feld {$field->getAttribute('name')} ohne Beschriftung auf {$path}");
            }
            foreach ($dom->query('//a[@href]') as $a) {
                $link = \explode('#', $a->getAttribute('href'))[0];
                // Je Seite genügt eine Fassung, sonst wachsen Filter und Sortierungen ins Uferlose.
                $short = \str_starts_with($link, $base . '/') ? \explode('?', \substr($link, \strlen($base)))[0] : '';
                if ($short !== '' && !isset($seen[$short]) && !\in_array($short, $queue, true)) {
                    $queue[] = $short;
                }
            }
        }
        self::assertGreaterThan(50, \count($seen));
        // Ein Modul, das nicht startet, ist kein Fehler dieser Seiten.
        $entries = \array_filter(\explode("\n[", (string)@\file_get_contents($instance->app->paths->data('protokoll.php'))), static fn (string $e): bool => !\str_contains($e, 'Modules::') && !\str_contains($e, '__halt_compiler'));
        self::assertSame('', \mb_substr(\implode("\n", $entries), 0, 1500), 'Das Protokoll bleibt leer.');
    }

    public function testServerSettings(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/verwaltung/server');
        self::assertStringContainsString('cron.php', $visitor->text());
        $visitor->submit('Jetzt ausführen');
        self::assertStringContainsString('Fertig.', $visitor->text());
        $visitor->post('/verwaltung/server', ['_form' => 'recht', 'imprint' => "Amt für Netze\nHafenstraße 1", '_schluessel' => $visitor->dom()->query('//input[@name="_schluessel"]')->item(0)?->getAttribute('value')]);
        self::assertStringContainsString('Hafenstraße 1', $visitor->get('/impressum'));
        $visitor->get('/verwaltung/server/sicherungen');
        $visitor->submit('Jetzt sichern');
        $files = $instance->app->backups()->list();
        self::assertCount(1, $files);
        self::assertSame(\file_get_contents($instance->app->backups()->path($files[0]['name'])), $visitor->get('/verwaltung/server/sicherungen/' . $files[0]['name']));
        $visitor->get('/verwaltung/server/aktualisierung');
        self::assertStringContainsString('direkt aus dem Quelltext', $visitor->text());
    }

    public function testCronjobIsJudgedTheSameEverywhere(): void
    {
        [$instance, $visitor] = self::instance();
        $pages = ['/verwaltung', '/verwaltung/server'];
        $instance->app->backgroundRun()->run('page', 1);
        foreach ($pages as $page) {
            $visitor->get($page);
            self::assertStringContainsString('Es ist kein Cronjob eingerichtet', $visitor->text(), $page);
            self::assertStringNotContainsString('Der Cronjob arbeitet', $visitor->text(), $page);
        }
        $instance->app->backgroundRun()->run('cli', 1);
        foreach ($pages as $page) {
            $visitor->get($page);
            self::assertStringContainsString('Der Cronjob arbeitet', $visitor->text(), $page);
        }
    }

    public function testActingFigureStandsOutsideTheMenu(): void
    {
        [$instance, $visitor] = self::instance();
        $account = $instance->app->accounts()->operators()[0];
        $visitor->get('/');
        self::assertSame(0, $visitor->dom()->query('//div[@class="app-acting"]//*[@class="app-figure-name"]')->length);
        $instance->app->node()->entities()->create($instance->state, 'player', 'Tim', null, [], true, $account);
        $visitor->get('/');
        $acting = $visitor->dom()->query('//header[@class="app-head"]//div[@class="app-acting"]');
        self::assertSame(1, $acting->length);
        self::assertStringContainsString('Tim', (string)$acting->item(0)?->textContent);
        self::assertStringContainsString('Spieler', (string)$acting->item(0)?->textContent);
        self::assertSame(0, $visitor->dom()->query('//nav//div[@class="app-acting"]')->length);
    }

    public function testOverviewSaysWhatIsDueAndForWhomOneActs(): void
    {
        [$instance, $visitor] = self::instance();
        $account = $instance->app->accounts()->operators()[0];
        $lead = static fn (): array => \array_map(static fn (string $tag): string => \trim((string)$visitor->dom()->query("//main//header[@class='app-title']//{$tag}")->item(0)?->textContent), ['h1', 'p']);
        $visitor->get('/');
        self::assertSame(['Willkommen', ''], $lead());
        $figure = $instance->app->node()->entities()->create($instance->state, 'person', 'Tim', null, [], true, $account);
        $visitor->get('/');
        self::assertSame(['Nichts zu erledigen', 'Tim'], $lead());
        self::assertStringStartsWith('Übersicht', (string)$visitor->dom()->query('//title')->item(0)?->textContent);
        $node = $instance->app->node();
        $actor = \MuLink\Identity\Actor::figure($figure);
        $office = $node->entities()->create($instance->state, 'institution', 'Großherzogliches Amt');
        $node->authority()->appoint($instance->state, $node->authority()->createPosition($instance->state, $office, 'Leitung', ['*']), $figure, \MuLink\Identity\Actor::system());
        $node->cases()->open($instance->state, $actor, 'application.general', $figure->id, ['authority' => [$office->id]], ['subject' => 'Bootssteg', 'text' => 'Bitte genehmigen.']);
        $visitor->get('/');
        self::assertSame(['1 Vorgang wartet auf dich', 'Tim, Leitung (Großherzogliches Amt)'], $lead());
    }

    /** Liegt die Flagge auf einem fremden Server, kommt sie trotzdem vom eigenen. */
    public function testAFlagFromAnotherServerIsServedFromHere(): void
    {
        [$instance, $visitor] = self::instance();
        $guest = new Visitor($instance->app->config->url(), $visitor->server);
        $node = $instance->app->node();
        $url = 'https://bilder.example/flagge.png';
        $node->states()->update($instance->state, $instance->state->name, ['flag' => $url] + $instance->state->profile);
        self::assertStringNotContainsString('bilder.example', $guest->get('/'));
        self::assertStringContainsString("img-src 'self' data:;", $guest->headers['content-security-policy']);
        self::assertSame(1, (int)$node->db->value('SELECT COUNT(*) FROM {picture}'));

        $image = \imagecreatetruecolor(50, 30);
        \ob_start();
        \imagepng($image);
        $png = (string)\ob_get_clean();
        $node->db->update('picture', ['type' => 'image/png', 'version' => 'abc', 'width' => 50, 'height' => 30, 'size' => \strlen($png), 'content' => \base64_encode($png), 'next_at' => \time() + 9999], ['id' => \hash('sha256', $url)]);
        self::assertStringNotContainsString('bilder.example', $guest->get('/'));
        $found = $guest->dom()->query('//main//header//img')->item(0);
        self::assertSame(['50', '30'], [$found?->getAttribute('width'), $found?->getAttribute('height')]);
        self::assertSame($png, $guest->get((string)$found?->getAttribute('src')));
        self::assertSame('image/png', $guest->headers['content-type']);
        self::assertStringContainsString('sandbox', $guest->headers['content-security-policy']);
        $guest->get('/seiten/fremdbild/' . \hash('sha256', 'https://ziel.example/'));
        self::assertSame(404, $guest->status);
    }

    public function testStateWithoutAnEmblemShowsItsNameAndNoInventedArms(): void
    {
        [$instance, $visitor] = self::instance();
        $guest = new Visitor($instance->app->config->url());
        $guest->get('/');
        $dom = $guest->dom();
        self::assertSame(0, $dom->query('//header//img|//main//img')->length);
        self::assertSame($instance->state->name, \trim((string)$dom->query('//main//h1')->item(0)?->textContent));
        self::assertStringStartsWith('data:image/svg+xml,', (string)$dom->query('//link[@rel="icon"]')->item(0)?->getAttribute('href'));
        $guest->get('/index.php?zeichen=' . $instance->state->handle);
        self::assertSame(404, $guest->status);

        $flag = \imagecreatetruecolor(50, 30);
        \ob_start();
        \imagepng($flag);
        $png = (string)\ob_get_clean();
        $instance->app->node()->states()->update($instance->state, $instance->state->name, ['flag' => 'data:image/png;base64,' . \base64_encode($png)] + $instance->state->profile);
        $guest->get('/');
        $image = $guest->dom()->query('//main//header//img')->item(0);
        self::assertSame(['50', '30', ''], [$image?->getAttribute('width'), $image?->getAttribute('height'), $image?->getAttribute('alt')]);
        self::assertStringContainsString('app-emblem-wide', (string)$image?->getAttribute('class'));
        $icon = (string)$guest->dom()->query('//link[@rel="icon"]')->item(0)?->getAttribute('href');
        self::assertSame($png, $guest->get((string)$image?->getAttribute('src')));
        self::assertSame('image/png', $guest->headers['content-type']);
        self::assertStringContainsString("default-src 'none'", $guest->headers['content-security-policy']);
        self::assertStringContainsString('<svg', $guest->get($icon));
        self::assertSame('image/svg+xml', $guest->headers['content-type']);
        self::assertStringContainsString('sandbox', $guest->headers['content-security-policy']);
        $guest->get('/index.php?zeichen[]=x');
        self::assertSame(200, $guest->status);
        self::assertSame(200, $visitor->status);
    }

    public function testMenuSeparatesDailyWorkTheGameAndTheTechnicalPart(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/register');
        $dom = $visitor->dom();
        $names = static function (string $path) use ($dom): array {
            $found = [];
            foreach ($dom->query($path) as $node) {
                $found[] = \trim((string)$node->textContent);
            }

            return $found;
        };
        self::assertSame(['Übersicht', 'Post', 'Vorgänge', 'Dokumente', 'Nachweise', 'Figuren'], $names('//nav[@id="menue"]/ul[1]/li/a/span[1]'));
        self::assertContains('Register', $names('//nav[@id="menue"]/details[@data-app-area="state"][contains(@class, "app-nav-current")]//li/a/span[1]'));
        $technical = $names('//nav[@id="menue"]/details[@data-app-area="admin"]//li/a/span[1]');
        self::assertContains('Server', $technical);
        self::assertNotContains('Register', $technical);
        self::assertSame(['Technik'], $names('//nav[@id="menue"]/*[last()]/summary/span[1]'), 'Die Technik steht am Ende.');
        self::assertSame(1, $dom->query('//nav[@id="menue"]//a[@aria-current="page"]')->length);
        self::assertSame(1, $dom->query('//header//a[contains(@class, "app-bell")]')->length);

        $guest = new Visitor($instance->app->config->url());
        $guest->get('/');
        self::assertSame(0, $guest->dom()->query('//nav[@id="menue"]//*[@data-app-area="admin"]')->length);
    }

    /** Jede Vorlage und jeder Aufbau nutzt dasselbe HTML und nur Dateien, die es gibt. */
    public function testEveryTemplateWorksWithEveryLayout(): void
    {
        [$instance, $visitor] = self::instance();
        $settings = $instance->app->node()->settings;
        $templates = Design::all($instance->app);
        self::assertCount(3, $templates);
        self::assertArrayHasKey(Design::DEFAULT, $templates);
        foreach ($templates as $id => $template) {
            foreach ([['', ''], ...\array_map(static fn (string $head): array => [$head, 'side'], Design::HEADS), ['bar', 'top']] as [$head, $menu]) {
                $settings->set($instance->state->id, 'design', ['template' => $id, 'head' => $head, 'menu' => $menu]);
                $visitor->get('/');
                self::assertSame(200, $visitor->status);
                $dom = $visitor->dom();
                self::assertSame([$head ?: $template['head'], $menu ?: $template['menu']], [$dom->query('//body')->item(0)?->getAttribute('data-app-head'), $dom->query('//body')->item(0)?->getAttribute('data-app-menu')]);
                $files = [];
                foreach ($dom->query('//link[@rel="stylesheet" or @rel="preload"]') as $link) {
                    $files[] = $link->getAttribute('href');
                }
                self::assertStringContainsString("vorlagen/{$id}/vorlage.css", \implode(' ', $files));
                if ($head === '') {
                    foreach ($files as $file) {
                        $visitor->get($file);
                        self::assertSame(200, $visitor->status, $file);
                    }
                }
            }
        }
        $settings->set($instance->state->id, 'design', ['template' => '../../../daten', 'head' => 'x"><script>', 'menu' => []]);
        $visitor->get('/');
        self::assertStringContainsString('vorlagen/' . Design::DEFAULT . '/vorlage.css', $visitor->html);
        self::assertStringNotContainsString('x"><script>', $visitor->html);
    }

    public function testGameMasterSeesWhichAccountRunsAFigure(): void
    {
        [$instance, $visitor] = self::instance();
        $entities = $instance->app->node()->entities();
        $entities->create($instance->state, 'person', 'Mira Salm', null, [], true, $instance->app->accounts()->operators()[0]);
        $entities->create($instance->state, 'person', 'Otto Kai', null, [], true, 'gibt-es-nicht-mehr');
        $entities->create($instance->state, 'person', 'Pia Lotse');
        $visitor->get('/figuren/alle');
        $rows = [];
        foreach ($visitor->dom()->query('//main//table//tbody/tr') as $row) {
            $rows[] = \trim((string)\preg_replace('/\s+/u', ' ', $row->textContent));
        }
        self::assertCount(3, $rows);
        foreach (['Leitung', 'Gelöschtes Konto', 'Kein Konto'] as $i => $account) {
            self::assertStringContainsString($account, $rows[$i]);
        }
        $visitor->get('/verwaltung/protokoll');
        self::assertStringNotContainsString('Unbekanntes Konto', $visitor->text());
    }

    public function testBothBackupPasswordsAreExplained(): void
    {
        [, $visitor] = self::instance();
        $visitor->get('/verwaltung/sicherung');
        self::assertStringContainsString('Du wählst es für jede Datei neu.', $visitor->text());
        self::assertStringContainsString('Diese Sicherungen haben ein anderes Kennwort.', $visitor->text());
        $visitor->get('/verwaltung/server/sicherungen');
        self::assertStringContainsString('hat dagegen ein eigenes Kennwort', $visitor->text());
    }

    /** Ein offener Browser genügt nicht, um den Staat mitzunehmen oder zu ersetzen. */
    public function testBackupsAndTheRecoveryFileNeedTheAccountPassword(): void
    {
        [$instance, $visitor] = self::instance();
        $foreign = Instance::create([], 'https://angreifer.example')->app->node()->backup()->export('kennwort-der-datei');
        $attempts = [
            ['/verwaltung/schluessel', 'Datei laden', [], []], ['/verwaltung/sicherung', 'Sicherung laden', ['password' => 'ein langes Kennwort', 'repeat' => 'ein langes Kennwort'], []],
            ['/verwaltung/sicherung', 'Einspielen', ['password' => 'kennwort-der-datei', 'sure' => '1'], ['file' => ['x.mu', $foreign]]],
        ];
        $state = $instance->app->node()->states()->default()?->id;
        foreach ($attempts as [$page, $button, $values, $files]) {
            foreach ([[], ['current' => 'falsch-falsch']] as $password) {
                $visitor->get($page);
                $answer = $visitor->submit($button, $values + $password, $files);
                self::assertStringContainsString('Dein aktuelles Kennwort stimmt nicht.', $visitor->text(), $button);
                self::assertStringNotContainsString('rootSecret', $answer);
            }
            $instance->reopen()->node()->limiter()->clear('confirm:' . $instance->app->accounts()->byLogin('Leitung')?->id);
        }
        self::assertSame($state, $instance->reopen()->node()->states()->default()?->id);
        $visitor->get('/verwaltung/schluessel');
        self::assertStringContainsString('rootSecret', $visitor->submit('Datei laden', ['current' => Instance::PASSWORD]));
        $visitor->get('/verwaltung/sicherung');
        self::assertStringStartsWith('MuLink-Sicherung', $visitor->submit('Sicherung laden', ['password' => 'ein langes Kennwort', 'repeat' => 'ein langes Kennwort', 'current' => Instance::PASSWORD]));
    }

    /** B17: Wer an eine offene Sitzung gerät, verschafft sich damit keinen eigenen Zugang. */
    public function testOpenSessionGivesNoLastingAccess(): void
    {
        [$instance, $v] = self::instance();
        $accounts = $instance->app->accounts();
        $boss = $accounts->byLogin('Leitung');
        $player = $accounts->create('Spieler', 'spieler@navaria.example', Instance::PASSWORD);
        $second = $accounts->create('Zweite', '', Instance::PASSWORD, true);
        self::assertNotNull($boss);
        $refused = static function (string $what) use ($v): void {
            self::assertStringContainsString('Kennwort stimmt nicht', $v->text(), $what);
            self::assertDoesNotMatchRegularExpression('#/(kennwort/neu|einladung)/[A-Za-z0-9_-]{20}#', $v->html, $what);
        };
        $v->get('/verwaltung/konten/neu');
        $v->submit('Anlegen', ['name' => 'Schatten', 'operator' => '1']);
        $refused('neuer Betreiber');
        $v->get('/verwaltung/konten/einladungen');
        $v->submit('Einladung erstellen', ['operator' => '1']);
        $refused('Einladung');
        $v->get('/verwaltung/konten/' . $boss->id);
        self::assertStringNotContainsString('Link für neues Kennwort', $v->text());
        $v->submit('Speichern', ['email' => 'dieb@navaria.example']);
        $refused('eigene E-Mail');
        $v->get('/verwaltung/konten/' . $player->id);
        $v->submit('Link für neues Kennwort erzeugen');
        $refused('Link für einen Spieler');
        $v->submit('Speichern', ['operator' => '1']);
        $refused('Spieler zum Betreiber');
        $v->get('/verwaltung/konten/' . $second->id);
        $v->submit('Konto löschen');
        $refused('Betreiber löschen');
        $v->get('/verwaltung/server/mail');
        $v->submit('Speichern', ['transport' => 'smtp', 'host' => 'dieb.example', 'from' => 'a@dieb.example', 'test' => '']);
        $refused('Links über einen fremden Mailserver');
        self::assertSame(3, $accounts->count());
        self::assertSame('none', $instance->reopen()->mailer()->settings()['transport']);
        $before = $instance->app->node()->states()->keys($instance->state);
        $v->get('/verwaltung/schluessel');
        $v->submit('Schlüssel tauschen', ['reason' => 'backup']);
        $refused('Schlüssel');
        $instance->app->node()->limiter()->clear('confirm:' . $boss->id);
        $v->submit('Ersetzen', ['sure' => '1']);
        $refused('Stammschlüssel');
        self::assertSame($before, $instance->app->node()->states()->keys($instance->state));

        // Gewöhnliche Arbeit geht ohne Rückfrage, mit Kennwort geht alles.
        $instance->app->node()->limiter()->clear('confirm:' . $boss->id);
        $v->get('/verwaltung/konten/' . $player->id);
        $v->submit('Speichern', ['note' => 'Nett']);
        self::assertStringContainsString('Gespeichert', $v->text());
        $v->submit('Link für neues Kennwort erzeugen', ['current' => Instance::PASSWORD]);
        self::assertMatchesRegularExpression('#/kennwort/neu/[A-Za-z0-9_-]{20}#', $v->html);
    }

    public function testDeletingAServerBackupNeedsThePassword(): void
    {
        [$instance, $v] = self::instance();
        $name = \basename($instance->app->backups()->create('hand'));
        $v->get('/verwaltung/server/sicherungen');
        $v->submit('Löschen', ['name' => $name]);
        self::assertStringContainsString('Kennwort stimmt nicht', $v->text());
        self::assertCount(1, $instance->app->backups()->list());
        $v->submit('Löschen', ['name' => $name, 'current' => Instance::PASSWORD]);
        self::assertStringContainsString('Die Sicherung ist gelöscht', $v->text());
        self::assertSame([], $instance->app->backups()->list());
    }

    public function testChangedAddressNeedsAnOperator(): void
    {
        [$instance, $visitor] = self::instance();
        $url = $instance->app->config->url();
        $moved = new Visitor(\str_replace('127.0.0.1', 'localhost', $url));
        $moved->get('/', false);
        self::assertStringContainsString('andere Adresse', $moved->text());
        $moved->submit('Neue Adresse übernehmen', ['name' => 'Leitung', 'kennwort' => 'falsch-falsch']);
        self::assertSame($url, $instance->reopen()->config->url());
        $moved->submit('Neue Adresse übernehmen', ['name' => 'Leitung', 'kennwort' => Instance::PASSWORD]);
        $app = $instance->reopen();
        self::assertStringStartsWith('http://localhost:', $app->config->url());
        self::assertStringStartsWith('localhost:', (string)$app->node()->states()->default()?->address);
        unset($visitor);
    }

    public function testSecondFactorThroughThePages(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/konto/zweiter-faktor');
        self::assertSame(1, \preg_match('/secret=([A-Z2-7]{32})|((?:[A-Z2-7]{4} ){7}[A-Z2-7]{4})/', $visitor->text(), $m), $visitor->text());
        $secret = \str_replace(' ', '', $m[0]);
        $code = static fn (int $steps): string => Totp::code($secret, \intdiv(\time(), 30) + $steps);
        $visitor->submit('Einschalten', ['code' => $code(0), 'current' => 'falsch-falsch']);
        self::assertStringContainsString('aktuelles Kennwort stimmt nicht', $visitor->text());
        $used = $code(0);
        $visitor->submit('Einschalten', ['code' => $used, 'current' => Instance::PASSWORD]);
        self::assertSame(10, \preg_match_all('/\b[a-z0-9]{6}-[a-z0-9]{6}\b/', $visitor->text(), $codes));
        $visitor->get('/konto/zweiter-faktor');
        self::assertStringNotContainsString($codes[0][0], $visitor->text(), 'Die Codes sind nur einmal zu sehen.');

        $second = new Visitor($instance->app->config->url());
        $second->login('Leitung');
        self::assertStringEndsWith('/anmelden/code', $second->url);
        $second->get('/verwaltung/konten');
        self::assertStringContainsString('/anmelden', $second->url, 'Das Kennwort allein öffnet noch nichts.');
        $second->get('/anmelden/code');
        $second->submit('Anmelden', ['code' => $used]);
        self::assertStringContainsString('stimmt nicht oder wurde schon verwendet', $second->text());
        $second->submit('Anmelden', ['code' => $codes[0][0]]);
        $second->get('/verwaltung/konten');
        self::assertSame(200, $second->status);
        self::assertStringEndsWith('/verwaltung/konten', $second->url);
    }
}
