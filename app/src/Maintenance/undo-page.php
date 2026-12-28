<?php

if (!isset($expected, $root, $stage)) {
    http_response_code(404);
    exit;
}
$token = isset($_POST['t']) ? $_POST['t'] : (isset($_GET['t']) ? $_GET['t'] : '');
$allowed = is_string($token) && hash_equals($expected, hash('sha256', $token));
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: no-referrer');
$message = '';
$done = false;
if (!$allowed) {
    http_response_code(404);
    $message = 'Dieser Link ist ungültig oder abgelaufen.';
} elseif (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        mulink_undo($root, $stage);
        $done = true;
        $message = 'Die vorherige Version ist wiederhergestellt.';
        @unlink($stage . '/plan.json');
        @unlink(__FILE__);
    } catch (Throwable $e) {
        http_response_code(500);
        $message = $e->getMessage();
    }
}
echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Vorherige Version</title>'
    . '<style>body{font:1rem/1.5 system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem}button{font:inherit;padding:.6rem 1rem}</style><h1>Vorherige Version</h1>';
if ($message !== '') {
    echo '<p role="status">' . htmlspecialchars($message) . '</p>';
}
if ($done) {
    echo '<p><a href="./">Zur Anwendung</a></p>';
} elseif ($allowed) {
    echo '<p>Damit setzt du die Dateien der Anwendung auf den Stand vor der letzten Aktualisierung zurück. Deine Daten bleiben erhalten.</p>'
        . '<form method="post"><input type="hidden" name="t" value="' . htmlspecialchars($token) . '"><button>Vorherige Version wiederherstellen</button></form>';
}
