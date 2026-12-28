<?php

declare(strict_types=1);

namespace MuLink\Support;

/** Grenzen, die PHP und der Server der Anwendung setzen. */
final class Server
{
    private const MEMORY = 536870912;

    /** Bereitet eine lange Arbeit vor. Sie endet nicht, weil jemand den Browser schließt. */
    public static function relax(): void
    {
        // Manche Anbieter sperren diese Funktionen ganz.
        if (\function_exists('set_time_limit')) {
            @\set_time_limit(3600);
        }
        if (\function_exists('ignore_user_abort')) {
            \ignore_user_abort(true);
        }
        self::raiseMemory();
    }

    public static function raiseMemory(): void
    {
        $limit = self::memory();
        if ($limit !== null && $limit < self::MEMORY) {
            @\ini_set('memory_limit', (string)self::MEMORY);
        }
    }

    /** Arbeitsspeicher, den PHP benutzen darf, in Byte. null heißt ohne Grenze. */
    public static function memory(): ?int
    {
        $limit = self::bytes((string)\ini_get('memory_limit'));

        return $limit > 0 ? $limit : null;
    }

    /** Freier Platz in Byte. null, wenn der Server ihn nicht nennt. */
    public static function freeSpace(string $folder): ?int
    {
        $free = \function_exists('disk_free_space') ? @\disk_free_space($folder) : false;

        return $free === false ? null : (int)$free;
    }

    /** Kleinste gesetzte Obergrenze dieser Einstellungen zum Anzeigen, etwa `2 MB`; 0 heißt in der php.ini unbegrenzt. */
    public static function limit(string ...$settings): string
    {
        $limits = \array_filter(\array_map(static fn (string $s): int => self::bytes((string)\ini_get($s)), $settings), static fn (int $n): bool => $n > 0);

        return self::format($limits === [] ? 1073741824 : \min($limits));
    }

    /** Größe zum Anzeigen, etwa `2 MB` */
    public static function format(int $bytes): string
    {
        return $bytes >= 1048576 ? \str_replace(',0', '', \number_format($bytes / 1048576, 1, ',', '.')) . ' MB' : \max(1, \intdiv($bytes, 1024)) . ' KB';
    }

    /** Liest Größenangaben aus der php.ini, etwa `64M`. */
    public static function bytes(string $value): int
    {
        $number = (int)$value;

        return match (\strtoupper(\substr(\trim($value), -1))) {
            'G' => $number * 1073741824, 'M' => $number * 1048576, 'K' => $number * 1024, default => $number,
        };
    }
}
