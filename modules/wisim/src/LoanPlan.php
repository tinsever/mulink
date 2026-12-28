<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use MuLink\Bank\Num;

/**
 * Tilgungsplan eines Kredits und der Stand nach allen festgehaltenen Zahlungen.
 *
 * Reine Rechnung ohne Datenbank. Die Regeln stehen in spec/08-wirtschaft.md:
 * - Jede Rate trägt Zinsen für genau einen Abstand, auch die erste. Gerundet wird kaufmännisch je Rate.
 * - Eine Zahlung deckt der Reihe nach Mahngebühren, fällige Raten (je Zinsen vor Tilgung), die Rate des laufenden
 *   Abstands und danach die Restschuld. Nur im letzten Fall entsteht ein neuer Plan.
 */
final class LoanPlan
{
    /** Anteil am Jahr als Bruch */
    private const FRACTIONS = ['day' => [1, 365], 'week' => [7, 365], 'month' => [1, 12], 'quarter' => [1, 4], 'year' => [1, 1]];

    private const PRECISION = 30;

    /**
     * @param array{rate: string, interval: string, repayment: string, firstDue: string, installments: int, decimals: int, extra: string} $terms
     * @param array<int, array{number: int, due: string, interest: BigDecimal, principal: BigDecimal, paidInterest: BigDecimal, paidPrincipal: BigDecimal}> $rows nach Ratennummer
     */
    private function __construct(public readonly array $terms, private array $rows, private BigDecimal $fees)
    {
    }

    // Rechenregeln

    /** Fälligkeit einer Rate. Gibt es den Tag im Monat nicht, gilt der letzte. */
    public static function dueDate(string $first, string $interval, int $number): string
    {
        $steps = $number - 1;
        if ($interval === 'day' || $interval === 'week') {
            return Depth::addDays($first, $steps * ($interval === 'week' ? 7 : 1));
        }
        $months = (int)\substr($first, 5, 2) - 1 + $steps * ['month' => 1, 'quarter' => 3, 'year' => 12][$interval];
        $year = (int)\substr($first, 0, 4) + \intdiv($months, 12);
        $month = $months % 12 + 1;

        return \sprintf('%04d-%02d-%02d', $year, $month, \min((int)\substr($first, 8, 2), (int)\gmdate('t', (int)\gmmktime(12, 0, 0, $month, 1, $year))));
    }

    /** Zinsen für einen Abstand auf eine Restschuld. */
    public static function interest(BigDecimal $balance, string $rate, string $interval, int $decimals): BigDecimal
    {
        [$part, $year] = self::FRACTIONS[$interval];

        return $balance->multipliedBy(Num::of($rate))->multipliedBy($part)->dividedBy(100 * $year, $decimals, RoundingMode::HALF_UP);
    }

    /** Gleich hohe Rate, die eine Schuld in `$count` Raten tilgt. */
    public static function annuity(BigDecimal $balance, string $rate, string $interval, int $count, int $decimals): BigDecimal
    {
        [$part, $year] = self::FRACTIONS[$interval];
        $i = Num::of($rate)->multipliedBy($part)->dividedBy(100 * $year, self::PRECISION, RoundingMode::HALF_UP);
        if ($i->isZero()) {
            return $balance->dividedBy($count, $decimals, RoundingMode::HALF_UP);
        }
        $power = BigDecimal::one();
        for ($k = 0; $k < $count; $k++) {
            $power = Num::round($power->multipliedBy($i->plus(1)), self::PRECISION);
        }

        return $balance->multipliedBy($i)->multipliedBy($power)->dividedBy($power->minus(1), $decimals, RoundingMode::HALF_UP);
    }

    /**
     * Plan für eine Restschuld ab einer Rate.
     *
     * @param array{rate: string, interval: string, repayment: string, firstDue: string, installments: int, decimals: int, extra: string} $terms
     * @param int $last Nummer der letzten möglichen Rate
     * @param BigDecimal|null $fixed bisherige Rate (`annuity`) oder Tilgung (`linear`), wenn die Laufzeit kürzer werden soll
     * @return list<array{number: int, due: string, payment: string, interest: string, principal: string, balance: string}>
     */
    public static function schedule(array $terms, BigDecimal $balance, int $first = 1, ?int $last = null, ?BigDecimal $fixed = null): array
    {
        $last ??= $terms['installments'];
        $count = $last - $first + 1;
        $decimals = $terms['decimals'];
        $fixed ??= match ($terms['repayment']) {
            'annuity' => self::annuity($balance, $terms['rate'], $terms['interval'], $count, $decimals),
            'linear' => $balance->dividedBy($count, $decimals, RoundingMode::HALF_UP),
            default => BigDecimal::zero(),
        };
        $rows = [];
        for ($number = $first; $number <= $last && $balance->isPositive(); $number++) {
            $interest = self::interest($balance, $terms['rate'], $terms['interval'], $decimals);
            $principal = Num::min($balance, Num::max(BigDecimal::zero(), $terms['repayment'] === 'annuity' ? $fixed->minus($interest) : $fixed));
            if ($number === $last) {
                $principal = $balance;
            }
            $balance = $balance->minus($principal);
            $rows[] = ['number' => $number, 'due' => self::dueDate($terms['firstDue'], $terms['interval'], $number), 'payment' => Num::fixed($interest->plus($principal), $decimals), 'interest' => Num::fixed($interest, $decimals), 'principal' => Num::fixed($principal, $decimals), 'balance' => Num::fixed($balance, $decimals)];
        }

        return $rows;
    }

    // Stand aus der Akte

    /** Liest Plan und Zahlungen aus den Einträgen eines Vorgangs. Null, solange es kein Angebot gibt. @param iterable<array<string, mixed>> $entries */
    public static function of(iterable $entries): ?self
    {
        $plan = null;
        foreach ($entries as $entry) {
            $data = $entry['data'];
            if ($entry['action'] === 'offer') {
                $plan = new self([
                    'rate' => $data['annualRate'], 'interval' => $data['interval'], 'repayment' => $data['repayment'], 'firstDue' => $data['firstDue'], 'installments' => (int)$data['installments'], 'decimals' => (int)$data['decimals'], 'extra' => $data['extraEffect'],
                ], [], BigDecimal::zero());
                $plan->replace($data['schedule']);
            } elseif ($plan === null) {
                continue;
            } elseif ($entry['action'] === 'disburse' && isset($data['schedule'])) {
                $plan = new self(['firstDue' => $data['firstDue'] ?? $plan->terms['firstDue']] + $plan->terms, [], BigDecimal::zero());
                $plan->replace($data['schedule']);
            } elseif ($entry['action'] === 'remind') {
                $plan->fees = $plan->fees->plus(Num::of($data['reminderFee'] ?? '0'));
            } elseif (\in_array($entry['action'], Loans::RECORDS, true)) {
                $plan->apply(Num::of($data['feePart']), Num::of($data['interestPart']), Num::of($data['principalPart']), $data['schedule'] ?? []);
            }
        }

        return $plan;
    }

    /** @param list<array<string, mixed>> $schedule */
    private function replace(array $schedule): void
    {
        foreach ($schedule as $row) {
            $this->rows[(int)$row['number']] = ['number' => (int)$row['number'], 'due' => $row['due'], 'interest' => Num::of($row['interest']), 'principal' => Num::of($row['principal']), 'paidInterest' => BigDecimal::zero(), 'paidPrincipal' => BigDecimal::zero()];
        }
        \ksort($this->rows);
    }

    /** @param list<array<string, mixed>> $schedule */
    private function apply(BigDecimal $fee, BigDecimal $interest, BigDecimal $principal, array $schedule): void
    {
        $this->fees = Num::max(BigDecimal::zero(), $this->fees->minus($fee));
        foreach ($this->rows as &$row) {
            $part = Num::min($interest, $row['interest']->minus($row['paidInterest']));
            $row['paidInterest'] = $row['paidInterest']->plus($part);
            $interest = $interest->minus($part);
            $part = Num::min($principal, $row['principal']->minus($row['paidPrincipal']));
            $row['paidPrincipal'] = $row['paidPrincipal']->plus($part);
            $principal = $principal->minus($part);
        }
        unset($row);
        if ($schedule !== []) {
            $first = (int)$schedule[0]['number'];
            $this->rows = \array_filter($this->rows, static fn (int $number): bool => $number < $first, \ARRAY_FILTER_USE_KEY);
            foreach ($this->rows as &$row) {
                $row['paidInterest'] = $row['interest'];
                $row['paidPrincipal'] = $row['principal'];
            }
            unset($row);
            $this->replace($schedule);
        }
    }

    // Auskunft

    /** @return list<array{number: int, due: string, payment: string, interest: string, principal: string, open: string, status: string}> status: paid, partial, overdue oder open */
    public function rows(string $today): array
    {
        return \array_values(\array_map(function (array $r) use ($today): array {
            $open = self::open($r);
            $total = $r['interest']->plus($r['principal']);

            return [
                'number' => $r['number'], 'due' => $r['due'], 'payment' => Num::fixed($total, $this->terms['decimals']), 'interest' => Num::fixed($r['interest'], $this->terms['decimals']), 'principal' => Num::fixed($r['principal'], $this->terms['decimals']),
                'open' => Num::fixed($open, $this->terms['decimals']), 'status' => $open->isZero() ? 'paid' : ($r['due'] < $today ? 'overdue' : ($open->isEqualTo($total) ? 'open' : 'partial')),
            ];
        }, $this->rows));
    }

    /** @param array<string, mixed> $row */
    private static function open(array $row): BigDecimal
    {
        return $row['interest']->minus($row['paidInterest'])->plus($row['principal']->minus($row['paidPrincipal']));
    }

    /** Offene Mahngebühren. */
    public function fees(): BigDecimal
    {
        return $this->fees;
    }

    /** Noch nicht getilgter Teil des Kredits, ohne Zinsen und Gebühren. */
    public function outstanding(): BigDecimal
    {
        return Num::sum(\array_map(static fn (array $r): BigDecimal => $r['principal']->minus($r['paidPrincipal']), $this->rows));
    }

    /** Was bis einschließlich eines Tages zu zahlen ist, mit Gebühren. */
    public function due(string $day): BigDecimal
    {
        return $this->fees->plus(Num::sum(\array_map(self::open(...), \array_filter($this->rows, static fn (array $r): bool => $r['due'] <= $day))));
    }

    /** Nummer der jüngsten offenen Rate, die bis einschließlich dieses Tages fällig war, sonst 0. */
    public function dueUpTo(string $day): int
    {
        $open = \array_filter($this->rows, static fn (array $r): bool => $r['due'] <= $day && self::open($r)->isPositive());

        return $open === [] ? 0 : \max(\array_keys($open));
    }

    /** Fälligkeit der ältesten offenen Rate. */
    public function nextDue(): ?string
    {
        foreach ($this->rows as $row) {
            if (self::open($row)->isPositive()) {
                return $row['due'];
            }
        }

        return null;
    }

    /** Rate, deren Abstand an diesem Tag läuft, auch wenn sie schon bezahlt ist. @return array<string, mixed>|null */
    private function running(string $day): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['due'] > $day) {
                return $row;
            }
        }

        return null;
    }

    /** Betrag, der den Kredit an einem Tag ganz ablöst: alles Fällige, die Zinsen des laufenden Abstands und die Restschuld. */
    public function payoff(string $day): BigDecimal
    {
        $next = $this->running($day);
        $later = \array_filter($this->rows, static fn (array $r): bool => $r['due'] > $day);

        return $this->due($day)->plus(Num::sum(\array_map(static fn (array $r): BigDecimal => $r['principal']->minus($r['paidPrincipal']), $later)))->plus($next === null ? BigDecimal::zero() : $next['interest']->minus($next['paidInterest']));
    }

    /**
     * Verteilt eine Zahlung.
     *
     * @return array{fee: BigDecimal, interest: BigDecimal, principal: BigDecimal, extra: BigDecimal, schedule: list<array<string, mixed>>, outstanding: BigDecimal, final: bool}|null
     *         null: mehr als geschuldet. extra: Teil der Tilgung, der über die nächste Rate hinausgeht, schedule: neuer Plan, falls nötig
     */
    public function allocate(string|BigDecimal $amount, string $day): ?array
    {
        $left = Num::of($amount);
        if ($left->isGreaterThan($this->payoff($day))) {
            return null;
        }
        $fee = Num::min($left, $this->fees);
        $left = $left->minus($fee);
        $interest = $principal = $extra = BigDecimal::zero();
        $next = $this->running($day)['number'] ?? 0;
        foreach ($this->rows as $row) {
            if ($row['due'] <= $day || $row['number'] === $next) {
                $part = Num::min($left, $row['interest']->minus($row['paidInterest']));
                $interest = $interest->plus($part);
                $left = $left->minus($part);
                $part = Num::min($left, $row['principal']->minus($row['paidPrincipal']));
                $principal = $principal->plus($part);
                $left = $left->minus($part);
            }
        }
        $outstanding = $this->outstanding()->minus($principal);
        $schedule = [];
        if ($left->isPositive()) {
            $extra = $left;
            $outstanding = $outstanding->minus($extra);
            $later = \array_filter($this->rows, static fn (array $r): bool => $r['number'] > $next);
            if ($outstanding->isPositive()) {
                $first = $later[\array_key_first($later)];
                $fixed = $this->terms['extra'] === 'lower' || $this->terms['repayment'] === 'bullet' ? null : ($this->terms['repayment'] === 'annuity' ? $first['interest']->plus($first['principal']) : $first['principal']);
                $schedule = self::schedule($this->terms, $outstanding, $first['number'], (int)\max(\array_keys($later)), $fixed);
            }
        }

        return ['fee' => $fee, 'interest' => $interest, 'principal' => $principal->plus($extra), 'extra' => $extra, 'schedule' => $schedule, 'outstanding' => $outstanding, 'final' => $outstanding->isZero() && Num::of($amount)->isEqualTo($this->payoff($day))];
    }
}
