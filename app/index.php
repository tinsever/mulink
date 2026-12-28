<?php

// Einstieg der Anwendung. Diese Datei bleibt absichtlich einfach, damit sie auch auf altem PHP eine Meldung zeigt.

if (PHP_VERSION_ID < 80102) {
    header('Content-Type: text/html; charset=utf-8');
    header('HTTP/1.1 503 Service Unavailable');
    echo '<!doctype html><html lang="de"><meta charset="utf-8"><title>PHP ist zu alt</title><h1>PHP ist zu alt</h1>'
        . '<p>µLink braucht PHP 8.1.2 oder neuer. Auf diesem Server läuft PHP ' . PHP_VERSION . '.</p>'
        . '<p>Bei den meisten Anbietern stellst du die Version in der Verwaltung des Webspace um.</p></html>';
    exit;
}

$marke = __DIR__ . '/.aktualisierung';
if (is_file($marke) && filemtime($marke) > time() - 900 && !(isset($_GET['x']) && $_GET['x'] === 'pruefung')) {
    header('HTTP/1.1 503 Service Unavailable');
    header('Retry-After: 15');
    header('Refresh: 5');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="de"><meta charset="utf-8"><title>Aktualisierung läuft</title><h1>Aktualisierung läuft</h1>'
        . '<p>Die Anwendung wird gerade aktualisiert. Diese Seite lädt sich gleich neu.</p></html>';
    exit;
}

require __DIR__ . '/src/bootstrap.php';

\MuLink\Standalone\Http\Kernel::main();
