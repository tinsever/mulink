<?php

declare(strict_types=1);

namespace MuLink\Standalone\Accounts;

/**
 * Zeitabhängige Einmalcodes nach RFC 6238 (SHA-1, 30 Sekunden, 6 Stellen), wie sie alle üblichen Apps erzeugen.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        return self::base32(\random_bytes(20));
    }

    public static function base32(string $bytes): string
    {
        $bits = '';
        foreach (\str_split($bytes) as $char) {
            $bits .= \str_pad(\decbin(\ord($char)), 8, '0', \STR_PAD_LEFT);
        }
        $text = '';
        foreach (\str_split($bits, 5) as $chunk) {
            $text .= self::ALPHABET[(int)\bindec(\str_pad($chunk, 5, '0'))];
        }

        return $text;
    }

    public static function decode(string $secret): string
    {
        $bits = '';
        foreach (\str_split(\strtoupper((string)\preg_replace('/[\s=-]+/', '', $secret))) as $char) {
            $value = \strpos(self::ALPHABET, $char);
            if ($value === false) {
                throw new \InvalidArgumentException('Ungültiger Schlüssel.');
            }
            $bits .= \str_pad(\decbin($value), 5, '0', \STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (\str_split($bits, 8) as $chunk) {
            if (\strlen($chunk) === 8) {
                $bytes .= \chr((int)\bindec($chunk));
            }
        }

        return $bytes;
    }

    public static function code(string $secret, int $step): string
    {
        $hash = \hash_hmac('sha1', \pack('J', $step), self::decode($secret), true);
        $offset = \ord($hash[19]) & 15;
        $number = \unpack('N', \substr($hash, $offset, 4))[1] & 0x7fffffff;

        return \str_pad((string)($number % 1000000), 6, '0', \STR_PAD_LEFT);
    }

    /**
     * Prüft einen Code und liefert seinen Zeitschritt. Ein Code gilt nur einmal, deshalb muss der Schritt neuer sein
     * als der zuletzt benutzte.
     */
    public static function verify(string $secret, string $input, int $now, int $lastStep = 0): ?int
    {
        $input = (string)\preg_replace('/\D+/', '', $input);
        if (\strlen($input) !== 6) {
            return null;
        }
        $current = \intdiv($now, 30);
        foreach ([$current, $current - 1, $current + 1] as $step) {
            if ($step > $lastStep && \hash_equals(self::code($secret, $step), $input)) {
                return $step;
            }
        }

        return null;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        $issuer = \str_replace(':', ' ', $issuer);

        return 'otpauth://totp/' . \rawurlencode($issuer . ':' . $account) . '?' . \http_build_query(['secret' => $secret, 'issuer' => $issuer], '', '&', \PHP_QUERY_RFC3986);
    }
}
