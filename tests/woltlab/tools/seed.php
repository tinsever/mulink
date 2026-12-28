<?php

declare(strict_types=1);

/**
 * Ergänzt eine frische Installation um erfundene Konten und bereitet sie für den Prüfstand vor.
 *
 * Aufruf im Container: php seed.php ORDNER DOMAIN PFAD
 */

use wcf\data\language\LanguageEditor;
use wcf\data\user\User;
use wcf\data\user\UserAction;
use wcf\system\cache\CacheHandler;
use wcf\system\language\LanguageFactory;
use wcf\system\WCF;

[, $folder, $domain, $path] = $argv;
require $folder . '/global.php';

$german = LanguageFactory::getInstance()->getLanguageByCode('de');
(new LanguageEditor($german))->setAsDefault();

$users = [
    'admin' => ['admin-Test-2026', [1, 3, 4], 'admin@example.test'],
    'Leitung' => ['leitung-Test-2026', [1, 3, 5], 'leitung@example.test'],
    'Mia' => ['mia-Test-2026', [1, 3], 'mia@example.test'],
    'Ben' => ['ben-Test-2026', [1, 3], 'ben@example.test'],
];
WCF::getDB()->prepare('UPDATE wcf1_user SET languageID = ?')->execute([$german->languageID]);
foreach ($users as $name => [$password, $groups, $email]) {
    if (User::getUserByUsername($name)->userID === 0) {
        (new UserAction([], 'create', ['data' => ['username' => $name, 'password' => $password, 'email' => $email, 'registrationDate' => 1767225600, 'languageID' => $german->languageID], 'groups' => $groups]))->executeAction();
    }
}
// Mitgelieferte Anwendungen liegen in Unterordnern. Nur der vordere Teil ihres Pfads ändert sich.
$old = '/' . basename($folder) . '/';
$statement = WCF::getDB()->prepare('SELECT packageID, domainPath FROM wcf1_application');
$statement->execute();
foreach ($statement->fetchMap('packageID', 'domainPath') as $packageID => $domainPath) {
    WCF::getDB()->prepare('UPDATE wcf1_application SET domainName = ?, domainPath = ?, cookieDomain = ? WHERE packageID = ?')
        ->execute([$domain, str_starts_with($domainPath, $old) ? $path . substr($domainPath, strlen($old)) : $domainPath, $domain, $packageID]);
}
$config = $folder . '/config.inc.php';
if (!str_contains((string)file_get_contents($config), 'MULINK_ALLOW_INSECURE')) {
    // Der Prüfstand verbindet Rechner in einem privaten Netz. Im Betrieb bleibt das gesperrt.
    file_put_contents($config, "\ndefine('MULINK_ALLOW_INSECURE', true);\n", FILE_APPEND);
}
CacheHandler::getInstance()->flushAll();
$statement = WCF::getDB()->prepare('SELECT groupID, groupName, groupType FROM wcf1_user_group ORDER BY groupID');
$statement->execute();
foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
    echo implode(' ', $row), "\n";
}
