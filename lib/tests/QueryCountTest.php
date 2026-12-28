<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Identity\Actor;
use MuLink\Storage\Connection;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\CountingConnection;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Lange Listen dürfen nicht je Zeile eine Abfrage stellen. Auf Webspace steht die Datenbank oft auf einem anderen Rechner. */
final class QueryCountTest extends TestCase
{
    protected function tearDown(): void
    {
        World::$wrap = null;
    }

    public function testListsAskOnceNoMatterHowLong(): void
    {
        World::$wrap = static fn (Connection $db): Connection => new CountingConnection($db);
        $w = new World();
        $node = $w->node('navaria.example');
        $state = $w->state('', 'Navaria', $node);
        $clara = World::figure($node, $state, 'Clara');
        $office = World::office($node, $state, 'Bürgeramt', 'Leitung', World::figure($node, $state, 'Milan'), ['*']);
        $browser = new Browser($node, $state, new TestSession('konto-milan', gameMaster: true, operator: true));
        $fill = static function (int $count) use ($node, $state, $clara, $office): void {
            for ($i = 0; $i < $count; $i++) {
                World::figure($node, $state, "Figur {$count} {$i}");
                $node->cases()->open($state, Actor::figure($clara), 'application.general', $clara->id, ['authority' => [$office->id]], ['subject' => "Antrag {$i}", 'text' => 'Bitte.']);
                $node->mailbox()->send($state, Actor::figure($clara), $clara, [$office], "Brief {$i}", 'Guten Tag');
                $node->events()->publish($state, Actor::system(), $office, 'news.article', "Meldung {$i}");
            }
        };
        $count = static function () use ($browser): array {
            $counts = [];
            foreach (['', 'vorgaenge', 'post', 'nachrichten', 'adressbuch', 'mitteilungen', 'figuren/alle', 'verwaltung/protokoll'] as $page) {
                $browser->get($page);
                CountingConnection::$count = 0;
                $browser->get($page);
                self::assertSame(200, $browser->page?->status, $page);
                $counts[$page] = CountingConnection::$count;
            }

            return $counts;
        };
        $fill(8);
        $few = $count();
        $fill(40);
        foreach ($count() as $page => $many) {
            self::assertLessThanOrEqual($few[$page] + 3, $many, "/{$page} stellt mit mehr Zeilen mehr Abfragen.");
            self::assertLessThan(40, $many, "/{$page}");
        }
    }

    public function testRightsAreReadAfreshBeforeEveryAction(): void
    {
        $w = new World();
        $node = $w->node('navaria.example');
        $state = $w->state('', 'Navaria', $node);
        $milan = World::figure($node, $state, 'Milan');
        $office = World::office($node, $state, 'Bürgeramt', 'Leitung', $milan, ['*']);
        $may = static fn (): bool => $node->authority()->may(Actor::figure($milan), $office->id, 'mail.send');
        $node->authority()->reading(static function () use ($may, $node, $state, $milan): void {
            self::assertTrue($may());
            foreach ($node->authority()->mandates($milan->id) as $mandate) {
                $node->authority()->end($state, $mandate['id'], Actor::system());
            }
        });
        self::assertFalse($may());
    }
}
