<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

/**
 * Einfache Seiten ohne Datenbank: Fehler, Wartung, laufende Aktualisierung.
 */
final class Plain
{
    public static function base(): string
    {
        return \rtrim(\str_replace('\\', '/', \dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
    }

    public static function page(string $title, string $text, int $status = 200, string $more = ''): string
    {
        $e = static fn (string $t): string => \htmlspecialchars($t, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

        return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . $e($title) . '</title>'
            . '<link rel="stylesheet" href="' . $e(self::base()) . (\is_file(\dirname(__DIR__, 2) . '/assets/mu.css') ? '/assets/mu.css' : '/index.php?datei=mu.css') . '"><link rel="stylesheet" href="' . $e(self::base()) . '/assets/app.css"></head><body class="app-plain"><main class="app-card"><h1>' . $e($title) . '</h1><p>' . $e($text) . '</p>' . $more . '</main></body></html>';
    }

    /** @param array<string, string> $headers */
    public static function send(string $title, string $text, int $status, array $headers = [], string $more = ''): void
    {
        if (!\headers_sent()) {
            \http_response_code($status);
            \header('Content-Type: text/html; charset=utf-8');
            \header('Cache-Control: no-store');
            \header("Content-Security-Policy: default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
            \header('X-Content-Type-Options: nosniff');
            \header('Referrer-Policy: same-origin');
            foreach ($headers as $name => $value) {
                \header($name . ': ' . $value);
            }
        }
        echo self::page($title, $text, $status, $more);
    }

    public static function error(string $number): void
    {
        $undo = $_COOKIE['mulink_rueckweg'] ?? '';
        $more = '<p class="app-note">Fehlernummer: ' . \htmlspecialchars($number) . '</p>';
        if (\is_string($undo) && \preg_match('/^[A-Za-z0-9_-]{20,60}$/', $undo) === 1 && \is_file(\dirname(__DIR__, 2) . '/rueckweg.php')) {
            $more .= '<p><a class="mu-button" href="' . \htmlspecialchars(self::base()) . '/rueckweg.php?t=' . $undo . '">Letzte Aktualisierung zurücknehmen</a></p>';
        }
        self::send('Da ist etwas schiefgegangen', 'Die Seite lässt sich gerade nicht anzeigen. Bitte versuche es in einigen Minuten noch einmal. Bleibt der Fehler, nenne den Betreibern die Fehlernummer.', 500, [], $more);
    }
}
