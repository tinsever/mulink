<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Account;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\Codec;

require_once __DIR__ . '/EconomyCase.php';

/**
 * Kredite mit einem Partner, der sich nicht an die Regeln hält. Dass er einen Eintrag in sein Protokoll
 * aufnimmt, bewegt in Navaria noch kein Geld.
 */
final class UntrustedLoanTest extends EconomyCase
{
    /** Navaria und Marodien führen Konten. @return array{Country, Country} */
    private function countries(string $partner = 'accounts'): array
    {
        $na = $this->country('Navaria', 'accounts', 'NAD');
        $ma = $this->country('Marodien', $partner, $partner === 'manual' ? '' : 'MAR');
        $this->connect($na, $ma);

        return [$na, $ma];
    }

    /** Clara bekommt bei einer Bank in Marodien einen Kredit angeboten und nimmt ihn an. @param array<string, mixed> $terms @param array<string, mixed> $accept @return array{Account, CaseFile, Entity} */
    private function loan(Country $na, Country $ma, string $amount, array $terms = [], array $accept = []): array
    {
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '1000');
        $bank = $ma->node->entities()->create($ma->state, 'company', 'Rudis Bank');
        $na->meet($bank);
        $case = $na->open('bank.loan', $clara, ['customer' => [$clara->id], 'bank' => [$bank->id]], ['amount' => $na->money($amount), 'purpose' => 'Boot']);
        $ma->act($case->id, $bank, 'offer', $terms + ['annualRate' => '0', 'installments' => 2, 'interval' => 'week']);
        $this->runPast(1);
        $na->act($case->id, $clara, 'accept', $accept + ['payoutAccount' => $account->number]);
        $this->runPast(1);

        return [$account, $case, $bank];
    }

    /** Marodien führt keine Konten und meldet Auszahlungen nur. Bis zum Limit bucht Navaria selbst, darüber entscheidet die Bank. */
    public function testReportedMoneyBeyondTheLimitWaitsForTheBank(): void
    {
        [$na, $ma] = $this->countries('manual');
        [$account, $case, $bank] = $this->loan($na, $ma, '900000');
        $position = $na->node->authority()->createPosition($na->state, $na->bank(), 'Verrechnung', ['bank.manage']);
        $na->node->authority()->appoint($na->state, $position, $na->figure('Nora'), Actor::system());
        $ma->act($case->id, $bank, 'disburse', ['payoutMethod' => 'transfer']);
        $this->w->run(2);
        self::assertStringContainsString('Ein Zahlungseingang wartet auf dich', $na->notices('konto-nora'));
        self::assertSame('active', $na->case($case->id)->status);
        self::assertAmount('1000', $na->balance($account));
        $waiting = $na->wisim->arrivals()->open($na->state, $na->bank()->id);
        self::assertCount(1, $waiting);

        $page = $na->browser('Nora');
        $page->get('bank/banken/' . $na->bank()->id);
        self::assertStringContainsString('Zahlungseingänge zur Freigabe', $page->html);
        self::assertStringContainsString('900.000,00 NAD', $page->html);
        $page->submit('Gutschreiben');
        self::assertAmount('901000', $na->balance($account));
        self::assertSame([], $na->wisim->arrivals()->open($na->state, $na->bank()->id));
        self::assertStringNotContainsString('Zahlungseingänge zur Freigabe', $page->get('bank/banken/' . $na->bank()->id));
        self::assertSound($na);
    }

    public function testBankMayRefuseReportedMoney(): void
    {
        [$na, $ma] = $this->countries('manual');
        [$account, $case, $bank] = $this->loan($na, $ma, '900000');
        $ma->act($case->id, $bank, 'disburse', ['payoutMethod' => 'transfer']);
        $this->w->run(2);
        $page = $na->gameMaster();
        $page->get('bank/banken/' . $na->bank()->id);
        $page->submit('Zurückweisen');
        self::assertAmount('1000', $na->balance($account));
        self::assertSame([], $na->wisim->arrivals()->open($na->state, $na->bank()->id));
    }

    public function testReportedMoneyWithinTheLimitArrivesAtOnce(): void
    {
        [$na, $ma] = $this->countries('manual');
        [$account, $case, $bank] = $this->loan($na, $ma, '500');
        $ma->act($case->id, $bank, 'disburse', ['payoutMethod' => 'transfer']);
        $this->w->run(2);
        self::assertAmount('1500', $na->balance($account));
        self::assertSame([], $na->wisim->arrivals()->open($na->state, $na->bank()->id));
        self::assertSound($na);
    }

    /** Vereinbart sind 100 NAD ohne Zinsen. Bei der Auszahlung schickt die Bank einen Plan über 900. */
    public function testCustomerRecalculatesThePlan(): void
    {
        [$na, $ma] = $this->countries();
        [$account, $case, $bank] = $this->loan($na, $ma, '100', [], ['directDebit' => true]);
        $ma->cheats();
        $today = $na->wisim->depth()->day($this->w->clock->now());
        $ma->act($case->id, $bank, 'disburse', ['payoutMethod' => 'cash', 'disbursedOn' => $today, 'firstDue' => $today, 'schedule' => [['number' => 1, 'due' => $today, 'payment' => '900', 'interest' => '800', 'principal' => '100', 'balance' => '0']]]);
        $this->runPast(4, 3600);
        self::assertSame('accepted', $na->case($case->id)->status);
        self::assertStringContainsString('Plan', (string)$na->case($case->id)->frozen);
        self::assertAmount('1000', $na->available($account));
    }

    /** Mit einem Auszahlungstag in der Zukunft ließe sich der ganze Plan verschieben. */
    public function testPayoutCannotLieInTheFuture(): void
    {
        [$na, $ma] = $this->countries();
        [, $case, $bank] = $this->loan($na, $ma, '100');
        $ma->cheats();
        $ma->act($case->id, $bank, 'disburse', ['payoutMethod' => 'cash', 'disbursedOn' => \gmdate('Y-m-d', $this->w->clock->now() + 3 * 86400)]);
        $this->runPast(2);
        self::assertSame('accepted', $na->case($case->id)->status);
        self::assertStringContainsString('in der Zukunft', (string)$na->case($case->id)->frozen);
    }

    public function testCustomerIsWarnedWhenTheBankMiscalculates(): void
    {
        [$na, $ma] = $this->countries();
        [, $case, $bank] = $this->loan($na, $ma, '100');
        $ma->act($case->id, $bank, 'disburse', ['payoutMethod' => 'cash']);
        $this->runPast(1);
        $ma->cheats();
        $ma->act($case->id, $bank, 'recordPayment', ['received' => $na->money('50'), 'receivedOn' => $na->wisim->depth()->day($this->w->clock->now()), 'feePart' => '0', 'interestPart' => '0', 'principalPart' => '50', 'outstanding' => $na->money('70')]);
        $this->runPast(1);
        self::assertSame('active', $na->case($case->id)->status);
        self::assertStringContainsString('Die Restschuld passt nicht zur Tilgung', $na->notices('konto-clara'));
    }

    /** Die Bank nennt eine Überweisung, die es nicht gibt. Dann entsteht auch keine Schuld. */
    public function testPayoutNeedsItsTransfer(): void
    {
        [$na, $ma] = $this->countries();
        [$account, $case, $bank] = $this->loan($na, $ma, '100', [], ['directDebit' => true]);
        $ma->cheats();
        $ma->act($case->id, $bank, 'disburse', ['payoutMethod' => 'transfer', 'disbursedOn' => $na->wisim->depth()->day($this->w->clock->now()), 'payoutPayment' => Codec::uuid()]);
        $this->runPast(4, 3600);
        self::assertSame('accepted', $na->case($case->id)->status);
        self::assertAmount('1000', $na->available($account));
        self::assertSame([], $na->cases('payment.transfer'));
    }
}
