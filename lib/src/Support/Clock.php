<?php

declare(strict_types=1);

namespace MuLink\Support;

/**
 * Uhr der Anwendung. Tests stellen sie vor.
 */
final class Clock
{
    /** @param int|null $fixed Angehaltene Uhr für wiederholbare Beispiele */
    public function __construct(private int $offset = 0, private readonly ?int $fixed = null)
    {
    }

    public function now(): int
    {
        return ($this->fixed ?? \time()) + $this->offset;
    }

    public function advance(int $seconds): void
    {
        $this->offset += $seconds;
    }

    public function iso(?int $time = null): string
    {
        return \gmdate('Y-m-d\TH:i:s\Z', $time ?? $this->now());
    }

    public static function parse(mixed $value): int
    {
        if (
            !\is_string($value)
            || \preg_match('/^(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,9})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value, $m) !== 1
            || !\checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        ) {
            throw new ProtocolError('invalid_request', 'Ungültige Zeitangabe. Erwartet wird RFC 3339.');
        }
        $time = \strtotime($value);
        if ($time === false) {
            throw new ProtocolError('invalid_request', 'Ungültige Zeitangabe. Erwartet wird RFC 3339.');
        }

        return $time;
    }

    /** Ein Datum, das es im Kalender gibt, oder eine Zeitangabe nach RFC 3339. */
    public static function isDateOrTime(mixed $value): bool
    {
        if (\is_string($value) && \preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1) {
            return \checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
        }

        return self::isTime($value);
    }

    public static function isTime(mixed $value): bool
    {
        try {
            self::parse($value);

            return true;
        } catch (ProtocolError) {
            return false;
        }
    }

    /** Liest eine Zeitangabe, ein Datum gilt bis zum Ende des Tages (UTC). */
    public static function endOf(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (\preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
            return (int)\strtotime($value . 'T23:59:59Z');
        }

        return self::parse($value);
    }

    public static function startOf(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (\preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
            return (int)\strtotime($value . 'T00:00:00Z');
        }

        return self::parse($value);
    }
}
