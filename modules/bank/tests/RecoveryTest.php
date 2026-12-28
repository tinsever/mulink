<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Bank\Account;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Storage\Backup;

require_once __DIR__ . '/BankCase.php';

/** Zahlungen, die mitten in einer Rücksicherung oder einem Wechsel des Kontobuchs laufen. Am Ende stimmt jedes Konto. */
final class RecoveryTest extends BankCase
{
    private const PASSWORD = 'ein langes Kennwort';

    private Country $na;

    private Country $ma;

    private Entity $clara;

    private Entity $rudi;

    private Account $hers;

    private Account $his;

    private function accounts(string $clara, string $rudi = '0'): void
    {
        $this->na = $this->country('Navaria', 'builtin', 'NAD');
        $this->ma = $this->country('Marodien', 'builtin', 'MAR');
        $this->connect($this->na, $this->ma);
        $this->clara = $this->na->figure('Clara');
        $this->rudi = $this->ma->figure('Rudi');
        $this->hers = $this->na->account($this->clara, $clara);
        $this->his = $this->ma->account($this->rudi, $rudi);
        $this->na->meet($this->rudi, $this->ma->bank());
        $this->ma->meet($this->clara, $this->na->bank());
    }

    private function pay(bool $toRudi, string $amount, string $asset, array $options = []): CaseFile
    {
        [$from, $payer, $source, $to, $payee, $target] = $toRudi ? [$this->na, $this->clara, $this->hers, $this->ma, $this->rudi, $this->his] : [$this->ma, $this->rudi, $this->his, $this->na, $this->clara, $this->hers];

        return $from->module->payments()->transfer($from->state, Country::actor($payer), $options + ['from' => $source->number, 'amount' => $amount, 'asset' => $asset, 'to' => $target->number, 'purpose' => 'Geschenk', 'bank' => $to->bank()->id, 'payee' => $payee->id]);
    }

    private function restore(string $backup): State
    {
        $this->na->node->backup()->restore(Backup::read($backup, self::PASSWORD));

        return $this->na->node->states()->get($this->na->id);
    }

    /** Clara zahlt 10 MAR aus ihren NAD. Der Umtausch gehört auch beim Nachholen dazu. */
    public function testExchangeIsRepeatedAfterARestore(): void
    {
        $this->accounts('1000');
        $mar = $this->ma->asset();
        $this->na->module->currencies()->learn($this->na->state, $mar);
        $this->na->module->currencies()->setRate($this->na->state, $mar, $this->na->asset(), '2', 'central_bank');
        $backup = $this->na->node->backup()->export(self::PASSWORD);
        $this->w->clock->advance(60);
        $this->pay(true, '10', $mar, ['source' => $this->na->asset()]);
        $this->w->run(2, 60);
        self::assertAmount('980', $this->na->balance($this->hers));
        $this->w->clock->advance(3600);
        $state = $this->restore($backup);
        $this->w->run(5, 60);
        $balance = fn (string $asset): string => $this->na->module->ledger()->balance($state, $this->hers->number, $asset)['amount'];
        self::assertAmount('980', $balance($this->na->asset()));
        self::assertAmount('0', $balance($mar));
        self::assertAmount('10', $this->ma->balance($this->his));
        self::assertSound($this->na, $this->ma);
    }

    /** Der Abgleich bringt erst alle Eingänge zurück, dann alle Ausgänge. Dazwischen ist das Limit überschritten. */
    public function testPaymentsReturnInAnyOrder(): void
    {
        $this->accounts('500000');
        $nad = $this->na->asset();
        $this->ma->module->currencies()->learn($this->ma->state, $nad);
        $backup = $this->na->node->backup()->export(self::PASSWORD);
        $this->w->clock->advance(60);
        $send = function (string $id, bool $toRudi): void {
            [$from, $payer, $source, $to, $payee, $target] = $toRudi ? [$this->na, $this->clara, $this->hers, $this->ma, $this->rudi, $this->his] : [$this->ma, $this->rudi, $this->his, $this->na, $this->clara, $this->hers];
            // Zurück kommen die Vorgänge nach ihrer Kennung sortiert.
            $from->open('payment.transfer', $payer, ['payer' => [$payer->id], 'payee' => [$payee->id], 'payerBank' => [$from->bank()->id], 'payeeBank' => [$to->bank()->id]], ['amount' => $this->na->money('90000'), 'payerAccount' => $source->number, 'payeeAccount' => $target->number, 'purpose' => 'Kreislauf'], ['case' => $id]);
            $this->w->run(2, 60);
        };
        for ($i = 1; $i <= 3; $i++) {
            $send("f000000{$i}-0000-4000-8000-000000000000", true);
            $send("1000000{$i}-0000-4000-8000-000000000000", false);
        }
        self::assertAmount('500000', $this->na->balance($this->hers));
        $this->w->clock->advance(3600);
        $state = $this->restore($backup);
        $this->runPast(12, 600);
        $cases = $this->na->node->cases()->list($state, ['type' => 'payment.transfer'], 50);
        self::assertSame(\array_fill(0, 6, 'completed'), \array_map(static fn (CaseFile $c): string => $c->status, $cases));
        self::assertAmount('500000', $this->na->module->ledger()->balance($state, $this->hers->number, $nad)['amount']);
        self::assertSound($this->na, $this->ma);
    }

    public function testOutgoingPaymentSurvivesLedgerChanges(): void
    {
        $this->accounts('1000');
        $this->ma->isDown(true);
        $this->pay(true, '100', $this->na->asset());
        $this->na->ledger('manual');
        $this->ma->isDown(false);
        $this->w->run(3, 600);
        $this->na->ledger('builtin');
        $this->w->run(3, 600);
        self::assertAmount('900', $this->na->balance($this->hers));
        self::assertAmount('100', $this->ma->balance($this->his, $this->na->asset()));
        self::assertNoHolds($this->na, $this->ma);
        self::assertSound($this->na, $this->ma);
    }

    /** Die Zahlung trifft ein, während Navaria keine Konten führt. Nach dem Einschalten geht sie von selbst weiter. */
    public function testIncomingPaymentWaitsForTheAccounts(): void
    {
        $this->accounts('0', '1000');
        $case = $this->pay(false, '100', $this->ma->asset());
        $this->na->ledger('manual');
        $this->w->run(3, 600);
        self::assertSame('submitted', $this->na->case($case->id)->status);
        $this->na->ledger('builtin');
        $this->w->run(3, 600);
        self::assertSame('completed', $this->na->case($case->id)->status);
        self::assertAmount('100', $this->na->balance($this->hers, $this->ma->asset()));
        self::assertAmount('900', $this->ma->available($this->his));
        self::assertNoHolds($this->na, $this->ma);
    }

    /** Ohne Konten schreiben Menschen gut, was sie wollen. Ruhende Konten rührt das nicht an. */
    public function testRestingAccountsStayUntouched(): void
    {
        $na = $this->country('Navaria', 'builtin', 'NAD');
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '10');
        $na->ledger('manual');
        $bank = $na->bank();
        $case = $na->open('payment.transfer', $clara, ['payer' => [$clara->id], 'payee' => [$clara->id], 'payerBank' => [$bank->id], 'payeeBank' => [$bank->id]], ['amount' => $na->money('5000'), 'payerAccount' => 'Sparstrumpf', 'payeeAccount' => $account->number, 'purpose' => 'x']);
        $na->act($case->id, $bank, 'credit');
        $na->ledger('builtin');
        $this->w->run(2, 60);
        self::assertAmount('10', $na->balance($account));
        self::assertAmount('10', $na->module->currencies()->supply($na->state, $na->asset()));
    }
}
