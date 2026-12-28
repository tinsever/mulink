<?php

declare(strict_types=1);

/**
 * Verteilt die Vorgangsarten aus spec/types an Bibliothek und Module.
 *
 * Aufruf: php scripts/sync-types.php [--check]
 */
$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$targets = [];
foreach (glob("{$root}/modules/*/module.json") ?: [] as $file) {
    $manifest = json_decode((string)file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
    foreach ($manifest['standardTypes'] ?? [] as $type) {
        $targets[$type] = dirname($file) . '/types';
    }
}
$wrong = 0;
foreach (glob("{$root}/spec/types/*.json") ?: [] as $source) {
    $type = basename($source, '.json');
    $target = ($targets[$type] ?? "{$root}/lib/resources/types") . "/{$type}.json";
    if (is_file($target) && file_get_contents($target) === file_get_contents($source)) {
        continue;
    }
    $wrong++;
    echo ($check ? 'Abweichung: ' : 'Aktualisiert: ') . substr($target, strlen($root) + 1) . "\n";
    if (!$check) {
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        copy($source, $target);
    }
}
exit($check && $wrong > 0 ? 1 : 0);
