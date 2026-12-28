<?php

declare(strict_types=1);

namespace MuLink\Crypto;

use MuLink\Support\UserError;

/**
 * Verschlüsselt Daten beliebiger Länge. Im Arbeitsspeicher liegt immer nur ein Abschnitt.
 *
 * Auf den Kopf folgen Abschnitte gleicher Länge (`secretstream` aus libsodium, XChaCha20-Poly1305). Jeder hängt von allen
 * vorigen ab, der letzte trägt eine Endmarke. Fehlende, vertauschte, doppelte und abgeschnittene Abschnitte fallen auf.
 */
final class SealedStream
{
    private const CHUNK = 65536;

    /**
     * @param iterable<string> $plain
     * @return \Generator<int, string>
     */
    public static function seal(iterable $plain, #[\SensitiveParameter] string $key): \Generator
    {
        [$state, $header] = \sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        yield $header;
        $rest = '';
        foreach ($plain as $part) {
            $rest .= $part;
            // Ein voller Abschnitt wartet auf den nächsten, denn der letzte braucht die Endmarke.
            while (\strlen($rest) > self::CHUNK) {
                yield \sodium_crypto_secretstream_xchacha20poly1305_push($state, \substr($rest, 0, self::CHUNK));
                $rest = \substr($rest, self::CHUNK);
            }
        }
        yield \sodium_crypto_secretstream_xchacha20poly1305_push($state, $rest, '', \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
    }

    /**
     * @param resource $source steht am Kopf
     * @return \Generator<int, string>
     */
    public static function open($source, #[\SensitiveParameter] string $key): \Generator
    {
        $header = (string)\stream_get_contents($source, \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (\strlen($header) !== \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new UserError('Die Datei ist beschädigt oder unvollständig.', 'file');
        }
        $state = \sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        for ($first = true, $last = false; !$last; $first = false) {
            $sealed = (string)\stream_get_contents($source, self::CHUNK + \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
            $opened = \strlen($sealed) < \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES ? false : \sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed);
            if ($opened === false) {
                throw $first
                    ? new UserError('Das Kennwort passt nicht zu dieser Datei, oder die Datei ist beschädigt.', 'password')
                    : new UserError('Die Datei ist beschädigt oder unvollständig.', 'file');
            }
            [$plain, $tag] = $opened;
            $last = $tag === \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            if ($last && (string)\stream_get_contents($source, 1) !== '') {
                throw new UserError('Die Datei ist beschädigt. Hinter ihrem Ende steht noch etwas.', 'file');
            }
            yield $plain;
        }
    }
}
