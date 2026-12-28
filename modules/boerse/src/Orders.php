<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Orderbuch, Ausführung und Abrechnung.
 *
 * Regeln: Der beste Preis kommt zuerst, bei gleichem Preis der ältere Auftrag. Gehandelt wird zum Preis des wartenden
 * Auftrags. Ein Auftrag kommt nur ins Buch, wenn er ganz gedeckt ist: Kauflimits merken Geld samt Gebühr vor, Verkäufe
 * merken die Stücke vor. Geld und Stücke wechseln in derselben Buchung den Besitzer. Es gilt die Gebühr vom Tag des
 * Auftrags, damit eine Änderung keine Vormerkung zu klein werden lässt.
 */
final class Orders
{
    public const STATUS = [
        'open' => ['Offen', 'info'],
        'filled' => ['Ausgeführt', 'success'],
        'cancelled' => ['Gestrichen', 'neutral'],
        'expired' => ['Abgelaufen', 'neutral'],
    ];

    private const EXPIRED = 'Die Gültigkeit ist abgelaufen.';

    private const MAX_OPEN = 100;

    private const MAX_QUANTITY = 1000000000;

    public function __construct(private readonly Node $node, private readonly Boerse $boerse)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $id): ?array
    {
        return $this->node->db->one('SELECT * FROM {boerse_order} WHERE state_id = ? AND id = ?', [$state->id, $id]);
    }

    /**
     * Nimmt einen Auftrag an und führt ihn aus, soweit sich Gegenaufträge finden.
     *
     * @param array{id: string, security: string, client: string, depot: string, account: string, side: string, kind: string, price?: string|null, quantity: int, until?: int|null, case?: string|null} $data
     *        id: dieselbe Kennung löst nur einen Auftrag aus
     * @return array<string, mixed> der Auftrag nach der Ausführung
     */
    public function place(State $state, Actor $actor, array $data): array
    {
        $venue = $this->boerse->venue()->requireOpen($state);
        $this->node->authority()->require($actor, $data['client'], 'boerse.trade');
        $buy = $data['side'] === 'buy';
        if (!$buy && $data['side'] !== 'sell') {
            throw new UserError('Bitte wähle Kauf oder Verkauf.', 'side');
        }
        if (!\in_array($data['kind'], ['limit', 'market'], true)) {
            throw new UserError('Bitte wähle die Art des Auftrags.', 'kind');
        }
        $quantity = $data['quantity'];
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new UserError('Bitte gib eine Stückzahl ab 1 an.', 'quantity');
        }
        $price = null;
        $units = 0;
        if ($data['kind'] === 'limit') {
            $decimals = $this->boerse->venue()->decimals($state);
            $price = Num::of($data['price'] ?? '0');
            if (!$price->isPositive() || Num::scale($price) > $decimals || $price->isGreaterThan('1000000000')) {
                throw new UserError('Bitte gib einen Preis über null an, mit höchstens ' . $decimals . ' Nachkommastellen.', 'price');
            }
            $units = $price->withPointMovedRight($decimals)->toInt();
        }
        $until = $data['until'] ?? null;
        if ($until !== null && $until <= $this->node->clock->now()) {
            throw new UserError('Die Gültigkeit muss in der Zukunft enden.', 'until');
        }
        $depot = $this->boerse->depots()->check($state, $data['depot'], $data['client']);
        $cash = $this->boerse->depots()->checkCash($state, $data['account'], $data['client']);

        return $this->node->db->transaction(function () use ($state, $actor, $data, $venue, $quantity, $price, $units, $until, $depot, $cash): array {
            $this->boerse->securities()->lock($data['security']);
            $known = $this->find($state, $data['id']);
            if ($known !== null) {
                return $known['client_id'] === $data['client'] ? $known : throw new UserError('Diese Auftragskennung ist schon vergeben.');
            }
            $security = $this->boerse->securities()->get($state, $data['security']);
            if ($security['status'] !== 'listed') {
                throw new UserError($security['status'] === 'suspended' ? 'Der Handel mit diesem Wertpapier ist zurzeit ausgesetzt.' : 'Dieses Wertpapier wird nicht gehandelt.');
            }
            if ($security['maturity'] !== null && $security['maturity'] <= $this->boerse->wisim()->depth()->day($this->node->clock->now())) {
                throw new UserError('Diese Anleihe ist fällig und wird nicht mehr gehandelt.');
            }
            if ((int)$this->node->db->value("SELECT COUNT(*) FROM {boerse_order} WHERE state_id = ? AND client_id = ? AND status = 'open'", [$state->id, $data['client']]) >= self::MAX_OPEN) {
                throw new UserError('Es sind höchstens ' . self::MAX_OPEN . ' offene Aufträge gleichzeitig möglich.');
            }
            $order = [
                'id' => $data['id'], 'state_id' => $state->id, 'security_id' => $security['id'], 'client_id' => $data['client'], 'depot' => $depot->number, 'account' => $cash->number, 'side' => $data['side'], 'kind' => $data['kind'],
                'price' => $price === null ? null : Num::plain($price), 'price_units' => $units, 'fee_rate' => $venue['fee_account'] === '' ? '0' : $venue['fee'], 'quantity' => $quantity, 'filled' => 0, 'status' => 'open', 'reason' => '', 'valid_until' => $until, 'case_id' => $data['case'] ?? null,
                'actor' => \mb_substr($actor->label, 0, 200), 'created_at' => $this->node->clock->now(), 'closed_at' => null,
            ];
            [$plan, $own, $stale] = $this->match($state, $order);
            foreach ($stale as [$row, $status, $reason]) {
                $this->end($state, $row, $status, $reason);
            }

            $ledger = $this->boerse->wisim()->ledger();
            $numbers = [$depot->number, $cash->number, $venue['fee_account']];
            foreach ($plan as [$resting]) {
                \array_push($numbers, $resting['depot'], $resting['account']);
            }
            $ledger->lock($state, \array_values(\array_filter($numbers)));
            $this->requireCover($state, $venue, $security, $order, $plan);

            $this->node->db->insert('boerse_order', $order);
            foreach ($plan as [$resting, $count]) {
                $order['filled'] += $count;
                $this->execute($state, $venue, $security, $order, $resting, $count);
            }
            $rest = $quantity - $order['filled'];
            if ($rest === 0) {
                $this->close($order, 'filled');
            } elseif ($data['kind'] === 'market') {
                $this->close($order, 'cancelled', $plan === [] ? 'Es gab kein Gegenangebot.' : 'Für den Rest gab es kein Gegenangebot.');
            } elseif ($own) {
                // Mit sich selbst handeln verfälscht den Kurs.
                $this->close($order, 'cancelled', 'Der Auftrag wäre auf deinen eigenen Gegenauftrag getroffen.');
            } else {
                $this->hold($state, $venue, $security, $order);
            }
            $this->node->defer(fn () => $this->boerse->abroad()->report($state, \array_merge([$data['id']], \array_map(static fn (array $p): string => $p[0]['id'], $plan))));

            return $this->find($state, $data['id']) ?? throw new \LogicException('Der Auftrag fehlt nach dem Anlegen.');
        });
    }

    /**
     * Sucht passende Gegenaufträge.
     *
     * @param array<string, mixed> $order
     * @return array{list<array{array<string, mixed>, int}>, bool, list<array{array<string, mixed>, string, string}>} Aufträge mit Stückzahl, ob ein eigener im Weg steht, und Aufträge, die nicht mehr gelten, mit neuem Stand und Grund
     */
    private function match(State $state, array $order): array
    {
        $buy = $order['side'] === 'buy';
        $limit = $order['kind'] === 'limit' ? ' AND price_units ' . ($buy ? '<=' : '>=') . ' ' . (int)$order['price_units'] : '';
        $direction = $buy ? 'ASC' : 'DESC';
        $plan = $stale = [];
        $rest = (int)$order['quantity'];
        for ($offset = 0; $rest > 0; $offset += 100) {
            $rows = $this->node->db->all(
                "SELECT * FROM {boerse_order} WHERE security_id = ? AND status = 'open' AND side = ?{$limit} ORDER BY price_units {$direction}, sort LIMIT 100 OFFSET {$offset}",
                [$order['security_id'], $buy ? 'sell' : 'buy']
            );
            foreach ($rows as $row) {
                // Der Hintergrundlauf räumt nur ab und zu auf. Bis dahin steht ein abgelaufener Auftrag noch im Buch.
                if ($row['valid_until'] !== null && (int)$row['valid_until'] <= $order['created_at']) {
                    $stale[] = [$row, 'expired', self::EXPIRED];
                    continue;
                }
                if ($row['client_id'] === $order['client_id']) {
                    return [$plan, true, $stale];
                }
                foreach ([$row['account'], $row['depot']] as $number) {
                    if ($this->boerse->wisim()->ledger()->find($state, $number)?->status !== 'active') {
                        $stale[] = [$row, 'cancelled', 'Konto oder Depot sind gesperrt.'];
                        continue 2;
                    }
                }
                $count = \min($rest, (int)$row['quantity'] - (int)$row['filled']);
                $plan[] = [$row, $count];
                $rest -= $count;
                if ($rest === 0) {
                    break;
                }
            }
            if (\count($rows) < 100) {
                break;
            }
        }

        return [$plan, false, $stale];
    }

    /** Gebühr, immer abgerundet. Dadurch reicht die Vormerkung auch bei Ausführung in vielen Teilen. @param array<string, mixed> $order */
    private function fee(State $state, array $order, BigDecimal $amount): BigDecimal
    {
        return $amount->multipliedBy($order['fee_rate'])->dividedBy(100, $this->boerse->venue()->decimals($state), RoundingMode::DOWN);
    }

    /**
     * Ein ungedeckter Auftrag wird ganz abgelehnt. Nichts wird gebucht oder vorgemerkt.
     *
     * @param array<string, mixed> $venue
     * @param array<string, mixed> $security
     * @param array<string, mixed> $order
     * @param list<array{array<string, mixed>, int}> $plan
     */
    private function requireCover(State $state, array $venue, array $security, array $order, array $plan): void
    {
        $ledger = $this->boerse->wisim()->ledger();
        if ($order['side'] === 'sell') {
            $available = (int)$ledger->balance($state, $order['depot'], Securities::asset($security['id']))['available'];
            if ($available < $order['quantity']) {
                throw new ProtocolError('insufficient_stock', "Nicht gedeckt: Im Depot sind {$available} Stück {$security['symbol']} frei, der Auftrag braucht {$order['quantity']}.", ['field' => 'quantity']);
            }

            return;
        }
        if ($order['kind'] === 'limit') {
            $needed = Num::of($order['price'])->multipliedBy($order['quantity']);
            $needed = $needed->plus($this->fee($state, $order, $needed));
        } else {
            $needed = BigDecimal::zero();
            foreach ($plan as [$resting, $count]) {
                $amount = Num::of($resting['price'])->multipliedBy($count);
                $needed = $needed->plus($amount)->plus($this->fee($state, $order, $amount));
            }
        }
        if (!$ledger->covers($state, $order['account'], $venue['currency'], $needed)) {
            $decimals = $this->boerse->venue()->decimals($state);
            $code = \MuLink\Bank\Money::parts($venue['currency'])[0];
            $format = static fn (string|BigDecimal $v): string => \MuLink\Ui\CaseForm::number(Num::fixed($v, $decimals), $decimals) . ' ' . $code;
            throw new ProtocolError('insufficient_funds', 'Nicht gedeckt: Auf dem Konto sind ' . $format($ledger->balance($state, $order['account'], $venue['currency'])['available'] ?? '0') . ' verfügbar, der Auftrag braucht ' . $format($needed) . ($order['kind'] === 'limit' && Num::of($order['fee_rate'])->isPositive() ? ' einschließlich Gebühr.' : '.'), ['field' => 'quantity']);
        }
    }

    /** Merkt vor, was der offene Rest eines Auftrags kostet. @param array<string, mixed> $venue @param array<string, mixed> $security @param array<string, mixed> $order */
    private function hold(State $state, array $venue, array $security, array $order): void
    {
        $rest = (int)$order['quantity'] - (int)$order['filled'];
        $ledger = $this->boerse->wisim()->ledger();
        $text = ($order['side'] === 'buy' ? 'Kaufauftrag ' : 'Verkaufsauftrag ') . $security['symbol'];
        if ($order['side'] === 'sell') {
            $ledger->hold($state, self::holdId($order), $order['depot'], Securities::asset($security['id']), (string)$rest, ['text' => $text]);
        } else {
            $amount = Num::of($order['price'])->multipliedBy($rest);
            $ledger->hold($state, self::holdId($order), $order['account'], $venue['currency'], $amount->plus($this->fee($state, $order, $amount)), ['text' => $text]);
        }
    }

    /** @param array<string, mixed> $order */
    private static function holdId(array $order): string
    {
        return 'boerse:order:' . $order['id'];
    }

    /**
     * Führt einen Abschluss aus. Geld, Gebühr und Stücke wandern in einem Buchungssatz.
     *
     * @param array<string, mixed> $venue
     * @param array<string, mixed> $security
     * @param array<string, mixed> $incoming schon mit neuer Ausführungsmenge
     * @param array<string, mixed> $resting
     */
    private function execute(State $state, array $venue, array $security, array $incoming, array $resting, int $count): void
    {
        $ledger = $this->boerse->wisim()->ledger();
        $price = (string)$resting['price'];
        $amount = Num::of($price)->multipliedBy($count);
        [$buyer, $seller] = $incoming['side'] === 'buy' ? [$incoming, $resting] : [$resting, $incoming];
        $fees = ['buy' => $this->fee($state, $buyer, $amount), 'sell' => $this->fee($state, $seller, $amount)];
        $asset = Securities::asset($security['id']);
        $id = Codec::uuid();
        $ledger->release($state, self::holdId($resting));
        $lines = [
            ['account' => $buyer['account'], 'asset' => $venue['currency'], 'amount' => $amount->plus($fees['buy'])->negated()],
            ['account' => $seller['account'], 'asset' => $venue['currency'], 'amount' => $amount->minus($fees['sell'])],
            ['account' => $seller['depot'], 'asset' => $asset, 'amount' => (string)(-$count)],
            ['account' => $buyer['depot'], 'asset' => $asset, 'amount' => (string)$count],
        ];
        // Ohne Gebührenkonto, etwa nach einer Umstellung, bleibt die Gebühr bei der Börse.
        $lines[] = ['account' => $venue['fee_account'] ?: $ledger->internal($state, $venue['entity_id'], 'result')->number, 'asset' => $venue['currency'], 'amount' => $fees['buy']->plus($fees['sell'])];
        $ledger->post($state, 'boerse:trade:' . $id, $lines, [
            'kind' => 'securities', 'text' => "{$count} {$security['symbol']} zu " . \str_replace('.', ',', Num::fixed($price, $this->boerse->venue()->decimals($state))), 'actor' => 'Börse',
            'meta' => ['trade' => $id, 'security' => $security['id']],
            // Beide Seiten sind geprüft: der neue Auftrag gerade eben, der wartende durch seine Vormerkung.
            'force' => true,
        ]);
        $this->node->db->insert('boerse_trade', [
            'id' => $id, 'state_id' => $state->id, 'security_id' => $security['id'], 'price' => $price, 'quantity' => $count, 'amount' => Num::plain($amount), 'buy_fee' => Num::plain($fees['buy']), 'sell_fee' => Num::plain($fees['sell']),
            'buy_order' => $buyer['id'], 'sell_order' => $seller['id'], 'buyer_id' => $buyer['client_id'], 'seller_id' => $seller['client_id'], 'at' => $this->node->clock->now(),
        ]);
        $resting['filled'] = (int)$resting['filled'] + $count;
        $this->node->db->update('boerse_order', ['filled' => $resting['filled']], ['id' => $resting['id']]);
        $this->node->db->update('boerse_order', ['filled' => $incoming['filled']], ['id' => $incoming['id']]);
        if ($resting['filled'] === (int)$resting['quantity']) {
            $this->close($resting, 'filled');
        } else {
            try {
                $this->hold($state, $venue, $security, $resting);
            } catch (ProtocolError) {
                // Etwa weil die Bank inzwischen den Überziehungsrahmen gesenkt hat.
                $this->close($resting, 'cancelled', 'Der Rest war nicht mehr gedeckt.');
            }
        }
        $this->boerse->securities()->recordPrice($state, $security['id'], $price, $count, Num::plain($amount));

        $money = $this->boerse->venue()->money($state, Num::plain($amount));
        foreach ([['buy', $buyer], ['sell', $seller]] as [$side, $order]) {
            $this->node->stream()->add($state, 'exchange.trade', [$order['client_id']], [
                'trade' => $id, 'order' => $order['id'], 'side' => $side, 'security' => $security['id'], 'symbol' => $security['symbol'], 'quantity' => $count, 'price' => $this->boerse->venue()->money($state, $price), 'amount' => $money,
                'fee' => $this->boerse->venue()->money($state, Num::plain($fees[$side])), 'filled' => (int)$order['filled'], 'of' => (int)$order['quantity'],
            ]);
        }
        // Wer gerade handelt, sieht das Ergebnis selbst. Der andere bekommt eine Nachricht.
        $this->boerse->wisim()->tell($resting['client_id'], 'boerse.trade', ($resting['side'] === 'buy' ? 'Gekauft: ' : 'Verkauft: ') . "{$count} {$security['symbol']}", 'Zum Preis von ' . \MuLink\Ui\CaseForm::number(Num::fixed($price, $this->boerse->venue()->decimals($state)), 2) . " {$money['currency']} je Stück.", 'boerse/auftraege', 'boerse');
    }

    /** @param array<string, mixed> $order */
    private function close(array $order, string $status, string $reason = ''): void
    {
        $this->node->db->update('boerse_order', ['status' => $status, 'reason' => $reason, 'closed_at' => $this->node->clock->now()], ['id' => $order['id']]);
    }

    /** Streicht den offenen Rest eines Auftrags. Schon Ausgeführtes bleibt. */
    public function cancel(State $state, Actor $actor, string $id): void
    {
        $order = $this->find($state, $id) ?? throw UserError::notFound('Der Auftrag');
        $this->node->authority()->require($actor, $order['client_id'], 'boerse.trade');
        if (!$this->end($state, $order, 'cancelled', 'Gestrichen (' . $actor->label . ')')) {
            throw new UserError('Dieser Auftrag ist schon erledigt.');
        }
    }

    /** @param array<string, mixed> $order */
    private function end(State $state, array $order, string $status, string $reason): bool
    {
        return $this->node->db->transaction(function () use ($state, $order, $status, $reason): bool {
            $this->boerse->securities()->lock($order['security_id']);
            $now = $this->find($state, $order['id']);
            if (($now['status'] ?? '') !== 'open') {
                return false;
            }
            $this->boerse->wisim()->ledger()->release($state, self::holdId($order));
            $this->close($order, $status, \mb_substr($reason, 0, 250));
            $this->node->defer(fn () => $this->boerse->abroad()->report($state, [$order['id']]));

            return true;
        });
    }

    /** Streicht alle offenen Aufträge zu einem Wertpapier. */
    public function cancelAll(State $state, string $securityId, string $reason): void
    {
        foreach ($this->node->db->all("SELECT * FROM {boerse_order} WHERE security_id = ? AND status = 'open' ORDER BY sort", [$securityId]) as $order) {
            if ($this->end($state, $order, 'cancelled', $reason)) {
                $this->boerse->wisim()->tell($order['client_id'], 'boerse.trade', 'Auftrag gestrichen', $reason, 'boerse/auftraege', 'boerse');
            }
        }
    }

    public function expire(State $state): void
    {
        foreach ($this->node->db->all("SELECT * FROM {boerse_order} WHERE state_id = ? AND status = 'open' AND valid_until IS NOT NULL AND valid_until <= ? ORDER BY sort LIMIT 500", [$state->id, $this->node->clock->now()]) as $order) {
            $this->end($state, $order, 'expired', self::EXPIRED);
        }
    }

    // Auskunft

    /** Orderbuch, je Preis zusammengefasst. @return list<array{price: string, quantity: int, orders: int}> bester Preis zuerst */
    public function book(string $securityId, string $side, int $levels = 8): array
    {
        return \array_map(static fn (array $r): array => ['price' => $r['price'], 'quantity' => (int)$r['quantity'], 'orders' => (int)$r['orders']], $this->node->db->all(
            "SELECT price, price_units, SUM(quantity - filled) AS quantity, COUNT(*) AS orders FROM {boerse_order} WHERE security_id = ? AND status = 'open' AND side = ? AND (valid_until IS NULL OR valid_until > ?) GROUP BY price, price_units ORDER BY price_units " . ($side === 'buy' ? 'DESC' : 'ASC') . " LIMIT {$levels}",
            [$securityId, $side, $this->node->clock->now()]
        ));
    }

    /** Aufträge mit Angaben zum Wertpapier. @param list<string> $clients @return list<array<string, mixed>> */
    public function list(State $state, array $clients, ?bool $open = null, int $limit = 50, int $offset = 0): array
    {
        return $clients === [] ? [] : $this->node->db->all(
            'SELECT o.*, s.symbol, s.name AS security_name FROM {boerse_order} o JOIN {boerse_security} s ON s.id = o.security_id WHERE o.state_id = ? AND o.client_id IN (' . \implode(',', \array_fill(0, \count($clients), '?')) . ')'
            . ($open === null ? '' : ' AND o.status ' . ($open ? '=' : '<>') . " 'open'") . " ORDER BY o.sort DESC LIMIT {$limit} OFFSET {$offset}",
            [$state->id, ...$clients]
        );
    }

    /** Letzte Abschlüsse eines Wertpapiers, ohne Namen. @return list<array<string, mixed>> */
    public function trades(string $securityId, int $limit = 20): array
    {
        return $this->node->db->all("SELECT id, price, quantity, amount, at FROM {boerse_trade} WHERE security_id = ? ORDER BY sort DESC LIMIT {$limit}", [$securityId]);
    }

    /** Summe der Abschlüsse je Auftrag, ohne Gebühren. @param list<string> $orderIds @return array<string, string> */
    public function turnover(array $orderIds): array
    {
        $sums = [];
        foreach (\array_chunk($orderIds, 400) as $part) {
            $marks = \implode(',', \array_fill(0, \count($part), '?'));
            foreach ($this->node->db->all("SELECT buy_order AS id, amount FROM {boerse_trade} WHERE buy_order IN ({$marks}) UNION ALL SELECT sell_order AS id, amount FROM {boerse_trade} WHERE sell_order IN ({$marks})", [...$part, ...$part]) as $row) {
                $sums[$row['id']] = Num::plain(Num::of($sums[$row['id']] ?? '0')->plus(Num::of($row['amount'])));
            }
        }

        return $sums;
    }

    /** Abschlüsse zu einem Auftrag, älteste zuerst. @return list<array<string, mixed>> */
    public function fills(string $orderId, int $limit = 1000, int $offset = 0): array
    {
        return $this->node->db->all('SELECT id, price, quantity, amount, CASE WHEN buy_order = ? THEN buy_fee ELSE sell_fee END AS fee, at FROM {boerse_trade} WHERE buy_order = ? OR sell_order = ? ORDER BY sort LIMIT ' . $limit . ' OFFSET ' . $offset, [$orderId, $orderId, $orderId]);
    }

    public function countFills(string $orderId): int
    {
        return (int)$this->node->db->value('SELECT COUNT(*) FROM {boerse_trade} WHERE buy_order = ? OR sell_order = ?', [$orderId, $orderId]);
    }
}
