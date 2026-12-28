<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Zahlungseingänge aus anderen Staaten, die eine Person der Bank freigeben muss.
 *
 * Meldet ein Partnerstaat eine Zahlung über die Verrechnung, bucht die Bank sie nur innerhalb ihres Limits von selbst.
 * Alles andere wartet hier. So geht kein Eingang verloren, und kein Partner schöpft unbegrenzt Geld.
 */
final class Arrivals
{
    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    /**
     * Schreibt einen Eingang gut oder legt ihn der Bank vor. Derselbe Buchungsschlüssel zählt nur einmal.
     *
     * @param array{amount: string, currency: string, issuer: string} $money
     * @param array{kind?: string, text?: string, actor?: string, case?: string} $info
     * @return bool ob sofort gebucht wurde
     */
    public function receive(State $state, Account $account, string $partnerId, array $money, string $key, array $info): bool
    {
        return $this->node->db->transaction(function () use ($state, $account, $partnerId, $money, $key, $info): bool {
            $asset = Money::asset($money);
            $this->wisim->currencies()->learn($state, $asset);
            $this->node->db->lock("bank:partner:{$state->id}:" . Entity::stateOf($partnerId));
            if ($this->wisim->ledger()->transaction($state, $key) !== null || $this->find($state, $key) !== null) {
                return false;
            }
            $reason = $account->status === 'closed' ? "Das Konto {$account->formatted()} ist geschlossen." : '';
            try {
                $this->wisim->banks()->assertPartnerLimit($state, $account->bankId, $partnerId, $asset, $money['amount']);
            } catch (ProtocolError $e) {
                $reason = $reason ?: $e->getMessage();
            }
            if ($reason === '') {
                $this->book($state, $account->number, $partnerId, $money, $key, $info);

                return true;
            }
            $this->node->db->insert('wisim_arrival', [
                'state_id' => $state->id, 'posting_key' => $key, 'bank_id' => $account->bankId, 'account' => $account->number, 'partner_id' => $partnerId, 'asset' => $asset, 'amount' => Num::plain($money['amount']), 'info' => $info, 'reason' => \mb_substr($reason, 0, 250),
                'case_id' => $info['case'] ?? null, 'status' => 'open', 'actor' => '', 'created_at' => $this->node->clock->now(), 'closed_at' => null,
            ]);
            $this->wisim->tellBank($state, $account->bankId, 'bank.manage', 'Ein Zahlungseingang wartet auf dich', \str_replace('.', ',', Num::plain($money['amount'])) . " {$money['currency']} für das Konto {$account->formatted()}. {$reason}", 'bank/banken/' . $account->bankId);

            return false;
        });
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $key): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {wisim_arrival} WHERE state_id = ? AND posting_key = ?', [$state->id, $key]);

        return $row === null ? null : ['info' => Codec::stored($row['info'])] + $row;
    }

    /** Wartende Eingänge einer Bank, älteste zuerst. @return list<array<string, mixed>> */
    public function open(State $state, string $bankId): array
    {
        return \array_map(static fn (array $row): array => ['info' => Codec::stored($row['info'])] + $row, $this->node->db->all("SELECT * FROM {wisim_arrival} WHERE state_id = ? AND bank_id = ? AND status = 'open' ORDER BY created_at, posting_key", [$state->id, $bankId]));
    }

    /** Wartet zu diesem Vorgang noch ein Eingang? */
    public function waits(State $state, string $caseId): bool
    {
        return $this->node->db->value("SELECT 1 FROM {wisim_arrival} WHERE state_id = ? AND case_id = ? AND status = 'open'", [$state->id, $caseId]) !== null;
    }

    /** Hat die Bank den Eingang zu einem dieser Vorgänge zurückgewiesen? @param list<string> $caseIds @return list<string> betroffene Vorgänge */
    public function refused(State $state, array $caseIds): array
    {
        return $caseIds === [] ? [] : \array_column($this->node->db->all("SELECT DISTINCT case_id FROM {wisim_arrival} WHERE state_id = ? AND status = 'refused' AND case_id IN (" . \implode(',', \array_fill(0, \count($caseIds), '?')) . ')', [$state->id, ...$caseIds]), 'case_id');
    }

    /**
     * Eine Person der Bank schreibt den Betrag gut oder weist ihn zurück.
     *
     * @param bool $central ob die Zentralbank entscheidet, nur sie geht über das Limit hinaus
     */
    public function decide(State $state, Actor $actor, string $bankId, string $key, bool $accept, bool $central = true): void
    {
        $this->node->db->transaction(function () use ($state, $actor, $bankId, $key, $accept, $central): void {
            $this->node->db->lock("wisim:arrival:{$state->id}");
            $row = $this->find($state, $key);
            if ($row === null || $row['bank_id'] !== $bankId || $row['status'] !== 'open') {
                throw new UserError('Dieser Eingang ist schon erledigt.');
            }
            if ($accept) {
                if ($this->wisim->ledger()->get($state, $row['account'])->status === 'closed') {
                    throw new UserError('Dieses Konto ist geschlossen. Öffne es wieder oder weise den Eingang zurück.');
                }
                if (!$central) {
                    try {
                        $this->wisim->banks()->assertPartnerLimit($state, $bankId, $row['partner_id'], $row['asset'], $row['amount']);
                    } catch (ProtocolError) {
                        throw new UserError('Der Betrag liegt über dem Limit für diesen Staat. Darüber hinaus schreibt nur die Zentralbank gut. Gleicht der Partner seine Schuld aus, geht es auch ohne sie.');
                    }
                }
                $this->book($state, $row['account'], $row['partner_id'], Money::of($row['asset'], $row['amount']), $key, ['actor' => $actor->label] + $row['info']);
            }
            $this->node->db->update('wisim_arrival', ['status' => $accept ? 'booked' : 'refused', 'actor' => \mb_substr($actor->label, 0, 200), 'closed_at' => $this->node->clock->now()], ['state_id' => $state->id, 'posting_key' => $key]);
            if (!$accept && $row['case_id'] !== null) {
                $this->wisim->loans()->payoutRefused($state, $row['case_id'], $bankId);
            }
        });
        $this->node->flush();
    }

    /** @param array{amount: string, currency: string, issuer: string} $money @param array<string, mixed> $info */
    private function book(State $state, string $account, string $partnerId, array $money, string $key, array $info): void
    {
        $bankId = $this->wisim->ledger()->get($state, $account)->bankId;
        $this->wisim->ledger()->transfer($state, $key, $this->wisim->banks()->clearing($state, $bankId, $partnerId)->number, $account, Money::asset($money), $money['amount'], ['force' => true] + $info);
    }
}
