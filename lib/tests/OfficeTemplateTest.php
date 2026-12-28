<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Identity\Actor;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Vorlagen für Ämter. */
final class OfficeTemplateTest extends TestCase
{
    public function testTemplatePresetsScopesWhichStayEditable(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        $body = $a->entities()->create($na, 'institution', 'Einwanderungsamt');
        $route = 'behoerden/' . $body->id;
        $browser = new Browser($a, $na, new TestSession('leitung', gameMaster: true));
        $browser->get("{$route}/aemter/neu");
        self::assertStringContainsString('Mit einer Vorlage beginnen', $browser->html);
        $browser->follow('/vorlage=visastelle$/');
        $browser->submit('Amt schaffen', ['title' => 'Visareferentin']);
        $position = $a->authority()->positions($body->id)[0];
        self::assertSame(['Visareferentin', ['mail.send', 'visa.application.*']], [$position['title'], $position['scopes']]);

        $browser->get("{$route}/aemter/neu", ['vorlage' => 'visastelle']);
        $browser->submit('Amt schaffen', ['scopes' => ['events.publish']]);
        $titles = \array_column($a->authority()->positions($body->id), 'scopes', 'title');
        self::assertSame(['events.publish'], $titles['Leitung der Visastelle']);
    }

    /** Vorlagen gibt es nur, soweit jemand die Befugnisse auch vergeben darf. */
    public function testTemplatesStayWithinTheirOwnScopes(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        $rolf = World::figure($a, $na, 'Rolf');
        $body = World::office($a, $na, 'Amt', 'Leitung', $rolf, ['office.manage', 'mail.send']);
        $browser = new Browser($a, $na, new TestSession('konto-rolf'));
        $browser->get("behoerden/{$body->id}/aemter/neu");
        self::assertStringContainsString('vorlage=pressestelle', $browser->html);
        self::assertStringNotContainsString('vorlage=leitung', $browser->html);
        $browser->get("behoerden/{$body->id}/aemter/neu", ['vorlage' => 'pressestelle']);
        $browser->submit('Amt schaffen');
        self::assertContains(['mail.send'], \array_column($a->authority()->positions($body->id), 'scopes'));
    }

    /** Ein Modul bringt Vorlagen mit, in module.json oder über seine Klasse. Unbekannte Befugnisse entfallen. */
    public function testModulesBringTheirOwnTemplates(): void
    {
        $dir = \sys_get_temp_dir() . '/mulink-vorlagen-' . \bin2hex(\random_bytes(4));
        \mkdir($dir . '/bibliothek', 0700, true);
        \file_put_contents($dir . '/bibliothek/module.json', (string)\json_encode([
            'id' => 'bibliothek', 'title' => 'Bibliothek', 'version' => '1.0.0', 'scopes' => ['bibliothek.manage' => 'Bibliothek: führen'],
            'offices' => ['bibliothek' => ['title' => 'Bibliotheksleitung', 'text' => 'Führt den Bestand.', 'scopes' => ['bibliothek.manage', 'gibt.es.nicht'], 'kinds' => ['institution']]],
        ]));
        try {
            $w = new World();
            $a = $w->node('navaria.example', [$dir]);
            $na = $w->state('', 'Navaria', $a);
            self::assertArrayNotHasKey('bibliothek', $a->authority()->templates($na, 'institution'), 'Ausgeschaltete Module melden nichts an.');
            $a->modules()->setActive($na, 'bibliothek', true);
            self::assertSame(['title' => 'Bibliotheksleitung', 'text' => 'Führt den Bestand.', 'office' => 'Bibliotheksleitung', 'scopes' => ['bibliothek.manage'], 'state' => false, 'area' => ''], $a->authority()->templates($na, 'institution')['bibliothek']);
            self::assertArrayNotHasKey('bibliothek', $a->authority()->templates($na, 'company'));
        } finally {
            \unlink($dir . '/bibliothek/module.json');
            \rmdir($dir . '/bibliothek');
            \rmdir($dir);
        }
    }

    /** Ohne Auswahl steht die Meldung einmal im Formular, und kein Kästchen gilt als freiwillig. */
    public function testMissingScopeIsReportedOnce(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        $body = $a->entities()->create($na, 'institution', 'Amt');
        $browser = new Browser($a, $na, new TestSession('leitung', gameMaster: true));
        $browser->get("behoerden/{$body->id}/aemter/neu");
        self::assertDoesNotMatchRegularExpression('/Befugnisse[^<]*<span class="mu-optional"/', $browser->html);
        $browser->submit('Amt schaffen', ['title' => 'Leitung']);
        self::assertSame(1, \substr_count($browser->html, 'class="mu-error"'));
        self::assertSame([], $a->authority()->positions($body->id));
    }
}
