<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Account;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Entity;
use MuLink\Storage\Backup;
use MuLink\Support\UserError;
use MuLink\WiSim\Invoices;

require_once __DIR__ . '/EconomyCase.php';

/** Rechnungen: Jede wird geprüft und genau einmal bezahlt, gleich auf welchem Weg das Geld kommt. */
final class InvoiceTest extends EconomyCase
{
    private const PASSWORD = 'ein langes Kennwort';

    /** @return array<string, mixed> */
    private static function item(array $price, array $more = []): array
    {
        return $more + ['name' => 'Seife', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => $price];
    }

    /**
     * Ein Kaufhaus in Navaria hat 10 Stück Seife zu 10 NAD bei Rudi in Marodien bestellt.
     *
     * @param array<string, mixed> $policy
     * @return array{Country, Country, Entity, Account, Entity, CaseFile}
     */
    private function order(array $policy = ['pay' => true, 'payMax' => '10000']): array
    {
        $na = $this->country('Navaria', 'full', 'NAD');
        $ma = $this->country('Marodien', 'accounts', 'MAR');
        $this->connect($na, $ma);
        $store = $na->company('Kaufhaus', $na->figure('Clara'), true);
        $account = $na->account($store, '5000');
        $na->wisim->companies()->setPolicy($na->state, $store->id, $policy);
        $rudi = $ma->figure('Rudi');
        $ma->account($rudi);
        $na->meet($rudi);
        $order = $na->open('trade.order', $store, ['buyer' => [$store->id], 'seller' => [$rudi->id]], ['items' => [self::item($na->money('10'), ['quantity' => '10'])]]);
        $ma->act($order->id, $rudi, 'confirm');
        $this->w->run(2, 60);

        return [$na, $ma, $store, $account, $rudi, $order];
    }

    /** Der Verweis `related` ist nur empfohlen. Auch ohne ihn zählt jede bestellte Menge einmal. */
    public function testOrderedGoodsAreBilledOnce(): void
    {
        [$na, $ma, $store, $account, $rudi, $order] = $this->order();
        $bill = static fn (string $number, array $options = []): CaseFile => $ma->open('trade.invoice', $rudi, ['recipient' => [$store->id]], ['number' => $number, 'order' => $order->id, 'items' => [self::item($na->money('10'), ['position' => 1, 'quantity' => '10'])]], $options);
        $bill('R-1', ['related' => $order->id]);
        $this->w->run(4, 60);
        self::assertAmount('4900', $na->balance($account));
        $second = $bill('R-2');
        $bill('R-3', ['related' => $order->id]);
        $this->w->run(6, 60);
        self::assertAmount('4900', $na->balance($account));
        self::assertNotSame([], $na->wisim->invoices()->problems($na->state, $na->case($second->id)));
        $page = $na->browser('Clara');
        $page->get('wirtschaft/rechnungen/' . $second->id);
        self::assertSame(200, $page->page?->status);
        self::assertStringContainsString('Berechnet sind insgesamt 30, bestellt waren 10.', $page->html);
    }

    /** Üblich sind Lieferungen ins Ausland steuerfrei. Steht trotzdem Steuer da, zahlt nur eine Person. */
    public function testUnexpectedTaxNeedsAPerson(): void
    {
        [$na, $ma, $store, $account, $rudi, $order] = $this->order();
        $invoice = $ma->open('trade.invoice', $rudi, ['recipient' => [$store->id]], ['order' => $order->id, 'items' => [self::item($na->money('10'), ['position' => 1, 'quantity' => '10', 'taxRate' => '100'])]], ['related' => $order->id]);
        $this->w->run(4, 60);
        self::assertAmount('5000', $na->balance($account));
        self::assertSame([], $na->wisim->invoices()->problems($na->state, $na->case($invoice->id)));
        $page = $na->browser('Clara');
        $page->get('wirtschaft/rechnungen/' . $invoice->id);
        self::assertStringContainsString('enthält trotzdem Umsatzsteuer', $page->html);
        $page->submit('200,00 NAD überweisen');
        $this->w->run(4, 60);
        self::assertAmount('4800', $na->balance($account));
        self::assertSame('paid', $na->case($invoice->id)->status);
    }

    /** @return array{Country, Entity, Account, Entity, Account} Clara zahlt an Milan */
    private function pair(string $money): array
    {
        $na = $this->country('Navaria', 'accounts', 'NAD');
        [$clara, $milan] = [$na->figure('Clara'), $na->figure('Milan')];

        return [$na, $clara, $na->account($clara, $money), $milan, $na->account($milan)];
    }

    public function testNumbersAndSumsAreChecked(): void
    {
        [$na, $clara, , $milan] = $this->pair('0');
        $bill = static fn (array $data): CaseFile => $na->open('trade.invoice', $milan, ['recipient' => [$clara->id]], $data + ['items' => [self::item($na->money('10'))]]);
        $refused = static function (string $reason, array $data) use ($bill): void {
            try {
                $bill($data);
                self::fail('Diese Rechnung darf nicht entstehen.');
            } catch (UserError $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        };
        $first = $bill(['number' => 'R_1']);
        $bill(['number' => 'R-1']); // Der Unterstrich ist kein Platzhalter.
        $refused('R_1 ist schon vergeben', ['number' => 'R_1']);
        $na->act($first->id, $milan, 'cancel', ['reason' => 'Irrtum']);
        $refused('R_1 ist schon vergeben', ['number' => 'R_1']);
        $refused('dieselbe Währung', ['number' => 'R-2', 'items' => [self::item($na->money('10')), self::item(['currency' => 'MAR'] + $na->money('10'))]]);
    }

    /** Ein Aussteller mit fremder Software schickt falsche Summen. Der Vorgang läuft weiter, aber die Seite warnt vor dem Bezahlen. */
    public function testWrongSumsAreShownBeforePaying(): void
    {
        $na = $this->country('Navaria', 'accounts', 'NAD');
        $ma = $this->country('Marodien', 'accounts', 'MAR');
        $this->connect($na, $ma);
        $ma->cheats();
        $clara = $na->figure('Clara');
        $rudi = $ma->figure('Rudi');
        $ma->meet($clara);
        $right = ['number' => 'R-1', 'invoiceDate' => '2026-01-01', 'decimals' => 2] + Invoices::sums([self::item($na->money('10'), ['net' => $na->money('10.00')])], 2);
        $invoices = [];
        foreach ([$right, ['total' => $na->money('90')] + $right, ['total' => $ma->money('10.00')] + $right] as $data) {
            $invoices[] = $ma->open('trade.invoice', $rudi, ['recipient' => [$clara->id]], $data);
        }
        $this->w->run(2);
        $problems = \array_map(static fn (CaseFile $i): string => \implode(' ', $na->wisim->invoices()->problems($na->state, $na->case($i->id))), $invoices);
        self::assertStringContainsString('schon eine andere Rechnung', $problems[0]);
        self::assertStringContainsString('10', $problems[1]);
        self::assertNotSame('', $problems[2]);
        foreach ($invoices as $invoice) {
            self::assertNull($na->case($invoice->id)->frozen);
            $page = $na->browser('Clara');
            $page->get('wirtschaft/rechnungen/' . $invoice->id);
            self::assertSame(200, $page->page?->status);
        }
    }

    /** Dieselbe Kennung kommt zweimal, erst mit 1 NAD, dann mit 1000 NAD für eine Rechnung. */
    public function testKnownStepIsNoAnswerToAnotherOrder(): void
    {
        [$na, $clara, $from, $milan, $to] = $this->pair('5');
        $invoice = $na->open('trade.invoice', $milan, ['recipient' => [$clara->id]], ['items' => [self::item($na->money('1000'))]]);
        $app = $na->app($clara, ['wisim.*', 'payment.transfer.*']);
        $body = ['from' => $from->number, 'to' => $to->number, 'amount' => $na->money('1'), 'purpose' => 'Trinkgeld', 'step' => '11111111-1111-4111-8111-111111111111'];
        self::assertSame(201, $app('POST', 'bank/transfers', $body)['status']);
        self::assertSame(201, $app('POST', 'bank/transfers', $body)['status'], 'Dieselbe Anfrage wirkt nur einmal.');
        self::assertSame('conflict', $app('POST', 'bank/transfers', ['amount' => $na->money('1000'), 'invoice' => $invoice->id] + $body)['error']['code'] ?? null);
        $this->w->run(2);
        self::assertAmount('4', $na->balance($from));
        self::assertSame('issued', $na->case($invoice->id)->status);
    }

    /** Rudi hat ein Konto in Navaria und nennt es auf seiner Rechnung. Clara zahlt im eigenen Staat, Marodien erfährt es durch die Meldung. */
    public function testPaymentToAnAccountInTheOwnStateIsReported(): void
    {
        $na = $this->country('Navaria', 'accounts', 'NAD');
        $ma = $this->country('Marodien', 'accounts', 'MAR');
        $this->connect($na, $ma);
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '1000');
        $rudi = $ma->figure('Rudi');
        $his = $na->wisim->banks()->openAccount($na->state, $na->bank()->id, $na->node->entities()->resolve($rudi->address));
        $ma->meet($na->bank(), $clara);
        $invoice = $ma->open('trade.invoice', $rudi, ['recipient' => [$clara->id]], ['items' => [self::item($na->money('100'))], 'payeeAccount' => $his->formatted(), 'payeeBank' => ['id' => $na->bank()->id, 'name' => $na->bank()->name]]);
        $this->w->run(2);
        $page = $na->browser('Clara');
        $page->get('wirtschaft/rechnungen/' . $invoice->id);
        $page->submit('100,00 NAD überweisen');
        $this->w->run(2, 60);
        self::assertStringNotContainsString('NAD überweisen</button>', $page->get('wirtschaft/rechnungen/' . $invoice->id));
        $this->w->run(4, 7200);
        self::assertSame('reported', $ma->case($invoice->id)->status);
        self::assertAmount('900', $na->balance($account));
        self::assertAmount('100', $na->balance($his));
        $ma->act($invoice->id, $rudi, 'confirmPayment', ['receivedAmount' => $na->money('100')]);
        $this->w->run(2);
        self::assertSame('paid', $na->case($invoice->id)->status);
        self::assertAmount('100', $na->balance($his));
        self::assertSound($na, $ma);
    }

    /** Rudi überweist ohne Bezug und meldet die Rechnung danach als überwiesen. Das Geld kam einmal, also zählt es einmal. */
    public function testReportedTransferCountsOnce(): void
    {
        $na = $this->country('Navaria', 'accounts', 'NAD');
        $ma = $this->country('Marodien', 'manual');
        $this->connect($na, $ma);
        $clara = $na->figure('Clara');
        $account = $na->account($clara);
        $rudi = $ma->figure('Rudi');
        $bank = $ma->node->entities()->create($ma->state, 'company', 'Rudis Bank');
        $ma->meet($clara, $na->bank());
        $na->meet($rudi);
        $bill = static fn (): CaseFile => $na->open('trade.invoice', $clara, ['recipient' => [$rudi->id]], ['items' => [self::item($na->money('100'))]]);
        [$invoice, $second] = [$bill(), $bill()];
        $transfer = $ma->open('payment.transfer', $rudi, ['payer' => [$rudi->id], 'payee' => [$clara->id], 'payerBank' => [$bank->id], 'payeeBank' => [$na->bank()->id]], ['amount' => $na->money('100'), 'payerAccount' => '7', 'payeeAccount' => $account->number, 'purpose' => 'Bild']);
        $this->w->run(2);
        self::assertAmount('100', $na->balance($account));
        $ma->act($invoice->id, $rudi, 'reportPayment', ['method' => 'transfer', 'paidAmount' => $na->money('100')]);
        $na->act($invoice->id, $clara, 'confirmPayment', ['receivedAmount' => $na->money('100')]);
        $this->w->run(2);
        self::assertAmount('100', $na->balance($account));
        self::assertSame($transfer->id, $na->case($invoice->id)->value('payment'));

        // Dieselbe Überweisung bezahlt keine zweite Rechnung.
        try {
            $na->act($second->id, $clara, 'confirmPayment', ['receivedAmount' => $na->money('100'), 'payment' => $transfer->id]);
            self::fail('Diese Überweisung ist schon verbucht.');
        } catch (UserError $e) {
            self::assertStringContainsString('schon verbucht', $e->getMessage());
        }
        try {
            $na->act($second->id, $clara, 'confirmPartial', ['receivedAmount' => $na->money('0')]);
            self::fail('Null ist keine Teilzahlung.');
        } catch (UserError $e) {
            self::assertStringContainsString('größer als null', $e->getMessage());
        }
    }

    /** Der Zähler steht nach einer Rücksicherung wieder am Anfang. Vergebene Nummern kommen trotzdem nicht noch einmal. */
    public function testNumbersStayUniqueAfterARestore(): void
    {
        $na = $this->country('Navaria', 'accounts', 'NAD');
        $ma = $this->country('Marodien', 'manual');
        $this->connect($na, $ma);
        $clara = $na->figure('Clara');
        $rudi = $ma->figure('Rudi');
        $na->meet($rudi);
        $bill = static fn (): CaseFile => $na->wisim->invoices()->issueTo($na->node->states()->get($na->id), Country::actor($clara), $clara->id, $rudi->id, [self::item($na->money('10'))]);
        $backup = $na->node->backup()->export(self::PASSWORD);
        $numbers = [$bill()->value('number'), $bill()->value('number')];
        $this->w->run(2, 60);
        $na->node->backup()->restore(Backup::read($backup, self::PASSWORD));
        $numbers[] = $bill()->value('number'); // Noch vor dem Abgleich mit Marodien.
        $this->w->run(4, 60);
        $numbers[] = $bill()->value('number');
        $this->w->run(1, 86400);
        $numbers[] = $bill()->value('number');
        $this->w->run(2, 60);
        self::assertCount(5, \array_unique($numbers), \implode(', ', $numbers));
        self::assertMatchesRegularExpression('/^RE-\d{4}-\d{5}$/', $numbers[4]);
        self::assertCount(5, $ma->cases('trade.invoice'));
        self::assertCount(5, $na->cases('trade.invoice'));
    }

    /** Nach einem Teileingang oder einer neuen Meldung bleibt nichts von der abgelehnten Meldung stehen. */
    public function testRejectedReportLeavesNothingBehind(): void
    {
        $c = $this->country('Navaria', 'manual');
        [$clara, $milan] = [$c->figure('Clara'), $c->figure('Milan')];
        $c->wisim->currencies()->define($c->state, 'TAL', 'Taler', 2);
        $money = static fn (string $amount): array => ['amount' => $amount, 'currency' => 'TAL', 'issuer' => $c->id];
        $id = $c->open('trade.invoice', $milan, ['recipient' => [$clara->id]], ['items' => [['name' => 'Bild', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => $money('40')]]])->id;
        $c->act($id, $clara, 'reportPayment', ['paidAmount' => $money('40'), 'method' => 'cash', 'paidOn' => '2026-01-02']);
        $c->act($id, $milan, 'rejectPayment', ['reason' => 'Kein Umschlag da']);
        $page = $c->browser('Clara');
        self::assertStringContainsString('Kein Umschlag da', $page->get('wirtschaft/rechnungen/' . $id));
        $c->act($id, $milan, 'confirmPartial', ['receivedAmount' => $money('15')]);
        self::assertStringNotContainsString('Kein Umschlag da', $page->get('wirtschaft/rechnungen/' . $id));
        self::assertStringContainsString('25,00 TAL', $page->html);

        // Ein anderes Programm nennt vielleicht keinen Tag. Dann gilt nicht der alte.
        $c->cheats();
        $c->act($id, $clara, 'reportPayment', ['paidAmount' => $money('25'), 'method' => 'cash']);
        self::assertNull($c->case($id)->value('paidOn'));
    }

    /** Programme nennen auf Rechnungen oft nur die Kontonummer. Ohne Bank könnte der Empfänger nicht überweisen. */
    public function testInvoiceWithOnlyAnAccountNumberNamesTheBank(): void
    {
        $na = $this->country('Navaria', 'accounts', 'MAR');
        $so = $this->country('Sorben', 'accounts', 'TAL');
        $this->connect($na, $so);
        $clara = $na->figure('Clara');
        $milan = $so->figure('Milan');
        $account = $so->account($milan);
        $so->meet($clara);
        $invoice = static fn (string $number): CaseFile => $so->node->cases()->open($so->state, Country::actor($milan), 'trade.invoice', $milan->id, ['recipient' => [$clara->id]], [
            'number' => 'R-' . $number, 'payeeAccount' => $number, 'items' => [['name' => 'Fass', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => ['amount' => '30', 'currency' => 'TAL', 'issuer' => $so->id]]],
        ]);
        $own = $invoice(\strtolower($account->formatted()));
        self::assertSame([$so->bank()->id, $account->formatted()], [$own->value('payeeBank')['id'], $own->value('payeeAccount')]);
        // Ein fremdes Konto bekommt keine Bank zugeschrieben.
        $foreign = $invoice($so->account($so->figure('Jana'))->formatted());
        self::assertNull($foreign->value('payeeBank'));
        self::assertNull($invoice('Handelsbank, Konto 4711')->value('payeeBank'));
    }
}
