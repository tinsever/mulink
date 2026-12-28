<?php

declare(strict_types=1);

namespace MuLink\Crypto;

use MuLink\Support\UserError;

/**
 * Verschlüsselt geheime Schlüssel in der Datenbank. Aus einem Kennwort macht es den Schlüssel einer Sicherung.
 */
final class Vault
{
    private string $key;

    public function __construct(string $appSecret)
    {
        if (\strlen($appSecret) < 32) {
            throw new \InvalidArgumentException('Das Anwendungsgeheimnis muss mindestens 32 Zeichen lang sein.');
        }
        $this->key = \hash('sha256', 'mulink-vault:' . $appSecret, true);
    }

    public function seal(string $plain): string
    {
        $nonce = \random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return \base64_encode($nonce . \sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function open(string $sealed): string
    {
        $raw = (string)\base64_decode($sealed, true);
        $size = \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $plain = \strlen($raw) > $size + \SODIUM_CRYPTO_SECRETBOX_MACBYTES
            ? \sodium_crypto_secretbox_open(\substr($raw, $size), \substr($raw, 0, $size), $this->key)
            : false;
        if ($plain === false) {
            throw new \RuntimeException('Ein gespeicherter Schlüssel lässt sich nicht öffnen. Passt das Anwendungsgeheimnis noch zur Datenbank?');
        }

        return $plain;
    }

    /**
     * Öffnet die frühere Form einer Sicherung: eine Datei am Stück. Neue Dateien schreibt `SealedStream`.
     */
    public static function openWhole(string $sealed, string $nonce, #[\SensitiveParameter] string $key): string
    {
        $plain = \strlen($nonce) === \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES && \strlen($sealed) > \SODIUM_CRYPTO_SECRETBOX_MACBYTES
            ? \sodium_crypto_secretbox_open($sealed, $nonce, $key)
            : false;
        if ($plain === false) {
            throw new UserError('Das Kennwort passt nicht zu dieser Datei, oder die Datei ist beschädigt.', 'password');
        }

        return $plain;
    }

    /** PBKDF2, weil es auch ohne die Erweiterung sodium in vertretbarer Zeit läuft. */
    public static function passwordKey(#[\SensitiveParameter] string $password, string $salt): string
    {
        // Dasselbe Ergebnis, mit OpenSSL etwa fünfzehnmal so schnell.
        $key = \function_exists('openssl_pbkdf2') ? \openssl_pbkdf2($password, $salt, 32, 600000, 'sha256') : false;

        return $key === false ? \hash_pbkdf2('sha256', $password, $salt, 600000, 32, true) : $key;
    }
}
