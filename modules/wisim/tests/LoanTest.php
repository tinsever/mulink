<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use Brick\Math\BigDecimal;
use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\WiSim\LoanPlan;

require_once __DIR__ . '/EconomyCase.php';

/** Kredite: Tilgungsplan, Einzug, Verzug, Sondertilgung, Kredite über die Grenze und von Hand. */
final class LoanTest extends EconomyCase
{
    private const TERMS = ['rate' => '6', 'interval' => 'month', 'repayment' => 'annuity', 'firstDue' => '2027-01-31', 'installments' => 6, 'decimals' => 2, 'extra' => 'shorter'];

    /** @param array<string, mixed> $change @return list<list<string>> */
    private static function plan(string $amount, array $change = []): array
    {
        return \array_map(static fn (array $r): array => [$r['due'], $r['payment'], $r['interest'], $r['principal'], $r['balance']], LoanPlan::schedule($change + self::TERMS, BigDecimal::of($amount)));
    }

    public function testScheduleIsExactToTheCent(): void
    {
        $this->country('Navaria', 'manual'); // lädt das Modul
        // Vergleichswerte stammen aus einer unabhängigen Rechnung mit 50 Stellen.
        self::assertSame([
            ['2027-01-31', '203.51', '6.00', '197.51', '1002.49'],
            ['2027-02-28', '203.51', '5.01', '198.50', '803.99'],
            ['2027-03-31', '203.51', '4.02', '199.49', '604.50'],
            ['2027-04-30', '203.51', '3.02', '200.49', '404.01'],
            ['2027-05-31', '203.51', '2.02', '201.49', '202.52'],
            ['2027-06-30', '203.53', '1.01', '202.52', '0.00'],
        ], self::plan('1200'));

        $weekly = self::plan('100000', ['rate' => '7.25', 'interval' => 'week', 'installments' => 52, 'firstDue' => '2027-01-04']);
        self::assertSame(['2027-01-04', '1994.77', '139.04', '1855.73', '98144.27'], $weekly[0]);
        self::assertSame(['2027-06-28', '1994.77', '73.45', '1921.32', '50903.09'], $weekly[25]);
        self::assertSame(['2027-12-27', '1994.86', '2.77', '1992.09', '0.00'], $weekly[51]);
        self::assertAmount('3728.13', (string)Num::sum(\array_column($weekly, 2)));

        // Währung ohne Nachkommastellen, vierteljährlich
        self::assertSame([['2027-01-31', '350', '25', '325', '674'], ['2027-04-30', '350', '17', '333', '341'], ['2027-07-31', '350', '9', '341', '0']], self::plan('999', ['rate' => '10', 'interval' => 'quarter', 'installments' => 3, 'decimals' => 0]));
        // Gleich hohe Tilgung, Tilgung am Ende, ohne Zinsen
        self::assertSame([['2027-01-31', '333.33', '0.00', '333.33', '666.67'], ['2028-01-31', '333.33', '0.00', '333.33', '333.34'], ['2029-01-31', '333.34', '0.00', '333.34', '0.00']], self::plan('1000', ['rate' => '0', 'interval' => 'year', 'installments' => 3]));
        self::assertSame(['405.00', '404.00', '403.00', '402.00', '401.00'], \array_column(self::plan('2000', ['repayment' => 'linear', 'installments' => 5, 'rate' => '3']), 1));
        self::assertSame(['5.00', '5.00', '1005.00'], \array_column(self::plan('1000', ['repayment' => 'bullet', 'installments' => 3]), 1));

        // Schaltjahr und Monatsende
        self::assertSame('2028-02-29', LoanPlan::dueDate('2027-08-31', 'month', 7));
        self::assertSame('2028-02-29', LoanPlan::dueDate('2024-02-29', 'year', 5));
        self::assertSame('2027-01-11', LoanPlan::dueDate('2027-01-01', 'day', 11));

        // In jedem Fall ergibt die Tilgung genau den Kredit und keine Zeile ist negativ.
        foreach (['annuity', 'linear', 'bullet'] as $repayment) {
            foreach ([['0.01', '5', 12], ['7.77', '250', 24], ['123456.78', '3.875', 120], ['50', '1000', 7], ['19.99', '0', 120]] as [$amount, $rate, $count]) {
                $rows = LoanPlan::schedule(['repayment' => $repayment, 'rate' => $rate, 'installments' => $count] + self::TERMS, BigDecimal::of($amount));
                self::assertAmount($amount, (string)Num::sum(\array_column($rows, 'principal')), "{$repayment} {$amount}");
                foreach ($rows as $row) {
                    self::assertFalse(\str_starts_with($row['principal'] . $row['interest'], '-'), "{$repayment} {$amount}");
                    self::assertAmount($row['payment'], (string)Num::of($row['interest'])->plus(Num::of($row['principal'])));
                }
            }
        }
    }

    /** Bank mit Geschäftskonto. @return array{Entity, Account} */
    private function lender(Country $c, string $money = '100000'): array
    {
        $bank = $c->bank();

        return [$bank, $c->account($bank, $money)];
    }

    /** @param array<string, mixed> $offer @param array<string, mixed> $accept */
    private function loan(Country $borrower, Entity $customer, Country $lender, Entity $bank, string $amount, array $offer, array $accept): CaseFile
    {
        $case = $borrower->wisim->loans()->apply($borrower->state, Actor::system('Kunde'), $customer->id, $bank->id, $lender->asset(), $amount, 'Neues Sudhaus');
        $this->w->run(2);
        $lender->node->cases()->act($lender->state, $case->id, Actor::system('Bank'), $bank->id, 'offer', $offer + ['annualRate' => '6', 'installments' => 6, 'interval' => 'week']);
        $this->w->run(2);
        self::assertSame([], $borrower->wisim->loans()->problems($borrower->state, $borrower->case($case->id)));
        $borrower->node->cases()->act($borrower->state, $case->id, Actor::system('Kunde'), $customer->id, 'accept', $accept);
        $this->w->run(4);

        return $borrower->case($case->id);
    }

    /** Alle Raten, wie sie in der Akte stehen: je Zahlung Betrag, Zinsen und Tilgung. @return list<array{string, string, string}> */
    private static function records(Country $c, string $id): array
    {
        $rows = [];
        foreach ($c->node->cases()->entries($c->state, $id) as $entry) {
            if (\str_starts_with($entry['action'], 'record')) {
                $rows[] = [Num::plain($entry['data']['received']['amount']), Num::plain($entry['data']['interestPart']), Num::plain($entry['data']['principalPart'])];
            }
        }

        return $rows;
    }

    public function testInstallmentsAreCollectedOnTheirDay(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        [$bank, $till] = $this->lender($c, '5000');
        $clara = $c->figure('Clara');
        $account = $c->account($clara, '100');
        $case = $this->loan($c, $clara, $c, $bank, '1200', ['annualRate' => '52'], ['payoutAccount' => $account->number, 'directDebit' => true]);
        self::assertSame('active', $case->status);
        self::assertAmount('3800', $c->balance($till));
        self::assertAmount('1300', $c->balance($account));

        // Sechs Wochen mit mehreren Läufen am Tag: sechs Raten, jede einmal.
        $this->w->run(43 * 3, 28800);
        $case = $c->case($case->id);
        self::assertSame('repaid', $case->status);
        $records = self::records($c, $case->id);
        self::assertCount(6, $records);
        $schedule = $case->value('schedule');
        self::assertSame(\array_map(static fn (array $r): string => Num::plain($r['payment']), $schedule), \array_column($records, 0));
        $paid = (string)Num::sum(\array_column($records, 0));
        $interest = (string)Num::sum(\array_column($records, 1));
        self::assertAmount($case->value('totalInterest')['amount'], $interest);
        self::assertAmount((string)Num::of('1300')->minus(Num::of($paid)), $c->balance($account));
        self::assertAmount((string)Num::of('5000')->plus(Num::of($interest)), $c->balance($till));
        $sum = $c->wisim->loans()->summary($c->state, $bank->id)[$c->asset()];
        self::assertSame([0, '1200', '0', Num::plain($interest)], [$sum['count'], $sum['disbursed'], $sum['outstanding'], $sum['interest']]);
        self::assertSound($c);
        self::assertNoHolds($c);
        self::assertSame([], $this->w->errors);
    }

    public function testArrearsAreRemindedOnceAndCaughtUp(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        [$bank, $till] = $this->lender($c);
        $clara = $c->figure('Clara');
        $account = $c->account($clara);
        $case = $this->loan($c, $clara, $c, $bank, '600', ['annualRate' => '0', 'installments' => 6, 'lateFee' => '5'], ['payoutAccount' => $account->number, 'directDebit' => true]);
        // Clara gibt fast alles aus. Die erste Rate geht noch, die zweite und dritte nicht.
        $shop = $c->account($c->company('Handelshaus', $c->figure('Milan'), true), '20');
        $c->wisim->ledger()->transfer($c->state, 'einkauf', $account->number, $shop->number, $c->asset(), '450');
        $this->w->run(8 * 2, 43200);
        self::assertAmount('50', $c->balance($account));
        self::assertSame('active', $c->case($case->id)->status);
        $this->w->run(14 * 2, 43200);
        $late = $c->case($case->id);
        self::assertSame('overdue', $late->status);
        self::assertAmount('50', $c->balance($account));
        $reminders = \array_values(\array_filter($c->node->cases()->entries($c->state, $case->id), static fn (array $e): bool => $e['action'] === 'remind'));
        self::assertSame([2, 3], \array_map(static fn (array $e): int => $e['data']['overdueUpTo'], $reminders), 'Je versäumter Rate eine Mahnung.');
        self::assertAmount('105', $reminders[0]['data']['overdueAmount']['amount']);
        self::assertAmount('210', $reminders[1]['data']['overdueAmount']['amount']);
        self::assertSame(['due' => '210.00', 'overdue' => '210.00', 'payoff' => '510.00', 'outstanding' => '500.00', 'fees' => '10.00'], $c->wisim->loans()->amounts($late, $c->wisim->loans()->plan($c->state, $late)));

        // Etwas Geld kommt: Gebühren und die älteste Rate gehen zuerst, der Rest bleibt überfällig.
        $c->wisim->ledger()->transfer($c->state, 'lohn-1', $shop->number, $account->number, $c->asset(), '100');
        $this->w->run(1);
        self::assertSame('overdue', $c->case($case->id)->status);
        self::assertAmount('40', $c->balance($account));
        $c->wisim->ledger()->transfer($c->state, 'lohn-2', $shop->number, $account->number, $c->asset(), '350');
        $this->w->run(1);
        self::assertSame('active', $c->case($case->id)->status);
        self::assertAmount('290', $c->balance($account));
        $this->w->run(1);
        self::assertAmount('290', $c->balance($account), 'Ein weiterer Lauf bucht nichts mehr ab.');

        // Danach läuft es weiter, bis das Konto wieder leer ist. Die Bank kündigt und erlässt den Rest.
        $this->w->run(14 * 2, 43200);
        self::assertAmount('90', $c->balance($account));
        $this->w->run(9 * 2, 43200);
        $case = $c->case($case->id);
        self::assertSame('overdue', $case->status);
        $c->node->cases()->act($c->state, $case->id, Actor::system('Bank'), $bank->id, 'call', ['callReason' => 'Seit Wochen keine Rate']);
        $this->w->run(3, 86400);
        $called = $c->case($case->id);
        self::assertSame('called', $called->status);
        self::assertAmount('105', $called->value('dueAmount')['amount']);
        self::assertAmount('90', $c->balance($account));
        $c->wisim->ledger()->transfer($c->state, 'lohn-3', $shop->number, $account->number, $c->asset(), '20');
        $this->w->run(1);
        self::assertSame('repaid', $c->case($case->id)->status);
        self::assertAmount('5', $c->balance($account));
        self::assertAmount('100015', $c->balance($till), 'Der Kredit ist zurück, dazu drei Mahngebühren.');
        self::assertAmount('600', (string)Num::sum(\array_column(self::records($c, $case->id), 2)));
        self::assertSound($c);
        self::assertNoHolds($c);
        self::assertSame([], $this->w->errors);
    }

    public function testExtraRepaymentShortensOrLowersThePlan(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        [$bank, $till] = $this->lender($c);
        $clara = $c->figure('Clara');
        $account = $c->account($clara, '5000');
        $loans = $c->wisim->loans();
        $start = $c->wisim->depth()->day($this->w->clock->now());
        foreach (['shorter' => 'kürzer', 'lower' => 'kleiner'] as $effect => $word) {
            $before = $c->balance($till);
            $case = $this->loan($c, $clara, $c, $bank, '1200', ['annualRate' => '52', 'extraEffect' => $effect], ['payoutAccount' => $account->number, 'directDebit' => true]);
            $regular = $case->value('schedule');
            // 52 Prozent im Jahr sind knapp ein Prozent je Woche: 11,97 Zinsen in der ersten Rate.
            self::assertSame(['11.97', '207.04'], [$regular[0]['interest'], $regular[0]['payment']]);
            $case = $loans->pay($c->state, Country::actor($clara), $case->id, $account->number, '600');
            $case = $c->case($case->id);
            // 207,04 decken die laufende Rate, 392,96 senken die Restschuld.
            self::assertSame('active', $case->status);
            self::assertAmount((string)Num::of('1200')->minus(Num::of('588.03')), $case->value('outstanding')['amount']);
            $plan = $loans->plan($c->state, $case);
            $rows = $plan->rows($start);
            self::assertSame('paid', $rows[0]['status']);
            self::assertAmount('611.97', (string)Num::sum(\array_column(\array_slice($rows, 1), 'principal')));
            self::assertSame($effect === 'shorter' ? ['207.04', '207.04', '207.04', '207.04', '3.16'] : ['207.04', '126.08', '126.08', '126.08', '126.08', '126.08'], \array_column($rows, 'payment'), "Der Plan wird {$word}.");
            // Eine zweite Sondertilgung am selben Tag zahlt keine Zinsen für einen Abstand, der noch nicht läuft.
            $loans->pay($c->state, Country::actor($clara), $case->id, $account->number, '100');
            self::assertSame(['100', '0', '100'], self::records($c, $case->id)[1]);

            // Mehr als die Ablösung nimmt die Bank nicht an, genau die Ablösung beendet den Kredit.
            $payoff = $loans->amounts($c->case($case->id), $loans->plan($c->state, $c->case($case->id)))['payoff'];
            self::assertSame('511.97', $payoff);
            try {
                $loans->pay($c->state, Country::actor($clara), $case->id, $account->number, '511.98');
                self::fail('Zu viel');
            } catch (UserError $e) {
                self::assertStringContainsString('511,97', $e->getMessage());
            }
            $this->w->run(2, 86400);
            self::assertCount(2, self::records($c, $case->id), 'Die laufende Rate ist schon bezahlt.');
            $loans->pay($c->state, Country::actor($clara), $case->id, $account->number, $payoff);
            self::assertSame('repaid', $c->case($case->id)->status);
            self::assertAmount((string)Num::of($before)->plus('11.97'), $c->balance($till));
        }
        self::assertSound($c);
        self::assertNoHolds($c);
    }

    public function testLoanAcrossTheBorderSurvivesOutages(): void
    {
        $na = $this->country('Navaria', 'accounts', 'MAR');
        $so = $this->country('Sorben', 'accounts', 'TAL');
        $this->connect($na, $so);
        [$bank, $till] = $this->lender($so);
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '1000');
        $na->wisim->currencies()->configurePair($na->state, $na->asset(), $so->asset(), 'fixed', '0');
        $na->wisim->currencies()->setRate($na->state, $na->asset(), $so->asset(), '1', 'central_bank');
        $na->node->entities()->resolve($bank->address);
        $so->node->entities()->resolve($clara->address);
        $this->w->network->recorded = [];
        $case = $this->loan($na, $clara, $so, $bank, '600', ['annualRate' => '52', 'installments' => 4], ['payoutAccount' => $account->number, 'directDebit' => true]);
        $this->w->run(3, 60);
        self::assertSame('active', $na->case($case->id)->status);
        self::assertAmount('600', $na->balance($account, $so->asset()));
        self::assertAmount('99400', $so->balance($till));
        self::assertMirrored($na, $na->bank()->id, $so, $so->bank()->id, $so->asset());

        // Jede Woche geht etwas anderes schief.
        $network = $this->w->network;
        $this->w->run(6 * 2, 43200);
        $network->loseResponses = ['sorben.example' => 3, 'navaria.example' => 3];
        $this->w->run(5, 21600);
        $this->w->run(5 * 2, 43200);
        // Die Bank ist am zweiten Fälligkeitstag nicht erreichbar.
        $so->isDown(true);
        $this->w->run(3 * 4, 21600);
        self::assertCount(1, self::records($na, $case->id));
        $so->isDown(false);
        $this->w->run(8, 3600);
        self::assertCount(2, self::records($na, $case->id));
        // Die dritte Rate kommt an, die Akte aber erst nach dem Ausfall des Kunden.
        $this->w->run(2 * 2, 43200);
        $network->loseResponses = ['sorben.example' => 1];
        $na->isDown(true);
        $this->w->run(4 * 2, 43200);
        $na->isDown(false);
        $this->w->run(8, 3600);
        foreach ([...$network->recorded, ...\array_reverse($network->recorded)] as [$url, $body, $host]) {
            if (\str_contains($url, '/inbox')) {
                $network->route($host, 'POST', $url, $body, []);
            }
        }
        $this->w->run(14 * 2, 43200);

        $end = $so->case($case->id);
        self::assertSame('repaid', $end->status, \json_encode(self::records($so, $case->id)));
        $this->assertSameCase($case->id, $na, $so);
        $records = self::records($so, $case->id);
        self::assertSame(\array_map(static fn (array $r): string => Num::plain($r['payment']), $end->value('schedule')), \array_column($records, 0), 'Vier Raten, jede genau einmal.');
        $paid = Num::sum(\array_column($records, 0));
        self::assertAmount((string)Num::of('99400')->plus($paid), $so->balance($till));
        self::assertCount(5, $na->cases('payment.transfer'));
        self::assertCount(5, $so->cases('payment.transfer'));
        // Clara hatte 600 TAL aus dem Kredit, die Zinsen kosten sie eigenes Geld.
        $interest = $paid->minus(600);
        self::assertAmount($end->value('totalInterest')['amount'], (string)$interest);
        self::assertTrue(Num::of($na->balance($account))->isLessThan(1000));
        self::assertMirrored($na, $na->bank()->id, $so, $so->bank()->id, $so->asset());
        self::assertSound($na, $so);
        self::assertNoHolds($na, $so);
        self::assertSame([], $this->w->errors);
    }

    public function testForeignCustomerWithAccountAtTheBank(): void
    {
        $na = $this->country('Navaria', 'manual');
        $so = $this->country('Sorben', 'accounts', 'TAL');
        $this->connect($na, $so);
        [$bank, $till] = $this->lender($so);
        $clara = $na->figure('Clara');
        $na->node->entities()->resolve($bank->address);
        $opened = $na->node->cases()->open($na->state, Country::actor($clara), 'bank.account', $clara->id, ['customer' => [$clara->id], 'bank' => [$bank->id]], ['accountKind' => 'current', 'purpose' => 'Kredit']);
        $this->w->run(3);
        $number = (string)$na->case($opened->id)->value('accountNumber');
        $case = $this->loan($na, $clara, $so, $bank, '500', ['annualRate' => '0', 'installments' => 5], ['payoutAccount' => $number, 'payoutBank' => $bank->reference(), 'directDebit' => true]);
        self::assertSame('active', $case->status);
        self::assertAmount('500', $so->balance($number));
        $this->w->run(7 * 2 + 1, 43200);
        self::assertAmount('400', $so->balance($number));
        self::assertAmount('99600', $so->balance($till));

        // Clara zahlt aus ihrem Staat heraus eine Sondertilgung vom selben Konto.
        $na->wisim->loans()->pay($na->state, Country::actor($clara), $case->id, "{$bank->id}|{$number}", '250');
        $this->w->run(3);
        self::assertAmount('150', $so->balance($number));
        self::assertAmount('150', $na->case($case->id)->value('outstanding')['amount']);
        // Mehr als auf dem Konto liegt, lehnt die Bank sofort ab.
        $so->wisim->ledger()->transfer($so->state, 'weg', $number, $till->number, $so->asset(), '100');
        try {
            $na->wisim->loans()->pay($na->state, Country::actor($clara), $case->id, "{$bank->id}|{$number}", '120');
            self::fail('Clara erfährt sofort, dass das Geld nicht reicht.');
        } catch (UserError $e) {
            self::assertStringContainsString('reicht nicht aus', $e->getMessage());
        }
        $this->w->run(3);
        self::assertNull($na->case($case->id)->pending);
        self::assertCount(2, self::records($so, $case->id));
        self::assertAmount('50', $so->balance($number));
        self::assertSame([], $na->node->db->all('SELECT * FROM {bank_entry}'));
        self::assertSound($so);
        self::assertNoHolds($so);
    }

    public function testLoanByHandAndWithBooksOnOneSide(): void
    {
        // Niemand führt Konten: alles wird gemeldet und bestätigt.
        $na = $this->country('Navaria', 'manual');
        $so = $this->country('Sorben', 'manual');
        $this->connect($na, $so);
        $clara = $na->figure('Clara');
        $milan = $so->figure('Milan');
        $bank = $so->node->entities()->create($so->state, 'institution', 'Sparkasse Sorben');
        $position = $so->node->authority()->createPosition($so->state, $bank, 'Leiter', ['bank.loan.*', 'wisim.*']);
        $so->node->authority()->appoint($so->state, $position, $milan, Actor::system());
        $na->node->entities()->resolve($bank->address);
        $asset = Money::asset(['currency' => 'TAL', 'issuer' => $so->id]);
        $case = $na->wisim->loans()->apply($na->state, Country::actor($clara), $clara->id, $bank->id, $asset, '300', 'Boot', ['installments' => 3, 'interval' => 'month']);
        $this->w->run(2);
        $act = static fn (Country $c, Entity $who, Entity $party, string $action, array $data = []): CaseFile => $c->node->cases()->act($c->state, $case->id, Country::actor($who), $party->id, $action, $data);
        $act($so, $milan, $bank, 'offer', ['annualRate' => '12']);
        $this->w->run(2);
        self::assertSame(['102.01', '102.01', '102.00'], \array_column($na->case($case->id)->value('schedule'), 'payment'));
        $act($na, $clara, $clara, 'accept');
        $this->w->run(2);
        $act($so, $milan, $bank, 'disburse', ['payoutMethod' => 'cash', 'payoutNote' => 'Im Forum übergeben']);
        $this->w->run(2);
        $loans = $na->wisim->loans();
        $loans->pay($na->state, Country::actor($clara), $case->id, '', '102.01', ['method' => 'cash']);
        $this->w->run(2);
        try {
            $loans->pay($na->state, Country::actor($clara), $case->id, '', '102.01');
            self::fail('Die erste Meldung ist noch offen.');
        } catch (UserError $e) {
            self::assertStringContainsString('noch nicht verbucht', $e->getMessage());
        }
        $act($so, $milan, $bank, 'rejectReport', ['reason' => 'Nichts angekommen']);
        $this->w->run(2);
        $loans->pay($na->state, Country::actor($clara), $case->id, '', '102.01', ['method' => 'cash']);
        $this->w->run(2);
        $report = $so->wisim->loans()->openReport($so->state, $so->case($case->id));
        $so->wisim->loans()->record($so->state, Country::actor($milan), $case->id, $report['data']['reportedAmount']);
        $this->w->run(2);
        self::assertSame([['102.01', '3', '99.01']], self::records($na, $case->id));
        // Über die allgemeine Akte lässt sich kein Betrag unter falscher Bezeichnung festhalten.
        try {
            $act($so, $milan, $bank, 'recordFinal', ['received' => ['amount' => '5', 'currency' => 'TAL', 'issuer' => $so->id]]);
            self::fail('Das war nicht die letzte Zahlung.');
        } catch (ProtocolError | UserError $e) {
            self::assertStringContainsString('passt nicht', $e->getMessage());
        }
        // Von Hand geführte Staaten mahnen nur von Hand.
        $this->w->run(2, 70 * 86400);
        self::assertSame('active', $so->case($case->id)->status);
        $act($so, $milan, $bank, 'remind');
        $act($so, $milan, $bank, 'call', ['callReason' => 'Keine Antwort']);
        $act($so, $milan, $bank, 'waive', ['waiveNote' => 'Aus Freundschaft']);
        $this->w->run(2);
        self::assertSame('waived', $na->case($case->id)->status);
        $this->assertSameCase($case->id, $na, $so);

        // Jetzt führt Navaria Konten, die Bank weiter nicht: Beide Beträge laufen über das Verrechnungskonto.
        $dc = $this->country('Dorfen', 'accounts', 'DOR');
        $this->connect($dc, $so);
        $dc->node->entities()->resolve($bank->address);
        $otto = $dc->figure('Otto');
        $account = $dc->account($otto, '50');
        $case = $dc->wisim->loans()->apply($dc->state, Country::actor($otto), $otto->id, $bank->id, $dc->asset(), '100', 'Zelt', ['installments' => 2, 'interval' => 'week']);
        $this->w->run(2);
        $so->node->cases()->act($so->state, $case->id, Country::actor($milan), $bank->id, 'offer', ['annualRate' => '0', 'principal' => ['amount' => '100', 'currency' => 'DOR', 'issuer' => $dc->id]]);
        $this->w->run(2);
        $dc->node->cases()->act($dc->state, $case->id, Country::actor($otto), $otto->id, 'accept', ['payoutAccount' => $account->number]);
        $this->w->run(2);
        $so->node->cases()->act($so->state, $case->id, Country::actor($milan), $bank->id, 'disburse', ['payoutMethod' => 'transfer']);
        $this->w->run(2);
        self::assertAmount('150', $dc->balance($account));
        $dc->wisim->loans()->pay($dc->state, Country::actor($otto), $case->id, $account->number, '100');
        $this->w->run(2);
        self::assertAmount('50', $dc->balance($account));
        $so->node->cases()->act($so->state, $case->id, Country::actor($milan), $bank->id, 'rejectReport', ['reason' => 'Falsches Konto']);
        $this->w->run(2);
        self::assertAmount('150', $dc->balance($account), 'Das Geld ist zurück.');
        $dc->wisim->loans()->pay($dc->state, Country::actor($otto), $case->id, $account->number, '100');
        $this->w->run(2);
        $so->wisim->loans()->record($so->state, Country::actor($milan), $case->id, ['amount' => '100', 'currency' => 'DOR', 'issuer' => $dc->id]);
        $this->w->run(2);
        self::assertSame('repaid', $dc->case($case->id)->status);
        self::assertAmount('50', $dc->balance($account));
        self::assertSound($dc);
        self::assertNoHolds($dc);
        self::assertSame([], $this->w->errors);
    }

    public function testRefusalsAndEmptyTill(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $bank = $c->bank();
        $clara = $c->figure('Clara');
        $account = $c->account($clara, '10');
        $case = $this->loan($c, $clara, $c, $bank, '1000', ['installments' => 2], ['payoutAccount' => $account->number]);
        self::assertSame('accepted', $case->status, 'Ohne Geschäftskonto kann die Bank nicht auszahlen.');
        $till = $c->account($bank, '400');
        $this->w->run(2);
        self::assertSame('accepted', $c->case($case->id)->status);
        self::assertAmount('400', $c->balance($till));
        // Verspätet ausgezahlt: Der Plan beginnt neu.
        $first = $case->value('firstDue');
        $this->w->run(1, 20 * 86400);
        $c->wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $till->number, '600', 'Einlage');
        $this->w->run(1);
        $active = $c->case($case->id);
        self::assertSame('active', $active->status);
        self::assertGreaterThan($first, $active->value('firstDue'));
        self::assertSame($active->value('firstDue'), $c->wisim->loans()->plan($c->state, $active)->nextDue());
        self::assertAmount('0', $c->balance($till));

        // Ohne Einzugserlaubnis mahnt die Bank erst nach ein paar Tagen.
        $this->w->run(1, 8 * 86400);
        self::assertSame('active', $c->case($case->id)->status);
        $this->w->run(1, 3 * 86400);
        self::assertSame('overdue', $c->case($case->id)->status);

        // Abgelaufenes Angebot, fremdes Konto, Bank ohne Kreditgeschäft
        $loans = $c->wisim->loans();
        $second = $loans->apply($c->state, Country::actor($clara), $clara->id, $bank->id, $c->asset(), '50', 'Fahrrad');
        $act = static fn (string $party, string $action, array $data): CaseFile => $c->node->cases()->act($c->state, $second->id, Actor::system(), $party, $action, $data);
        $act($bank->id, 'offer', ['annualRate' => '3', 'validUntil' => $c->wisim->depth()->day($this->w->clock->now())]);
        $foreign = $c->account($c->figure('Milan'));
        foreach ([[['payoutAccount' => $foreign->number], 'Girokonto des Kunden'], [['directDebit' => true], 'braucht es ein Konto']] as [$data, $message]) {
            try {
                $act($clara->id, 'accept', $data);
                self::fail($message);
            } catch (UserError | ProtocolError $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->w->clock->advance(2 * 86400);
        try {
            $act($clara->id, 'accept', []);
            self::fail('Das Angebot ist abgelaufen.');
        } catch (UserError | ProtocolError $e) {
            self::assertStringContainsString('abgelaufen', $e->getMessage());
        }
        foreach ([['annualRate' => '-1'], ['annualRate' => '3', 'installments' => 121], ['annualRate' => '3', 'firstDue' => '2020-01-01'], ['annualRate' => '3', 'principal' => ['amount' => '1.001', 'currency' => 'TAL', 'issuer' => $c->id]]] as $wrong) {
            try {
                $act($bank->id, 'offer', $wrong);
                self::fail(\json_encode($wrong));
            } catch (UserError | ProtocolError) {
                self::addToAssertionCount(1);
            }
        }
        $c->wisim->banks()->configure($c->state, $bank->id, ['loans' => false], true);
        try {
            $loans->apply($c->state, Country::actor($clara), $clara->id, $bank->id, $c->asset(), '50', 'Fahrrad');
            self::fail('Diese Bank vergibt keine Kredite.');
        } catch (UserError | ProtocolError $e) {
            self::assertStringContainsString('vergibt derzeit keine Kredite', $e->getMessage());
        }
        self::assertSound($c);
        self::assertNoHolds($c);
    }

    private static function see(Browser $browser, string ...$texts): void
    {
        $plain = \preg_replace('/\s+/u', ' ', \html_entity_decode(\strip_tags(\str_replace('<', ' <', $browser->html))));
        foreach ($texts as $text) {
            self::assertStringContainsString($text, $plain);
        }
    }

    /** Eine Anwendung der Bank nennt Claras Konto. Ohne Meldung und ohne Einzugserlaubnis darf sie es nicht belasten. */
    public function testBankDebitsOnlyWithPermission(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $clara = $c->figure('Clara');
        $bank = $c->company('Kreditbüro', $c->figure('Nora'), true);
        $c->wisim->banks()->create($c->state, $bank);
        $till = $c->account($bank, '500');
        $account = $c->account($clara, '1000');
        $case = $this->loan($c, $clara, $c, $bank, '200', ['installments' => 2], ['payoutAccount' => $account->number, 'directDebit' => false]);
        self::assertSame('active', $case->status);
        self::assertAmount('1200', $c->balance($account));
        $answer = $c->app($bank, ['*'])('POST', "cases/{$case->id}/actions", ['party' => $bank->id, 'action' => 'recordFinal', 'data' => ['received' => $c->money('200'), '_account' => $account->number]]);
        self::assertAmount('1200', $c->balance($account));
        self::assertAmount('300', $c->balance($till), 'Antwort ' . $answer['status']);
    }

    /** Die Bank in Sorben hat ihr Konto in Navaria. Claras Rate kommt dort an, und Sorben erfährt es durch die Meldung. */
    public function testInstallmentToAnAccountInTheCustomersState(): void
    {
        $na = $this->country('Navaria', 'accounts', 'TAL');
        $so = $this->country('Sorben', 'manual');
        $this->connect($na, $so);
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '1000');
        $bank = $so->node->entities()->create($so->state, 'company', 'Milans Bank');
        $till = $na->wisim->banks()->openAccount($na->state, $na->bank()->id, $na->node->entities()->resolve($bank->address));
        $so->meet($na->bank());
        $na->meet($bank);
        $case = $na->open('bank.loan', $clara, ['customer' => [$clara->id], 'bank' => [$bank->id]], ['amount' => $na->money('200'), 'purpose' => 'Boot']);
        $so->act($case->id, $bank, 'offer', ['annualRate' => '0', 'installments' => 2, 'interval' => 'month', 'payeeAccount' => $till->formatted(), 'payeeBank' => ['id' => $na->bank()->id, 'name' => $na->bank()->name]]);
        $na->act($case->id, $clara, 'accept', ['payoutAccount' => $account->number]);
        $so->act($case->id, $bank, 'disburse', ['payoutMethod' => 'cash']);
        $this->w->run(2);
        $na->wisim->loans()->pay($na->state, Country::actor($clara), $case->id, $account->number, '100');
        $this->w->run(4, 7200);
        self::assertAmount('900', $na->balance($account));
        self::assertAmount('100', $na->balance($till));
        $so->wisim->loans()->record($so->state, Actor::system('Test'), $case->id, $na->money('100'));
        $this->w->run(2);
        self::assertAmount('100', (string)$na->wisim->loans()->plan($na->state, $na->case($case->id))?->outstanding());
        self::assertAmount('900', $na->balance($account));
        self::assertAmount('100', $na->balance($till), 'Die Bestätigung bucht nicht noch einmal.');
        self::assertSame([], $this->w->errors);
    }

    public function testPagesForCustomerAndBank(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $nora = $c->figure('Nora');
        $clara = $c->figure('Clara');
        $c->figure('Milan');
        $bank = $c->bank();
        $position = $c->node->authority()->createPosition($c->state, $bank, 'Bankleitung', ['*']);
        $c->node->authority()->appoint($c->state, $position, $nora, Actor::system());
        $till = $c->account($bank, '10000');
        $account = $c->account($clara, '500');
        $customer = $c->browser('Clara');
        $banker = $c->browser('Nora');
        $asset = $c->asset();

        // Antrag mit Fehlern, dann richtig
        $customer->get('bank/banken/' . $bank->id);
        $customer->follow('#^wirtschaft/kredite/neu#');
        $customer->submit('Antrag senden', ['amount' => ['amount' => '1.200', 'unit' => $asset], 'installments' => '500', 'purpose' => 'Neues Boot']);
        self::see($customer, 'Möglich sind 1 bis 120 Raten.');
        self::assertStringContainsString('value="Neues Boot"', $customer->html);
        self::assertStringContainsString('value="1200"', $customer->html, 'Der Betrag bleibt nach einem Fehler derselbe.');
        $customer->submit('Antrag senden', ['installments' => '6', 'interval' => 'week', 'collateral' => 'Das Boot selbst']);
        self::see($customer, 'Der Antrag ist bei der Bank.', 'Kredit: Neues Boot', '1.200,00 TAL', 'Das Boot selbst');
        $id = $c->cases('bank.loan')[0]->id;
        $route = 'wirtschaft/kredite/' . $id;

        // Die Bank bietet an, bessert nach, der Kunde nimmt an.
        $banker->get('bank/banken/' . $bank->id);
        self::see($banker, 'Kreditanträge', 'Neues Boot', 'Clara');
        $banker->follow('#^' . $route . '#');
        $banker->submit('Angebot senden', ['annualRate' => 'viel']);
        self::see($banker, 'Zins im Jahr');
        $banker->submit('Angebot senden', ['annualRate' => '52', 'lateFee' => '7,50', 'terms' => 'Das Boot bleibt im Hafen.']);
        self::see($banker, 'Das Angebot ist beim Kunden.', 'Angebot der Bank', '207,04', '42,23 TAL');
        $banker->submit('Neues Angebot senden', ['annualRate' => '0', 'extraEffect' => 'lower']);
        $customer->get($route);
        self::see($customer, 'Tilgungsplan', '200,00', 'senkt die Raten', 'Das Boot bleibt im Hafen.');
        self::assertStringNotContainsString('207,04', $customer->html);
        $customer->submit('Angebot annehmen', ['account' => $account->number, 'directDebit' => '']);
        self::see($customer, 'Der Kredit ist angenommen.');
        $this->w->run(1);
        $customer->get($route);
        self::see($customer, 'Restschuld', 'Die nächste Rate: 200,00 TAL', 'vom Kunden selbst gezahlt');
        self::assertAmount('1700', $c->balance($account));

        // Zahlen: die Rate, eine Sondertilgung, zu viel
        $customer->submit('Zahlen', ['what' => 'next']);
        self::see($customer, 'Die Zahlung ist beauftragt.');
        $this->w->run(1);
        $customer->get($route);
        self::see($customer, 'Bezahlt', 'Zahlungen', '1.000,00 TAL');
        $customer->submit('Zahlen', ['what' => 'other', 'amount' => '5.000']);
        self::see($customer, 'Mehr nimmt die Bank nicht an');
        $customer->submit('Zahlen', ['what' => 'other', 'amount' => '100']);
        $this->w->run(1);
        $customer->get($route);
        self::see($customer, '180,00', 'Danach neuer Plan.');
        self::assertAmount('1400', $c->balance($account));

        // Verzug, Mahnung und Kündigung von Hand, Zahlung in bar, Erlass
        $this->w->run(1, 15 * 86400);
        $banker->get($route);
        self::see($banker, 'überfällig: 180,00 TAL');
        $banker->submit('Mahnung senden', ['reminderFee' => '8']);
        self::see($banker, 'Vereinbart sind höchstens 7,50 TAL je Mahnung.');
        $banker->submit('Mahnung senden', ['reminderFee' => '7,50', 'reminderNote' => 'Bitte zahlen Sie bald.']);
        self::see($banker, 'Die Mahnung ist verschickt.', 'Bitte zahlen Sie bald.', '187,50 TAL');
        $customer->get('wirtschaft/kredite');
        self::see($customer, 'Neues Boot', 'überfällig seit', 'Im Verzug');
        $customer->get($route);
        $customer->submit('Zahlung melden', ['what' => 'other', 'amount' => '87,50', 'method' => 'cash', 'paymentNote' => 'Im Hafen übergeben']);
        self::see($customer, 'Die Zahlung ist gemeldet.');
        $banker->get($route);
        self::see($banker, 'Zahlung prüfen', 'Im Hafen übergeben', '87,50 TAL');
        $banker->submit('Zurückweisen', ['reason' => 'Das war nur ein Versprechen']);
        $customer->get($route);
        self::see($customer, 'Das war nur ein Versprechen');
        $banker->get($route);
        $banker->submit('Eingang festhalten', ['received' => ['amount' => '107,50', 'unit' => $asset], 'recordNote' => 'Barzahlung']);
        self::see($banker, 'Die Zahlung ist festgehalten.', 'Gebühren: 7,50 TAL.', 'offen: 80,00');
        $banker->submit('Kredit kündigen', ['callReason' => 'Zu oft im Verzug']);
        self::see($banker, 'Der Kredit ist gekündigt.', 'Alles ist sofort fällig');
        self::assertGreaterThan(3, $customer->crawl('Clara', 'wirtschaft'));
        self::assertGreaterThan(3, $banker->crawl('Nora', 'wirtschaft'));
        $c->gameMaster()->crawl('Spielleitung', 'wirtschaft');
        $banker->get('bank/banken/' . $bank->id);
        self::see($banker, 'Davon im Verzug', '800,00 TAL', '7,50 TAL');
        $banker->get($route);
        $banker->submit('Restschuld erlassen', ['waiveNote' => 'Zum Nationalfeiertag']);
        self::see($banker, 'erlassen', 'Zum Nationalfeiertag');
        self::assertSame('waived', $c->case($id)->status);

        // Lange Pläne stehen gekürzt auf der Seite. Ausschlagen, ablehnen, zurückziehen, keine Anträge mehr.
        $apply = function (string $purpose) use ($c, $customer, $bank, $asset): string {
            $customer->get('wirtschaft/kredite/neu', ['bank' => $bank->id]);
            $customer->submit('Antrag senden', ['amount' => ['amount' => '90', 'unit' => $asset], 'purpose' => $purpose, 'installments' => '40']);

            return 'wirtschaft/kredite/' . $c->cases('bank.loan')[0]->id;
        };
        $this->w->clock->advance(5);
        $second = $apply('Garten');
        $banker->get($second);
        $banker->submit('Angebot senden', ['annualRate' => '3']);
        $customer->get($second);
        self::see($customer, 'Alle 40 Raten');
        $customer->submit('Angebot ausschlagen', ['reason' => 'Zu teuer']);
        self::see($customer, 'Zu teuer');
        $this->w->clock->advance(5);
        $third = $apply('Rakete');
        $banker->get($third);
        $banker->submit('Kredit ablehnen', ['reason' => 'Zu gefährlich']);
        self::see($banker, 'Zu gefährlich');
        $this->w->clock->advance(5);
        $apply('Doch nicht');
        $customer->submit('Antrag zurückziehen');
        self::see($customer, 'Der Antrag ist zurückgezogen.');
        $banker->get('bank/banken/' . $bank->id);
        $banker->submit('Regeln speichern', ['loans' => '']);
        self::assertFalse($c->wisim->banks()->find($c->state, $bank->id)['config']['loans']);
        $customer->get('wirtschaft/kredite', ['stand' => 'fertig']);
        self::see($customer, 'Rakete', 'Garten', 'Doch nicht', 'Restschuld erlassen');

        // Milan sieht davon nichts und kann nichts tun.
        $stranger = $c->browser('Milan');
        $stranger->get('wirtschaft/kredite', ['stand' => 'alle']);
        self::assertStringNotContainsString('Rakete', $stranger->html);
        $stranger->get($route);
        self::assertContains($stranger->page->status, [403, 404]);
        self::assertAmount('9100', $c->balance($till));
        self::assertSound($c);
        self::assertNoHolds($c);
        self::assertSame([], $this->w->errors);
    }

    public function testPagesByHandAndAcrossTheBorder(): void
    {
        // Navaria führt keine Konten. Clara hat eins bei der Bank in Sorben, bei der sie den Kredit nimmt.
        $na = $this->country('Navaria', 'manual');
        $so = $this->country('Sorben', 'accounts', 'TAL');
        $this->connect($na, $so);
        $bank = $so->bank();
        $so->account($bank, '1000');
        $nora = $so->figure('Nora');
        $so->node->authority()->appoint($so->state, $so->node->authority()->createPosition($so->state, $bank, 'Leitung', ['*']), $nora, Actor::system());
        $clara = $na->figure('Clara');
        $na->node->entities()->resolve($bank->address);
        $na->node->cases()->open($na->state, Country::actor($clara), 'bank.account', $clara->id, ['customer' => [$clara->id], 'bank' => [$bank->id]], ['accountKind' => 'current']);
        $this->w->run(3);
        $number = (string)$na->cases('bank.account')[0]->value('accountNumber');
        $na->wisim->currencies()->learn($na->state, $so->asset());
        $customer = $na->browser('Clara');
        $banker = $so->browser('Nora');
        $customer->get('wirtschaft/kredite/neu');
        $customer->submit('Antrag senden', ['other' => $bank->address, 'amount' => ['amount' => '100', 'unit' => $so->asset()], 'purpose' => 'Werkzeug', 'installments' => '2', 'interval' => 'week']);
        self::see($customer, 'Der Antrag ist bei der Bank.');
        $this->w->run(2);
        $id = $so->cases('bank.loan')[0]->id;
        $banker->get('wirtschaft/kredite/' . $id);
        $banker->submit('Angebot senden', ['annualRate' => '0']);
        $this->w->run(2);
        $customer->get('wirtschaft/kredite/' . $id);
        $customer->submit('Angebot annehmen', ['account' => "{$bank->id}|{$number}", 'directDebit' => '1']);
        $this->w->run(3);
        $customer->get('wirtschaft/kredite/' . $id);
        self::see($customer, 'automatisch von diesem Konto gezahlt', 'Restschuld');
        self::assertAmount('100', $so->balance($number));
        $customer->submit('Zahlen', ['what' => 'payoff']);
        $this->w->run(3);
        $customer->get('wirtschaft/kredite/' . $id);
        self::see($customer, 'Der Kredit ist vollständig getilgt.');
        self::assertAmount('0', $so->balance($number));

        // Derselbe Weg ohne Konto: Bank zahlt bar aus, Clara meldet, die Bank bestätigt weniger.
        $case = $na->wisim->loans()->apply($na->state, Country::actor($clara), $clara->id, $bank->id, $so->asset(), '60', 'Farbe', ['installments' => 2, 'interval' => 'week']);
        $this->w->run(2);
        $route = 'wirtschaft/kredite/' . $case->id;
        $banker->get($route);
        $banker->submit('Angebot senden', ['annualRate' => '0']);
        $this->w->run(2);
        $customer->get($route);
        $customer->submit('Angebot annehmen', ['account' => '']);
        $this->w->run(2);
        $banker->get($route);
        $banker->submit('Auszahlung festhalten', ['payoutMethod' => 'cash']);
        $this->w->run(2);
        $customer->get($route);
        $customer->submit('Zahlung melden', ['what' => 'next', 'method' => 'cash']);
        $this->w->run(2);
        $banker->get($route);
        $banker->submit('Eingang festhalten', ['received' => ['amount' => '25', 'unit' => $so->asset()]]);
        $this->w->run(2);
        $customer->get($route);
        self::see($customer, '35,00 TAL', 'offen: 5,00');
        $customer->crawl('Clara', 'wirtschaft');
        $this->assertSameCase($case->id, $na, $so);
        self::assertSound($so);
        self::assertSame([], $this->w->errors);
    }

    public function testApi(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        [$bank, $till] = $this->lender($c, '1000');
        $clara = $c->figure('Clara');
        $nora = $c->figure('Nora');
        $c->node->authority()->appoint($c->state, $c->node->authority()->createPosition($c->state, $bank, 'Leitung', ['*']), $nora, Actor::system());
        $account = $c->account($clara);
        $tokens = [
            'clara' => $c->node->apps()->create($c->state, $clara, 'Haushaltsbuch', ['bank.view', 'bank.loan.*', 'payment.transfer.*'], [])['token'],
            'nora' => $c->node->apps()->create($c->state, $nora, 'Bankprogramm', ['*'], [])['token'], 'milan' => $c->node->apps()->create($c->state, $c->figure('Milan'), 'Neugier', ['*'], [])['token'],
        ];
        $call = function (string $who, string $path, ?array $body = null) use ($c, $tokens): array {
            $response = $this->w->network->send($body === null ? 'GET' : 'POST', "https://{$c->state->address}/{$c->state->handle}/mulink/api?path={$path}", $body === null ? '' : \json_encode($body), ['Authorization' => 'Bearer ' . $tokens[$who], 'Content-Type' => 'application/json'], 5);

            return [$response->status, \json_decode($response->body, true)];
        };
        $money = static fn (string $amount): array => ['amount' => $amount, 'currency' => 'TAL', 'issuer' => $c->id];
        $step = static fn (int $n): string => \sprintf('44444444-4444-4444-8444-%012d', $n);
        $apply = ['customer' => $clara->id, 'bank' => $bank->address, 'amount' => $money('300'), 'purpose' => 'Mühle', 'installments' => 3, 'interval' => 'week', 'step' => $step(1)];
        [$status, $loan] = $call('clara', 'wisim/loans', $apply);
        self::assertSame([201, 'applied'], [$status, $loan['status']]);
        self::assertSame($loan['id'], $call('clara', 'wisim/loans', $apply)[1]['id'], 'Eine Wiederholung stellt keinen zweiten Antrag.');
        $id = $loan['id'];
        self::assertSame(201, $call('nora', "cases/{$id}/actions", ['party' => $bank->id, 'action' => 'offer', 'data' => ['annualRate' => '0'], 'step' => $step(2)])[0]);
        $offered = $call('clara', "wisim/loans/{$id}")[1];
        self::assertSame(['100.00', '100.00', '100.00'], \array_column($offered['schedule'], 'payment'));
        self::assertSame(201, $call('clara', "cases/{$id}/actions", ['party' => $clara->id, 'action' => 'accept', 'data' => ['payoutAccount' => $account->number], 'step' => $step(3)])[0]);
        $this->w->run(1);
        $pay = ['from' => $account->number, 'amount' => '150', 'step' => $step(4)];
        self::assertSame(201, $call('clara', "wisim/loans/{$id}/payments", $pay)[0]);
        $this->w->run(1);
        self::assertSame(['active', '150.00', '0.00'], [($now = $call('clara', "wisim/loans/{$id}")[1])['status'], $now['outstanding'], $now['due']]);
        self::assertAmount('150', $c->balance($account));
        self::assertSame(422, $call('clara', "wisim/loans/{$id}/payments", ['amount' => '151', 'step' => $step(5)] + $pay)[0]);
        self::assertContains($call('clara', "wisim/loans/{$id}/records", ['received' => $money('150'), 'step' => $step(6)])[0], [403, 422]);
        self::assertSame('repaid', $call('nora', "wisim/loans/{$id}/records", ['received' => $money('150'), 'note' => 'Bar', 'step' => $step(7)])[1]['status']);
        self::assertSame([$id], \array_column($call('nora', 'wisim/loans')[1]['loans'], 'id'));
        self::assertSame([200, ['loans' => []]], $call('milan', 'wisim/loans'));
        self::assertSame(404, $call('milan', "wisim/loans/{$id}")[0]);
        self::assertSame(404, $call('milan', "wisim/loans/{$id}/payments", ['step' => $step(8)] + $pay)[0]);
        self::assertAmount('850', $c->balance($till));
        self::assertSound($c);
        self::assertNoHolds($c);
    }
}
