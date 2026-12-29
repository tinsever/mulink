<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use PHPUnit\Framework\TestCase;

/** Menü mit Unterpunkten, Module mit Voraussetzungen, Stand des Hintergrundlaufs, Zeitzonen. */
final class MenuTest extends TestCase
{
    /** @return array<string, array<string, mixed>> Menüpunkte nach Schlüssel */
    private static function items(Browser $browser): array
    {
        $browser->get('');
        $context = $browser->page->context;

        return \array_column(\array_merge(...\array_column($context->node->ui()->menu($context), 'items')), null, 'key');
    }

    /** @return list<string> */
    private static function buttons(Browser $browser): array
    {
        return \array_map(static fn (Button $b): string => $b->text, $browser->page->actions);
    }

    public function testSubpagesHangBelowTheirMainPage(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        World::figure($a, $na, 'Leitung');
        $browser = new Browser($a, $na, new TestSession('konto-leitung', true, true));

        $items = self::items($browser);
        foreach (['schluessel' => 'staat', 'zustellung' => 'partner', 'anwendungen' => 'module', 'sicherung' => 'verwaltung', 'alle-figuren' => 'figuren', 'automatik' => 'vorgaenge'] as $key => $parent) {
            self::assertArrayNotHasKey($key, $items);
            self::assertContains($key, \array_column($items[$parent]['sub'], 'key'));
        }
        self::assertLessThanOrEqual(6, \count(\array_filter($items, static fn (array $i): bool => $i['group'] === 'admin')));
        self::assertSame(\count($items), \count(\array_unique(\array_column($items, 'title'))), 'Zwei Menüpunkte heißen gleich.');

        // Der Oberpunkt führt weiter, der Unterpunkt zurück, und beide markieren denselben Punkt im Menü.
        $browser->get('verwaltung/partner');
        self::assertContains('Zustellung', self::buttons($browser));
        $browser->get('verwaltung/zustellung');
        self::assertSame(['verwaltung/partner' => 'Partner'], $browser->page->breadcrumbs);
        self::assertSame('partner', $browser->page->nav);
        $browser->get('figuren');
        self::assertContains('Alle Figuren', self::buttons($browser));
    }

    public function testCountsOfSubpagesReachTheMenu(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $w->network->down['sorben.example'] = true;
        $a->mailbox()->send($na, \MuLink\Identity\Actor::figure($clara), $clara, [$a->entities()->remember($sb->id, $b->entities()->signedProfile($sb, $milan))], 'Hallo', 'Text');
        $a->db->run("UPDATE {message} SET status = 'failed' WHERE direction = 'out' AND type = 'mail.send'");
        $browser = new Browser($a, $na, new TestSession('konto-clara', true, true));
        self::assertSame(1, self::items($browser)['partner']['count']);
        $browser->get('verwaltung/partner');
        self::assertContains('Zustellung (1)', self::buttons($browser));
    }

    public function testSubpageStandsAloneWhenTheMainPageIsHidden(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        $handler = static fn (Context $c): \MuLink\Ui\Page => new \MuLink\Ui\Page('Fahrplan', []);
        $a->ui()->route('fahrplan', $handler, ['public' => true, 'nav' => 'fahrplan']);
        $a->ui()->nav('state', 'fahrplan', 'Fahrplan', 'fahrplan', ['public' => true, 'under' => 'behoerden']);

        $guest = new Browser($a, $na, new TestSession(null));
        self::assertArrayHasKey('fahrplan', self::items($guest));
        $guest->get('fahrplan');
        self::assertSame([], $guest->page->breadcrumbs);
        World::figure($a, $na, 'Clara');
        self::assertArrayNotHasKey('fahrplan', self::items(new Browser($a, $na, new TestSession('konto-clara'))));
    }

    public function testModulesBringWhatTheyNeed(): void
    {
        $dir = \sys_get_temp_dir() . '/mulink-needs-' . \bin2hex(\random_bytes(6));
        \mkdir($dir);
        foreach (['bahn' => [], 'fahrplan' => ['bahn'], 'anzeige' => ['fahrplan']] as $id => $needs) {
            \mkdir("{$dir}/{$id}");
            \file_put_contents("{$dir}/{$id}/module.json", \json_encode(['id' => $id, 'title' => \ucfirst($id), 'version' => '1.0.0', 'requires' => '0.9.0', 'needs' => $needs]));
        }
        try {
            $w = new World([$dir]);
            $a = $w->node('navaria.example');
            $na = $w->state('', 'Navaria', $a);
            $modules = $a->modules();
            self::assertSame([], $modules->errors);
            $browser = new Browser($a, $na, new TestSession('konto-leitung', true, true));
            $browser->get('verwaltung/module/anzeige');
            self::assertStringContainsString('Fahrplan', $browser->html);
            $browser->submit('Einschalten');
            self::assertStringContainsString('Dazu gehört auch: Bahn, Fahrplan.', $browser->html);
            self::assertSame(['anzeige', 'bahn', 'fahrplan'], self::sorted(\array_keys($modules->active($na))));

            try {
                $modules->setActive($na, 'bahn', false);
                self::fail('Ein benötigtes Modul ließ sich ausschalten.');
            } catch (UserError $e) {
                self::assertStringContainsString('„Fahrplan“', $e->getMessage());
            }
            self::assertSame([], $modules->enable($na, 'anzeige'));
        } finally {
            \array_map(\unlink(...), \glob("{$dir}/*/module.json") ?: []);
            \array_map(\rmdir(...), [...(\glob("{$dir}/*") ?: []), $dir]);
        }
    }

    /** @param list<string> $list @return list<string> */
    private static function sorted(array $list): array
    {
        \sort($list);

        return $list;
    }

    public function testBackgroundStateComesFromTheEnvironment(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        $browser = new Browser($a, $na, new TestSession('konto-leitung', true, true));
        $browser->get('verwaltung');
        self::assertStringContainsString('Der Hintergrundlauf fehlt', $browser->html);
        $a->run(1);
        $browser->get('verwaltung');
        self::assertStringContainsString('Er arbeitet. Zuletzt am', $browser->html);
        $a->ui()->setBackground(static fn (): array => ['tone' => 'warning', 'title' => 'Es ist kein Cronjob eingerichtet', 'text' => 'Nur bei Seitenaufrufen.', 'at' => 0, 'route' => 'verwaltung/partner']);
        $browser->get('verwaltung');
        self::assertStringContainsString('Es ist kein Cronjob eingerichtet', $browser->html);
        self::assertStringNotContainsString('Er arbeitet.', $browser->html);
    }

    public function testTimeZonesHaveGermanNames(): void
    {
        $options = \MuLink\Support\TimeZones::options('Europe/Berlin');
        self::assertSame(['Athen', 'Wien', 'Zürich'], [$options['Europe/Athens'], $options['Europe/Vienna'], $options['Europe/Zurich']]);
        $european = \DateTimeZone::listIdentifiers(\DateTimeZone::EUROPE);
        self::assertSame([], \array_values(\array_diff($european, \array_keys($options))), 'Eine Zeitzone hat keinen deutschen Namen.');
        self::assertSame('Asia/Tokyo', \MuLink\Support\TimeZones::options('Asia/Tokyo')['Asia/Tokyo']);
    }
}
