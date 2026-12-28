<?php

declare(strict_types=1);

namespace MuLink\Bank;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Rechnen mit Geld und Mengen. Werte stehen immer als Zeichenketten in Datenbank und Vorgängen.
 */
final class Num
{
    public static function of(string|int|BigDecimal $value): BigDecimal
    {
        return BigDecimal::of($value === '' ? '0' : $value);
    }

    /** Kürzeste Schreibweise ohne überflüssige Nullen, etwa `12.5`. */
    public static function plain(string|int|BigDecimal $value): string
    {
        return (string)self::of($value)->stripTrailingZeros();
    }

    /** Kaufmännisch gerundet mit fester Zahl an Nachkommastellen, etwa `12.50`. */
    public static function fixed(string|int|BigDecimal $value, int $decimals): string
    {
        return (string)self::of($value)->toScale($decimals, RoundingMode::HALF_UP);
    }

    public static function round(string|int|BigDecimal $value, int $decimals): BigDecimal
    {
        return self::of($value)->toScale($decimals, RoundingMode::HALF_UP);
    }

    /** Abgerundet, etwa für Mengen, die ein Vorrat noch hergibt. */
    public static function floor(BigDecimal $value, int $decimals = 0): BigDecimal
    {
        return $value->toScale($decimals, RoundingMode::FLOOR);
    }

    public static function div(string|int|BigDecimal $a, string|int|BigDecimal $b, int $scale = 10): BigDecimal
    {
        return self::of($a)->dividedBy(self::of($b), $scale, RoundingMode::HALF_UP);
    }

    /** Prozentwert, gerundet: `percent('200', '19', 2)` ergibt 38.00. */
    public static function percent(string|int|BigDecimal $base, string|int|BigDecimal $rate, int $decimals): BigDecimal
    {
        return self::of($base)->multipliedBy(self::of($rate))->dividedBy(100, $decimals, RoundingMode::HALF_UP);
    }

    public static function min(BigDecimal ...$values): BigDecimal
    {
        return BigDecimal::min(...$values);
    }

    public static function max(BigDecimal ...$values): BigDecimal
    {
        return BigDecimal::max(...$values);
    }

    /** @param iterable<string|BigDecimal> $values */
    public static function sum(iterable $values): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($values as $value) {
            $sum = $sum->plus(self::of($value));
        }

        return $sum;
    }

    /** Zahl der Nachkommastellen, die tatsächlich gebraucht werden. */
    public static function scale(string|BigDecimal $value): int
    {
        return self::of($value)->stripTrailingZeros()->getScale();
    }

    /** Für Diagramme. Nie zum Rechnen verwenden. */
    public static function float(string|BigDecimal $value): float
    {
        return self::of($value)->toFloat();
    }
}
