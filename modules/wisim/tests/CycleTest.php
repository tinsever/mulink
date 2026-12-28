<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Num;
use MuLink\Identity\Entity;
use MuLink\WiSim\Depth;

require_once __DIR__ . '/EconomyCase.php';

/** Automatischer Kreislauf, Nachholen versäumter Tage und Wechsel der Tiefe. */
final class CycleTest extends EconomyCase
{
    /** @return array{Entity, Entity, string, string} Hof, Brauerei, Gerste, Bier */
    private function economy(Country $c): array
    {
        $clara = $c->figure('Clara');
        $wisim = $c->wisim;
        $farm = $c->company('Hof Lindental', $clara, true);
        $brewery = $c->company('Brauerei Navaria', $clara, true);
        $c->account($clara);
        $c->account($farm, '2000');
        $c->account($brewery, '5000');
        $households = $wisim->households()->account($c->state);
        $wisim->currencies()->issue($c->state, \MuLink\Identity\Actor::system(), $c->asset(), $households->number, '20000', 'Startgeld');
        $barley = $wisim->goods()->create($c->state, 'Gerste', 'Sack', 'raw-materials');
        $beer = $wisim->goods()->create($c->state, 'Bier', 'Kiste', 'beverages');
        $wisim->customs()->setRule($c->state, 'vat', '', '', '19');
        $wisim->customs()->setRule($c->state, 'vat', 'raw-materials', '', '7');

        $grow = $wisim->production()->saveRecipe($c->state, null, 'Gerste anbauen', [], [['good' => $barley, 'quantity' => '10']], 24, '30');
        $brew = $wisim->production()->saveRecipe($c->state, null, 'Bier brauen', [['good' => $barley, 'quantity' => '2']], [['good' => $beer, 'quantity' => '5']], 12, '20');
        $wisim->production()->savePlant($c->state, null, $farm->id, ['name' => 'Feld', 'recipe' => $grow, 'capacity' => 4, 'auto' => true, 'stockLimit' => '200']);
        $wisim->production()->savePlant($c->state, null, $brewery->id, ['name' => 'Sudhaus', 'recipe' => $brew, 'capacity' => 10, 'auto' => true, 'stockLimit' => '300']);
        $wisim->market()->save($c->state, $farm->id, $barley, ['price' => '6', 'asset' => $c->asset(), 'export' => false, 'active' => true]);
        $wisim->market()->save($c->state, $brewery->id, $beer, ['price' => '9', 'asset' => $c->asset(), 'mode' => 'stock', 'priceMin' => '7', 'priceMax' => '14', 'targetDays' => 5, 'export' => true, 'active' => true]);
        $wisim->companies()->setPolicy($c->state, $farm->id, ['acceptOrders' => true, 'acceptMax' => '5000', 'invoice' => true, 'shipWhen' => 'paid', 'payoutPercent' => '10', 'payoutReserve' => '1500']);
        $wisim->companies()->setPolicy($c->state, $brewery->id, ['receive' => true, 'pay' => true, 'payMax' => '2000', 'payoutPercent' => '10', 'payoutReserve' => '3000']);
        $wisim->automation()->saveReorder($c->state, $brewery->id, $wisim->market()->listing($c->state, ['seller' => $farm->id])[0], '30', '40', '8');
        $wisim->households()->saveDemand($c->state, 'good', $beer, '0.02');
        $wisim->depth()->save($c->state, ['population' => 2000, 'publicSpending' => '50']);

        return [$farm, $brewery, $barley, $beer];
    }

    public function testThirtyDaysKeepMoneyAndGoodsMoving(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        [$farm, $brewery, $barley, $beer] = $this->economy($c);
        for ($day = 1; $day <= 31; $day++) {
            // Der Hintergrundlauf kommt viermal am Tag vorbei.
            $this->w->run(4, 21600);
            self::assertSound($c);
        }
        $series = $c->wisim->statistics()->series($c->state, 40);
        self::assertGreaterThanOrEqual(30, \count($series));
        $late = \array_slice($series, -10);
        foreach ($late as $row) {
            self::assertTrue(Num::of($row['retail'])->isPositive(), "Am {$row['day']} hat niemand eingekauft: " . \json_encode($row));
            self::assertSame('27000', $row['moneySupply']);
        }
        self::assertGreaterThan(0, Num::float(Num::plain(Num::sum(\array_column($late, 'taxes')))));
        self::assertGreaterThan(0, Num::float(Num::plain(Num::sum(\array_column($late, 'valueAdded')))));

        // Alles Geld ist noch da, nur anders verteilt.
        $sum = Num::sum(\array_column($c->node->db->all("SELECT b.amount FROM {bank_balance} b JOIN {bank_account} a ON a.state_id = b.state_id AND a.number = b.account WHERE a.kind <> 'issue' AND b.asset = ?", [$c->asset()]), 'amount'));
        self::assertAmount('27000', (string)$sum);
        self::assertNoHolds($c);

        // Bestellungen zwischen den Firmen liefen von selbst durch.
        $orders = $c->cases('trade.order');
        self::assertGreaterThan(3, \count($orders));
        self::assertGreaterThan(2, \count(\array_filter($orders, static fn ($o): bool => $o->status === 'completed')));
        self::assertSame([], \array_filter($c->cases('trade.invoice'), static fn ($i): bool => !\in_array($i->status, ['paid', 'issued'], true)));

        // Ware: Anfang null, dazu alles Hergestellte, weg alles Verbrauchte und Verkaufte.
        foreach ([[$farm, $barley], [$brewery, $barley], [$brewery, $beer]] as [$holder, $good]) {
            $moves = \array_column($c->node->db->all('SELECT quantity FROM {wisim_movement} WHERE holder_id = ? AND good_id = ?', [$holder->id, $good]), 'quantity');
            self::assertAmount((string)Num::sum($moves), $c->stock($holder, $good));
            self::assertFalse(Num::of($c->stock($holder, $good))->isNegative());
        }
        // Der Preis hat sich in seinen Grenzen bewegt.
        $offer = $c->wisim->market()->offers($c->state, ['sellers' => [$brewery->id]])[0];
        $prices = \array_column($c->wisim->market()->priceHistory($c->state, $offer['id']), 'price');
        self::assertGreaterThan(1, \count(\array_unique($prices)));
        self::assertGreaterThanOrEqual(7, (float)\min($prices));
        self::assertLessThanOrEqual(14, (float)\max($prices));
        self::assertSame([], $this->w->errors);
    }

    public function testMissedDaysAreCaughtUpOnce(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        $this->economy($c);
        $this->w->run(2);
        $this->w->clock->advance(3 * 86400);
        $this->w->run(3);
        $days = \array_column($c->wisim->statistics()->series($c->state, 40), 'day');
        self::assertCount(3, $days);
        // Tägliche Buchungen tragen den Tag im Schlüssel und kommen je Tag und Firma genau einmal vor.
        foreach ($days as $day) {
            self::assertCount(2, $c->node->db->all('SELECT id FROM {bank_transaction} WHERE posting_key LIKE ?', ["payout:{$day}:%"]), $day);
        }
        $runs = $c->wisim->production()->runs($c->state, null, false, 100);
        self::assertGreaterThanOrEqual(3, \count(\array_filter($runs, static fn (array $r): bool => $r['plant_name'] === 'Feld')));
        $before = $c->node->db->value('SELECT COUNT(*) FROM {bank_transaction}');
        $this->w->run(3);
        self::assertSame($before, $c->node->db->value('SELECT COUNT(*) FROM {bank_transaction}'), 'Ein zweiter Lauf am selben Tag ändert nichts.');

        // Nach langem Stillstand holt der Lauf höchstens die eingestellten Tage nach.
        $this->w->clock->advance(60 * 86400);
        $this->w->run(2);
        self::assertCount(3 + 7, $c->wisim->statistics()->series($c->state, 100));
        self::assertSound($c);
    }

    public function testDepthChangesAndBackKeepsEverything(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        [$farm, $brewery, $barley, $beer] = $this->economy($c);
        $this->w->run(12, 21600);
        $clara = $c->browser('Clara');
        $gm = $c->gameMaster();
        $accounts = $c->wisim->ledger()->accounts($c->state);
        $stock = $c->stock($brewery, $beer);
        $money = $c->balance($c->wisim->ledger()->primary($c->state, $brewery->id));

        $gm->get('wirtschaft/einstellungen');
        $gm->submit('Tiefe übernehmen', ['preset' => 'manual']);
        self::assertStringContainsString('Die Simulationstiefe ist jetzt: Von Hand', $gm->html);
        self::assertSame([], $c->wisim->depth()->areas($c->state));

        // Angefangene Läufe enden noch, neue beginnen nicht. Niemand kauft und niemand zahlt mehr.
        $this->w->run(8, 21600);
        self::assertSame([], $c->wisim->production()->runs($c->state, null, true));
        $transactions = $c->node->db->value('SELECT COUNT(*) FROM {bank_transaction}');
        $this->w->run(8, 21600);
        self::assertSame($transactions, $c->node->db->value('SELECT COUNT(*) FROM {bank_transaction}'));
        self::assertCount(\count($accounts), $c->wisim->ledger()->accounts($c->state));

        // Von Hand läuft derselbe Handel weiter: bestellen, bestätigen, liefern, bezahlt melden.
        $order = $c->wisim->market()->order($c->state, Country::actor($c->node->entities()->byName($c->state, 'clara')), $c->node->entities()->byName($c->state, 'clara')->id, $c->wisim->market()->listing($c->state, ['seller' => $brewery->id])[0], '5');
        $clara->get('wirtschaft/bestellungen/' . $order->id);
        $clara->submit('Bestellung bestätigen');
        $clara->submit('Versand melden');
        $clara->submit('Eingang bestätigen');
        self::assertContains($c->case($order->id)->status, ['in_delivery', 'completed']);
        $held = $c->stock($brewery, $beer);
        foreach (['wirtschaft', 'wirtschaft/lager', 'bank/konten', 'wirtschaft/produktion', 'wirtschaft/statistik', 'wirtschaft/zoll'] as $path) {
            self::assertStringNotContainsString('Fehler', (string)\strip_tags($clara->get($path)), $path);
            self::assertSame(200, $clara->page->status, $path);
        }

        // Zurück in den Kreislauf: Bestände und Konten sind da, es geht weiter.
        $gm->get('wirtschaft/einstellungen');
        $gm->submit('Tiefe übernehmen', ['preset' => 'full']);
        self::assertStringContainsString('Eine Inventur', $gm->html);
        self::assertSame($held, $c->stock($brewery, $beer));
        $this->w->run(8, 21600);
        self::assertGreaterThan($transactions, $c->node->db->value('SELECT COUNT(*) FROM {bank_transaction}'));
        self::assertSound($c);

        // Einzelne Bereiche: Produktion ohne Lager ergibt keinen Sinn und wird erklärt.
        $gm->get('wirtschaft/einstellungen');
        $gm->submit('Auswahl übernehmen', ['area_stock' => '', 'area_production' => '1']);
        self::assertStringContainsString('Die Produktion braucht das Lager', $gm->html);
        $gm->get('wirtschaft/einstellungen');
        $gm->submit('Auswahl übernehmen', ['area_automation' => '', 'area_production' => '', 'area_taxes' => '']);
        self::assertStringContainsString('Eigene Auswahl', $gm->html);
        self::assertSame(['accounts', 'stock'], $c->wisim->depth()->areas($c->state));
        self::assertNotSame('', $stock . $money . $barley . $farm->id);
        self::assertSame(null, Depth::presetOf(['accounts', 'stock']));
    }
}
