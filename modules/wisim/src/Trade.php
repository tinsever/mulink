<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Der Vorgang `trade.order`: Bestellung, Angebot, Versand in Teilen, Eingang, Reklamation.
 *
 * Mengen einer Position ergeben sich immer aus den Einträgen des Protokolls. Deshalb kommen beide Seiten zum selben
 * Ergebnis, auch wenn nur eine ein Lager führt.
 */
final class Trade
{
    /** So lange kann der Käufer nach vollständigem Eingang reklamieren, bevor sich die Bestellung von selbst schließt. */
    private const CLAIM_DAYS = 3;

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function register(): void
    {
        $this->node->cases()->prepare('trade.order', $this->prepare(...));
        $this->node->cases()->guard('trade.order', $this->guard(...));
        $this->node->cases()->effect('trade.order', $this->effect(...));
        $this->wisim->task('order-complete', $this->completeSoon(...));
    }

    // Rechnen

    /** Zeilenbetrag: Menge mal Preis, kaufmännisch gerundet. @param array<string, mixed> $item */
    public static function net(array $item, int $decimals): BigDecimal
    {
        return Num::round(Num::of($item['quantity'])->multipliedBy(Num::of($item['unitPrice']['amount'])), $decimals);
    }

    /** Summe der Zeilen oder null, solange ein Preis fehlt. @param list<array<string, mixed>> $items */
    public static function total(array $items, int $decimals): ?array
    {
        $sum = BigDecimal::zero();
        foreach ($items as $item) {
            if (!\is_array($item['unitPrice'] ?? null)) {
                return null;
            }
            $sum = $sum->plus(self::net($item, $decimals));
        }

        return $items === [] ? null : Money::of(Money::asset($items[0]['unitPrice']), $sum, $decimals);
    }

    /** Kurzer Titel, etwa „Bestellung: Bier und 2 weitere“. @param list<array<string, mixed>> $items */
    public static function title(string $prefix, array $items): string
    {
        $first = (string)($items[0]['name'] ?? '');

        return $prefix . ': ' . $first . (\count($items) > 1 ? ' und ' . (\count($items) - 1) . (\count($items) === 2 ? ' weitere Position' : ' weitere') : '');
    }

    /**
     * Bestellt. Preise und Summen ergänzt die Vorbereitung.
     *
     * @param list<array<string, mixed>> $items Positionen nach `trade.order`
     * @param array{requestedDelivery?: string, partialDelivery?: bool, deliverTo?: string, remarks?: string, step?: string, title?: string} $options
     */
    public function place(State $state, Actor $actor, string $buyerId, string $sellerId, array $items, array $options = []): CaseFile
    {
        if ($buyerId === $sellerId) {
            throw new UserError('Käufer und Verkäufer sind gleich.', 'seller');
        }
        $data = ['items' => $items] + \array_intersect_key($options, ['requestedDelivery' => 1, 'partialDelivery' => 1, 'deliverTo' => 1, 'remarks' => 1]);

        return $this->node->cases()->open($state, $actor, 'trade.order', $buyerId, ['buyer' => [$buyerId], 'seller' => [$sellerId]], $data, [
            'title' => $options['title'] ?? self::title('Bestellung', $items),
        ] + (isset($options['step']) ? ['step' => $options['step']] : []));
    }

    /**
     * Stand jeder Position aus den Einträgen des Protokolls.
     *
     * ordered bestellt, shipped versandt, received eingegangen, missing beim Eingang gefehlt, transit unterwegs,
     * replace als Ersatz zugesagt, refunded erstattet, open noch zu liefern.
     *
     * @param int|null $before nur Einträge vor dieser Nummer
     * @return array<int, array{item: array<string, mixed>, ordered: string, shipped: string, received: string, missing: string, transit: string, replace: string, refunded: string, open: string}>
     */
    public function lines(State $state, CaseFile $case, ?int $before = null): array
    {
        $lines = [];
        foreach ($case->value('items', []) as $i => $item) {
            $lines[$i + 1] = ['item' => $item, 'ordered' => Num::of($item['quantity'])] + \array_fill_keys(['shipped', 'received', 'missing', 'transit', 'replace', 'refunded'], BigDecimal::zero());
        }
        $notes = [];
        $claimed = [];
        foreach ($this->entries($state, $case, $before) as $entry) {
            $data = $entry['data'];
            if ($entry['action'] === 'ship') {
                foreach (\array_intersect_key(self::quantities($data['shipped']), $lines) as $position => $quantity) {
                    $notes[$data['deliveryNote']][$position] = Num::of($notes[$data['deliveryNote']][$position] ?? '0')->plus($quantity);
                    $lines[$position]['shipped'] = $lines[$position]['shipped']->plus($quantity);
                }
            } elseif ($entry['action'] === 'receive') {
                $received = self::quantities($data['received']);
                foreach ($notes[$data['deliveryNote']] ?? [] as $position => $quantity) {
                    $got = Num::of($received[$position] ?? '0');
                    $lines[$position]['received'] = $lines[$position]['received']->plus($got);
                    $lines[$position]['missing'] = $lines[$position]['missing']->plus($quantity->minus($got));
                }
                unset($notes[$data['deliveryNote']]);
            } elseif ($entry['action'] === 'claim') {
                $claimed = \array_intersect_key(self::quantities($data['claimed'] ?? []), $lines);
            } elseif ($entry['action'] === 'resolve' && \in_array($data['resolution'], ['replacement', 'refund'], true)) {
                foreach ($claimed as $position => $quantity) {
                    $field = $data['resolution'] === 'replacement' ? 'replace' : 'refunded';
                    $lines[$position][$field] = $lines[$position][$field]->plus($quantity);
                }
            }
        }
        foreach ($notes as $rows) {
            foreach ($rows as $position => $quantity) {
                $lines[$position]['transit'] = $lines[$position]['transit']->plus($quantity);
            }
        }

        return \array_map(static function (array $line): array {
            $line['open'] = Num::max($line['ordered']->plus($line['replace'])->plus($line['missing'])->minus($line['shipped']), BigDecimal::zero());

            return \array_map(static fn (mixed $v): mixed => $v instanceof BigDecimal ? Num::plain($v) : $v, $line);
        }, $lines);
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function entries(State $state, CaseFile $case, ?int $before): \Generator
    {
        foreach ($this->node->cases()->eachEntry($state, $case->id, ['ship', 'receive', 'claim', 'resolve']) as $entry) {
            if ($before === null || (int)$entry['seq'] < $before) {
                yield $entry;
            }
        }
    }

    /** @param list<array{position: int, quantity: string}> $rows @return array<int, BigDecimal> je Position */
    private static function quantities(array $rows): array
    {
        $sum = [];
        foreach ($rows as $row) {
            $sum[$row['position']] = Num::of($sum[$row['position']] ?? '0')->plus(Num::of($row['quantity']));
        }

        return $sum;
    }

    /** Mengen je vorhandener Position mit mehr als null. @param list<array{position: int, quantity: string}> $rows @return array<int, BigDecimal> */
    private static function moved(CaseFile $case, array $rows): array
    {
        $items = $case->value('items', []);

        return \array_filter(self::quantities($rows), static fn (BigDecimal $q, int $position): bool => $q->isPositive() && isset($items[$position - 1]), \ARRAY_FILTER_USE_BOTH);
    }

    /** Lieferscheine. @param int|null $before nur Einträge vor dieser Nummer @return array<string, array{note: string, seq: int, at: int, shipped: array<int, string>, received: array<int, string>|null, data: array<string, mixed>, receipt: array<string, mixed>|null}> */
    public function deliveries(State $state, CaseFile $case, ?int $before = null): array
    {
        $deliveries = [];
        foreach ($this->entries($state, $case, $before) as $entry) {
            $note = $entry['data']['deliveryNote'] ?? '';
            if ($entry['action'] === 'ship') {
                $deliveries[$note] = ['note' => $note, 'seq' => (int)$entry['seq'], 'at' => (int)$entry['at'], 'shipped' => \array_map(Num::plain(...), self::quantities($entry['data']['shipped'])), 'received' => null, 'data' => $entry['data'], 'receipt' => null];
            } elseif ($entry['action'] === 'receive' && isset($deliveries[$note])) {
                $deliveries[$note]['received'] = \array_map(Num::plain(...), self::quantities($entry['data']['received']));
                $deliveries[$note]['receipt'] = $entry['data'] + ['at' => (int)$entry['at']];
            }
        }

        return $deliveries;
    }

    /** Alles geliefert, eingegangen und nichts offen. */
    public function isFulfilled(State $state, CaseFile $case): bool
    {
        foreach ($this->lines($state, $case) as $line) {
            if ($line['open'] !== '0' || $line['transit'] !== '0') {
                return false;
            }
        }

        return true;
    }

    // Vorbereitung eigener Schritte

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private function prepare(State $state, ?CaseFile $case, array $step): array
    {
        $data = $step['data'];
        switch ($step['action']) {
            case 'open':
                $data = $this->totals($state, $data);
                $this->wisim->customs()->assertAllowed($state, [$step['parties']['buyer'][0], $step['parties']['seller'][0]], $this->categories($state, $data['items'], $step['parties']['seller'][0]));

                return $data;
            case 'quote':
                return $this->totals($state, $data);
            case 'ship':
                $lines = $this->lines($state, $case);
                if (!isset($data['shipped'])) {
                    $data['shipped'] = [];
                    foreach ($lines as $position => $line) {
                        if ($line['open'] !== '0') {
                            $data['shipped'][] = ['position' => $position, 'quantity' => $line['open']];
                        }
                    }
                }
                if (($data['deliveryNote'] ?? '') === '') {
                    $data['deliveryNote'] = 'LS-' . \str_pad((string)$this->wisim->counter($state, 'delivery'), 5, '0', \STR_PAD_LEFT);
                }
                break;
            case 'receive':
                $open = \array_filter($this->deliveries($state, $case), static fn (array $d): bool => $d['received'] === null);
                if (($data['deliveryNote'] ?? '') === '') {
                    $data['deliveryNote'] = \array_key_first($open) ?? '';
                }
                if (!isset($data['received']) && isset($open[$data['deliveryNote']])) {
                    foreach ($open[$data['deliveryNote']]['shipped'] as $position => $quantity) {
                        $data['received'][] = ['position' => $position, 'quantity' => $quantity];
                    }
                }
                break;
        }

        return $data;
    }

    /** Ergänzt Nachkommastellen und Summe. @param array<string, mixed> $data @return array<string, mixed> */
    private function totals(State $state, array $data): array
    {
        if (!\is_array($data['items'] ?? null) || $data['items'] === []) {
            throw new UserError('Bitte gib mindestens eine Position an.', 'items');
        }
        $price = \array_values(\array_filter(\array_column($data['items'], 'unitPrice'), \is_array(...)))[0] ?? null;
        unset($data['netTotal'], $data['decimals']);
        if ($price !== null) {
            $data['decimals'] = $this->wisim->currencies()->decimals($state, Money::asset($price));
            $total = self::total($data['items'], $data['decimals']);
            if ($total !== null) {
                $data['netTotal'] = $total;
            }
        }

        return $data;
    }

    // Prüfung durch den Verkäufer

    /** @param array<string, mixed> $step */
    private function guard(State $state, ?CaseFile $case, array $step): void
    {
        $data = $step['data'];
        switch ($step['action']) {
            case 'open':
                $seller = $step['parties']['seller'][0];
                self::checkItems($data);
                foreach ($data['items'] as $i => $item) {
                    $offer = $this->offered($state, $item, $seller['id']);
                    if ($offer !== null && Goods::contradicts($item, $offer)) {
                        throw new ProtocolError('invalid_data', 'Position ' . ($i + 1) . ": Das genannte Angebot gilt für {$offer['name']}, nicht für diese Ware.", ['field' => 'items']);
                    }
                }
                $this->wisim->customs()->assertAllowed($state, [$step['parties']['buyer'][0], $seller], $this->categories($state, $data['items'], $seller), true);
                break;
            case 'quote':
                // Ohne `decimals` rundet das Angebot wie die Bestellung.
                self::checkItems($data + ['decimals' => $case->value('decimals', 2)]);
                break;
            case 'accept':
                $until = $case->value('validUntil');
                if (\is_string($until) && $until < $this->wisim->depth()->day($this->node->clock->now())) {
                    throw new ProtocolError('invalid_transition', 'Dieses Angebot ist abgelaufen. Bitte den Verkäufer um ein neues.');
                }
                break;
            case 'complete':
                $open = \array_filter($this->deliveries($state, $case), fn (array $d): bool => $d['received'] === null && $d['at'] > $this->node->clock->now() - 14 * 86400);
                if ($open !== []) {
                    throw new ProtocolError('invalid_transition', 'Der Eingang zu Lieferschein ' . \implode(', ', \array_keys($open)) . ' ist noch nicht bestätigt.');
                }
                break;
            default:
                $this->checkMovement($state, $case, $step['action'], $data, $case->status);
        }
    }

    /**
     * Regeln für Versand, Eingang und Reklamation. Der Verkäufer prüft sie, bevor er den Schritt aufnimmt, der Käufer, bevor
     * er aus dem Eintrag Ware oder Zoll bucht.
     *
     * @param array<string, mixed> $data
     * @param string $status Stand vor dem Schritt
     * @param int|null $before nur Einträge vor dieser Nummer
     */
    private function checkMovement(State $state, CaseFile $case, string $action, array $data, string $status, ?int $before = null): void
    {
        switch ($action) {
            case 'ship':
                $this->checkShipment($state, $case, $data, $status, $before);
                break;
            case 'receive':
                $delivery = $this->deliveries($state, $case, $before)[$data['deliveryNote']] ?? null;
                if ($delivery === null) {
                    throw new ProtocolError('invalid_data', "Den Lieferschein {$data['deliveryNote']} gibt es bei dieser Bestellung nicht.", ['field' => 'deliveryNote']);
                }
                if ($delivery['received'] !== null) {
                    throw new ProtocolError('conflict', "Der Eingang zu Lieferschein {$data['deliveryNote']} ist schon bestätigt.", ['field' => 'deliveryNote']);
                }
                foreach (self::quantities($data['received']) as $position => $quantity) {
                    if ($quantity->isNegative()) {
                        throw new ProtocolError('invalid_data', "Position {$position}: Die Menge darf nicht negativ sein.", ['field' => 'received']);
                    }
                    if ($quantity->isGreaterThan(Num::of($delivery['shipped'][$position] ?? '0'))) {
                        throw new ProtocolError('invalid_data', "Position {$position}: Laut Lieferschein wurden nur " . Num::plain($delivery['shipped'][$position] ?? '0') . ' geliefert.', ['field' => 'received']);
                    }
                }
                break;
            case 'claim':
                $lines = $this->lines($state, $case, $before);
                foreach (self::quantities($data['claimed'] ?? []) as $position => $quantity) {
                    if ($quantity->isNegative() || $quantity->isGreaterThan(Num::of($lines[$position]['received'] ?? '0'))) {
                        throw new ProtocolError('invalid_data', "Position {$position}: So viel ist nicht eingegangen.", ['field' => 'claimed']);
                    }
                }
                break;
        }
    }

    /** @param array<string, mixed> $data */
    private static function checkItems(array $data): void
    {
        $assets = [];
        foreach ($data['items'] as $i => $item) {
            if (!Num::of($item['quantity'])->isPositive()) {
                throw new ProtocolError('invalid_data', 'Position ' . ($i + 1) . ': Die Menge muss größer als null sein.', ['field' => 'items']);
            }
            if (isset($item['unitPrice'])) {
                $assets[Money::asset($item['unitPrice'])] = true;
            }
        }
        if (\count($assets) > 1) {
            throw new ProtocolError('invalid_data', 'Alle Preise einer Bestellung brauchen dieselbe Währung.', ['field' => 'items']);
        }
        $total = self::total($data['items'], $data['decimals'] ?? 2);
        if (isset($data['netTotal']) && ($total === null || Money::asset($total) !== Money::asset($data['netTotal']) || !Num::of($total['amount'])->isEqualTo(Num::of($data['netTotal']['amount'])))) {
            throw new ProtocolError('invalid_data', $total === null ? 'Eine Summe ist erst möglich, wenn jede Position einen Preis hat.' : "Die Summe stimmt nicht. Richtig wären {$total['amount']} {$total['currency']}.", ['field' => 'netTotal']);
        }
    }

    /** @param array<string, mixed> $data */
    private function checkShipment(State $state, CaseFile $case, array $data, string $status, ?int $before): void
    {
        $lines = $this->lines($state, $case, $before);
        if (isset($this->deliveries($state, $case, $before)[$data['deliveryNote']])) {
            throw new ProtocolError('conflict', "Den Lieferschein {$data['deliveryNote']} gibt es schon.", ['field' => 'deliveryNote']);
        }
        $shipped = self::quantities($data['shipped']);
        foreach ($data['shipped'] as $row) {
            $position = $row['position'];
            if (!isset($lines[$position])) {
                throw new ProtocolError('invalid_data', "Position {$position} gibt es nicht.", ['field' => 'shipped']);
            }
            if (!Num::of($row['quantity'])->isPositive()) {
                throw new ProtocolError('invalid_data', "Position {$position}: Die Menge muss größer als null sein.", ['field' => 'shipped']);
            }
        }
        foreach ($shipped as $position => $quantity) {
            if ($quantity->isGreaterThan(Num::of($lines[$position]['open']))) {
                throw new ProtocolError('invalid_data', "Position {$position}: Offen sind nur noch {$lines[$position]['open']}.", ['field' => 'shipped']);
            }
        }
        if ($case->value('partialDelivery', true) === false && $status === 'confirmed') {
            foreach ($lines as $position => $line) {
                if (!Num::of($shipped[$position] ?? '0')->isEqualTo(Num::of($line['open']))) {
                    throw new ProtocolError('invalid_data', 'Der Käufer hat Teillieferungen ausgeschlossen. Bitte liefere alles zusammen.', ['field' => 'shipped']);
                }
            }
        }
    }

    // Folgen

    /** @param array<string, mixed> $entry */
    private function effect(State $state, CaseFile $case, array $entry): void
    {
        $sells = $case->party('seller')['state'] === $state->id;
        $buys = $case->party('buyer')['state'] === $state->id;
        $data = $entry['data'];
        if (!$case->isHost) {
            $this->checkMovement($state, $case, $entry['action'], $data, $entry['previousStatus'], (int)$entry['seq']);
        }
        switch ($entry['action']) {
            case 'accept':
            case 'confirm':
                if ($sells) {
                    $this->reserve($state, $case);
                }
                break;
            case 'ship':
                if ($sells) {
                    $this->shipped($state, $case, $entry);
                }
                break;
            case 'receive':
                $this->received($state, $case, $entry, $sells, $buys);
                if (($sells || $buys) && $this->isFulfilled($state, $case)) {
                    $this->wisim->soon($state, 'order-complete', ['case' => $case->id], $this->fast($state, $case, $buys) ? 1 : self::CLAIM_DAYS * 86400);
                }
                break;
            case 'resolve':
                if ($buys && \in_array($data['resolution'], ['replacement', 'refund'], true)) {
                    $this->writeOff($state, $case, $entry);
                }
                if ($sells && $data['resolution'] === 'replacement') {
                    $this->reserve($state, $case);
                }
                break;
            case 'refuse':
            case 'cancel':
            case 'complete':
                if ($sells) {
                    $this->wisim->stock()->release($state, $case->id);
                }
                break;
        }
    }

    /** Wer den Eingang selbst bucht, reklamiert auch nicht. */
    private function fast(State $state, CaseFile $case, bool $buys): bool
    {
        return $buys && ($this->wisim->companies()->activePolicy($state, $case->partyId('buyer'))['receive'] ?? false);
    }

    /** Eigenes Angebot, das eine Position nennt. @param array<string, mixed> $item @return array<string, mixed>|null */
    private function offered(State $state, array $item, string $sellerId): ?array
    {
        $offer = \is_string($item['offer'] ?? null) && $item['offer'] !== '' ? $this->wisim->market()->find($state, $item['offer']) : null;

        return $offer !== null && $offer['seller_id'] === $sellerId ? $offer : null;
    }

    /**
     * Was der eigene Katalog über eine Position sagt. Verkauft jemand aus diesem Staat, zählt das eigene Angebot: Der Käufer
     * bestimmt nicht, welche Ware das Lager verlässt.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null Zeile des Katalogs
     */
    public function catalogued(State $state, array $item, string $sellerId): ?array
    {
        $offer = $this->offered($state, $item, $sellerId);

        return $offer !== null ? $this->wisim->goods()->find($state, $offer['good_id']) : $this->wisim->goods()->lookup($state, $item, Entity::stateOf($sellerId));
    }

    /**
     * Positionen für die Prüfung von Sanktionen, mit der angegebenen und der eigenen Warengruppe.
     *
     * @param list<array<string, mixed>> $items
     * @param array{id: string} $seller
     * @return list<array<string, mixed>>
     */
    private function categories(State $state, array $items, array $seller): array
    {
        $own = [];
        foreach ($items as $item) {
            $good = isset($item['name'], $item['unit']) ? $this->catalogued($state, $item, $seller['id']) : null;
            if ($good !== null) {
                $own[] = ['category' => $good['category']] + $item;
            }
        }

        return [...$items, ...$own];
    }

    /** Ware einer Position im eigenen Katalog. */
    public function good(State $state, CaseFile $case, int $position): string
    {
        $item = $case->value('items')[$position - 1];

        return $this->catalogued($state, $item, $case->partyId('seller'))['id'] ?? $this->wisim->goods()->fromItem($state, $item, $case->party('seller')['state']);
    }

    /** Ist eine Position ein Dienst ohne Lagerbestand? Bei eigenen Verkäufen entscheidet der eigene Katalog. @param array<string, mixed> $item */
    public function isService(State $state, CaseFile $case, array $item): bool
    {
        $good = $case->party('seller')['state'] === $state->id ? $this->catalogued($state, $item, $case->partyId('seller')) : null;

        return $good !== null ? (bool)$good['service'] : ($item['service'] ?? false) === true;
    }

    /** Warengruppe einer Position. Kennt der eigene Katalog die Ware, gilt seine Angabe. @param array<string, mixed> $item */
    private function category(State $state, CaseFile $case, array $item): string
    {
        return $this->catalogued($state, $item, $case->partyId('seller'))['category'] ?? $item['category'] ?? 'other';
    }

    /** Merkt die offenen Mengen im Lager des Verkäufers vor, soweit vorhanden. */
    public function reserve(State $state, CaseFile $case): void
    {
        if (!$this->wisim->depth()->has($state, 'stock')) {
            return;
        }
        $wanted = [];
        foreach ($this->lines($state, $case) as $position => $line) {
            if (!$this->isService($state, $case, $line['item'])) {
                $good = $this->good($state, $case, $position);
                $wanted[$good] = Num::of($wanted[$good] ?? '0')->plus(Num::of($line['open']));
            }
        }
        $seller = $case->partyId('seller');
        $this->wisim->stock()->lock($state, \array_map(static fn (string $g): array => [$seller, $g], \array_keys($wanted)));
        foreach ($wanted as $good => $quantity) {
            $this->wisim->stock()->reserve($state, $case->id, $seller, $good, $quantity);
        }
    }

    /** @param array<string, mixed> $entry */
    private function shipped(State $state, CaseFile $case, array $entry): void
    {
        $seller = $case->partyId('seller');
        $partner = $case->party('buyer')['state'];
        $items = $case->value('items');
        $quantities = self::moved($case, $entry['data']['shipped']);
        if ($partner !== $state->id) {
            $this->duties($state, $case, $quantities, $partner, 'export', $seller, 'ship:' . $entry['seq'], $this->priced($state, $case));
        }
        if (!$this->wisim->depth()->has($state, 'stock')) {
            return;
        }
        $goods = [];
        foreach (\array_keys($quantities) as $position) {
            if (!$this->isService($state, $case, $items[$position - 1])) {
                $goods[$position] = $this->good($state, $case, $position);
            }
        }
        $this->wisim->stock()->lock($state, \array_map(static fn (string $g): array => [$seller, $g], \array_values($goods)));
        foreach ($goods as $position => $good) {
            $this->wisim->stock()->move($state, "order:{$case->id}:ship:{$entry['seq']}:{$position}", $seller, $good, $quantities[$position]->negated(), [
                'kind' => 'sale', 'text' => 'An: ' . $case->party('buyer')['name'] . ', Lieferschein ' . $entry['data']['deliveryNote'], 'case' => $case->id, 'actor' => $entry['actor']['name'], 'reservation' => $case->id,
            ]);
        }
    }

    /** @param array<string, mixed> $entry */
    private function received(State $state, CaseFile $case, array $entry, bool $sells, bool $buys): void
    {
        $items = $case->value('items');
        $quantities = self::moved($case, $entry['data']['received']);
        $buyer = $case->partyId('buyer');
        $seller = $case->partyId('seller');
        $goods = [];
        foreach (\array_keys($quantities) as $position) {
            $goods[$position] = $this->good($state, $case, $position);
        }
        $priced = $this->priced($state, $case);
        if ($buys && !$sells) {
            $this->duties($state, $case, $quantities, $case->party('seller')['state'], 'import', $buyer, 'receive:' . $entry['seq'], $priced);
            $this->reportUnpriced($state, $case, \array_diff_key($quantities, $priced));
        }
        $this->countSales($state, $case, $entry, $quantities, $priced);
        if ($buys && $this->wisim->depth()->has($state, 'stock')) {
            $stocked = \array_filter($goods, fn (int $position): bool => !$this->isService($state, $case, $items[$position - 1]), \ARRAY_FILTER_USE_KEY);
            if ($sells) {
                // Im eigenen Staat kommt nur an, was beim Versand ein Lager verlassen hat. Damals führte er vielleicht noch keines.
                $shipment = $this->deliveries($state, $case)[$entry['data']['deliveryNote']]['seq'] ?? 0;
                $stocked = \array_filter($stocked, fn (int $position): bool => $this->wisim->stock()->has($state, "order:{$case->id}:ship:{$shipment}:{$position}"), \ARRAY_FILTER_USE_KEY);
            }
            $this->wisim->stock()->lock($state, \array_map(static fn (string $g): array => [$buyer, $g], \array_values($stocked)));
            foreach ($stocked as $position => $good) {
                $this->wisim->stock()->move($state, "order:{$case->id}:receive:{$entry['seq']}:{$position}", $buyer, $good, $quantities[$position], [
                    'kind' => 'purchase', 'text' => 'Von: ' . $case->party('seller')['name'] . ', Lieferschein ' . $entry['data']['deliveryNote'], 'case' => $case->id, 'actor' => $entry['actor']['name'],
                ]);
            }
        }
    }

    /**
     * Positionen mit Preis. Nennt die Bestellung keinen, gilt der aus einer Rechnung dazu.
     *
     * @param string $except Rechnung, die nicht zählt
     * @return array<int, array<string, mixed>> nach Position
     */
    private function priced(State $state, CaseFile $case, string $except = ''): array
    {
        $priced = $case->value('items', []);
        $priced = $priced === [] ? [] : \array_combine(\range(1, \count($priced)), $priced);
        $open = \array_filter($priced, static fn (array $item): bool => !isset($item['unitPrice']));
        foreach ($open === [] ? [] : $this->invoicesOf($state, $case) as $invoice) {
            foreach ($invoice->status === 'cancelled' || $invoice->id === $except ? [] : $invoice->value('items', []) as $billed) {
                foreach ($open as $position => $item) {
                    // Ohne Angabe der Position zählen Name und Einheit.
                    $same = isset($billed['position']) ? $billed['position'] === $position : \mb_strtolower(\trim((string)$billed['name'])) === \mb_strtolower(\trim((string)$item['name'])) && ($billed['unit'] ?? $item['unit']) === $item['unit'];
                    if ($same && \is_array($billed['unitPrice'] ?? null)) {
                        $priced[$position]['unitPrice'] = $billed['unitPrice'];
                        unset($open[$position]);
                    }
                }
            }
        }

        return \array_diff_key($priced, $open);
    }

    /** Eine Rechnung nennt den Preis für Ware, die schon unterwegs oder da ist. Jetzt lassen sich Zoll und Umsatz nachholen. */
    public function invoiced(State $state, CaseFile $case, string $invoiceId): void
    {
        $new = \array_diff_key($this->priced($state, $case), $this->priced($state, $case, $invoiceId));
        $sells = $case->party('seller')['state'] === $state->id;
        $buys = $case->party('buyer')['state'] === $state->id;
        foreach ($new === [] ? [] : $this->node->cases()->eachEntry($state, $case->id, ['ship', 'receive']) as $entry) {
            if ($entry['action'] === 'ship' && $sells && !$buys) {
                $this->duties($state, $case, \array_intersect_key(self::moved($case, $entry['data']['shipped']), $new), $case->party('buyer')['state'], 'export', $case->partyId('seller'), 'ship:' . $entry['seq'], $new);
            } elseif ($entry['action'] === 'receive') {
                $quantities = \array_intersect_key(self::moved($case, $entry['data']['received']), $new);
                if ($buys && !$sells) {
                    $this->duties($state, $case, $quantities, $case->party('seller')['state'], 'import', $case->partyId('buyer'), 'receive:' . $entry['seq'], $new);
                }
                $this->countSales($state, $case, $entry, $quantities, $new);
            }
        }
    }

    /** Ware ist im Land, und niemand hat einen Wert genannt. Den Zoll kann dann nur eine Person klären. @param array<int, BigDecimal> $quantities */
    private function reportUnpriced(State $state, CaseFile $case, array $quantities): void
    {
        foreach (\array_keys($quantities) as $position) {
            $category = $this->category($state, $case, $case->value('items')[$position - 1]);
            if (Num::of($this->wisim->customs()->rate($state, 'import', $category, $case->party('seller')['state']))->isPositive() || ($this->wisim->depth()->setting($state, 'importTax') && Num::of($this->wisim->customs()->rate($state, 'vat', $category))->isPositive())) {
                $this->wisim->tellBank($state, $state->entityId(), 'wisim.customs', 'Einfuhr ohne Preis', "{$case->party('buyer')['name']} hat Ware aus einem anderen Staat bekommen ({$case->title}). Weder die Bestellung noch eine Rechnung nennt einen Preis. Zoll fällt an, sobald eine Rechnung zu dieser Bestellung kommt.", 'wirtschaft/bestellungen/' . $case->id);

                return;
            }
        }
    }

    /** @param array<string, mixed> $entry Eintrag `receive` @param array<int, BigDecimal> $quantities @param array<int, array<string, mixed>> $priced */
    private function countSales(State $state, CaseFile $case, array $entry, array $quantities, array $priced): void
    {
        $sells = $case->party('seller')['state'] === $state->id;
        $buys = $case->party('buyer')['state'] === $state->id;
        foreach (\array_intersect_key($quantities, $priced) as $position => $quantity) {
            $item = $priced[$position];
            $this->wisim->statistics()->sale($state, "order:{$case->id}:{$entry['seq']}:{$position}", [
                'kind' => $sells && $buys ? 'domestic' : ($sells ? 'export' : 'import'), 'seller' => $case->partyId('seller'), 'buyer' => $case->partyId('buyer'), 'good' => $this->good($state, $case, $position), 'category' => $this->category($state, $case, $item), 'quantity' => $quantity,
                'net' => self::net(['quantity' => $quantity] + $item, $case->value('decimals', 2)), 'asset' => Money::asset($item['unitPrice']), 'case' => $case->id,
            ]);
        }
    }

    /**
     * Zoll und Einfuhrumsatzsteuer, je Warengruppe zusammengefasst. Positionen, deren Preis erst eine Rechnung nennt, zählen
     * einzeln. So gibt es jede Abgabe nur einmal, egal ob Rechnung oder Ware zuerst da ist.
     *
     * @param array<int, BigDecimal> $quantities je Position
     * @param array<int, array<string, mixed>> $priced aus `priced()`
     */
    private function duties(State $state, CaseFile $case, array $quantities, string $partner, string $kind, string $payer, string $key, array $priced): void
    {
        $customs = $this->wisim->customs();
        $decimals = (int)$case->value('decimals', 2);
        $bases = [];
        foreach (\array_intersect_key($quantities, $priced) as $position => $quantity) {
            $item = $priced[$position];
            $category = $this->category($state, $case, $item);
            $own = isset($case->value('items')[$position - 1]['unitPrice']) ? $category : "{$category}:{$position}";
            $bases[$own] = [$category, Money::asset($item['unitPrice']), Num::of($bases[$own][2] ?? '0')->plus(self::net(['quantity' => $quantity] + $item, $decimals))];
        }
        foreach ($bases as $own => [$category, $asset, $base]) {
            $rate = $customs->rate($state, $kind, $category, $partner);
            $duty = Num::percent($base, $rate, $decimals);
            $levy = ['payer' => $payer, 'category' => $category, 'partner' => $partner, 'asset' => $asset, 'case' => $case->id, 'note' => $case->title];
            $customs->charge($state, "order:{$case->id}:{$key}:{$kind}:{$own}", ['kind' => $kind, 'base' => $base, 'rate' => $rate] + $levy);
            // Der Außenhandel verkauft alles weiter. Dort fällt die Umsatzsteuer dann einmal an.
            if ($kind === 'import' && $this->wisim->depth()->setting($state, 'importTax') && $payer !== ($this->wisim->nation()->data($state)['trader'] ?? '')) {
                $customs->charge($state, "order:{$case->id}:{$key}:vat:{$own}", ['kind' => 'import_vat', 'base' => $base->plus($duty), 'rate' => $customs->rate($state, 'vat', $category)] + $levy);
            }
        }
    }

    /** Mangelhafte Ware verlässt das Lager des Käufers, sobald Ersatz oder Erstattung zugesagt ist. @param array<string, mixed> $entry */
    private function writeOff(State $state, CaseFile $case, array $entry): void
    {
        if (!$this->wisim->depth()->has($state, 'stock')) {
            return;
        }
        $claimed = [];
        foreach ($this->node->cases()->eachEntry($state, $case->id, ['claim']) as $claim) {
            $claimed = $claim['data']['claimed'] ?? [];
        }
        $buyer = $case->partyId('buyer');
        foreach (self::moved($case, $claimed) as $position => $quantity) {
            if (!$this->isService($state, $case, $case->value('items')[$position - 1])) {
                $good = $this->good($state, $case, $position);
                $this->wisim->stock()->lock($state, [[$buyer, $good]]);
                $quantity = Num::min($quantity, Num::of($this->wisim->stock()->level($state, $buyer, $good)['available']));
                $this->wisim->stock()->move($state, "order:{$case->id}:claim:{$entry['seq']}:{$position}", $buyer, $good, $quantity->negated(), ['kind' => 'loss', 'text' => 'Reklamierte Ware ausgesondert', 'case' => $case->id]);
            }
        }
    }

    /** @param array<string, mixed> $p */
    private function completeSoon(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case === null || $case->status !== 'in_delivery' || $case->frozen !== null || !$this->isFulfilled($state, $case)) {
            return true;
        }
        if ($case->pending !== null) {
            return false;
        }
        $role = $case->party('seller')['state'] === $state->id ? 'seller' : 'buyer';
        try {
            $this->node->cases()->act($state, $case->id, Actor::system('Handel'), $case->partyId($role), 'complete', [], WiSim::stepId("complete:{$state->id}:{$case->id}:{$case->headSeq}"));
        } catch (UserError) {
            return false;
        }

        return true;
    }

    /**
     * Zugehörige Rechnungen, älteste zuerst. Es zählt das Feld `order`, ohne dieses der Verweis des Vorgangs.
     *
     * @return list<CaseFile>
     */
    public function invoicesOf(State $state, CaseFile $order): array
    {
        $ids = \array_column($this->node->db->all(
            "SELECT c.id FROM {case} c JOIN {case_party} p ON p.state_id = c.state_id AND p.case_id = c.id WHERE c.state_id = ? AND c.type = 'trade.invoice' AND p.role = 'issuer' AND p.entity_id = ? AND (c.related = ? OR c.record LIKE ?) ORDER BY c.opened_at, c.id",
            [$state->id, $order->partyId('seller'), $order->id, '%"order":"' . $order->id . '"%']
        ), 'id');
        $invoices = \array_map(fn (string $id): CaseFile => $this->node->cases()->get($state, $id), $ids);

        return \array_values(\array_filter($invoices, static fn (CaseFile $i): bool => ($i->value('order') ?? $i->related) === $order->id && $i->partyId('recipient') === $order->partyId('buyer') && $i->status !== '_rejected'));
    }

    /** Rechenfehler einer Bestellung oder eines Angebots, wie sie fremde Programme schicken könnten. @return list<string> */
    public function problems(CaseFile $case): array
    {
        try {
            self::checkItems($case->record);

            return [];
        } catch (ProtocolError $e) {
            return [$e->getMessage()];
        }
    }
}
