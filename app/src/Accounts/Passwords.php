<?php

declare(strict_types=1);

namespace MuLink\Standalone\Accounts;

use MuLink\Support\UserError;

/**
 * Regeln für Kennwörter: lang genug und nicht offensichtlich. Vorgaben zu Sonderzeichen gibt es nicht.
 */
final class Passwords
{
    public const MIN = 10;

    /** Bestandteile häufiger Kennwörter. */
    private const COMMON = [
        'passwort', 'password', 'kennwort', 'geheim', 'qwertz', 'qwerty', 'asdfgh', 'yxcvbn', '123456', '654321', '111111', '000000', 'abcdef', 'iloveyou', 'ichliebedich', 'willkommen', 'welcome', 'letmein', 'administrator', 'admin', 'mulink', 'hallo', 'sommer', 'winter', 'schatz', 'fussball', 'football', 'dragon', 'monkey', 'master', 'changeme',
    ];

    /** @param list<string> $personal Name, E-Mail und Ähnliches */
    public static function check(string $password, array $personal = [], string $field = 'password'): void
    {
        if (\mb_strlen($password) < self::MIN) {
            throw new UserError('Das Kennwort braucht mindestens ' . self::MIN . ' Zeichen.', $field);
        }
        if (\strlen($password) > 72 || \str_contains($password, "\0")) {
            throw new UserError('Das Kennwort ist zu lang. Erlaubt sind höchstens 72 Zeichen, Umlaute zählen doppelt.', $field);
        }
        $lower = \mb_strtolower($password);
        if (\count(\array_unique(\mb_str_split($lower))) < 5) {
            throw new UserError('Dieses Kennwort ist zu leicht zu erraten. Verwende mehr verschiedene Zeichen.', $field);
        }
        // Was nach dem Entfernen bekannter Teile übrig bleibt, muss für sich noch etwas taugen.
        $words = self::COMMON;
        foreach ($personal as $word) {
            $word = \mb_strtolower(\explode('@', $word)[0]);
            if (\mb_strlen($word) >= 3) {
                \array_unshift($words, $word);
            }
        }
        $rest = \str_replace($words, '', $lower);
        if ($rest !== $lower && \mb_strlen((string)\preg_replace('/[\d\W_]+/u', '', $rest)) < 5 && \mb_strlen($rest) < self::MIN) {
            throw new UserError('Dieses Kennwort ist zu leicht zu erraten. Gut sind mehrere Wörter, die nicht zusammengehören.', $field);
        }
    }

    public static function hash(string $password): string
    {
        // bcrypt kennt jeder PHP-Server. So bleiben Kennwörter auch nach einem Umzug gültig.
        return \password_hash($password, \PASSWORD_BCRYPT, ['cost' => self::cost()]);
    }

    public static function verify(string $password, string $hash): bool
    {
        if ($hash === '') {
            // Gleicher Aufwand wie bei einem vorhandenen Konto, damit die Antwortzeit nichts verrät.
            \password_verify($password, '$2y$' . \sprintf('%02d', self::cost()) . '$abcdefghijklmnopqrstuu5Lh4oWHXcmRrpT0m6TqTqg1V3cIhGa2');

            return false;
        }

        return \password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return \password_needs_rehash($hash, \PASSWORD_BCRYPT, ['cost' => self::cost()]);
    }

    private static function cost(): int
    {
        return \defined('MULINK_TEST') ? 4 : 12;
    }
}
