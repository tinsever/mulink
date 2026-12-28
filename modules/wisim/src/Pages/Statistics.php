<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Events\Issuer;
use MuLink\Http\Response;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;
use MuLink\WiSim\Statistics as Stats;

/** Tageswerte des eigenen Staates und veröffentlichte Zahlen der Partner. */
final class Statistics extends Page
{
    private const RANGES = ['30' => '30 Tage', '90' => '90 Tage', '365' => 'Ein Jahr'];

    public function register(Ui $ui): void
    {
        $this->route($ui, 'statistik', $this->show(...), 'statistics', ['public' => true]);
        $this->route($ui, 'statistik/export', fn (Context $c): Response => Response::download($this->wisim->statistics()->csv($c->state), 'Wirtschaft ' . $c->state->name . '.csv', 'text/csv; charset=utf-8'), 'statistics', ['public' => true]);
        $this->nav($ui, 'statistics', 'Statistik', 'statistik', 'chart-column', 100, ['public' => true, 'under' => 'wisim-start']);
    }

    private function show(Context $c): View
    {
        $range = isset(self::RANGES[$c->query('zeitraum')]) ? $c->query('zeitraum') : '30';
        $series = $this->wisim->statistics()->series($c->state, (int)$range);
        $main = $this->wisim->currencies()->main($c->state);
        $code = $main === '' ? '' : Money::parts($main)[0];
        $blocks = [];
        if ($main === '') {
            $blocks[] = Block::notice('Ohne eigene Währung lassen sich Geldwerte nicht zusammenzählen. Ausgewiesen wird dann nur, was sich zählen lässt.', 'info', $c->isGameMaster() ? new Button('Währung anlegen', 'wirtschaft/einstellungen') : null);
        }
        $blocks[] = Block::form('wirtschaft/statistik', [Field::select('zeitraum', 'Zeitraum', self::RANGES, $range)], 'Anzeigen', ['method' => 'get', 'compact' => true, 'style' => '']);
        if ($series === []) {
            $blocks[] = Block::notice('Die erste Auswertung entsteht nach dem ersten vollen Tag.');
        } else {
            $summary = Stats::summary($series);
            $tiles = [];
            foreach (Stats::VALUES as $name => [$title, , $isMoney]) {
                if ($summary[$name] !== '') {
                    $tiles[] = ['label' => $title, 'value' => CaseForm::compact(Num::float($summary[$name]), $isMoney ? 0 : 1) . ($isMoney ? ' ' . $code : '')];
                }
            }
            $blocks[] = Block::tiles($tiles);
            $points = static fn (string $first, string $second = ''): array => \array_map(static fn (array $r): array => ['x' => Stats::german($r['day']), 'y' => Num::float((string)($r[$first] ?? '0') ?: '0')] + ($second === '' ? [] : ['y2' => Num::float((string)($r[$second] ?? '0') ?: '0')]), $series);
            $prices = \array_values(\array_filter($series, static fn (array $r): bool => ($r['priceIndex'] ?? '') !== ''));
            $charts = [
                [$points('turnover', 'valueAdded'), ['title' => 'Umsatz und Wertschöpfung', 'unit' => $code, 'label' => 'Umsatz', 'label2' => 'Wertschöpfung']],
                [$points('exports', 'imports'), ['title' => 'Außenhandel', 'unit' => $code, 'label' => 'Ausfuhr', 'label2' => 'Einfuhr']],
                [$points('moneySupply'), ['title' => 'Geldmenge', 'unit' => $code]],
                [\array_map(static fn (array $r): array => ['x' => Stats::german($r['day']), 'y' => Num::float($r['priceIndex'])], $prices), ['title' => 'Preisindex']],
                [$points('taxes'), ['title' => 'Steuern und Zoll', 'unit' => $code, 'type' => 'bar']],
            ];
            // Ein Diagramm nur aus Nullen sagt nichts. Die Zahlen stehen in jedem Fall in der Tabelle.
            $charts = \array_filter($charts, static fn (array $chart): bool => \array_filter($chart[0], static fn (array $p): bool => $p['y'] != 0 || ($p['y2'] ?? 0) != 0) !== []);
            foreach (\array_chunk(\array_map(static fn (array $chart): Block => Block::chart(...$chart), $charts), 2) as $pair) {
                $blocks[] = \count($pair) === 1 ? $pair[0] : Block::columns([[$pair[0]], [$pair[1]]]);
            }
            $page = self::pageNumber($c);
            $rows = \array_reverse($series);
            // Bei großen Beträgen genügen gerundete Zahlen. Die Datei zum Herunterladen enthält alles genau.
            $decimals = \max(0, ...\array_map(static fn (array $r): float => Num::float((string)($r['turnover'] ?? '0') ?: '0'), $series)) >= 1000 ? 0 : 2;
            $shown = \array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
            $period = $shown === [] ? '' : Stats::german(\end($shown)['day']) . ' bis ' . Stats::german($shown[0]['day']);
            $blocks[] = Block::section('Tageswerte', [
                Block::table(['day' => 'Tag'] + \array_combine(\array_map(static fn (string $n): string => $n . ':num', \array_keys(Stats::VALUES)), \array_column(Stats::VALUES, 0)), \array_map(static fn (array $r): array => ['day' => \substr(Stats::german($r['day']), 0, 6)] + \array_map(static fn (string $n): string => ($r[$n] ?? '') === '' ? '' : CaseForm::compact(Num::float($r[$n]), Stats::VALUES[$n][2] ? $decimals : 1), \array_combine(\array_keys(Stats::VALUES), \array_keys(Stats::VALUES))), $shown)),
                ...self::pages($page, \count($rows), 'wirtschaft/statistik', ['zeitraum' => $range]),
            ], $period);
        }
        $partners = $this->partners($c);
        if ($partners !== []) {
            $blocks[] = Block::section('Zahlen anderer Staaten', [Block::table(['state' => 'Staat', 'period' => 'Zeitraum', 'turnover:num' => 'Umsatz', 'exports:num' => 'Ausfuhr', 'imports:num' => 'Einfuhr'], $partners)], 'So, wie die Staaten sie veröffentlicht haben.');
        }
        $blocks[] = Block::details('Was bedeuten die Werte?', [Block::facts(\array_combine(\array_column(Stats::VALUES, 0), \array_column(Stats::VALUES, 1)))]);

        return new View('Statistik', $blocks, '', $series === [] ? [] : [new Button('Als Tabelle herunterladen', 'wirtschaft/statistik/export', [], 'file-export')]);
    }

    /** Neueste Veröffentlichung je Staat. @return list<array<string, string|Inline>> */
    private function partners(Context $c): array
    {
        $rows = [];
        foreach ($this->node->events()->each($c->state, ['topic' => 'economy.statistics', 'own' => false], 200, 0, 1048576) as $event) {
            $data = $event['data'];
            if ($event['origin'] === $c->state->id || !Issuer::isValid($event) || isset($rows[$event['origin']]) || !\is_string($data['currency']['code'] ?? null) || !\is_array($data['values'] ?? null)) {
                continue;
            }
            $value = static fn (string $name): string => \is_string($data['values'][$name] ?? null) && \preg_match('/^-?\d{1,20}(\.\d{1,10})?$/D', $data['values'][$name]) === 1 ? CaseForm::compact(Num::float($data['values'][$name])) . ' ' . \mb_substr($data['currency']['code'], 0, 8) : '';
            $day = static fn (string $name): string => \is_string($data['period'][$name] ?? null) && \preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data['period'][$name]) === 1 ? Stats::german($data['period'][$name]) : '';
            $rows[$event['origin']] = ['state' => $c->stateName($event['origin']), 'period' => $day('from') === $day('to') ? $day('to') : $day('from') . ' bis ' . $day('to'), 'turnover' => $value('turnover'), 'exports' => $value('exports'), 'imports' => $value('imports')];
        }

        return \array_values($rows);
    }
}
