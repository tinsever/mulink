<?php

declare(strict_types=1);

// Gemeinsamer Anfang von index.php, cron.php und bin/console.

if (!\defined('MULINK')) {
    \define('MULINK', true);
}

(static function (): void {
    $root = \dirname(__DIR__);
    // Im Paket liegt die Bibliothek im Anwendungsordner, im Quelltext daneben.
    $library = \is_dir($root . '/lib/src') ? $root . '/lib' : \dirname($root) . '/lib';
    foreach ([$library . '/vendor/autoload.php', $root . '/vendor/autoload.php'] as $file) {
        if (!\is_file($file)) {
            \http_response_code(500);
            \header('Content-Type: text/plain; charset=utf-8');
            echo "Es fehlen Dateien der Anwendung. Bitte lade das Paket noch einmal vollständig hoch.\n";
            exit(1);
        }
        require_once $file;
    }
    \spl_autoload_register(static function (string $class): void {
        if (\str_starts_with($class, 'MuLink\\Standalone\\')) {
            $file = __DIR__ . '/' . \str_replace('\\', '/', \substr($class, 18)) . '.php';
            if (\is_file($file)) {
                require_once $file;
            }
        }
    }, true, true);
})();
