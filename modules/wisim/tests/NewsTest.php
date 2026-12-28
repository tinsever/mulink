<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Identity\Actor;

require_once __DIR__ . '/EconomyCase.php';

/** Landesnachrichten der Wirtschaft nennen Zahlen und Waren, aber keine Firma und keinen Grund aus einem Betrieb. */
final class NewsTest extends EconomyCase
{
    private Country $c;

    private string $bread;

    private string $bakery;

    /** Land mit einer Bäckerei, die nur ihren Vorrat verkauft. */
    private function build(string $stock): void
    {
        // Der Wochenbericht hängt am Wochentag, deshalb beginnt jeder Test an einem Montag um zwölf.
        $this->w->clock->advance((int)\strtotime('next monday 12:00 UTC', $this->w->clock->now()) - $this->w->clock->now());
        $this->c = $c = $this->country('Navaria', 'full', 'TAL');
        $wisim = $c->wisim;
        $bakery = $c->company('Bäckerei Sonnenau', $c->figure('Clara'), true);
        $c->account($bakery, '5000');
        $wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $wisim->households()->account($c->state)->number, '500000', 'Startgeld');
        $this->bakery = $bakery->id;
        $this->bread = $wisim->goods()->create($c->state, 'Brot', 'Laib', 'food');
        $wisim->market()->save($c->state, $bakery->id, $this->bread, ['price' => '3', 'asset' => $c->asset(), 'active' => true]);
        $wisim->stock()->move($c->state, 'start', $bakery->id, $this->bread, $stock, ['kind' => 'inventory', 'text' => 'Anfang']);
        $wisim->depth()->save($c->state, ['population' => 1000]);
        $wisim->households()->saveDemand($c->state, 'good', $this->bread, '0.1');
        $c->node->bulletin()->save($c->state, ['offices' => 'off'], 5, 'public');
        $this->w->run();
    }

    private function days(int $days): void
    {
        $this->w->run($days * 2, 43200);
    }

    /** @return list<array<string, mixed>> */
    private function drafts(string $occasion): array
    {
        return \array_values(\array_filter(\iterator_to_array($this->c->node->bulletin()->eachDraft($this->c->state, null, 100), false), static fn (array $d): bool => $d['occasion'] === $occasion));
    }

    public function testWeeklyReportComparesWithTheWeekBefore(): void
    {
        $this->build('100000');
        $this->days(9);
        $first = $this->drafts('economy-week');
        self::assertCount(1, $first, 'Jede Woche ergibt einen Bericht, nicht jeder Lauf.');
        $this->days(7);
        $drafts = $this->drafts('economy-week');
        self::assertCount(1, $drafts, 'Der neue Bericht löst den alten Entwurf ab.');
        self::assertNotSame($first[0]['id'], $drafts[0]['id']);
        self::assertStringNotContainsString('Ausfuhr', $drafts[0]['body'], 'Was es nicht gab, steht nicht im Bericht.');
        self::assertStringContainsString('- Umsatz: 2.100 TAL', $drafts[0]['body']);
        self::assertStringContainsString('2.100 TAL', $drafts[0]['title'] . $drafts[0]['summary']);
        self::assertStringNotContainsString('Sonnenau', \implode(' ', [$drafts[0]['title'], $drafts[0]['summary'], $drafts[0]['body']]));
        $this->days(7);
        $drafts = $this->drafts('economy-week');
        self::assertStringContainsString('fast genau so viel wie in der Woche davor', $drafts[0]['summary']);
        self::assertStringContainsString('(unverändert)', $drafts[0]['body']);

        $gm = $this->c->gameMaster();
        $gm->get('nachrichten/entwuerfe/' . $drafts[0]['id']);
        $gm->submit('Veröffentlichen');
        self::assertContains('wirtschaft/statistik', $gm->links());

        // Wer seine Statistik nicht veröffentlicht, bekommt auch keinen Bericht.
        $this->c->wisim->depth()->save($this->c->state, ['publishStatistics' => 'never']);
        $this->days(7);
        self::assertSame([], $this->drafts('economy-week'));
    }

    public function testAShortageIsReportedOnceWithoutCompanyDetails(): void
    {
        $this->build('250');
        $this->days(4);
        self::assertSame([], $this->drafts('economy-shortage'));
        $this->days(3);
        $drafts = $this->drafts('economy-shortage');
        self::assertCount(1, $drafts);
        self::assertStringContainsString('Brot', $drafts[0]['title']);
        $text = \implode(' ', [$drafts[0]['title'], $drafts[0]['summary'], $drafts[0]['body'], \json_encode($drafts[0]['data'])]);
        self::assertStringContainsString('nicht zu bekommen', $text);
        self::assertStringNotContainsString('Sonnenau', $text);
        $this->days(2);
        self::assertSame([$drafts[0]['id']], \array_column($this->drafts('economy-shortage'), 'id'));

        // Gibt es wieder Brot, ist der Entwurf überholt.
        $this->c->wisim->stock()->move($this->c->state, 'nachschub', $this->bakery, $this->bread, '10000', ['kind' => 'inventory', 'text' => 'Lieferung']);
        $this->days(2);
        self::assertSame([], $this->drafts('economy-shortage'));
        self::assertSame([], \array_filter($this->c->node->events()->list($this->c->state), static fn (array $e): bool => $e['topic'] === 'news.article'));
    }
}
