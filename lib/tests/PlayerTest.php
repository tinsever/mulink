<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Identity\Actor;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use MuLink\Ui\Inline;
use PHPUnit\Framework\TestCase;

/** Wer möchte, tritt selbst auf. Mit den eigenen Figuren verbindet ihn das nicht. */
final class PlayerTest extends TestCase
{
    public function testPlayerWritesAbroadWithoutRevealingFigures(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        World::figure($b, $sb, 'Milan');
        $clara = World::figure($a, $na, 'Clara Degen', 'konto-tim');
        $secret = World::figure($a, $na, 'Geheimer Zweitname', 'konto-tim');

        $browser = new Browser($a, $na, new TestSession('konto-tim'));
        $browser->get('figuren/neu');
        self::assertStringContainsString('Ich selbst als Spieler', $browser->html);
        $browser->submit('Anlegen', ['name' => 'Tim', 'kind' => 'player']);
        $player = $browser->page->context->figure();
        self::assertSame(['player', 'Tim'], [$player->kind, $player->name]);
        // Die eigene Seite bietet weder Ämter noch Vollmachten an.
        self::assertStringNotContainsString('Vollmacht erteilen', $browser->html);

        $browser->get('post/neu');
        $browser->submit('Absenden', ['to' => 'milan@sorben.example', 'subject' => 'Absprache', 'text' => 'Wollen wir ein Abkommen spielen?']);
        self::assertSame(200, $browser->page->status, $browser->html);
        $w->run();

        $milan = new Browser($b, $sb, new TestSession('konto-milan'));
        $milan->get('post');
        self::assertStringContainsString('Spieler', $milan->html);
        self::assertStringNotContainsString('Amtlich', $milan->html);
        $milan->follow('#^post/\d+$#');
        self::assertEquals(Inline::badge('Von einem Spieler'), $milan->page->badge);
        $milan->get('adressbuch/' . $player->id);
        self::assertEquals(Inline::badge('Spieler'), $milan->page->badge);
        self::assertStringNotContainsString('Clara', $milan->html);
        $milan->get('adressbuch', ['art' => 'player']);
        self::assertStringContainsString('Tim', $milan->html);

        foreach ($w->network->log as [, $url, $body]) {
            $plain = $url . $body;
            foreach (\explode('.', $body) as $part) {
                $plain .= (string)\base64_decode(\strtr($part, '-_', '+/'));
            }
            if (\str_contains($plain, $player->id)) {
                foreach ([$clara->id, $secret->id, 'Clara', 'Geheimer', 'konto-tim'] as $trace) {
                    self::assertStringNotContainsString($trace, $plain);
                }
            }
        }
        self::assertSame([], $w->errors);

        // Eigenes Profil: „Verwalten“ führt zu den Figuren, nicht zu den Behörden.
        $browser->get('adressbuch/' . $player->id);
        self::assertContains('figuren/' . $player->id, $browser->links());
        self::assertNotContains('behoerden/' . $player->id, $browser->links());
        $browser->crawl('Tim');
    }

    public function testFigureActsUnlessThePlayerIsChosen(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        World::figure($a, $na, 'Clara', 'konto-tim');
        $browser = new Browser($a, $na, new TestSession('konto-tim'));
        $browser->get('figuren/neu');
        $browser->submit('Anlegen', ['name' => 'Adam am Rechner', 'kind' => 'player']);
        self::assertSame('Adam am Rechner', $browser->page->context->figure()?->name);

        $later = new Browser($a, $na, new TestSession('konto-tim'));
        $later->get('');
        self::assertSame('Clara', $later->page->context->figure()?->name);
    }

    public function testPlayerHoldsNoOfficeAndGrantsNoMandate(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        $clara = World::figure($a, $na, 'Clara');
        $player = $a->entities()->create($na, 'player', 'Tim', null, [], true, 'konto-tim');
        $ministry = $a->entities()->create($na, 'institution', 'Ministerium');
        foreach ([[$ministry, $player], [$player, $clara]] as [$principal, $holder]) {
            try {
                $a->authority()->grant($na, $principal, $holder, 'Vollmacht', ['mail.send'], Actor::system('Spielleitung'));
                self::fail('Ein Spieler hat eine Vollmacht.');
            } catch (UserError $e) {
                self::assertSame('holder', $e->field);
            }
        }
        // Anträge stellt eine Figur. Der Hinweis sagt, was zu tun ist.
        $browser = new Browser($a, $na, new TestSession('konto-tim'));
        $browser->get('vorgaenge/neu/visa.application');
        self::assertStringContainsString('Wechsle zu einer deiner Figuren.', $browser->html);
    }

    public function testNobodyAppearsForSomeoneElse(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        $leader = new Browser($a, $na, new TestSession('konto-leitung', false, true));
        $leader->get('figuren/neu');
        $leader->submit('Anlegen', ['name' => 'Tim', 'kind' => 'player', 'account' => 'tim']);
        self::assertSame(422, $leader->page->status);
        self::assertStringContainsString('Selbst auftreten kann nur jeder für sich.', $leader->html);
    }
}
