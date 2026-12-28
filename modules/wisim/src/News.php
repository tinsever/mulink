<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Events\Bulletin;
use MuLink\Events\Occasion;
use MuLink\Events\Story;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;

/** Landesnachrichten der Wirtschaft: Wochenbericht und Engpässe. Von einzelnen Firmen und Betrieben ist nie die Rede. */
final class News
{
    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function register(): void
    {
        $link = static fn (): Button => new Button('Zur Statistik', 'wirtschaft/statistik');
        $bulletin = $this->node->bulletin();
        $bulletin->occasion(new Occasion('economy-week', 'Wochenbericht der Wirtschaft', 'Umsatz, Käufe der Haushalte und Handel der vergangenen Woche, jeden Montag. Er entfällt, wenn der Staat seine Statistik nicht veröffentlicht.', $this->week(...), 'news.article', $link, $this->isLatest(...), 'wisim'));
        $bulletin->occasion(new Occasion(
            'economy-shortage',
            'Engpässe',
            'Die Haushalte bekommen seit ' . Shortages::DAYS . ' Tagen zu wenig von einer Ware. Firmen und Gründe nennt die Meldung nicht.',
            $this->shortages(...),
            'news.article',
            $link,
            fn (State $state, string $ref): bool => isset($this->short($state)[$ref]),
            'wisim'
        ));
    }

    /** @return list<Story> */
    private function week(State $state, int $since): array
    {
        $depth = $this->wisim->depth();
        $last = $this->wisim->automation()->lastDay($state);
        if ($last === null || $depth->setting($state, 'publishStatistics') === 'never') {
            return [];
        }
        $sunday = Depth::addDays($last, -((int)(new \DateTimeImmutable($last))->format('N') % 7));
        $at = $depth->dayStart(Depth::addDays($sunday, 1));
        if ($at < $since) {
            return [];
        }
        $monday = Depth::addDays($sunday, -6);
        $series = $this->wisim->statistics()->series($state, 14, $sunday);
        $week = \array_values(\array_filter($series, static fn (array $r): bool => $r['day'] >= $monday));
        $before = \array_values(\array_filter($series, static fn (array $r): bool => $r['day'] < $monday && $r['day'] >= Depth::addDays($monday, -7)));
        $asset = (string)(\end($week)['asset'] ?? '');
        $sums = Statistics::summary($week);
        if ($asset === '' || !Num::of($sums['turnover'])->plus(Num::of($sums['imports']))->isPositive()) {
            return [];
        }
        // Mit einer anderen Hauptwährung oder fehlenden Tagen lässt sich nicht vergleichen.
        $old = \count($week) === 7 && \count($before) === 7 && \array_unique(\array_column([...$week, ...$before], 'asset')) === [$asset] ? Statistics::summary($before) : null;
        $code = Money::parts($asset)[0];
        $money = static fn (string $name): string => CaseForm::number(Num::fixed($sums[$name], 0)) . ' ' . $code;
        $lines = [];
        foreach (['turnover', 'retail', 'exports', 'imports', 'taxes'] as $name) {
            if ($name !== 'turnover' && !Num::of($sums[$name])->isPositive()) {
                continue;
            }
            $lines[] = '- ' . Statistics::VALUES[$name][0] . ': ' . $money($name) . self::note($old[$name] ?? '', $sums[$name]);
        }

        return [new Story($sunday, $at, [
            ['Wochenbericht: Umsatz von {turnover}', 'Die Zahlen gelten für die Woche vom {from} bis zum {to}. {change}', '{lines}'],
            ['Die Wirtschaft vom {from} bis zum {to}', 'Die Unternehmen haben {turnover} umgesetzt. {change}', '{lines}'],
            ['So lief die Woche in der Wirtschaft', 'Vom {from} bis zum {to} lag der Umsatz bei {turnover}. {change}', '{lines}'],
        ], [
            'turnover' => $money('turnover'), 'from' => Statistics::german($monday), 'to' => Statistics::german($sunday), 'change' => self::change($old['turnover'] ?? '', $sums['turnover']), 'lines' => \implode("\n", $lines),
        ], $sunday, ['period' => ['from' => $monday, 'to' => $sunday]])];
    }

    /** Mit dem nächsten Wochenbericht ist der alte Entwurf überholt. */
    private function isLatest(State $state, string $sunday): bool
    {
        return (string)$this->wisim->automation()->lastDay($state) < Depth::addDays($sunday, 7);
    }

    /** Änderung zur Vorwoche in vollen Prozent, null: nicht vergleichbar */
    private static function percent(string $before, string $now): ?int
    {
        return $before === '' || !Num::of($before)->isPositive() ? null : (int)\round((Num::float($now) / Num::float($before) - 1) * 100);
    }

    private static function change(string $before, string $now): string
    {
        $percent = self::percent($before, $now);

        return match (true) {
            $percent === null => '',
            $percent === 0 => 'Das ist fast genau so viel wie in der Woche davor.',
            // Nach einem Einbruch oder am Anfang sagen Prozente nichts mehr.
            $percent > 500 => 'Das ist viel mehr als in der Woche davor.',
            default => 'Das sind ' . \abs($percent) . ' Prozent ' . ($percent > 0 ? 'mehr' : 'weniger') . ' als in der Woche davor.',
        };
    }

    private static function note(string $before, string $now): string
    {
        $percent = self::percent($before, $now);

        return $percent === null || $percent > 500 ? '' : ' (' . ($percent === 0 ? 'unverändert' : ($percent > 0 ? 'plus ' : 'minus ') . \abs($percent) . ' Prozent') . ')';
    }

    /** Waren, bei denen der Engpass am selben Tag begann, stehen in einer Meldung. @return list<Story> */
    private function shortages(State $state, int $since): array
    {
        $stories = [];
        foreach ($this->short($state) as $first => $short) {
            // Neu ist ein Engpass an dem Tag, an dem er zu einem wird. Ältere hat der Lauf schon gemeldet, oder sie sind keine Nachricht mehr.
            $at = $this->wisim->depth()->dayStart(Depth::addDays((string)$first, Shortages::DAYS));
            if ($at < $since) {
                continue;
            }
            $names = \array_column($short, 'name');
            $lines = \array_map(static fn (array $s): string => "- {$s['name']}: " . ($s['share'] <= 0 ? 'nicht zu bekommen' : "{$s['share']} Prozent des Bedarfs gedeckt"), $short);
            $stories[] = new Story((string)$first, $at, [
                ['Engpass: {goods}', 'Seit dem {first} bekommen die Haushalte davon weniger, als sie brauchen.', '{lines}'],
                ['Knappe Vorräte: {goods}', 'Seit dem {first} ist der Bedarf der Haushalte nicht mehr gedeckt.', '{lines}'],
                ['Den Haushalten fehlt: {goods}', 'Der Bedarf ist seit dem {first} nicht mehr gedeckt.', '{lines}'],
            ], ['goods' => Bulletin::listing($names, 'weiteren Waren'), 'first' => Statistics::german((string)$first), 'lines' => \implode("\n", $lines)], (string)$first);
        }

        return $stories;
    }

    /** @return array<string, list<array<string, mixed>>> erster Tag des Engpasses → Waren */
    private function short(State $state): array
    {
        $day = $this->wisim->automation()->lastDay($state);
        $found = [];
        foreach ($day === null ? [] : (new Shortages($this->node, $this->wisim))->all($state) as $short) {
            $found[Depth::addDays($day, 1 - $short['days'])][] = $short;
        }

        return $found;
    }
}
