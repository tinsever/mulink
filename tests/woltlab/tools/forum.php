<?php

declare(strict_types=1);

/**
 * Eingriffe, die ein Browser nicht vornehmen kann. Aufruf im Container als www-data:
 *
 *   php forum.php ORDNER option NAME WERT     Option des Forums setzen
 *   php forum.php ORDNER sql ANWEISUNG [WERT…] Anweisung ausführen, Ergebnis als JSON
 *   php forum.php ORDNER setting NAME [WERT]   Einstellung von µLink lesen oder setzen
 *   php forum.php ORDNER url ROUTE             Adresse einer Seite von µLink
 *   php forum.php ORDNER run                   Hintergrundlauf ohne Anfrage aus dem Web
 *   php forum.php ORDNER queue                 Warteschlange des Forums abarbeiten, etwa E-Mails
 *   php forum.php ORDNER clear                 Zwischenspeicher leeren
 *   php forum.php ORDNER create NAME           Mitglied anlegen
 *   php forum.php ORDNER rename NAME NEU       Mitglied umbenennen
 *   php forum.php ORDNER delete NAME           Mitglied löschen
 *   php forum.php ORDNER count ANZAHL          Zähler in einzelnen Transaktionen mit zwei Sperren erhöhen
 *   php forum.php ORDNER loaded                Dateien der Bibliothek, die eine normale Seite lädt
 */

use wcf\data\option\OptionEditor;
use wcf\data\user\User;
use wcf\data\user\UserAction;
use wcf\system\background\BackgroundQueueHandler;
use wcf\system\cache\CacheHandler;
use wcf\system\mulink\MulinkConnection;
use wcf\system\mulink\MulinkHandler;
use wcf\system\WCF;

[, $folder, $command] = $argv;
$rest = array_slice($argv, 3);
require $folder . '/global.php';

switch ($command) {
    case 'option':
        OptionEditor::import([$rest[0] => $rest[1]]);
        OptionEditor::resetCache();
        break;
    case 'sql':
        $statement = WCF::getDB()->prepare($rest[0]);
        $statement->execute(array_slice($rest, 1));
        echo json_encode(preg_match('/^\s*(SELECT|SHOW)/i', $rest[0]) === 1 ? $statement->fetchAll(PDO::FETCH_ASSOC) : $statement->getAffectedRows(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        break;
    case 'setting':
        MulinkHandler::loadLibrary();
        $settings = MulinkHandler::getInstance()->settings();
        if (isset($rest[1])) {
            $settings->set('', $rest[0], json_decode($rest[1], true));
        }
        echo json_encode($settings->get('', $rest[0]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        break;
    case 'url':
        $node = MulinkHandler::getInstance()->node();
        echo json_encode($node->config->urls->page($rest[0], $node->states()->default()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        break;
    case 'run':
        echo json_encode(MulinkHandler::getInstance()->run(20));
        break;
    case 'queue':
        for ($i = 0; $i < 200 && BackgroundQueueHandler::getInstance()->performNextJob(); $i++);
        echo $i;
        break;
    case 'clear':
        CacheHandler::getInstance()->flushAll();
        break;
    case 'create':
        (new UserAction([], 'create', ['data' => ['username' => $rest[0], 'password' => 'kurz-Test-2026', 'email' => 'kurz@example.test'], 'groups' => [1, 3]]))->executeAction();
        break;
    case 'rename':
        (new UserAction([User::getUserByUsername($rest[0])], 'update', ['data' => ['username' => $rest[1]]]))->executeAction();
        break;
    case 'delete':
        (new UserAction([User::getUserByUsername($rest[0])], 'delete'))->executeAction();
        break;
    case 'count':
        MulinkHandler::loadLibrary();
        $db = new MulinkConnection();
        $db->insertIfMissing('setting', ['state_id' => '', 'name' => 'probe', 'value' => 0]);
        for ($i = 0; $i < (int)$rest[0]; $i++) {
            $db->transaction(static function () use ($db, $i): void {
                // Wechselnde Reihenfolge erzwingt Verklemmungen.
                foreach ($i % 2 === getmypid() % 2 ? ['probe:a', 'probe:b'] : ['probe:b', 'probe:a'] as $name) {
                    $db->lock($name);
                    usleep(500);
                }
                $value = (int)$db->value('SELECT value FROM {setting} WHERE state_id = ? AND name = ?', ['', 'probe']);
                $db->update('setting', ['value' => $value + 1], ['state_id' => '', 'name' => 'probe']);
            });
        }
        break;
    case 'loaded':
        // Hier lief schon der Start des Forums samt aller Ereignisse, aber noch keine Seite von µLink.
        echo json_encode(array_values(array_filter(get_included_files(), static fn (string $f): bool => str_contains($f, '/lib/mulink') || str_contains($f, 'mulink.inc.php'))));
        break;
    default:
        exit(2);
}
