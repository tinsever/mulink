<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Ui\CaseForm;

/**
 * Tageswerte der Wirtschaft. Grundlage sind Umsätze (`wisim_sale`), Kontobuch, Abgaben und Preise.
 */
final class Statistics
{
    /** Kennzahl → Titel, Erklärung, ob es Geld ist */
    public const VALUES = [
        'turnover' => ['Umsatz', 'Alle Verkäufe von Verkäufern dieses Staates, ohne Steuer.', true],
        'valueAdded' => ['Wertschöpfung', 'Umsatz abzüglich dessen, was eigene Unternehmen für Waren und Dienste ausgeben.', true],
        'retail' => ['Käufe der Haushalte', 'Verkäufe an die eigenen Haushalte, ohne Steuer.', true],
        'exports' => ['Ausfuhr', 'Verkäufe an andere Staaten, gezählt beim Eingang der Ware.', true],
        'imports' => ['Einfuhr', 'Käufe aus anderen Staaten, gezählt beim Eingang der Ware.', true],
        'moneySupply' => ['Geldmenge', 'Alles Geld der Hauptwährung, das die Zentralbank geschaffen hat oder das durch Konten im Minus entstand.', true],
        'taxes' => ['Steuern und Zoll', 'Abgaben, die an diesem Tag bezahlt wurden.', true],
        'priceIndex' => ['Preisindex', 'Durchschnitt der heimischen Angebotspreise, erster Tag mit Preisen = 100.', false],
    ];

    /** Bestände stehen am Tagesende, sie lassen sich nicht über Tage zusammenzählen. */
    private const LEVELS = ['moneySupply', 'priceIndex'];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    /**
     * Hält einen Umsatz fest. Derselbe Schlüssel zählt nur einmal.
     *
     * @param array{kind: string, seller: string, buyer: string, good: string, category: string, quantity: string|BigDecimal, net: string|BigDecimal, asset: string, case?: string|null, day?: string} $sale
     *        kind: domestic, export, import oder retail
     */
    public function sale(State $state, string $key, array $sale): void
    {
        $now = $this->node->clock->now();
        $this->node->db->insertIfMissing('wisim_sale', [
            'state_id' => $state->id, 'sale_key' => $key, 'day' => $sale['day'] ?? $this->wisim->depth()->day($now), 'kind' => $sale['kind'], 'seller_id' => $sale['seller'], 'buyer_id' => $sale['buyer'], 'good_id' => $sale['good'], 'category' => \mb_substr($sale['category'], 0, 60),
            'quantity' => Num::plain($sale['quantity']), 'net' => Num::plain($sale['net']), 'asset' => $sale['asset'], 'net_main' => $this->wisim->currencies()->inMain($state, $sale['net'], $sale['asset']), 'case_id' => $sale['case'] ?? null, 'at' => $now,
        ]);
    }

    /** Berechnet einen Tag neu. @return array<string, string|int> */
    public function compute(State $state, string $day): array
    {
        $sums = \array_fill_keys(['turnover', 'retail', 'exports', 'imports', 'intermediate'], BigDecimal::zero());
        $companies = \array_flip(\array_column($this->node->db->all("SELECT id FROM {entity} WHERE state_id = ? AND kind IN ('company', 'bank')", [$state->id]), 'id'));
        $unknown = 0;
        foreach ($this->node->db->all('SELECT kind, buyer_id, net_main FROM {wisim_sale} WHERE state_id = ? AND day = ?', [$state->id, $day]) as $sale) {
            if ($sale['net_main'] === null) {
                $unknown++;
                continue;
            }
            $net = Num::of($sale['net_main']);
            if ($sale['kind'] === 'import') {
                $sums['imports'] = $sums['imports']->plus($net);
            } else {
                $sums['turnover'] = $sums['turnover']->plus($net);
                if ($sale['kind'] !== 'domestic') {
                    $field = $sale['kind'] === 'export' ? 'exports' : 'retail';
                    $sums[$field] = $sums[$field]->plus($net);
                }
            }
            if (isset($companies[$sale['buyer_id']])) {
                $sums['intermediate'] = $sums['intermediate']->plus($net);
            }
        }
        $start = $this->wisim->depth()->dayStart($day);
        $end = $this->wisim->depth()->dayStart(Depth::addDays($day, 1));
        $taxes = Num::sum(\array_filter(\array_column($this->node->db->all("SELECT amount_main FROM {wisim_levy} WHERE state_id = ? AND status = 'paid' AND closed_at >= ? AND closed_at < ?", [$state->id, $start, $end]), 'amount_main'), \is_string(...)));
        $main = $this->wisim->currencies()->main($state);
        $data = [
            'turnover' => Num::plain($sums['turnover']), 'valueAdded' => Num::plain($sums['turnover']->minus($sums['intermediate'])), 'retail' => Num::plain($sums['retail']), 'exports' => Num::plain($sums['exports']), 'imports' => Num::plain($sums['imports']),
            'moneySupply' => $main === '' ? '0' : $this->wisim->currencies()->supply($state, $main), 'taxes' => Num::plain($taxes), 'priceIndex' => $this->priceIndex($state, $day), 'population' => (int)$this->wisim->depth()->setting($state, 'population'),
        ] + \array_filter(['unconverted' => $unknown, 'jobs' => $this->wisim->upkeep()->jobs($state, $day)]);
        $key = ['state_id' => $state->id, 'day' => $day];
        $row = ['asset' => $main, 'data' => $data, 'at' => $this->node->clock->now()];
        if (!$this->node->db->insertIfMissing('wisim_stat', $key + $row)) {
            $this->node->db->update('wisim_stat', $row, $key);
        }

        return $data;
    }

    /** Verketteter Index: geometrisches Mittel der Preisänderungen aller Angebote, die es an beiden Tagen gab. Es steht wieder bei 100, wenn alle Preise zurückkehren. */
    private function priceIndex(State $state, string $day): string
    {
        $before = $this->node->db->one('SELECT day, data FROM {wisim_stat} WHERE state_id = ? AND day < ? ORDER BY day DESC LIMIT 1', [$state->id, $day]);
        $prices = fn (string $d): array => \array_column($this->node->db->all('SELECT offer_id, price, asset FROM {wisim_price} WHERE state_id = ? AND day = ?', [$state->id, $d]), null, 'offer_id');
        $now = $prices($day);
        $index = $before === null ? '' : (string)(Codec::stored($before['data'])['priceIndex'] ?? '');
        if ($now === [] || $index === '') {
            return $index !== '' ? $index : ($now === [] ? '' : '100');
        }
        $changes = [];
        foreach ($prices($before['day']) as $id => $old) {
            if (isset($now[$id]) && $now[$id]['asset'] === $old['asset']) {
                $changes[] = \log(Num::float($now[$id]['price']) / Num::float($old['price']));
            }
        }

        return $changes === [] ? $index : Num::plain(\number_format((float)$index * \exp(\array_sum($changes) / \count($changes)), 4, '.', ''));
    }

    /** @return list<array<string, mixed>> Zeilen mit day, asset und den Werten, älteste zuerst */
    public function series(State $state, int $days = 30, string $until = ''): array
    {
        $rows = $this->node->db->all('SELECT day, asset, data FROM {wisim_stat} WHERE state_id = ? AND day <= ? ORDER BY day DESC LIMIT ' . $days, [$state->id, $until === '' ? '9999-12-31' : $until]);

        return \array_reverse(\array_map(static fn (array $r): array => ['day' => $r['day'], 'asset' => $r['asset']] + Codec::stored($r['data']), $rows));
    }

    /** Summen über mehrere Tage, bei Beständen der letzte Wert. @param list<array<string, mixed>> $series @return array<string, string> */
    public static function summary(array $series): array
    {
        $summary = [];
        foreach (\array_keys(self::VALUES) as $name) {
            $values = \array_values(\array_filter(\array_map(static fn (array $r): string => (string)($r[$name] ?? ''), $series), static fn (string $v): bool => $v !== ''));
            $summary[$name] = \in_array($name, self::LEVELS, true) ? ($values === [] ? '' : \end($values)) : Num::plain(Num::sum($values));
        }

        return $summary;
    }

    /** Veröffentlicht den Zeitraum, der mit diesem Tag endet, als Ereignis `economy.statistics`. */
    public function publish(State $state, string $day): void
    {
        $mode = (string)$this->wisim->depth()->setting($state, 'publishStatistics');
        $weekEnds = (int)(new \DateTimeImmutable($day))->format('N') === 7;
        if (!\in_array($mode, ['daily', 'weekly'], true) || ($mode === 'weekly' && !$weekEnds)) {
            return;
        }
        $from = $mode === 'daily' ? $day : Depth::addDays($day, -6);
        $series = \array_values(\array_filter($this->series($state, 7, $day), static fn (array $r): bool => $r['day'] >= $from));
        $asset = (string)(\end($series)['asset'] ?? '');
        if ($asset === '') {
            return;
        }
        [$code, $issuer] = Money::parts($asset);
        $values = \array_filter(self::summary($series), static fn (string $v): bool => $v !== '');
        $format = static fn (string $v): string => CaseForm::number($v, \str_contains($v, '.') ? 2 : 0);
        $title = $mode === 'daily' ? 'Wirtschaft am ' . self::german($day) : 'Wirtschaft vom ' . self::german($from) . ' bis ' . self::german($day);
        $this->node->events()->publish($state, Actor::system('Statistik'), $this->node->entities()->local($state->entityId()), 'economy.statistics', $title, "Umsatz {$format($values['turnover'])} {$code}, Ausfuhr {$format($values['exports'])} {$code}, Einfuhr {$format($values['imports'])} {$code}", [
            'period' => ['from' => $from, 'to' => $day], 'currency' => ['code' => $code, 'issuer' => $issuer], 'values' => $values, 'population' => (int)$this->wisim->depth()->setting($state, 'population'),
        ], ['id' => WiSim::stepId("statistics:{$state->id}:{$from}:{$day}")]);
    }

    public static function german(string $day): string
    {
        return \implode('.', \array_reverse(\explode('-', $day)));
    }

    /** Alle Tageswerte als CSV mit Semikolon und Dezimalkomma. */
    public function csv(State $state, int $days = 3660): string
    {
        $out = "\u{feff}" . \implode(';', ['Tag', 'Währung', ...\array_map(static fn (array $v): string => $v[0], \array_values(self::VALUES)), 'Einwohner']) . "\r\n";
        foreach ($this->series($state, $days) as $row) {
            $cells = [$row['day'], Money::parts($row['asset'])[0]];
            foreach (\array_keys(self::VALUES) as $name) {
                $cells[] = \str_replace('.', ',', (string)($row[$name] ?? ''));
            }
            $out .= \implode(';', [...$cells, (string)($row['population'] ?? '')]) . "\r\n";
        }

        return $out;
    }
}
