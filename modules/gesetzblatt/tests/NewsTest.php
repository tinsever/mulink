<?php

declare(strict_types=1);

namespace MuLink\Gesetzblatt\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Landesnachrichten über Gesetze und über Verträge, die ein Gesetzblatt öffentlich gemacht hat. */
final class NewsTest extends TestCase
{
    private const DAY = 86400;

    private World $w;

    private Node $node;

    private State $state;

    private Entity $clara;

    protected function setUp(): void
    {
        $this->w = new World([\dirname(__DIR__)]);
        $this->node = $this->w->node('navaria.example');
        $this->state = $this->w->state('', 'Navaria', $this->node);
        $this->node->modules()->setActive($this->state, 'gesetzblatt', true);
        $this->clara = self::chief($this->node, $this->state, 'Clara');
        $this->node->bulletin()->save($this->state, ['offices' => 'off'], 5, 'public');
        $this->w->run(1);
    }

    private static function chief(Node $node, State $state, string $name): Entity
    {
        $figure = World::figure($node, $state, $name);
        $node->authority()->appoint($state, $node->authority()->createPosition($state, $node->entities()->local($state->entityId()), 'Regierung', ['*']), $figure, Actor::system());

        return $figure;
    }

    private function announce(bool $on): void
    {
        $this->node->modules()->saveSettings($this->state, 'gesetzblatt', ['announce' => $on, 'treaties' => true]);
    }

    private function law(string $name, int $days): string
    {
        $case = $this->node->cases()->open($this->state, Actor::figure($this->clara), 'mulink.gesetzblatt:bill', $this->clara->id, ['parliament' => [$this->state->entityId()]], ['name' => $name, 'text' => 'Die Flagge ist blau.']);
        $act = fn (string $action, array $data) => $this->node->cases()->act($this->state, $case->id, Actor::figure($this->clara), $this->state->entityId(), $action, $data);
        $act('pass', ['yes' => 12, 'no' => 3]);
        $this->wait();
        self::assertSame([], $this->drafts(), 'Was im Parlament liegt, ist keine Nachricht.');
        $act('promulgate', ['effective' => \gmdate('Y-m-d', $this->w->clock->now() + $days * self::DAY)]);

        return $case->id;
    }

    private function wait(int $seconds = 900): void
    {
        $this->w->run(1, $seconds);
        $this->w->run(1);
    }

    /** @return list<string> */
    private function drafts(): array
    {
        return \array_map(static fn (array $d): string => $d['title'] . ' | ' . $d['summary'], $this->node->bulletin()->drafts($this->state));
    }

    public function testALawIsReportedWhenEnactedEffectiveAndRepealed(): void
    {
        $this->announce(false);
        $case = $this->law('Flaggengesetz', 5);
        $this->wait();
        self::assertCount(1, $this->drafts());
        self::assertStringContainsString('Flaggengesetz', $this->drafts()[0]);
        self::assertStringContainsString('Es gilt ab dem', $this->drafts()[0]);
        $browser = new Browser($this->node, $this->state, new TestSession('konto-clara'));
        $browser->get('nachrichten/entwuerfe');
        $browser->follow('#^nachrichten/entwuerfe/.#');
        $browser->submit('Veröffentlichen');
        $guest = new Browser($this->node, $this->state, new TestSession(null));
        $guest->open('nachrichten/' . $this->node->events()->list($this->state)[0]['id']);
        $guest->follow('#^register/.+/eintrag/#');
        self::assertStringContainsString('Die Flagge ist blau.', $guest->html);

        $this->wait(6 * self::DAY);
        self::assertCount(1, $this->drafts());
        self::assertMatchesRegularExpression('/in Kraft|gilt jetzt/', $this->drafts()[0]);
        // Mit der Aufhebung ist der Entwurf vom Inkrafttreten überholt.
        $this->node->cases()->act($this->state, $case, Actor::figure($this->clara), $this->state->entityId(), 'repeal', ['reason' => 'Neue Flagge']);
        $this->wait();
        self::assertCount(1, $this->drafts());
        self::assertMatchesRegularExpression('/aufgehoben/', $this->drafts()[0]);
        self::assertStringNotContainsString('Neue Flagge', $this->drafts()[0]);
        $this->wait(20 * self::DAY);
        $item = $this->node->registers()->bySource($this->node->registers()->bySlug($this->state, 'gesetzblatt')['id'], 'case:' . $case);
        $this->node->registers()->put($this->state, $item['register_id'], ['number' => $item['number'], 'title' => 'Altes Flaggengesetz', 'status' => 'ended', 'data' => $item['data'], 'effective_at' => (int)$item['effective_at']], $item['id']);
        $this->wait();
        self::assertSame([], $this->drafts(), 'Eine spätere Änderung am Eintrag ist keine neue Aufhebung.');
    }

    public function testNoSecondReportAndNothingFromAHiddenRegister(): void
    {
        // Das Gesetzblatt gibt neue Einträge selbst bekannt.
        $this->announce(true);
        $this->law('Hafengesetz', 0);
        $this->wait();
        self::assertSame([], $this->drafts());
        self::assertCount(1, $this->node->events()->list($this->state));

        $this->announce(false);
        $register = $this->node->registers()->bySlug($this->state, 'gesetzblatt');
        $this->node->registers()->update($this->state, $register['id'], $register['title'], '', false);
        $this->law('Geheimgesetz', 0);
        $this->wait();
        self::assertSame([], $this->drafts());
        // Sobald das Register öffentlich ist, entsteht der Entwurf. Wird es wieder verborgen, verfällt er.
        $this->node->registers()->update($this->state, $register['id'], $register['title'], '', true);
        $this->wait();
        self::assertCount(1, $this->drafts());
        $this->node->registers()->update($this->state, $register['id'], $register['title'], '', false);
        $this->wait();
        self::assertSame([], $this->drafts());
    }

    public function testAnAnnouncedTreatyReachesTheOtherSide(): void
    {
        $b = $this->w->node('sorben.example');
        $sorben = $this->w->state('', 'Sorben', $b);
        $this->w->connect($this->node, $this->state, $b, $sorben);
        $milan = self::chief($b, $sorben, 'Milan');
        $treaty = $this->node->cases()->open($this->state, Actor::figure($this->clara), 'treaty', $this->state->entityId(), ['party' => [$sorben->entityId()]], ['name' => 'Seevertrag', 'text' => 'Beide Seiten fischen friedlich.']);
        foreach (['agree', 'sign', 'ratify'] as $action) {
            $this->node->cases()->act($this->state, $treaty->id, Actor::figure($this->clara), $this->state->entityId(), $action);
            $this->w->run();
            $b->cases()->act($sorben, $treaty->id, Actor::figure($milan), $sorben->entityId(), $action);
            $this->w->run();
        }
        $this->wait();
        // Navaria hat den Vertrag im Gesetzblatt verkündet, dort braucht es keine zweite Meldung.
        self::assertSame([], $this->drafts());
        $drafts = \array_values(\array_filter($b->bulletin()->drafts($sorben), static fn (array $d): bool => $d['occasion'] === 'treaties'));
        self::assertCount(1, $drafts);
        self::assertStringContainsString('Seevertrag', $drafts[0]['title'] . $drafts[0]['summary']);
        self::assertStringContainsString('Navaria', $drafts[0]['title'] . $drafts[0]['summary']);
    }
}
