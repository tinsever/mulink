<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Standalone\App;
use MuLink\Standalone\Configuration;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Aktualisierung über die Oberfläche: Paket prüfen, Dateien austauschen, neue Version anstoßen, notfalls zurück.
 */
final class Updater
{
    private const MAX_BYTES = 209715200;
    private const MAX_FILES = 20000;
    private const KEEP = 604800;

    public function __construct(private readonly App $app)
    {
    }

    /** Grund, warum es über die Oberfläche nicht geht, sonst null. */
    public function obstacle(): ?string
    {
        if ($this->app->config->get('web_update', true) !== true) {
            return 'Die Aktualisierung über die Oberfläche ist in der Konfiguration ausgeschaltet.';
        }
        if (Package::sums($this->app->paths->root) === []) {
            return 'Diese Anwendung läuft direkt aus dem Quelltext. Aktualisiere dort.';
        }
        if (!\class_exists(\ZipArchive::class) && !\class_exists(\PharData::class)) {
            return 'Auf dem Server fehlt die PHP-Erweiterung zip. Lade die neuen Dateien per FTP hoch.';
        }
        foreach (['', '/src', '/lib', '/lib/src', '/assets'] as $dir) {
            if (!\is_writable($this->app->paths->root . $dir)) {
                return 'Die Anwendung darf ihre eigenen Dateien nicht ändern. Lade die neuen Dateien per FTP hoch.';
            }
        }

        return null;
    }

    private function dir(string $id = ''): string
    {
        if ($id !== '' && \preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
            throw UserError::notFound('Dieses Paket');
        }

        return $this->app->paths->prepareData('aktualisierung') . ($id === '' ? '' : '/' . $id);
    }

    /** Per FTP abgelegte Pakete. @return list<string> */
    public function waiting(): array
    {
        return \array_map(\basename(...), \glob($this->app->paths->data('aktualisierung') . '/*.zip') ?: []);
    }

    public function stageUpload(string $content): string
    {
        $file = $this->dir() . '/' . \bin2hex(\random_bytes(8)) . '.zip';
        if (@\file_put_contents($file, $content) !== \strlen($content)) {
            throw new UserError('Das Paket lässt sich nicht speichern. Prüfe den Speicherplatz.', 'package');
        }
        try {
            return $this->stage($file);
        } finally {
            @\unlink($file);
        }
    }

    public function stageWaiting(string $name): string
    {
        if (!\in_array($name, $this->waiting(), true)) {
            throw UserError::notFound('Dieses Paket');
        }

        return $this->stage($this->dir() . '/' . $name);
    }

    /** Packt aus und prüft. */
    private function stage(string $zip): string
    {
        @\set_time_limit(300);
        $id = \bin2hex(\random_bytes(8));
        $stage = $this->dir($id);
        $target = $stage . '/neu';
        \mkdir($target, 0755, true);
        try {
            $this->extract($zip, $target);
            $manifest = Package::manifest($target);
            $version = Package::version($target);
            $sums = Package::sums($target);
            if (($manifest['version'] ?? null) !== $version || !isset($sums['index.php'], $sums['lib/src/Version.php'], $sums['src/bootstrap.php'], $sums['paket.json'])) {
                throw new UserError('Das Paket ist unvollständig.', 'package');
            }
            $different = Package::differences($target, true);
            if ($different !== []) {
                throw new UserError('Das Paket ist beschädigt. Die Prüfsumme von ' . $different[0] . ' stimmt nicht.', 'package');
            }
            $extra = \array_diff(self::files($target), \array_keys($sums), [Package::SUMS]);
            if ($extra !== []) {
                throw new UserError('Das Paket enthält Dateien, die nicht in seiner Liste stehen, zum Beispiel ' . \reset($extra) . '.', 'package');
            }
            foreach (\array_keys($sums) as $file) {
                if (\str_starts_with($file, 'daten/') && !\in_array($file, ['daten/.htaccess', 'daten/index.php'], true)) {
                    throw new UserError('Das Paket enthält Dateien für den Datenordner. Das ist nicht erlaubt.', 'package');
                }
            }
            if (\version_compare($version, Version::NUMBER, '<')) {
                throw new UserError("Das Paket enthält Version {$version}. Installiert ist schon " . Version::NUMBER . '.', 'package');
            }
            if (\version_compare(\PHP_VERSION, (string)($manifest['php'] ?? '8.1.2'), '<')) {
                throw new UserError("Version {$version} braucht PHP {$manifest['php']}. Auf dem Server läuft " . \PHP_VERSION . '.', 'package');
            }
        } catch (\Throwable $e) {
            self::remove($stage);
            throw $e;
        }

        return $id;
    }

    private function extract(string $zip, string $target): void
    {
        $entries = \class_exists(\ZipArchive::class) ? self::zipEntries($zip) : self::pharEntries($zip);
        $bytes = 0;
        $count = 0;
        $prefix = null;
        foreach ($entries as $name => $open) {
            $name = \str_replace('\\', '/', (string)$name);
            if (\str_starts_with($name, '/') || \str_contains($name, "\0") || \preg_match('#(^|/)\.\.(/|$)|^[A-Za-z]:#', $name) === 1) {
                throw new UserError('Das Paket enthält unzulässige Pfade.', 'package');
            }
            // Das Paket darf einen gemeinsamen Hauptordner haben.
            $prefix ??= \preg_match('#^(mulink[^/]*/)#', $name, $m) === 1 ? $m[1] : '';
            if ($prefix !== '') {
                if (!\str_starts_with($name, $prefix)) {
                    throw new UserError('Das Paket hat einen unbekannten Aufbau.', 'package');
                }
                $name = \substr($name, \strlen($prefix));
            }
            if ($name === '' || \str_ends_with($name, '/')) {
                continue;
            }
            $content = $open();
            $bytes += \strlen($content);
            if ($bytes > self::MAX_BYTES || ++$count > self::MAX_FILES) {
                throw new UserError('Das Paket ist zu groß.', 'package');
            }
            $file = $target . '/' . $name;
            if (!\is_dir(\dirname($file)) && !@\mkdir(\dirname($file), 0755, true)) {
                throw new UserError('Das Paket lässt sich nicht auspacken. Prüfe den Speicherplatz.', 'package');
            }
            if (@\file_put_contents($file, $content) !== \strlen($content)) {
                throw new UserError('Das Paket lässt sich nicht auspacken. Prüfe den Speicherplatz.', 'package');
            }
        }
    }

    /** @return iterable<string, callable(): string> */
    private static function zipEntries(string $file): iterable
    {
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            throw new UserError('Die Datei ist kein lesbares ZIP-Archiv.', 'package');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false || $stat['size'] > 52428800) {
                    throw new UserError('Das Paket ist zu groß.', 'package');
                }
                yield $stat['name'] => static fn (): string => (string)$zip->getFromIndex($i);
            }
        } finally {
            $zip->close();
        }
    }

    /** @return iterable<string, callable(): string> */
    private static function pharEntries(string $file): iterable
    {
        try {
            $archive = new \PharData($file);
        } catch (\Throwable) {
            throw new UserError('Die Datei ist kein lesbares ZIP-Archiv.', 'package');
        }
        $base = \strlen('phar://' . \str_replace('\\', '/', $file)) + 1;
        foreach (new \RecursiveIteratorIterator($archive) as $entry) {
            if ($entry->getSize() > 52428800) {
                throw new UserError('Das Paket ist zu groß.', 'package');
            }
            yield \substr(\str_replace('\\', '/', $entry->getPathname()), $base) => static fn (): string => (string)\file_get_contents($entry->getPathname());
        }
    }

    /** @return array{id: string, version: string, changed: int, removed: int, kept: list<string>} */
    public function inspect(string $id): array
    {
        $new = $this->dir($id) . '/neu';
        if (!\is_dir($new)) {
            throw UserError::notFound('Dieses Paket');
        }
        $root = $this->app->paths->root;
        $current = Package::sums($root);
        $sums = Package::sums($new);
        $changed = 0;
        foreach ($sums as $file => $sum) {
            $changed += !\is_file($root . '/' . $file) || \hash_file('sha256', $root . '/' . $file) !== $sum ? 1 : 0;
        }

        return ['id' => $id, 'version' => Package::version($new), 'changed' => $changed, 'removed' => \count(\array_diff_key($current, $sums)), 'kept' => $this->customized($current, $sums)];
    }

    /**
     * @param array<string, string> $current
     * @param array<string, string> $new
     * @return list<string>
     */
    private function customized(array $current, array $new): array
    {
        return \array_values(\array_filter(Package::CUSTOMIZABLE, function (string $file) use ($current, $new): bool {
            $path = $this->app->paths->root . '/' . $file;
            $sum = \is_file($path) ? \hash_file('sha256', $path) : null;

            return $sum !== null && $sum !== ($current[$file] ?? null) && $sum !== ($new[$file] ?? null);
        }));
    }

    /**
     * Tauscht die Dateien aus. Danach darf diese Anfrage keine weiteren Klassen mehr laden.
     *
     * @param string $token öffnet den Rückweg, falls die neue Version nicht startet
     */
    public function apply(string $id, string $token): void
    {
        $lock = Lock::acquire($this->app->paths->data('migration.lock')) ?? throw new UserError('Es läuft gerade schon eine Aktualisierung.');
        try {
            $this->swap($id, $token);
        } finally {
            $lock->release();
        }
    }

    private function swap(string $id, string $token): void
    {
        $obstacle = $this->obstacle();
        if ($obstacle !== null) {
            throw new UserError($obstacle);
        }
        \ignore_user_abort(true);
        @\set_time_limit(600);
        $stage = $this->dir($id);
        $new = $stage . '/neu';
        $root = $this->app->paths->root;
        $info = $this->inspect($id);
        if (Package::differences($new, true) !== []) {
            throw new UserError('Das Paket ist inzwischen beschädigt. Lade es noch einmal hoch.');
        }
        $current = Package::sums($root);
        $sums = Package::sums($new);
        $replace = \array_values(\array_diff([...\array_keys($sums), Package::SUMS], $info['kept']));
        $remove = \array_keys(\array_diff_key($current, $sums));
        foreach ([...$replace, ...$remove] as $file) {
            for ($path = $root . '/' . $file; !\file_exists($path); $path = \dirname($path));
            if (!\is_writable($path) || (\is_file($path) && !\is_writable(\dirname($path)))) {
                throw new UserError("Die Anwendung darf {$file} nicht ändern. Lade die neuen Dateien per FTP hoch.");
            }
        }
        if ($info['version'] !== Version::NUMBER) {
            $this->app->backups()->create('aktualisierung');
        }
        // Alles, was nach dem Austausch noch gebraucht wird, muss vorher geladen sein.
        require_once __DIR__ . '/undo.php';
        \class_exists(SelfRequest::class);
        \class_exists(UserError::class);
        $ping = $this->app->pingUrl();
        $plan = [
            'from' => Version::NUMBER, 'to' => $info['version'], 'data' => $this->app->paths->data, 'files' => [...$replace, ...$remove],
            'added' => \array_values(\array_filter($replace, static fn (string $f): bool => !\is_file($root . '/' . $f))), 'at' => \time(),
        ];
        \file_put_contents($stage . '/plan.json', Codec::json($plan));
        $this->writeUndoScript($stage, $token);
        \file_put_contents($root . '/.aktualisierung', (string)\time());
        try {
            foreach ($replace as $file) {
                $target = $root . '/' . $file;
                if (\is_file($target)) {
                    self::move($target, $stage . '/alt/' . $file, true);
                }
                self::move($new . '/' . $file, $target, false);
            }
            foreach ($remove as $file) {
                if (\is_file($root . '/' . $file)) {
                    self::move($root . '/' . $file, $stage . '/alt/' . $file, true);
                    if (!@\unlink($root . '/' . $file)) {
                        throw new \RuntimeException('Eine Datei lässt sich nicht löschen: ' . \basename($file));
                    }
                }
            }
            if (\function_exists('opcache_reset')) {
                @\opcache_reset();
            }
            $response = SelfRequest::send($ping, '', [], 20, false);
            if ($response !== null && ($response['status'] !== 200 || !\str_contains($response['body'], '"' . $info['version'] . '"'))) {
                throw new \RuntimeException("Die neue Version antwortet nicht richtig (HTTP {$response['status']}).");
            }
        } catch (\Throwable $e) {
            \mulink_undo($root, $stage);
            @\unlink($this->app->paths->data('rueckweg-erlaubt'));
            @\unlink($root . '/rueckweg.php');
            throw new UserError('Die Aktualisierung ist gescheitert und wurde zurückgenommen. ' . ($e instanceof \RuntimeException ? $e->getMessage() : ''));
        }
        @\unlink($root . '/.aktualisierung');
    }

    private static function move(string $from, string $to, bool $keepOriginal): void
    {
        if (!\is_dir(\dirname($to)) && !@\mkdir(\dirname($to), 0755, true) && !\is_dir(\dirname($to))) {
            throw new \RuntimeException('Ein Ordner lässt sich nicht anlegen.');
        }
        if ($keepOriginal) {
            // Kopieren statt verschieben: So fehlt zu keinem Zeitpunkt eine Datei.
            if (!@\copy($from, $to)) {
                throw new \RuntimeException('Eine Datei lässt sich nicht sichern: ' . \basename($from));
            }

            return;
        }
        $temporary = $to . '.neu';
        if (!@\copy($from, $temporary) || !@\rename($temporary, $to)) {
            @\unlink($temporary);
            throw new \RuntimeException('Eine Datei lässt sich nicht ersetzen: ' . \basename($to));
        }
        @\chmod($to, 0644);
    }

    private function writeUndoScript(string $stage, string $token): void
    {
        $code = "<?php\n\n// Rückweg zur vorherigen Version. Die Anwendung löscht diese Datei nach einer Woche.\n"
            . '$root = __DIR__;' . "\n" . '$stage = ' . \var_export($stage, true) . ";\n" . '$expected = ' . \var_export(\hash('sha256', $token), true) . ";\n"
            . \preg_replace('/^<\?php\s*/', '', (string)\file_get_contents(__DIR__ . '/undo.php'))
            . \preg_replace('/^<\?php\s*/', "\n", (string)\file_get_contents(__DIR__ . '/undo-page.php'));
        Configuration::write($this->app->paths->root . '/rueckweg.php', $code);
        @\chmod($this->app->paths->root . '/rueckweg.php', 0644);
    }

    /** Letzte Aktualisierung über die Oberfläche, solange der Rückweg offen ist. @return array<string, mixed>|null */
    public function last(): ?array
    {
        $latest = null;
        foreach (\glob($this->app->paths->data('aktualisierung') . '/*/plan.json') ?: [] as $file) {
            $plan = \json_decode((string)\file_get_contents($file), true);
            if (\is_array($plan) && \is_dir(\dirname($file) . '/alt') && ($plan['to'] ?? '') === Version::NUMBER && ($latest === null || $plan['at'] > $latest['at'])) {
                $latest = $plan + ['id' => \basename(\dirname($file))];
            }
        }

        return $latest;
    }

    public function rollback(string $id): void
    {
        require_once __DIR__ . '/undo.php';
        $stage = $this->dir($id);
        \mulink_undo($this->app->paths->root, $stage);
        @\unlink($this->app->paths->root . '/rueckweg.php');
        @\unlink($stage . '/plan.json');
    }

    public function discard(string $id): void
    {
        self::remove($this->dir($id));
    }

    public function cleanup(): void
    {
        foreach (\glob($this->app->paths->data('aktualisierung') . '/*', \GLOB_ONLYDIR) ?: [] as $dir) {
            if (\filemtime($dir) < \time() - self::KEEP) {
                self::remove($dir);
            }
        }
        $undo = $this->app->paths->root . '/rueckweg.php';
        if (\is_file($undo) && \filemtime($undo) < \time() - self::KEEP) {
            @\unlink($undo);
        }
    }

    /** @return list<string> */
    private static function files(string $dir): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = \str_replace('\\', '/', \substr($file->getPathname(), \strlen($dir) + 1));
        }

        return $files;
    }

    public static function remove(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? @\rmdir($file->getPathname()) : @\unlink($file->getPathname());
        }
        @\rmdir($dir);
    }
}
