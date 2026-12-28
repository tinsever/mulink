<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

use MuLink\Support\UserError;

/**
 * Vorschaltserver wie Traefik, Pangolin oder ein Tunnel reichen Anfragen weiter und nennen den Besucher in eigenen
 * Köpfen. Diese Köpfe kann jeder mitschicken. Sie gelten deshalb nur, wenn die Anfrage von einem eingetragenen
 * Vorschaltserver kommt.
 */
final class Proxies
{
    private const HEADERS = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_SSL', 'HTTP_FRONT_END_HTTPS'];

    /** Adresse, von der die Anfrage wirklich kam */
    private static string $sender = '';

    private static bool $isTrusted = false;

    /** Hat jemand Angaben über einen Besucher mitgeschickt, denen dieser Server nicht glaubt? */
    private static bool $ignored = false;

    private static bool $claimsHttps = false;

    /** Setzt `REMOTE_ADDR` auf den Besucher und entfernt Angaben, denen niemand glauben darf. @param list<string> $trusted */
    public static function apply(array $trusted): void
    {
        self::$sender = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        self::$isTrusted = self::isIn(self::$sender, $trusted);
        self::$ignored = !self::$isTrusted && ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') !== '';
        self::$claimsHttps = Input::isHttps();
        if (!self::$isTrusted) {
            foreach (self::HEADERS as $name) {
                unset($_SERVER[$name]);
            }

            return;
        }
        // Jeder Vorschaltserver hängt rechts an, wen er gesehen hat. Links davon kann der Besucher alles behaupten.
        $visitor = self::$sender;
        foreach (\array_reverse(\explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))) as $entry) {
            $address = self::address($entry);
            if ($address === null) {
                break;
            }
            $visitor = $address;
            if (!self::isIn($address, $trusted)) {
                break;
            }
        }
        $_SERVER['REMOTE_ADDR'] = $visitor;
    }

    /** Behauptet die Anfrage HTTPS, auch wenn das niemand bestätigt? Das genügt, um nicht umzuleiten. */
    public static function claimsHttps(): bool
    {
        return self::$claimsHttps;
    }

    /**
     * Stand dieser Anfrage für Einstellungen und Selbsttest.
     *
     * @return array{sender: string, visitor: string, trusted: bool, problem: string} problem: leer, `unlisted`, `silent` oder `chain`
     */
    public static function state(): array
    {
        $visitor = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $problem = match (true) {
            self::$ignored => 'unlisted',
            // Ein Besucher aus dem Internet hat nie eine Adresse aus dem eigenen Netz.
            self::isPrivate($visitor) => self::$isTrusted ? ($visitor === self::$sender ? 'silent' : 'chain') : 'silent',
            default => '',
        };

        return ['sender' => self::$sender, 'visitor' => $visitor, 'trusted' => self::$isTrusted, 'problem' => $problem];
    }

    /** Hält der Server alle Besucher für einen einzigen? Dann sperrt einer mit Fehlversuchen alle anderen aus. Leer, wenn nicht. */
    public static function warning(): string
    {
        $state = self::state();
        $why = 'Alle Besucher haben für diesen Server dieselbe Adresse. Zu viele Anfragen oder Fehlversuche eines einzelnen bremsen dann alle.';

        return match ($state['problem']) {
            '' => '',
            'unlisted' => "{$why} Gehört {$state['sender']} zu deinem Vorschaltserver, trage die Adresse unter „Server“, „Vorschaltserver“ ein.",
            'chain' => "{$why} Vor dem eingetragenen Vorschaltserver steht noch einer mit der Adresse {$state['visitor']}. Trage ihn unter „Server“, „Vorschaltserver“ ebenfalls ein.",
            default => "{$why} {$state['sender']} nennt die Adresse des Besuchers nicht. Stelle dort ein, dass der Kopf X-Forwarded-For mitgeschickt wird.",
        };
    }

    private static function isPrivate(string $ip): bool
    {
        return $ip !== '' && \filter_var($ip, \FILTER_VALIDATE_IP) !== false && self::isIn($ip, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '127.0.0.0/8', 'fc00::/7', '::1']);
    }

    /** Adresse aus einem Eintrag, auch mit Port oder Klammern. */
    private static function address(string $entry): ?string
    {
        $entry = \trim($entry, " \t\"");
        if (\preg_match('/^\[([0-9a-f:.]+)\](:\d+)?$/iD', $entry, $m) === 1 || \preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/D', $entry, $m) === 1) {
            $entry = $m[1];
        }

        return \filter_var($entry, \FILTER_VALIDATE_IP) === false ? null : $entry;
    }

    /** @param list<string> $networks einzelne Adressen und Netze wie `10.0.0.0/8` */
    public static function isIn(string $ip, array $networks): bool
    {
        $bytes = self::bytes($ip);
        if ($bytes === null) {
            return false;
        }
        foreach ($networks as $network) {
            [$base, $length] = \explode('/', $network, 2) + ['', null];
            $start = self::bytes($base);
            if ($start === null || \strlen($start) !== \strlen($bytes)) {
                continue;
            }
            $length = $length === null ? \strlen($bytes) * 8 : (int)$length;
            $whole = \intdiv($length, 8);
            $mask = 0xff << (8 - $length % 8) & 0xff;
            if (\substr($bytes, 0, $whole) === \substr($start, 0, $whole) && ($length % 8 === 0 || (\ord($bytes[$whole]) & $mask) === (\ord($start[$whole]) & $mask))) {
                return true;
            }
        }

        return false;
    }

    /** `::ffff:10.0.0.1` ist dieselbe Adresse wie `10.0.0.1`. */
    private static function bytes(string $ip): ?string
    {
        $bytes = \filter_var($ip, \FILTER_VALIDATE_IP) === false ? null : (string)\inet_pton($ip);

        return $bytes !== null && \strlen($bytes) === 16 && \str_starts_with($bytes, \str_repeat("\0", 10) . "\xff\xff") ? \substr($bytes, 12) : $bytes;
    }

    /** Liest die Eingabe eines Betreibers, eine Angabe je Zeile. @return list<string> */
    public static function parse(string $text): array
    {
        $networks = [];
        foreach (\preg_split('/[\s,;]+/', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            [$base, $length] = \explode('/', $entry, 2) + ['', null];
            $bytes = self::bytes($base);
            if ($bytes === null || ($length !== null && (\preg_match('/^\d{1,3}$/D', $length) !== 1 || (int)$length > \strlen($bytes) * 8 || (\strlen($bytes) === 4 && \str_contains($base, ':'))))) {
                throw new UserError("„{$entry}“ ist keine Adresse und kein Netz. Richtig wäre zum Beispiel 10.0.0.5 oder 172.18.0.0/16.", 'proxies');
            }
            if ($length !== null && (int)$length < (\strlen($bytes) === 4 ? 8 : 7)) {
                throw new UserError("Das Netz „{$entry}“ ist zu groß. Dann könnten Fremde ihre Adresse fälschen.", 'proxies');
            }
            $networks[] = \strtolower($entry);
        }
        if (\count($networks) > 100) {
            throw new UserError('Möglich sind höchstens 100 Angaben.', 'proxies');
        }

        return \array_values(\array_unique($networks));
    }
}
