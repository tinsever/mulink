<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Cases\CaseFile;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;

require_once __DIR__ . '/BankCase.php';

/**
 * Zahlungen mit einem Partner, der sich nicht an die Regeln hält. Dass er einen Eintrag in sein Protokoll aufnimmt, bewegt
 * in Navaria noch kein Geld.
 */
final class UntrustedPaymentTest extends BankCase
{
    /** Navaria und Marodien führen Konten. @return array{Country, Country} */
    private function countries(string $partner = 'builtin'): array
    {
        $na = $this->country('Navaria', 'builtin', 'NAD');
        $ma = $this->country('Marodien', $partner, $partner === 'manual' ? '' : 'MAR');
        $this->connect($na, $ma);

        return [$na, $ma];
    }

    private static function pay(Country $from, Entity $payer, Entity $payerBank, Entity $payee, Entity $payeeBank, array $amount, string $payerAccount, string $payeeAccount): CaseFile
    {
        return $from->open('payment.transfer', $payer, ['payer' => [$payer->id], 'payee' => [$payee->id], 'payerBank' => [$payerBank->id], 'payeeBank' => [$payeeBank->id]], ['amount' => $amount, 'payerAccount' => $payerAccount, 'payeeAccount' => $payeeAccount, 'purpose' => 'Geschenk']);
    }

    public function testNoAccountIsDebitedWithoutApproval(): void
    {
        [$na, $ma] = $this->countries();
        $ma->cheats();
        $account = $na->account($na->figure('Clara'), '1000');
        $rudi = $ma->figure('Rudi');
        $ma->meet($na->bank());

        // Rudi nennt Claras Konto als seines, und seine Bank schreibt ihm das Geld gut.
        $case = self::pay($ma, $rudi, $na->bank(), $rudi, $ma->bank(), $na->money('250'), $account->number, 'egal');
        $ma->act($case->id, $ma->bank(), 'credit');
        $this->runPast();
        self::assertAmount('1000', $na->balance($account));
        self::assertAmount('1000', $na->available($account));
        self::assertNotSame('completed', $na->case($case->id)->status);
        self::assertStringContainsString('nicht freigegeben', (string)$na->case($case->id)->frozen);
        self::assertStringContainsString('nicht freigegeben', $na->notices());
        self::assertSound($na);
    }

    /** Eine Firma ist noch keine Bank. Über sie lässt sich weder Geld schaffen noch ein fremdes Konto belasten. */
    public function testOnlyRealBanksMoveMoney(): void
    {
        [$na, $ma] = $this->countries();
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '1000');
        $shop = $na->node->entities()->create($na->state, 'company', 'Milans Laden');
        $rudi = $ma->figure('Rudi');
        $ma->meet($shop, $na->bank());

        $page = $na->browser('Clara');
        $page->get('vorgaenge/neu/payment.transfer');
        $page->submit('Absenden', [
            'as' => $clara->id, 'party_payerBank' => $shop->address, 'party_payeeBank' => $na->bank()->address, 'party_payee' => $clara->address,
            'amount' => ['amount' => '500', 'unit' => $na->asset()], 'payerAccount' => 'Kasse', 'payeeAccount' => $account->number, 'purpose' => 'Aus dem Nichts',
        ]);
        self::assertSame(422, $page->page?->status);

        $case = self::pay($ma, $rudi, $na->bank(), $rudi, $shop, $na->money('500'), $account->number, '1');
        $this->runPast();
        self::assertRefused('Konto', $ma, $case);
        self::assertSame([], $na->cases('payment.transfer'));
        self::assertAmount('1000', $na->balance($account));
        self::assertAmount('1000', $na->module->currencies()->supply($na->state, $na->asset()));
    }

    public function testLimitCoversAllBanksOfAState(): void
    {
        [$na, $ma] = $this->countries();
        $ma->cheats();
        $clara = $na->figure('Clara');
        $account = $na->account($clara);
        $rudi = $ma->figure('Rudi');
        $ma->meet($clara, $na->bank());
        foreach (['60000', '40000', '1'] as $i => $amount) {
            $bank = $ma->node->entities()->create($ma->state, 'company', "Bank {$i}");
            $case = self::pay($ma, $rudi, $bank, $clara, $na->bank(), $na->money($amount), 'x', $account->number);
        }
        $this->runPast();
        self::assertRefused('Verrechnungslimit für diesen Staat', $ma, $case);
        self::assertAmount('100000', $na->balance($account));
        self::assertSound($na);
    }

    public function testSingleBankMayHaveATighterLimit(): void
    {
        [$na, $ma] = $this->countries();
        $clara = $na->figure('Clara');
        $account = $na->account($clara);
        $rudi = $ma->figure('Rudi');
        $source = $ma->account($rudi, '1000');
        $ma->meet($clara, $na->bank());
        $na->meet($ma->bank());
        $clearing = $na->module->banks()->clearing($na->state, $na->bank()->id, $ma->bank()->id);
        $na->module->ledger()->setLimit($na->state, $clearing->number, '100');
        self::pay($ma, $rudi, $ma->bank(), $clara, $na->bank(), $ma->money('90'), $source->number, $account->number);
        $this->w->run(2);
        self::assertAmount('90', $na->balance($account, $ma->asset()));
        $case = self::pay($ma, $rudi, $ma->bank(), $clara, $na->bank(), $ma->money('20'), $source->number, $account->number);
        $this->w->run(2);
        self::assertRefused('Verrechnungslimit für diese Partnerbank', $ma, $case);
        self::assertAmount('910', $ma->available($source));
        self::assertNoHolds($na, $ma);
    }

    /** Wer einem Partner nicht mehr traut und das Limit senkt, ist sofort geschützt, auch bei bekannten Banken. */
    public function testLoweredLimitWorksAtOnce(): void
    {
        [$na, $ma] = $this->countries();
        $clara = $na->figure('Clara');
        $account = $na->account($clara);
        $rudi = $ma->figure('Rudi');
        $source = $ma->account($rudi, '5000');
        $ma->meet($clara, $na->bank());
        $pay = function (string $amount) use ($na, $ma, $rudi, $source, $clara, $account): CaseFile {
            $case = self::pay($ma, $rudi, $ma->bank(), $clara, $na->bank(), $ma->money($amount), $source->number, $account->number);
            $this->w->run(2);

            return $case;
        };
        $pay('800');
        $na->module->save($na->state, ['clearingLimit' => '700']);
        self::assertRefused('Verrechnungslimit', $ma, $pay('1'));
        // Die Regel der Bank geht der Vorgabe des Staates vor, das Limit für einen Partner beiden.
        $na->module->banks()->configure($na->state, $na->bank()->id, ['clearingLimit' => '900'], true);
        $pay('50');
        self::assertAmount('850', $na->balance($account, $ma->asset()));
        $page = $na->gameMaster();
        $page->get('bank/banken/' . $na->bank()->id);
        $clearing = $na->module->banks()->clearing($na->state, $na->bank()->id, $ma->bank()->id);
        $page->submit('Limit speichern', ['account' => $clearing->number, 'limit' => '860']);
        self::assertRefused('Verrechnungslimit', $ma, $pay('20'));
        $page->get('bank/banken/' . $na->bank()->id);
        $page->submit('Limit speichern', ['account' => $clearing->number, 'limit' => '']);
        $pay('20');
        self::assertAmount('870', $na->balance($account, $ma->asset()));
        self::assertSound($na, $ma);
    }

    /** Marodien „übergibt“ Reserven in Navarias Währung, die es nie bekommen hat. Das bestätigt nur eine Person. */
    public function testReservesFromNowhereNeedAPerson(): void
    {
        [$na, $ma] = $this->countries();
        $ma->cheats();
        $na->module->banks()->configure($na->state, $na->bank()->id, ['autoSettle' => true], true);
        $clara = $na->figure('Clara');
        $account = $na->account($clara);
        $rudi = $ma->figure('Rudi');
        $ma->meet($clara, $na->bank());
        self::pay($ma, $rudi, $ma->bank(), $clara, $na->bank(), $na->money('100000'), 'x', $account->number);
        $this->runPast();
        $case = $ma->open('payment.settlement', $ma->bank(), ['debtorBank' => [$ma->bank()->id], 'creditorBank' => [$na->bank()->id]], ['amount' => $na->money('100000'), 'method' => 'reserve']);
        $this->runPast();
        self::assertSame('proposed', $na->case($case->id)->status);
        self::assertRefused('Verrechnungslimit', $ma, self::pay($ma, $rudi, $ma->bank(), $clara, $na->bank(), $na->money('1'), 'x', $account->number));
        // Die eigene Währung darf der Partner dagegen selbst übergeben.
        self::pay($ma, $rudi, $ma->bank(), $clara, $na->bank(), $ma->money('50'), 'x', $account->number);
        $this->runPast();
        $case = $ma->open('payment.settlement', $ma->bank(), ['debtorBank' => [$ma->bank()->id], 'creditorBank' => [$na->bank()->id]], ['amount' => $ma->money('50'), 'method' => 'reserve']);
        $this->runPast();
        self::assertSame('settled', $na->case($case->id)->status);
    }

    /** Marodien will mehr ausgleichen, als es schuldet. Der Überschuss wäre in Navaria Geld aus dem Nichts. */
    public function testSettlementCannotExceedTheClaim(): void
    {
        [$na, $ma] = $this->countries();
        $ma->cheats();
        $clara = $na->figure('Clara');
        $account = $na->account($clara);
        $rudi = $ma->figure('Rudi');
        $ma->meet($clara, $na->bank());
        self::pay($ma, $rudi, $ma->bank(), $clara, $na->bank(), $ma->money('100'), 'x', $account->number);
        $this->runPast();
        $propose = fn (string $amount): CaseFile => $ma->open('payment.settlement', $ma->bank(), ['debtorBank' => [$ma->bank()->id], 'creditorBank' => [$na->bank()->id]], ['amount' => $ma->money($amount), 'method' => 'reserve']);
        $case = $propose('100.01');
        $this->runPast();
        self::assertRefused('Unsere Forderung beträgt nur 100', $ma, $case);

        // Zwei Vorschläge über je 60 passen einzeln, zusammen nicht.
        $cases = [$propose('60'), $propose('60')];
        $this->runPast();
        $settled = 0;
        foreach ($cases as $case) {
            if ($na->node->cases()->find($na->state, $case->id)?->status === 'proposed') {
                try {
                    $na->act($case->id, $na->bank(), 'confirm');
                } catch (UserError $e) {
                    self::assertStringContainsString('Unsere Forderung beträgt nur 40', $e->getMessage());
                }
            }
            $settled += (int)($na->node->cases()->find($na->state, $case->id)?->status === 'settled');
        }
        self::assertSame(1, $settled);
        self::assertAmount('-40', $na->module->payments()->positions($na->state, $na->bank()->id)[0]['owed']);
        self::assertSound($na);
    }
}
