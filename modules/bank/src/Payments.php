<?php

declare(strict_types=1);

namespace MuLink\Bank;

use Brick\Math\BigDecimal;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Überweisungen im eigenen Staat, der Vorgang `payment.transfer` zwischen Staaten und der Ausgleich
 * `payment.settlement` zwischen Banken.
 *
 * Beim Beauftragen wird das Geld nur vorgemerkt. Erst wenn die Bank des Empfängers gutschreibt, buchen beide Seiten:
 * Zahler an Verrechnungskonto und, gespiegelt, Verrechnungskonto an Empfänger.
 *
 * Ein eigenes Konto wird nur belastet, wenn der eigene Staat die Zahlung selbst beauftragt oder freigegeben hat. Dass der
 * Protokollführer sie gutschreibt, genügt nicht.
 */
final class Payments
{
    /** @var array<string, array{purpose: Purpose, module: string, text: string}> */
    private array $served = [];

    public function __construct(private readonly Node $node, private readonly Bank $bank)
    {
    }

    public function register(): void
    {
        $cases = $this->node->cases();
        $cases->prepare('payment.transfer', $this->prepareTransfer(...));
        $cases->guard('payment.transfer', $this->guardTransfer(...));
        $cases->effect('payment.transfer', $this->effectTransfer(...));
        $cases->rejected('payment.transfer', function (State $state, CaseFile $case, array $step): void {
            if (\in_array($step['action'], ['open', 'authorize'], true)) {
                $this->bank->ledger()->release($state, self::holdId($case->id));
            }
        });
        $cases->prepare('payment.settlement', $this->prepareSettlement(...));
        $cases->guard('payment.settlement', $this->guardSettlement(...));
        $cases->effect('payment.settlement', $this->effectSettlement(...));
        $cases->rejected('payment.settlement', function (State $state, CaseFile $case, array $step): void {
            if ($step['action'] === 'open') {
                $this->bank->ledger()->release($state, 'settlement:' . $case->id);
            }
        });
        $this->bank->tasks()->on('payment-credit', $this->creditSoon(...));
        $this->bank->tasks()->on('payment-authorize', $this->authorizeSoon(...));
        $this->bank->tasks()->on('settlement-confirm', $this->settleSoon(...));
    }

    /**
     * Meldet einen Zweck an. Er gilt, solange das Modul eingeschaltet ist.
     *
     * @param string $field Feld der Vorgangsart `payment.transfer`, das den bezahlten Vorgang nennt
     * @param string $text Erklärung für `bank/transfers`, leer: Dort gibt es das Feld nicht.
     */
    public function serve(string $field, Purpose $purpose, string $module, string $text = ''): void
    {
        $this->served[$field] = ['purpose' => $purpose, 'module' => $module, 'text' => $text];
    }

    /** @return array<string, Purpose> Feld → Zweck */
    public function purposes(State $state): array
    {
        return \array_map(static fn (array $s): Purpose => $s['purpose'], \array_filter($this->served, fn (array $s): bool => $this->node->modules()->isActive($state, $s['module'])));
    }

    /** Zwecke, die `bank/transfers` annimmt. @return array<string, array{text: string, module: string}> */
    public function fields(): array
    {
        return \array_map(static fn (array $s): array => ['text' => $s['text'], 'module' => $s['module']], \array_filter($this->served, static fn (array $s): bool => $s['text'] !== ''));
    }

    private static function holdId(string $caseId): string
    {
        return 'payment:' . $caseId;
    }

    /**
     * Überweist Geld. Liegt das Zielkonto im eigenen Staat, wird sofort gebucht, sonst entsteht ein Vorgang.
     *
     * @param array{from: string, amount: string, asset: string, to: string, purpose: string, fromBank?: string, bank?: string, payee?: string, source?: string, step?: string, ...} $order
     *        from: eigenes Konto, fromBank: bei einem Konto im Ausland dessen Bank, bank: Bank des Empfängers (leer: eigener Staat), payee: Empfänger,
     *        source: Währung, die belastet wird, falls umgetauscht werden soll, dazu höchstens ein Zweck, siehe `serve()`
     * @return CaseFile|null null: sofort gebucht
     */
    public function transfer(State $state, Actor $actor, array $order): ?CaseFile
    {
        $ledger = $this->bank->ledger();
        $step = $order['step'] ?? Codec::uuid();
        if (!Num::of($order['amount'])->isPositive()) {
            throw new UserError('Der Betrag muss größer als null sein.', 'amount');
        }
        if (\trim($order['purpose']) === '') {
            throw new UserError('Bitte gib einen Verwendungszweck an.', 'purpose');
        }
        $abroad = ($order['fromBank'] ?? '') !== '' && Entity::stateOf($order['fromBank']) !== $state->id;
        $bank = $order['bank'] ?? '';
        if (!$abroad && ($bank === '' || Entity::stateOf($bank) === $state->id)) {
            $from = $this->ownAccount($state, $order['from']);
            $target = $ledger->find($state, $order['to']);
            if (isset($target->type->notes['to'])) {
                throw new UserError($target->type->notes['to'], 'to');
            }
            if ($target === null || $target->kind !== 'current') {
                $hint = Ledger::isValidNumber(Ledger::normalize($order['to'])) || $bank !== '' ? 'Dieses Konto gibt es hier nicht. Liegt es in einem anderen Staat, gib auch die Bank an.' : 'Diese Kontonummer enthält einen Tippfehler oder gehört zu einer Bank in einem anderen Staat. Gib dann auch die Bank an.';
                throw new UserError($hint, 'to');
            }
            $this->node->authority()->require($actor, $from->holderId, 'payment.transfer.open');
            $this->bookLocal($state, $actor, $from, $target, $order, 'transfer:' . $step);

            return null;
        }
        $payer = $abroad ? $this->abroadHolder($state, $order) : $this->ownAccount($state, $order['from'])->holderId;
        $payerBank = $abroad ? $order['fromBank'] : $ledger->get($state, $order['from'])->bankId;
        if ($bank === '') {
            throw new UserError('Bitte gib die Bank des Empfängers an.', 'bank');
        }
        if (($order['payee'] ?? '') === '') {
            throw new UserError('Bitte gib den Empfänger an.', 'payee');
        }
        $data = ['amount' => Money::of($order['asset'], $order['amount']), 'payerAccount' => $abroad ? $order['from'] : Ledger::format(Ledger::normalize($order['from'])), 'payeeAccount' => \trim($order['to']), 'purpose' => $order['purpose']];
        $named = $this->named($state, $order);
        $data += $named;
        $related = \array_values($named)[0] ?? '';

        $case = $this->node->cases()->open($state, $actor, 'payment.transfer', $payer, ['payer' => [$payer], 'payee' => [$order['payee']], 'payerBank' => [$payerBank], 'payeeBank' => [$bank]], $data + ['_source' => $order['source'] ?? ''], [
            'title' => 'Überweisung: ' . $order['purpose'], 'step' => $step,
        ] + ($related === '' ? [] : ['related' => $related]));
        // Eine bekannte Schrittkennung liefert den alten Vorgang. Er darf nicht als Antwort auf einen anderen Auftrag gelten.
        if ($case->type() !== 'payment.transfer' || Money::asset($case->value('amount')) !== $order['asset'] || !Num::of($case->value('amount')['amount'])->isEqualTo(Num::of($order['amount']))
            || Ledger::normalize((string)$case->value('payeeAccount')) !== Ledger::normalize($data['payeeAccount']) || (\array_values($this->named($state, $case->record))[0] ?? '') !== $related) {
            throw self::usedStep();
        }

        return $case;
    }

    private static function usedStep(): ProtocolError
    {
        return new ProtocolError('conflict', 'Diese Schrittkennung gehört schon zu einer anderen Überweisung.', ['field' => 'step']);
    }

    /** Lässt sich an dieses Konto überweisen: im eigenen Staat oder bei einer Bank eines verbundenen Staates, der Überweisungen annimmt? @param array{id: string}|null $bank */
    public function reaches(State $state, ?array $bank, string $number): bool
    {
        if ($bank === null || $number === '') {
            return false;
        }
        $home = Entity::stateOf($bank['id']);

        return $home === $state->id || ($this->node->peers()->isConnected($state, $home) && ($this->node->discovery()->known($home)?->supports('payment.transfer', 1) ?? false));
    }

    /** Führt dieser Staat ein Kontobuch? Ein Partner sagt es im Profil. Fehlt die Angabe, gilt er als Staat ohne Konten. */
    public function keepsAccounts(State $state, string $stateId): bool
    {
        return $stateId === $state->id ? $this->bank->keepsBooks($state) : $this->node->discovery()->known($stateId)?->supports(Bank::ACCOUNTS, 1) ?? false;
    }

    private function ownAccount(State $state, string $number): Account
    {
        $account = $this->bank->ledger()->find($state, $number);
        if (isset($account->type->notes['from'])) {
            throw new UserError($account->type->notes['from'], 'from');
        }
        if ($account === null || $account->kind !== 'current') {
            throw new UserError('Bitte wähle ein eigenes Girokonto.', 'from');
        }

        return $account;
    }

    /** @param array<string, mixed> $order */
    private function abroadHolder(State $state, array $order): string
    {
        foreach ($this->node->cases()->each($state, ['type' => 'bank.account', 'status' => 'active', 'entities' => [$order['fromBank']], 'role' => 'bank']) as $case) {
            if ($case->party('customer')['state'] === $state->id && $case->value('accountKind', 'current') === 'current' && Ledger::normalize((string)$case->value('accountNumber', '')) === Ledger::normalize($order['from'])) {
                return $case->partyId('customer');
            }
        }
        throw new UserError('Dieses Auslandskonto ist nicht bekannt.', 'from');
    }

    /** @param array<string, mixed> $order */
    private function bookLocal(State $state, Actor $actor, Account $from, Account $to, array $order, string $key): void
    {
        $this->checkAmount($state, $order['asset'], $order['amount']);
        $this->bank->assertAllowed($state, [['id' => $from->holderId, 'state' => Entity::stateOf($from->holderId)], ['id' => $to->holderId, 'state' => Entity::stateOf($to->holderId)]]);
        if ($from->number === $to->number) {
            throw new UserError('Beide Konten sind gleich.', 'to');
        }
        $related = \array_values($this->named($state, $order))[0] ?? null;
        $money = Money::of($order['asset'], $order['amount']);
        $this->node->db->transaction(function () use ($state, $actor, $key, $order, $from, $to, $money, $related): void {
            $this->admit($state, $order, $to->holderId, $money, $key);
            $known = $this->bank->ledger()->transaction($state, $key);
            if ($known !== null) {
                $credited = \array_filter($known['entries'], static fn (array $e): bool => $e['account'] === $to->number && $e['asset'] === $order['asset'] && Num::of($e['amount'])->isEqualTo(Num::of($order['amount'])));
                if ($credited === [] || $known['case_id'] !== $related || !\in_array($from->number, \array_column($known['entries'], 'account'), true)) {
                    throw self::usedStep();
                }

                return;
            }
            $source = ($order['source'] ?? '') ?: $order['asset'];
            $lines = $source === $order['asset'] ? [] : $this->bank->currencies()->exchangeLines($state, $from, $source, $this->bank->currencies()->cost($state, $order['amount'], $source, $order['asset']), $order['asset'], $order['amount']);
            $lines[] = ['account' => $from->number, 'asset' => $order['asset'], 'amount' => Num::of($order['amount'])->negated()];
            $lines[] = ['account' => $to->number, 'asset' => $order['asset'], 'amount' => $order['amount']];
            $this->bank->ledger()->post($state, $key, $lines, ['kind' => 'transfer', 'text' => $order['purpose'], 'actor' => $actor->label, 'case' => $related]);
            foreach ($this->named($state, $order) as $field => $id) {
                $this->purposes($state)[$field]->booked($state, $id, ['payer' => $from->holderId, 'payee' => $to->holderId, 'amount' => $money, 'key' => $key]);
                break;
            }
        });
        $this->node->flush();
    }

    /**
     * Welche Vorgänge ein Auftrag bezahlt.
     *
     * @param array<string, mixed> $data Auftrag oder Akte
     * @return array<string, string> Feld → Kennung
     */
    private function named(State $state, array $data): array
    {
        $purposes = $this->purposes($state);

        return \array_filter(\array_replace(\array_intersect_key($purposes, $data), \array_intersect_key($data, $purposes)), static fn (mixed $id): bool => \is_string($id) && $id !== '');
    }

    /**
     * Ist dafür noch so viel zu zahlen? Läuft in der Transaktion, die das Geld vormerkt oder bucht.
     *
     * @param array<string, mixed> $data
     * @param array{amount: string, currency: string, issuer: string} $money
     */
    private function admit(State $state, array $data, string $payeeId, array $money, string $key): void
    {
        foreach ($this->named($state, $data) as $field => $id) {
            $this->purposes($state)[$field]->admit($state, $id, $payeeId, $money, $key);
        }
    }

    private function checkAmount(State $state, string $asset, string $amount): void
    {
        $decimals = $this->bank->currencies()->decimals($state, $asset);
        if (Num::scale($amount) > $decimals) {
            throw new UserError('Der Betrag hat zu viele Nachkommastellen. Erlaubt sind ' . $decimals . '.', 'amount');
        }
    }

    /** Wer steht jeweils auf der anderen Seite einer Buchung? @param list<array<string, mixed>> $rows Zeilen aus `Ledger::statement()` @return list<string> */
    public function counterparties(State $state, array $rows): array
    {
        $parties = [];
        foreach (\array_chunk(\array_values(\array_unique(\array_filter(\array_column($rows, 'case_id')))), 500) as $part) {
            foreach ($this->node->db->all(
                "SELECT p.case_id, p.role, p.entity_id, p.name FROM {case_party} p JOIN {case} c ON c.state_id = p.state_id AND c.id = p.case_id WHERE p.state_id = ? AND c.type = 'payment.transfer' AND p.role IN ('payer', 'payee') AND p.case_id IN ("
                . \implode(',', \array_fill(0, \count($part), '?')) . ')',
                [$state->id, ...$part]
            ) as $party) {
                $parties[$party['case_id']][$party['role']] = $party;
            }
        }
        $numbers = \array_values(\array_unique(\array_merge(\array_column($rows, 'account'), ...\array_column($rows, 'counterparts'))));
        $accounts = [];
        foreach (\array_chunk($numbers, 500) as $part) {
            foreach ($this->bank->ledger()->accounts($state, ['numbers' => $part]) as $account) {
                $accounts[$account->number] = $account;
            }
        }
        $names = $this->bank->names(\array_filter(\array_merge(...\array_map(static fn (Account $a): array => [$a->isCustomer() ? $a->holderId : '', $a->partnerId], \array_values($accounts)))));

        return \array_map(static function (array $row) use ($parties, $accounts, $names): string {
            $case = $parties[$row['case_id'] ?? ''] ?? null;
            if ($case !== null) {
                return (string)($case[($accounts[$row['account']]->holderId ?? '') === ($case['payer']['entity_id'] ?? null) ? 'payee' : 'payer']['name'] ?? '');
            }

            return \implode(', ', \array_unique(\array_map(
                static fn (Account $a): string => $a->isCustomer() ? ($a->type->holder ?: $names[$a->holderId]) : $a->kindTitle() . ($a->partnerId === '' ? '' : ' ' . $names[$a->partnerId]),
                \array_values(\array_intersect_key($accounts, \array_flip($row['counterparts'])))
            )));
        }, $rows);
    }

    // Vorgang payment.transfer

    /** Zahler und seine Bank gehören zu verschiedenen Staaten und die Bank führt auch das Protokoll nicht selbst. */
    private static function needsAuthorization(array $payer, array $payerBank, array $payeeBank): bool
    {
        return $payerBank['state'] !== $payer['state'] && $payerBank['state'] !== $payeeBank['state'];
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private function prepareTransfer(State $state, ?CaseFile $case, array $step): array
    {
        $data = $step['data'];
        if ($step['action'] === 'open' && isset($data['amount']['amount'], $data['amount']['currency'], $data['amount']['issuer'])) {
            $p = \array_map(static fn (array $members): array => $members[0], $step['parties']);
            $this->bank->assertAllowed($state, [$p['payer'], $p['payee'], $p['payerBank'], $p['payeeBank']]);
            $this->admit($state, $data, $p['payee']['id'], $data['amount'], $step['case']);
            if ($p['payerBank']['state'] === $state->id) {
                $data['payerAccount'] = $this->reserve($state, $step['case'], $p['payer']['id'], $p['payerBank']['id'], (string)($data['payerAccount'] ?? ''), $data['amount'], (string)($data['_source'] ?? ''), (string)($data['purpose'] ?? '')) ?? ($data['payerAccount'] ?? '');
            }
        } elseif ($step['action'] === 'authorize' && $case !== null) {
            $this->reserve($state, $case->id, $case->partyId('payer'), $case->partyId('payerBank'), (string)$case->value('payerAccount', ''), $case->value('amount'), '', (string)$case->value('purpose', ''));
        }

        return $data;
    }

    /**
     * Merkt den Betrag auf dem Konto des Zahlers vor, bei Bedarf in einer anderen Währung.
     *
     * @param array{amount: string, currency: string, issuer: string} $money
     * @return string|null Kontonummer oder null, wenn die Bank ohne Kontobuch arbeitet
     */
    private function reserve(State $state, string $caseId, string $payerId, string $bankId, string $number, array $money, string $source, string $text): ?string
    {
        $ledger = $this->bank->ledger();
        if ($this->bank->keeper()->mode($state) === Keeper::MANUAL) {
            return null;
        }
        if ($this->bank->banks()->find($state, $bankId) === null) {
            // Ohne Kontobuch wäre niemand belastet, und der Empfänger bekäme trotzdem Geld.
            throw new UserError($this->node->entities()->name($bankId) . ' führt hier keine Konten. Bitte wähle die Bank, bei der das Konto des Zahlers liegt.', 'payerBank');
        }
        if ($this->bank->keeper()->isApp($state)) {
            return null;
        }
        $account = $number !== '' ? $ledger->find($state, $number) : $ledger->primary($state, $payerId);
        if ($account === null) {
            throw new UserError('Das Konto des Zahlers ist bei dieser Bank nicht bekannt.', 'payerAccount', errorCode: 'unknown_recipient');
        }
        if ($account->holderId !== $payerId || $account->bankId !== $bankId) {
            throw new UserError('Das Konto gehört nicht zu diesem Zahler und dieser Bank.', 'payerAccount', errorCode: 'unknown_recipient');
        }
        if ($account->kind !== 'current') {
            throw new UserError('Überweisungen gehen nur von einem Girokonto aus.', 'payerAccount', errorCode: 'unknown_recipient');
        }
        $asset = Money::asset($money);
        $this->bank->currencies()->learn($state, $asset);
        if (!Num::of($money['amount'])->isPositive()) {
            throw new UserError('Der Betrag muss größer als null sein.', 'amount');
        }
        $this->checkAmount($state, $asset, $money['amount']);
        $this->bank->currencies()->hold($state, self::holdId($caseId), $account, $money, ['text' => $text, 'case' => $caseId], $source);

        return $account->formatted();
    }

    /**
     * Konto des Empfängers, wenn seine Bank ein Kontobuch führt. Statt der Nummer darf der Auftrag auch den Empfänger selbst nennen.
     * Dann gilt sein Konto bei dieser Bank.
     */
    private function payeeAccount(State $state, string $bankId, string $number, string $payeeId): ?Account
    {
        if ($number === $payeeId && Entity::stateOf($payeeId) === $state->id) {
            $payee = $this->node->entities()->findLocal($payeeId);
            if ($payee !== null && $payee->status === 'active') {
                $this->bank->banks()->welcome($state, $payee);
            }
            $accounts = $this->bank->ledger()->accounts($state, ['holders' => [$payeeId], 'bank' => $bankId, 'kinds' => ['current']]);
            \usort($accounts, static fn (Account $a, Account $b): int => ($a->status !== 'active') <=> ($b->status !== 'active'));

            return $accounts[0] ?? null;
        }
        $account = $this->bank->ledger()->find($state, $number);

        return $account !== null && $account->bankId === $bankId ? $account : null;
    }

    private function bankRuns(State $state, string $bankId): bool
    {
        return $this->bank->keepsBooks($state) && $this->bank->banks()->find($state, $bankId) !== null;
    }

    /**
     * Prüfung bei der Bank des Empfängers. Was hier vorgemerkt oder geprüft ist, bucht die Gutschrift ohne weitere Prüfung.
     *
     * @param array<string, mixed> $step
     */
    private function guardTransfer(State $state, ?CaseFile $case, array $step): void
    {
        if ($step['action'] === 'open') {
            $p = \array_map(static fn (array $members): array => $members[0], $step['parties']);
            $this->bank->assertAllowed($state, [$p['payer'], $p['payee'], $p['payerBank'], $p['payeeBank']], true);
            if (!Num::of($step['data']['amount']['amount'])->isPositive()) {
                throw new ProtocolError('invalid_data', 'Der Betrag muss größer als null sein.', ['field' => 'amount']);
            }
            $this->checkTransfer($state, $step['case'], $p, $step['data']);
        } elseif ($step['action'] === 'credit' && $case !== null) {
            $p = \array_map(static fn (array $members): array => $members[0], $case->parties);
            if ($case->status !== 'authorized' && self::needsAuthorization($p['payer'], $p['payerBank'], $p['payeeBank'])) {
                throw new ProtocolError('invalid_transition', 'Die Bank des Zahlers muss die Zahlung zuerst freigeben.');
            }
            $holds = $this->activeHolds($state, $case->id);
            if ($holds === []) {
                // Etwa beauftragt, als hier noch keine Konten geführt wurden.
                $this->checkTransfer($state, $case->id, $p, $case->record);

                return;
            }
            $target = $this->payeeAccount($state, $p['payeeBank']['id'], (string)$case->value('payeeAccount', ''), $p['payee']['id']);
            $accounts = \array_filter([$target?->number, ...\array_column($holds, 'account')]);
            $this->bank->ledger()->lock($state, $accounts);
            foreach ($accounts as $number) {
                $account = $this->bank->ledger()->get($state, $number);
                if ($account->status === 'closed' || ($account->status === 'frozen' && $number !== $target?->number)) {
                    throw new ProtocolError('rejected_by_policy', "Das Konto {$account->formatted()} ist " . ($account->status === 'closed' ? 'geschlossen.' : 'gesperrt.'));
                }
            }
            if ($target === null && $this->bankRuns($state, $p['payeeBank']['id'])) {
                throw new ProtocolError('unknown_recipient', "Bei {$p['payeeBank']['name']} gibt es kein Konto {$case->value('payeeAccount')}.", ['field' => 'payeeAccount']);
            }
        }
    }

    /**
     * Prüft beide Konten einer Zahlung und merkt den Betrag vor: beim Zahler, wenn seine Bank hier ist, sonst auf dem
     * Verrechnungskonto mit ihr. Lehnt danach etwas ab, verfällt die Vormerkung mit der Transaktion.
     *
     * @param array<string, array<string, string>> $p Rolle → Beteiligter
     * @param array<string, mixed> $data Angaben des Auftrags
     */
    private function checkTransfer(State $state, string $caseId, array $p, array $data): void
    {
        $money = $data['amount'];
        $asset = Money::asset($money);
        if ($p['payerBank']['state'] === $state->id && $this->activeHolds($state, $caseId) === []) {
            try {
                $this->reserve($state, $caseId, $p['payer']['id'], $p['payerBank']['id'], (string)($data['payerAccount'] ?? ''), $money, '', (string)$data['purpose']);
            } catch (UserError $e) {
                throw new ProtocolError($e->errorCode ?? 'invalid_data', $e->getMessage(), ['field' => 'payerAccount']);
            }
        }
        if (!$this->bankRuns($state, $p['payeeBank']['id'])) {
            return;
        }
        $account = $this->payeeAccount($state, $p['payeeBank']['id'], (string)$data['payeeAccount'], $p['payee']['id']);
        if ($account === null || $account->kind !== 'current' || $account->status === 'closed') {
            $missing = $data['payeeAccount'] === $p['payee']['id'] ? "{$p['payee']['name']} hat bei {$p['payeeBank']['name']} noch kein Konto." : "Bei {$p['payeeBank']['name']} gibt es kein Konto {$data['payeeAccount']}.";
            throw new ProtocolError('unknown_recipient', $missing, ['field' => 'payeeAccount']);
        }
        if ($account->holderId !== $p['payee']['id']) {
            throw new ProtocolError('unknown_recipient', "Das Konto {$account->formatted()} gehört nicht zu {$p['payee']['name']}.", ['field' => 'payee']);
        }
        if (!$this->bank->currencies()->isAccepted($state, $asset)) {
            throw new ProtocolError('rejected_by_policy', "{$p['payeeBank']['name']} nimmt {$money['currency']} nicht an.", ['field' => 'amount']);
        }
        $decimals = $this->bank->currencies()->decimals($state, $asset);
        if (Num::scale($money['amount']) > $decimals) {
            throw new ProtocolError('invalid_data', "{$money['currency']} hat nur {$decimals} Nachkommastellen.", ['field' => 'amount']);
        }
        if ($p['payerBank']['state'] !== $state->id) {
            $this->bank->banks()->assertPartnerLimit($state, $p['payeeBank']['id'], $p['payerBank']['id'], $asset, $money['amount']);
            $clearing = $this->bank->banks()->clearing($state, $p['payeeBank']['id'], $p['payerBank']['id']);
            $this->bank->ledger()->hold($state, self::holdId($caseId) . ':in', $clearing->number, $asset, $money['amount'], ['text' => (string)$data['purpose'], 'case' => $caseId]);
        }
    }

    /** Vormerkungen zu einer Überweisung, beim Zahler und auf dem Verrechnungskonto. @return list<array<string, mixed>> */
    private function activeHolds(State $state, string $caseId): array
    {
        return \array_values(\array_filter([$this->bank->ledger()->findHold($state, self::holdId($caseId)), $this->bank->ledger()->findHold($state, self::holdId($caseId) . ':in')], static fn (?array $h): bool => $h !== null && $h['status'] === 'active'));
    }

    /** @param array<string, mixed> $entry */
    private function effectTransfer(State $state, CaseFile $case, array $entry): void
    {
        switch ($entry['action']) {
            case 'open':
            case 'authorize':
                $this->proceed($state, $case);
                break;
            case 'credit':
                $this->settleTransfer($state, $case);
                break;
            default:
                foreach ($this->activeHolds($state, $case->id) as $hold) {
                    $this->bank->ledger()->release($state, $hold['id']);
                }
        }
    }

    /** Was als Nächstes von selbst geschieht: Die Bank des Zahlers gibt frei, dann schreibt die Bank des Empfängers gut. */
    private function proceed(State $state, CaseFile $case, bool $late = false): void
    {
        $payerBank = $case->party('payerBank');
        $payeeBank = $case->party('payeeBank');
        $waits = $case->status === 'submitted' && self::needsAuthorization($case->party('payer'), $payerBank, $payeeBank);
        $late = $late ? ['late' => true] : [];
        if ($waits && $payerBank['state'] === $state->id && $this->bankRuns($state, $payerBank['id'])) {
            $this->bank->soon($state, 'payment-authorize', ['case' => $case->id] + $late);
        } elseif (!$waits && $payeeBank['state'] === $state->id && $this->bankRuns($state, $payeeBank['id'])) {
            $this->bank->soon($state, 'payment-credit', ['case' => $case->id] + $late);
        }
    }

    /**
     * Nimmt Überweisungen wieder auf, die liegen blieben, solange dieser Staat keine Konten führte. Passt eine nicht zu den
     * Konten hier, bleibt sie für eine Person liegen.
     */
    public function resume(State $state): void
    {
        foreach ($this->node->cases()->each($state, ['type' => 'payment.transfer', 'open' => true, 'frozen' => false]) as $case) {
            $this->proceed($state, $case, true);
        }
        $this->node->flush();
    }

    /** Hat der eigene Staat diese Belastung beauftragt oder freigegeben? Als Protokollführer hat er sie vor der Gutschrift geprüft. */
    private function approved(State $state, CaseFile $case): bool
    {
        if ($case->isHost || $case->party('payer')['state'] === $state->id) {
            return true;
        }

        return $this->node->cases()->eachEntry($state, $case->id, ['authorize'])->valid();
    }

    /** Bucht eine gutgeschriebene Zahlung. Jeder Staat bucht nur die Seite seiner eigenen Banken. */
    private function settleTransfer(State $state, CaseFile $case): void
    {
        $payerBank = $case->party('payerBank');
        if ($payerBank['state'] === $state->id && !$this->approved($state, $case)) {
            throw new ProtocolError('invalid_transition', "{$payerBank['name']} hat diese Zahlung nicht freigegeben. Sie darf kein Konto belasten.");
        }
        $this->bookTransfer($state, $case);
        foreach ($this->named($state, $case->record) as $field => $id) {
            $this->purposes($state)[$field]->credited($state, $id, $case);
        }
    }

    private function bookTransfer(State $state, CaseFile $case): void
    {
        $holds = $this->activeHolds($state, $case->id);
        if ($holds === [] && !$this->bank->keepsBooks($state)) {
            // Ohne Kontobuch handeln Menschen. Ruhende Konten bleiben, wie sie sind.
            return;
        }
        $ledger = $this->bank->ledger();
        $money = $case->value('amount');
        $asset = Money::asset($money);
        $this->bank->currencies()->learn($state, $asset);
        $payerBank = $case->party('payerBank');
        $payeeBank = $case->party('payeeBank');
        $target = $payeeBank['state'] === $state->id ? $this->payeeAccount($state, $payeeBank['id'], (string)$case->value('payeeAccount', ''), $case->partyId('payee')) : null;
        $source = null;
        $lines = [];
        if ($payerBank['state'] === $state->id) {
            $hold = \array_values(\array_filter($holds, static fn (array $h): bool => $h['id'] === self::holdId($case->id)))[0] ?? null;
            $source = $hold !== null ? $ledger->get($state, $hold['account']) : $ledger->find($state, (string)$case->value('payerAccount', ''));
            if ($source === null || $source->holderId !== $case->partyId('payer') || $source->bankId !== $payerBank['id'] || $source->kind !== 'current') {
                return;
            }
            // Nach einer Rücksicherung fehlt die Vormerkung. Dann gilt der Umtausch, den sie heute vorsähe.
            $lines = $hold !== null ? $this->bank->currencies()->heldExchange($state, $hold) : $this->bank->currencies()->neededExchange($state, $source, $money);
        } elseif ($target === null) {
            return;
        }
        $debit = $source->number ?? $this->bank->banks()->clearing($state, $payeeBank['id'], $payerBank['id'])->number;
        $credit = $target->number ?? $this->bank->banks()->clearing($state, $payerBank['id'], $payeeBank['id'])->number;
        $lines[] = ['account' => $debit, 'asset' => $asset, 'amount' => Num::of($money['amount'])->negated()];
        $lines[] = ['account' => $credit, 'asset' => $asset, 'amount' => $money['amount']];
        // Vorgemerkt oder geprüft ist die Zahlung schon. Jetzt steht sie fest und wird in jedem Fall gebucht.
        $ledger->post($state, self::holdId($case->id), $lines, ['kind' => 'payment', 'text' => (string)$case->value('purpose', ''), 'case' => $case->id, 'holds' => \array_column($holds, 'id'), 'force' => true]);
    }

    /** @param array<string, mixed> $p */
    private function creditSoon(State $state, array $p): void
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case === null || !$case->isHost || !\in_array($case->status, ['submitted', 'authorized'], true) || !$this->bankRuns($state, $case->partyId('payeeBank'))) {
            return;
        }
        try {
            $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('payeeBank'), 'credit', [], Bank::stepId('credit:' . $case->id));
        } catch (UserError $e) {
            if ($p['late'] ?? false) {
                return;
            }
            // Etwa weil das Konto inzwischen geschlossen ist. Der Zahler bekommt sein Geld zurück.
            $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('payeeBank'), 'reject', ['reason' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $p */
    private function authorizeSoon(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case === null || $case->status !== 'submitted' || $case->frozen !== null) {
            return true;
        }
        if ($case->pending !== null) {
            return false;
        }
        try {
            $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('payerBank'), 'authorize');
        } catch (UserError | ProtocolError $e) {
            if (!($p['late'] ?? false)) {
                $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('payerBank'), 'decline', ['reason' => $e->getMessage()]);
            }
        }

        return true;
    }

    // Verrechnung zwischen Banken

    /**
     * Offene Beträge je Partnerbank und Währung. `owed` positiv: wir schulden, negativ: wir haben zu bekommen.
     *
     * @return list<array{account: Account, partner: string, asset: string, owed: string, held: string, limit: string|null}>
     */
    public function positions(State $state, string $bankId): array
    {
        $positions = [];
        foreach ($this->bank->ledger()->accounts($state, ['bank' => $bankId, 'kinds' => ['clearing']]) as $account) {
            foreach ($this->bank->ledger()->balances($state, $account->number) as $asset => $balance) {
                if (!Num::of($balance['amount'])->isZero() || !Num::of($balance['held'])->isZero()) {
                    $positions[] = ['account' => $account, 'partner' => $account->partnerId, 'asset' => $asset, 'owed' => $balance['amount'], 'held' => $balance['held'], 'limit' => $account->creditLimit];
                }
            }
        }

        return $positions;
    }

    /** Schulden gegenüber einer Partnerbank in einer Währung, ohne schon vorgeschlagene Ausgleiche. */
    private function debt(State $state, string $bankId, string $partnerId, string $asset): BigDecimal
    {
        $balance = $this->bank->ledger()->balance($state, $this->bank->banks()->clearing($state, $bankId, $partnerId)->number, $asset);

        return Num::of($balance['amount'])->minus(Num::of($balance['held']));
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private function prepareSettlement(State $state, ?CaseFile $case, array $step): array
    {
        $data = $step['data'];
        $bank = $step['parties']['debtorBank'][0]['id'] ?? '';
        if ($step['action'] !== 'open' || !\is_array($data['amount'] ?? null) || !$this->bankRuns($state, $bank)) {
            return $data;
        }
        $partner = $step['parties']['creditorBank'][0];
        $asset = Money::asset($data['amount']);
        $this->checkSettlement($data);
        $this->checkAmount($state, $asset, $data['amount']['amount']);
        if ($this->debt($state, $bank, $partner['id'], $asset)->isLessThan(Num::of($data['amount']['amount']))) {
            throw new UserError("So viel schuldet diese Bank {$partner['name']} nicht.", 'amount');
        }
        if ($data['method'] === 'reserve' && $data['amount']['issuer'] !== $state->id) {
            $reserve = $this->bank->ledger()->balance($state, $this->bank->ledger()->internal($state, $bank, 'reserve')->number, $asset);
            if (Num::of($reserve['amount'])->plus(Num::of($data['amount']['amount']))->isPositive()) {
                throw new UserError("Die Bank hat nicht genug {$data['amount']['currency']} in Reserve. Zahle in einer anderen Währung.", 'method');
            }
        }
        // Die Vormerkung verhindert, dass derselbe Betrag zweimal ausgeglichen wird.
        $clearing = $this->bank->banks()->clearing($state, $bank, $partner['id']);
        $this->bank->ledger()->hold($state, 'settlement:' . $step['case'], $clearing->number, $asset, $data['amount']['amount'], ['text' => 'Ausgleich', 'case' => $step['case']]);

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function checkSettlement(array $data): void
    {
        if (!Num::of($data['amount']['amount'])->isPositive()) {
            throw new ProtocolError('invalid_data', 'Der Betrag muss größer als null sein.', ['field' => 'amount']);
        }
        if (($data['method'] ?? '') === 'exchange') {
            if (!\is_array($data['counterAmount'] ?? null) || !Num::of($data['counterAmount']['amount'])->isPositive() || Money::asset($data['counterAmount']) === Money::asset($data['amount'])) {
                throw new ProtocolError('invalid_data', 'Bitte nenne den Gegenwert in einer anderen Währung.', ['field' => 'counterAmount']);
            }
        }
    }

    /** @param array<string, mixed> $step */
    private function guardSettlement(State $state, ?CaseFile $case, array $step): void
    {
        $data = $step['action'] === 'open' ? $step['data'] : ($case->record ?? []);
        $bank = $step['action'] === 'open' ? $step['parties']['creditorBank'][0]['id'] : (string)$case?->partyId('creditorBank');
        $partner = $step['action'] === 'open' ? $step['parties']['debtorBank'][0]['id'] : (string)$case?->partyId('debtorBank');
        if (!\in_array($step['action'], ['open', 'confirm'], true)) {
            return;
        }
        $this->checkSettlement($data);
        if ($this->bankRuns($state, $bank)) {
            $claim = $this->claim($state, $bank, $partner, Money::asset($data['amount']));
            if ($claim->isLessThan(Num::of($data['amount']['amount']))) {
                throw new ProtocolError('conflict', 'Unsere Forderung beträgt nur ' . Num::plain(Num::max($claim, Num::of('0'))) . " {$data['amount']['currency']}.", ['field' => 'amount']);
            }
            if ($step['action'] === 'confirm') {
                $this->assertCovered($state, $bank, $partner, $data);
            }
        }
    }

    /**
     * Für eigenes Geld, das ein Partner schuldet, muss eine Geschäftsbank einen Gegenwert bekommen oder selbst einstehen.
     * Sonst brächte jeder Ausgleich neues Geld in Umlauf, ohne dass die Zentralbank es geschaffen hat.
     *
     * @param array<string, mixed> $data
     */
    private function assertCovered(State $state, string $bankId, string $partnerId, array $data): void
    {
        $money = $data['amount'];
        if ($money['issuer'] !== $state->id || !$this->bank->keepsBooks($state) || $this->bank->banks()->central($state)?->id === $bankId) {
            return;
        }
        if ($data['method'] === 'reserve' && !$this->canHand($state, Entity::stateOf($partnerId), $money)) {
            throw new ProtocolError('rejected_by_policy', "Dieser Staat hat von hier nie so viel {$money['currency']} bekommen, wie er übergeben will. Vereinbart eine Zahlung in einer anderen Währung.");
        }
        if ($data['method'] === 'exchange') {
            $value = $this->bank->currencies()->convert($state, $data['counterAmount']['amount'], Money::asset($data['counterAmount']), Money::asset($money));
            if ($value === null) {
                throw new ProtocolError('rejected_by_policy', "Für {$data['counterAmount']['currency']} gibt es hier keinen Kurs. Die Zentralbank kann einen festlegen.");
            }
            if (Num::of($value)->multipliedBy(100)->isLessThan(Num::of($money['amount'])->multipliedBy(100 - Currencies::JUMP))) {
                throw new ProtocolError('rejected_by_policy', 'Der Gegenwert ist nach dem geltenden Kurs zu niedrig.');
            }
        }
        if ($data['method'] === 'waiver') {
            $till = $this->bank->ledger()->primary($state, $bankId);
            if ($till === null || !$this->bank->ledger()->covers($state, $till->number, Money::asset($money), $money['amount'])) {
                throw new ProtocolError('insufficient_funds', 'Einen Erlass trägt die Bank selbst. So viel Geld ist nicht auf ihrem Geschäftskonto.');
            }
        }
    }

    /** Forderung an eine Partnerbank in einer Währung. */
    private function claim(State $state, string $bankId, string $partnerId, string $asset): BigDecimal
    {
        return Num::of($this->bank->ledger()->balance($state, $this->bank->banks()->clearing($state, $bankId, $partnerId)->number, $asset)['amount'])->negated();
    }

    /**
     * Darf die Software einen Ausgleich ohne Rückfrage bestätigen? Nur wenn der Partnerstaat das übergebene Geld wirklich
     * haben kann: weil er es selbst herausgibt oder weil er es in früheren Ausgleichen von hier bekommen hat.
     */
    private function settlesItself(State $state, CaseFile $case): bool
    {
        $bank = $this->bank->banks()->find($state, $case->partyId('creditorBank'));
        $money = $case->value('amount');
        $partner = $case->party('debtorBank')['state'];
        if ($bank === null || !$bank['config']['autoSettle'] || $case->value('method') !== 'reserve') {
            return false;
        }

        return $money['issuer'] === $partner || $this->canHand($state, $partner, $money);
    }

    /** Hat ein Partnerstaat in früheren Ausgleichen so viel von diesem Geld bekommen, dass er es übergeben kann? @param array{amount: string, currency: string, issuer: string} $money */
    private function canHand(State $state, string $partner, array $money): bool
    {
        $handed = Num::of('0');
        $rows = $this->node->db->all(
            "SELECT DISTINCT c.id FROM {case} c JOIN {case_party} p ON p.state_id = c.state_id AND p.case_id = c.id WHERE c.state_id = ? AND c.type = 'payment.settlement' AND c.status = 'settled' AND p.party_state = ?",
            [$state->id, $partner]
        );
        foreach ($rows as $row) {
            $settled = $this->node->cases()->get($state, $row['id']);
            // In einer anderen Währung fließt der Gegenwert, erlassen wird nur die Schuld.
            $given = ['reserve' => $settled->value('amount'), 'exchange' => $settled->value('counterAmount')][$settled->value('method')] ?? null;
            if ($given !== null && Money::asset($given) === Money::asset($money)) {
                $handed = $settled->party('debtorBank')['state'] === $state->id ? $handed->plus(Num::of($given['amount'])) : $handed->minus(Num::of($given['amount']));
            }
        }

        return $handed->isGreaterThanOrEqualTo(Num::of($money['amount']));
    }

    /** @param array<string, mixed> $entry */
    private function effectSettlement(State $state, CaseFile $case, array $entry): void
    {
        if ($this->bank->keeper()->isApp($state)) {
            return;
        }
        $hold = 'settlement:' . $case->id;
        $creditor = $case->party('creditorBank');
        if ($entry['action'] === 'open') {
            if ($creditor['state'] === $state->id && $this->bankRuns($state, $creditor['id']) && $this->settlesItself($state, $case)) {
                $this->bank->soon($state, 'settlement-confirm', ['case' => $case->id]);
            }

            return;
        }
        if ($entry['action'] !== 'confirm') {
            $this->bank->ledger()->release($state, $hold);

            return;
        }
        foreach (['debtorBank' => 1, 'creditorBank' => -1] as $role => $sign) {
            $party = $case->party($role);
            if ($party['state'] !== $state->id || $this->bank->banks()->find($state, $party['id']) === null) {
                continue;
            }
            $partner = $case->partyId($role === 'debtorBank' ? 'creditorBank' : 'debtorBank');
            if ($role === 'creditorBank' && !$this->bank->keepsBooks($state) && $this->claim($state, $party['id'], $partner, Money::asset($case->value('amount')))->isLessThan(Num::of($case->value('amount')['amount']))) {
                // Ohne Kontobuch bestätigt eine Person, was hier nie gebucht war.
                continue;
            }
            $clearing = $this->bank->banks()->clearing($state, $party['id'], $partner)->number;
            $contra = fn (string $kind): string => $this->bank->ledger()->internal($state, $party['id'], $kind)->number;
            $amount = Num::of($case->value('amount')['amount'])->multipliedBy($sign);
            $asset = Money::asset($case->value('amount'));
            $this->bank->currencies()->learn($state, $asset);
            $kind = ['reserve' => 'reserve', 'exchange' => 'exchange', 'waiver' => 'result'][$case->value('method')];
            // Erlässt eine Geschäftsbank eigenes Geld, zahlt sie es selbst. Es verschwindet dann wieder aus dem Umlauf.
            $till = $kind === 'result' && $role === 'creditorBank' && Money::parts($asset)[1] === $state->id && $this->bank->banks()->central($state)?->id !== $party['id'] ? $this->bank->ledger()->primary($state, $party['id']) : null;
            $lines = [['account' => $clearing, 'asset' => $asset, 'amount' => $amount->negated()], ['account' => $till->number ?? $contra($kind), 'asset' => $asset, 'amount' => $amount]];
            if ($kind === 'exchange') {
                $counter = $case->value('counterAmount');
                $counterAsset = Money::asset($counter);
                $this->bank->currencies()->learn($state, $counterAsset);
                $value = Num::of($counter['amount'])->multipliedBy($sign);
                $lines[] = ['account' => $contra('exchange'), 'asset' => $counterAsset, 'amount' => $value->negated()];
                $lines[] = ['account' => $contra('reserve'), 'asset' => $counterAsset, 'amount' => $value];
            }
            $this->bank->ledger()->post($state, "{$hold}:{$role}", $lines, ['kind' => 'settlement', 'text' => 'Ausgleich: ' . $case->party($role === 'debtorBank' ? 'creditorBank' : 'debtorBank')['name'], 'case' => $case->id, 'holds' => $role === 'debtorBank' ? [$hold] : [], 'force' => true]);
        }
    }

    /** @param array<string, mixed> $p */
    private function settleSoon(State $state, array $p): void
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case !== null && $case->status === 'proposed' && $this->settlesItself($state, $case)) {
            $this->node->cases()->act($state, $case->id, Actor::system('Bankenausgleich'), $case->partyId('creditorBank'), 'confirm', [], Bank::stepId('settle:' . $case->id));
        }
    }
}
