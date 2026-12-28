<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use MuLink\Bank\Account;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\UserError;

/**
 * Depots und Verwahrung. Ein Depot ist ein Konto der Art `depot`, bei der Börse oder bei einer Bank.
 */
final class Depots
{
    public function __construct(private readonly Node $node, private readonly Boerse $boerse)
    {
    }

    /** Eröffnet ein Depot bei der Börse. Wer schon eines hat, bekommt dieses. */
    public function open(State $state, Entity $holder): Account
    {
        $venue = $this->boerse->venue()->get($state);
        if ($holder->status !== 'active') {
            throw new UserError("{$holder->name} ist nicht aktiv.", 'holder');
        }

        return $this->node->db->transaction(function () use ($state, $venue, $holder): Account {
            $this->node->db->lock('boerse:depot:' . $holder->id);

            return $this->of($state, [$holder->id])[0] ?? $this->boerse->wisim()->ledger()->open($state, $venue['entity_id'], $holder->id, 'depot', $venue['currency'], ['title' => 'Depot']);
        });
    }

    /** Aktive Depots. @param list<string> $holders @return list<Account> */
    public function of(State $state, array $holders): array
    {
        return $this->boerse->wisim()->ledger()->accounts($state, ['holders' => $holders, 'kinds' => ['depot'], 'status' => 'active']);
    }

    /** Prüft ein Depot vor einem Auftrag. */
    public function check(State $state, string $number, string $holderId): Account
    {
        $account = $this->boerse->wisim()->ledger()->find($state, $number);
        if ($account === null || $account->kind !== 'depot' || $account->holderId !== $holderId || $account->status !== 'active') {
            throw new UserError('Bitte wähle ein aktives eigenes Depot.', 'depot');
        }

        return $account;
    }

    /** Prüft ein Geldkonto vor einem Auftrag. */
    public function checkCash(State $state, string $number, string $holderId): Account
    {
        $account = $this->boerse->wisim()->ledger()->find($state, $number);
        if ($account === null || $account->kind !== 'current' || $account->holderId !== $holderId || $account->status !== 'active') {
            throw new UserError('Bitte wähle ein aktives eigenes Girokonto.', 'account');
        }

        return $account;
    }

    /** Bestände der Depots zum Anzeigen. @param list<Account> $depots @return array<string, list<array{security: array<string, mixed>, amount: int, held: int, available: int}>> nach Depotnummer */
    public function holdings(State $state, array $depots): array
    {
        $holdings = [];
        foreach ($this->boerse->wisim()->ledger()->balancesOf($state, $depots) as $number => $balances) {
            $result = [];
            foreach ($balances as $asset => $balance) {
                $security = \str_starts_with($asset, 'sec:') && !Num::of($balance['amount'])->isZero() ? $this->boerse->securities()->find($state, \substr($asset, 4)) : null;
                if ($security !== null) {
                    $result[] = ['security' => $security, 'amount' => (int)$balance['amount'], 'held' => (int)$balance['held'], 'available' => (int)$balance['available']];
                }
            }
            \usort($result, static fn (array $a, array $b): int => $a['security']['symbol'] <=> $b['security']['symbol']);
            $holdings[$number] = $result;
        }

        return $holdings;
    }

    /** Alle Depots mit diesem Wertpapier. @return list<array{account: string, holder_id: string, amount: int}> */
    public function positions(State $state, string $securityId): array
    {
        return \array_map(static fn (array $r): array => ['account' => $r['account'], 'holder_id' => $r['holder_id'], 'amount' => (int)$r['amount']], \array_values(\array_filter($this->node->db->all(
            "SELECT b.account, a.holder_id, b.amount FROM {bank_balance} b JOIN {bank_account} a ON a.state_id = b.state_id AND a.number = b.account WHERE b.state_id = ? AND b.asset = ? AND a.kind = 'depot' ORDER BY b.account",
            [$state->id, Securities::asset($securityId)]
        ), static fn (array $r): bool => (int)$r['amount'] > 0)));
    }

    /** Stücke in allen Depots zusammen. */
    public function total(State $state, string $securityId): int
    {
        return -(int)$this->boerse->wisim()->ledger()->balance($state, $this->boerse->venue()->custody($state)->number, Securities::asset($securityId))['amount'];
    }

    /** Wie `total()` für alle Wertpapiere auf einmal. @return array<string, int> nach Kennung */
    public function totals(State $state): array
    {
        $totals = [];
        foreach ($this->boerse->wisim()->ledger()->balances($state, $this->boerse->venue()->custody($state)->number) as $asset => $balance) {
            if (\str_starts_with($asset, 'sec:')) {
                $totals[\substr($asset, 4)] = -(int)$balance['amount'];
            }
        }

        return $totals;
    }

    /** Wirkliche Eigentümer der verwahrten Anteile eines Unternehmens. @return array<string, int> */
    public function split(State $state, string $companyId): array
    {
        $owners = [];
        foreach ($this->boerse->venue()->find($state) === null ? [] : $this->boerse->securities()->ofIssuer($state, $companyId) as $security) {
            if ($security['kind'] === 'share') {
                foreach ($this->positions($state, $security['id']) as $position) {
                    $owners[$position['holder_id']] = ($owners[$position['holder_id']] ?? 0) + $position['amount'];
                }
            }
        }

        return $owners;
    }

    /** Liefert Anteile aus dem Eigentumsregister in ein Depot ein. Danach sind sie handelbar. */
    public function deposit(State $state, Actor $actor, string $securityId, string $depot, int $quantity, string $key): void
    {
        $this->move($state, $actor, $securityId, $depot, $quantity, $key, true);
    }

    /** Liefert Stücke aus dem Depot in das Eigentumsregister aus. */
    public function withdraw(State $state, Actor $actor, string $securityId, string $depot, int $quantity, string $key): void
    {
        $this->move($state, $actor, $securityId, $depot, $quantity, $key, false);
    }

    private function move(State $state, Actor $actor, string $securityId, string $number, int $quantity, string $key, bool $in): void
    {
        $account = $this->boerse->wisim()->ledger()->find($state, $number) ?? throw UserError::notFound('Das Depot');
        $this->node->authority()->require($actor, $account->holderId, 'boerse.trade');
        $this->check($state, $number, $account->holderId);
        if ($quantity < 1) {
            throw new UserError('Bitte gib mindestens ein Stück an.', 'quantity');
        }
        $this->node->db->transaction(function () use ($state, $actor, $securityId, $account, $quantity, $key, $in): void {
            $this->boerse->securities()->lock($securityId);
            $security = $this->boerse->securities()->get($state, $securityId);
            if ($security['kind'] !== 'share' || !\in_array($security['status'], ['listed', 'suspended'], true)) {
                throw new UserError('Ein- und ausliefern lassen sich nur zugelassene Aktien.');
            }
            $this->transfer($state, $security, $account, $quantity, $key, $in, $actor->label);
        });
    }

    /** @param array<string, mixed> $security @param bool $force auch aus einem gesperrten Depot */
    private function transfer(State $state, array $security, Account $account, int $quantity, string $key, bool $in, string $actor, bool $force = false): void
    {
        $ledger = $this->boerse->wisim()->ledger();
        $companies = $this->boerse->wisim()->companies();
        $custody = $this->boerse->venue()->custody($state)->number;
        $asset = Securities::asset($security['id']);
        $ledger->lock($state, [$account->number, $custody]);
        if ($ledger->transaction($state, 'boerse:' . $key) !== null) {
            return;
        }
        $available = $in ? $companies->sharesOf($state, $security['issuer_id'], $account->holderId) : (int)$ledger->balance($state, $account->number, $asset)['available'];
        if ($available < $quantity) {
            throw new UserError($in
                ? 'Im Firmenregister stehen nur ' . \number_format($available, 0, ',', '.') . ' Anteile auf diesen Namen.'
                : 'Im Depot sind nur ' . \number_format($available, 0, ',', '.') . ' Stück frei verfügbar.', 'quantity');
        }
        $venue = $this->boerse->venue()->entityId($state);
        $sign = $in ? 1 : -1;
        $text = $in ? 'Einlieferung in das Depot' : 'Auslieferung aus dem Depot';
        $ledger->post($state, 'boerse:' . $key, [
            ['account' => $custody, 'asset' => $asset, 'amount' => (string)(-$sign * $quantity)], ['account' => $account->number, 'asset' => $asset, 'amount' => (string)($sign * $quantity)],
        ], ['kind' => 'securities', 'text' => $text, 'actor' => $actor, 'force' => $force]);
        [$from, $to] = $in ? [$account->holderId, $venue] : [$venue, $account->holderId];
        $companies->transferShares($state, $security['issuer_id'], $from, $to, $quantity, 'boerse:' . $key, $text, $actor);
    }

    /** Gibt alle Stücke einer Aktie an die Eigentümer zurück. @param array<string, mixed> $security */
    public function returnAll(State $state, array $security, Actor $actor): void
    {
        $ledger = $this->boerse->wisim()->ledger();
        $positions = $this->positions($state, $security['id']);
        $ledger->lock($state, [$this->boerse->venue()->custody($state)->number, ...\array_column($positions, 'account')]);
        foreach ($positions as $position) {
            $this->transfer($state, $security, $ledger->get($state, $position['account']), $position['amount'], "end:{$security['id']}:{$position['account']}", false, $actor->label, true);
        }
    }

    /** Wert eines Depots zu letzten Kursen. @param list<array{security: array<string, mixed>, amount: int, held: int, available: int}> $holdings aus `holdings()` */
    public static function value(array $holdings): string
    {
        $sum = Num::of('0');
        foreach ($holdings as $h) {
            $sum = $sum->plus(Num::of($h['security']['last_price'] ?? $h['security']['nominal'] ?? '0')->multipliedBy($h['amount']));
        }

        return Num::plain($sum);
    }

    /**
     * Prüft, ob Verwahrkonto, Depots und Eigentumsregister übereinstimmen. Leer bedeutet in Ordnung.
     *
     * @return list<string>
     */
    public function audit(State $state): array
    {
        $errors = $this->boerse->wisim()->ledger()->audit($state);
        $venue = $this->boerse->venue()->entityId($state);
        $totals = $this->totals($state);
        $sums = [];
        foreach ($this->node->db->all("SELECT b.asset, b.amount FROM {bank_balance} b JOIN {bank_account} a ON a.state_id = b.state_id AND a.number = b.account WHERE b.state_id = ? AND a.kind = 'depot'", [$state->id]) as $row) {
            $sums[$row['asset']] = ($sums[$row['asset']] ?? 0) + \max(0, (int)$row['amount']);
        }
        $registered = \array_column($this->boerse->wisim()->companies()->holdings($state, $venue), 'shares', 'company_id');
        foreach ($this->boerse->securities()->all($state, \array_keys(Securities::STATUS)) as $security) {
            $total = $totals[$security['id']] ?? 0;
            $sum = $sums[Securities::asset($security['id'])] ?? 0;
            if ($total !== $sum) {
                $errors[] = "{$security['symbol']}: Verwahrt sind {$total}, in Depots liegen {$sum}.";
            }
            if ($security['kind'] === 'share' && $security['status'] !== 'refused' && $total !== (int)($registered[$security['issuer_id']] ?? 0)) {
                $errors[] = "{$security['symbol']}: Verwahrt sind {$total}, im Firmenregister steht etwas anderes.";
            }
        }

        return $errors;
    }
}
