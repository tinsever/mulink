<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

/**
 * Leitet aus der Farbe des Staates alle Töne ab. Flächen zeigen die Farbe möglichst unverändert,
 * Schrift und Linien nur so weit verändert, dass sie nach WCAG 2.2 AA lesbar bleiben.
 */
final class Color
{
    /** Ohne eigene Farbe bleibt die Seite schwarz und weiß. */
    public const FALLBACK = '#1a1b1f';

    /** Dunkelster heller und hellster dunkler Grund, auf dem die Akzentfarbe als Text steht. */
    public const LIGHT_GROUND = '#ebecf0';
    public const DARK_GROUND = '#2c2e34';

    public const LIGHT_PAGE = '#ffffff';
    public const DARK_PAGE = '#131417';
    private const INK = '#121317';
    private const PAPER = '#eeeff2';

    public static function clean(string $color): string
    {
        $color = \strtolower(\trim($color));
        if (\preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $color, $m) === 1) {
            return "#{$m[1]}{$m[1]}{$m[2]}{$m[2]}{$m[3]}{$m[3]}";
        }

        return \preg_match('/^#[0-9a-f]{6}$/', $color) === 1 ? $color : self::FALLBACK;
    }

    /**
     * @param string $link eigene Farbe für Knöpfe und Verweise, sonst die Farbe des Kopfes
     * @return array<string, string>
     */
    public static function light(string $field, string $link = ''): array
    {
        $field = self::clean($field);
        $color = $link === '' ? $field : self::clean($link);
        // Helles Grau und Weiß werden als Schrift und Knopf schwarz, denn mittleres Grau sieht abgeschaltet aus.
        $accent = self::isGrey($color) && self::contrast($color, self::LIGHT_GROUND) < 4.6 ? self::FALLBACK : self::reach($color, self::LIGHT_GROUND, '#000000', 4.6);
        // Fast weiße Flächen verschwinden auf weißem Grund.
        $button = self::contrast($color, self::LIGHT_PAGE) >= 1.25 ? $color : $accent;

        return self::tones($field, $accent, $button, '#ffffff', self::LIGHT_PAGE);
    }

    /** @param string $link siehe `light()` @return array<string, string> */
    public static function dark(string $field, string $link = ''): array
    {
        $field = self::clean($field);
        $color = $link === '' ? $field : self::clean($link);
        $accent = self::isGrey($color) ? self::PAPER : self::reach($color, self::DARK_GROUND, '#ffffff', 4.6);
        $button = self::dimmed($color);

        return self::tones(self::dimmed($field), $accent, self::contrast($button, self::DARK_PAGE) >= 2 && !self::isGrey($button) ? $button : $accent, '#1b1c20', self::DARK_PAGE);
    }

    /** Fassung für große Flächen auf dunklem Grund: hebt sich ab, blendet aber nicht. */
    private static function dimmed(string $color): string
    {
        $color = self::reach($color, self::DARK_PAGE, '#ffffff', 1.35);
        for ($i = 0; $i < 40 && self::luminance($color) > 0.5; $i++) {
            $color = self::mix($color, '#000000', 0.96);
        }

        return $color;
    }

    /**
     * Was das Programm an den gewählten Farben ändert, damit alles lesbar bleibt.
     *
     * @return list<string>
     */
    public static function changes(string $field, string $link = ''): array
    {
        $field = self::clean($field);
        $color = $link === '' ? $field : self::clean($link);
        $light = self::light($field, $link);
        $dark = self::dark($field, $link);
        $changes = [];
        if ($light['accent'] !== $color) {
            $changes[] = "Als Schrift auf Weiß ist {$color} zu blass. Verweise erscheinen dort in {$light['accent']}.";
        }
        if ($light['button'] !== $color) {
            $changes[] = "Knöpfe in {$color} wären auf Weiß nicht zu sehen. Sie erscheinen dort in {$light['button']}.";
        }
        if ($dark['accent'] !== $color) {
            $changes[] = "In der dunklen Ansicht erscheinen Verweise in {$dark['accent']}, weil {$color} dort zu dunkel ist.";
        }
        if ($dark['field'] !== $field) {
            $changes[] = "In der dunklen Ansicht erscheinen große Flächen in {$dark['field']} statt in {$field}.";
        }

        return $changes;
    }

    /**
     * Kontraste der wichtigsten Paare, je Ansicht. Nötig sind 4,5 zu 1.
     *
     * @return array<string, array{float, float}> Stelle → hell, dunkel
     */
    public static function contrasts(string $field, string $link = ''): array
    {
        $light = self::light($field, $link);
        $dark = self::dark($field, $link);
        $pair = static fn (string $a, string $b): array => [self::contrast($light[$a], $light[$b]), self::contrast($dark[$a], $dark[$b])];

        return [
            'Schrift auf der Farbfläche' => $pair('field-text', 'field'), 'Leise Schrift auf der Farbfläche' => $pair('field-muted', 'field'), 'Schrift auf Knöpfen' => $pair('button-text', 'button'),
            'Verweise im Text' => [self::contrast($light['accent'], self::LIGHT_PAGE), self::contrast($dark['accent'], self::DARK_PAGE)], 'Verweise auf grauem Grund' => [self::contrast($light['accent'], self::LIGHT_GROUND), self::contrast($dark['accent'], self::DARK_GROUND)],
        ];
    }

    /** @return array<string, string> */
    private static function tones(string $field, string $accent, string $button, string $surface, string $page): array
    {
        $onField = self::textOn($field);
        $deep = self::away($field);

        return [
            'accent' => $accent, 'on' => self::textOn($accent), 'soft' => self::mix($accent, $surface, 0.1),
            'field' => $field, 'field-text' => $onField, 'field-muted' => self::quiet($onField, $field), 'field-line' => self::mix($onField, $field, 0.28),
            // Rand der Farbfläche, nur sichtbar, wenn sie sich kaum von der Seite abhebt
            'field-edge' => self::contrast($field, $page) >= 1.25 ? $field : self::mix($onField, $field, 0.28),
            'field-hover' => self::mix($field, $onField === '#ffffff' ? '#000000' : '#ffffff', 0.84),
            'deep' => $deep, 'deep-text' => '#ffffff', 'deep-muted' => self::quiet('#ffffff', $deep), 'deep-line' => self::mix('#ffffff', $deep, 0.24), 'deep-hover' => self::mix($deep, '#000000', 0.8),
            'button' => $button, 'button-text' => self::textOn($button), 'button-hover' => self::mix($button, self::textOn($button) === '#ffffff' ? '#000000' : '#ffffff', 0.84),
        ];
    }

    /** Verschiebt eine Farbe schrittweise, bis sie sich genug vom Grund abhebt. */
    private static function reach(string $color, string $ground, string $towards, float $contrast): string
    {
        for ($share = 1.0; $share > 0; $share -= 0.02) {
            $candidate = self::mix($color, $towards, $share);
            if (self::contrast($candidate, $ground) >= $contrast) {
                return $candidate;
            }
        }

        return $towards;
    }

    /** Dunkle Fassung für große Flächen mit weißer Schrift, wie der Einband eines Reisepasses. */
    private static function away(string $color): string
    {
        return self::reach($color, '#ffffff', '#000000', 11.5);
    }

    /** Leisere Schrift auf einer Fläche, aber nie unter 4,6 zu 1. */
    private static function quiet(string $text, string $ground): string
    {
        for ($share = 0.76; $share < 1; $share += 0.03) {
            $candidate = self::mix($text, $ground, $share);
            if (self::contrast($candidate, $ground) >= 4.6) {
                return $candidate;
            }
        }

        return $text;
    }

    private static function isGrey(string $color): bool
    {
        $c = self::channels($color);

        return \max($c) - \min($c) < 18;
    }

    /** Weiß, wo es reicht, sonst Schwarz. */
    public static function textOn(string $color): string
    {
        if (self::contrast('#ffffff', $color) >= 4.5) {
            return '#ffffff';
        }

        return self::contrast(self::INK, $color) >= 4.5 ? self::INK : '#000000';
    }

    /** @param float $share Anteil der ersten Farbe */
    public static function mix(string $a, string $b, float $share): string
    {
        $x = self::channels($a);
        $y = self::channels($b);

        return \sprintf('#%02x%02x%02x', ...\array_map(static fn (int $i): int => (int)\round($x[$i] * $share + $y[$i] * (1 - $share)), [0, 1, 2]));
    }

    public static function contrast(string $a, string $b): float
    {
        $x = self::luminance($a);
        $y = self::luminance($b);

        return (\max($x, $y) + 0.05) / (\min($x, $y) + 0.05);
    }

    private static function luminance(string $color): float
    {
        [$r, $g, $b] = \array_map(static function (int $c): float {
            $c /= 255;

            return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::channels($color));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** @return array{int, int, int} */
    private static function channels(string $color): array
    {
        return [(int)\hexdec(\substr($color, 1, 2)), (int)\hexdec(\substr($color, 3, 2)), (int)\hexdec(\substr($color, 5, 2))];
    }

    /** Eigene Eigenschaften für das Stylesheet, je Ton in heller und dunkler Fassung. */
    public static function css(string $field, string $link = ''): string
    {
        $light = self::light($field, $link);
        $dark = self::dark($field, $link);
        $names = ['accent' => '--mu-accent', 'on' => '--mu-accent-text', 'soft' => '--app-accent-soft'];
        $css = '';
        foreach ($light as $key => $value) {
            $css .= ($names[$key] ?? '--app-' . $key) . ':light-dark(' . $value . ',' . $dark[$key] . ');';
        }

        // Browser ohne light-dark() zeigen immer die helle Fassung.
        $plain = '';
        foreach ($light as $key => $value) {
            $plain .= ($names[$key] ?? '--app-' . $key) . ':' . $value . ';';
        }

        return ":root{{$css}}@supports not (color:light-dark(#000,#fff)){:root{{$plain}}}";
    }
}
