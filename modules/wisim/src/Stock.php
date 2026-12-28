<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Lager je Teilnehmer. Jede Änderung ist eine Bewegung mit eindeutigem Schlüssel, Wiederholungen ändern nichts.
 */
final class Stock
{
    public const KINDS = [
        'purchase' => 'Wareneingang', 'sale' => 'Versand', 'production' => 'Herstellung', 'consumption' => 'Verbrauch', 'transfer' => 'Umbuchung',
        'inventory' => 'Inventur', 'adjust' => 'Korrektur', 'loss' => 'Verlust', 'retail' => 'Verkauf an Haushalte',
    ];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    /** Sperrt Bestände bis zum Ende der Transaktion, immer in derselben Reihenfolge. @param list<array{string, string}> $items Inhaber und Ware */
    public function lock(State $state, array $items): void
    {
        $names = \array_unique(\array_map(static fn (array $i): string => 'wisim:stock:' . \substr(Codec::digest($state->id . ':' . $i[0] . ':' . $i[1]), 0, 48), $items));
        \sort($names);
        foreach ($names as $name) {
            $this->node->db->lock($name);
        }
    }

    /** @return array{quantity: string, reserved: string, available: string} */
    public function level(State $state, string $holderId, string $goodId): array
    {
        $row = $this->node->db->one('SELECT quantity, reserved FROM {wisim_stock} WHERE state_id = ? AND holder_id = ? AND good_id = ?', [$state->id, $holderId, $goodId]) ?? ['quantity' => '0', 'reserved' => '0'];

        return $row + ['available' => Num::plain(Num::of($row['quantity'])->minus(Num::of($row['reserved'])))];
    }

    /** @param list<string>|null $holders null: alle @return list<array<string, mixed>> */
    public function list(State $state, ?array $holders = null): array
    {
        if ($holders === []) {
            return [];
        }
        $sql = 'SELECT s.*, g.name, g.code, g.unit, g.category, g.origin FROM {wisim_stock} s JOIN {wisim_good} g ON g.state_id = s.state_id AND g.id = s.good_id WHERE s.state_id = ?';
        $params = [$state->id];
        if ($holders !== null) {
            $sql .= ' AND s.holder_id IN (' . \implode(',', \array_fill(0, \count($holders), '?')) . ')';
            \array_push($params, ...$holders);
        }

        return \array_values(\array_filter($this->node->db->all($sql . ' ORDER BY g.name, s.holder_id', $params), static fn (array $r): bool => $r['quantity'] !== '0' || $r['reserved'] !== '0'));
    }

    /**
     * Ändert einen Bestand.
     *
     * @param string $key eindeutiger Schlüssel, etwa `order:<Vorgang>:ship:<Lieferschein>:1`
     * @param string|BigDecimal $quantity mit Vorzeichen
     * @param array{kind?: string, text?: string, case?: string|null, actor?: string, reservation?: string, at?: int} $info
     *        reservation: Reservierung, die mit dem Abgang verbraucht wird
     * @return bool ob die Bewegung neu war
     */
    public function move(State $state, string $key, string $holderId, string $goodId, string|BigDecimal $quantity, array $info = []): bool
    {
        $quantity = Num::of($quantity);

        return $this->node->db->transaction(function () use ($state, $key, $holderId, $goodId, $quantity, $info): bool {
            $this->lock($state, [[$holderId, $goodId]]);
            if ($quantity->isZero() || $this->has($state, $key)) {
                return false;
            }
            $level = $this->level($state, $holderId, $goodId);
            $reserved = Num::of($level['reserved']);
            if (isset($info['reservation']) && $quantity->isNegative()) {
                $used = $this->useReservation($state, $info['reservation'], $holderId, $goodId, $quantity->negated());
                $reserved = $reserved->minus($used);
            }
            $after = Num::of($level['quantity'])->plus($quantity);
            if ($quantity->isNegative() && $after->minus($reserved)->isNegative()) {
                $good = $this->wisim->goods()->find($state, $goodId);
                $free = Num::of($level['quantity'])->minus($reserved);
                throw new ProtocolError('insufficient_stock', 'Der Bestand an „' . ($good['name'] ?? $goodId) . '“ reicht nicht. Verfügbar sind ' . \str_replace('.', ',', Num::plain($free)) . ' ' . ($good['unit'] ?? '') . '.');
            }
            $now = $this->node->clock->now();
            $this->node->db->insert('wisim_movement', [
                'state_id' => $state->id, 'move_key' => \substr($key, 0, 250), 'holder_id' => $holderId, 'good_id' => $goodId, 'quantity' => Num::plain($quantity), 'balance_after' => Num::plain($after), 'kind' => $info['kind'] ?? 'adjust',
                'text' => \mb_substr($info['text'] ?? '', 0, 250), 'case_id' => $info['case'] ?? null, 'actor' => \mb_substr($info['actor'] ?? '', 0, 200), 'at' => $info['at'] ?? $now,
            ]);
            $this->write($state, $holderId, $goodId, $after, $reserved);

            return true;
        });
    }

    /** Gibt es diese Bewegung schon? */
    public function has(State $state, string $key): bool
    {
        return $this->node->db->value('SELECT 1 FROM {wisim_movement} WHERE state_id = ? AND move_key = ?', [$state->id, $key]) !== null;
    }

    private function write(State $state, string $holderId, string $goodId, BigDecimal $quantity, BigDecimal $reserved): void
    {
        $key = ['state_id' => $state->id, 'holder_id' => $holderId, 'good_id' => $goodId];
        $row = ['quantity' => Num::plain($quantity), 'reserved' => Num::plain($reserved), 'updated_at' => $this->node->clock->now()];
        if (!$this->node->db->insertIfMissing('wisim_stock', $key + $row)) {
            $this->node->db->update('wisim_stock', $row, $key);
        }
    }

    /** Umbuchung zwischen zwei Lagern. */
    public function transfer(State $state, string $key, string $fromId, string $toId, string $goodId, string $quantity, string $text = '', string $actor = ''): void
    {
        if (!Num::of($quantity)->isPositive()) {
            throw new UserError('Die Menge muss größer als null sein.', 'quantity');
        }
        if ($fromId === $toId) {
            throw new UserError('Beide Lager sind gleich.', 'to');
        }
        $this->node->db->transaction(function () use ($state, $key, $fromId, $toId, $goodId, $quantity, $text, $actor): void {
            $this->lock($state, [[$fromId, $goodId], [$toId, $goodId]]);
            $this->move($state, "{$key}:out", $fromId, $goodId, Num::of($quantity)->negated(), ['kind' => 'transfer', 'text' => $text ?: 'An: ' . $this->node->entities()->name($toId), 'actor' => $actor]);
            $this->move($state, "{$key}:in", $toId, $goodId, $quantity, ['kind' => 'transfer', 'text' => $text ?: 'Von: ' . $this->node->entities()->name($fromId), 'actor' => $actor]);
        });
    }

    /**
     * Wessen Lageramt Ware ohne Beleg einbuchen darf. Stellen Betriebe die Waren her, entscheidet darüber der Staat,
     * sonst jeder Inhaber für sein eigenes Lager.
     */
    public function keeper(State $state, string $holderId): string
    {
        return $this->wisim->depth()->has($state, 'production') ? $state->entityId() : $holderId;
    }

    /** Setzt den Bestand auf den gezählten Wert. */
    public function inventory(State $state, string $key, string $holderId, string $goodId, string $counted, string $text = '', string $actor = ''): void
    {
        if (Num::of($counted)->isNegative()) {
            throw new UserError('Der gezählte Bestand darf nicht negativ sein.', 'quantity');
        }
        $this->node->db->transaction(function () use ($state, $key, $holderId, $goodId, $counted, $text, $actor): void {
            $this->lock($state, [[$holderId, $goodId]]);
            $level = $this->level($state, $holderId, $goodId);
            if (Num::of($counted)->isLessThan(Num::of($level['reserved']))) {
                throw new UserError('Davon sind ' . \str_replace('.', ',', $level['reserved']) . ' für Bestellungen reserviert. Storniere zuerst die Bestellungen oder zähle die reservierte Ware mit.', 'quantity');
            }
            $this->move($state, $key, $holderId, $goodId, Num::of($counted)->minus(Num::of($level['quantity'])), ['kind' => 'inventory', 'text' => $text ?: 'Inventur', 'actor' => $actor]);
        });
    }

    // Reservierungen

    /** Reserviert so viel wie möglich, höchstens `$quantity`. @return string reservierte Menge dieser Kennung */
    public function reserve(State $state, string $ref, string $holderId, string $goodId, string|BigDecimal $quantity): string
    {
        return $this->node->db->transaction(function () use ($state, $ref, $holderId, $goodId, $quantity): string {
            $this->lock($state, [[$holderId, $goodId]]);
            $level = $this->level($state, $holderId, $goodId);
            $current = Num::of($this->reserved($state, $ref, $holderId, $goodId));
            $wanted = Num::min(Num::of($quantity), $current->plus(Num::max(Num::of($level['available']), Num::of('0'))));
            if ($wanted->isEqualTo($current)) {
                return Num::plain($current);
            }
            $this->setReservation($state, $ref, $holderId, $goodId, $wanted);
            $this->write($state, $holderId, $goodId, Num::of($level['quantity']), Num::of($level['reserved'])->plus($wanted)->minus($current));

            return Num::plain($wanted);
        });
    }

    public function reserved(State $state, string $ref, string $holderId, string $goodId): string
    {
        return (string)($this->node->db->value('SELECT quantity FROM {wisim_reservation} WHERE state_id = ? AND ref = ? AND holder_id = ? AND good_id = ?', [$state->id, $ref, $holderId, $goodId]) ?? '0');
    }

    private function setReservation(State $state, string $ref, string $holderId, string $goodId, BigDecimal $quantity): void
    {
        $key = ['state_id' => $state->id, 'ref' => $ref, 'holder_id' => $holderId, 'good_id' => $goodId];
        if (!$quantity->isPositive()) {
            $this->node->db->delete('wisim_reservation', $key);
        } elseif (!$this->node->db->insertIfMissing('wisim_reservation', $key + ['quantity' => Num::plain($quantity), 'created_at' => $this->node->clock->now()])) {
            $this->node->db->update('wisim_reservation', ['quantity' => Num::plain($quantity)], $key);
        }
    }

    private function useReservation(State $state, string $ref, string $holderId, string $goodId, BigDecimal $quantity): BigDecimal
    {
        $current = Num::of($this->reserved($state, $ref, $holderId, $goodId));
        $used = Num::min($current, $quantity);
        if ($used->isPositive()) {
            $this->setReservation($state, $ref, $holderId, $goodId, $current->minus($used));
        }

        return $used;
    }

    /** Gibt alle Reservierungen einer Kennung frei, etwa nach einem Storno. */
    public function release(State $state, string $ref): void
    {
        $this->node->db->transaction(function () use ($state, $ref): void {
            $rows = $this->node->db->all('SELECT holder_id, good_id FROM {wisim_reservation} WHERE state_id = ? AND ref = ?', [$state->id, $ref]);
            $this->lock($state, \array_map(static fn (array $r): array => [$r['holder_id'], $r['good_id']], $rows));
            foreach ($rows as $row) {
                $level = $this->level($state, $row['holder_id'], $row['good_id']);
                $quantity = $this->reserved($state, $ref, $row['holder_id'], $row['good_id']);
                $this->setReservation($state, $ref, $row['holder_id'], $row['good_id'], BigDecimal::zero());
                $this->write($state, $row['holder_id'], $row['good_id'], Num::of($level['quantity']), Num::of($level['reserved'])->minus(Num::of($quantity)));
            }
        });
    }

    /** @param array{holders?: list<string>, good?: string, case?: string} $filter @return list<array<string, mixed>> */
    public function movements(State $state, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $where = ['m.state_id = ?'];
        $params = [$state->id];
        if (isset($filter['holders'])) {
            if ($filter['holders'] === []) {
                return [];
            }
            $where[] = 'm.holder_id IN (' . \implode(',', \array_fill(0, \count($filter['holders']), '?')) . ')';
            \array_push($params, ...$filter['holders']);
        }
        foreach (['good' => 'good_id', 'case' => 'case_id'] as $key => $column) {
            if (($filter[$key] ?? '') !== '') {
                $where[] = "m.{$column} = ?";
                $params[] = $filter[$key];
            }
        }

        return $this->node->db->all('SELECT m.*, g.name, g.unit FROM {wisim_movement} m JOIN {wisim_good} g ON g.state_id = m.state_id AND g.id = m.good_id WHERE ' . \implode(' AND ', $where) . " ORDER BY m.id DESC LIMIT {$limit} OFFSET {$offset}", $params);
    }
}
