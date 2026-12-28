<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Standalone\Accounts\Tables;
use MuLink\Standalone\App;
use MuLink\Storage\Migrator;
use MuLink\Storage\Schema;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Bringt die Datenbank auf den Stand der hochgeladenen Dateien. Es kommen nur Tabellen und Spalten hinzu.
 */
final class Migration
{
    private ?string $fingerprint = null;

    public function __construct(private readonly App $app)
    {
    }

    /** @return array<string, array<string, mixed>> */
    private function tables(): array
    {
        return Schema::core() + $this->app->node()->modules()->tables() + Tables::all();
    }

    /** Ändert sich mit der Version, dem Aufbau der Tabellen und den vorhandenen Modulen. */
    public function fingerprint(): string
    {
        return $this->fingerprint ??= Version::NUMBER . ':' . \substr(\hash('sha256', (string)\json_encode($this->tables())), 0, 24);
    }

    public function isNeeded(): bool
    {
        return $this->app->options()->get('schema') !== $this->fingerprint();
    }

    /** Legt alle Tabellen einer neuen Instanz an. */
    public function install(): void
    {
        (new Migrator($this->app->node()->db))->migrate($this->tables());
        $this->finish('');
    }

    /** @return bool false, wenn gerade ein anderer Aufruf daran arbeitet */
    public function run(bool $withBackup = true): bool
    {
        $lock = Lock::acquire($this->app->paths->data('migration.lock'));
        if ($lock === null) {
            return false;
        }
        try {
            $this->app->options();
            $this->app->node()->settings->forget();
            if (!$this->isNeeded()) {
                return true;
            }
            @\set_time_limit(900);
            $incomplete = Package::differences($this->app->paths->root);
            if ($incomplete !== []) {
                throw new UserError('Es sind noch nicht alle Dateien der neuen Version hochgeladen. Es fehlen oder unterscheiden sich ' . \count($incomplete) . ' Dateien, zum Beispiel ' . $incomplete[0] . '.');
            }
            $old = $this->app->options()->text('version');
            // Nach einem Rückweg sind die Daten neuer als die Dateien. Das ist gewollt und unschädlich.
            $undone = $this->app->paths->data('rueckweg-erlaubt');
            $allowed = \is_file($undone) && \trim((string)\file_get_contents($undone)) === Version::NUMBER;
            if (!$allowed && $old !== '' && \version_compare($old, Version::NUMBER, '>')) {
                throw new UserError("Die Daten stammen aus Version {$old}, die Dateien aus der älteren Version " . Version::NUMBER . '. Lade die neueren Dateien hoch.');
            }
            if ($withBackup && $old !== '' && $old !== Version::NUMBER && !$allowed && !$this->hasFreshBackup()) {
                $this->app->backups()->create('aktualisierung', $this->app->oldNode());
                $this->app->backups()->prune((int)$this->app->options()->get('backup_keep'));
            }
            (new Migrator($this->app->node()->db))->migrate($this->tables());
            $this->finish($old);
            @\unlink($undone);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function hasFreshBackup(): bool
    {
        foreach ($this->app->backups()->list() as $file) {
            if ($file['reason'] === 'aktualisierung' && $file['time'] > \time() - 900) {
                return true;
            }
        }

        return false;
    }

    private function finish(string $old): void
    {
        $node = $this->app->node();
        $options = $this->app->options();
        if ($old !== Version::NUMBER) {
            $options->set('version_history', \array_slice([...(array)$options->get('version_history'), ['version' => Version::NUMBER, 'at' => $node->clock->now()]], -20));
            foreach ($old === '' ? [] : $node->states()->all() as $state) {
                $node->states()->publish($state->id);
                $node->peers()->announceProfile($node->states()->get($state->id));
            }
        }
        $options->set('version', Version::NUMBER);
        $options->set('schema', $this->fingerprint());
    }
}
