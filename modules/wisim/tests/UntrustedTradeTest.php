<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Cases\CaseFile;
use MuLink\Crypto\Jws;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

require_once __DIR__ . '/EconomyCase.php';

/** Bestellungen und Lieferungen mit einem Partner, der falsche Angaben macht. Für das eigene Lager zählt der eigene Katalog. */
final class UntrustedTradeTest extends EconomyCase
{
    private Country $na;

    private Country $ma;

    private Entity $company;

    private Entity $rudi;

    private string $beer;

    private string $gold;

    private string $offer;

    /** Eine Firma in Navaria verkauft Bier für 1 und Gold für 900 und nimmt Bestellungen selbst an. Rudi kauft von Marodien aus. */
    private function shop(): void
    {
        $this->na = $na = $this->country('Navaria', 'full', 'NAD');
        $this->ma = $this->country('Marodien', 'manual');
        $this->connect($na, $this->ma);
        $this->company = $na->company('Handelshof', $na->figure('Clara'), true);
        $this->beer = $na->wisim->goods()->create($na->state, 'Bier', 'Kiste', 'beverages');
        $this->gold = $na->wisim->goods()->create($na->state, 'Gold', 'Kiste', 'raw-materials');
        foreach ([$this->beer => '1', $this->gold => '900'] as $good => $price) {
            $na->wisim->stock()->move($na->state, 'anfang-' . $good, $this->company->id, $good, '100', ['text' => 'Anfangsbestand']);
            $offers[] = $na->wisim->market()->save($na->state, $this->company->id, $good, ['price' => $price, 'asset' => $na->asset(), 'export' => true, 'active' => true]);
        }
        $this->offer = $offers[0];
        $na->wisim->companies()->setPolicy($na->state, $this->company->id, ['acceptOrders' => true, 'acceptMax' => '50000', 'requireStock' => true, 'invoice' => true, 'shipWhen' => 'confirmed']);
        $this->ma->meet($this->company);
        $this->rudi = $this->ma->figure('Rudi');
    }

    /** @param array<string, mixed> $item */
    private function buy(array $item): CaseFile
    {
        $order = $this->ma->open('trade.order', $this->rudi, ['buyer' => [$this->rudi->id], 'seller' => [$this->company->id]], ['items' => [$item + ['name' => 'Bier', 'quantity' => '40', 'unit' => 'Kiste', 'unitPrice' => $this->na->money('1')]]]);
        $this->w->run(3, 60);

        return $order;
    }

    private static function code(string $good): string
    {
        return \explode('@', $good)[0];
    }

    public function testOfferDecidesWhichGoodLeavesTheStock(): void
    {
        $this->shop();
        // Das Angebot nennt Bier für 1 NAD, die Bestellung dazu Gold.
        self::assertRefused('Das genannte Angebot gilt für Bier', $this->ma, $this->buy(['offer' => $this->offer, 'product' => self::code($this->gold), 'origin' => $this->na->id]));
        self::assertSame('100', $this->na->stock($this->company, $this->gold));
        // Ohne Warenkennung gilt die Ware des Angebots, auch bei anderem Namen.
        $order = $this->buy(['offer' => $this->offer, 'name' => 'Gold']);
        self::assertSame('in_delivery', $this->na->case($order->id)->status);
        self::assertSame(['60', '100'], [$this->na->stock($this->company, $this->beer), $this->na->stock($this->company, $this->gold)]);
    }

    public function testGoodsCannotPassAsServices(): void
    {
        $this->shop();
        $order = $this->buy(['offer' => $this->offer, 'service' => true]);
        self::assertSame('in_delivery', $this->na->case($order->id)->status);
        self::assertSame('60', $this->na->stock($this->company, $this->beer));
    }

    public function testSanctionLooksAtTheOwnCategory(): void
    {
        $this->shop();
        $this->na->wisim->customs()->sanction($this->na->state, Actor::system('Zoll'), ['kind' => 'category', 'category' => 'raw-materials', 'reason' => 'Embargo']);
        $this->w->run(2);
        $gold = ['product' => self::code($this->gold), 'origin' => $this->na->id, 'name' => 'Gold', 'unitPrice' => $this->na->money('900'), 'quantity' => '10'];
        self::assertRefused('Sanktion verhängt (Rohstoffe)', $this->ma, $this->buy(['category' => 'other'] + $gold));
        self::assertRefused('Sanktion verhängt (Rohstoffe)', $this->ma, $this->buy($gold));
        self::assertSame('100', $this->na->stock($this->company, $this->gold));
        self::assertSame('in_delivery', $this->na->case($this->buy(['offer' => $this->offer])->id)->status);
    }

    /** Der Verkäufer führt das Protokoll und trägt den echten Eingang des Käufers ein zweites Mal ein. */
    public function testReceiptCountsOnlyOnce(): void
    {
        $na = $this->country('Navaria', 'full', 'NAD');
        $ma = $this->country('Marodien', 'manual');
        $this->connect($na, $ma);
        $store = $na->company('Kaufhaus', $na->figure('Clara'), true);
        $rudi = $ma->figure('Rudi');
        $na->meet($rudi);
        $order = $na->open('trade.order', $store, ['buyer' => [$store->id], 'seller' => [$rudi->id]], ['items' => [['name' => 'Seife', 'quantity' => '10', 'unit' => 'Stück', 'unitPrice' => $na->money('10')]]]);
        $ma->act($order->id, $rudi, 'confirm');
        $ma->act($order->id, $rudi, 'ship', ['deliveryNote' => 'L1', 'shipped' => [['position' => 1, 'quantity' => '4']]]);
        $this->runPast(2);
        $na->act($order->id, $store, 'receive', ['deliveryNote' => 'L1', 'received' => [['position' => 1, 'quantity' => '4']]]);
        $this->runPast(2);
        $before = $na->case($order->id);
        $last = Jws::parse($ma->node->cases()->evidence($ma->state, $order->id)['entries'][$before->headSeq - 1], Jws::ENTRY)->payload;
        $again = $ma->node->states()->sign($ma->state, Jws::ENTRY, ['seq' => $before->headSeq + 1, 'prev' => $before->headDigest] + $last);
        try {
            $na->node->cases()->ingest($na->state, $again);
            self::fail('Der doppelte Schritt wurde angenommen.');
        } catch (ProtocolError $e) {
            self::assertSame('conflict', $e->errorCode);
        }
        $na->node->flush();
        self::assertSame($before->headSeq, $na->case($order->id)->headSeq);
        self::assertStringContainsString('schon in einem früheren Eintrag', (string)$na->case($order->id)->frozen);
        $goods = \array_column($na->wisim->stock()->list($na->state, [$store->id]), 'quantity');
        self::assertSame(['4'], $goods);
    }

    /** Eine Kennung gehört in einem Vorgang zu genau einem Schritt, auch über Verfasser hinweg. */
    public function testStepIdBelongsToOneAuthor(): void
    {
        $this->shop();
        $order = $this->buy(['offer' => $this->offer, 'quantity' => '4']);
        $ship = \array_values(\array_filter($this->na->node->cases()->entries($this->na->state, $order->id), static fn (array $e): bool => $e['action'] === 'ship'))[0];
        $this->ma->node->cases()->act($this->ma->state, $order->id, Actor::system('Test'), $this->rudi->id, 'receive', ['deliveryNote' => $ship['data']['deliveryNote'], 'received' => [['position' => 1, 'quantity' => '4']]], Codec::uuid());
        $this->w->run(2, 60);
        $mine = $this->ma->case($order->id);
        self::assertSame($mine->headSeq, $this->na->case($order->id)->headSeq);
        $step = ['step' => $ship['step_id'], 'action' => 'claim', 'author' => $this->ma->id, 'time' => $this->w->clock->iso(), 'base' => ['seq' => $mine->headSeq, 'digest' => $mine->headDigest], 'data' => ['claimReason' => 'Kaputt']]
            + Jws::parse(Jws::parse($this->ma->node->cases()->evidence($this->ma->state, $order->id)['entries'][$mine->headSeq - 1], Jws::ENTRY)->payload['step'], Jws::STEP)->payload;
        $this->ma->node->messenger()->send($this->ma->state, $this->na->id, 'case.step', ['step' => $this->ma->node->states()->sign($this->ma->state, Jws::STEP, $step)], 'case:' . $order->id);
        $this->w->run(2, 60);
        self::assertSame($mine->headSeq, $this->na->case($order->id)->headSeq);
        self::assertStringNotContainsString('internal', \json_encode($this->ma->node->db->all("SELECT error FROM {message} WHERE type = 'case.step'"), \JSON_THROW_ON_ERROR));
    }

    /** Bestellt sind 10 Stück. Der Verkäufer trägt den Versand von 1000 ein, obwohl das Protokoll nur 10 zulässt. */
    public function testDeliveryBeyondTheOrderCostsNothing(): void
    {
        $na = $this->country('Navaria', 'full', 'NAD');
        $ma = $this->country('Marodien', 'accounts', 'MAR');
        $this->connect($na, $ma);
        $store = $na->company('Kaufhaus', $na->figure('Clara'), true);
        $account = $na->account($store, '5000');
        $na->wisim->companies()->setPolicy($na->state, $store->id, ['receive' => true]);
        $na->wisim->customs()->setRule($na->state, 'import', '', '', '20');
        $rudi = $ma->figure('Rudi');
        $na->meet($rudi);
        $order = $na->open('trade.order', $store, ['buyer' => [$store->id], 'seller' => [$rudi->id]], ['items' => [['name' => 'Seife', 'quantity' => '10', 'unit' => 'Stück', 'unitPrice' => $na->money('10')]]]);
        $ma->act($order->id, $rudi, 'confirm');
        $ma->act($order->id, $rudi, 'ship', ['deliveryNote' => 'L1', 'shipped' => [['position' => 1, 'quantity' => '4']]]);
        $this->w->run(3, 60);
        self::assertAmount('4992', $na->balance($account), 'Zoll auf vier Stück');

        $ma->cheats();
        $ma->act($order->id, $rudi, 'ship', ['deliveryNote' => 'L2', 'shipped' => [['position' => 1, 'quantity' => '1000']]]);
        $this->runPast();
        self::assertAmount('4992', $na->balance($account));
        self::assertStringContainsString('Offen sind nur noch 6', (string)$na->case($order->id)->frozen);
    }

    /** Dieselbe Position zweimal zählt zusammen, und null Stück sind beim Eingang erlaubt. */
    public function testRepeatedPositionsAddUp(): void
    {
        $na = $this->country('Navaria', 'stock', 'NAD');
        $clara = $na->figure('Clara');
        $milan = $na->figure('Milan');
        $order = $na->open('trade.order', $clara, ['buyer' => [$clara->id], 'seller' => [$milan->id]], ['items' => [['name' => 'Rat', 'service' => true, 'quantity' => '10', 'unit' => 'Stunde', 'unitPrice' => $na->money('1.25')]]]);
        $na->act($order->id, $milan, 'confirm');
        $refused = static function (string $reason, callable $step): void {
            try {
                $step();
                self::fail($reason);
            } catch (UserError $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        };
        $twice = static fn (string $a, string $b): array => [['position' => 1, 'quantity' => $a], ['position' => 1, 'quantity' => $b]];
        $refused('Offen sind nur noch 10', static fn () => $na->act($order->id, $milan, 'ship', ['deliveryNote' => 'L1', 'shipped' => $twice('6', '5')]));
        $refused('größer als null', static fn () => $na->act($order->id, $milan, 'ship', ['deliveryNote' => 'L1', 'shipped' => $twice('0', '0')]));
        $na->act($order->id, $milan, 'ship', ['deliveryNote' => 'L1', 'shipped' => $twice('4', '2')]);
        $refused('nur 6', static fn () => $na->act($order->id, $clara, 'receive', ['deliveryNote' => 'L1', 'received' => $twice('4', '3')]));
        $na->act($order->id, $clara, 'receive', ['deliveryNote' => 'L1', 'received' => $twice('0', '0')]);
        self::assertSame('10', $na->wisim->trade()->lines($na->state, $na->case($order->id))[1]['open']);
    }

    /** Verkäufer und Käufer sitzen in Navaria. Beim Versand war das Lager aus, beim Eingang ist es wieder an. */
    public function testGoodsArriveOnlyIfTheyLeftAStock(): void
    {
        $na = $this->country('Navaria', 'stock', 'NAD');
        [$farm, $shop, $beer, $order] = $this->domestic($na, 'accounts');
        $na->act($order->id, $farm, 'confirm');
        $na->act($order->id, $farm, 'ship', ['deliveryNote' => 'L1', 'shipped' => [['position' => 1, 'quantity' => '40']]]);
        $na->depth('stock');
        $na->act($order->id, $shop, 'receive', ['deliveryNote' => 'L1', 'received' => [['position' => 1, 'quantity' => '40']]]);
        self::assertSame(['100', '0'], [$na->stock($farm, $beer), $na->stock($shop, $beer)]);
    }

    /** Vorgemerkte Ware wird versandt, während das Lager aus ist. Danach darf nichts vorgemerkt bleiben. */
    public function testReservationEndsWhileTheStockIsOff(): void
    {
        $na = $this->country('Navaria', 'stock', 'NAD');
        [$farm, $shop, $beer, $order] = $this->domestic($na, 'stock');
        $na->act($order->id, $farm, 'confirm');
        self::assertSame('40', $na->wisim->stock()->level($na->state, $farm->id, $beer)['reserved']);
        $na->depth('manual');
        $na->act($order->id, $farm, 'ship', ['deliveryNote' => 'L1', 'shipped' => [['position' => 1, 'quantity' => '40']]]);
        $na->act($order->id, $shop, 'receive', ['deliveryNote' => 'L1', 'received' => [['position' => 1, 'quantity' => '40']]]);
        $na->act($order->id, $shop, 'complete');
        $na->depth('stock');
        $this->w->run(2, 60);
        self::assertSame('0', $na->wisim->stock()->level($na->state, $farm->id, $beer)['reserved']);
    }

    /** @return array{Entity, Entity, string, CaseFile} Verkäufer, Käufer, Ware und Bestellung */
    private function domestic(Country $na, string $depth): array
    {
        $farm = $na->company('Hof', $na->figure('Clara'), true);
        $shop = $na->company('Laden', $na->figure('Milan'), true);
        $beer = $na->wisim->goods()->create($na->state, 'Bier', 'Kiste', 'beverages');
        $na->wisim->stock()->move($na->state, 'anfang', $farm->id, $beer, '100', ['text' => 'Anfangsbestand']);
        $na->depth($depth);
        $order = $na->open('trade.order', $shop, ['buyer' => [$shop->id], 'seller' => [$farm->id]], ['items' => [['product' => self::code($beer), 'origin' => $na->id, 'name' => 'Bier', 'quantity' => '40', 'unit' => 'Kiste', 'unitPrice' => $na->money('2')]]]);

        return [$farm, $shop, $beer, $order];
    }
}
