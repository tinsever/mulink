<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Crypto\KeyLog;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Events\Issuer;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Ui\CaseForm;

/**
 * Angebote eigener Verkäufer, ihre Preise und die Preislisten anderer Staaten aus dem Ereignis `trade.offer`.
 */
final class Market
{
    public const MODES = ['fixed' => 'Fester Preis', 'stock' => 'Nach Lagerreichweite'];

    /** Größte Preisänderung an einem Tag in Prozent */
    private const STEP = 5;

    /** So weit darf der Vorrat vom Ziel abweichen, bevor ein Preis mit Richtpreis darauf reagiert, als Anteil */
    private const CALM = 0.25;

    /** So viele Tage bleibt ein neuer Preis mit Richtpreis, wie er ist, denn der Absatz muss erst anlaufen */
    private const START = 5;

    /** Bis zu diesem Aufschlag auf den günstigsten Preis gelten Anbieter als gleich teuer */
    private const SAME_PRICE = '1.05';

    /** Verkäufe der letzten Tage, aus denen sich der Tagesabsatz ergibt */
    private const WINDOW = 14;

    /** Angebote eines Partners und aller Partner zusammen, die der Marktplatz zeigt */
    private const PER_STATE = 300;

    private const FOREIGN = 2000;

    /** So viele Byte lesen wir je Partner. */
    private const SHARE = 2097152;

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    // Eigene Angebote

    /** @param array{sellers?: list<string>, active?: bool, good?: string} $filter @return list<array<string, mixed>> mit Angaben der Ware und dem Bestand im Lager */
    public function offers(State $state, array $filter = []): array
    {
        $where = ['o.state_id = ?'];
        $params = [$state->id];
        if (isset($filter['sellers'])) {
            $where[] = $filter['sellers'] === [] ? '1 = 0' : 'o.seller_id IN (' . \implode(',', \array_fill(0, \count($filter['sellers']), '?')) . ')';
            \array_push($params, ...$filter['sellers']);
        }
        if (isset($filter['active'])) {
            $where[] = 'o.active = ' . ($filter['active'] ? 1 : 0);
        }
        if (isset($filter['good'])) {
            $where[] = 'o.good_id = ?';
            $params[] = $filter['good'];
        }

        return $this->node->db->all('SELECT o.*, g.name, g.unit, g.category, g.service, g.code, g.origin, s.quantity AS stock_quantity, s.reserved AS stock_reserved FROM {wisim_offer} o JOIN {wisim_good} g ON g.state_id = o.state_id AND g.id = o.good_id'
            . ' LEFT JOIN {wisim_stock} s ON s.state_id = o.state_id AND s.holder_id = o.seller_id AND s.good_id = o.good_id WHERE ' . \implode(' AND ', $where) . ' ORDER BY g.name, o.seller_id', $params);
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $id): ?array
    {
        return $this->node->db->one('SELECT o.*, g.name, g.unit, g.category, g.service, g.code, g.origin FROM {wisim_offer} o JOIN {wisim_good} g ON g.state_id = o.state_id AND g.id = o.good_id WHERE o.state_id = ? AND o.id = ?', [$state->id, $id]);
    }

    /**
     * Legt ein Angebot an oder ändert es. Je Verkäufer und Ware gibt es höchstens eines.
     *
     * @param array{price: string, asset: string, description?: string, minQuantity?: string, available?: string, deliveryDays?: int|null, mode?: string, priceMin?: string, priceMax?: string, priceBase?: string, targetDays?: int, export?: bool, active?: bool} $offer
     *        available: leer bedeutet unbegrenzt oder nach Lagerbestand, priceBase: Dorthin kehrt ein beweglicher Preis zurück, wenn Vorrat und Absatz zusammenpassen
     */
    public function save(State $state, string $sellerId, string $goodId, array $offer): string
    {
        $good = $this->wisim->goods()->get($state, $goodId);
        if (Entity::stateOf($sellerId) !== $state->id) {
            throw new UserError('Angebote macht nur, wer zu diesem Staat gehört.', 'seller');
        }
        if ($this->wisim->companies()->isDissolved($state, $sellerId)) {
            throw new UserError('Dieses Unternehmen ist aufgelöst und verkauft nichts mehr.', 'seller');
        }
        if (!Num::of($offer['price'])->isPositive() || Num::scale($offer['price']) > 4) {
            throw new UserError('Der Preis muss größer als null sein und darf höchstens vier Nachkommastellen haben.', 'price');
        }
        if (!Money::isCurrency($offer['asset'])) {
            throw new UserError('Bitte wähle eine Währung.', 'price');
        }
        foreach (['minQuantity' => 'Die Mindestmenge', 'available' => 'Die verfügbare Menge'] as $field => $title) {
            if (($offer[$field] ?? '') !== '' && Num::of($offer[$field])->isNegative()) {
                throw new UserError("{$title} darf nicht negativ sein.", $field);
            }
        }
        $mode = $offer['mode'] ?? 'fixed';
        if (!isset(self::MODES[$mode])) {
            throw new UserError('Bitte wähle, wie der Preis entsteht.', 'mode');
        }
        [$min, $max, $base] = [$offer['priceMin'] ?? '', $offer['priceMax'] ?? '', $offer['priceBase'] ?? ''];
        if ($mode === 'stock') {
            if ($min === '' || $max === '' || !Num::of($min)->isPositive() || Num::of($max)->isLessThan(Num::of($min))) {
                throw new UserError('Ein beweglicher Preis braucht eine untere und eine obere Grenze.', 'priceMin');
            }
            if ($good['service']) {
                throw new UserError('Dienste haben kein Lager. Bitte wähle einen festen Preis.', 'mode');
            }
            if ($base !== '' && (Num::of($base)->isLessThan(Num::of($min)) || Num::of($base)->isGreaterThan(Num::of($max)))) {
                throw new UserError('Der Richtpreis muss zwischen der unteren und der oberen Grenze liegen.', 'priceBase');
            }
        }
        $now = $this->node->clock->now();
        $key = ['state_id' => $state->id, 'seller_id' => $sellerId, 'good_id' => $goodId];
        $row = [
            'price' => Num::plain($offer['price']), 'asset' => $offer['asset'], 'description' => \mb_substr($offer['description'] ?? '', 0, 3000), 'min_quantity' => Num::plain($offer['minQuantity'] ?? '0'),
            'available' => ($offer['available'] ?? '') === '' ? null : Num::plain($offer['available']), 'delivery_days' => $offer['deliveryDays'] ?? null, 'mode' => $mode, 'price_min' => $min === '' ? null : Num::plain($min), 'price_max' => $max === '' ? null : Num::plain($max), 'price_base' => $base === '' ? null : Num::plain($base),
            'target_days' => \max(1, \min(365, $offer['targetDays'] ?? 14)), 'export' => $offer['export'] ?? true, 'active' => $offer['active'] ?? true, 'updated_at' => $now,
        ];

        return $this->node->db->transaction(function () use ($state, $key, $row, $now, $sellerId): string {
            if (!$this->node->db->insertIfMissing('wisim_offer', $key + ['id' => Codec::uuid(), 'created_at' => $now] + $row)) {
                $this->node->db->update('wisim_offer', $row, $key);
            }
            $id = (string)$this->node->db->value('SELECT id FROM {wisim_offer} WHERE state_id = ? AND seller_id = ? AND good_id = ?', \array_values($key));
            $this->remember($state, $this->find($state, $id), $this->wisim->depth()->day($now));
            $this->wisim->soon($state, 'publish-offers', ['seller' => $sellerId]);

            return $id;
        });
    }

    public function setActive(State $state, string $id, bool $active): void
    {
        $offer = $this->find($state, $id) ?? throw UserError::notFound('Dieses Angebot');
        if ($active && $this->wisim->companies()->isDissolved($state, $offer['seller_id'])) {
            throw new UserError('Dieses Unternehmen ist aufgelöst und verkauft nichts mehr.');
        }
        $this->node->db->update('wisim_offer', ['active' => $active, 'updated_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id]);
        $this->wisim->soon($state, 'publish-offers', ['seller' => $offer['seller_id']]);
    }

    /**
     * Lieferbare Menge oder null, wenn es keine Grenze gibt.
     *
     * @param array<string, mixed> $offer
     * @param bool $listed nimmt den Bestand, den `offers()` mitgelesen hat. Nur zum Anzeigen, vor einer Buchung zählt der Bestand im Lager.
     */
    public function available(State $state, array $offer, bool $listed = false): ?string
    {
        $limits = $offer['available'] === null ? [] : [Num::of($offer['available'])];
        if (!$offer['service'] && $this->wisim->depth()->has($state, 'stock')) {
            $free = $listed ? Num::of($offer['stock_quantity'] ?? '0')->minus(Num::of($offer['stock_reserved'] ?? '0')) : Num::of($this->wisim->stock()->level($state, $offer['seller_id'], $offer['good_id'])['available']);
            $limits[] = Num::max($free, BigDecimal::zero());
        }

        return $limits === [] ? null : Num::plain(Num::min(...$limits));
    }

    // Preise

    /** @param array<string, mixed> $offer */
    private function remember(State $state, array $offer, string $day): void
    {
        $key = ['state_id' => $state->id, 'offer_id' => $offer['id'], 'day' => $day];
        $row = ['good_id' => $offer['good_id'], 'price' => $offer['price'], 'asset' => $offer['asset']];
        if (!$this->node->db->insertIfMissing('wisim_price', $key + $row)) {
            $this->node->db->update('wisim_price', $row, $key);
        }
    }

    /** @return list<array<string, mixed>> älteste zuerst */
    public function priceHistory(State $state, string $offerId, int $days = 90): array
    {
        return \array_reverse($this->node->db->all("SELECT day, price, asset FROM {wisim_price} WHERE state_id = ? AND offer_id = ? ORDER BY day DESC LIMIT {$days}", [$state->id, $offerId]));
    }

    /**
     * Preise für den nächsten Tag. Bewegliche Preise steigen, wenn der Vorrat kürzer reicht als gewünscht, und fallen,
     * wenn er länger reicht, je Tag höchstens um fünf Prozent. Passt der Vorrat ungefähr, geht ein Preis mit Richtpreis
     * nach und nach dorthin zurück. Sonst bliebe nach jeder Knappheit alles teurer.
     */
    public function movePrices(State $state, string $day): void
    {
        $next = Depth::addDays($day, 1);
        foreach ($this->offers($state, ['active' => true]) as $offer) {
            if ($offer['mode'] === 'stock' && $this->wisim->depth()->has($state, 'stock') && $this->wisim->depth()->has($state, 'automation')) {
                $price = $this->nextPrice($state, $offer, $day);
                if ($price !== $offer['price']) {
                    $offer['price'] = $price;
                    $this->node->db->update('wisim_offer', ['price' => $price, 'updated_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $offer['id']]);
                    $this->wisim->soon($state, 'publish-offers', ['seller' => $offer['seller_id']]);
                }
            }
            $this->remember($state, $offer, $next);
        }
    }

    /** @param array<string, mixed> $offer */
    private function nextPrice(State $state, array $offer, string $day): string
    {
        // Ein neues Angebot hat erst wenige Verkaufstage hinter sich.
        $age = \intdiv($this->wisim->depth()->dayStart($day) - $this->wisim->depth()->dayStart($this->wisim->depth()->day((int)$offer['created_at'])) + 43200, 86400) + 1;
        $window = \max(1, \min(self::WINDOW, $age));
        $sold = Num::sum(\array_column($this->node->db->all(
            'SELECT quantity FROM {wisim_sale} WHERE state_id = ? AND seller_id = ? AND good_id = ? AND day > ? AND day <= ?',
            [$state->id, $offer['seller_id'], $offer['good_id'], Depth::addDays($day, -$window), $day]
        ), 'quantity'));
        $stock = Num::of($this->available($state, $offer) ?? '0');
        if ($offer['price_base'] !== null && $age <= self::START && !$stock->isZero()) {
            return $offer['price'];
        }
        if ($sold->isZero()) {
            $change = $stock->isZero() ? 1.0 : -1.0;
        } else {
            $reach = Num::div($stock->multipliedBy($window), $sold);
            $change = \max(-1.0, \min(1.0, 1.0 - Num::float(Num::div($reach, (string)$offer['target_days']))));
        }
        if ($offer['price_base'] !== null && !$sold->isZero() && \abs($change) <= self::CALM) {
            $gap = Num::float(Num::div($offer['price_base'], $offer['price'])) - 1;
            if (\abs($gap) <= 0.01) {
                return Num::plain($offer['price_base']);
            }
            // Je weiter weg, desto schneller: ein Zehntel des Abstands am Tag, mindestens ein Prozent.
            $change = \max(-1.0, \min(1.0, ($gap > 0 ? 1 : -1) * \max(1.0, \abs($gap) * 10) / self::STEP));
        }
        $price = Num::of($offer['price'])->multipliedBy(Num::of(\number_format(1 + $change * self::STEP / 100, 6, '.', '')));
        // Kleine Preise brauchen mehr Stellen, sonst ginge eine Änderung um wenige Prozent in der Rundung unter.
        $decimals = $this->wisim->currencies()->decimals($state, $offer['asset']);
        $price = Num::round($price, $price->withPointMovedRight($decimals)->isLessThan(100) ? \min(4, $decimals + 2) : $decimals);

        return Num::plain(Num::max(Num::of($offer['price_min'] ?? '0'), Num::min($price, Num::of($offer['price_max'] ?? $offer['price']))));
    }

    // Verkauf ohne Vorgang

    /**
     * Teilt einen Bedarf auf die Anbieter auf, die günstigsten zuerst. Fast gleich teure teilen ihn sich nach ihrem Vorrat,
     * damit nicht ein Cent über den ganzen Absatz entscheidet.
     *
     * @param list<array<string, mixed>> $offers aus `offers()`
     * @return list<array{array<string, mixed>, BigDecimal}> Angebot und Menge
     */
    public function share(State $state, array $offers, BigDecimal $need): array
    {
        \usort($offers, static fn (array $a, array $b): int => Num::of($a['price'])->compareTo(Num::of($b['price'])));
        $parts = [];
        while ($offers !== [] && $need->isPositive()) {
            $limit = Num::of($offers[0]['price'])->multipliedBy(self::SAME_PRICE);
            $group = [];
            while ($offers !== [] && !Num::of($offers[0]['price'])->isGreaterThan($limit)) {
                $offer = \array_shift($offers);
                $available = $this->available($state, $offer, true);
                $group[] = [$offer, $available === null ? $need : Num::min($need, Num::of($available))];
            }
            $total = Num::sum(\array_column($group, 1));
            $left = $need;
            foreach ($group as $i => [$offer, $most]) {
                // Kleinste Mengen lassen sich nicht teilen. Dann verkauft der günstigste Anbieter.
                $part = $total->isGreaterThan($need) && $need->isGreaterThan(1) ? ($i === \array_key_last($group) ? Num::min($most, $left) : Num::div($need->multipliedBy($most), $total)) : Num::min($most, $left);
                $left = $left->minus($part);
                if ($part->isPositive()) {
                    $parts[] = [$offer, $part];
                }
            }
            $need = $left;
        }

        return $parts;
    }

    /**
     * Verkauft im eigenen Staat gleich gegen Geld, ohne Bestellung und Rechnung: an die Haushalte und an Firmen, die ihre
     * Rohstoffe täglich am Markt einkaufen. Verkauft wird höchstens, was da ist und was der Käufer bezahlen kann.
     *
     * @param array<string, mixed> $offer
     * @param array{key: string, kind: string, day: string, text: string, rate?: string, buyer?: string, good?: string} $o
     *        kind: retail oder domestic, rate: Umsatzsteuer in Prozent, buyer: Lager, in das die Ware geht, good: Ware, als die sie dort zählt
     * @return array{BigDecimal, BigDecimal, BigDecimal} Menge, Nettobetrag und Steuer
     */
    public function sell(State $state, Account $account, array $offer, BigDecimal $wanted, array $o): array
    {
        $nothing = [BigDecimal::zero(), BigDecimal::zero(), BigDecimal::zero()];
        $ledger = $this->wisim->ledger();
        $seller = $ledger->primary($state, $offer['seller_id']);
        if ($seller === null) {
            return $nothing;
        }
        $buyer = $o['buyer'] ?? '';
        $moves = !$offer['service'] && $this->wisim->depth()->has($state, 'stock');
        $good = $o['good'] ?? $offer['good_id'];
        // Erst sperren, dann lesen: Bestand und Guthaben bleiben bis zur Buchung, wie sie sind.
        $ledger->lock($state, [$account->number, $seller->number]);
        $this->wisim->stock()->lock($state, [[$offer['seller_id'], $offer['good_id']], ...($moves && $buyer !== '' ? [[$buyer, $good]] : [])]);
        $available = $this->available($state, $offer);
        $decimals = $this->wisim->currencies()->decimals($state, $offer['asset']);
        $rate = $o['rate'] ?? '0';
        $price = Num::of($offer['price']);
        $budget = Num::of($ledger->balance($state, $account->number, $offer['asset'])['available'] ?? '0');
        if (!$budget->isPositive()) {
            return $nothing;
        }
        if ($buyer !== '' && $price->isPositive()) {
            // Firmen kaufen mindestens für die kleinste Münze ein. Sonst bekäme ein winziger Betrieb nie Strom, weil der Preis auf null rundet.
            $wanted = Num::max($wanted, BigDecimal::one()->withPointMovedLeft($decimals)->dividedBy($price, 2, RoundingMode::CEILING));
        }
        $gross = $price->multipliedBy(Num::div(Num::of($rate)->plus(100), 100, 8));
        $quantity = Num::floor(Num::min($wanted, Num::of($available ?? $wanted), Num::div($budget, $gross)), 2);
        $net = Num::round($quantity->multipliedBy($price), $decimals);
        $tax = Num::percent($net, $rate, $decimals);
        // Die Rundung darf das Budget nicht um einen Cent überschreiten.
        if ($net->plus($tax)->isGreaterThan($budget)) {
            $quantity = $quantity->minus('0.01');
            $net = Num::round($quantity->multipliedBy($price), $decimals);
            $tax = Num::percent($net, $rate, $decimals);
        }
        if (!$quantity->isPositive() || !$net->isPositive() || $net->plus($tax)->isGreaterThan($budget)) {
            return $nothing;
        }
        $amount = CaseForm::number(Num::plain($quantity)) . ' ' . Unit::of(Num::plain($quantity), $offer['unit']);
        $ledger->transfer($state, $o['key'], $account->number, $seller->number, $offer['asset'], $net->plus($tax), ['kind' => $o['kind'] === 'retail' ? 'retail' : 'supply', 'text' => "{$offer['name']}, {$amount}"]);
        if ($moves) {
            $this->wisim->stock()->move($state, $o['key'], $offer['seller_id'], $offer['good_id'], $quantity->negated(), ['kind' => $o['kind'] === 'retail' ? 'retail' : 'sale', 'text' => $o['text']]);
            if ($buyer !== '') {
                $this->wisim->stock()->move($state, $o['key'] . ':in', $buyer, $good, $quantity, ['kind' => 'purchase', 'text' => $o['text']]);
            }
        }
        $this->wisim->statistics()->sale($state, $o['key'], ['kind' => $o['kind'], 'seller' => $offer['seller_id'], 'buyer' => $buyer, 'good' => $offer['good_id'], 'category' => $offer['category'], 'quantity' => $quantity, 'net' => $net, 'asset' => $offer['asset'], 'day' => $o['day']]);

        return [$quantity, $net, $tax];
    }

    // Preislisten

    /** Veröffentlicht die Preisliste eines Verkäufers als Ereignis `trade.offer`. Die neue Liste ersetzt die vorige ganz. */
    public function publish(State $state, string $sellerId): void
    {
        $seller = $this->node->entities()->findLocal($sellerId);
        if ($seller === null) {
            return;
        }
        $offers = [];
        foreach ($this->offers($state, ['sellers' => [$sellerId], 'active' => true]) as $offer) {
            if ($offer['export'] && $seller->status === 'active') {
                $offers[] = \array_filter([
                    'offer' => $offer['id'], 'product' => $offer['code'], 'origin' => $offer['origin'], 'name' => $offer['name'], 'description' => (string)$offer['description'], 'category' => $offer['category'], 'service' => (bool)$offer['service'], 'unit' => $offer['unit'],
                    'unitPrice' => Money::of($offer['asset'], $offer['price']), 'decimals' => $this->wisim->currencies()->decimals($state, $offer['asset']), 'minQuantity' => $offer['min_quantity'], 'available' => $this->available($state, $offer, true),
                    'deliveryDays' => $offer['delivery_days'] === null ? null : (int)$offer['delivery_days'],
                ], static fn (mixed $v): bool => $v !== null && $v !== '');
            }
        }
        $last = $this->node->events()->find($state, ['topic' => 'trade.offer', 'own' => true, 'source' => $sellerId]);
        if ($last === null ? $offers === [] : Codec::same($last['data']['offers'] ?? [], $offers)) {
            return;
        }
        $lines = \array_map(static fn (array $o): string => "{$o['name']}: " . \str_replace('.', ',', $o['unitPrice']['amount']) . " {$o['unitPrice']['currency']} je {$o['unit']}", \array_slice($offers, 0, 10));
        $this->node->events()->publish($state, Actor::system($seller->name), $seller, 'trade.offer', "Preisliste: {$seller->name}", $offers === [] ? 'Derzeit keine Angebote.' : \mb_substr(\implode("\n", $lines), 0, 2000), [
            'seller' => ['id' => $seller->id, 'name' => $seller->name], 'offers' => $offers,
        ], $last === null ? [] : ['replaces' => $last['event_id']]);
    }

    /**
     * Alle Angebote, die jemand in diesem Staat bestellen kann, eigene und fremde in derselben Form.
     *
     * @param array{search?: string, category?: string, origin?: string, seller?: string} $filter origin: Staat des Verkäufers
     * @return list<array<string, mixed>> key, own, seller, sellerName, state, offer, product, origin, name, description, category, service, unit, unitPrice, minQuantity, available, deliveryDays, at
     */
    public function listing(State $state, array $filter = []): array
    {
        $rows = [];
        $offers = $this->offers($state, ['active' => true]);
        $names = $this->wisim->names(\array_column($offers, 'seller_id'));
        foreach ($offers as $offer) {
            $rows[] = [
                'key' => $offer['id'], 'own' => true, 'seller' => $offer['seller_id'], 'sellerName' => $names[$offer['seller_id']], 'state' => $state->id, 'offer' => $offer['id'], 'product' => $offer['code'], 'origin' => $offer['origin'],
                'name' => $offer['name'], 'description' => (string)$offer['description'], 'category' => $offer['category'], 'service' => (bool)$offer['service'], 'unit' => $offer['unit'], 'unitPrice' => Money::of($offer['asset'], $offer['price']),
                'minQuantity' => $offer['min_quantity'], 'available' => $this->available($state, $offer, true), 'deliveryDays' => $offer['delivery_days'] === null ? null : (int)$offer['delivery_days'], 'at' => (int)$offer['updated_at'],
            ];
        }
        \array_push($rows, ...$this->foreign($state));
        $search = \mb_strtolower($filter['search'] ?? '');
        $rows = \array_filter($rows, static fn (array $r): bool => (($filter['category'] ?? '') === '' || $r['category'] === $filter['category']) && (($filter['origin'] ?? '') === '' || $r['state'] === $filter['origin'])
            && (($filter['seller'] ?? '') === '' || $r['seller'] === $filter['seller']) && ($search === '' || \str_contains(\mb_strtolower($r['name'] . ' ' . $r['sellerName'] . ' ' . $r['description']), $search)));
        \usort($rows, static fn (array $a, array $b): int => [\mb_strtolower($a['name']), $a['sellerName']] <=> [\mb_strtolower($b['name']), $b['sellerName']]);

        return $rows;
    }

    /** Merkt sich die Währungen einer fremden Preisliste. Die Angebote selbst liest `listing()` aus den Ereignissen. @param array<string, mixed> $event */
    public function import(State $state, array $event): void
    {
        if (!Issuer::isValid($event)) {
            return;
        }
        foreach (\is_array($event['data']['offers'] ?? null) ? \array_slice($event['data']['offers'], 0, 500) : [] as $offer) {
            $row = \is_array($offer) ? $this->foreignRow($event + ['at' => 0], '', $offer) : null;
            if ($row !== null) {
                $this->wisim->currencies()->learn($state, Money::asset($row['unitPrice']));
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function foreign(State $state): array
    {
        $seen = [];
        $rows = [];
        $connected = \array_column($this->node->peers()->connected($state), 'peer_id');
        $taken = [];
        foreach ($this->node->events()->each($state, ['topic' => 'trade.offer', 'own' => false], 500, 0, self::SHARE) as $event) {
            // Verkäufer ist der geprüfte Herausgeber. Eine Liste, die einen anderen nennt, verdrängte sonst dessen eigene.
            $seller = $event['source']['id'] ?? '';
            if (!Issuer::isValid($event) || !Entity::isId($seller) || Entity::stateOf($seller) !== $event['origin'] || isset($seen[$seller])) {
                continue;
            }
            $seen[$seller] = true;
            if (!\in_array($event['origin'], $connected, true)) {
                continue;
            }
            foreach (\is_array($event['data']['offers'] ?? null) ? \array_slice($event['data']['offers'], 0, 500) : [] as $offer) {
                if (($taken[$event['origin']] ?? 0) >= self::PER_STATE || \count($rows) >= self::FOREIGN) {
                    break;
                }
                $row = \is_array($offer) ? $this->foreignRow($event, $seller, $offer) : null;
                if ($row !== null) {
                    $rows[] = $row;
                    $taken[$event['origin']] = ($taken[$event['origin']] ?? 0) + 1;
                }
            }
        }

        return $rows;
    }

    /** Fremde Angaben übernehmen wir nur, wenn sie vollständig sind. @param array<string, mixed> $event @param array<string, mixed> $o @return array<string, mixed>|null */
    private function foreignRow(array $event, string $seller, array $o): ?array
    {
        $text = static fn (string $key, int $max): string => \is_string($o[$key] ?? null) ? \mb_substr($o[$key], 0, $max) : '';
        $number = static fn (string $key): ?string => \is_string($o[$key] ?? null) && \preg_match('/^\d{1,15}(\.\d{1,8})?$/D', $o[$key]) === 1 ? Num::plain($o[$key]) : null;
        $price = $o['unitPrice'] ?? null;
        $name = $event['source']['name'] ?? null;
        if (
            $text('name', 120) === '' || $text('unit', 30) === '' || \preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $text('offer', 81)) !== 1 || !\is_array($price) || !\is_string($price['amount'] ?? null) || \preg_match('/^\d{1,15}(\.\d{1,4})?$/D', $price['amount']) !== 1
            || !\is_string($price['currency'] ?? null) || !\is_string($price['issuer'] ?? null) || !Money::isCurrency($price['currency'] . '@' . $price['issuer'])
        ) {
            return null;
        }

        return [
            'key' => $seller . '~' . $o['offer'], 'own' => false, 'seller' => $seller, 'sellerName' => \is_string($name) ? \mb_substr($name, 0, 200) : $seller, 'state' => $event['origin'], 'offer' => $o['offer'],
            'product' => $text('product', 60), 'origin' => KeyLog::isStateId($o['origin'] ?? null) ? $o['origin'] : $event['origin'], 'name' => $text('name', 120), 'description' => $text('description', 3000), 'category' => $text('category', 60) ?: 'other',
            'service' => ($o['service'] ?? false) === true, 'unit' => $text('unit', 30), 'unitPrice' => ['amount' => Num::plain($price['amount']), 'currency' => $price['currency'], 'issuer' => $price['issuer']], 'minQuantity' => $number('minQuantity') ?? '0',
            'available' => $number('available'), 'deliveryDays' => \is_int($o['deliveryDays'] ?? null) ? $o['deliveryDays'] : null, 'at' => (int)$event['at'],
        ];
    }

    /** @return array<string, mixed> */
    public function listed(State $state, string $key): array
    {
        foreach ($this->listing($state) as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }
        throw UserError::notFound('Dieses Angebot');
    }

    /**
     * Bestellt aus einem Angebot.
     *
     * @param array<string, mixed> $listed Zeile aus `listing()`
     * @param array<string, mixed> $options wie bei `Trade::place()`
     */
    public function order(State $state, Actor $actor, string $buyerId, array $listed, string $quantity, array $options = []): CaseFile
    {
        if (!Num::of($quantity)->isPositive()) {
            throw new UserError('Bitte gib eine Menge größer als null an.', 'quantity');
        }
        if (Num::of($quantity)->isLessThan(Num::of($listed['minQuantity']))) {
            throw new UserError('Die Mindestmenge beträgt ' . \str_replace('.', ',', $listed['minQuantity']) . ' ' . Unit::of($listed['minQuantity'], $listed['unit']) . '.', 'quantity');
        }

        return $this->wisim->trade()->place($state, $actor, $buyerId, $listed['seller'], [\array_filter([
            'name' => $listed['name'], 'quantity' => Num::plain($quantity), 'unit' => $listed['unit'], 'unitPrice' => $listed['unitPrice'], 'category' => $listed['category'], 'product' => $listed['product'], 'origin' => $listed['origin'], 'service' => $listed['service'],
            'offer' => $listed['offer'],
        ], static fn (mixed $v): bool => $v !== '')], $options);
    }
}
