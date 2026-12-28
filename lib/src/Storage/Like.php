<?php

declare(strict_types=1);

namespace MuLink\Storage;

/**
 * Suchmuster für `LIKE ? ESCAPE '!'`. Der Rückstrich taugt nicht als Escape-Zeichen, SQLite kennt ihn nicht.
 */
final class Like
{
    private static function escape(string $text): string
    {
        return \strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /** Ohne Rücksicht auf Groß- und Kleinschreibung, für `LOWER(spalte)`. */
    public static function contains(string $text): string
    {
        return '%' . self::escape(\mb_strtolower($text)) . '%';
    }

    public static function startsWith(string $text): string
    {
        return self::escape($text) . '%';
    }
}
