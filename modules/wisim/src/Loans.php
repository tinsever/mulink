<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Account;
use MuLink\Bank\Ledger;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Bank\Purpose;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Kredite: der Vorgang `bank.loan`, Auszahlung und Raten im Kontobuch, Einzug, Mahnung und Übersicht der Bank.
 *
 * Die Bank führt das Protokoll. Den Stand eines Kredits rechnet `LoanPlan` allein aus der Akte. Die Tabelle
 * `wisim_loan` ist nur ein Verzeichnis für den Hintergrundlauf und die Übersicht.
 *
 * Geld fließt auf einem von drei Wegen:
 * - Liegt das Konto des Kunden im Staat der Bank, bucht die Bank in ihrem Kontobuch.
 * - Liegt es woanders, läuft jede Zahlung als `payment.transfer` mit dem Feld `loan`.
 * - Führt eine Seite keine Konten, wird die Zahlung gemeldet und von Hand festgehalten.
 */
final class Loans implements Purpose
{
    /** Aktionen, mit denen die Bank eine Zahlung festhält */
    public const RECORDS = ['recordPayment', 'recordPartial', 'recordFinal'];

    /** In diesen Ständen schuldet der Kunde Geld */
    public const RUNNING = ['active', 'overdue', 'called'];

    public const INTERVALS = ['day' => 'täglich', 'week' => 'wöchentlich', 'month' => 'monatlich', 'quarter' => 'vierteljährlich', 'year' => 'jährlich'];

    /** So viele Tage nach der Fälligkeit mahnt die Bank von selbst, wenn sie nicht abbuchen darf */
    private const GRACE_DAYS = 3;

    /** @var array<string, string> Schrittkennung → Konto des Kunden, das dieser Schritt belastet. Von außen kommt es nie. */
    private array $debits = [];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function register(): void
    {
        $cases = $this->node->cases();
        $cases->prepare('bank.loan', $this->prepare(...));
        $cases->guard('bank.loan', $this->guard(...));
        $cases->effect('bank.loan', $this->effect(...));
        $cases->rejected('bank.loan', function (State $state, CaseFile $case, array $step): void {
            $this->wisim->ledger()->release($state, self::holdId($case->id, $step['step']));
        });
        $this->wisim->task('loan-payout', fn (State $s, array $p) => $this->payOutSoon($s, $p));
        $this->wisim->task('loan-debit', fn (State $s, array $p) => $this->debitReported($s, $p));
        $this->wisim->task('loan-payment', $this->paymentSettled(...));
        $this->wisim->task('loan-arrived', $this->creditArrived(...));
        $this->wisim->task('loan-refused-letter', $this->refusedLetter(...));
    }

    private static function holdId(string $caseId, string $stepId): string
    {
        return "loan:{$caseId}:{$stepId}";
    }

    private function today(): string
    {
        return $this->wisim->depth()->day($this->node->clock->now());
    }

    // Auskunft

    /** Plan und Stand, null vor dem ersten Angebot. */
    public function plan(State $state, CaseFile $case): ?LoanPlan
    {
        return LoanPlan::of($this->node->cases()->eachEntry($state, $case->id));
    }

    /** Wie `plan()`, aber für viele Kredite auf einmal. @param list<CaseFile> $cases @return array<string, LoanPlan|null> nach Vorgang */
    public function plans(State $state, array $cases): array
    {
        $plans = [];
        foreach (\array_chunk(\array_map(static fn (CaseFile $case): string => $case->id, $cases), 200) as $part) {
            $entries = $this->node->cases()->eachEntry($state, $part);
            while ($entries->valid()) {
                $id = $entries->current()['case_id'];
                $plans[$id] = LoanPlan::of((static function () use ($entries, $id): \Generator {
                    for (; $entries->valid() && $entries->current()['case_id'] === $id; $entries->next()) {
                        yield $entries->current();
                    }
                })());
            }
        }

        return $plans;
    }

    /** Währung des Kredits als Wertkennung. */
    public static function asset(CaseFile $case): string
    {
        return Money::asset($case->value('principal') ?? $case->value('amount'));
    }

    /**
     * Was jetzt zu zahlen ist: `due` bis heute, `overdue` bis gestern, `payoff` für die ganze Ablösung. Nach einer
     * Kündigung ist alles sofort fällig.
     *
     * @return array{due: string, overdue: string, payoff: string, outstanding: string, fees: string}
     */
    public function amounts(CaseFile $case, LoanPlan $plan): array
    {
        $today = $this->today();
        $payoff = $plan->payoff($today);
        $called = $case->status === 'called';

        return \array_map(static fn (BigDecimal $v): string => Num::fixed($v, $plan->terms['decimals']), [
            'due' => $called ? $payoff : $plan->due($today), 'overdue' => $called ? $payoff : $plan->due(Depth::addDays($today, -1)), 'payoff' => $payoff, 'outstanding' => $plan->outstanding(), 'fees' => $plan->fees(),
        ]);
    }

    /** Gemeldete Zahlung, zu der die Bank noch nichts gesagt hat. @return array<string, mixed>|null Eintrag */
    public function openReport(State $state, CaseFile $case, ?int $before = null): ?array
    {
        $open = null;
        foreach ($this->node->cases()->eachEntry($state, $case->id, ['reportPayment', 'rejectReport', ...self::RECORDS]) as $entry) {
            if ($before !== null && (int)$entry['seq'] >= $before) {
                break;
            }
            $open = $entry['action'] === 'reportPayment' ? $entry : null;
        }

        return $open;
    }

    /** Überweisung zu diesem Kredit, die unterwegs ist oder ankam und noch nicht in der Akte steht. @param string $payerRole customer oder bank */
    public function running(State $state, CaseFile $case, string $payerRole): ?CaseFile
    {
        foreach ($this->unconfirmed($state, $case, $payerRole) as $payment) {
            if ($payment['transfer'] !== null && !$payment['refused']) {
                return $payment['transfer'];
            }
        }

        return null;
    }

    /** Zahlungen einer Seite, die noch nicht in der Akte stehen. @return list<array{id: string, amount: array{amount: string, currency: string, issuer: string}, transfer: CaseFile|null, refused: bool}> */
    private function unconfirmed(State $state, CaseFile $case, string $payerRole): array
    {
        return $this->wisim->receipts()->unconfirmed($state, $case, $case->partyId($payerRole === 'bank' ? 'customer' : 'bank'), self::asset($case), $payerRole === 'bank' ? ['disburse'] : self::RECORDS);
    }

    /** Eine Überweisung im eigenen Staat hat bezahlt. @param array<string, mixed> $payment */
    public function booked(State $state, string $id, array $payment): void
    {
        $this->wisim->soon($state, 'loan-arrived', ['loan' => $id] + $payment);
    }

    /** Eine Überweisung zwischen zwei Staaten hat bezahlt. */
    public function credited(State $state, string $id, CaseFile $transfer): void
    {
        $this->wisim->soon($state, 'loan-payment', ['loan' => $id, 'payment' => $transfer->id]);
    }

    /**
     * Lässt je Seite nur eine Zahlung zur selben Zeit zu. Läuft in der Transaktion, die das Geld vormerkt oder bucht.
     *
     * @param array{amount: string, currency: string, issuer: string} $money
     * @param string $key Buchung oder Vorgang, der gerade entsteht oder wiederholt wird
     */
    public function admit(State $state, string $caseId, string $payeeId, array $money, string $key): void
    {
        $this->node->db->lock("wisim:pay:{$state->id}:{$caseId}");
        $case = $this->node->cases()->find($state, $caseId);
        if ($case === null || $case->type() !== 'bank.loan' || $case->value('principal') === null || self::asset($case) !== Money::asset($money)) {
            return;
        }
        $toBank = $payeeId === $case->partyId('bank');
        if (!$toBank && ($payeeId !== $case->partyId('customer') || $case->status !== 'accepted')) {
            return;
        }
        foreach ($this->unconfirmed($state, $case, $toBank ? 'customer' : 'bank') as $payment) {
            if ($payment['id'] !== $key && !$payment['refused']) {
                throw new UserError($toBank ? 'Deine letzte Zahlung ist noch nicht verbucht. Bitte warte, bis sie in der Akte steht.' : 'Die Auszahlung ist schon unterwegs.');
            }
        }
    }

    /**
     * Kredite, deren Auszahlung die eigene Bank zurückgewiesen hat und deren Geld auch später nicht kam. In der Akte beim
     * Kreditgeber gelten sie als ausgezahlt.
     *
     * @param list<CaseFile> $cases
     * @return list<string> Vorgänge
     */
    public function undelivered(State $state, array $cases): array
    {
        $running = [];
        foreach ($cases as $case) {
            if ($case->type() === 'bank.loan' && \in_array($case->status, self::RUNNING, true)) {
                $running[$case->id] = $case;
            }
        }

        return \array_values(\array_filter($this->wisim->arrivals()->refused($state, \array_keys($running)), fn (string $id): bool => \array_filter($this->payments($state, $running[$id], 'bank'), static fn (CaseFile $p): bool => $p->status === 'completed' && $p->partyId('payee') === $running[$id]->partyId('customer')) === []));
    }

    /** Die Bank des Kunden hat den Eingang zurückgewiesen: Kunde und Kreditgeber erfahren es. */
    public function payoutRefused(State $state, string $caseId, string $bankId): void
    {
        $case = $this->node->cases()->find($state, $caseId);
        if ($case === null || $case->type() !== 'bank.loan') {
            return;
        }
        $money = $case->value('principal');
        $lender = $case->party('bank')['name'];
        $this->wisim->tell($case->partyId('customer'), 'bank.view', 'Ein Kredit wurde nicht ausgezahlt', "{$case->title}: {$this->wisim->name($bankId)} hat den Eingang von " . \str_replace('.', ',', $money['amount']) . " {$money['currency']} zurückgewiesen. Du hast kein Geld bekommen. Zahle keine Raten, solange das so ist. Bitte {$lender}, das Geld auf anderem Weg auszuzahlen oder den Kredit zu erlassen.", 'wirtschaft/kredite/' . $case->id);
        $this->wisim->soon($state, 'loan-refused-letter', ['case' => $case->id, 'bank' => $bankId]);
    }

    /** Der Kreditgeber sitzt in einem anderen Staat und führt die Akte. Er erfährt es mit einem Brief. @param array<string, mixed> $p */
    private function refusedLetter(State $state, array $p): void
    {
        $case = $this->node->cases()->find($state, $p['case']);
        $lender = $case?->party('bank');
        if ($case === null || $lender['state'] === $state->id || $this->node->areas()->isOff($state, 'mail') || !$this->node->peers()->isConnected($state, $lender['state']) || !$this->node->peers()->offers($lender['state'], 'mail')) {
            return;
        }
        $money = $case->value('principal');
        $bank = $this->node->entities()->local($p['bank']);
        $this->node->mailbox()->send($state, Actor::system($bank->name), $bank, [$this->node->entities()->resolve($lender['id'])], \mb_substr("Auszahlung zurückgewiesen: {$case->title}", 0, 200), "Die gemeldete Auszahlung von " . \str_replace('.', ',', $money['amount']) . " {$money['currency']} an {$case->party('customer')['name']} wurde hier nicht gutgeschrieben. {$bank->name} hat den Eingang zurückgewiesen.\n\n{$case->party('customer')['name']} hat aus diesem Kredit kein Geld erhalten. Wir bitten darum, den Betrag auf anderem Weg auszuzahlen oder den Kredit zu erlassen, und bis dahin auf Raten und Mahnungen zu verzichten.", [], null, WiSim::stepId("loan-refused:{$case->id}"));
    }

    /** Überweisungen zu diesem Kredit, neueste zuerst. @return list<CaseFile> */
    public function payments(State $state, CaseFile $case, string $payerRole): array
    {
        $payer = $case->partyId($payerRole);

        return $this->node->cases()->list($state, ['type' => 'payment.transfer', 'related' => $case->id, 'entities' => [$payer], 'role' => 'payer'], 200);
    }

    /** Prüft ein Angebot, bevor der Kunde es annimmt. @return list<string> Hinweise in klaren Worten, leer: alles stimmt */
    public function problems(State $state, CaseFile $case): array
    {
        $plan = $this->plan($state, $case);
        if ($plan === null) {
            return [];
        }
        $principal = $case->value('principal');
        $expected = LoanPlan::schedule($plan->terms, Num::of($principal['amount']));
        $found = [];
        if (Money::asset($principal) !== Money::asset($case->value('amount'))) {
            $found[] = "Beantragt waren {$case->value('amount')['currency']}, das Angebot lautet auf {$principal['currency']}.";
        }
        $given = $case->value('schedule');
        $sum = Num::sum(\array_column($given, 'principal'));
        if (!$sum->isEqualTo(Num::of($principal['amount']))) {
            $found[] = 'Die Tilgung im Plan ergibt nicht den Kreditbetrag. Nimm dieses Angebot so nicht an.';
        }
        if (!Num::sum(\array_column($given, 'interest'))->isEqualTo(Num::of($case->value('totalInterest')['amount']))) {
            $found[] = 'Die Zinsen im Plan ergeben nicht die angegebene Summe.';
        }
        $wanted = Num::sum(\array_column($expected, 'interest'));
        if (Num::of($case->value('totalInterest')['amount'])->isGreaterThan($wanted)) {
            $found[] = 'Nach dem angegebenen Zinssatz wären es nur ' . Num::fixed($wanted, $plan->terms['decimals']) . " {$principal['currency']} Zinsen.";
        }

        return $found;
    }

    /**
     * Zahlen einer Bank je Währung.
     *
     * @return array<string, array{count: int, disbursed: string, outstanding: string, late: string, interest: string, fees: string, waived: string}>
     *         count: laufende Kredite, late: Restschuld der Kredite im Verzug oder nach Kündigung, interest und fees: Erträge
     */
    public function summary(State $state, string $bankId): array
    {
        $sums = [];
        foreach ($this->node->db->all('SELECT * FROM {wisim_loan} WHERE state_id = ? AND bank_id = ? AND disbursed_on IS NOT NULL', [$state->id, $bankId]) as $row) {
            $s = $sums[$row['asset']] ?? ['count' => 0, 'disbursed' => '0', 'outstanding' => '0', 'late' => '0', 'interest' => '0', 'fees' => '0', 'waived' => '0'];
            $add = static function (string $key, string $amount) use (&$s): void {
                $s[$key] = Num::plain(Num::of($s[$key])->plus(Num::of($amount)));
            };
            $add('disbursed', $row['principal']);
            $add('interest', $row['interest']);
            $add('fees', $row['fees']);
            if (\in_array($row['status'], self::RUNNING, true)) {
                $s['count']++;
                $add('outstanding', $row['outstanding']);
                if ($row['status'] !== 'active') {
                    $add('late', $row['outstanding']);
                }
            } elseif ($row['status'] === 'waived') {
                $add('waived', $row['outstanding']);
            }
            $sums[$row['asset']] = $s;
        }

        return $sums;
    }

    // Handeln

    /** @param array{installments?: int, interval?: string, collateral?: string, remarks?: string, step?: string} $wishes */
    public function apply(State $state, Actor $actor, string $customerId, string $bankId, string $asset, string $amount, string $purpose, array $wishes = []): CaseFile
    {
        return $this->node->cases()->open($state, $actor, 'bank.loan', $customerId, ['customer' => [$customerId], 'bank' => [$bankId]], \array_filter([
            'amount' => Money::of($asset, $amount), 'purpose' => $purpose, 'installmentsWanted' => $wishes['installments'] ?? null, 'intervalWanted' => $wishes['interval'] ?? null, 'collateralOffered' => $wishes['collateral'] ?? '', 'remarks' => $wishes['remarks'] ?? '',
        ], static fn (mixed $v): bool => $v !== null && $v !== ''), ['title' => 'Kredit: ' . \mb_substr($purpose, 0, 150)] + (isset($wishes['step']) ? ['step' => $wishes['step']] : []));
    }

    /**
     * Der Kunde zahlt eine Rate oder mehr auf dem passenden Weg.
     *
     * @param string $source eigene Kontonummer, `Bank|Nummer` bei einem Konto im Ausland oder leer: nur melden, das Geld fließt außerhalb des Kontobuchs
     * @param array{method?: string, note?: string, paidOn?: string, step?: string} $options method: transfer, cash oder other
     */
    public function pay(State $state, Actor $actor, string $caseId, string $source, string $amount, array $options = []): CaseFile
    {
        $case = $this->node->cases()->get($state, $caseId);
        if ($case->type() !== 'bank.loan' || $case->party('customer')['state'] !== $state->id) {
            throw UserError::notFound('Dieser Kredit');
        }
        $plan = $this->plan($state, $case);
        if ($plan === null || !\in_array($case->status, self::RUNNING, true)) {
            throw new UserError('Auf diesen Kredit ist gerade nichts zu zahlen.');
        }
        if ($this->openReport($state, $case) !== null || \array_filter($this->unconfirmed($state, $case, 'customer'), static fn (array $p): bool => !$p['refused']) !== []) {
            throw new UserError('Deine letzte Zahlung ist noch nicht verbucht. Bitte warte, bis sie in der Akte steht.');
        }
        $this->checkAmount($plan, $amount, $case);
        $customer = $case->partyId('customer');
        $lender = $case->party('bank')['state'];
        $money = Money::of(self::asset($case), $amount, $plan->terms['decimals']);
        $step = $options['step'] ?? null;
        $report = fn (array $data): CaseFile => $this->node->cases()->act($state, $case->id, $actor, $customer, 'reportPayment', \array_filter(['reportedAmount' => $money, 'paidOn' => $options['paidOn'] ?? '', 'paymentNote' => $options['note'] ?? ''] + $data), $step);
        if ($source === '') {
            return $report(['method' => $options['method'] ?? 'other']);
        }
        $this->node->authority()->require($actor, $customer, 'payment.transfer.open');
        [$fromBank, $number] = \str_contains($source, '|') ? \explode('|', $source, 2) : ['', $source];
        if (($fromBank === '' ? $state->id : Entity::stateOf($fromBank)) === $lender) {
            return $report(['method' => 'account', 'debitAccount' => $fromBank === '' ? $this->ownAccount($state, $customer, $number)->formatted() : $number]);
        }
        $bank = $case->value('payeeBank');
        if ($this->wisim->payments()->reaches($state, $bank, (string)$case->value('payeeAccount', ''))) {
            $this->wisim->payments()->transfer($state, $actor, [
                'from' => $number, 'fromBank' => $fromBank, 'amount' => $money['amount'], 'asset' => Money::asset($money), 'to' => (string)$case->value('payeeAccount'), 'purpose' => \mb_substr($case->title, 0, 200), 'bank' => $bank['id'], 'payee' => $case->partyId('bank'), 'loan' => $case->id,
            ] + ($step === null ? [] : ['step' => $step]));

            return $this->node->cases()->get($state, $case->id);
        }
        if ($fromBank !== '') {
            throw new UserError('Die Bank nimmt keine Überweisungen an. Zahle auf anderem Weg und melde die Zahlung.', 'source');
        }

        $step ??= Codec::uuid();
        $this->debits[$step] = $this->ownAccount($state, $customer, $number)->number;
        try {
            return $this->node->cases()->act($state, $case->id, $actor, $customer, 'reportPayment', \array_filter(['reportedAmount' => $money, 'paidOn' => $options['paidOn'] ?? '', 'paymentNote' => $options['note'] ?? '', 'method' => 'transfer']), $step);
        } finally {
            unset($this->debits[$step]);
        }
    }

    /**
     * Die Bank hält eine eingegangene Zahlung fest. Verteilung, neuer Plan und Stand ergeben sich von selbst.
     *
     * @param array{amount: string, currency: string, issuer: string} $received
     * @param array{receivedOn?: string, payment?: string, account?: string, note?: string, step?: string, seq?: int|null} $options account: Konto des Kunden, das dafür belastet wird
     */
    public function record(State $state, Actor $actor, string $caseId, array $received, array $options = []): CaseFile
    {
        $case = $this->node->cases()->get($state, $caseId);
        $plan = $this->plan($state, $case);
        if ($plan === null || !\in_array($case->status, self::RUNNING, true)) {
            throw new UserError('Auf diesen Kredit ist gerade nichts zu zahlen.');
        }
        $this->checkAmount($plan, $received['amount'], $case);
        $action = $this->recordAction($case, $plan, $received['amount'], $options['receivedOn'] ?? $this->today());

        $step = $options['step'] ?? Codec::uuid();
        if (($options['account'] ?? '') !== '') {
            $this->debits[$step] = $options['account'];
        }
        try {
            return $this->node->cases()->act($state, $case->id, $actor, $case->partyId('bank'), $action, \array_filter([
                'received' => $received, 'receivedOn' => $options['receivedOn'] ?? '', 'payment' => $options['payment'] ?? '', 'recordNote' => $options['note'] ?? '',
            ]), $step, $options['seq'] ?? null);
        } finally {
            unset($this->debits[$step]);
        }
    }

    /** Konto, das die Bank für eine Zahlung belasten darf: das gerade gemeldete oder das mit Einzugserlaubnis. */
    private function debitAccount(State $state, CaseFile $case, ?array $report): ?string
    {
        if ($report !== null) {
            return $report['data']['method'] === 'account' ? (string)$report['data']['debitAccount'] : null;
        }
        $bank = $case->value('payoutBank');

        return $case->value('directDebit') === true && \is_array($bank) && Entity::stateOf($bank['id']) === $state->id ? (string)$case->value('payoutAccount', '') : null;
    }

    private function recordAction(CaseFile $case, LoanPlan $plan, string $amount, string $day): string
    {
        if ($plan->allocate($amount, $day)['final'] ?? false) {
            return 'recordFinal';
        }

        return $case->status === 'called' || Num::of($amount)->isLessThan($plan->due(Depth::addDays($this->today(), -1))) ? 'recordPartial' : 'recordPayment';
    }

    private function checkAmount(LoanPlan $plan, string $amount, CaseFile $case): void
    {
        $code = Money::parts(self::asset($case))[0];
        if (!Num::of($amount)->isPositive()) {
            throw new UserError('Der Betrag muss größer als null sein.', 'amount');
        }
        if (Num::scale($amount) > $plan->terms['decimals']) {
            throw new UserError("{$code} hat nur {$plan->terms['decimals']} Nachkommastellen.", 'amount');
        }
        $payoff = $plan->payoff($this->today());
        if (Num::of($amount)->isGreaterThan($payoff)) {
            throw new UserError('Zur vollständigen Ablösung fehlen nur ' . \str_replace('.', ',', Num::fixed($payoff, $plan->terms['decimals'])) . " {$code}. Mehr nimmt die Bank nicht an.", 'amount');
        }
    }

    private function ownAccount(State $state, string $holderId, string $number): Account
    {
        $account = $this->wisim->ledger()->find($state, $number);
        if ($account === null || $account->holderId !== $holderId || $account->kind !== 'current') {
            throw new UserError('Bitte wähle ein Girokonto des Kunden.', 'source');
        }

        return $account;
    }

    /**
     * Was einer Auszahlung aus dem Kontobuch noch im Weg steht.
     *
     * @return array{string, string}|null Grund (`till`, `target`, `reach` oder `money`) und Erklärung, null: Es kann losgehen
     */
    public function payoutObstacle(State $state, CaseFile $case): ?array
    {
        $bank = $case->party('bank')['name'];
        $customer = $case->party('customer')['name'];
        $till = $this->till($state, $case->partyId('bank'));
        if ($till === null) {
            return ['till', "{$bank} hat kein Girokonto, von dem sie auszahlen kann. Eröffne eines auf der Seite der Bank."];
        }
        $target = $case->value('payoutBank');
        $number = (string)$case->value('payoutAccount', '');
        if ($number === '' || !\is_array($target)) {
            if ($this->laterAccount($state, $case) === null) {
                return ['target', $case->party('customer')['state'] === $state->id ? "{$customer} hat kein Girokonto. Sobald es eines gibt, zahlst du hier mit einem Klick aus." : "{$customer} hat beim Annehmen kein Konto genannt."];
            }
        } elseif (Entity::stateOf($target['id']) !== $state->id && !$this->wisim->payments()->reaches($state, $target, $number)) {
            return ['reach', "{$target['name']} nimmt keine Überweisungen an."];
        }
        $money = $case->value('principal');
        if (!$this->wisim->ledger()->covers($state, $till->number, Money::asset($money), $money['amount'])) {
            return ['money', "Auf dem Geschäftskonto {$till->formatted()} liegt nicht genug Geld für diese Auszahlung."];
        }

        return null;
    }

    /** Konto, das der Kunde im eigenen Staat erst nach dem Annehmen eröffnet hat. */
    private function laterAccount(State $state, CaseFile $case): ?Account
    {
        return $case->party('customer')['state'] === $state->id && (string)$case->value('payoutAccount', '') === '' ? $this->wisim->ledger()->primary($state, $case->partyId('customer')) : null;
    }

    /** Zahlt einen angenommenen Kredit vom Geschäftskonto der Bank aus. */
    public function payOut(State $state, Actor $actor, string $caseId, ?string $step = null): CaseFile
    {
        $case = $this->node->cases()->get($state, $caseId);
        if ($case->status !== 'accepted') {
            throw new UserError('Dieser Kredit wartet nicht auf eine Auszahlung.');
        }
        if ($this->running($state, $case, 'bank') !== null) {
            throw new UserError('Die Auszahlung ist schon unterwegs.');
        }
        $obstacle = $this->payoutObstacle($state, $case);
        if ($obstacle !== null) {
            throw $obstacle[0] === 'money' ? new ProtocolError('insufficient_funds', $obstacle[1]) : new UserError($obstacle[1]);
        }
        $bank = $case->partyId('bank');
        $source = $this->till($state, $bank);
        $target = $case->value('payoutBank');
        $number = (string)$case->value('payoutAccount', '');
        $money = $case->value('principal');
        $later = $this->laterAccount($state, $case);
        if ($later !== null) {
            // In der Akte steht kein Konto. Deshalb bucht die Auszahlung hier selbst, und der Eintrag nennt das Konto.
            $done = $this->node->db->transaction(function () use ($state, $actor, $case, $bank, $source, $later, $money, $step): CaseFile {
                $this->wisim->ledger()->transfer($state, "loan:{$case->id}:payout", $source->number, $later->number, Money::asset($money), $money['amount'], ['kind' => 'loan', 'text' => 'Auszahlung ' . $case->title, 'case' => $case->id, 'actor' => $actor->label]);

                return $this->node->cases()->act($state, $case->id, $actor, $bank, 'disburse', ['payoutMethod' => 'other', 'payoutNote' => "Überwiesen auf das Konto {$later->formatted()}"], $step);
            });
            $this->node->flush();

            return $done;
        }
        if (Entity::stateOf($target['id']) === $state->id) {
            return $this->node->cases()->act($state, $case->id, $actor, $bank, 'disburse', ['payoutMethod' => 'account'], $step);
        }
        // Wer Kredite auszahlen darf, braucht dafür kein zweites Recht für Überweisungen.
        $this->node->authority()->require($actor, $bank, $case->definition->scope('disburse'));
        $this->wisim->payments()->transfer($state, Actor::system($actor->label), [
            'from' => $source->number, 'amount' => $money['amount'], 'asset' => Money::asset($money), 'to' => $number, 'purpose' => \mb_substr('Auszahlung ' . $case->title, 0, 200), 'bank' => $target['id'], 'payee' => $case->partyId('customer'), 'loan' => $case->id,
            'step' => $step ?? WiSim::stepId("loan-payout:{$case->id}:" . \count($this->payments($state, $case, 'bank'))),
        ]);

        return $this->node->cases()->get($state, $case->id);
    }

    /** Geschäftskonto der Bank: Von hier kommen Kredite, hier gehen Raten ein. */
    public function till(State $state, string $bankId): ?Account
    {
        return $this->wisim->depth()->has($state, 'accounts') ? $this->wisim->ledger()->primary($state, $bankId) : null;
    }

    // Vorbereitung eigener Schritte

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private function prepare(State $state, ?CaseFile $case, array $step): array
    {
        $data = $step['data'];
        $today = $this->today();
        if ($step['action'] === 'open') {
            $this->wisim->customs()->assertAllowed($state, [$step['parties']['customer'][0], $step['parties']['bank'][0]]);
            if (!\is_array($data['amount'] ?? null) || !Num::of($data['amount']['amount'] ?? '0')->isPositive()) {
                throw new UserError('Bitte gib an, wie viel Geld du brauchst.', 'amount');
            }

            return $data;
        }
        if ($case === null) {
            return $data;
        }
        switch ($step['action']) {
            case 'offer':
                return $this->completeOffer($state, $case, $data, $today);
            case 'accept':
                return $this->completeAcceptance($state, $case, $data);
            case 'refuse':
                if ($case->status === 'accepted' && $this->running($state, $case, 'bank') !== null) {
                    throw new UserError('Die Auszahlung ist schon unterwegs. Der Kredit lässt sich nicht mehr ablehnen.');
                }

                return $data;
            case 'disburse':
                $target = $case->value('payoutBank');
                $here = \is_array($target) && Entity::stateOf($target['id']) === $state->id && $this->till($state, $case->partyId('bank')) !== null;
                $data += ['disbursedOn' => $today, 'payoutMethod' => $here ? 'account' : 'transfer'];
                unset($data['firstDue'], $data['schedule']);
                $plan = $this->plan($state, $case);
                if ($data['disbursedOn'] >= $plan->terms['firstDue']) {
                    // Zu spät ausgezahlt: Der ganze Plan beginnt einen Abstand nach der Auszahlung.
                    $data['firstDue'] = LoanPlan::dueDate($data['disbursedOn'], $plan->terms['interval'], 2);
                    $data['schedule'] = LoanPlan::schedule(['firstDue' => $data['firstDue']] + $plan->terms, Num::of($case->value('principal')['amount']));
                }

                return $data;
            case 'reportPayment':
                $data += ['paidOn' => $today, 'method' => 'transfer'];
                if (!isset($this->debits[$step['step']]) && !isset($data['payment'])) {
                    $this->wisim->receipts()->assertBooked($state, $case->party('bank')['state'], (string)$data['method'], $case->value('payeeBank'));
                }
                if (isset($this->debits[$step['step']])) {
                    $this->admit($state, $case->id, $case->partyId('bank'), $data['reportedAmount'], '');
                    $account = $this->ownAccount($state, $case->partyId('customer'), $this->debits[$step['step']]);
                    $this->wisim->currencies()->learn($state, self::asset($case));
                    $this->wisim->currencies()->hold($state, self::holdId($case->id, $step['step']), $account, $data['reportedAmount'], ['text' => $case->title, 'case' => $case->id]);
                }

                return $data;
            case 'recordPayment':
            case 'recordPartial':
            case 'recordFinal':
                return $this->completeRecord($state, $case, $step['step'], $data + ['receivedOn' => $today]);
            case 'remind':
                $plan = $this->plan($state, $case);
                $yesterday = Depth::addDays($today, -1);
                if ($plan->dueUpTo($yesterday) === 0) {
                    throw new UserError('Gerade ist keine Rate überfällig.');
                }
                $fee = (string)$case->value('lateFee', '0');
                $data += ['reminderFee' => $fee, 'payUntil' => Depth::addDays($today, 7)];
                if (Num::of($data['reminderFee'])->isGreaterThan(Num::of($fee))) {
                    throw new UserError(Num::of($fee)->isZero() ? 'Für diesen Kredit ist keine Mahngebühr vereinbart.' : 'Vereinbart sind höchstens ' . \str_replace('.', ',', Num::fixed($fee, \max($plan->terms['decimals'], Num::scale($fee)))) . ' ' . Money::parts(self::asset($case))[0] . ' je Mahnung.', 'reminderFee');
                }

                return ['overdueAmount' => Money::of(self::asset($case), $plan->due($yesterday)->plus(Num::of($data['reminderFee'])), $plan->terms['decimals']), 'overdueUpTo' => $plan->dueUpTo($yesterday)] + $data;
            case 'call':
                $plan = $this->plan($state, $case);

                return ['dueAmount' => Money::of(self::asset($case), $plan->payoff($today), $plan->terms['decimals'])] + $data + ['payUntil' => Depth::addDays($today, 14)];
            case 'waive':
                $plan = $this->plan($state, $case);

                return ['waivedAmount' => Money::of(self::asset($case), $plan->payoff($today), $plan->terms['decimals'])] + $data;
        }

        return $data;
    }

    /** Rechnet ein Angebot durch. @param array<string, mixed> $data @return array<string, mixed> */
    private function completeOffer(State $state, CaseFile $case, array $data, string $today): array
    {
        $data += ['principal' => $case->value('amount'), 'interval' => $case->value('intervalWanted', 'month'), 'installments' => $case->value('installmentsWanted', 12), 'repayment' => 'annuity', 'extraEffect' => 'shorter'];
        $asset = Money::asset($data['principal']);
        $decimals = $this->wisim->currencies()->decimals($state, $asset);
        if (!Num::of($data['principal']['amount'])->isPositive() || Num::scale($data['principal']['amount']) > $decimals) {
            throw new UserError("Der Kreditbetrag muss größer als null sein und darf höchstens {$decimals} Nachkommastellen haben.", 'principal');
        }
        if (!isset($data['annualRate']) || Num::of($data['annualRate'])->isNegative() || Num::of($data['annualRate'])->isGreaterThan(1000)) {
            throw new UserError('Der Zins liegt zwischen 0 und 1000 Prozent im Jahr.', 'annualRate');
        }
        if (!\is_int($data['installments']) || $data['installments'] < 1 || $data['installments'] > 120) {
            throw new UserError('Möglich sind 1 bis 120 Raten.', 'installments');
        }
        if (!isset(self::INTERVALS[$data['interval']])) {
            throw new UserError('Bitte wähle, in welchem Abstand die Raten kommen.', 'interval');
        }
        $data += ['firstDue' => LoanPlan::dueDate($today, $data['interval'], 2)];
        if (\preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data['firstDue']) !== 1 || $data['firstDue'] <= $today) {
            throw new UserError('Die erste Rate muss in der Zukunft liegen.', 'firstDue');
        }
        $terms = ['rate' => Num::plain($data['annualRate']), 'interval' => $data['interval'], 'repayment' => $data['repayment'], 'firstDue' => $data['firstDue'], 'installments' => $data['installments'], 'decimals' => $decimals, 'extra' => $data['extraEffect']];
        $schedule = LoanPlan::schedule($terms, Num::of($data['principal']['amount']));
        $data = [
            'annualRate' => $terms['rate'], 'decimals' => $decimals, 'schedule' => $schedule, 'totalInterest' => Money::of($asset, Num::sum(\array_column($schedule, 'interest')), $decimals),
        ] + $data;
        $till = $this->till($state, $case->partyId('bank'));
        if ($till !== null && !isset($data['payeeAccount'])) {
            $data['payeeBank'] = $this->node->entities()->local($till->bankId)->reference();
            $data['payeeAccount'] = $till->formatted();
        }

        return $data;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function completeAcceptance(State $state, CaseFile $case, array $data): array
    {
        if ($case->party('customer')['state'] !== $state->id) {
            return $data;
        }
        $number = (string)($data['payoutAccount'] ?? '');
        if ($number === '') {
            if ($data['directDebit'] ?? false) {
                throw new UserError('Für automatische Raten braucht es ein Konto.', 'payoutAccount');
            }

            return $data;
        }
        if (!isset($data['payoutBank'])) {
            $account = $this->ownAccount($state, $case->partyId('customer'), $number);
            $data['payoutAccount'] = $account->formatted();
            $data['payoutBank'] = $this->node->entities()->local($account->bankId)->reference();
        }

        return $data;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function completeRecord(State $state, CaseFile $case, string $stepId, array $data): array
    {
        $plan = $this->plan($state, $case);
        if (!\is_array($data['received'] ?? null) || Money::asset($data['received']) !== self::asset($case)) {
            throw new UserError('Der Betrag muss in der Währung des Kredits sein.', 'received');
        }
        $this->checkAmount($plan, $data['received']['amount'], $case);
        if ($data['receivedOn'] > $this->today()) {
            throw new UserError('Der Tag des Eingangs liegt in der Zukunft.', 'receivedOn');
        }
        $parts = $plan->allocate($data['received']['amount'], $data['receivedOn']) ?? throw new UserError('An diesem Tag war weniger offen. Bitte prüfe Betrag und Datum.', 'received');
        $reported = $this->openReport($state, $case)['data']['payment'] ?? null;
        if ($reported !== null) {
            $data += ['payment' => $reported];
        }
        $number = $this->debits[$stepId] ?? '';
        if ($number !== '') {
            if (Ledger::normalize($number) !== Ledger::normalize((string)$this->debitAccount($state, $case, $this->openReport($state, $case)))) {
                throw new UserError('Der Kunde hat nicht erlaubt, dieses Konto zu belasten.', 'account');
            }
            $this->till($state, $case->partyId('bank')) ?? throw new UserError('Die Bank hat kein Girokonto für Raten.');
            $this->wisim->currencies()->hold($state, self::holdId($case->id, $stepId), $this->ownAccount($state, $case->partyId('customer'), $number), $data['received'], ['text' => $case->title, 'case' => $case->id]);
        }
        $decimals = $plan->terms['decimals'];

        return ['feePart' => Num::fixed($parts['fee'], $decimals), 'interestPart' => Num::fixed($parts['interest'], $decimals), 'principalPart' => Num::fixed($parts['principal'], $decimals), 'outstanding' => Money::of(self::asset($case), $parts['outstanding'], $decimals)] + ($parts['schedule'] === [] ? [] : ['schedule' => $parts['schedule']]) + $data;
    }

    // Prüfung durch die Bank

    /** @param array<string, mixed> $step */
    private function guard(State $state, ?CaseFile $case, array $step): void
    {
        $data = $step['data'];
        if ($step['action'] === 'open') {
            $bank = $step['parties']['bank'][0];
            $this->wisim->customs()->assertAllowed($state, [$step['parties']['customer'][0], $bank], [], true);
            $known = $this->wisim->banks()->find($state, $bank['id']);
            if ($this->wisim->depth()->has($state, 'accounts') && $known !== null && (!$known['active'] || !$known['config']['loans'])) {
                throw new ProtocolError('rejected_by_policy', "{$bank['name']} vergibt derzeit keine Kredite.");
            }
            if (!Num::of($data['amount']['amount'])->isPositive()) {
                throw new ProtocolError('invalid_data', 'Der Betrag muss größer als null sein.', ['field' => 'amount']);
            }

            return;
        }
        if ($case === null) {
            return;
        }
        switch ($step['action']) {
            case 'accept':
                $this->wisim->customs()->assertAllowed($state, [$case->party('customer'), $case->party('bank')], [], true);
                $until = $case->value('validUntil');
                if (\is_string($until) && $until < $this->today()) {
                    throw new ProtocolError('invalid_transition', 'Dieses Angebot ist abgelaufen. Bitte die Bank um ein neues.');
                }
                $bank = $data['payoutBank'] ?? null;
                if (\is_array($bank) && Entity::stateOf($bank['id']) === $state->id && $this->wisim->depth()->has($state, 'accounts')) {
                    $this->requireAccount($state, $case, (string)($data['payoutAccount'] ?? ''), 'payoutAccount');
                }
                break;
            case 'reportPayment':
                $plan = $this->plan($state, $case);
                $money = $data['reportedAmount'];
                if (Money::asset($money) !== self::asset($case)) {
                    throw new ProtocolError('invalid_data', 'Der Betrag muss in der Währung des Kredits sein.', ['field' => 'reportedAmount']);
                }
                if ($this->openReport($state, $case) !== null) {
                    throw new ProtocolError('conflict', 'Zu diesem Kredit ist schon eine Zahlung gemeldet, die die Bank noch prüft.');
                }
                if (isset($data['payment'])) {
                    $this->wisim->receipts()->assertUnused($state, $data['payment'], $this->recordedPayments($state, $case));
                }
                try {
                    $this->checkAmount($plan, $money['amount'], $case);
                } catch (UserError $e) {
                    throw new ProtocolError('invalid_data', $e->getMessage(), ['field' => 'reportedAmount']);
                }
                if ($data['method'] === 'account') {
                    $account = $this->requireAccount($state, $case, (string)($data['debitAccount'] ?? ''), 'debitAccount');
                    if (!$this->affords($state, $account, self::asset($case), $money['amount'])) {
                        throw new ProtocolError('insufficient_funds', "Das Guthaben auf dem Konto {$account->formatted()} reicht nicht aus.", ['field' => 'debitAccount']);
                    }
                }
                break;
            case 'recordPayment':
            case 'recordPartial':
            case 'recordFinal':
                [$counted, $reported] = $this->wisim->receipts()->counted($state, $case, self::RECORDS);
                if (($payment = $data['payment'] ?? $reported) !== null) {
                    $this->wisim->receipts()->assertUnused($state, $payment, $counted);
                }
                if ($this->recordAction($case, $this->plan($state, $case), $data['received']['amount'], $data['receivedOn']) !== $step['action']) {
                    throw new ProtocolError('invalid_transition', 'Der Betrag passt nicht zu dieser Aktion. Bitte prüfe den aktuellen Stand.');
                }
                $till = $this->till($state, $case->partyId('bank'));
                $report = $this->openReport($state, $case);
                if ($till === null && ($report['data']['method'] ?? '') === 'transfer' && $this->comesByClearing($state, $case, $data, $report)) {
                    throw new ProtocolError('rejected_by_policy', "{$case->party('bank')['name']} hat kein Girokonto, auf dem das Geld ankommen kann. Eröffne zuerst eines auf der Seite der Bank.");
                }
                if ($till !== null && $this->wisim->ledger()->findHold($state, self::holdId($case->id, $step['step'])) === null && $this->comesByClearing($state, $case, $data, $report)) {
                    $this->wisim->banks()->assertPartnerLimit($state, $till->bankId, $case->party('customer')['state'] . '.state', Money::asset($data['received']), $data['received']['amount']);
                }
                break;
            case 'disburse':
                $this->checkPayoutPlan($state, $case, $data, Clock::parse($step['time']));
                if (isset($data['payoutPayment'])) {
                    $this->wisim->receipts()->assertUnused($state, $data['payoutPayment'], []);
                }
                $this->reservePayout($state, $case, $data);
                break;
            case 'remind':
                if (Num::of($data['reminderFee'] ?? '0')->isGreaterThan(Num::of($case->value('lateFee', '0')))) {
                    throw new ProtocolError('invalid_data', 'Die Mahngebühr ist höher als vereinbart.', ['field' => 'reminderFee']);
                }
                break;
        }
    }

    private function isUsed(State $state, CaseFile $case, string $payment): bool
    {
        return \in_array($payment, $this->recordedPayments($state, $case), true);
    }

    /** Überweisungen, die in diesem Kredit schon verbucht sind. @return list<string> */
    private function recordedPayments(State $state, CaseFile $case): array
    {
        return \array_values($this->wisim->receipts()->counted($state, $case, self::RECORDS)[0]);
    }

    /**
     * Ein neuer Plan gilt nur nach einer verspäteten Auszahlung, und nur der, der sich aus dem Angebot ergibt.
     *
     * @param array<string, mixed> $data Angaben der Auszahlung
     * @param int $at wann die Bank den Schritt unterschrieben hat
     */
    private function checkPayoutPlan(State $state, CaseFile $case, array $data, int $at, ?int $before = null): void
    {
        // Ein Tag Spielraum, weil jeder Staat seinen eigenen Kalendertag hat. Ein späterer Tag verschöbe den ganzen Plan.
        if ($data['disbursedOn'] > \gmdate('Y-m-d', $at + 86400)) {
            throw new ProtocolError('invalid_data', 'Der Tag der Auszahlung liegt in der Zukunft.', ['field' => 'disbursedOn']);
        }
        $plan = LoanPlan::of((function () use ($state, $case, $before): \Generator {
            foreach ($this->node->cases()->eachEntry($state, $case->id) as $entry) {
                if ($before === null || (int)$entry['seq'] < $before) {
                    yield $entry;
                }
            }
        })());
        if ($plan === null) {
            return;
        }
        if ($data['disbursedOn'] < $plan->terms['firstDue']) {
            if (isset($data['schedule']) || (isset($data['firstDue']) && $data['firstDue'] !== $plan->terms['firstDue'])) {
                throw new ProtocolError('invalid_data', 'Vor der ersten Rate ausgezahlt gilt der vereinbarte Plan. Ein neuer ist nicht zulässig.', ['field' => 'schedule']);
            }

            return;
        }
        $first = LoanPlan::dueDate($data['disbursedOn'], $plan->terms['interval'], 2);
        if (($data['firstDue'] ?? null) !== $first) {
            throw new ProtocolError('invalid_data', "Nach dieser Auszahlung ist die erste Rate am {$first} fällig.", ['field' => 'firstDue']);
        }
        $expected = LoanPlan::schedule(['firstDue' => $first] + $plan->terms, Num::of($case->value('principal')['amount']));
        $given = $data['schedule'] ?? [];
        $same = \count($given) === \count($expected);
        foreach ($same ? $expected : [] as $i => $row) {
            $same = $same && (int)$given[$i]['number'] === $row['number'] && $given[$i]['due'] === $row['due'];
            foreach (['payment', 'interest', 'principal', 'balance'] as $field) {
                $same = $same && Num::of($given[$i][$field])->isEqualTo(Num::of($row[$field]));
            }
        }
        if (!$same) {
            throw new ProtocolError('invalid_data', 'Der neue Tilgungsplan passt nicht zu den vereinbarten Bedingungen.', ['field' => 'schedule']);
        }
    }

    /**
     * Prüfung beim Kunden, bevor eine Schuld entsteht: Der Plan stimmt, und eine genannte Überweisung hat das Geld gebracht.
     *
     * @param array<string, mixed> $entry
     */
    private function checkPayout(State $state, CaseFile $case, array $entry): void
    {
        $data = $entry['data'];
        $this->checkPayoutPlan($state, $case, $data, Clock::parse($entry['time']), (int)$entry['seq']);
        if (!isset($data['payoutPayment'])) {
            return;
        }
        $payment = $this->node->cases()->find($state, $data['payoutPayment']);
        if ($payment !== null && ($payment->type() !== 'payment.transfer' || $payment->partyId('payer') !== $case->partyId('bank') || $payment->partyId('payee') !== $case->partyId('customer') || $payment->value('loan') !== $case->id
            || Money::asset($payment->value('amount')) !== self::asset($case) || !Num::of($payment->value('amount')['amount'])->isEqualTo(Num::of($case->value('principal')['amount'])) || ($payment->final && $payment->status !== 'completed'))) {
            throw new ProtocolError('invalid_data', 'Die genannte Überweisung hat diesen Kredit nicht ausgezahlt.', ['field' => 'payoutPayment']);
        }
        if ($payment?->status !== 'completed') {
            // Nach einer Rücksicherung kann die Überweisung noch fehlen. Der Eintrag kommt später noch einmal.
            throw new ProtocolError('unavailable', 'Die Überweisung zu dieser Auszahlung ist hier noch nicht angekommen.');
        }
    }

    /** Merkt den Kreditbetrag auf dem Geschäftskonto vor, wenn ihn dieser Eintrag im Kontobuch auszahlt. @param array<string, mixed> $data */
    private function reservePayout(State $state, CaseFile $case, array $data): void
    {
        if (!$this->wisim->depth()->has($state, 'accounts') || isset($data['payoutPayment'])) {
            return;
        }
        $till = $this->till($state, $case->partyId('bank'));
        if ($data['payoutMethod'] === 'transfer' && ($till === null || $case->party('customer')['state'] === $state->id)) {
            // Sonst entstünde eine Schuld, ohne dass Geld geflossen ist.
            throw new ProtocolError('rejected_by_policy', $till === null ? $case->party('bank')['name'] . ' hat kein Girokonto, von dem sie überweisen kann. Eröffne zuerst eines auf der Seite der Bank.'
                : 'Eine Überweisung im eigenen Staat bucht die Bank selbst. Nutze dafür „Auszahlen“ auf der Kreditseite.', ['field' => 'payoutMethod']);
        }
        if ($data['payoutMethod'] === 'account') {
            $this->requireAccount($state, $case, (string)$case->value('payoutAccount', ''), 'payoutMethod');
            if ($till === null) {
                throw new ProtocolError('rejected_by_policy', $case->party('bank')['name'] . ' hat kein Girokonto, von dem sie auszahlen kann.');
            }
        }
        if ($till !== null && $this->payoutTarget($state, $case, $data, $till) !== null) {
            $this->wisim->ledger()->hold($state, "loan:{$case->id}:payout", $till->number, self::asset($case), $case->value('principal')['amount'], ['text' => 'Auszahlung ' . $case->title, 'case' => $case->id]);
        }
    }

    /** Wohin die Bank im eigenen Kontobuch auszahlt: auf das Konto des Kunden oder in die Verrechnung mit seinem Staat. null: außerhalb der Bücher @param array<string, mixed> $data */
    private function payoutTarget(State $state, CaseFile $case, array $data, Account $till): ?string
    {
        return match (true) {
            isset($data['payoutPayment']) => null,
            $data['payoutMethod'] === 'account' => $this->wisim->ledger()->get($state, (string)$case->value('payoutAccount', ''))->number,
            $data['payoutMethod'] === 'transfer' && $case->party('customer')['state'] !== $state->id => $this->clearing($state, $till, $case->party('customer')['state'])->number,
            default => null,
        };
    }

    /**
     * Kommt eine festgehaltene Zahlung über die Verrechnung? So ist es, wenn der Kunde nicht überweisen kann und sie gemeldet
     * hat. Liegt das Konto der Bank woanders, steht das Geld schon dort.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $report gemeldete Zahlung
     */
    private function comesByClearing(State $state, CaseFile $case, array $data, ?array $report): bool
    {
        return !isset($data['payment']) && !isset($report['data']['payment'])
            && $this->wisim->receipts()->comesByClearing($state, $case->party('customer')['state'], (string)($report['data']['method'] ?? ''), $case->value('payeeBank'), (string)$case->value('payeeAccount', ''));
    }

    private function requireAccount(State $state, CaseFile $case, string $number, string $field): Account
    {
        $account = $this->wisim->ledger()->find($state, $number);
        if ($account === null || $account->kind !== 'current' || $account->status === 'closed' || $account->holderId !== $case->partyId('customer')) {
            throw new ProtocolError('unknown_recipient', "Das Konto {$number} gehört nicht zu {$case->party('customer')['name']} oder ist kein Girokonto.", ['field' => $field]);
        }

        return $account;
    }

    /** Reicht das Konto, notfalls nach einem Umtausch? */
    private function affords(State $state, Account $account, string $asset, string $amount): bool
    {
        $currencies = $this->wisim->currencies();
        if ($account->status !== 'active') {
            return false;
        }

        return $this->wisim->ledger()->covers($state, $account->number, $asset, $amount)
            || ($account->currency !== $asset && $currencies->rate($state, $account->currency, $asset) !== null && $this->wisim->ledger()->covers($state, $account->number, $account->currency, $currencies->cost($state, $amount, $account->currency, $asset)));
    }

    // Folgen

    /** @param array<string, mixed> $entry */
    private function effect(State $state, CaseFile $case, array $entry): void
    {
        $lends = $case->party('bank')['state'] === $state->id;
        $borrows = $case->party('customer')['state'] === $state->id;
        $data = $entry['data'];
        if ($entry['action'] === 'disburse' && $borrows && !$case->isHost) {
            $this->checkPayout($state, $case, $entry);
        }
        $payment = $entry['action'] === 'disburse' ? $data['payoutPayment'] ?? null : $this->wisim->receipts()->counted($state, $case, self::RECORDS)[0][(int)$entry['seq']] ?? null;
        if ($case->isHost && $payment !== null) {
            $this->wisim->receipts()->markUsed($state, $payment, $case->id);
        }
        if ($borrows && !$case->isHost && \in_array($entry['action'], self::RECORDS, true)) {
            $this->checkRecord($state, $case, $entry);
        }
        if ($entry['action'] === 'open' && $lends) {
            $this->wisim->banks()->reportUnstaffed($state, $case, 'offer');
        }
        if ($this->wisim->depth()->has($state, 'accounts')) {
            switch ($entry['action']) {
                case 'accept':
                    if ($lends && $this->till($state, $case->partyId('bank')) !== null && (string)$case->value('payoutAccount', '') !== '') {
                        $this->wisim->soon($state, 'loan-payout', ['case' => $case->id]);
                    }
                    break;
                case 'disburse':
                    $this->bookPayout($state, $case, $entry, $lends, $borrows);
                    break;
                case 'reportPayment':
                    if ($lends && $data['method'] === 'account') {
                        $this->wisim->soon($state, 'loan-debit', ['case' => $case->id, 'seq' => (int)$entry['seq']]);
                    } elseif ($borrows) {
                        $this->bookHeld($state, $case, $entry, $data['reportedAmount'], "loan-report:{$case->id}:{$entry['seq']}", fn (Account $from): string => $this->clearing($state, $from, $case->party('bank')['state'])->number, 'Zahlung an: ' . $case->party('bank')['name']);
                    }
                    break;
                case 'recordPayment':
                case 'recordPartial':
                case 'recordFinal':
                    if ($lends) {
                        $this->bookReceipt($state, $case, $entry);
                    }
                    break;
            }
        }
        if ($borrows && \in_array($entry['action'], self::RECORDS, true)) {
            $report = $this->openReport($state, $case, (int)$entry['seq']);
            if ($report !== null) {
                // Nennt die Bank eine Überweisung, meint sie anderes Geld als die gemeldete Zahlung vom Konto.
                $received = isset($data['payment']) ? '0' : $data['received']['amount'];
                $this->wisim->receipts()->refundReport($state, $case, "loan-report:{$case->id}:{$report['seq']}", $received, "loan-refund:{$case->id}:{$entry['seq']}", 'wirtschaft/kredite/' . $case->id);
            }
        }
        if ($entry['action'] === 'rejectReport' && $borrows) {
            $report = $this->openReport($state, $case, (int)$entry['seq']);
            if ($report !== null) {
                $this->wisim->ledger()->reverse($state, "loan-report:{$case->id}:{$report['seq']}", 'Zahlung nicht angekommen', '', true);
            }
        }
        $this->remember($state, $case);
    }

    /** Der Kunde rechnet nach, was eine fremde Bank festhält. Ein Fehler darin bucht nichts, deshalb genügt eine Warnung. @param array<string, mixed> $entry */
    private function checkRecord(State $state, CaseFile $case, array $entry): void
    {
        $before = $case->value('principal')['amount'];
        foreach ($this->node->cases()->eachEntry($state, $case->id, self::RECORDS) as $earlier) {
            if ((int)$earlier['seq'] < (int)$entry['seq']) {
                $before = $earlier['data']['outstanding']['amount'];
            }
        }
        $data = $entry['data'];
        $wrong = match (true) {
            !Num::of($data['feePart'])->plus(Num::of($data['interestPart']))->plus(Num::of($data['principalPart']))->isEqualTo(Num::of($data['received']['amount'])) => 'Gebühren, Zinsen und Tilgung ergeben nicht den eingegangenen Betrag.',
            !Num::of($before)->minus(Num::of($data['principalPart']))->isEqualTo(Num::of($data['outstanding']['amount'])) => 'Die Restschuld passt nicht zur Tilgung.',
            default => null,
        };
        if ($wrong !== null) {
            $this->node->notifications()->entity($case->partyId('customer'), 'case', 'Die Bank hat sich verrechnet', "{$case->title}: {$wrong} Bitte kläre das mit der Bank ({$case->party('bank')['name']}).", 'wirtschaft/kredite/' . $case->id);
        }
    }

    /** Verrechnungskonto mit einem Staat, dessen Bank keine Überweisungen annimmt. */
    private function clearing(State $state, Account $account, string $partnerStateId): Account
    {
        return $this->wisim->banks()->clearing($state, $account->bankId, $partnerStateId . '.state');
    }

    /** @param array<string, mixed> $entry */
    private function bookPayout(State $state, CaseFile $case, array $entry, bool $lends, bool $borrows): void
    {
        $data = $entry['data'];
        $money = $case->value('principal');
        $key = "loan:{$case->id}:payout";
        $info = ['kind' => 'loan', 'text' => 'Auszahlung ' . $case->title, 'case' => $case->id, 'actor' => $entry['actor']['name'] ?? ''];
        if ($lends) {
            $till = $this->till($state, $case->partyId('bank'));
            $to = $till === null ? null : $this->payoutTarget($state, $case, $data, $till);
            if ($till !== null && $to !== null) {
                // Vorgemerkt hat den Betrag die Prüfung vor dem Eintrag.
                $this->wisim->ledger()->transfer($state, $key, $till->number, $to, Money::asset($money), $money['amount'], ['holds' => [$key], 'force' => true] + $info);
            }
        } elseif ($borrows && !isset($data['payoutPayment']) && $data['payoutMethod'] === 'transfer') {
            // Hier meldet nur der andere Staat, dass Geld geflossen ist. Mehr als das Limit gibt eine Person frei.
            $account = $this->wisim->ledger()->find($state, (string)$case->value('payoutAccount', ''));
            if ($account !== null && $account->holderId === $case->partyId('customer')) {
                $this->wisim->arrivals()->receive($state, $account, $case->party('bank')['state'] . '.state', $money, $key, $info);
            }
        }
    }

    /** Löst die Vormerkung eines Schritts ein. @param array<string, mixed> $entry @param array{amount: string, currency: string, issuer: string} $money @param callable(Account): string $target */
    private function bookHeld(State $state, CaseFile $case, array $entry, array $money, string $key, callable $target, string $text): bool
    {
        $id = self::holdId($case->id, $entry['step']);
        $hold = $this->wisim->ledger()->findHold($state, $id);
        if ($hold === null || $hold['status'] !== 'active') {
            return false;
        }
        $account = $this->wisim->ledger()->get($state, $hold['account']);
        $this->bookDebit($state, $case, $account, $this->wisim->currencies()->heldExchange($state, $hold), $money, $key, $target($account), $text, [$id]);

        return true;
    }

    /** @param list<array{account: string, asset: string, amount: BigDecimal}> $exchange @param array{amount: string, currency: string, issuer: string} $money @param list<string> $holds */
    private function bookDebit(State $state, CaseFile $case, Account $account, array $exchange, array $money, string $key, string $target, string $text, array $holds): void
    {
        $asset = Money::asset($money);
        $this->wisim->ledger()->post($state, $key, [
            ...$exchange, ['account' => $account->number, 'asset' => $asset, 'amount' => Num::of($money['amount'])->negated()], ['account' => $target, 'asset' => $asset, 'amount' => $money['amount']],
        ], ['kind' => 'loan', 'text' => $text, 'case' => $case->id, 'holds' => $holds, 'force' => true]);
    }

    /** @param array<string, mixed> $entry */
    private function bookReceipt(State $state, CaseFile $case, array $entry): void
    {
        $data = $entry['data'];
        $till = $this->till($state, $case->partyId('bank'));
        $decimals = (int)$case->value('decimals', 2);
        $text = ($entry['action'] === 'recordFinal' ? 'Letzte Rate ' : 'Rate ') . $case->title . ', davon ' . \str_replace('.', ',', Num::fixed($data['interestPart'], $decimals)) . ' Zinsen';
        $key = "loan:{$case->id}:{$entry['seq']}";
        if ($till === null || $this->bookHeld($state, $case, $entry, $data['received'], $key, static fn (Account $from): string => $till->number, $text) || isset($data['payment'])) {
            return;
        }
        $report = $this->openReport($state, $case, (int)$entry['seq']);
        if ($this->comesByClearing($state, $case, $data, $report)) {
            $this->wisim->ledger()->transfer($state, $key, $this->clearing($state, $till, $case->party('customer')['state'])->number, $till->number, Money::asset($data['received']), $data['received']['amount'], ['kind' => 'loan', 'text' => $text, 'case' => $case->id, 'force' => true]);

            return;
        }
        // Nach einer Rücksicherung fehlt die Vormerkung. Abgebucht hat die Software damals nur gemeldete und erlaubte Zahlungen.
        $debited = ($entry['actor']['id'] ?? null) === null ? $this->debitAccount($state, $case, $report) : null;
        $account = $debited === null ? null : $this->wisim->ledger()->find($state, $debited);
        if ($account !== null && $account->holderId === $case->partyId('customer')) {
            $this->bookDebit($state, $case, $account, $this->wisim->currencies()->neededExchange($state, $account, $data['received']), $data['received'], $key, $till->number, $text, []);
        }
    }

    /** Hält den Stand im Verzeichnis fest. */
    private function remember(State $state, CaseFile $case): void
    {
        $plan = $this->plan($state, $case);
        if ($plan === null) {
            return;
        }
        $interest = $fees = BigDecimal::zero();
        $disbursed = null;
        foreach ($this->node->cases()->eachEntry($state, $case->id, ['disburse', ...self::RECORDS]) as $entry) {
            if (\in_array($entry['action'], self::RECORDS, true)) {
                $interest = $interest->plus(Num::of($entry['data']['interestPart']));
                $fees = $fees->plus(Num::of($entry['data']['feePart']));
            } else {
                $disbursed = $entry['data']['disbursedOn'];
            }
        }
        $key = ['state_id' => $state->id, 'case_id' => $case->id];
        $row = [
            'bank_id' => $case->partyId('bank'), 'customer_id' => $case->partyId('customer'), 'asset' => self::asset($case), 'principal' => Num::plain($case->value('principal')['amount']), 'outstanding' => Num::plain($plan->outstanding()), 'interest' => Num::plain($interest), 'fees' => Num::plain($fees),
            'status' => $case->status, 'next_due' => $plan->nextDue(), 'disbursed_on' => $disbursed, 'updated_at' => $this->node->clock->now(),
        ];
        if (!$this->node->db->insertIfMissing('wisim_loan', $key + $row)) {
            $this->node->db->update('wisim_loan', $row, $key);
        }
    }

    // Aufgaben

    /** @param array<string, mixed> $p */
    private function payOutSoon(State $state, array $p): void
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case === null || $case->status !== 'accepted') {
            return;
        }
        $obstacle = $this->payoutObstacle($state, $case);
        if ($obstacle !== null) {
            $this->wisim->tellBank($state, $case->partyId('bank'), $case->definition->scope('disburse'), 'Ein Kredit lässt sich noch nicht auszahlen', "{$case->party('customer')['name']} hat das Angebot angenommen. {$obstacle[1]}", 'wirtschaft/kredite/' . $case->id);

            return;
        }
        $this->attempt(fn () => $this->payOut($state, Actor::system('Kreditabteilung'), $case->id));
    }

    /** Bucht eine gemeldete Zahlung vom genannten Konto ab. @param array<string, mixed> $p */
    private function debitReported(State $state, array $p): void
    {
        $case = $this->node->cases()->find($state, $p['case']);
        $report = $case === null ? null : $this->openReport($state, $case);
        if ($report === null || (int)$report['seq'] !== (int)$p['seq']) {
            return;
        }
        $actor = Actor::system('Kontobuch');
        try {
            $this->record($state, $actor, $case->id, $report['data']['reportedAmount'], ['account' => (string)$report['data']['debitAccount'], 'step' => WiSim::stepId("loan-debit:{$case->id}:{$p['seq']}")]);
        } catch (UserError | ProtocolError $e) {
            $this->node->cases()->act($state, $case->id, $actor, $case->partyId('bank'), 'rejectReport', ['reason' => $e->getMessage()], WiSim::stepId("loan-debit-failed:{$case->id}:{$p['seq']}"));
        }
    }

    /** Eine Überweisung zu einem Kredit ist gutgeschrieben. @param array<string, mixed> $p */
    private function paymentSettled(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['loan']);
        $payment = $this->node->cases()->find($state, $p['payment']);
        if ($case === null || $payment === null || $case->type() !== 'bank.loan' || $payment->status !== 'completed') {
            return true;
        }
        $bank = $case->partyId('bank');
        if ($case->party('bank')['state'] === $state->id) {
            $money = $payment->value('amount');
            if ($payment->partyId('payer') === $bank && $payment->partyId('payee') === $case->partyId('customer') && $case->status === 'accepted' && Money::asset($money) === self::asset($case) && Num::of($money['amount'])->isEqualTo(Num::of($case->value('principal')['amount']))) {
                $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $bank, 'disburse', ['payoutMethod' => 'transfer', 'payoutPayment' => $payment->id], WiSim::stepId('loan-paid-out:' . $payment->id));
            } elseif ($payment->partyId('payee') === $bank && \in_array($case->status, self::RUNNING, true) && Money::asset($money) === self::asset($case) && !$this->isUsed($state, $case, $payment->id)) {
                $this->recordCredit($state, $case, $money, ['payment' => $payment->id, 'step' => WiSim::stepId('loan-received:' . $payment->id)]);
            }

            return true;
        }
        if ($payment->partyId('payer') !== $case->partyId('customer') || !\in_array($case->status, self::RUNNING, true) || $this->isUsed($state, $case, $payment->id)) {
            return true;
        }
        // Hält die Bank den Eingang nicht selbst fest, meldet der Kunde ihn nach einer Stunde.
        if (!($p['late'] ?? false)) {
            $this->wisim->soon($state, 'loan-payment', ['loan' => $case->id, 'payment' => $payment->id, 'late' => true], 3600);

            return true;
        }
        if ($case->pending !== null) {
            return false;
        }
        if ($this->openReport($state, $case) === null) {
            $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('customer'), 'reportPayment', ['reportedAmount' => $payment->value('amount'), 'method' => 'transfer', 'payment' => $payment->id], WiSim::stepId('loan-reported:' . $payment->id));
        }

        return true;
    }

    /**
     * Eine Zahlung zu einem Kredit ist im eigenen Kontobuch gutgeschrieben. Die eigene Bank hält sie fest, einer Bank in einem
     * anderen Staat, die hier ein Konto hat, wird sie gemeldet.
     *
     * @param array<string, mixed> $p loan, payer, payee, amount, key
     */
    private function creditArrived(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['loan']);
        if ($case === null || $case->type() !== 'bank.loan' || $case->partyId('bank') !== $p['payee'] || !\in_array($case->status, self::RUNNING, true) || Money::asset($p['amount']) !== self::asset($case)) {
            return true;
        }
        if ($case->isHost) {
            $this->recordCredit($state, $case, $p['amount'], ['step' => WiSim::stepId('loan-received:' . $p['key'])]);

            return true;
        }
        if ($case->partyId('customer') !== $p['payer']) {
            return true;
        }
        if ($case->pending !== null || $this->openReport($state, $case) !== null) {
            return false;
        }
        $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('customer'), 'reportPayment', [
            'reportedAmount' => $p['amount'], 'method' => 'transfer', 'paymentNote' => 'Gutgeschrieben auf dem Konto ' . $case->value('payeeAccount', 'der Bank'),
        ], WiSim::stepId('loan-reported:' . $p['key']));

        return true;
    }

    /** Hält eine gutgeschriebene Zahlung fest, höchstens bis zur Ablösung. @param array{amount: string, currency: string, issuer: string} $money @param array<string, mixed> $options wie bei `record()` */
    private function recordCredit(State $state, CaseFile $case, array $money, array $options): void
    {
        $payoff = $this->amounts($case, $this->plan($state, $case))['payoff'];
        $over = Num::of($money['amount'])->minus(Num::of($payoff));
        $this->record($state, Actor::system('Kontobuch'), $case->id, $over->isPositive() ? ['amount' => $payoff] + $money : $money, [
            'note' => $over->isPositive() ? 'Es gingen ' . \str_replace('.', ',', Num::plain($over)) . " {$money['currency']} mehr ein als geschuldet. Die Bank erstattet sie." : '',
        ] + $options);
    }

    private function attempt(callable $work): void
    {
        try {
            $work();
        } catch (UserError | ProtocolError) {
            // Etwa ein leeres Konto. Der nächste Durchgang versucht es wieder.
        }
    }

    // Hintergrundlauf

    /** Zahlt angenommene Kredite aus, zieht fällige Raten ein und mahnt. */
    public function tick(State $state): void
    {
        if (!$this->wisim->depth()->has($state, 'accounts')) {
            return;
        }
        $rows = $this->node->db->all("SELECT case_id FROM {wisim_loan} WHERE state_id = ? AND (status = 'accepted' OR (status IN ('active', 'overdue', 'called') AND next_due <= ?) OR status = 'called') ORDER BY next_due, case_id", [$state->id, $this->today()]);
        foreach ($rows as $row) {
            $this->attempt(function () use ($state, $row): void {
                $case = $this->node->cases()->find($state, $row['case_id']);
                if ($case === null || $case->pending !== null || $case->frozen !== null) {
                    return;
                }
                if ($case->party('bank')['state'] === $state->id) {
                    $case->status === 'accepted' ? $this->retryPayout($state, $case) : $this->collect($state, $case);
                } elseif ($case->status !== 'accepted') {
                    $this->payDue($state, $case);
                }
            });
            $this->node->flush();
        }
    }

    private function retryPayout(State $state, CaseFile $case): void
    {
        if ((string)$case->value('payoutAccount', '') !== '' && $this->running($state, $case, 'bank') === null && !$this->triedToday($state, $case, 'bank')) {
            $this->payOut($state, Actor::system('Kreditabteilung'), $case->id);
        }
    }

    /** Nach einer abgelehnten Überweisung geht es erst am nächsten Tag weiter. */
    private function triedToday(State $state, CaseFile $case, string $payerRole): bool
    {
        $last = $this->payments($state, $case, $payerRole)[0] ?? null;

        return $last !== null && $last->status !== 'completed' && $this->wisim->depth()->day($last->openedAt) === $this->today();
    }

    /** Beträge, die ein Einzug nacheinander versucht: alles Fällige, sonst so viele ganze Raten wie möglich. @return list<string> */
    private function attempts(CaseFile $case, LoanPlan $plan): array
    {
        $today = $this->today();
        $amounts = $case->status === 'called' ? [$plan->payoff($today)] : [];
        foreach (\array_reverse($plan->rows($today)) as $row) {
            if ($row['due'] <= $today && Num::of($row['open'])->isPositive()) {
                $amounts[] = $plan->due($row['due']);
            }
        }

        return \array_map(static fn (BigDecimal $a): string => Num::fixed($a, $plan->terms['decimals']), \array_filter($amounts, static fn (BigDecimal $a): bool => $a->isPositive()));
    }

    /** Seite der Bank: einziehen, was das Konto hergibt, sonst mahnen. */
    private function collect(State $state, CaseFile $case): void
    {
        $plan = $this->plan($state, $case);
        $bank = $case->value('payoutBank');
        $debits = $case->value('directDebit') === true && \is_array($bank) && Entity::stateOf($bank['id']) === $state->id;
        if ($this->openReport($state, $case) !== null) {
            return;
        }
        if ($debits && $this->till($state, $case->partyId('bank')) !== null) {
            $account = $this->wisim->ledger()->find($state, (string)$case->value('payoutAccount'));
            foreach ($account === null ? [] : $this->attempts($case, $plan) as $amount) {
                if ($this->affords($state, $account, self::asset($case), $amount)) {
                    $case = $this->record($state, Actor::system('Einzug'), $case->id, Money::of(self::asset($case), $amount, $plan->terms['decimals']), ['account' => $account->number, 'step' => WiSim::stepId("loan-collect:{$case->id}:{$case->headSeq}")]);
                    break;
                }
            }
        }
        if (!\in_array($case->status, ['active', 'overdue'], true)) {
            return;
        }
        // Gemahnt wird jede versäumte Rate einmal. Ohne Einzug bleiben ein paar Tage für eine Überweisung.
        $late = $this->plan($state, $case)->dueUpTo(Depth::addDays($this->today(), $debits ? -1 : -1 - self::GRACE_DAYS));
        $reminded = 0;
        foreach ($this->node->cases()->eachEntry($state, $case->id, ['remind']) as $entry) {
            $reminded = (int)$entry['data']['overdueUpTo'];
        }
        if ($late > $reminded && $this->running($state, $case, 'customer') === null) {
            $this->node->cases()->act($state, $case->id, Actor::system('Mahnwesen'), $case->partyId('bank'), 'remind', [], WiSim::stepId("loan-remind:{$case->id}:{$late}"));
        }
    }

    /**
     * Seite des Kunden: fällige Raten vom eigenen Konto an eine Bank im Ausland überweisen. Hat die Bank eine ausgeführte
     * Zahlung nicht anerkannt, zahlt die Software kein zweites Mal. Das entscheidet der Kunde. Solange das Geld aus dem
     * Kredit nicht angekommen ist, zahlt sie nichts.
     */
    private function payDue(State $state, CaseFile $case): void
    {
        $bank = $case->value('payoutBank');
        if ($case->value('directDebit') !== true || !\is_array($bank) || Entity::stateOf($bank['id']) !== $state->id || $this->unconfirmed($state, $case, 'customer') !== [] || $this->openReport($state, $case) !== null || $this->triedToday($state, $case, 'customer')
            || $this->wisim->arrivals()->waits($state, $case->id) || $this->undelivered($state, [$case]) !== []) {
            return;
        }
        $account = $this->wisim->ledger()->find($state, (string)$case->value('payoutAccount'));
        foreach ($account === null ? [] : $this->attempts($case, $this->plan($state, $case)) as $amount) {
            if ($this->affords($state, $account, self::asset($case), $amount)) {
                $this->pay($state, Actor::system('Dauerauftrag'), $case->id, $account->number, $amount, ['step' => WiSim::stepId("loan-pay:{$state->id}:{$case->id}:" . \count($this->payments($state, $case, 'customer')))]);
                break;
            }
        }
    }
}
