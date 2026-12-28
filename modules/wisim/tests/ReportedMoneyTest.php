<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Account;
use MuLink\Bank\Bank;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;

require_once __DIR__ . '/EconomyCase.php';

/** Zahlungen, die nur gemeldet werden: Aus einer Meldung entsteht kein Geld, und keines geht verloren. */
final class ReportedMoneyTest extends EconomyCase
{
    /** Milans Laden in Navaria stellt Rudi in Marodien eine Rechnung. @return array{Country, Country, Entity, ?Account, Entity, CaseFile} */
    private function invoice(string $amount, string $buyers = 'accounts', bool $account = true): array
    {
        $na = $this->country('Navaria', 'accounts', 'NAD');
        $ma = $this->country('Marodien', $buyers, $buyers === 'manual' ? '' : 'MAR');
        $this->connect($na, $ma);
        $shop = $na->company('Milans Laden', $na->figure('Milan'), $account);
        $rudi = $ma->figure('Rudi');
        $na->meet($rudi);
        $invoice = $na->wisim->invoices()->issueTo($na->state, Actor::system(), $shop->id, $rudi->id, [['name' => 'Schrank', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => $na->money($amount)]]);
        $this->w->run(2);

        return [$na, $ma, $shop, $na->wisim->ledger()->primary($na->state, $shop->id), $rudi, $invoice];
    }

    public function testBareReportCreatesNoMoneyBetweenLedgers(): void
    {
        [$na, $ma, , $till, , $invoice] = $this->invoice('50000');
        $page = $ma->browser('Rudi');
        $page->get('wirtschaft/rechnungen/' . $invoice->id);
        self::assertStringContainsString('Auf den Konten bewegt sich dabei nichts', $page->html);
        $page->submit('Zahlung melden', ['method' => 'other']);
        $this->w->run(2);
        $page = $na->browser('Milan');
        self::assertStringContainsString('auf dem Konto kommt kein Geld an', $page->get('wirtschaft/rechnungen/' . $invoice->id));
        $page->submit('Eingang bestätigen');
        $this->w->run(2);
        self::assertSame('paid', $na->case($invoice->id)->status);
        self::assertAmount('0', $na->balance($till));
        self::assertSound($na, $ma);
    }

    /** „Überweisung“ heißt: Ein Konto ist belastet. Ohne Konto lässt sich das nicht melden. */
    public function testTransferCannotBeReportedWithoutAnAccount(): void
    {
        [, $ma, , , $rudi, $invoice] = $this->invoice('100', account: false);
        $this->expectException(UserError::class);
        $this->expectExceptionMessage('wähle eines deiner Konten');
        $ma->act($invoice->id, $rudi, 'reportPayment', ['method' => 'transfer', 'paidAmount' => $ma->case($invoice->id)->value('total')]);
    }

    public function testBuyersWithoutAccountsStillPayByReport(): void
    {
        foreach (['transfer', 'other'] as $method) {
            $this->setUp();
            [$na, $ma, $shop, $till, $rudi, $invoice] = $this->invoice('100', 'manual');
            $ma->act($invoice->id, $rudi, 'reportPayment', ['method' => $method]);
            $this->w->run(2);
            $na->act($invoice->id, $shop, 'confirmPayment');
            $this->w->run(2);
            self::assertSame('paid', $ma->case($invoice->id)->status);
            self::assertAmount('100', $na->balance($till), $method);
            self::assertSound($na);
        }
    }

    public function testAutomationDeliversOnlyForMoneyItCanTrust(): void
    {
        foreach (['accounts' => false, 'manual' => true] as $buyers => $delivers) {
            $this->setUp();
            [$na, $ma, $shop, $till, $rudi, $invoice] = $this->invoice('100', $buyers);
            $na->depth('full');
            $na->wisim->companies()->setPolicy($na->state, $shop->id, ['acceptReports' => true, 'acceptReportsMax' => '1000'] + $na->wisim->companies()->find($na->state, $shop->id)['policy']);
            $ma->act($invoice->id, $rudi, 'reportPayment', ['method' => 'other']);
            $this->w->run(3);
            self::assertSame($delivers ? 'paid' : 'issued', $ma->case($invoice->id)->status, $buyers);
            self::assertAmount($delivers ? '100' : '0', $na->balance($till), $buyers);
            if (!$delivers) {
                self::assertStringContainsString('Bitte überweise den Betrag', (string)$ma->case($invoice->id)->value('reason'));
            }
        }
    }

    /** Dieselbe Regel gilt für Raten: Die Bank bekommt kein Geld, das niemand überwiesen hat. */
    public function testReportedInstalmentCreatesNoMoney(): void
    {
        foreach (['accounts' => '9700', 'manual' => '9800'] as $customers => $expected) {
            $this->setUp();
            $na = $this->country('Navaria', 'accounts', 'NAD');
            $ma = $this->country('Marodien', $customers, $customers === 'manual' ? '' : 'MAR');
            $this->connect($na, $ma);
            $till = $na->account($na->bank(), '10000');
            $rudi = $ma->figure('Rudi');
            $ma->meet($na->bank());
            $loan = $ma->open('bank.loan', $rudi, ['customer' => [$rudi->id], 'bank' => [$na->bank()->id]], ['amount' => $na->money('300'), 'purpose' => 'Boot']);
            $this->w->run(1);
            $na->act($loan->id, $na->bank(), 'offer', ['annualRate' => '0', 'installments' => 3]);
            $this->w->run(1);
            $ma->act($loan->id, $rudi, 'accept');
            $this->w->run(1);
            $na->act($loan->id, $na->bank(), 'disburse', ['payoutMethod' => 'transfer']);
            $this->w->run(1);
            self::assertAmount('9700', $na->balance($till));
            $ma->wisim->loans()->pay($ma->state, Actor::figure($rudi), $loan->id, '', '100', ['method' => 'other']);
            $this->w->run(1);
            $na->act($loan->id, $na->bank(), 'recordPayment', ['received' => $na->money('100')]);
            $this->w->run(1);
            self::assertAmount($expected, $na->balance($till), $customers);
            self::assertSound($na);
        }
    }

    /** Clara zahlt aus Navaria, Rudi in Marodien führt keine Konten. @return array{Country, Country, Entity, Account, Entity, CaseFile} */
    private function billFromAbroad(): array
    {
        $na = $this->country('Navaria', 'accounts', 'NAD');
        $ma = $this->country('Marodien', 'manual');
        $this->connect($na, $ma);
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '1000');
        $rudi = $ma->figure('Rudi');
        $ma->meet($clara);
        $invoice = $ma->open('trade.invoice', $rudi, ['recipient' => [$clara->id]], ['number' => 'R1', 'items' => [['name' => 'Pferd', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => $na->money('100')]]]);
        $this->w->run(2);

        return [$na, $ma, $clara, $account, $rudi, $invoice];
    }

    public function testPartialReceiptReturnsTheRest(): void
    {
        [$na, $ma, $clara, $account, $rudi, $invoice] = $this->billFromAbroad();
        $pay = fn () => $na->wisim->invoices()->pay($na->state, Actor::figure($clara), $invoice->id, $account->number);
        $pay();
        $this->w->run(2);
        $ma->act($invoice->id, $rudi, 'confirmPartial', ['receivedAmount' => $na->money('60')]);
        $this->w->run(2);
        self::assertAmount('940', $na->balance($account));
        self::assertStringContainsString('Ein Teil deiner Zahlung kam zurück', $na->notices('konto-clara'));
        self::assertStringContainsString('40 NAD liegen wieder auf dem Konto', $na->notices('konto-clara'));

        // Eine Bestätigung ohne neue Meldung bringt nichts zurück.
        $ma->act($invoice->id, $rudi, 'confirmPartial', ['receivedAmount' => $na->money('10')]);
        $this->w->run(2);
        self::assertAmount('940', $na->balance($account));
        $pay();
        $this->w->run(2);
        $ma->act($invoice->id, $rudi, 'confirmPayment');
        $this->w->run(2);
        self::assertSame('paid', $na->case($invoice->id)->status);
        self::assertAmount('910', $na->balance($account));
        self::assertSound($na);
        self::assertNoHolds($na);
    }

    /** Clara zahlt mit umgetauschtem Geld. Zurück kommt derselbe Teil in ihrer Währung. */
    public function testRefundFollowsTheExchange(): void
    {
        [$na, $ma, $clara, , $rudi] = $this->billFromAbroad();
        $currencies = $na->wisim->currencies();
        $gulden = $currencies->define($na->state, 'GLD', 'Gulden', 2);
        $currencies->setRate($na->state, $gulden, $na->asset(), '3', 'central_bank');
        $account = $na->wisim->banks()->openAccount($na->state, $na->bank()->id, $clara, asset: $gulden);
        $currencies->issue($na->state, Actor::system(), $gulden, $account->number, '100', 'Startgeld');
        $invoice = $ma->open('trade.invoice', $rudi, ['recipient' => [$clara->id]], ['number' => 'R2', 'items' => [['name' => 'Sattel', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => $na->money('100')]]]);
        $this->w->run(2);
        $na->wisim->invoices()->pay($na->state, Actor::figure($clara), $invoice->id, $account->number);
        $this->w->run(2);
        $paid = Num::of('100')->minus(Num::of($na->balance($account, $gulden)));
        $ma->act($invoice->id, $rudi, 'confirmPartial', ['receivedAmount' => $na->money('50')]);
        $this->w->run(2);
        self::assertAmount('0', $na->balance($account));
        self::assertAmount(Num::plain(Num::floor($paid->dividedBy(2, 6), 2)), (string)Num::of($na->balance($account, $gulden))->minus(Num::of('100')->minus($paid)));
        self::assertSound($na);
    }

    public function testPartialInstalmentReturnsTheRest(): void
    {
        [$na, $ma, $clara, $account] = $this->billFromAbroad();
        $bank = $ma->node->entities()->create($ma->state, 'company', 'Rudis Bank');
        $loan = $this->loan($na, $clara, $account, $ma, $bank, '200');
        $ma->act($loan->id, $bank, 'disburse', ['payoutMethod' => 'cash']);
        $this->w->run(2);
        $na->wisim->loans()->pay($na->state, Actor::figure($clara), $loan->id, $account->number, '100');
        $this->w->run(2);
        self::assertAmount('900', $na->balance($account));
        $ma->act($loan->id, $bank, 'recordPayment', ['received' => $na->money('60')]);
        $this->w->run(2);
        self::assertAmount('940', $na->balance($account));
        self::assertAmount('140', (string)$na->wisim->loans()->plan($na->state, $na->case($loan->id))->outstanding());
        self::assertSound($na);
    }

    private function loan(Country $na, Entity $clara, Account $account, Country $ma, Entity $bank, string $amount): CaseFile
    {
        $na->meet($bank);
        $loan = $na->open('bank.loan', $clara, ['customer' => [$clara->id], 'bank' => [$bank->id]], ['amount' => $na->money($amount), 'purpose' => 'Boot']);
        $this->w->run(1);
        $ma->act($loan->id, $bank, 'offer', ['annualRate' => '0', 'installments' => 2]);
        $this->w->run(1);
        $na->act($loan->id, $clara, 'accept', ['payoutAccount' => $account->number, 'directDebit' => true]);
        $this->w->run(1);

        return $loan;
    }

    /** Rudi ist schon belastet. Ohne Konto beim Verkäufer wartet die Bestätigung, bis es eines gibt. */
    public function testPaymentNeedsAnAccountToArriveOn(): void
    {
        [$na, $ma, $shop, , $rudi, $invoice] = $this->invoice('100', account: false);
        $ma->wisim->currencies()->learn($ma->state, $na->asset());
        $ma->wisim->currencies()->setRate($ma->state, $ma->asset(), $na->asset(), '1', 'central_bank');
        $source = $ma->account($rudi, '500');
        $ma->wisim->invoices()->pay($ma->state, Actor::figure($rudi), $invoice->id, $source->number);
        $this->w->run(2);
        self::assertAmount('400', $ma->balance($source));
        try {
            $na->act($invoice->id, $shop, 'confirmPayment');
            self::fail('Ohne Konto geht das Geld verloren.');
        } catch (UserError $e) {
            self::assertStringContainsString('Eröffne zuerst eines', $e->getMessage());
        }
        $till = $na->account($shop);
        // Ein gesperrtes Konto nimmt Gutschriften an.
        $na->wisim->ledger()->setStatus($na->state, $till->number, 'frozen');
        $na->act($invoice->id, $shop, 'confirmPayment');
        $this->w->run(2);
        self::assertSame('paid', $ma->case($invoice->id)->status);
        self::assertAmount('100', $na->balance($till));
        self::assertSound($na, $ma);
    }

    public function testRefusedPayoutIsNotRepaid(): void
    {
        [$na, $ma, $clara, $account] = $this->billFromAbroad();
        $bank = $ma->node->entities()->create($ma->state, 'company', 'Rudis Bank');
        $loan = $this->loan($na, $clara, $account, $ma, $bank, '900000');
        $na->wisim->currencies()->issue($na->state, Actor::system(), $na->asset(), $account->number, '999000', 'Reichtum');
        $ma->act($loan->id, $bank, 'disburse', ['payoutMethod' => 'transfer']);
        $this->w->run(2);
        $page = $na->gameMaster();
        $page->get('bank/banken/' . $na->bank()->id);
        $page->submit('Zurückweisen');
        $this->w->run(2);
        self::assertStringContainsString('Ein Kredit wurde nicht ausgezahlt', $na->notices('konto-clara'));
        $letters = $ma->node->db->all('SELECT subject, body FROM {mail} WHERE state_id = ?', [$ma->id]);
        self::assertCount(1, $letters);
        self::assertStringContainsString('kein Geld erhalten', $letters[0]['body']);
        $page = $na->browser('Clara');
        self::assertStringContainsString('nicht ausgezahlt', $page->get('wirtschaft/kredite'));
        self::assertStringContainsString('hat den Eingang zurückgewiesen', $page->get('wirtschaft/kredite/' . $loan->id));

        // Trotz Einzugserlaubnis zahlt Clara nichts zurück, was sie nie bekam.
        $this->w->run(3, 20 * 86400);
        self::assertAmount('1000000', $na->balance($account));
        self::assertSame([], $na->cases('payment.transfer'));

        // Kommt das Geld später doch, laufen auch die Raten wieder.
        self::assertSame([$loan->id], $na->wisim->loans()->undelivered($na->state, [$na->case($loan->id)]));
        $na->wisim->bank()->save($na->state, ['clearingLimit' => '1000000']);
        $ma->open('payment.transfer', $bank, ['payer' => [$bank->id], 'payerBank' => [$bank->id], 'payee' => [$clara->id], 'payeeBank' => [$na->bank()->id]], ['amount' => $na->money('900000'), 'payerAccount' => 'Kasse', 'payeeAccount' => $account->number, 'purpose' => 'Auszahlung', 'loan' => $loan->id], ['related' => $loan->id]);
        $this->w->run(2);
        self::assertSame([], $na->wisim->loans()->undelivered($na->state, [$na->case($loan->id)]));
        self::assertSound($na);
    }

    public function testOnlyTheCentralBankCreditsArrivalsAboveTheLimit(): void
    {
        $c = $this->country('Navaria', 'accounts', 'NAD');
        $gm = $c->gameMaster();
        $gm->get('bank/banken/neu');
        $gm->submit('Bank anlegen', ['name' => 'Milans Bank', 'head' => $c->figure('Milan')->address]);
        $bank = \array_values(\array_filter($c->wisim->banks()->all($c->state), static fn (array $b): bool => !$b['central']))[0]['entity'];
        $account = $c->wisim->banks()->openAccount($c->state, $bank->id, $c->figure('Clara'));
        $partner = 'mn_' . \str_repeat('a', 32) . '.state';
        self::assertFalse($c->wisim->arrivals()->receive($c->state, $account, $partner, $c->money('500000'), 'k1', []));
        $milan = $c->browser('Milan');
        $milan->get('bank/banken/' . $bank->id);
        $milan->submit('Gutschreiben');
        self::assertStringContainsString('schreibt nur die Zentralbank gut', $milan->html);
        self::assertAmount('0', $c->balance($account));
        $gm->get('bank/banken/' . $bank->id);
        $gm->submit('Gutschreiben');
        self::assertAmount('500000', $c->balance($account));
        self::assertSound($c);
    }
}
