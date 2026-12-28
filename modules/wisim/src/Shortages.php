<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Node;

/** Bedarf der Haushalte, der seit Tagen nicht gedeckt ist, und woran es liegt. Liest nur, was der Tageslauf hinterlässt. */
final class Shortages
{
    /** Ab so vielen Tagen in Folge ist es ein Engpass und kein schlechter Tag */
    public const DAYS = 3;

    /** So weit reicht der Blick zurück */
    private const LOOK_BACK = 30;

    /** Bekommen die Haushalte diesen Anteil, gilt der Bedarf als gedeckt */
    private const ENOUGH = '0.9';

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    /**
     * @return list<array{id: string, name: string, days: int, since: int|null, share: int, reason: string, plant: array<string, mixed>|null, code: string}>
     *         since: erster Tag ohne genug Ware, null: so lange die Aufzeichnung reicht, share: gedeckter Anteil am letzten Tag in Prozent,
     *         plant: der Betrieb, an dem es liegt, code: Kürzel der Ware, leer bei einer Warengruppe
     */
    public function all(State $state): array
    {
        $depth = $this->wisim->depth();
        $day = $this->wisim->automation()->lastDay($state);
        if ($day === null || !$depth->has($state, 'automation') || !$depth->has($state, 'accounts')) {
            return [];
        }
        // Ein Bedarf, den der letzte Tageslauf nicht bearbeitet hat, ist neu oder ruht.
        $short = \array_filter($this->wisim->households()->demands($state), static fn (array $d): bool => $d['last_day'] === $day && self::isShort($d, Num::of($d['last_bought'])));
        if ($short === []) {
            return [];
        }
        $from = Depth::addDays($day, -self::LOOK_BACK);
        $days = \array_flip(\array_column($this->node->db->all('SELECT day FROM {wisim_stat} WHERE state_id = ? AND day > ? AND day <= ?', [$state->id, $from, $day]), 'day'));
        $sales = $this->node->db->all(
            "SELECT s.day, s.quantity, s.category, s.good_id, g.code, g.unit, g.service FROM {wisim_sale} s JOIN {wisim_good} g ON g.state_id = s.state_id AND g.id = s.good_id WHERE s.state_id = ? AND s.day > ? AND s.day <= ? AND s.kind = 'retail'",
            [$state->id, $from, $day]
        );
        $found = [];
        foreach ($short as $demand) {
            $good = $demand['target_kind'] === 'good' ? $this->wisim->goods()->find($state, $demand['target']) : null;
            $bought = [];
            foreach ($sales as $sale) {
                if ($good !== null ? Goods::isSame($sale, $good) : $demand['target_kind'] === 'category' && $sale['category'] === $demand['target']) {
                    $bought[$sale['day']] = ($bought[$sale['day']] ?? BigDecimal::zero())->plus(Num::of($sale['quantity']));
                }
            }
            $count = 0;
            $first = $day;
            for ($d = $day; isset($days[$d]) && self::isShort($demand, $bought[$d] ?? BigDecimal::zero()); $d = Depth::addDays($d, -1)) {
                $count++;
                $first = $d;
            }
            if ($count < self::DAYS) {
                continue;
            }
            [$reason, $plant] = $this->reason($state, $demand, $good);
            $found[] = [
                'id' => $demand['id'], 'name' => $good['name'] ?? $this->wisim->goods()->categoryTitle($state, $demand['target']), 'days' => $count,
                // Ohne einen einzigen Verkauf ist nicht zu erkennen, ob der Bedarf erst dazukam.
                'since' => $bought === [] ? null : $depth->dayStart($first), 'share' => (int)\floor(Num::float(Num::div(Num::of($demand['last_bought'])->multipliedBy(100), $demand['last_need']))),
                'reason' => $reason, 'plant' => $plant, 'code' => (string)($good['code'] ?? ''),
            ];
        }

        return $found;
    }

    /** @param array<string, mixed> $demand */
    private static function isShort(array $demand, BigDecimal $bought): bool
    {
        return Num::of($demand['last_need'])->isPositive() && $bought->isLessThan(Num::of($demand['last_need'])->multipliedBy(self::ENOUGH));
    }

    /**
     * @param array<string, mixed> $demand
     * @param array<string, mixed>|null $good
     * @return array{string, array<string, mixed>|null} Grund und der Betrieb, der steht
     */
    private function reason(State $state, array $demand, ?array $good): array
    {
        $main = $this->wisim->currencies()->main($state);
        $market = $this->wisim->market()->offers($state, ['active' => true]);
        $offers = $this->wisim->households()->accepted($state, $market, $demand, $good);
        $prices = [];
        foreach ($offers as $offer) {
            $available = $this->wisim->market()->available($state, $offer, true);
            if ($available === null || Num::of($available)->isPositive()) {
                $prices[] = Num::of($offer['price']);
            }
        }
        $account = $this->wisim->households()->account($state);
        $missing = Num::of($demand['last_need'])->minus(Num::of($demand['last_bought']));
        if ($account === null) {
            return ['Die Haushalte haben kein Konto.', null];
        }
        $money = Num::of($this->wisim->ledger()->balance($state, $account->number, $main)['available'] ?? '0');
        if ($prices !== [] && $money->isLessThan(Num::min(...$prices)->multipliedBy($missing))) {
            return ['Den Haushalten fehlt das Geld.', null];
        }
        $refused = $offers === [] ? $this->wisim->households()->candidates($state, $market, $demand, $good) : [];
        if ($refused !== []) {
            return [$money->isPositive() ? 'Das günstigste Angebot ist den Haushalten viel zu teuer.' : 'Den Haushalten fehlt das Geld.', null];
        }
        $sector = $good === null ? null : ($this->wisim->nation()->data($state)['sectors'][$good['code']] ?? null);
        if (($sector['mode'] ?? '') === 'import' && ($sector['note'] ?? '') !== '') {
            return ['Die Einfuhr stockt: ' . self::sentence((string)$sector['note']), null];
        }
        $makers = $this->makers($state, $demand, $good);
        $stopped = \array_values(\array_filter($makers, static fn (array $p): bool => (bool)$p['active'] && (string)$p['note'] !== '' && !\str_starts_with((string)$p['note'], 'Das Lager ist voll')));
        if ($stopped !== []) {
            $more = \count($stopped) - 1;

            return ["Der Betrieb „{$stopped[0]['name']}“ steht. " . self::sentence((string)$stopped[0]['note']) . ($more === 0 ? '' : ($more === 1 ? ' Ein weiterer Betrieb steht auch.' : " {$more} weitere Betriebe stehen auch.")), $stopped[0]];
        }
        $closed = \array_values(\array_filter($makers, static fn (array $p): bool => !$p['active']));
        if ($makers !== [] && \count($closed) === \count($makers)) {
            return ["Der Betrieb „{$closed[0]['name']}“ ist stillgelegt.", $closed[0]];
        }

        return [match (true) {
            $offers === [] => 'Niemand bietet sie zu einem üblichen Preis an.',
            $makers === [] => 'Die Anbieter haben zu wenig Vorrat.',
            default => 'Die Betriebe stellen weniger her, als gebraucht wird.',
        }, null];
    }

    /** Betriebe, die eine Ware herstellen. @param array<string, mixed> $demand @param array<string, mixed>|null $good @return list<array<string, mixed>> */
    private function makers(State $state, array $demand, ?array $good): array
    {
        $recipes = [];
        foreach ($this->wisim->production()->recipes($state, false) as $recipe) {
            foreach ($recipe['outputs'] as $output) {
                $made = $this->wisim->goods()->find($state, $output['good']);
                if ($made !== null && ($good !== null ? Goods::isSame(['good_id' => $made['id']] + $made, $good) : $made['category'] === $demand['target'])) {
                    $recipes[$recipe['id']] = true;
                }
            }
        }

        return \array_values(\array_filter($this->wisim->production()->plants($state), static fn (array $p): bool => isset($recipes[$p['recipe_id']])));
    }

    private static function sentence(string $text): string
    {
        return \rtrim(\trim($text), '.') . '.';
    }
}
