<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use Brick\Math\BigDecimal;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\WiSim\WiSim;

/**
 * Dividenden, Zinsen und Rückzahlungen. Alle Inhaber bekommen ihr Geld in einem Buchungssatz, oder niemand.
 */
final class Distributions
{
    public const KINDS = ['dividend' => 'Dividende', 'coupon' => 'Zinsen', 'redemption' => 'Rückzahlung'];

    public const STATUS = ['planned' => ['Geplant', 'info'], 'waiting' => ['Im Verzug', 'danger'], 'paid' => ['Bezahlt', 'success'], 'cancelled' => ['Abgesagt', 'neutral']];

    public function __construct(private readonly Node $node, private readonly Boerse $boerse)
    {
    }

    /** @return list<array<string, mixed>> */
    public function ofSecurity(State $state, string $securityId, int $limit = 20): array
    {
        return $this->node->db->all("SELECT * FROM {boerse_distribution} WHERE state_id = ? AND security_id = ? ORDER BY due_at DESC, kind LIMIT {$limit}", [$state->id, $securityId]);
    }

    /** @return array<string, mixed> */
    public function get(State $state, string $id): array
    {
        return $this->node->db->one('SELECT * FROM {boerse_distribution} WHERE state_id = ? AND id = ?', [$state->id, $id]) ?? throw UserError::notFound('Die Ausschüttung');
    }

    /** Zahlungen an Teilnehmer. @param list<string> $holders @return list<array<string, mixed>> */
    public function received(State $state, array $holders, int $limit = 30): array
    {
        return $holders === [] ? [] : $this->node->db->all(
            'SELECT p.*, d.kind, d.per_unit, d.due_at, d.security_id, s.symbol, s.name FROM {boerse_payout} p JOIN {boerse_distribution} d ON d.id = p.distribution_id JOIN {boerse_security} s ON s.id = d.security_id'
            . ' WHERE p.state_id = ? AND p.holder_id IN (' . \implode(',', \array_fill(0, \count($holders), '?')) . ") ORDER BY d.due_at DESC LIMIT {$limit}",
            [$state->id, ...$holders]
        );
    }

    /**
     * Beschließt eine Dividende. Ohne späteren Termin wird sofort gezahlt.
     *
     * @param array{id: string, per: string, account: string, due?: int|null} $data
     */
    public function declare(State $state, Actor $actor, string $securityId, array $data): string
    {
        $security = $this->boerse->securities()->get($state, $securityId);
        $this->node->authority()->require($actor, $security['issuer_id'], 'boerse.issue');
        if ($security['kind'] !== 'share' || !\in_array($security['status'], ['listed', 'suspended'], true)) {
            throw new UserError('Eine Dividende gibt es nur für zugelassene Aktien.');
        }
        $per = Num::of($data['per']);
        if (!$per->isPositive() || Num::scale($per) > 6) {
            throw new UserError('Bitte gib einen Betrag je Aktie über null an, mit höchstens sechs Nachkommastellen.', 'per');
        }
        $account = $this->boerse->depots()->checkCash($state, $data['account'], $security['issuer_id']);
        $now = $this->node->clock->now();
        $due = \max($now, (int)($data['due'] ?? $now));

        $this->node->db->transaction(function () use ($state, $actor, $security, $per, $account, $due, $now, $data): void {
            $new = $this->node->db->insertIfMissing('boerse_distribution', [
                'id' => $data['id'], 'state_id' => $state->id, 'security_id' => $security['id'], 'kind' => 'dividend', 'per_unit' => Num::plain($per), 'account' => $account->number, 'due_at' => $due, 'status' => 'planned', 'total' => '0', 'reason' => '',
                'tried_at' => null, 'actor' => \mb_substr($actor->label, 0, 200), 'created_at' => $now, 'paid_at' => null,
            ]);
            if (!$new) {
                return;
            }
            if ($due <= $now) {
                if ($this->pay($state, $data['id']) !== 'paid') {
                    throw new UserError('Das Guthaben auf dem gewählten Konto reicht für diese Dividende nicht aus. Es wurde nichts gezahlt.', 'per');
                }
            } else {
                $total = Num::sum(\array_column($this->shares($state, $security, $per), 'amount'));
                $this->node->db->update('boerse_distribution', ['total' => Num::plain($total)], ['id' => $data['id']]);
                $this->boerse->securities()->announce($state, $security, "Dividende angekündigt: {$security['name']}", \str_replace('.', ',', Num::plain($per)) . " {$this->boerse->venue()->money($state, '0')['currency']} je Aktie.", ['event' => 'dividend', 'perUnit' => Money::of($this->boerse->venue()->get($state)['currency'], $per), 'payAt' => $this->node->clock->iso($due)]);
            }
        });

        return $data['id'];
    }

    public function cancel(State $state, Actor $actor, string $id): void
    {
        $row = $this->get($state, $id);
        $this->node->authority()->require($actor, $this->boerse->securities()->get($state, $row['security_id'])['issuer_id'], 'boerse.issue');
        if ($row['kind'] !== 'dividend' || $this->node->db->run("UPDATE {boerse_distribution} SET status = 'cancelled' WHERE id = ? AND status IN ('planned', 'waiting')", [$id]) !== 1) {
            throw new UserError('Absagen lässt sich nur eine Dividende, die noch nicht gezahlt ist.');
        }
    }

    /**
     * Inhaber mit Stückzahl und Betrag. Bei Aktien zählen auch Anteile, die nur im Firmenregister stehen. Eigene
     * Aktien des Unternehmens bekommen nichts.
     *
     * @param array<string, mixed> $security
     * @return list<array{holder: string, depot: string, units: int, amount: BigDecimal}>
     */
    private function shares(State $state, array $security, BigDecimal $per): array
    {
        $rows = \array_map(static fn (array $p): array => ['holder' => $p['holder_id'], 'depot' => $p['account'], 'units' => $p['amount']], $this->boerse->depots()->positions($state, $security['id']));
        if ($security['kind'] === 'share') {
            $venue = $this->boerse->venue()->entityId($state);
            foreach ($this->boerse->wisim()->companies()->owners($state, $security['issuer_id']) as $owner) {
                if ($owner['owner_id'] !== $venue) {
                    $rows[] = ['holder' => $owner['owner_id'], 'depot' => '', 'units' => $owner['shares']];
                }
            }
        }
        $decimals = $this->boerse->venue()->decimals($state);
        $result = [];
        foreach ($rows as $row) {
            if ($security['kind'] === 'bond' || $row['holder'] !== $security['issuer_id']) {
                $result[] = $row + ['amount' => Num::round($per->multipliedBy($row['units']), $decimals)];
            }
        }

        return $result;
    }

    /** Zahlt aus, wenn das Geld reicht. @return string neuer Stand */
    public function pay(State $state, string $id): string
    {
        return $this->node->db->transaction(function () use ($state, $id): string {
            $this->boerse->securities()->lock($this->get($state, $id)['security_id']);
            $row = $this->get($state, $id);
            if (!\in_array($row['status'], ['planned', 'waiting'], true)) {
                return $row['status'];
            }
            $security = $this->boerse->securities()->get($state, $row['security_id']);
            $venue = $this->boerse->venue()->get($state);
            $redemption = $row['kind'] === 'redemption';
            if ($redemption) {
                $this->boerse->orders()->cancelAll($state, $security['id'], 'Die Anleihe ist fällig.');
            }
            $ledger = $this->boerse->wisim()->ledger();
            $shares = $this->shares($state, $security, Num::of($row['per_unit']));
            foreach ($shares as &$share) {
                $share['account'] = $ledger->primary($state, $share['holder'])?->number;
            }
            unset($share);
            $total = Num::sum(\array_column($shares, 'amount'));
            $custody = $this->boerse->venue()->custody($state)->number;
            $ledger->lock($state, \array_values(\array_filter([$row['account'], $custody, ...\array_column($shares, 'account'), ...\array_column($shares, 'depot')])));
            foreach ($shares as &$share) {
                if ($share['account'] !== null && $ledger->get($state, $share['account'])->status !== 'active') {
                    $share['account'] = null;
                }
            }
            unset($share);
            $now = $this->node->clock->now();
            if ($total->isPositive() && ($ledger->find($state, $row['account'])?->status !== 'active' || !$ledger->covers($state, $row['account'], $venue['currency'], $total))) {
                $this->node->db->update('boerse_distribution', ['status' => 'waiting', 'total' => Num::plain($total), 'reason' => 'Das Konto des Herausgebers ist nicht gedeckt.', 'tried_at' => $now], ['id' => $id]);
                if ($row['status'] === 'planned') {
                    $this->boerse->wisim()->tell($security['issuer_id'], 'boerse.issue', self::KINDS[$row['kind']] . " im Verzug: {$security['symbol']}", 'Das Konto ist nicht gedeckt. Sobald Geld da ist, wird automatisch gezahlt.', 'boerse/emittent', 'boerse');
                }

                return 'waiting';
            }

            $lines = [];
            $paid = BigDecimal::zero();
            foreach ($shares as $share) {
                $payable = $share['account'] !== null || !$share['amount']->isPositive();
                if ($share['account'] !== null && $share['amount']->isPositive()) {
                    $lines[] = ['account' => $share['account'], 'asset' => $venue['currency'], 'amount' => $share['amount']];
                    $paid = $paid->plus($share['amount']);
                } elseif (!$payable) {
                    // Wer kein Konto im Staat hat, bekommt sein Geld, sobald es eines gibt. Bis dahin ist es vorgemerkt.
                    $ledger->hold($state, self::holdId($id, $share['holder'], $share['depot']), $row['account'], $venue['currency'], $share['amount'], ['text' => self::KINDS[$row['kind']] . " {$security['symbol']} ({$this->node->entities()->name($share['holder'])})"]);
                }
                if ($redemption && $share['units'] > 0) {
                    $lines[] = ['account' => $share['depot'], 'asset' => Securities::asset($security['id']), 'amount' => (string)(-$share['units'])];
                    $lines[] = ['account' => $custody, 'asset' => Securities::asset($security['id']), 'amount' => (string)$share['units']];
                }
                $this->node->db->insert('boerse_payout', [
                    'distribution_id' => $id, 'holder_id' => $share['holder'], 'depot' => $share['depot'], 'state_id' => $state->id, 'units' => $share['units'], 'amount' => Num::plain($share['amount']),
                    'account' => $share['account'], 'status' => $payable ? 'paid' : 'open', 'paid_at' => $payable ? $now : null,
                ]);
            }
            if ($paid->isPositive()) {
                $lines[] = ['account' => $row['account'], 'asset' => $venue['currency'], 'amount' => $paid->negated()];
            }
            if ($lines !== []) {
                // Die Geldkonten sind geprüft. Ein gesperrtes Depot hält die Rückzahlung nicht auf, denn hier verfügt nicht der Inhaber.
                $ledger->post($state, 'boerse:pay:' . $id, $lines, ['kind' => $row['kind'], 'text' => self::KINDS[$row['kind']] . ' ' . $security['name'], 'actor' => $row['actor'], 'force' => true]);
            }
            $this->node->db->update('boerse_distribution', ['status' => 'paid', 'total' => Num::plain($total), 'reason' => '', 'tried_at' => $now, 'paid_at' => $now], ['id' => $id]);
            if ($redemption) {
                $this->node->db->update('boerse_security', ['status' => 'ended', 'reason' => 'Zurückgezahlt'], ['id' => $security['id']]);
            }
            $code = $this->boerse->venue()->money($state, '0')['currency'];
            foreach ($shares as $share) {
                $this->boerse->wisim()->tell($share['holder'], 'boerse.trade', self::KINDS[$row['kind']] . ": {$security['name']}", \MuLink\Ui\CaseForm::number(Num::plain($share['amount']), 2) . " {$code} für {$share['units']} Stück" . ($share['account'] === null ? '. Eröffne ein Girokonto, dann bekommst du das Geld.' : '.'), 'boerse/depot', 'boerse');
            }

            return 'paid';
        });
    }

    private static function holdId(string $id, string $holder, string $depot): string
    {
        return 'boerse:payout:' . \substr(Codec::digest("{$id} {$holder} {$depot}"), 0, 48);
    }

    /** Zahlt nach, was mangels Konto offen geblieben ist. */
    private function catchUp(State $state): void
    {
        foreach ($this->node->db->all("SELECT p.*, d.account AS source, d.kind, s.name FROM {boerse_payout} p JOIN {boerse_distribution} d ON d.id = p.distribution_id JOIN {boerse_security} s ON s.id = d.security_id WHERE p.state_id = ? AND p.status = 'open' LIMIT 500", [$state->id]) as $row) {
            $account = $this->boerse->wisim()->ledger()->primary($state, $row['holder_id']);
            if ($account === null) {
                continue;
            }
            $this->node->db->transaction(function () use ($state, $row, $account): void {
                $key = ['distribution_id' => $row['distribution_id'], 'holder_id' => $row['holder_id'], 'depot' => $row['depot']];
                if ($this->node->db->update('boerse_payout', ['status' => 'paid', 'account' => $account->number, 'paid_at' => $this->node->clock->now()], $key + ['status' => 'open']) === 1) {
                    $hold = self::holdId($row['distribution_id'], $row['holder_id'], $row['depot']);
                    $this->boerse->wisim()->ledger()->transfer($state, $hold, $row['source'], $account->number, $this->boerse->venue()->get($state)['currency'], $row['amount'], ['kind' => $row['kind'], 'text' => self::KINDS[$row['kind']] . ' ' . $row['name'], 'holds' => [$hold], 'force' => true]);
                }
            });
        }
    }

    // Anleihen

    private static function addMonths(string $day, int $months): string
    {
        $first = (new \DateTimeImmutable(\substr($day, 0, 7) . '-01'))->modify("+{$months} months");

        return $first->format('Y-m-') . \str_pad((string)\min((int)\substr($day, 8), (int)$first->format('t')), 2, '0', \STR_PAD_LEFT);
    }

    /** Nächster Zinstermin nach einem Tag, spätestens die Fälligkeit. @param array<string, mixed> $security @return array{coupon_from: string, next_coupon: string} */
    public function nextCoupon(array $security, string $from): array
    {
        return ['coupon_from' => $from, 'next_coupon' => \min(self::addMonths($from, (int)$security['coupon_months']), $security['maturity'])];
    }

    /** Zins je Stück für den laufenden Abschnitt. Ein verkürzter letzter Abschnitt zählt nach Tagen. @param array<string, mixed> $security */
    public static function couponPerUnit(array $security): string
    {
        $full = self::addMonths($security['coupon_from'], (int)$security['coupon_months']);
        $rate = Num::of($security['nominal'])->multipliedBy($security['coupon'])->multipliedBy($security['coupon_months']);
        $days = static fn (string $a, string $b): int => (int)(new \DateTimeImmutable($a))->diff(new \DateTimeImmutable($b))->days;
        $part = $security['next_coupon'] === $full ? [1, 1] : [$days($security['coupon_from'], $security['next_coupon']), $days($security['coupon_from'], $full)];

        return Num::plain(Num::div($rate->multipliedBy($part[0]), (string)(1200 * $part[1]), 6));
    }

    /** Fällige Zinsen, Rückzahlungen und Dividenden. */
    public function run(State $state): void
    {
        $now = $this->node->clock->now();
        $depth = $this->boerse->wisim()->depth();
        $today = $depth->day($now);
        foreach ($this->node->db->all("SELECT * FROM {boerse_security} WHERE state_id = ? AND kind = 'bond' AND status IN ('listed', 'suspended') AND (next_coupon <= ? OR maturity <= ?)", [$state->id, $today, $today]) as $security) {
            $this->node->db->transaction(function () use ($state, $security, $today, $depth): void {
                $this->boerse->securities()->lock($security['id']);
                $security = $this->boerse->securities()->get($state, $security['id']);
                while ($security['next_coupon'] !== null && $security['next_coupon'] <= $today) {
                    $this->plan($state, $security, 'coupon', self::couponPerUnit($security), $depth->dayStart($security['next_coupon']), $security['next_coupon']);
                    $next = $security['next_coupon'] >= $security['maturity'] ? ['coupon_from' => null, 'next_coupon' => null] : $this->nextCoupon($security, $security['next_coupon']);
                    $this->node->db->update('boerse_security', $next, ['id' => $security['id']]);
                    $security = $next + $security;
                }
                if ($security['maturity'] <= $today && $security['status'] !== 'ended') {
                    $issue = $this->boerse->issues()->running($state, $security['id']);
                    if ($issue !== null) {
                        $this->boerse->issues()->close($state, $issue['id'], 'Börse', true);
                    }
                    $this->plan($state, $security, 'redemption', $security['nominal'], $depth->dayStart($security['maturity']), $security['maturity']);
                }
            });
        }
        // Zinsen vor der Rückzahlung, sonst gäbe es niemanden mehr, der sie bekommt.
        $rows = $this->node->db->all("SELECT id, security_id, kind FROM {boerse_distribution} WHERE state_id = ? AND due_at <= ? AND (status = 'planned' OR (status = 'waiting' AND tried_at <= ?)) ORDER BY due_at, kind LIMIT 200", [$state->id, $now, $now - 3600]);
        $this->boerse->each($rows, function (array $row) use ($state): void {
            $earlier = $this->node->db->value("SELECT 1 FROM {boerse_distribution} WHERE security_id = ? AND kind = 'coupon' AND status IN ('planned', 'waiting')", [$row['security_id']]);
            if ($row['kind'] !== 'redemption' || $earlier === null) {
                $this->pay($state, $row['id']);
            }
        });
        $this->catchUp($state);
    }

    /** @param array<string, mixed> $security */
    private function plan(State $state, array $security, string $kind, string $per, int $due, string $day): void
    {
        $this->node->db->insertIfMissing('boerse_distribution', [
            'id' => WiSim::stepId("boerse:{$kind}:{$security['id']}:{$day}"), 'state_id' => $state->id, 'security_id' => $security['id'], 'kind' => $kind, 'per_unit' => $per, 'account' => (string)$security['account'], 'due_at' => $due, 'status' => 'planned',
            'total' => '0', 'reason' => '', 'tried_at' => null, 'actor' => 'Börse', 'created_at' => $this->node->clock->now(), 'paid_at' => null,
        ]);
    }
}
