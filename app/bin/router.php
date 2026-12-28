<?php

// Regeln für den eingebauten Testserver von PHP. Sie entsprechen der .htaccess. Start: php bin/console server
declare(strict_types=1);

$path = \rawurldecode((string)\parse_url($_SERVER['REQUEST_URI'] ?? '/', \PHP_URL_PATH));
$root = \dirname(__DIR__);
if (
    \preg_match('#^/(daten|lib|src|bin|vendor|module|tests|tools)(/|$)#', $path) === 1
    || (\preg_match('#(^|/)\.#', $path) === 1 && !\str_starts_with($path, '/.well-known/'))
    || \preg_match('#^/(pruefsummen\.txt|paket\.json|composer\.(json|lock)|phpunit\.xml|datenordner\.php|nginx-beispiel\.conf)$#', $path) === 1
) {
    \http_response_code(404);
    \header('Content-Type: text/plain; charset=utf-8');
    echo "Nicht gefunden\n";

    return true;
}
if ($path !== '/' && $path !== '/.well-known/mulink.json' && !\str_ends_with($path, '.php') && \is_file($root . $path)) {
    return false;
}
$script = \in_array($path, ['/cron.php', '/rueckweg.php'], true) && \is_file($root . $path) ? $path : '/index.php';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $script;
$_SERVER['SCRIPT_FILENAME'] = $root . $script;
require $root . $script;

return true;
