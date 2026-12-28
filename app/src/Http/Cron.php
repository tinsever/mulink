<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

use MuLink\Standalone\App;
use MuLink\Standalone\Log;
use MuLink\Standalone\Paths;
use MuLink\Support\UserError;

final class Cron
{
    public static function main(): void
    {
        $paths = Paths::detect();
        $cli = \PHP_SAPI === 'cli' || !isset($_SERVER['REQUEST_METHOD']);
        $say = static function (string $text, int $status = 200) use ($cli): void {
            if (!$cli) {
                \http_response_code($status);
                \header('Content-Type: text/plain; charset=utf-8');
                \header('Cache-Control: no-store');
                \header('X-Content-Type-Options: nosniff');
            }
            echo $text . "\n";
        };
        if (!$cli) {
            Kernel::guard(new Log($paths->data));
        }
        $app = new App($paths);
        $key = $_GET['key'] ?? '';
        if (!$cli && (!$app->config->isInstalled() || !\is_string($key) || !\hash_equals($app->config->text('cron_key'), $key))) {
            $say('Der Schlüssel fehlt oder ist falsch.', 403);

            return;
        }
        if (!$app->config->isInstalled()) {
            $say('Die Anwendung ist noch nicht eingerichtet.');

            return;
        }
        // Webserver brechen lange Anfragen ab, meist nach 30 Sekunden.
        $limit = (int)\ini_get('max_execution_time');
        $seconds = $cli ? 50 : \max(5, \min(25, ($limit > 0 ? $limit : 30) - 8));
        \ignore_user_abort(true);
        @\set_time_limit(600);
        try {
            if ($app->migration()->isNeeded() && !$app->migration()->run()) {
                $say('Aktualisierung läuft.');

                return;
            }
        } catch (UserError $e) {
            $say('Aktualisierung unterbrochen: ' . $e->getMessage(), 503);

            return;
        }
        $result = $app->backgroundRun()->run($cli ? 'cli' : 'http', $seconds);
        $app->node()->runDeferred();
        $say($result === null ? 'Es läuft schon ein Hintergrundlauf.' : "Fertig. Nachrichten: {$result['messages']}, Aufgaben: {$result['jobs']}.");
    }
}
