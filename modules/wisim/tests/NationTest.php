<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Num;
use MuLink\Identity\Actor;
use MuLink\WiSim\Sectors;

require_once __DIR__ . '/EconomyCase.php';

/** Eine ganze Volkswirtschaft mit einem Klick, die danach ohne Handarbeit läuft. */
final class NationTest extends EconomyCase
{
    /** @param array<string, mixed> $wish */
    private static function build(Country $c, array $wish = [], string $code = 'TAL', string $profile = 'balanced'): void
    {
        $nation = $c->wisim->nation();
        $nation->build($c->state, Actor::system('Test'), $wish + ['population' => 80000000, 'income' => '2000', 'vat' => '19', 'companies' => 1, 'growth' => '0', 'modes' => $nation->modes($c->state, $profile)], ['code' => $code, 'name' => $code]);
    }

    private function days(int $days): void
    {
        for ($i = 0; $i < $days; $i++) {
            $this->w->run(1, 86400);
        }
    }

    /** Was die Haushalte zuletzt zu wenig bekamen. @return array<string, float> Ware → gedeckter Anteil */
    private static function short(Country $c, float $below = 0.99): array
    {
        $short = [];
        foreach ($c->wisim->households()->demands($c->state) as $demand) {
            $share = (float)$demand['last_need'] > 0 ? (float)$demand['last_bought'] / (float)$demand['last_need'] : 1.0;
            if ($share < $below) {
                $short[$demand['target']] = \round($share, 2);
            }
        }

        return $short;
    }

    private static function see(string $html, string ...$texts): void
    {
        foreach ($texts as $text) {
            self::assertStringContainsString($text, \html_entity_decode(\strip_tags($html), \ENT_QUOTES | \ENT_HTML5));
        }
    }

    /** Genau so geht die Spielleitung vor: Größe nennen, Vorschau ansehen, aufbauen. Danach laufen 40 Tage von selbst. */
    public function testEightyMillionPeopleWithOneClick(): void
    {
        $c = $this->country('Navaria', 'manual');
        $page = $c->gameMaster();
        self::see($page->get('wirtschaft/land'), 'Land aufbauen', '1. Dein Land beschreiben');
        self::see($page->submit('Vorschau berechnen', ['einwohner' => '80 Mio.', 'einkommen' => '2.000']), '2. Vorschau', '80 Mio.', 'Landwirtschaft', 'Noch ist nichts angelegt');
        self::assertSame('', $c->asset());
        self::see($page->submit('Land aufbauen', ['name' => 'Taler', 'code' => 'TAL']), 'Dein Land ist aufgebaut', 'Die ersten Zahlen stehen hier nach dem ersten vollen Tag');
        self::assertCount(\count(Sectors::ALL), $c->wisim->nation()->data($c->state)['sectors']);

        $money = $c->wisim->currencies()->supply($c->state, $c->asset());
        $this->days(40);
        self::assertSame([], self::short($c));
        self::assertSound($c);
        self::assertAmount($money, $c->wisim->currencies()->supply($c->state, $c->asset()), 'Geldmenge');
        $today = $c->wisim->statistics()->series($c->state, 1)[0];
        self::assertEqualsWithDelta(100, (float)$today['priceIndex'], 3);
        self::assertEqualsWithDelta(36e6, (float)$today['jobs'], 2e6);
        $html = $page->get('wirtschaft/land');
        self::see($html, '80 Mio.', 'Alles da', 'wie geplant', 'Aufbau rückgängig machen');
        self::assertStringNotContainsString('gedeckt', $html);

        // Alle im Staat dürfen zusehen, umbauen darf nur die Spielleitung.
        $guest = $c->browser('Clara');
        self::see($guest->get('wirtschaft/land'), 'Branchen', '80 Mio.');
        self::assertStringNotContainsString('Aufbau rückgängig machen', $guest->html);
        $guest->post('wirtschaft/land', ['_form' => 'dismantle']);
        self::assertSame(403, $guest->page?->status);
        self::assertTrue($c->wisim->nation()->isBuilt($c->state));
    }

    public function testInputsAreCheckedBeforeAnythingHappens(): void
    {
        $c = $this->country('Navaria', 'manual');
        $page = $c->gameMaster();
        foreach ([[['einwohner' => '12'], '100 bis 2 Milliarden'], [['einwohner' => 'viele'], 'Einwohner'], [['einwohner' => '3 Mrd'], '100 bis 2 Milliarden'], [['einwohner' => '500', 'wachstum' => '900'], '-90 bis 100 Prozent'], [['einwohner' => '500', 'einkommen' => '0'], '']] as [$query, $text]) {
            $html = $page->get('wirtschaft/land', $query);
            self::see($html, '1. Dein Land beschreiben', $text);
            self::assertStringNotContainsString('2. Vorschau', $html);
        }
        foreach (['1.500' => '1.500', '80 Millionen' => '80 Mio.', '1,2 Mrd.' => '1,2 Mrd.', '250 Tsd' => '250.000'] as $input => $shown) {
            self::see($page->get('wirtschaft/land', ['einwohner' => $input]), '2. Vorschau', $shown);
        }
        $guest = $c->browser('Clara');
        $guest->get('wirtschaft/land');
        self::assertSame(403, $guest->page?->status);
        self::assertFalse($c->wisim->nation()->isBuilt($c->state));
    }

    /** Ein zweiter Klick legt nichts doppelt an. */
    public function testDoubleClickBuildsOnce(): void
    {
        $c = $this->country('Navaria', 'manual');
        self::build($c, ['population' => 5000]);
        $companies = \count($c->wisim->companies()->all($c->state));
        $money = $c->wisim->currencies()->supply($c->state, $c->asset());
        self::build($c, ['population' => 9000]);
        self::assertAmount($money, $c->wisim->currencies()->supply($c->state, $c->asset()));
        self::assertCount($companies, $c->wisim->companies()->all($c->state));
        self::assertSame(5000, (int)$c->wisim->depth()->setting($c->state, 'population'));
    }

    public function testVillageWithThreeFirmsPerSector(): void
    {
        $c = $this->country('Dorf', 'manual');
        self::build($c, ['population' => 1200, 'companies' => 3]);
        $this->days(25);
        self::assertSame([], self::short($c, 0.9));
        self::assertSound($c);
    }

    /** Die Bevölkerung wächst stark. Betriebe, Vorräte und Geld kommen mit. */
    public function testEconomyGrowsWithThePopulation(): void
    {
        $c = $this->country('Navaria', 'manual');
        self::build($c, ['population' => 1000000]);
        $this->days(5);
        $page = $c->gameMaster();
        $page->get('wirtschaft/land');
        self::see($page->submit('Speichern', ['population' => '1,5 Mio.', 'growth' => '100', 'support' => '1']), 'Die Angaben sind gespeichert', '1,5 Mio.', '100 % im Jahr');
        $this->days(30);
        $people = (int)$c->wisim->depth()->setting($c->state, 'population');
        self::assertEqualsWithDelta(1500000 * 2 ** (30 / 365), $people, 5000);
        self::assertSame([], self::short($c));
        self::assertEqualsWithDelta(0.45 * $people, (float)$c->wisim->statistics()->series($c->state, 1)[0]['jobs'], 0.05 * $people);
        self::assertSound($c);
    }

    /** Wer an einem Unternehmen aus dem Aufbau eine Regel oder einen Preis ändert, darf den Kreislauf dabei nicht zerstören. */
    public function testFormsKeepWhatTheBuilderSet(): void
    {
        $c = $this->country('Navaria', 'manual');
        self::build($c, ['population' => 20000]);
        $sector = $c->wisim->nation()->data($c->state)['sectors']['stahl'];
        $before = $c->wisim->companies()->find($c->state, $sector['firms'][0])['policy'];
        $offer = $c->wisim->market()->offers($c->state, ['sellers' => $sector['firms']])[0];
        $page = $c->gameMaster();
        $page->get("wirtschaft/unternehmen/{$sector['firms'][0]}/automatik");
        self::see($page->submit('Regeln speichern'), 'Die Regeln sind gespeichert');
        self::assertEquals($before, $c->wisim->companies()->find($c->state, $sector['firms'][0])['policy']);
        $page->get('wirtschaft/angebote/' . $offer['id']);
        self::see($page->submit('Speichern und anbieten'), 'steht am Markt');
        $after = $c->wisim->market()->find($c->state, $offer['id']);
        foreach (['price', 'price_base', 'price_min', 'price_max', 'target_days', 'mode', 'export'] as $field) {
            self::assertEquals($offer[$field], $after[$field], $field);
        }
    }

    /** Eine Firma von Spielern bietet Brot billiger an und bekommt Kundschaft. */
    public function testPlayersCompeteInTheSameMarket(): void
    {
        $c = $this->country('Navaria', 'manual');
        self::build($c, ['population' => 20000]);
        $this->days(6);
        $sector = $c->wisim->nation()->data($c->state)['sectors']['lebensmittel'] ?? $c->wisim->nation()->data($c->state)['sectors'][\array_key_first(Sectors::ALL)];
        $bakery = $c->company('Claras Hofladen', $c->figure('Clara'), true);
        $c->wisim->stock()->move($c->state, 'anfang', $bakery->id, $sector['good'], '5000', ['text' => 'Anfangsbestand']);
        $c->wisim->market()->save($c->state, $bakery->id, $sector['good'], ['price' => Num::plain(Num::round(Num::of($sector['price'])->multipliedBy('0.8'), 2)), 'asset' => $c->asset(), 'export' => false, 'active' => true]);
        $this->days(3);
        self::assertGreaterThan(0, (float)$c->balance($c->wisim->ledger()->primary($c->state, $bakery->id)));
        self::assertLessThan(5000, (float)$c->stock($bakery, $sector['good']));
        self::assertSame([], self::short($c));
        self::assertSound($c);
    }

    public function testSectorsCanBeSwitchedAndTheWholeDismantled(): void
    {
        $c = $this->country('Navaria', 'manual');
        $clara = $c->figure('Clara');
        self::build($c, ['population' => 50000]);
        $own = $c->company('Claras Laden', $clara, true);
        $this->days(4);
        $page = $c->gameMaster();
        $page->get('wirtschaft/land');
        self::see($page->submit('Branchen umstellen', ['art_stahl' => 'export', 'art_rohoel' => 'import']), 'Die Branchen sind umgestellt', 'Ausfuhr', 'Einfuhr');
        $sectors = $c->wisim->nation()->data($c->state)['sectors'];
        self::assertSame(['export', 'import'], [$sectors['stahl']['mode'], $sectors['rohoel']['mode']]);
        // Ohne Partner stellt die heimische Reserve das Öl her.
        $this->days(20);
        self::assertSame([], self::short($c));
        self::see($page->get('wirtschaft/land'), 'Rohöl');

        $money = $c->wisim->currencies()->supply($c->state, $c->asset());
        self::see($page->submit('Aufbau auflösen'), 'Der Aufbau ist aufgelöst', '1. Dein Land beschreiben');
        self::assertSame([$own->id], \array_values(\array_map(static fn (array $x): string => $x['entity_id'], $c->wisim->companies()->all($c->state))));
        self::assertAmount($money, $c->wisim->currencies()->supply($c->state, $c->asset()));
        self::assertSound($c);
        self::build($c, ['population' => 60000]);
        $this->days(3);
        self::assertSame([], self::short($c));
        self::assertSound($c);
    }

    /** Der Staat verkauft einen Betrieb. Danach gehört er einer Figur und bleibt auch ohne den Aufbau bestehen. */
    public function testSoldCompaniesSurviveTheDismantling(): void
    {
        $c = $this->country('Navaria', 'manual');
        self::build($c, ['population' => 50000]);
        $this->days(2);
        $sector = $c->wisim->nation()->data($c->state)['sectors']['lebensmittel'];
        $c->wisim->companies()->transferShares($c->state, $sector['firms'][0], $c->state->entityId(), $c->figure('Clara')->id, 1000, 'verkauf');
        $page = $c->gameMaster();
        self::see($page->get('wirtschaft/land'), 'gehören noch ganz dem Staat');
        self::see($page->submit('Aufbau auflösen'), 'Der Aufbau ist aufgelöst');
        self::assertSame([$sector['firms'][0]], \array_column($c->wisim->companies()->all($c->state), 'entity_id'));
        self::assertSame([$sector['good']], \array_column($c->wisim->households()->demands($c->state), 'target'));
        self::assertNotSame('0', (string)$c->balance($c->wisim->ledger()->primary($c->state, $sector['firms'][0])));
        $this->days(2);
        self::assertSame([], self::short($c));
        self::assertSound($c);
    }

    /** Ein Industriestaat kauft Öl in einem Rohstoffstaat, ohne dass jemand eine Bestellung schreibt. */
    public function testTwoNationsTradeByThemselves(): void
    {
        $a = $this->country('Navaria', 'manual');
        $b = $this->country('Solterra', 'manual');
        $this->connect($a, $b);
        self::build($b, ['population' => 40000000, 'income' => '900'], 'KRN', 'resources');
        $this->w->run(4, 60);
        self::build($a, [], 'TAL', 'industrial');
        $this->w->run(4, 60);
        self::assertSame('import', $a->wisim->nation()->data($a->state)['sectors']['rohoel']['mode']);

        // Ohne Kurs geht nichts. Die Seite schlägt einen nach Kaufkraft vor.
        $page = $a->gameMaster();
        self::see($page->get('wirtschaft/land'), 'Wechselkurse', 'Fehlt', 'Übernehmen');
        self::see($page->submit('Übernehmen'), 'Der Kurs gilt ab sofort');
        self::assertNotNull($a->wisim->currencies()->rate($a->state, $b->asset(), $a->asset()));
        for ($day = 0; $day < 12; $day++) {
            $this->w->run(1, 86400 - 360);
            $this->w->run(6, 60);
        }
        $paid = \array_filter($a->cases('trade.invoice'), static fn ($i): bool => $i->status === 'paid');
        self::assertNotSame([], $paid);
        self::assertGreaterThan(0, (float)$a->wisim->statistics()->series($a->state, 1)[0]['imports']);
        self::assertSame([], self::short($a));
        self::assertSame([], self::short($b));
        self::assertSound($a, $b);
    }

    /** Die Leute kaufen auf einmal mehr. Die Betriebe schaffen das, also bleibt der Preis, und das Lager wächst mit. */
    public function testHigherSalesRaiseTheStockInsteadOfThePrice(): void
    {
        $c = $this->country('Navaria', 'manual');
        self::build($c);
        $good = $c->wisim->nation()->data($c->state)['sectors']['haushaltswaren'];
        $offer = static fn (): array => $c->wisim->market()->offers($c->state, ['sellers' => $good['firms']])[0];
        $plant = static fn (): array => $c->wisim->production()->plants($c->state, $good['firms'])[0];
        [$price, $limit] = [(float)$offer()['price'], (float)$plant()['stock_limit']];
        $demand = $c->node->db->one('SELECT * FROM {wisim_demand} WHERE state_id = ? AND target = ?', [$c->state->id, $good['good']]);
        $c->node->db->update('wisim_demand', ['per_capita' => (string)Num::of($demand['per_capita'])->multipliedBy('1.15')], ['state_id' => $c->state->id, 'id' => $demand['id']]);
        $this->days(36);
        self::assertEqualsWithDelta(1.15, (float)$plant()['stock_limit'] / $limit, 0.02);
        self::assertLessThan(1.05, (float)$offer()['price'] / $price);
        self::assertSame([], self::short($c));

        // Geht der Absatz zurück, schrumpft auch das Lager wieder auf den Plan.
        $c->node->db->update('wisim_demand', ['per_capita' => $demand['per_capita']], ['state_id' => $c->state->id, 'id' => $demand['id']]);
        $this->days(14);
        self::assertEqualsWithDelta(1, (float)$plant()['stock_limit'] / $limit, 0.02);
        self::assertSound($c);
    }

    /**
     * Winzige Betriebe brauchen am Tag Strom für weniger als einen Cent und verkaufen selten ein Hundertstel einer Maschine.
     *
     * @dataProvider tinyCountries
     */
    public function testTinyCountriesKeepRunning(int $people, string $income): void
    {
        $c = $this->country('Navaria', 'manual');
        self::build($c, ['population' => $people, 'income' => $income]);
        $this->days(45);
        foreach ($c->wisim->production()->plants($c->state) as $plant) {
            self::assertStringNotContainsString('Es fehlt', (string)$plant['note'], $plant['name']);
            self::assertStringNotContainsString('reicht nicht', (string)$plant['note'], $plant['name']);
        }
        self::assertSame([], self::short($c, 0.8));
        self::assertSound($c);
    }

    /** @return iterable<string, array{int, string}> */
    public static function tinyCountries(): iterable
    {
        yield '800 people with an income of 1' => [800, '1'];
        yield '100 people with an income of 2000' => [100, '2000'];
    }
}
