<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Standalone\App;
use MuLink\Support\Server;
use MuLink\Support\UserError;

/**
 * Sicherungen im Datenordner. Sie sind mit dem Kennwort aus der Konfiguration verschlüsselt.
 */
final class Backups
{
    public function __construct(private readonly App $app)
    {
    }

    private function dir(): string
    {
        return $this->app->paths->prepareData('sicherungen');
    }

    /** @param \MuLink\Node|null $node Abweichende Instanz, etwa vor einer Aktualisierung der Tabellen */
    public function create(string $reason, ?\MuLink\Node $node = null): string
    {
        Server::relax();
        $dir = $this->dir();
        // Reste, die ein abgebrochener Lauf hinterlassen hat. Sie würden sonst mit der Zeit die Platte füllen.
        foreach (\glob($dir . '/*.mu.teil') ?: [] as $file) {
            if ((int)@\filemtime($file) < \time() - 7200) {
                @\unlink($file);
            }
        }
        $name = \gmdate('Y-m-d-His') . '-' . $reason . '-' . \bin2hex(\random_bytes(4)) . '.mu';
        ($node ?? $this->app->node())->backup()->save($dir . '/' . $name, $this->app->config->text('backup_password'));
        @\chmod($dir . '/' . $name, 0640);

        return $name;
    }

    /** @return list<array{name: string, time: int, reason: string, size: int}> neueste zuerst */
    public function list(): array
    {
        $list = [];
        foreach (\glob($this->app->paths->data('sicherungen') . '/*.mu') ?: [] as $file) {
            $name = \basename($file);
            $reason = \preg_match('/^\d{4}-\d{2}-\d{2}-\d{6}-([a-z]+)-/', $name, $m) === 1 ? $m[1] : 'eigene';
            $list[] = ['name' => $name, 'time' => (int)\filemtime($file), 'reason' => $reason, 'size' => (int)\filesize($file)];
        }
        \usort($list, static fn (array $a, array $b): int => [$b['time'], $b['name']] <=> [$a['time'], $a['name']]);

        return $list;
    }

    public function path(string $name): string
    {
        $path = $this->app->paths->data('sicherungen') . '/' . $name;
        if (\preg_match('/^[A-Za-z0-9._-]+\.mu$/', $name) !== 1 || !\is_file($path)) {
            throw UserError::notFound('Diese Sicherung');
        }

        return $path;
    }

    public function delete(string $name): void
    {
        @\unlink($this->path($name));
    }

    /** Behält von jeder Art nur die neuesten. */
    public function prune(int $keep): void
    {
        $seen = [];
        foreach ($this->list() as $file) {
            $seen[$file['reason']] = ($seen[$file['reason']] ?? 0) + 1;
            $limit = match ($file['reason']) {
                'automatisch' => \max(1, $keep), 'aktualisierung' => 3, default => \PHP_INT_MAX,
            };
            if ($seen[$file['reason']] > $limit) {
                $this->delete($file['name']);
            }
        }
    }

    /** Automatische Sicherung, wenn sie fällig ist. */
    public function runIfDue(): void
    {
        $options = $this->app->options();
        $period = match ($options->get('backup_interval')) {
            'daily' => 86400, 'weekly' => 604800, default => 0,
        };
        $now = $this->app->node()->clock->now();
        // Eine Stunde Spielraum, damit der Zeitpunkt nicht jeden Tag nach hinten wandert.
        if ($period === 0 || (int)$options->get('backup_last') > $now - $period + 3600) {
            return;
        }
        $options->set('backup_last', $now);
        try {
            $this->create('automatisch');
            $this->prune((int)$options->get('backup_keep'));
            $options->set('backup_error', '');
            $this->app->node()->settings->set('', 'last_backup', $now);
        } catch (\Throwable $e) {
            $options->set('backup_error', $e instanceof UserError ? $e->getMessage() : 'Unerwarteter Fehler, Einzelheiten stehen im Protokoll.');
            $options->set('backup_last', $now - $period + 7200);
            throw $e;
        }
    }

    public static function limit(string ...$settings): string
    {
        return Server::limit(...$settings);
    }
}
