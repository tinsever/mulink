<?php

declare(strict_types=1);

// Schwächt nur die Rechenkosten der Kennwörter, damit die Tests schnell laufen.
\define('MULINK_TEST', true);

require __DIR__ . '/../src/bootstrap.php';

\spl_autoload_register(static function (string $class): void {
    $file = \str_starts_with($class, 'MuLink\\Standalone\\Tests\\') ? __DIR__ . '/' . \str_replace('\\', '/', \substr($class, 24)) . '.php' : '';
    if ($file !== '' && \is_file($file)) {
        require $file;
    }
});
