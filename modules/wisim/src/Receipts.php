<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/** Welche Zahlung zu welcher Rechnung oder welchem Kredit gehört und welcher Meldung zu trauen ist. */
final class Receipts
{
    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    // Eine Überweisung zählt für höchstens eine Rechnung oder einen Kredit

    public function isUsed(State $state, string $paymentId): bool
    {
        return $this->node->db->value('SELECT 1 FROM {wisim_payment_use} WHERE state_id = ? AND payment_id = ?', [$state->id, $paymentId]) !== null;
    }

    /** @param list<string> $confirmed Überweisungen, die im selben Vorgang schon verbucht sind */
    public function assertUnused(State $state, string $paymentId, array $confirmed): void
    {
        $this->node->db->lock("wisim:use:{$state->id}:{$paymentId}");
        if (\in_array($paymentId, $confirmed, true) || $this->isUsed($state, $paymentId)) {
            throw new ProtocolError('conflict', 'Diese Überweisung ist schon verbucht.', ['field' => 'payment']);
        }
    }

    /**
     * Überweisungen, die in einer Akte schon zählen. Nennt eine Bestätigung keine, meint sie die zuvor gemeldete.
     *
     * @param list<string> $confirms Aktionen, die eine Zahlung bestätigen
     * @return array{0: array<int, string>, 1: string|null} je Eintrag die gezählte Überweisung, dazu die gemeldete, über die noch niemand entschieden hat
     */
    public function counted(State $state, CaseFile $case, array $confirms): array
    {
        $counted = [];
        $reported = null;
        foreach ($this->node->cases()->eachEntry($state, $case->id) as $entry) {
            $named = $entry['data']['payment'] ?? null;
            if (\in_array($entry['action'], $confirms, true) && ($named ?? $reported) !== null) {
                $counted[(int)$entry['seq']] = (string)($named ?? $reported);
            }
            if ($entry['action'] === 'reportPayment') {
                $reported = $named === null ? null : (string)$named;
            } elseif (\in_array($entry['action'], ['rejectPayment', 'rejectReport', ...$confirms], true)) {
                $reported = null;
            }
        }

        return [$counted, $reported];
    }

    public function markUsed(State $state, string $paymentId, string $caseId): void
    {
        $this->node->db->insertIfMissing('wisim_payment_use', ['state_id' => $state->id, 'payment_id' => $paymentId, 'case_id' => $caseId, 'at' => $this->node->clock->now()]);
    }

    /**
     * Zahlungen zu einer Rechnung oder einem Kredit, die in der Akte noch nicht bestätigt sind: laufende und gutgeschriebene
     * Überweisungen, dazu Buchungen im eigenen Kontobuch.
     *
     * @param list<string> $confirms Aktionen, die eine Zahlung bestätigen
     * @return list<array{id: string, amount: array{amount: string, currency: string, issuer: string}, transfer: CaseFile|null, refused: bool}>
     *         id: Vorgang oder Buchungsschlüssel, refused: Der Empfänger hat die gemeldete Zahlung nicht gefunden
     */
    public function unconfirmed(State $state, CaseFile $case, string $payeeId, string $asset, array $confirms): array
    {
        $payments = [];
        // Kennungen, unter denen die Akte eine Zahlung nennt: die Überweisung selbst oder der Schritt, den die Software dafür ausführt.
        $marks = static fn (string $id): array => [$id, ...\array_map(static fn (string $seed): string => WiSim::stepId($seed . $id), ['arrived:', 'reported:', 'loan-received:', 'loan-reported:', 'loan-paid-out:'])];
        foreach ($this->node->cases()->each($state, ['type' => 'payment.transfer', 'related' => $case->id, 'entities' => [$payeeId], 'role' => 'payee']) as $transfer) {
            if (!$transfer->final || $transfer->status === 'completed') {
                $payments[] = ['id' => $transfer->id, 'amount' => $transfer->value('amount'), 'transfer' => $transfer, 'refused' => false, 'marks' => $marks($transfer->id)];
            }
        }
        // Zuerst zählen die neuesten.
        $payments = \array_reverse($payments);
        foreach ($this->wisim->bank()->ledger()->keysOf($state, $case->id, 'transfer:') as $key) {
            foreach ($this->wisim->bank()->ledger()->transaction($state, $key)['entries'] ?? [] as $line) {
                if ($line['asset'] === $asset && Num::of($line['amount'])->isPositive() && $this->wisim->bank()->ledger()->get($state, $line['account'])->holderId === $payeeId) {
                    $payments[] = ['id' => $key, 'amount' => Money::of($asset, $line['amount']), 'transfer' => null, 'refused' => false, 'marks' => $marks($key)];
                }
            }
        }
        if ($payments === []) {
            return [];
        }
        $take = static function (callable $matches) use (&$payments): bool {
            foreach ($payments as $i => $payment) {
                if ($matches($payment)) {
                    unset($payments[$i]);

                    return true;
                }
            }

            return false;
        };
        $report = [];
        foreach ($this->node->cases()->eachEntry($state, $case->id) as $entry) {
            $named = $entry['data']['payment'] ?? $entry['data']['payoutPayment'] ?? null;
            $ids = \array_filter([$entry['step_id'], $named]);
            if ($entry['action'] === 'reportPayment') {
                $report = $ids;
            } elseif (\in_array($entry['action'], $confirms, true)) {
                $ids = [...$ids, ...$report];
                $amount = $entry['data']['receivedAmount'] ?? $entry['data']['received'] ?? null;
                $found = $take(static fn (array $p): bool => \array_intersect($p['marks'], $ids) !== []);
                if (!$found && $named === null && $amount !== null) {
                    // Eine Bestätigung ohne Kennung meint die Zahlung mit demselben Betrag.
                    $take(static fn (array $p): bool => ($p['transfer'] === null || $p['transfer']->final) && Num::of($p['amount']['amount'])->isEqualTo(Num::of($amount['amount'])));
                }
                $report = [];
            } elseif (\in_array($entry['action'], ['rejectPayment', 'rejectReport'], true)) {
                foreach ($payments as $i => $payment) {
                    $payments[$i]['refused'] = $payment['refused'] || \array_intersect($payment['marks'], $report) !== [];
                }
                $report = [];
            }
        }

        return \array_values(\array_map(static fn (array $p): array => ['id' => $p['id'], 'amount' => $p['amount'], 'transfer' => $p['transfer'], 'refused' => $p['refused']], $payments));
    }

    /**
     * Könnte der Zahler an dieses Konto im eigenen Staat überweisen? Dann ist eine bloße Meldung kein Geld: Sie bucht nichts,
     * und die Automatik glaubt ihr nicht.
     *
     * @param array{id: string}|null $bank Bank des Empfängers
     */
    public function expectsTransfer(State $state, string $payerStateId, ?array $bank, string $number): bool
    {
        return $bank !== null && $number !== '' && Entity::stateOf($bank['id']) === $state->id && $this->wisim->bank()->keepsBooks($state) && $this->wisim->bank()->payments()->keepsAccounts($state, $payerStateId)
            && ($payerStateId === $state->id || isset($this->node->definitions()->active($state)['payment.transfer']));
    }

    /**
     * Kommt eine gemeldete Zahlung aus einem anderen Staat über die Verrechnung? Führt er selbst Konten, hat er bei
     * „Überweisung“ schon ein Konto belastet, bei jedem anderen Weg nicht.
     *
     * @param array{id: string}|null $bank Bank des Empfängers
     */
    public function comesByClearing(State $state, string $payerStateId, string $method, ?array $bank, string $number): bool
    {
        return $payerStateId !== $state->id && \in_array($method, ['transfer', 'other'], true) && $this->wisim->bank()->keepsBooks($state) && ($bank === null || Entity::stateOf($bank['id']) === $state->id)
            && !($this->wisim->bank()->payments()->keepsAccounts($state, $payerStateId) && ($method === 'other' || $this->expectsTransfer($state, $payerStateId, $bank, $number)));
    }

    /**
     * Weist eine Meldung „Überweisung“ zurück, die kein eigenes Konto belastet und keine Überweisung nennt. Ein Partner
     * ohne Überweisungen schriebe das Geld sonst gut, ohne dass es hier jemand gezahlt hat.
     *
     * @param array{id: string}|null $bank Bank des Empfängers
     */
    public function assertBooked(State $state, string $payeeStateId, string $method, ?array $bank): void
    {
        if ($method === 'transfer' && $payeeStateId !== $state->id && $this->wisim->bank()->keepsBooks($state) && ($bank === null || Entity::stateOf($bank['id']) !== $state->id)) {
            throw new UserError('Für eine Überweisung wähle eines deiner Konten. Hast du anders gezahlt, wähle einen anderen Zahlungsweg.', 'method');
        }
    }

    /**
     * Gibt den Teil einer gemeldeten Zahlung zurück, den der Empfänger nicht bekommen hat. Wurde dafür umgetauscht, geht
     * derselbe Teil des Umtauschs zurück.
     *
     * @param string $key Buchung der Meldung
     * @param string $refund Schlüssel der Rückbuchung
     */
    public function refundReport(State $state, CaseFile $case, string $key, string $received, string $refund, string $route): void
    {
        $ledger = $this->wisim->bank()->ledger();
        $paid = $ledger->transaction($state, $key);
        if ($paid === null || $ledger->transaction($state, \substr('reverse:' . $key, 0, 100)) !== null) {
            return;
        }
        $asset = $clearing = $reported = null;
        foreach ($paid['entries'] as $entry) {
            if ($ledger->get($state, $entry['account'])->kind === 'clearing') {
                [$asset, $clearing, $reported] = [$entry['asset'], $entry['account'], Num::of($entry['amount'])];
            }
        }
        $rest = $reported?->minus(Num::of($received));
        if ($rest === null || !$rest->isPositive()) {
            return;
        }
        $lines = [['account' => $clearing, 'asset' => $asset, 'amount' => $rest->negated()]];
        $back = [$asset, $rest];
        $customer = $exchange = null;
        foreach ($paid['entries'] as $entry) {
            $account = $ledger->get($state, $entry['account']);
            if ($account->isCustomer()) {
                $customer = $account;
                if ($entry['asset'] !== $asset) {
                    // Abgerundet, damit niemand am Hin und Her verdient.
                    $back = [$entry['asset'], Num::floor(Num::div(Num::of($entry['amount'])->negated()->multipliedBy($rest), $reported, 14), $this->wisim->bank()->currencies()->decimals($state, $entry['asset']))];
                }
            } elseif ($account->kind === 'exchange') {
                $exchange = $account->number;
            }
        }
        if ($back[0] !== $asset) {
            $lines[] = ['account' => $exchange, 'asset' => $asset, 'amount' => $rest];
            $lines[] = ['account' => $exchange, 'asset' => $back[0], 'amount' => $back[1]->negated()];
        }
        $lines[] = ['account' => $customer->number, 'asset' => $back[0], 'amount' => $back[1]];
        if ($ledger->post($state, $refund, $lines, ['kind' => 'reversal', 'text' => 'Nur ein Teil der Zahlung kam an', 'case' => $case->id, 'force' => true])['new']) {
            $money = static fn (string $asset, BigDecimal $amount): string => \str_replace('.', ',', Num::plain($amount)) . ' ' . Money::parts($asset)[0];
            $this->wisim->tell($customer->holderId, 'bank.view', 'Ein Teil deiner Zahlung kam zurück', "{$case->title}: Gemeldet waren {$money($asset, $reported)}, bestätigt sind {$money($asset, Num::of($received))}. {$money($back[0], $back[1])} liegen wieder auf dem Konto {$customer->formatted()}.", $route);
        }
    }
}
