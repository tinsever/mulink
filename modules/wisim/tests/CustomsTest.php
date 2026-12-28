<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;

require_once __DIR__ . '/EconomyCase.php';

/** Steuern, Zölle und Sanktionen über die Grenze. */
final class CustomsTest extends EconomyCase
{
    private Country $na;

    private Country $so;

    private Entity $shop;

    private Entity $brewery;

    private string $beer;

    /** Käufer in Navaria, Verkäufer in Sorben. Beide führen Konten, Lager und Steuern. */
    private function twoTraders(string $preset = 'stock'): void
    {
        $this->na = $this->country('Navaria', $preset, 'MAR');
        $this->so = $this->country('Sorben', 'stock', 'TAL');
        $this->connect($this->na, $this->so);
        $this->shop = $this->na->company('Kaufhaus Navaria', $this->na->figure('Clara'), true);
        $this->brewery = $this->so->company('Brauerei Sorben', $this->so->figure('Milan'), true);
        $this->beer = $this->so->wisim->goods()->create($this->so->state, 'Bier', 'Kiste', 'beverages');
        $this->so->wisim->stock()->move($this->so->state, 'anfang', $this->brewery->id, $this->beer, '1000', ['text' => 'Anfangsbestand']);
        $this->so->wisim->market()->save($this->so->state, $this->brewery->id, $this->beer, ['price' => '10', 'asset' => $this->so->asset(), 'export' => true, 'active' => true]);
        $this->w->run();
        $this->so->node->entities()->resolve($this->shop->address);
        $this->na->node->entities()->resolve($this->brewery->address);
    }

    /** @return list<array<string, mixed>> */
    private function letters(Country $c, string $entityId): array
    {
        return $c->node->db->all("SELECT subject, body FROM {mail} WHERE entity_id = ? AND folder = 'inbox' ORDER BY id", [$entityId]);
    }

    /** @param list<array<string, mixed>>|null $items */
    private function order(string $quantity = '10', ?array $items = null): CaseFile
    {
        $items ??= [['name' => 'Bier', 'quantity' => $quantity, 'unit' => 'Kiste', 'category' => 'beverages', 'unitPrice' => ['amount' => '10', 'currency' => 'TAL', 'issuer' => $this->so->id]]];

        return $this->na->wisim->trade()->place($this->na->state, Actor::system('Clara'), $this->shop->id, $this->brewery->id, $items);
    }

    private function act(Country $c, CaseFile $case, Entity $party, string $action, array $data = []): CaseFile
    {
        $result = $c->node->cases()->act($c->state, $case->id, Actor::system('Test'), $party->id, $action, $data);
        $this->w->run(2);

        return $result;
    }

    /** Bestellt, bestätigt, versendet und nimmt an. */
    private function trade(string $quantity): CaseFile
    {
        $order = $this->order($quantity);
        $this->w->run(2);
        $this->act($this->so, $order, $this->brewery, 'confirm');
        $this->act($this->so, $order, $this->brewery, 'ship');
        $this->act($this->na, $order, $this->shop, 'receive');
        self::assertContains($this->na->case($order->id)->status, ['in_delivery', 'completed']);

        return $order;
    }

    public function testDutiesOnBothSidesOfTheBorder(): void
    {
        $this->twoTraders();
        foreach ([$this->na, $this->so] as $c) {
            $c->wisim->depth()->change($c->state, ['accounts', 'stock', 'taxes']);
        }
        $customs = $this->na->wisim->customs();
        $this->na->wisim->currencies()->configurePair($this->na->state, $this->na->asset(), $this->so->asset(), 'fixed', '0');
        $this->na->wisim->currencies()->setRate($this->na->state, $this->na->asset(), $this->so->asset(), '2', 'central_bank');
        $customs->setRule($this->na->state, 'vat', '', '', '19');
        $customs->setRule($this->na->state, 'import', '', '', '20');
        $customs->setRule($this->na->state, 'import', 'beverages', '', '12.5');
        $this->na->wisim->depth()->save($this->na->state, ['importTax' => true]);
        $this->so->wisim->customs()->setRule($this->so->state, 'export', 'beverages', '', '3');
        $buyer = $this->na->account($this->shop, '1000');
        $seller = $this->so->account($this->brewery, '1000');

        $order = $this->trade('10');
        // 100 TAL sind 50 MAR. Zoll 12,5 Prozent, darauf mit dem Zoll 19 Prozent Umsatzsteuer.
        $levies = \array_column($customs->levies($this->na->state), null, 'kind');
        self::assertAmount('50', $levies['import']['base']);
        self::assertAmount('6.25', $levies['import']['amount']);
        self::assertAmount('10.69', $levies['import_vat']['amount']);
        self::assertSame(['paid', 'paid'], \array_column($levies, 'status'));
        self::assertAmount('983.06', $this->na->balance($buyer));
        self::assertAmount('16.94', $this->na->balance($customs->treasury($this->na->state)));
        // Sorben erhebt drei Prozent auf die Ausfuhr.
        $export = $this->so->wisim->customs()->levies($this->so->state);
        self::assertCount(1, $export);
        self::assertSame('export', $export[0]['kind']);
        self::assertAmount('3', $export[0]['amount']);
        self::assertAmount('997', $this->so->balance($seller));
        self::assertSame($order->id, $export[0]['case_id']);

        // Ein Zollvertrag senkt den Satz für Sorben, solange er in Kraft ist.
        $cases = $this->na->node->cases();
        $treaty = $cases->open($this->na->state, Actor::system('Regierung'), 'treaty', $this->na->state->entityId(), ['party' => [$this->so->state->entityId()]], ['name' => 'Zollunion', 'text' => 'Bier ist frei.']);
        $this->w->run(2);
        $customs->setRule($this->na->state, 'import', 'beverages', $this->so->id, '0', $treaty->id);
        self::assertSame('12.5', $customs->rate($this->na->state, 'import', 'beverages', $this->so->id), 'Der Vertrag gilt noch nicht.');
        foreach (['agree', 'sign', 'ratify'] as $action) {
            foreach ([$this->na, $this->so] as $c) {
                $c->node->cases()->act($c->state, $treaty->id, Actor::system('Regierung'), $c->state->entityId(), $action);
                $this->w->run(2);
            }
        }
        self::assertSame('in_force', $this->na->case($treaty->id)->status);
        self::assertSame('0', $customs->rate($this->na->state, 'import', 'beverages', $this->so->id));
        self::assertSame('20', $customs->rate($this->na->state, 'import', 'food', $this->so->id));
        $this->trade('10');
        self::assertCount(1, $customs->levies($this->na->state, ['kind' => 'import']));
        self::assertCount(2, $customs->levies($this->na->state, ['kind' => 'import_vat']));
        self::assertSound($this->na, $this->so);
    }

    public function testInvoiceTaxesCanBeRecalculated(): void
    {
        $c = $this->country('Navaria', 'full', 'MAR');
        $customs = $c->wisim->customs();
        $customs->setRule($c->state, 'vat', '', '', '19');
        $customs->setRule($c->state, 'vat', 'food', '', '7');
        $clara = $c->figure('Clara');
        $seller = $c->company('Hof Lindental', $clara, true);
        $account = $c->account($seller);
        $buyerAccount = $c->account($clara, '100');
        $money = static fn (string $amount): array => ['amount' => $amount, 'currency' => 'MAR', 'issuer' => $c->id];
        $invoice = $c->wisim->invoices()->issueTo($c->state, Actor::system('Test'), $seller->id, $clara->id, [
            ['name' => 'Äpfel', 'quantity' => '3.333', 'unit' => 'Kilogramm', 'category' => 'food', 'unitPrice' => $money('1.99')],
            ['name' => 'Brot', 'quantity' => '7', 'unit' => 'Stück', 'category' => 'food', 'unitPrice' => $money('0.335')],
            ['name' => 'Korb', 'quantity' => '1', 'unit' => 'Stück', 'category' => 'other', 'unitPrice' => $money('12.50')],
        ]);
        // Jede Zeile wird gerundet, die Steuer auf die Summe je Satz: 6,63 + 2,35 = 8,98, davon 7 Prozent = 0,63.
        self::assertSame(['6.63', '2.35', '12.5'], \array_map(static fn (array $i): string => Num::plain($i['net']['amount']), $invoice->value('items')));
        $taxes = [];
        foreach ($invoice->value('taxes') as $tax) {
            $taxes[Num::plain($tax['rate'])] = [Num::plain($tax['base']['amount']), Num::plain($tax['amount']['amount'])];
        }
        \ksort($taxes);
        self::assertEquals(['7' => ['8.98', '0.63'], '19' => ['12.5', '2.38']], $taxes);
        self::assertAmount('21.48', $invoice->value('netTotal')['amount']);
        self::assertAmount('3.01', $invoice->value('taxTotal')['amount']);
        self::assertAmount('24.49', $invoice->value('total')['amount']);
        self::assertSame([], $c->wisim->invoices()->problems($c->state, $invoice));

        // Mit der Zahlung geht die Steuer an den Staat.
        $c->wisim->invoices()->pay($c->state, Actor::figure($clara), $invoice->id, $buyerAccount->number);
        $this->w->run(2);
        self::assertSame('paid', $c->case($invoice->id)->status);
        self::assertAmount('75.51', $c->balance($buyerAccount));
        self::assertAmount('21.48', $c->balance($account));
        self::assertAmount('3.01', $c->balance($customs->treasury($c->state)));
        self::assertCount(2, $customs->levies($c->state, ['status' => 'paid']));
        self::assertSound($c);
    }

    public function testDutiesByHandStayOpenUntilSettled(): void
    {
        $this->twoTraders();
        $this->na->wisim->depth()->change($this->na->state, ['taxes']);
        $this->na->wisim->customs()->setRule($this->na->state, 'import', '', '', '10');
        $this->trade('10');
        $this->trade('20');
        $levies = $this->na->wisim->customs()->levies($this->na->state, ['status' => 'open']);
        self::assertCount(2, $levies);

        // Wer kein Amt hat, sieht die Abgaben seiner Firma, darf sie aber nicht erlassen.
        $clara = $this->na->browser('Clara');
        $clara->get('wirtschaft/zoll');
        self::assertStringContainsString('Einfuhrzoll, 10 %', $clara->html);
        self::assertStringNotContainsString('Erlassen</button>', $clara->html);
        $clara->post('wirtschaft/zoll', ['_form' => 'waive', 'levy' => $levies[0]['id']]);
        self::assertStringContainsString('Das darf nur der Zoll', $clara->html);
        self::assertCount(2, $this->na->wisim->customs()->levies($this->na->state, ['status' => 'open']));

        $gm = $this->na->gameMaster();
        $gm->get('wirtschaft/zoll');
        $gm->submit('Bezahlt');
        $gm->get('wirtschaft/zoll');
        $gm->submit('Erlassen');
        self::assertStringContainsString('Die Abgabe ist erlassen', $gm->html);
        self::assertSame([], $this->na->wisim->customs()->levies($this->na->state, ['status' => 'open']));
        self::assertSame([], $this->na->node->db->all("SELECT * FROM {bank_transaction} WHERE posting_key LIKE 'levy:%'"));
    }

    public function testSanctionsBlockNewBusinessOnBothSides(): void
    {
        $this->twoTraders();
        $running = $this->order('10');
        $this->w->run(2);
        $from = $this->na->account($this->shop, '100');
        $to = $this->so->account($this->brewery);
        $back = $this->so->account($this->so->figure('Otto'), '100');

        // Navaria sperrt Sorben über die Seite.
        $gm = $this->na->gameMaster();
        $gm->get('wirtschaft/zoll/sanktionen');
        $gm->submit('Sanktion verhängen', ['kind' => 'state', 'state' => $this->so->id, 'reason' => 'Grenzstreit am Lindenbach']);
        self::assertStringContainsString('Die Sanktion gilt ab sofort', $gm->html);
        $this->w->run(2);

        // Eigene Bestellungen scheitern sofort, ohne dass etwas verschickt wird.
        try {
            $this->order('5');
            self::fail('Die Sanktion hätte die Bestellung verhindern müssen.');
        } catch (UserError $e) {
            self::assertStringContainsString('Navaria hat eine Sanktion verhängt (Sorben)', $e->getMessage());
        }
        try {
            $this->na->wisim->payments()->transfer($this->na->state, Actor::system(), ['from' => $from->number, 'bank' => $this->so->bank()->id, 'to' => $to->number, 'asset' => $this->na->asset(), 'amount' => '10', 'purpose' => 'Test', 'payee' => $this->brewery->id]);
            self::fail('Die Sanktion hätte die Zahlung verhindern müssen.');
        } catch (UserError $e) {
            self::assertStringContainsString('Sanktion', $e->getMessage());
        }
        $clara = $this->na->node->entities()->byName($this->na->state, 'clara');
        try {
            $this->na->node->cases()->open($this->na->state, Actor::figure($clara), 'bank.account', $clara->id, ['customer' => [$clara->id], 'bank' => [$this->so->bank()->id]], ['accountKind' => 'current']);
            self::fail('Die Sanktion hätte den Kontoantrag verhindern müssen.');
        } catch (UserError $e) {
            self::assertStringContainsString('Sanktion', $e->getMessage());
        }
        // Zahlungen aus Sorben lehnt Navaria ab, das Geld kommt wieder frei.
        $payment = $this->so->wisim->payments()->transfer($this->so->state, Actor::system(), ['from' => $back->number, 'bank' => $this->na->bank()->id, 'to' => $from->number, 'asset' => $this->so->asset(), 'amount' => '10', 'purpose' => 'Test', 'payee' => $this->shop->id]);
        $this->w->run(2);
        $refused = $this->so->case($payment->id);
        self::assertSame('_rejected', $refused->status);
        self::assertStringContainsString('Navaria hat eine Sanktion verhängt', (string)$refused->value('_error'));
        self::assertSame('100', $this->so->available($back));
        self::assertAmount('100', $this->na->balance($from));

        // Die laufende Bestellung darf zu Ende gehen.
        $this->act($this->so, $running, $this->brewery, 'confirm');
        $this->act($this->so, $running, $this->brewery, 'ship');
        $this->act($this->na, $running, $this->shop, 'receive');
        self::assertSame('10', Num::plain(\array_values($this->na->wisim->trade()->lines($this->na->state, $this->na->case($running->id)))[0]['received']));

        // Sorben sieht die Sanktion.
        $other = $this->so->gameMaster();
        $other->get('wirtschaft/zoll/sanktionen');
        self::assertStringContainsString('Grenzstreit am Lindenbach', $other->html);

        $letters = $this->letters($this->so, $this->so->state->entityId());
        self::assertSame(['Sanktion: Sorben'], \array_column($letters, 'subject'));
        self::assertStringContainsString('Grenzstreit am Lindenbach', $letters[0]['body']);

        // Nach dem Aufheben geht es weiter.
        $gm->get('wirtschaft/zoll/sanktionen');
        $gm->submit('Aufheben');
        $this->w->run(2);
        $other->get('wirtschaft/zoll/sanktionen');
        self::assertStringNotContainsString('Grenzstreit am Lindenbach', $other->html);
        $this->order('5');
        $this->w->run(2);
        self::assertCount(2, $this->so->cases('trade.order'));
        self::assertSound($this->na, $this->so);
        self::assertNoHolds($this->na, $this->so);
    }

    public function testSanctionsAgainstCompaniesAndGoods(): void
    {
        $this->twoTraders();
        $customs = $this->so->wisim->customs();
        // Der Verkäuferstaat sperrt eine Warengruppe: Die Bestellung wird beim Verkäufer abgelehnt.
        $category = $customs->sanction($this->so->state, Actor::system('Regierung'), ['kind' => 'category', 'category' => 'weapons', 'reason' => 'Ausfuhrverbot']);
        $rifle = [['name' => 'Gewehr', 'quantity' => '1', 'unit' => 'Stück', 'category' => 'weapons', 'unitPrice' => ['amount' => '10', 'currency' => 'TAL', 'issuer' => $this->so->id]]];
        $blocked = $this->order('1', $rifle);
        $this->w->run(2);
        self::assertSame('_rejected', $this->na->case($blocked->id)->status);
        self::assertSame([], $this->so->cases('trade.order'));
        // Andere Waren sind frei.
        $this->order('3');
        $this->w->run(2);
        self::assertCount(1, $this->so->cases('trade.order'));
        $customs->endSanction($this->so->state, Actor::system('Regierung'), $category);

        // Eine Sanktion gegen eine Firma trifft nur sie und endet von selbst.
        $customs->sanction($this->so->state, Actor::system('Regierung'), ['kind' => 'entity', 'id' => $this->shop->id, 'reason' => 'Unbezahlte Rechnungen', 'until' => $this->w->clock->now() + 86400]);
        $refused = $this->order('4');
        $this->w->run(2);
        self::assertSame('_rejected', $this->na->case($refused->id)->status);
        self::assertSame(['Sanktion: Kaufhaus Navaria'], \array_column($this->letters($this->na, $this->shop->id), 'subject'), 'Der Brief geht an die Firma, nicht an ihren Staat.');
        self::assertSame([], $this->letters($this->na, $this->na->state->entityId()));
        $clara = $this->na->node->entities()->byName($this->na->state, 'clara');
        $private = $this->na->wisim->trade()->place($this->na->state, Actor::figure($clara), $clara->id, $this->brewery->id, [['name' => 'Bier', 'quantity' => '1', 'unit' => 'Kiste', 'category' => 'beverages']]);
        $this->w->run(2);
        self::assertSame('submitted', $this->na->case($private->id)->status);
        $this->w->clock->advance(86401);
        $again = $this->order('4');
        $this->w->run(2);
        self::assertSame('submitted', $this->na->case($again->id)->status);

        foreach ([['kind' => 'state', 'id' => $this->so->id, 'reason' => 'x'], ['kind' => 'state', 'id' => $this->na->id, 'reason' => ' '], ['kind' => 'category', 'reason' => 'x'], ['kind' => 'entity', 'id' => $this->shop->id, 'reason' => 'x', 'until' => 5]] as $wrong) {
            try {
                $customs->sanction($this->so->state, Actor::system(), $wrong);
                self::fail(\json_encode($wrong));
            } catch (UserError) {
                self::addToAssertionCount(1);
            }
        }
    }
}
