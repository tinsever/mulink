<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Support\UserError;

require_once __DIR__ . '/EconomyCase.php';

/** Depots und Verwahrung: Bestände, die kein Geld sind. */
final class DepotTest extends EconomyCase
{
    public function testDepotsTakeNoTransfersAndShowNamedAssets(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $clara = $c->figure('Clara');
        $current = $c->account($clara, '100');
        $exchange = $c->node->entities()->create($c->state, 'company', 'Börse Navhafen');
        $ledger = $c->wisim->ledger();
        $depot = $ledger->open($c->state, $exchange->id, $clara->id, 'depot', $c->asset());
        $custody = $ledger->internal($c->state, $exchange->id, 'custody');
        $ledger->transfer($c->state, 'einlieferung', $custody->number, $depot->number, 'sec:bier', '12', ['text' => 'Einlieferung']);
        $ledger->hold($c->state, 'order', $depot->number, 'sec:bier', '5', ['text' => 'Verkaufsauftrag']);

        $browser = $c->browser('Clara');
        $browser->get('bank/konten/' . $depot->number);
        self::assertStringContainsString('12 sec:bier', $browser->html);
        $c->node->ui()->route('boerse/bier', static fn (): \MuLink\Ui\Page => new \MuLink\Ui\Page('Brauerei Navaria'));
        $c->wisim->bank()->nameAssets(static fn ($state, string $asset): ?array => $asset === 'sec:bier' ? ['name' => 'Brauerei Navaria', 'unit' => 'Stück', 'route' => 'boerse/bier'] : null);
        $browser->get('bank/konten/' . $depot->number);
        self::assertStringContainsString('12 Stück Brauerei Navaria', $browser->html);
        self::assertStringContainsString('5 Stück Brauerei Navaria', $browser->html);
        self::assertStringContainsString('seite/boerse/bier', $browser->html);
        self::assertStringNotContainsString('bank/ueberweisung', $browser->html);
        self::assertStringNotContainsString('Konto schließen', $browser->html);

        $order = ['amount' => '1', 'asset' => $c->asset(), 'purpose' => 'Test'];
        foreach ([[$current->number, $depot->number], [$depot->number, $current->number]] as [$from, $to]) {
            try {
                $c->wisim->payments()->transfer($c->state, Country::actor($clara), $order + ['from' => $from, 'to' => $to]);
                self::fail('Depots nehmen an Überweisungen nicht teil.');
            } catch (UserError $e) {
                self::assertStringContainsString('Depot', $e->getMessage());
            }
        }
        self::assertSound($c);
    }

    public function testCustodyCountsTheRealOwners(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        $clara = $c->figure('Clara');
        $otto = $c->figure('Otto');
        $brewery = $c->company('Brauerei', $clara, true);
        $exchange = $c->node->entities()->create($c->state, 'company', 'Börse');
        $companies = $c->wisim->companies();
        $companies->transferShares($c->state, $brewery->id, $clara->id, $exchange->id, 40, 'k1');
        self::assertFalse($companies->transferShares($c->state, $brewery->id, $clara->id, $exchange->id, 40, 'k1'));
        $split = [$clara->id => 10, $otto->id => 25];
        $companies->custody(static fn (): string => $exchange->id, static function () use (&$split): array {
            return $split;
        });
        self::assertSame([$clara->id => 60, $exchange->id => 40], \array_column($companies->owners($c->state, $brewery->id), 'shares', 'owner_id'));
        self::assertSame([$clara->id => 70, $otto->id => 25, $exchange->id => 5], \array_column($companies->beneficiaries($c->state, $brewery->id), 'shares', 'owner_id'));
        self::assertSame('70.00', $companies->beneficiaries($c->state, $brewery->id)[0]['percent']);

        // Die Ausschüttung folgt den wirklichen Eigentümern.
        $split = [$clara->id => 10, $otto->id => 30];
        $company = $c->account($brewery, '1000');
        $mine = $c->account($clara);
        $his = $c->account($otto);
        $companies->setPolicy($c->state, $brewery->id, ['payoutPercent' => '10', 'payoutReserve' => '0']);
        $c->wisim->households()->payOut($c->state, '2027-01-01');
        $c->wisim->households()->payOut($c->state, '2027-01-01');
        self::assertSame(['900', '70', '30'], [$c->balance($company), $c->balance($mine), $c->balance($his)]);

        // Nennt der Verwahrer mehr, als er hält, gilt seine Aufteilung nicht.
        $split = [$otto->id => 41];
        self::assertSame([$clara->id => 60, $exchange->id => 40], \array_column($companies->beneficiaries($c->state, $brewery->id), 'shares', 'owner_id'));
        self::assertSound($c);
    }
}
