<?php

declare(strict_types=1);

namespace MuLink\Tests;

use PHPUnit\Framework\TestCase;

/** Texte für Menschen duzen. Dieser Test findet Höflichkeitsformen, die sich wieder einschleichen. */
final class FormOfAddressTest extends TestCase
{
    /** Geprüfte Ordner ab dem Hauptordner des Projekts. */
    private const FOLDERS = ['lib/src', 'lib/resources', 'app', 'modules', 'woltlab'];

    /** Ordner, die nirgends zählen: fremder Code, Tests und eigene Daten. */
    private const SKIP = ['vendor', 'node_modules', 'tests', 'daten'];

    /**
     * Erlaubte Stellen. Hier ist nicht der Leser gemeint, oder im Spiel schreibt eine Behörde.
     * Eine Stelle, die es nicht mehr gibt, meldet der Test.
     */
    private const ALLOWED = [
        // dritte Person
        'Ihre Haltung', 'Ihre Erklärung', 'Ihre Befugnisse gelten auch für das Programm', 'Ihre Befugnisse enden im selben Augenblick',
        'Sie brauchen dieselben Module nicht', 'Sie erscheinen ', 'Sie erscheinen, wenn eine Behörde', 'Sie funktionieren', 'Sie lassen sich', 'Sie laufen in einer Woche aus',
        'Sie wurden', 'Sie werden aufgelöst', 'Sie brauchen keine Sitzung', 'Sie sind keine Anweisungen', 'Sie sind unverändert', 'Sie sind von selbst entstanden', 'Sie werden nur dieses eine Mal angezeigt',
        // Schreiben einer Behörde in der Galerie der Bausteine
        'Ihres Schreibens', 'Ihren Wohnsitz',
        // schon geduzt, „zusammen“ sieht nur aus wie ein Verb
        'Bitte liefere alles zusammen',
        // Stand einer Prüfung, keine Aufforderung in einem Satz
        'Bitte ansehen',
    ];

    public function testTextsUseTheInformalAddress(): void
    {
        $used = $found = [];
        $files = 0;
        foreach (self::FOLDERS as $folder) {
            foreach (self::files(\dirname(__DIR__, 2) . '/' . $folder) as $file) {
                $files++;
                foreach (self::texts($file) as $text) {
                    foreach (self::formal($text) as $place) {
                        $allowed = \array_filter(self::ALLOWED, static fn (string $a): bool => \str_contains($place, $a));
                        $used += \array_flip($allowed);
                        if ($allowed === []) {
                            $found[] = \substr($file, \strlen(\dirname(__DIR__, 2)) + 1) . ": {$place}";
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(100, $files);
        self::assertSame([], $found, "Texte duzen. Meint die Stelle nicht den Leser, gehört sie auf die Liste ALLOWED:\n" . \implode("\n", $found));
        self::assertSame([], \array_values(\array_diff(self::ALLOWED, \array_keys($used))), 'Diese Ausnahmen gibt es nicht mehr.');
    }

    public function testTheCheckKnowsBothForms(): void
    {
        $formal = [
            'Bitte geben Sie einen Titel an.', 'Dafür fehlt Ihnen die Befugnis.', 'Sie haben noch keine Figur.', 'Ihr Konto', 'Gespeichert. Ihre Partner wissen Bescheid.',
            'Nur für Ihre Übersicht.', '{$name} lädt Sie ein.', 'Bitte später erneut versuchen.', 'Bitte wählen',
        ];
        foreach ($formal as $text) {
            self::assertNotSame([], self::formal($text), $text);
        }
        $fine = [
            'Bitte gib einen Titel an.', 'Du hast noch keine Figur.', 'Die Datei ist da. Sie stammt von gestern.', 'Bitte warte zehn Minuten.', 'Andere sehen sie nicht.', ' Sie enthält ein Bild.', 'Hat sie ihr Amt noch?',
            'Bitte melde dich an, um das zu lesen.',
        ];
        foreach ($fine as $text) {
            self::assertSame([], self::formal($text), $text);
        }
    }

    /**
     * Mitten im Satz ist ein großes „Sie“ oder „Ihr“ immer eine Anrede. Am Satzanfang entscheidet das Verb: „Sie stammt“ ist
     * die dritte Person, „Sie haben“ kann beides sein.
     *
     * @return list<string> die Stellen mit etwas Text danach
     */
    private static function formal(string $text): array
    {
        $start = '(?:^\s*|[.!?:|>][“"»)*]*\s+|\n[\s\-*\d.]*|[„»>*])\K';
        $patterns = [
            '/\b(?:Ihnen|Ihre[mnrs])\b.{0,60}/u',
            '/' . $start . '(?:Sie (?:sind|[a-zäöüß]+(?:en|ern|eln))\b|Ihre?\b).{0,60}/u',
            '/(?<=[\p{L}\d,;“)}] )(?:Sie|Ihre?)\b.{0,60}/u',
            '/\b[Bb]itte (?:[^.,;:!?]* )?[a-zäöüß]+(?:en|ern|eln)(?=[.!“"\s]*$|[.!])/u',
        ];
        $places = [];
        foreach ($patterns as $pattern) {
            \preg_match_all($pattern, $text, $matches);
            \array_push($places, ...$matches[0]);
        }

        return $places;
    }

    /** Alles, was ein Mensch zu lesen bekommt, ohne Kommentare. @return list<string> */
    private static function texts(string $file): array
    {
        $content = (string)\file_get_contents($file);
        if (\str_ends_with($file, '.php')) {
            $texts = \array_filter(\token_get_all($content), static fn (array|string $t): bool => \is_array($t) && \in_array($t[0], [\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE, \T_INLINE_HTML], true));

            return \array_values(\array_map(static fn (array $t): string => \str_replace('\n', "\n", $t[0] === \T_CONSTANT_ENCAPSED_STRING ? \substr($t[1], 1, -1) : $t[1]), $texts));
        }
        if (\preg_match('/\.(?:js|mjs|ts|css)$/', $file) === 1) {
            $content = (string)\preg_replace(['#/\*.*?\*/#s', '#(?<![:"\'])//[^\n]*#'], '', $content);
        } elseif (\preg_match('/\.(?:tpl|xml|svg|html)$/', $file) === 1) {
            $content = (string)\preg_replace(['#<!--.*?-->#s', '#\{\*.*?\*\}#s'], '', $content);
            // Verwaltungstexte im Forum folgen dessen Einstellung für die Anrede. Hier zählt die Fassung mit „du“.
            $content = (string)\preg_replace('/\{if LANGUAGE_USE_INFORMAL_VARIANT\}(.*?)\{else\}.*?\{\/if\}/s', '$1', $content);
        }

        return [\str_replace('\n', "\n", $content)];
    }

    /** @return list<string> */
    private static function files(string $folder): array
    {
        $tree = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $f): bool => !($f->isDir() && \in_array($f->getFilename(), self::SKIP, true)) && ($f->isDir() || \preg_match('/\.(?:php|js|mjs|ts|css|json|md|txt|tpl|xml|svg|html|conf)$/', $f->getFilename()) === 1)
        );
        $files = [];
        foreach (new \RecursiveIteratorIterator($tree) as $file) {
            $files[] = $file->getPathname();
        }
        \sort($files);

        return $files;
    }
}
