<?php

// Hintergrundlauf für Cronjobs: auf der Kommandozeile `php cron.php`, über das Web `cron.php?key=…`.

if (PHP_VERSION_ID < 80102) {
    echo "µLink braucht PHP 8.1.2 oder neuer.\n";
    exit(1);
}
$marke = __DIR__ . '/.aktualisierung';
if (is_file($marke) && filemtime($marke) > time() - 900) {
    echo "Aktualisierung läuft.\n";
    exit;
}

require __DIR__ . '/src/bootstrap.php';

\MuLink\Standalone\Http\Cron::main();
