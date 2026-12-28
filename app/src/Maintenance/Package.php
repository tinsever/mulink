<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Support\UserError;

/**
 * Ein ausgepacktes Paket der Anwendung mit seiner Liste von Prüfsummen.
 */
final class Package
{
    public const SUMS = 'pruefsummen.txt';

    /** Darf der Betreiber anpassen. Eigene Fassungen bleiben bei Aktualisierungen erhalten. */
    public const CUSTOMIZABLE = ['.htaccess'];

    /** @return array<string, string> Datei → SHA-256, leer im Quelltext ohne Liste */
    public static function sums(string $dir): array
    {
        $file = $dir . '/' . self::SUMS;
        $sums = [];
        foreach (\is_file($file) ? (array)\file($file, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) : [] as $line) {
            if (\preg_match('/^([0-9a-f]{64})  (.+)$/', (string)$line, $m) === 1) {
                $sums[$m[2]] = $m[1];
            }
        }

        return $sums;
    }

    /** Dateien, die fehlen oder vom Paket abweichen. @return list<string> */
    public static function differences(string $dir, bool $strict = false): array
    {
        $different = [];
        foreach (self::sums($dir) as $file => $sum) {
            $path = $dir . '/' . $file;
            if (!\is_file($path) || \hash_file('sha256', $path) !== $sum) {
                if ($strict || !\in_array($file, self::CUSTOMIZABLE, true) || !\is_file($path)) {
                    $different[] = $file;
                }
            }
        }

        return $different;
    }

    /** Liest die Version, ohne Code aus dem Paket auszuführen. */
    public static function version(string $dir): string
    {
        $file = $dir . '/lib/src/Version.php';
        if (!\is_file($file) || \preg_match("/NUMBER = '([0-9A-Za-z.+-]+)'/", (string)\file_get_contents($file), $m) !== 1) {
            throw new UserError('Die Datei ist kein Paket von µLink Standalone.', 'package');
        }

        return $m[1];
    }

    /** @return array<string, mixed> */
    public static function manifest(string $dir): array
    {
        $data = \is_file($dir . '/paket.json') ? \json_decode((string)\file_get_contents($dir . '/paket.json'), true) : null;
        if (!\is_array($data) || ($data['name'] ?? null) !== 'mulink-standalone') {
            throw new UserError('Die Datei ist kein Paket von µLink Standalone.', 'package');
        }

        return $data;
    }
}
