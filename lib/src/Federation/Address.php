<?php

declare(strict_types=1);

namespace MuLink\Federation;

use MuLink\Support\UserError;

/**
 * Lesbare Adressen: `navaria.example` oder `host.example/navaria` für Staaten, `clara@navaria.example` für Teilnehmer.
 */
final class Address
{
    public const LOCAL = '/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/D';

    /** Bringt eine Eingabe in die Normalform der Staatsadresse. */
    public static function state(string $input): string
    {
        $value = \trim($input);
        $value = (string)\preg_replace('#^https?://#i', '', $value);
        $value = (string)\preg_replace('/[?#].*$/D', '', $value);
        $value = (string)\preg_replace('#/(\.well-known/mulink\.json|index\.php)?/*$#D', '', $value);
        [$host, $path] = \array_pad(\explode('/', $value, 2), 2, '');
        $host = (string)\preg_replace('/:443$/D', '', \strtolower($host));
        if (\function_exists('idn_to_ascii') && \preg_match('/[^\x20-\x7e]/', $host) === 1) {
            $host = (string)\idn_to_ascii($host);
        }
        $path = \trim($path, '/');
        if (
            \preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*|\[[0-9a-f:]+\])(?::\d{1,5})?$/D', $host) !== 1
            || ($path !== '' && \preg_match('#^(?:(?!\.{1,2}(?:/|$))[A-Za-z0-9._~-]+(?:/|$))+$#D', $path) !== 1)
            || \strlen($host . $path) > 200
        ) {
            throw new UserError('Das ist keine gültige Adresse. Beispiel: navaria.example', 'address');
        }

        return $path === '' ? $host : $host . '/' . $path;
    }

    /**
     * Staatsadressen, zu denen eine eingegebene Adresse oder ein Link auf eine Seite des Staates gehören kann. Die
     * wahrscheinlichste steht vorn. Ohne `https://` gilt die Eingabe als genaue Adresse.
     *
     * @return list<string>
     */
    public static function guesses(string $input): array
    {
        $input = \trim($input);
        if (\preg_match('#^https?://#i', $input) !== 1) {
            return [self::state($input)];
        }
        // Ohne freundliche Adressen steht die Seite hinter dem Fragezeichen: `index.php?r=navaria/post` oder `index.php?mulink/~navaria/post/`.
        [$path, $query] = \array_pad(\explode('?', (string)\preg_replace('#^https?://#i', '', $input), 2), 2, '');
        $path = (string)\preg_replace('#(/index\.php)?/*(\#.*)?$#D', '', $path);
        if (\preg_match('#(?:^|&)r=([^&\#]*)#', $query, $route) === 1) {
            $path .= '/' . \rawurldecode($route[1]);
        }
        $parts = \array_values(\array_filter(\explode('/', $path), static fn (string $p): bool => $p !== ''));
        // Eine Tilde kennzeichnet das Kürzel des Staates. Was danach kommt, gehört zur Seite.
        $handle = \preg_match('#^[^&=]*/~([a-z0-9-]+)(?:[/&]|$)#', $query, $m) === 1 ? $m[1] : null;
        foreach ($parts as $i => $part) {
            if ($handle === null && \str_starts_with($part, '~')) {
                $handle = \substr($part, 1);
                $parts = \array_slice($parts, 0, $i);
            }
        }
        // Tiefer als so liegt kein Staat.
        $parts = \array_slice($parts, 0, 5);
        $found = [];
        for ($count = \count($parts); $count > 0; $count--) {
            $base = \implode('/', \array_slice($parts, 0, $count));
            foreach ($handle === null ? [$base] : ["{$base}/{$handle}", $base] as $address) {
                try {
                    $found[] = self::state($address);
                } catch (UserError) {
                    // Seiten dürfen Zeichen enthalten, die in keiner Staatsadresse vorkommen.
                }
            }
        }

        return $found === [] ? [self::state($input)] : \array_values(\array_unique($found));
    }

    /** @return array{string, string} lokaler Name und Staatsadresse */
    public static function split(string $input): array
    {
        $input = \ltrim(\trim($input), '@');
        $at = \strpos($input, '@');
        if ($at === false) {
            throw new UserError('Die Adresse braucht die Form name@staat.example.', 'address');
        }
        $local = \strtolower(\substr($input, 0, $at));
        if (\preg_match(self::LOCAL, $local) !== 1) {
            throw new UserError('Der Name vor dem @ darf nur Kleinbuchstaben, Ziffern, Punkt und Bindestrich enthalten.', 'address');
        }

        return [$local, self::state(\substr($input, $at + 1))];
    }

    /** Macht aus einem Anzeigenamen einen Vorschlag für den lokalen Teil. */
    public static function slug(string $name): string
    {
        $slug = \strtr(\mb_strtolower($name), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'ó' => 'o', 'ø' => 'o', 'å' => 'a', 'ç' => 'c', 'ñ' => 'n']);
        $slug = \trim((string)\preg_replace('/[^a-z0-9]+/', '.', $slug), '.');

        return \rtrim(\substr($slug, 0, 60), '.') ?: 'x';
    }
}
