<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

/**
 * Zeichen aus `assets/icons.svg` unter den Namen von Font Awesome.
 */
final class Icons
{
    /** @var array<string, int>|null */
    private static ?array $names = null;

    public static function has(string $name): bool
    {
        self::$names ??= require __DIR__ . '/icon-names.php';

        return isset(self::$names[$name]);
    }

    public static function svg(string $name, string $sprite, string $class = ''): string
    {
        $name = self::has($name) ? $name : 'circle-dot';

        return '<svg class="app-icon' . ($class === '' ? '' : ' ' . $class) . '" aria-hidden="true" focusable="false"><use href="' . \htmlspecialchars($sprite, \ENT_QUOTES) . '#' . $name . '"/></svg>';
    }
}
