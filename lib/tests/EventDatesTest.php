<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Termine tragen die Felder der Spezifikation. Ältere eigene Termine bleiben lesbar. */
final class EventDatesTest extends TestCase
{
    private Node $node;

    private State $state;

    private Entity $office;

    private Browser $clara;

    protected function setUp(): void
    {
        $w = new World();
        $this->node = $w->node('navaria.example');
        $this->state = $w->state('', 'Navaria', $this->node);
        $this->office = World::office($this->node, $this->state, 'Festamt', 'Leitung', World::figure($this->node, $this->state, 'Clara'), ['events.publish']);
        $this->clara = new Browser($this->node, $this->state, new TestSession('konto-clara'));
    }

    /** @param array<string, mixed> $data */
    private function page(array $data): string
    {
        $id = $this->node->events()->publish($this->state, Actor::system(), $this->office, 'news.event', 'Sommerfest', '', $data);
        $html = $this->clara->get('nachrichten/' . $id);
        self::assertSame(200, $this->clara->page?->status, $html);

        return \trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $html))));
    }

    public function testFormWritesTheFieldsOfTheSpecification(): void
    {
        $this->clara->get('nachrichten/neu');
        $form = ['source' => $this->office->id, 'topic' => 'news.event', 'title' => 'Sommerfest', 'start' => '2027-07-10T18:00', 'place' => '0'];
        $this->clara->submit('Veröffentlichen', $form + ['end' => '2027-07-10T17:00']);
        self::assertSame(422, $this->clara->page?->status);
        self::assertStringContainsString('Das Ende liegt vor dem Beginn.', $this->clara->html);
        $this->clara->submit('Veröffentlichen', ['end' => '2027-07-10T23:00']);
        self::assertSame(
            ['endsAt' => '2027-07-10T21:00:00Z', 'place' => '0', 'startsAt' => '2027-07-10T16:00:00Z'],
            self::sorted($this->node->events()->find($this->state, ['topic' => 'news.event'])['data'])
        );
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function sorted(array $data): array
    {
        \ksort($data);

        return $data;
    }

    public function testOldAndForeignDatesAreShown(): void
    {
        $new = $this->page(['startsAt' => '2027-07-10T16:00:00Z', 'endsAt' => '2027-07-10T21:00:00Z', 'place' => 'Marktplatz']);
        $old = $this->page(['start' => '2027-07-10T16:00:00Z', 'end' => '2027-07-10T21:00:00Z', 'place' => 'Marktplatz']);
        foreach ([$new, $old] as $text) {
            self::assertStringContainsString('Beginn 10.07.2027, 18:00', $text);
            self::assertStringContainsString('Ende 10.07.2027, 23:00', $text);
            self::assertStringContainsString('Ort Marktplatz', $text);
        }
        self::assertStringContainsString('Beginn 10.07.2027', $this->page(['startsAt' => '2027-07-10']));
    }

    public function testMalformedDatesDoNotBreakThePage(): void
    {
        $text = $this->page(['startsAt' => ['morgen'], 'endsAt' => 'übermorgen', 'place' => 7]);
        self::assertStringNotContainsString('Beginn', $text);
        self::assertStringNotContainsString('Ende', $text);
        self::assertStringNotContainsString('1970', $text);
    }
}
