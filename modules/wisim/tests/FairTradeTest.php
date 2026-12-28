<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;

require_once __DIR__ . '/EconomyCase.php';

/** Zoll, Umsatzsteuer und Preise lassen sich nicht durch fehlende oder unsinnige Angaben umgehen. */
final class FairTradeTest extends EconomyCase
{
    /** Claras Kaufhaus bestellt bei Rudi in Marodien, ohne dass die Bestellung einen Preis nennt. @return array{Country, Country, Entity, Entity, CaseFile} */
    private function unpriced(string $partner = 'manual'): array
    {
        $na = $this->country('Navaria', 'stock', 'NAD');
        $ma = $this->country('Marodien', $partner);
        $this->connect($na, $ma);
        $na->wisim->customs()->setRule($na->state, 'import', '', '', '50');
        $shop = $na->company('Kaufhaus', $na->figure('Clara'), true);
        $na->account($shop, '1000');
        $rudi = $ma->figure('Rudi');
        $na->meet($rudi);
        $order = $na->open('trade.order', $shop, ['buyer' => [$shop->id], 'seller' => [$rudi->id]], ['items' => [['name' => 'Seide', 'quantity' => '10', 'unit' => 'Ballen'], ['name' => 'Garn', 'quantity' => '4', 'unit' => 'Rolle', 'unitPrice' => $na->money('5')]]]);
        $this->w->run();
        $ma->act($order->id, $rudi, 'confirm');
        $this->w->run();

        return [$na, $ma, $shop, $rudi, $order];
    }

    private function deliver(Country $na, Country $ma, Entity $shop, Entity $rudi, CaseFile $order, string $note, string $silk, string $yarn = '0'): void
    {
        $moved = \array_values(\array_filter([['position' => 1, 'quantity' => $silk], ['position' => 2, 'quantity' => $yarn]], static fn (array $m): bool => $m['quantity'] !== '0'));
        $ma->act($order->id, $rudi, 'ship', ['deliveryNote' => $note, 'shipped' => $moved]);
        $this->w->run();
        $na->act($order->id, $shop, 'receive', ['deliveryNote' => $note, 'received' => $moved]);
        $this->w->run(2);
    }

    private function bill(Country $na, Country $ma, Entity $shop, Entity $rudi, CaseFile $order, array $item, string $number = 'R1'): void
    {
        $ma->open('trade.invoice', $rudi, ['recipient' => [$shop->id]], ['number' => $number, 'order' => $order->id, 'items' => [$item + ['quantity' => '10', 'unit' => 'Ballen', 'unitPrice' => $na->money('10')]]], ['related' => $order->id]);
        $this->w->run(2);
    }

    private static function duty(Country $c): string
    {
        return Num::plain(Num::sum(\array_column($c->wisim->customs()->levies($c->state), 'amount')));
    }

    private static function sold(Country $c): string
    {
        return Num::plain(Num::sum(\array_column($c->node->db->all('SELECT net FROM {wisim_sale} WHERE state_id = ?', [$c->state->id]), 'net')));
    }

    /** Der Zoll kommt mit der Rechnung, auch wenn sie die Position nur beim Namen nennt. */
    public function testDutyFollowsWhenThePriceComesWithTheInvoice(): void
    {
        [$na, $ma, $shop, $rudi, $order] = $this->unpriced('stock');
        $ma->wisim->customs()->setRule($ma->state, 'export', '', '', '10');
        foreach ([1, 2] as $position) {
            $ma->wisim->stock()->move($ma->state, 'start' . $position, $rudi->id, $ma->wisim->trade()->good($ma->state, $ma->case($order->id), $position), '10', ['text' => 'Anfang']);
        }
        $this->deliver($na, $ma, $shop, $rudi, $order, 'L1', '6', '4');
        self::assertAmount('10', self::duty($na), 'Garn für 20');
        self::assertAmount('2', self::duty($ma), 'Ausfuhr von Garn für 20');
        self::assertAmount('20', self::sold($na));
        self::assertStringContainsString('Einfuhr ohne Preis', $na->notices());

        $this->bill($na, $ma, $shop, $rudi, $order, ['name' => 'Seide']);
        self::assertAmount('40', self::duty($na), 'dazu 6 Ballen Seide für 60');
        self::assertAmount('8', self::duty($ma));
        self::assertAmount('80', self::sold($na));
        self::assertAmount('80', self::sold($ma));

        // Der Rest kommt, wenn der Preis schon bekannt ist. Eine zweite Rechnung ändert nichts.
        $this->deliver($na, $ma, $shop, $rudi, $order, 'L2', '4');
        self::assertAmount('60', self::duty($na));
        $this->bill($na, $ma, $shop, $rudi, $order, ['position' => 1, 'name' => 'Seide', 'quantity' => '1'], 'R2');
        self::assertAmount('60', self::duty($na));
        self::assertAmount('12', self::duty($ma));
        self::assertAmount('120', self::sold($na));
    }

    public function testTaxOfficeLearnsAboutTooLittleVat(): void
    {
        $c = $this->country('Navaria', 'stock', 'NAD');
        $c->wisim->customs()->setRule($c->state, 'vat', '', '', '19');
        $c->wisim->customs()->setRule($c->state, 'vat', 'food', '', '7');
        $milan = $c->figure('Milan');
        $shop = $c->company('Laden', $milan, true);
        $c->wisim->goods()->create($c->state, 'Tisch', 'Stück', 'furniture');
        $office = $c->node->authority()->createPosition($c->state, $c->node->entities()->local($c->state->entityId()), 'Finanzamt', ['wisim.customs']);
        $c->node->authority()->appoint($c->state, $office, $c->figure('Nora'), Actor::system());
        $issue = fn (array $item) => $c->wisim->invoices()->issueTo($c->state, Actor::figure($milan), $shop->id, $c->figure('Clara')->id, [$item + ['quantity' => '1', 'unit' => 'Stück', 'unitPrice' => $c->money('100')]]);
        $issue(['name' => 'Tisch']);
        $issue(['name' => 'Kuchen', 'category' => 'food', 'taxRate' => '7']);
        $this->w->run();
        self::assertStringNotContainsString('Umsatzsteuer', $c->notices('konto-nora'));
        // Die falsche Warengruppe hilft nicht, wenn der Katalog die Ware kennt.
        $issue(['name' => 'Tisch', 'category' => 'food', 'taxRate' => '7']);
        $this->w->run();
        self::assertStringContainsString('Zu wenig Umsatzsteuer berechnet', $c->notices('konto-nora'));
        self::assertSame('', \trim($c->notices()));
    }

    /** @return array{Country, Entity, \MuLink\Bank\Account, string} */
    private function village(string $money): array
    {
        $c = $this->country('Navaria', 'full', 'NAD');
        $shop = $c->company('Claras Laden', $c->figure('Clara'), true);
        $households = $c->wisim->households()->setUp($c->state, $c->bank()->id);
        $c->wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $households->number, $money, 'Start');
        $c->wisim->depth()->save($c->state, ['population' => 1000, 'publicSpending' => '0']);
        $bread = $c->wisim->goods()->create($c->state, 'Brot', 'kg', 'food');
        $c->wisim->stock()->move($c->state, 'start', $shop->id, $bread, '5000', ['text' => 'Anfang']);

        return [$c, $shop, $households, $bread];
    }

    public function testHouseholdsRefuseFantasyPrices(): void
    {
        [$c, $shop, $households, $bread] = $this->village('100000');
        $price = fn (string $price) => $c->wisim->market()->save($c->state, $shop->id, $bread, ['price' => $price, 'asset' => $c->asset()]);
        $c->wisim->households()->saveDemand($c->state, 'category', 'food', '0.1');
        $price('50000');
        $this->w->run(2, 86400);
        self::assertAmount('100000', $c->balance($households));

        // Zum normalen Preis kaufen sie, danach höchstens zum Dreifachen.
        $price('2');
        $this->w->run(1, 86400);
        self::assertAmount('99800', $c->balance($households));
        $price('6.01');
        $this->w->run(1, 86400);
        self::assertAmount('99800', $c->balance($households));
        $price('6');
        $this->w->run(1, 86400);
        self::assertAmount('99200', $c->balance($households));

        // Ein eingetragener Höchstpreis geht vor.
        $gm = $c->gameMaster();
        $gm->get('wirtschaft/produktion/haushalte');
        $gm->submit('Bedarf speichern', ['target' => 'category:food', 'perCapita' => '0,1', 'priceMax' => '20']);
        self::assertStringContainsString('20,00', $gm->html);
        $price('20');
        $this->w->run(1, 86400);
        self::assertAmount('97200', $c->balance($households));
        $price('20.01');
        $this->w->run(1, 86400);
        self::assertAmount('97200', $c->balance($households));
        self::assertSound($c);
    }

    /** Zu wenig Geld ist kein Fantasiepreis. Arme Haushalte kaufen, so viel sie können. */
    public function testPoorHouseholdsStillBuyWhatTheyCan(): void
    {
        [$c, $shop, $households, $bread] = $this->village('100');
        $c->wisim->households()->saveDemand($c->state, 'good', $bread, '0.1');
        $c->wisim->market()->save($c->state, $shop->id, $bread, ['price' => '4', 'asset' => $c->asset()]);
        $this->w->run(2, 86400);
        self::assertAmount('0', $c->balance($households));
    }
}
