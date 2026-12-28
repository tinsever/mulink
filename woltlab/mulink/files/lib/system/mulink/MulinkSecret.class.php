<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use ParagonIE\ConstantTime\Hex;
use wcf\system\WCF;

/**
 * Das Anwendungsgeheimnis verschlüsselt die Staatsschlüssel in der Datenbank.
 *
 * Es liegt wie `config.inc.php` als PHP-Datei im Hauptordner: Beim Aufruf über das Web entsteht eine leere Seite, und
 * wer nur einen Datenbankabzug hat, kann damit keine Schlüssel öffnen. In der Datenbank steht nur ein Prüfwert.
 */
final class MulinkSecret
{
    public const FILE = 'mulink.inc.php';

    /** Vorgänger, falls eine vorhandene Datei ersetzt wurde. */
    private const OLD = 'mulink-alt.inc.php';

    private const CHECK = 'woltlab_secret_check';

    public static function path(): string
    {
        return WCF_DIR . self::FILE;
    }

    public static function read(): ?string
    {
        if (!\is_file(self::path())) {
            return null;
        }
        $secret = include self::path();

        return \is_string($secret) && \strlen($secret) >= 32 ? $secret : null;
    }

    /** Passt das Geheimnis zu den gespeicherten Schlüsseln? */
    public static function isValid(\MuLink\Settings $settings): bool
    {
        $secret = self::read();
        $check = $settings->get('', self::CHECK);

        return $secret !== null && (!\is_string($check) || \hash_equals($check, self::checksum($secret)));
    }

    /** Legt beim Einrichten einmalig ein Geheimnis an. Ein vorhandenes bleibt bestehen. */
    public static function create(\MuLink\Settings $settings): void
    {
        $secret = self::read();
        if ($secret === null) {
            $secret = Hex::encode(\random_bytes(32));
            self::write($secret);
        }
        self::remember($settings, $secret);
    }

    /** Übernimmt ein Geheimnis aus einer Kopie der Datei. */
    public static function import(\MuLink\Settings $settings, string $content): bool
    {
        if (\preg_match('/[\'"]([0-9a-f]{64})[\'"]/', $content, $m) !== 1 && \preg_match('/^\s*([0-9a-f]{64})\s*$/', $content, $m) !== 1) {
            return false;
        }
        $check = $settings->get('', self::CHECK);
        if (\is_string($check) && !\hash_equals($check, self::checksum($m[1]))) {
            return false;
        }
        self::write($m[1]);

        return true;
    }

    /** Ersetzt das Geheimnis. Danach sind die bisherigen Schlüssel unlesbar, also nur vor dem Einspielen einer Sicherung. */
    public static function replace(): string
    {
        $secret = Hex::encode(\random_bytes(32));
        self::write($secret);

        return $secret;
    }

    /** Merkt sich den Prüfwert zum aktuellen Geheimnis. */
    public static function remember(\MuLink\Settings $settings, ?string $secret = null): void
    {
        $settings->set('', self::CHECK, self::checksum($secret ?? (string)self::read()));
    }

    private static function checksum(string $secret): string
    {
        return \hash_hmac('sha256', 'MuLink Prüfwert', $secret);
    }

    private static function write(string $secret): void
    {
        $path = self::path();
        $previous = self::read();
        if ($previous !== null && $previous !== $secret) {
            @\copy($path, WCF_DIR . self::OLD);
            @\chmod(WCF_DIR . self::OLD, \fileperms(WCF_DIR . 'config.inc.php') & 0777);
        }
        $temporary = $path . '.' . Hex::encode(\random_bytes(4)) . '.php';
        $code = "<?php\n\n// Schlüssel für µLink. Gehört zur Datenbank dieses Forums. Beim Umzug mitnehmen und niemandem geben.\nreturn '{$secret}';\n";
        if (@\file_put_contents($temporary, $code) !== \strlen($code)) {
            @\unlink($temporary);

            throw new MulinkException('Die Datei ' . self::FILE . ' lässt sich nicht im Hauptordner des Forums anlegen. Der Webserver braucht dort Schreibrechte.');
        }
        // Dieselben Rechte wie die Zugangsdaten der Datenbank, sonst sperrt sich das Forum auf manchem Webspace selbst aus.
        @\chmod($temporary, \fileperms(WCF_DIR . 'config.inc.php') & 0777);
        if (!@\rename($temporary, $path)) {
            @\unlink($temporary);

            throw new MulinkException('Die Datei ' . self::FILE . ' lässt sich nicht im Hauptordner des Forums anlegen. Der Webserver braucht dort Schreibrechte.');
        }
        WCF::resetZendOpcache($path);
    }

    public static function delete(): void
    {
        foreach ([self::path(), WCF_DIR . self::OLD] as $path) {
            if (\is_file($path)) {
                @\unlink($path);
                WCF::resetZendOpcache($path);
            }
        }
    }
}
