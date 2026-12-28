<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Http\Request;
use wcf\system\application\ApplicationHandler;

/**
 * Hält die Datei `.well-known/mulink.json` im Hauptordner des Forums aktuell. Über sie finden andere Staaten das Forum.
 *
 * Liegt das Forum in einem Unterordner, genügt die Datei dort: Partner suchen zuerst im Hauptverzeichnis der Domain,
 * danach im Ordner aus der Adresse des Staates.
 *
 * Daneben liegt die Beschreibung der Anmeldung für Standardbibliotheken, `.well-known/openid-configuration`.
 */
final class MulinkWellKnown
{
    public const PATH = '.well-known/mulink.json';

    public static function file(): string
    {
        return WCF_DIR . self::PATH;
    }

    public static function url(): string
    {
        return MulinkAddress::base() . self::PATH;
    }

    /** Inhalt der Datei als Text. */
    public static function content(\MuLink\Node $node): string
    {
        return $node->endpoint()->wellKnown()->body;
    }

    /** Schreibt die Datei, wenn sich etwas geändert hat. Falsch, wenn der Ordner nicht beschreibbar ist. */
    public static function write(\MuLink\Node $node): bool
    {
        $state = $node->states()->default();
        if ($state === null) {
            self::delete();

            return true;
        }
        self::put(WCF_DIR . MulinkAddress::OPENID, $node->endpoint()->handle($state, 'openid', new Request('GET', ''))->body);

        return self::put(self::file(), self::content($node));
    }

    private static function put(string $file, string $content): bool
    {
        if (\is_file($file) && @\file_get_contents($file) === $content) {
            return true;
        }
        if (\is_file($file) && !self::isOurs($file)) {
            return false;
        }
        $directory = \dirname($file);
        if (!\is_dir($directory) && !@\mkdir($directory, \fileperms(WCF_DIR . 'lib') & 0777) && !\is_dir($directory)) {
            return false;
        }
        // Erst daneben schreiben, dann umbenennen: Partner sollen nie eine halbe Datei lesen.
        $temporary = $file . '.' . \bin2hex(\random_bytes(4));
        if (@\file_put_contents($temporary, $content) !== \strlen($content)) {
            @\unlink($temporary);

            return false;
        }
        @\chmod($temporary, \fileperms(WCF_DIR . 'lib/system/WCF.class.php') & 0777);
        if (!@\rename($temporary, $file)) {
            @\unlink($temporary);

            return false;
        }

        return true;
    }

    /** Ist die vorhandene Datei aktuell? */
    public static function isCurrent(\MuLink\Node $node): bool
    {
        return \is_file(self::file()) && @\file_get_contents(self::file()) === self::content($node);
    }

    private static function isOurs(string $file): bool
    {
        $data = \json_decode((string)@\file_get_contents($file), true);

        if (\str_ends_with($file, MulinkAddress::OPENID)) {
            // Nur µLink beschreibt die Anmeldung mit diesem Zeichen. Eine andere Anmeldung des Forums bleibt unberührt.
            return \in_array('offices', (array)($data['scopes_supported'] ?? []), true);
        }

        return !\is_array($data) || (($data['software']['name'] ?? '') === MulinkHandler::SOFTWARE);
    }

    public static function delete(): void
    {
        foreach ([WCF_DIR . MulinkAddress::OPENID, self::file()] as $file) {
            if (\is_file($file) && self::isOurs($file)) {
                @\unlink($file);
            }
        }
        // Der Ordner bleibt stehen, wenn dort noch andere Dateien liegen, etwa für Zertifikate.
        if (\is_dir(\dirname(self::file()))) {
            @\rmdir(\dirname(self::file()));
        }
    }

    /** Pfad des Forums auf der Domain, `/` im Hauptverzeichnis. */
    public static function forumPath(): string
    {
        return ApplicationHandler::getInstance()->getApplicationByID(1)->domainPath;
    }
}
