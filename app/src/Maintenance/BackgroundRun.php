<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Standalone\App;
use MuLink\Support\UserError;

/**
 * Hintergrundlauf: Nachrichten zustellen, Fristen prüfen, Module weiterführen, sichern, aufräumen.
 */
final class BackgroundRun
{
    public const SOURCES = ['cli' => 'Cronjob auf dem Server', 'http' => 'Aufruf der Cron-Adresse', 'page' => 'Seitenaufruf', 'manual' => 'von Hand'];

    public function __construct(private readonly App $app)
    {
    }

    /** @return array<string, int>|null Ergebnis oder null, wenn schon ein Lauf arbeitet */
    public function run(string $source, int $seconds): ?array
    {
        $lock = Lock::acquire($this->app->paths->data('lauf.lock'));
        if ($lock === null) {
            return null;
        }
        $start = \microtime(true);
        $options = $this->app->options();
        $node = $this->app->node();
        $now = $node->clock->now();
        $error = '';
        $result = ['messages' => 0, 'jobs' => 0];
        try {
            if ($source === 'cli' || $source === 'http') {
                $options->set('cron_seen', $now);
            }
            $options->set('run', ['at' => $now, 'source' => $source, 'seconds' => 0.0, 'error' => '']);
            $result = $node->run($seconds);
            foreach ([
                fn () => $this->app->backups()->runIfDue(),
                fn () => $this->app->mailer()->digests($this->app->pageUrl(...)),
                fn () => $this->wellKnown($now),
                fn () => $this->cleanup($now),
            ] as $work) {
                try {
                    $work();
                } catch (\Throwable $e) {
                    $error = $e instanceof UserError ? $e->getMessage() : 'Unerwarteter Fehler, Einzelheiten stehen im Protokoll.';
                    $this->app->log->exception($e);
                }
            }
        } catch (\Throwable $e) {
            $error = $e instanceof UserError ? $e->getMessage() : 'Unerwarteter Fehler, Einzelheiten stehen im Protokoll.';
            $this->app->log->exception($e);
        } finally {
            $options->set('run', ['at' => $now, 'source' => $source, 'seconds' => \round(\microtime(true) - $start, 1), 'error' => $error]);
            $lock->release();
        }

        return $result;
    }

    /** Nach einer Seite, wenn kein Cronjob die Arbeit übernimmt oder der Server die Antwort vorher abschließen kann. */
    public function afterPage(bool $finished): void
    {
        $last = (int)($this->app->options()->get('run')['at'] ?? 0);
        $now = $this->app->node()->clock->now();
        $cronWorks = (int)$this->app->options()->get('cron_seen') > $now - 900;
        if ($finished ? $last > $now - 60 : ($cronWorks || $last > $now - 180)) {
            return;
        }
        $this->run('page', $finished ? 20 : 3);
    }

    /**
     * Ob der Cronjob arbeitet. Zustand, Server und Selbsttest urteilen damit gleich.
     *
     * @return array{tone: string, title: string, text: string, at: int, route: string}
     */
    public function cron(): array
    {
        $seen = (int)$this->app->options()->get('cron_seen');

        return ['at' => $seen, 'route' => 'verwaltung/server'] + match (true) {
            $seen === 0 => ['tone' => 'warning', 'title' => 'Es ist kein Cronjob eingerichtet', 'text' => 'Nachrichten gehen nur hinaus, wenn jemand Seiten aufruft.'],
            $seen < $this->app->node()->clock->now() - 3600 => ['tone' => 'warning', 'title' => 'Der Cronjob meldet sich nicht mehr', 'text' => 'Bis er wieder läuft, gehen Nachrichten nur hinaus, wenn jemand Seiten aufruft.'],
            default => ['tone' => 'success', 'title' => 'Der Cronjob arbeitet', 'text' => 'Nachrichten und Fristen laufen von selbst.'],
        };
    }

    /** Stündlich, denn eine andere Instanz auf derselben Domain kann die Datei inzwischen angelegt haben. */
    private function wellKnown(int $now): void
    {
        if ((int)$this->app->options()->get('well_known_at') < $now - 3600) {
            $this->app->options()->set('well_known_at', $now);
            $this->app->wellKnown()->refresh();
        }
    }

    private function cleanup(int $now): void
    {
        $db = $this->app->node()->db;
        $db->run('DELETE FROM {user_session} WHERE expires_at < ?', [$now]);
        $db->run('DELETE FROM {user_device} WHERE expires_at < ?', [$now]);
        $db->run('DELETE FROM {user_token} WHERE expires_at < ? OR uses < 1', [$now]);
        // Nie bestätigte Registrierungen verfallen, damit Name und Adresse wieder frei werden.
        $db->run("DELETE FROM {user} WHERE status = 'unconfirmed' AND created_at < ?", [$now - 3 * 86400]);
        $this->app->updater()->cleanup();
        SelfTest::cleanup($this->app);
    }
}
