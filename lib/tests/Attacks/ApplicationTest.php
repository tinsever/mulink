<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Tests\Support\World;

/** Wer Anwendungen anschließen darf, bekommt durch sie nicht mehr Rechte, als er selbst hat. */
final class ApplicationTest extends AttackCase
{
    /** @return array{World, Node, State, Entity, Entity} Kanzlei mit einer Leitung, die alles darf, und einer Technik, die nur Anwendungen verwaltet */
    private function office(): array
    {
        [$w, $a, $na] = $this->two();
        $office = World::office($a, $na, 'Staatskanzlei', 'Leitung', World::figure($a, $na, 'Kanzler'), ['*']);
        $a->authority()->appoint($na, $a->authority()->createPosition($na, $office, 'Technik', ['app.manage']), World::figure($a, $na, 'Tessa'), Actor::system());

        return [$w, $a, $na, $office, World::figure($a, $na, 'Clara')];
    }

    private static function secretFile(Node $a, State $na, Entity $from, Entity $to): string
    {
        return $a->cases()->open($na, Actor::figure($from), 'document.delivery', $from->id, ['recipient' => [$to->id]], ['kind' => 'decision', 'name' => 'Vertraulich', 'text' => 'Geheimer Inhalt'])->id;
    }

    /** N2: Themen liefern Meldungen und damit Akten. Wählen darf sie nur, wer diese selbst lesen darf. */
    public function testTopicsNeedTheMatchingScope(): void
    {
        [, $a, $na, $office] = $this->office();
        $b = self::visitor($a, $na, 'konto-tessa');
        foreach ([['*'], ['case.*'], ['mail.received']] as $topics) {
            $b->get('anwendungen/neu');
            $b->submit('Anschließen', ['name' => 'Lesegerät', 'entity' => $office->id, 'topics' => $topics]);
            self::assertDoesNotMatchRegularExpression('/mulink_[A-Za-z0-9_-]{20,}/', $b->html, \implode($topics));
        }
        self::assertSame([], $a->apps()->list($na));
        $b->submit('Anschließen', ['name' => 'Uhr', 'entity' => $office->id, 'topics' => []]);
        self::assertCount(1, $a->apps()->list($na), 'Ohne Befugnisse und Themen ist es erlaubt.');
    }

    /** N3: Ein neuer Zugangsschlüssel gibt alle Befugnisse der Anwendung an den, der ihn erzeugt. */
    public function testNobodyRenewsAKeyWithMoreRights(): void
    {
        [, $a, $na, $office] = $this->office();
        $app = $a->apps()->create($na, $office, 'Bürosystem', ['*'], ['*']);
        $b = self::visitor($a, $na, 'konto-tessa');
        $b->get('anwendungen/' . $app['id']);
        $b->post('anwendungen/' . $app['id'], ['_form' => 'token']);
        self::assertDoesNotMatchRegularExpression('/mulink_[A-Za-z0-9_-]{20,}/', $b->html);
        self::assertSame(200, self::call($a, $na, $app['token'], 'cases')[0], 'Der bisherige Schlüssel gilt weiter.');
    }

    /** N4: Eine neue Adresse leitet alle Meldungen um. */
    public function testNobodyRedirectsNotifications(): void
    {
        [$w, $a, $na, $office, $clara] = $this->office();
        $app = $a->apps()->create($na, $office, 'Bürosystem', ['*'], ['*'], 'https://buero.example/hook');
        $received = ['buero' => '', 'technik' => ''];
        foreach (\array_keys($received) as $host) {
            $w->network->services["https://{$host}.example/hook"] = static function (string $body) use (&$received, $host): Response {
                $received[$host] .= $body;

                return new Response(204);
            };
        }
        $b = self::visitor($a, $na, 'konto-tessa');
        $b->get('anwendungen/' . $app['id']);
        $b->submit('Speichern', ['webhook' => 'https://technik.example/hook']);
        self::secretFile($a, $na, $clara, $office);
        $a->run();
        self::assertSame('', $received['technik']);
        self::assertStringContainsString('Vertraulich', $received['buero']);
    }

    /** N5: Eine Anwendung ohne gewählte Themen bekommt keine Meldungen. */
    public function testWithoutTopicsNothingArrives(): void
    {
        [, $a, $na, $office, $clara] = $this->office();
        $app = $a->apps()->create($na, $office, 'Nur Versand', ['mail.send'], []);
        self::secretFile($a, $na, $clara, $office);
        [$status, $data] = self::call($a, $na, $app['token'], 'stream');
        self::assertSame([200, []], [$status, $data['events']]);
    }
}
