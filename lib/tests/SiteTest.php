<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Modules\Areas;
use MuLink\Node;
use MuLink\Site\Files;
use MuLink\Site\Home;
use MuLink\Site\Target;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use MuLink\Ui\Block;
use MuLink\Ui\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Auftritt eines Staates: Startseite aus Abschnitten, eigene Seiten, Menü, Bilder. */
final class SiteTest extends TestCase
{
    private World $w;

    private Node $node;

    private State $state;

    private Browser $operator;

    private Browser $guest;

    protected function setUp(): void
    {
        $this->w = new World([\dirname(__DIR__, 2) . '/modules']);
        $this->node = $this->w->node('navaria.example');
        $this->state = $this->w->state('', 'Navaria', $this->node);
        World::figure($this->node, $this->state, 'Leitung');
        $this->operator = new Browser($this->node, $this->state, new TestSession('konto-leitung', true, true));
        $this->guest = new Browser($this->node, $this->state, new TestSession(null));
    }

    private static function needGd(): void
    {
        if (!\function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Für Bilder braucht PHP die Erweiterung gd.');
        }
    }

    private static function png(int $width = 40, int $height = 30): string
    {
        self::needGd();
        $image = \imagecreatetruecolor($width, $height);
        \imagefill($image, 0, 0, (int)\imagecolorallocate($image, 30, 60, 170));
        \ob_start();
        \imagepng($image);

        return (string)\ob_get_clean();
    }

    /** @return array{name: string, type: string, content: string} */
    private static function file(string $name, string $content): array
    {
        return ['name' => $name, 'type' => 'application/octet-stream', 'content' => $content];
    }

    /** @return list<string> Titel im Menü */
    private function menu(Browser $browser, string $group = ''): array
    {
        $browser->get('');
        $context = $browser->page->context;
        $menu = \array_values(\array_filter($context->node->ui()->menu($context), static fn (array $g): bool => $group === '' || $g['key'] === $group));

        return \array_merge([], ...\array_map(static fn (array $g): array => \array_column($g['items'], 'title'), $menu));
    }

    /** @return list<string> Schlüssel der sichtbaren Abschnitte */
    private function sections(string $audience): array
    {
        return \array_column(\array_filter($this->node->site()->home->entries($this->state, $audience), static fn (array $e): bool => $e['on']), 'key');
    }

    // Startseite

    public function testOperatorOrdersAndHidesSectionsPerAudience(): void
    {
        self::assertSame(['vorstellung', 'zu-gast', 'aktuelles'], $this->sections('guest'));
        $this->operator->get('verwaltung/startseite');
        self::assertSame(2, \substr_count($this->operator->html, '>Speichern</button>'));
        $this->operator->submit('↑„Aktuelles“ nach oben');
        self::assertStringContainsString('id="guest-aktuelles"', $this->operator->html, 'Die Zeile hat eine Sprungmarke.');
        self::assertSame(['vorstellung', 'aktuelles', 'zu-gast'], $this->sections('guest'));
        $this->operator->get('verwaltung/startseite');
        $this->operator->submit('Speichern', ['on' => ['vorstellung']]);
        self::assertSame(['vorstellung'], $this->sections('guest'));
        self::assertContains('aktuelles', $this->sections('member'), 'Angemeldete haben ihre eigene Ordnung.');
        self::assertStringNotContainsString('Aktuelles', \strip_tags((string)\preg_replace('#<nav.*?</nav>#s', '', $this->guest->get(''))));
        $this->operator->get('verwaltung/startseite');
        $this->operator->submit('Zurück zur Vorgabe');
        self::assertSame(['vorstellung', 'zu-gast', 'aktuelles'], $this->sections('guest'));
    }

    public function testOwnSectionShowsTextPictureAndLinks(): void
    {
        $this->operator->get('verwaltung/startseite/abschnitt', ['fuer' => 'guest']);
        $this->operator->submit('Speichern', [
            'title' => 'Unsere <b>Inseln</b>', 'text' => "**Elf** Inseln\n\n<script>alert(1)</script>", 'alt' => 'Leuchtturm bei Nacht', 'links' => [['title' => 'Register', 'route' => 'register'], ['title' => 'Wiki', 'route' => 'https://wiki.example/'], ['title' => '', 'route' => '']],
        ], ['image' => self::file('turm.png', self::png())]);
        $html = $this->guest->get('');
        self::assertStringContainsString('Unsere &lt;b&gt;Inseln&lt;/b&gt;', $html);
        self::assertStringContainsString('<strong>Elf</strong>', $html);
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringContainsString('alt="Leuchtturm bei Nacht"', $html);
        self::assertStringContainsString('href="https://wiki.example/"', $html);
        self::assertStringNotContainsString('Unsere', $this->operator->get(''), 'Der Abschnitt gilt nur für Besucher.');
        self::assertSame(1, \preg_match('#/seite/(seiten/bild/[0-9a-f]{40})"#', $html, $m));
        $this->guest->get($m[1]);
        self::assertSame(['image/png', 'nosniff', "default-src 'none'; sandbox"], [$this->guest->response->headers['Content-Type'], $this->guest->response->headers['X-Content-Type-Options'], $this->guest->response->headers['Content-Security-Policy']]);
        // Ändern ohne neues Bild behält das alte, Entfernen nimmt es weg.
        $key = \current(\array_filter($this->sections('guest'), static fn (string $k): bool => \str_starts_with($k, 'own-')));
        $this->operator->get('verwaltung/startseite/abschnitt', ['fuer' => 'guest', 'id' => $key]);
        $this->operator->submit('Speichern', ['title' => 'Inseln']);
        self::assertStringContainsString('seiten/bild/', $this->guest->get(''));
        $this->operator->get('verwaltung/startseite/abschnitt', ['fuer' => 'guest', 'id' => $key]);
        $this->operator->submit('Speichern', ['ohne_bild' => '1']);
        self::assertStringNotContainsString('seiten/bild/', $this->guest->get(''));
        $this->operator->get('verwaltung/startseite/abschnitt', ['fuer' => 'guest', 'id' => $key]);
        $this->operator->submit('Abschnitt löschen');
        self::assertNotContains($key, $this->sections('guest'));
    }

    public function testVisitorPreviewShowsWhatVisitorsSee(): void
    {
        $this->operator->get('verwaltung/startseite/abschnitt', ['fuer' => 'guest']);
        $this->operator->submit('Speichern', ['title' => 'Nur für Besucher', 'text' => 'Hallo']);
        $this->operator->get('verwaltung/startseite/vorschau');
        self::assertStringContainsString('Nur für Besucher', $this->operator->html);
        self::assertNull($this->operator->page->context->session->accountId());
        self::assertSame('', $this->operator->page->context->route);
        $context = $this->operator->page->context;
        self::assertNotContains('admin', \array_column($this->node->ui()->menu($context), 'key'));
    }

    public function testHomeFollowsModulesAndSurvivesABrokenSection(): void
    {
        self::assertNotContains('konten', $this->sections('member'));
        $this->node->modules()->enable($this->state, 'bank');
        self::assertContains('konten', $this->sections('member'));
        $home = $this->node->site()->home;
        $home->arrange($this->state, 'member', ['konten', 'aktuelles'], ['konten', 'aktuelles']);
        self::assertSame(['konten', 'aktuelles'], $this->sections('member'));
        $this->node->modules()->setActive($this->state, 'bank', false);
        self::assertSame(['aktuelles'], $this->sections('member'));
        $home->arrange($this->state, 'member', ['aktuelles', 'zahlen'], ['aktuelles', 'zahlen']);
        $this->node->modules()->enable($this->state, 'bank');
        self::assertContains('konten', $this->sections('member'), 'Ein abgeschaltetes Modul vergisst seine Einstellung nicht.');
        $home->section('kaputt', 'Kaputt', static fn (): array => throw new \RuntimeException('gestört'), ['sort' => 0]);
        self::assertStringContainsString('Aktuelles', $this->operator->get(''));
        self::assertSame(['gestört'], \array_map(static fn (\Throwable $e): string => $e->getMessage(), $this->w->errors));
        $this->w->errors = [];
    }

    public function testEverySectionMayBeOff(): void
    {
        foreach (\array_keys(Home::AUDIENCES) as $audience) {
            $this->node->site()->home->arrange($this->state, $audience, [], []);
        }
        foreach ([$this->guest, $this->operator] as $browser) {
            $browser->get('');
            self::assertSame(200, $browser->page->status);
            self::assertSame([], $browser->page->blocks);
        }
    }

    // Eigene Seiten

    public function testOwnPageAppearsInMenuAndFooter(): void
    {
        $this->operator->get('verwaltung/seiten/neu');
        $this->operator->submit('Speichern', ['title' => 'Über uns', 'body' => "# Geschichte\n\n**1987** gegründet <img src=x onerror=alert(1)>", 'menu' => 'state', 'footer' => '1']);
        self::assertSame('seiten/ueber-uns', $this->operator->path);
        $html = $this->guest->get('seiten/ueber-uns');
        self::assertStringContainsString('<strong>1987</strong>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertContains('Über uns', $this->menu($this->guest, 'state'));
        self::assertSame(['ueber-uns'], \array_column($this->node->site()->pages->footer($this->state->id, false), 'slug'));
        $this->operator->get('verwaltung/seiten/ueber-uns');
        $this->operator->submit('Speichern', ['public' => '0', 'slug' => 'geschichte']);
        self::assertNotContains('Über uns', $this->menu($this->guest));
        self::assertSame([], $this->node->site()->pages->footer($this->state->id, false));
        $this->guest->get('seiten/geschichte');
        self::assertSame(404, $this->guest->page->status, 'Besucher erfahren nicht, dass es die Seite gibt.');
        self::assertStringNotContainsString('1987', $this->guest->html);
        self::assertStringContainsString('1987', $this->operator->get('seiten/geschichte'));
        $this->operator->get('verwaltung/seiten/geschichte');
        $this->operator->submit('Seite löschen');
        self::assertSame([], $this->node->site()->pages->list($this->state->id));
    }

    public function testPagePreviewSavesNothing(): void
    {
        $this->operator->get('verwaltung/seiten/neu');
        $this->operator->submit('Vorschau', ['title' => 'Regeln', 'body' => 'Seid **nett**.']);
        self::assertStringContainsString('<strong>nett</strong>', $this->operator->html);
        self::assertStringContainsString('Seid **nett**.', $this->operator->html, 'Der Text bleibt im Formular.');
        self::assertSame([], $this->node->site()->pages->list($this->state->id));
    }

    public function testAddressesOfPagesAreSafeAndUnique(): void
    {
        $pages = $this->node->site()->pages;
        $data = ['title' => 'Impressum', 'slug' => '', 'body' => '', 'public' => true, 'menu' => '', 'footer' => true];
        self::assertSame('impressum', $pages->save($this->state, '', $data));
        self::assertSame('neu-hier', $pages->save($this->state, '', ['title' => 'Neu'] + $data));
        foreach ([$data, ['slug' => '../x'] + $data, ['slug' => 'a b'] + $data, ['title' => ''] + $data, ['title' => \str_repeat('x', 121)] + $data] as $wrong) {
            try {
                $pages->save($this->state, '', $wrong);
                self::fail('Angenommen: ' . \json_encode($wrong));
            } catch (UserError) {
            }
        }
        self::assertCount(2, $pages->list($this->state->id));
    }

    // Menü

    public function testOperatorRenamesMovesAndHidesMenuItems(): void
    {
        $this->operator->get('verwaltung/menue');
        self::assertStringNotContainsString('titel[verwaltung]', $this->operator->html, 'Die Technik steht nicht zur Wahl.');
        $form = $this->values('Speichern');
        $form['titel']['register'] = 'Grundbuch';
        $form['gruppe']['nachrichten'] = 'state';
        $form['on'] = \array_values(\array_diff($form['on'], ['adressbuch']));
        $form['bereich']['state'] = 'Republik';
        $this->operator->submit('Speichern', $form);
        $menu = $this->menu($this->operator);
        self::assertContains('Grundbuch', $menu);
        self::assertNotContains('Register', $menu);
        self::assertNotContains('Adressbuch', $menu);
        self::assertContains('Nachrichten', $this->menu($this->operator, 'state'));
        self::assertContains('Republik', \array_column($this->node->ui()->menu($this->operator->page->context), 'title'));
        $this->operator->get('register');
        self::assertSame('Grundbuch', $this->operator->page->title, 'Die Seite heißt wie ihr Punkt im Menü.');
        $this->operator->get('adressbuch');
        self::assertSame(200, $this->operator->page->status, 'Ausblenden sperrt nicht.');
        $this->operator->get('verwaltung/menue');
        $this->operator->submit('Zurück zur Vorgabe');
        self::assertContains('Adressbuch', $this->menu($this->operator));
        self::assertContains('Register', $this->menu($this->operator));
    }

    /** @return array<string, mixed> Vorgaben des Formulars mit diesem Knopf */
    private function values(string $button): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $this->operator->html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query("//form[.//button[normalize-space(.)='{$button}']]")->item(0);
        $pairs = [];
        foreach ($xpath->query('.//input[@type="hidden" or @type="text" or @checked]', $form) as $input) {
            $pairs[] = \rawurlencode($input->getAttribute('name')) . '=' . \rawurlencode($input->getAttribute('value'));
        }
        foreach ($xpath->query('.//select', $form) as $select) {
            $pairs[] = \rawurlencode($select->getAttribute('name')) . '=' . \rawurlencode((string)$xpath->query('.//option[@selected]', $select)->item(0)?->getAttribute('value'));
        }
        \parse_str(\implode('&', $pairs), $data);

        return $data;
    }

    public function testArrowsMoveOneStepAndKeepOtherChanges(): void
    {
        $before = $this->menu($this->operator, 'state');
        $this->operator->get('verwaltung/menue');
        $this->operator->submit("↑„{$before[1]}“ nach oben", ['titel' => ['register' => 'Grundbuch'] + $this->values('Speichern')['titel']]);
        $after = $this->menu($this->operator, 'state');
        self::assertSame([$before[1], $before[0]], \array_slice($after, 0, 2));
        self::assertContains('Grundbuch', $after);
        self::assertCount(\count($before), $after);
        $groups = \array_column($this->node->ui()->menu($this->operator->page->context), 'key');
        $this->operator->get('verwaltung/menue');
        $this->operator->submit('↑„International“ nach oben');
        $moved = \array_column($this->node->ui()->menu($this->operator->page->context), 'key');
        self::assertLessThan(\array_search('world', $groups, true), \array_search('world', $moved, true));
        self::assertSame('admin', \end($moved), 'Die Technik bleibt am Ende.');
    }

    public function testStartAndAdministrationCannotDisappear(): void
    {
        $menu = $this->node->site()->menu;
        $known = $this->node->ui()->groups();
        $menu->save($this->state, [], [
            'start' => ['title' => 'Übersicht', 'hidden' => true, 'group' => 'start', 'default' => 'Übersicht', 'home' => 'start'],
            'verwaltung' => ['title' => 'Weg', 'hidden' => true, 'group' => 'start', 'default' => 'Verwaltung', 'home' => 'admin'],
        ], $known);
        $all = $this->menu($this->operator);
        self::assertContains('Übersicht', $all);
        self::assertNotContains('Weg', $all);
        self::assertNotSame([], $this->menu($this->operator, 'admin'));
    }

    /** Ein Portal führt woanders hin, übernimmt aber Platz und Sichtbarkeit des Punkts, den es ersetzt. */
    public function testReplacedItemKeepsItsPlace(): void
    {
        $site = $this->node->site();
        $groups = $this->node->ui()->groups();
        $item = static fn (string $key, int $sort, array $more = []): array => $more + ['key' => $key, 'title' => $key, 'route' => $key, 'group' => 'state', 'sort' => $sort];
        $site->menu->save($this->state, [], \array_map(static fn (string $group): array => ['title' => '', 'hidden' => false, 'group' => $group, 'default' => '', 'home' => 'state'], ['b' => 'world', 'a' => 'world', 'c' => 'state']), $groups);
        $menu = $site->menu->arrange($this->state->id, [['key' => 'state', 'title' => 'Staat', 'sort' => 20, 'items' => [$item('a', 1), $item('portal-b', 9, ['place' => 'b', 'title' => 'Bürgerportal']), $item('c', 3)]]], $groups);
        self::assertSame([['state', ['c']], ['world', ['Bürgerportal', 'a']]], \array_map(static fn (array $g): array => [$g['key'], \array_column($g['items'], 'title')], $menu));
    }

    public function testMenuShowsNoModuleThatIsOff(): void
    {
        $this->node->modules()->setActive($this->state, 'gesetzblatt', true);
        self::assertContains('Gesetzblatt', $this->menu($this->operator, 'state'));
        $this->operator->get('verwaltung/menue');
        $form = $this->values('Speichern');
        $form['titel']['gesetzblatt'] = 'Recht der Inseln';
        $this->operator->submit('Speichern', $form);
        self::assertContains('Recht der Inseln', $this->menu($this->operator, 'state'));
        $this->node->modules()->setActive($this->state, 'gesetzblatt', false);
        self::assertNotContains('Recht der Inseln', $this->menu($this->operator));
        self::assertStringNotContainsString('gesetzblatt', $this->operator->get('verwaltung/menue'), 'Auch die Einstellungen zeigen nur, was es gibt.');
        $this->node->modules()->setActive($this->state, 'gesetzblatt', true);
        self::assertContains('Recht der Inseln', $this->menu($this->operator, 'state'));
    }

    /** Erst entscheidet der Bereich, ob es einen Punkt gibt und wohin er führt, dann ordnet ihn der Betreiber. */
    public function testPortalTakesOverThePlaceAndCanBeShownAgain(): void
    {
        $this->operator->get('verwaltung/menue');
        $form = $this->values('Speichern');
        $form['gruppe']['dokumente'] = 'state';
        $form['titel']['dokumente'] = 'Urkunden';
        $form['on'] = \array_values(\array_diff($form['on'], ['diplomatie']));
        $this->operator->submit('Speichern', $form);
        self::assertContains('Urkunden', $this->menu($this->operator, 'state'));

        $portal = ['mode' => Areas::PORTAL, 'title' => 'Bürgerportal', 'url' => 'https://portal.navaria.example/start'];
        $this->node->areas()->save($this->state, ['documents' => $portal, 'diplomacy' => ['title' => 'Außenamt', 'url' => 'https://amt.navaria.example/'] + $portal]);
        self::assertContains('Bürgerportal', $this->menu($this->operator, 'state'));
        self::assertNotContains('Urkunden', $this->menu($this->operator));
        self::assertNotContains('Außenamt', $this->menu($this->operator), 'Der ersetzte Punkt war ausgeblendet.');

        $html = $this->operator->get('verwaltung/menue');
        self::assertStringContainsString('Außenamt', $html);
        self::assertStringNotContainsString('titel[portal-', $html, 'Den Namen des Portals bestimmt der Bereich.');
        $form = $this->values('Speichern');
        $form['on'][] = 'portal-diplomacy';
        $this->operator->submit('Speichern', $form);
        self::assertContains('Außenamt', $this->menu($this->operator, 'world'));

        $this->node->areas()->save($this->state, ['documents' => ['mode' => Areas::BUILTIN], 'diplomacy' => ['mode' => Areas::BUILTIN]]);
        self::assertContains('Urkunden', $this->menu($this->operator, 'state'));
        self::assertNotContains('Bürgerportal', $this->menu($this->operator));
    }

    public function testHomeAndMenuShowNoAreaThatIsOff(): void
    {
        $this->node->site()->menu->saveLink($this->state, null, 'Presse', 'nachrichten', 'state', true);
        self::assertContains('Presse', $this->menu($this->guest));
        self::assertStringContainsString('Aktuelles', $this->guest->get(''));
        $this->node->areas()->save($this->state, ['news' => ['mode' => Areas::OFF]]);
        self::assertNotContains('Presse', $this->menu($this->guest), 'Auch ein eigener Verweis führt nicht auf eine abgeschaltete Seite.');
        self::assertStringNotContainsString('Aktuelles', $this->guest->get(''));
        self::assertStringNotContainsString('Aktuelles', $this->operator->get('verwaltung/startseite'));
        self::assertStringContainsString('Presse', $this->operator->get('verwaltung/menue'), 'Der Betreiber kann den Verweis weiter ändern.');
        $this->node->areas()->save($this->state, ['news' => ['mode' => Areas::BUILTIN]]);
        self::assertContains('Presse', $this->menu($this->guest));
        self::assertStringContainsString('Aktuelles', $this->guest->get(''));
    }

    public function testOwnLinksLeadToThisStateOrTheWeb(): void
    {
        $this->operator->get('verwaltung/menue/verweis');
        $this->operator->submit('Speichern', ['title' => 'Wiki', 'route' => 'https://wiki.example/start?a=1', 'group' => 'state']);
        self::assertContains('Wiki', $this->menu($this->guest, 'state'));
        $id = $this->node->site()->menu->links($this->state->id)[0]['id'];
        $this->operator->get('verwaltung/menue/verweis', ['id' => $id]);
        $this->operator->submit('Speichern', ['public' => '0']);
        self::assertNotContains('Wiki', $this->menu($this->guest));
        self::assertContains('Wiki', $this->menu($this->operator));
        $this->operator->get('verwaltung/menue/verweis', ['id' => $id]);
        $this->operator->submit('Verweis löschen');
        self::assertNotContains('Wiki', $this->menu($this->operator));
    }

    /** @return iterable<string, array{string}> */
    public static function badTargets(): iterable
    {
        foreach (['javascript:alert(1)', 'JAVASCRIPT:alert(1)', 'data:text/html,x', '../../x', "https://a.example/\" onclick=\"x", 'https://', 'mailto:a@b.example', "register\nx", 'a b', '\\\\evil.example', 'register#x"'] as $target) {
            yield $target => [$target];
        }
    }

    #[DataProvider('badTargets')]
    public function testLinksRejectForeignSchemes(string $target): void
    {
        $this->expectException(UserError::class);
        Target::clean($target);
    }

    public function testDoubleSlashStaysInsideTheState(): void
    {
        self::assertSame('evil.example/x', Target::clean('//evil.example/x'));
        self::assertSame('register?a=1', Target::clean('/register?a=1'));
    }

    // Bilder

    public function testOnlyRealPicturesAreAccepted(): void
    {
        $files = $this->node->site()->files;
        foreach (['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', '<html><script>alert(1)</script>', 'GIF89a<script>alert(1)</script>', "\x89PNG\r\n\x1a\nkaputt", '', '%PDF-1.4'] as $content) {
            try {
                $files->addImage($this->state, self::file('bild.png', $content));
                self::fail('Angenommen: ' . $content);
            } catch (UserError $e) {
                self::assertSame('image', $e->field);
            }
        }
        self::assertSame(0, (int)$this->node->db->value('SELECT COUNT(*) FROM {site_file}'));
    }

    public function testPhotosLoseTheirLocationAndBigPicturesShrink(): void
    {
        self::needGd();
        $image = \imagecreatetruecolor(3000, 1500);
        \ob_start();
        \imagejpeg($image, null, 80);
        $jpeg = (string)\ob_get_clean();
        $exif = "Exif\0\0Aufnahmeort 53.5N 9.9E";
        $jpeg = \substr($jpeg, 0, 2) . "\xff\xe1" . \pack('n', \strlen($exif) + 2) . $exif . \substr($jpeg, 2);
        $files = $this->node->site()->files;
        $id = $files->addImage($this->state, self::file('foto.jpg', $jpeg));
        $file = $files->find($this->state->id, $id);
        self::assertSame([2400, 1200, 'image/jpeg'], [$file['width'], $file['height'], $file['type']]);
        self::assertStringNotContainsString('Aufnahmeort', (string)$files->content($this->state->id, $id));
    }

    public function testFilesBelongToOneStateAndUnusedOnesDisappear(): void
    {
        $other = $this->w->state('', 'Sorben', $this->w->node('sorben.example'));
        $files = $this->node->site()->files;
        $id = $files->addImage($this->state, self::file('a.png', self::png()));
        self::assertSame(200, $files->response($this->state->id, $id)->status);
        self::assertSame(404, $files->response($other->id, $id)->status);
        self::assertSame(404, $files->response($this->state->id, $id, ['font'])->status);
        $files->prune($this->state);
        self::assertNotNull($files->find($this->state->id, $id), 'Neue Dateien bleiben, bis das Formular gespeichert ist.');
        $this->w->clock->advance(90000);
        $files->prune($this->state);
        self::assertNull($files->find($this->state->id, $id));
    }

    // Zugang

    public function testOnlyOperatorsChangeTheSite(): void
    {
        $player = new Browser($this->node, $this->state, new TestSession('konto-leitung', false, true));
        foreach (['startseite', 'startseite/vorschau', 'startseite/abschnitt', 'seiten', 'seiten/neu', 'menue', 'menue/verweis'] as $route) {
            $player->get('verwaltung/' . $route);
            self::assertSame(403, $player->page->status, $route);
            $player->post('verwaltung/' . $route, ['_form' => 'seite', 'title' => 'X', 'on' => []]);
            self::assertSame(403, $player->page->status, $route);
        }
        self::assertSame([], $this->node->site()->pages->list($this->state->id));
    }

    public function testSplitBlockKeepsReadingOrder(): void
    {
        $context = new Context($this->node, $this->state, new Request('GET', '/'), new TestSession(null), '');
        $page = new \MuLink\Ui\Page('T', [Block::split([Block::text('Text')], [Block::text('Bild')], true, 'probe')]);
        $page->context = $context;
        $html = (new \MuLink\Ui\Renderer())->content($page);
        self::assertStringContainsString('class="mu-split mu-split-left mu-split-probe"', $html);
        self::assertLessThan(\strpos($html, 'Bild'), \strpos($html, 'Text'));
    }
}
