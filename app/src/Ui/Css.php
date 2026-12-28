<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

use MuLink\Support\UserError;

/**
 * Prüft eigenes CSS und setzt die Adressen seiner Dateien ein.
 *
 * Es darf aussehen lassen, was es will, aber nichts von fremden Servern laden: Damit ließe sich mitlesen, wer die Seite öffnet,
 * und mit passenden Selektoren sogar, was in Feldern steht. Im Zweifel lehnt die Prüfung ab, statt zu raten, was gemeint war.
 */
final class Css
{
    public const MAX = 65536;

    private const RULES = ['charset', 'container', 'counter-style', 'font-face', 'font-feature-values', 'keyframes', '-webkit-keyframes', 'layer', 'media', 'page', 'property', 'scope', 'starting-style', 'supports', 'stylistic', 'styleset', 'character-variant', 'swash', 'ornaments', 'annotation'];

    /** Diese Funktionen laden Dateien auch ohne `url()`. */
    private const LOADERS = ['src(', 'image(', 'image-set(', '-webkit-image-set(', 'paint(', 'expression(', 'url-prefix(', 'domain('];

    /** Führen in alten Browsern Programme aus. */
    private const PROGRAMS = ['behavior', '-ms-behavior', '-moz-binding'];

    private const TOKEN = '~\G(?:
        (?<space>\s+) | (?<comment>/\*.*?\*/)
        | (?<url>url\(\s*(?:"(?<double>[^"\\\\\n]*)"|\'(?<single>[^\'\\\\\n]*)\'|(?<bare>[^\s"\'()\\\\]*))\s*\))
        | (?<string>"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\')
        | @(?<rule>[\w-]+) | (?<word>[\w\x{80}-\x{10ffff}-]+\(?)
        | (?<other>[^\\\\"\'])
    )~xsiu';

    /**
     * @param callable(string): ?string $address Adresse zu einem Dateinamen, null für unbekannte
     */
    public static function build(string $css, callable $address): string
    {
        $css = \str_replace(["\r\n", "\r", "\f"], "\n", $css);
        if (\strlen($css) > self::MAX) {
            throw self::problem('Das CSS ist zu lang. Erlaubt sind 64 KB.');
        }
        if (\preg_match('//u', $css) !== 1 || \preg_match('/[\x00-\x08\x0b\x0e-\x1f\x7f]/', $css) === 1) {
            throw self::problem('Das CSS enthält Zeichen, die sich nicht lesen lassen. Bitte speichere die Datei als UTF-8.');
        }
        $built = '';
        $depth = $at = 0;
        $length = \strlen($css);
        while ($at < $length) {
            $line = static fn (): int => \substr_count($css, "\n", 0, $at) + 1;
            if (\preg_match(self::TOKEN, $css, $m, \PREG_UNMATCHED_AS_NULL, $at) !== 1) {
                throw self::problem('Zeile ' . $line() . ': ' . (match ($css[$at]) {
                    '\\' => 'Ein Rückwärtsstrich ist nur in Anführungszeichen erlaubt.', '"', "'" => 'Ein Anführungszeichen ist nicht geschlossen.', default => 'Diese Stelle lässt sich nicht lesen.',
                }));
            }
            $piece = $m[0];
            if ($m['url'] !== null) {
                $piece = 'url("' . self::target((string)($m['double'] ?? $m['single'] ?? $m['bare']), $address, $line()) . '")';
            } elseif ($m['rule'] !== null) {
                if (!\in_array(\strtolower($m['rule']), self::RULES, true)) {
                    throw self::problem('Zeile ' . $line() . ": @{$m['rule']} ist nicht erlaubt. " . (\strtolower($m['rule']) === 'import' ? 'Füge den Inhalt der anderen Datei hier ein.' : ''));
                }
            } elseif ($m['word'] !== null) {
                $word = \strtolower($m['word']);
                if ($word === 'url(') {
                    throw self::problem('Zeile ' . $line() . ': Der Inhalt von url() lässt sich nicht lesen. Schreibe den Dateinamen in Anführungszeichen, zum Beispiel url("muster.png").');
                }
                if (\in_array($word, self::LOADERS, true)) {
                    throw self::problem('Zeile ' . $line() . ": {$word}) ist nicht erlaubt. Nimm url() mit dem Namen einer Datei.");
                }
                if (\in_array($word, self::PROGRAMS, true)) {
                    throw self::problem('Zeile ' . $line() . ": „{$word}“ ist nicht erlaubt.");
                }
            } elseif ($m['other'] === '{') {
                $depth++;
            } elseif ($m['other'] === '}' && --$depth < 0) {
                throw self::problem('Zeile ' . $line() . ': Hier schließt eine Klammer }, die nicht geöffnet wurde.');
            } elseif ($m['other'] === '/' && ($css[$at + 1] ?? '') === '*') {
                throw self::problem('Zeile ' . $line() . ': Ein Kommentar ist nicht geschlossen.');
            }
            $built .= $piece;
            $at += \strlen($m[0]);
        }
        if ($depth > 0) {
            throw self::problem('Am Ende fehlt eine schließende Klammer }.');
        }

        return $built;
    }

    private static function target(string $name, callable $address, int $line): string
    {
        $name = \trim($name);
        // Bilder im CSS selbst und Verweise auf Stellen derselben Seite laden nichts nach.
        if (\preg_match('~^data:image/(png|jpeg|webp|gif|svg\+xml)[;,]~i', $name) === 1) {
            return \strtr($name, ['"' => '%22']);
        }
        if (\preg_match('/^#[\w-]+$/', $name) === 1) {
            return $name;
        }
        if (!self::isName($name)) {
            throw self::problem("Zeile {$line}: url() darf nur eine Datei nennen, die du hier hochgeladen oder in den Gestaltungsordner gelegt hast. Adressen anderer Server sind nicht erlaubt.");
        }

        return $address($name) ?? throw self::problem("Zeile {$line}: Die Datei „{$name}“ gibt es hier nicht.");
    }

    /** Einfacher Dateiname ohne Ordner. */
    public static function isName(string $name): bool
    {
        return \preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/D', $name) === 1;
    }

    private static function problem(string $text): UserError
    {
        return new UserError(\trim($text), 'css');
    }
}
