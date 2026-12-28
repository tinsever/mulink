<?php

// Nimmt eine Aktualisierung zurück. Diese Funktion kommt ohne weitere Klassen aus, weil sie auch dann laufen muss,
// wenn die neue Version nicht startet. Der Text wird in rueckweg.php übernommen.
function mulink_undo(string $root, string $stage): void
{
    $plan = json_decode((string)@file_get_contents($stage . '/plan.json'), true);
    if (!is_array($plan) || !isset($plan['files'])) {
        throw new RuntimeException('Der Plan der Aktualisierung fehlt.');
    }
    $failed = [];
    foreach (array_reverse($plan['files']) as $file) {
        $target = $root . '/' . $file;
        $old = $stage . '/alt/' . $file;
        if (is_file($old)) {
            if (!is_dir(dirname($target))) {
                @mkdir(dirname($target), 0755, true);
            }
            if (!@rename($old, $target) && !(@copy($old, $target) && @unlink($old))) {
                $failed[] = $file;
            }
        } elseif (in_array($file, $plan['added'], true) && is_file($target) && !@unlink($target)) {
            $failed[] = $file;
        }
    }
    @file_put_contents($plan['data'] . '/rueckweg-erlaubt', (string)$plan['from']);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    @unlink($root . '/.aktualisierung');
    if ($failed !== []) {
        throw new RuntimeException('Diese Dateien ließen sich nicht zurücksetzen: ' . implode(', ', array_slice($failed, 0, 5)));
    }
}
