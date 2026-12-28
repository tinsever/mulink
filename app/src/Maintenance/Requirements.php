<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Standalone\Paths;

/**
 * Was der Server mitbringen muss. `danger` verhindert den Betrieb, `warning` schränkt ihn ein.
 *
 * @phpstan-type Finding array{title: string, tone: string, text: string}
 */
final class Requirements
{
    /** @return list<Finding> */
    public static function check(Paths $paths): array
    {
        $list = [['title' => 'PHP ' . \PHP_VERSION, 'tone' => \PHP_INT_SIZE >= 8 ? 'success' : 'danger', 'text' => \PHP_INT_SIZE >= 8 ? '' : 'µLink braucht eine 64-Bit-Fassung von PHP.']];
        $missing = \array_values(\array_filter(['mbstring', 'pdo', 'zlib', 'fileinfo'], static fn (string $e): bool => !\extension_loaded($e)));
        $drivers = \class_exists(\PDO::class) ? \array_intersect(\PDO::getAvailableDrivers(), ['sqlite', 'mysql']) : [];
        if ($drivers === []) {
            $missing[] = 'pdo_sqlite oder pdo_mysql';
        }
        $list[] = $missing === []
            ? ['title' => 'Erweiterungen', 'tone' => 'success', 'text' => '']
            : ['title' => 'Es fehlen Erweiterungen', 'tone' => 'danger', 'text' => 'Schalte in der Verwaltung deines Webspace ein: ' . \implode(', ', $missing) . '.'];
        if (!\extension_loaded('curl') && !(\filter_var(\ini_get('allow_url_fopen'), \FILTER_VALIDATE_BOOL) && \extension_loaded('openssl'))) {
            $list[] = ['title' => 'Verbindungen zu anderen Staaten', 'tone' => 'danger', 'text' => 'Dafür braucht PHP die Erweiterung curl.'];
        } elseif (!\extension_loaded('curl')) {
            $list[] = ['title' => 'Verbindungen zu anderen Staaten', 'tone' => 'warning', 'text' => 'Sie funktionieren. Mit der Erweiterung curl sind sie zuverlässiger.'];
        }
        $list[] = \extension_loaded('sodium')
            ? ['title' => 'Verschlüsselung', 'tone' => 'success', 'text' => '']
            : ['title' => 'Verschlüsselung', 'tone' => 'warning', 'text' => 'Sie funktioniert, rechnet aber langsam. Schalte wenn möglich die Erweiterung sodium ein.'];
        if (!\class_exists(\ZipArchive::class) && !\class_exists(\PharData::class)) {
            $list[] = ['title' => 'Aktualisierung über die Oberfläche', 'tone' => 'warning', 'text' => 'Ohne die Erweiterung zip aktualisierst du per FTP.'];
        }
        $list[] = self::storage($paths);

        return $list;
    }

    /** @return Finding */
    private static function storage(Paths $paths): array
    {
        $title = 'Datenordner';
        try {
            $probe = $paths->prepareData() . '/schreibprobe-' . \bin2hex(\random_bytes(4));
            $ok = @\file_put_contents($probe, 'ok') === 2 && @\rename($probe, $probe . '-2');
            @\unlink($probe);
            @\unlink($probe . '-2');
        } catch (\RuntimeException) {
            $ok = false;
        }
        if (!$ok) {
            return ['title' => $title, 'tone' => 'danger', 'text' => 'PHP darf im Ordner ' . \basename($paths->data) . ' nicht schreiben. Setze im FTP-Programm die Rechte des Ordners auf 755, sonst auf 775.'];
        }
        $free = @\disk_free_space($paths->data);
        if ($free !== false && $free < 104857600) {
            return ['title' => $title, 'tone' => 'warning', 'text' => 'Es sind nur noch ' . (int)($free / 1048576) . ' MB frei.'];
        }

        return ['title' => $title, 'tone' => 'success', 'text' => ''];
    }

    /** @param list<Finding> $list */
    public static function isBlocked(array $list): bool
    {
        return \in_array('danger', \array_column($list, 'tone'), true);
    }
}
