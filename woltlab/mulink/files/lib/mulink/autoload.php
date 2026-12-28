<?php

declare(strict_types=1);

/**
 * Lädt nur Klassen aus dem Namensraum `MuLink\`. Fremde Pakete liegen mit eigenem Vorsatz unter `MuLink\Vendor\`,
 * damit andere Plugins dieselben Pakete in anderer Version mitbringen können.
 */
\spl_autoload_register(static function (string $class): void {
    if (!\str_starts_with($class, 'MuLink\\')) {
        return;
    }
    $file = \str_starts_with($class, 'MuLink\\Vendor\\Brick\\Math\\')
        ? __DIR__ . '/vendor/brick/math/' . \str_replace('\\', '/', \substr($class, 25)) . '.php'
        : __DIR__ . '/src/' . \str_replace('\\', '/', \substr($class, 7)) . '.php';
    if (\is_file($file)) {
        require_once $file;
    }
});
