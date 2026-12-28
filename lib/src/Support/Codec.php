<?php

declare(strict_types=1);

namespace MuLink\Support;

/**
 * Kodierungen, die der Standard verwendet.
 */
final class Codec
{
    private const BASE32 = 'abcdefghijklmnopqrstuvwxyz234567';

    /** So viele Listen und Objekte darf ein fremdes JSON-Dokument enthalten. Millionen leerer Listen passen in jede Nachricht, aber nicht in den Speicher. */
    public const MAX_PARTS = 50000;

    public static function b64(string $bytes): string
    {
        return \rtrim(\strtr(\base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function unb64(string $text): string
    {
        if ($text === '' || \preg_match('/^[A-Za-z0-9_-]+$/D', $text) !== 1 || \strlen($text) % 4 === 1) {
            throw new ProtocolError('invalid_request', 'Ungültige Base64url-Kodierung.');
        }
        $bytes = \base64_decode(\strtr($text, '-_', '+/'), true);
        if ($bytes === false || self::b64($bytes) !== $text) {
            throw new ProtocolError('invalid_request', 'Ungültige Base64url-Kodierung.');
        }

        return $bytes;
    }

    /** Base32 nach RFC 4648 in Kleinbuchstaben und ohne Auffüllzeichen. */
    public static function b32(string $bytes): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;
        foreach (\str_split($bytes) as $char) {
            $buffer = ($buffer << 8) | \ord($char);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= self::BASE32[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $out .= self::BASE32[($buffer << (5 - $bits)) & 31];
        }

        return $out;
    }

    /** SHA-256 in hexadezimalen Kleinbuchstaben. */
    public static function digest(string $bytes): string
    {
        return \hash('sha256', $bytes);
    }

    public static function uuid(): string
    {
        $b = \random_bytes(16);
        $b[6] = \chr((\ord($b[6]) & 0x0f) | 0x40);
        $b[8] = \chr((\ord($b[8]) & 0x3f) | 0x80);

        return \vsprintf('%s%s-%s-%s-%s-%s%s%s', \str_split(\bin2hex($b), 4));
    }

    /** Kennung, die zu denselben Angaben immer gleich ausfällt, etwa für den Schritt eines doppelt gesendeten Formulars. */
    public static function uuidFrom(string $seed): string
    {
        $b = \substr(\hash('sha256', $seed, true), 0, 16);
        $b[6] = \chr((\ord($b[6]) & 0x0f) | 0x80);
        $b[8] = \chr((\ord($b[8]) & 0x3f) | 0x80);

        return \vsprintf('%s%s-%s-%s-%s-%s%s%s', \str_split(\bin2hex($b), 4));
    }

    public static function isUuid(mixed $value): bool
    {
        return \is_string($value)
            && \preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1;
    }

    /** Zufälliger lokaler Teil einer Kennung (16 Zeichen, 80 Bit). */
    public static function localId(): string
    {
        return self::b32(\random_bytes(10));
    }

    public static function token(int $bytes = 32): string
    {
        return self::b64(\random_bytes($bytes));
    }

    public static function json(mixed $value): string
    {
        return \json_encode(
            $value,
            \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION
        );
    }

    /** @return array<string, mixed> */
    public static function object(string $json): array
    {
        $value = self::value($json);
        // Leeres Objekt und leere Liste sehen nach dem Lesen gleich aus. Den Unterschied zeigt nur der Text.
        if (!\is_array($value) || !\str_starts_with(\ltrim($json, " \t\r\n"), '{')) {
            throw new ProtocolError('invalid_request', 'Erwartet wurde ein JSON-Objekt.');
        }

        return $value;
    }

    /** Liest einen beliebigen JSON-Wert aus fremder Hand. */
    public static function value(string $json): mixed
    {
        if (!self::isLight($json)) {
            throw new ProtocolError('too_large', 'Der Inhalt besteht aus zu vielen einzelnen Teilen.');
        }
        try {
            return \json_decode($json, true, 64, \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new ProtocolError('invalid_request', 'Der Inhalt ist kein gültiges JSON.');
        }
    }

    /** Bleibt ein JSON-Text unter der Grenze für Listen und Objekte? `$slack` dehnt sie. */
    public static function isLight(string $json, float $slack = 1): bool
    {
        if (self::parts($json) <= self::MAX_PARTS * $slack) {
            return true;
        }
        // Klammern in Texten zählen nicht mit.
        $bare = \preg_replace('/"[^"]*+"/', '', \str_replace(['\\\\', '\"'], '', $json));

        return $bare !== null && self::parts($bare) <= self::MAX_PARTS * $slack;
    }

    private static function parts(string $json): int
    {
        return \substr_count($json, '[') + \substr_count($json, '{');
    }

    /** So viel Arbeitsspeicher braucht ein JSON-Text nach dem Lesen ungefähr, in Byte. Kleine Listen brauchen ein Vielfaches ihrer Länge. */
    public static function weight(string $json): int
    {
        return \strlen($json) + 400 * self::parts($json);
    }

    /** Gleicher Inhalt, auch wenn die Felder in anderer Reihenfolge stehen. */
    public static function same(mixed $a, mixed $b): bool
    {
        if (!\is_array($a) || !\is_array($b)) {
            return $a === $b;
        }
        if (\count($a) !== \count($b)) {
            return false;
        }
        foreach ($a as $key => $value) {
            if (!\array_key_exists($key, $b) || !self::same($value, $b[$key])) {
                return false;
            }
        }

        return true;
    }

    /** Text aus fremder Hand. Alles andere wird zu `$default`, zu lange Texte werden gekürzt. */
    public static function text(mixed $value, int $max, string $default = ''): string
    {
        return \is_string($value) ? \mb_substr($value, 0, $max) : $default;
    }

    /** Liest gespeichertes JSON ohne Fehler bei leeren Feldern. */
    public static function stored(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $value = \json_decode($json, true);

        return \is_array($value) ? $value : [];
    }
}
