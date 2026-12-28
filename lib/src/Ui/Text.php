<?php

declare(strict_types=1);

namespace MuLink\Ui;

use MuLink\Support\Readable;

/**
 * Stellt Texte von Spielern sicher dar. Erlaubt sind Absätze, Überschriften mit #, Listen mit -, nummerierte Zeilen,
 * **fett**, *kursiv* und Webadressen. Alles andere erscheint als Text.
 */
final class Text
{
    /** So viele Zeilen vergleicht `diff()` einzeln. */
    private const MAX_LINES = 5000;

    public static function html(string $text, int $headingLevel = 3): string
    {
        $html = '';
        foreach (\preg_split('/\n{2,}/', \trim(\str_replace("\r", '', $text))) ?: [] as $block) {
            $lines = \explode("\n", $block);
            if (\count($lines) === 1 && \preg_match('/^(#{1,3})\s+(.+)$/', $lines[0], $m) === 1) {
                $level = \min(6, $headingLevel + \strlen($m[1]) - 1);
                $html .= "<h{$level}>" . self::inline($m[2]) . "</h{$level}>";
                continue;
            }
            /** @var list<string> $buffer */
            $buffer = [];
            /** @var list<string> $list */
            $list = [];
            $flush = static function () use (&$html, &$buffer, &$list): void {
                if ($buffer !== []) {
                    $html .= '<p>' . \implode('<br>', \array_map(self::inline(...), $buffer)) . '</p>';
                    $buffer = [];
                }
                if ($list !== []) {
                    $html .= '<ul>' . \implode('', \array_map(static fn (string $l): string => '<li>' . self::inline($l) . '</li>', $list)) . '</ul>';
                    $list = [];
                }
            };
            foreach ($lines as $line) {
                if (\preg_match('/^\s*[-•]\s+(.+)$/u', $line, $m) === 1) {
                    if ($buffer !== []) {
                        $flush();
                    }
                    $list[] = $m[1];
                } elseif (\preg_match('/^(#{1,3})\s+(.+)$/', $line, $m) === 1) {
                    $flush();
                    $level = \min(6, $headingLevel + \strlen($m[1]) - 1);
                    $html .= "<h{$level}>" . self::inline($m[2]) . "</h{$level}>";
                } else {
                    if ($list !== []) {
                        $flush();
                    }
                    $buffer[] = $line;
                }
            }
            $flush();
        }

        return $html;
    }

    public static function inline(string $text): string
    {
        $html = \htmlspecialchars(Readable::text($text), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $html = (string)\preg_replace_callback(
            '#https?://[^\s<>"\']+[^\s<>"\'.,;:!?)]#',
            static fn (array $m): string => '<a href="' . $m[0] . '" rel="nofollow noopener ugc" target="_blank">' . $m[0] . '</a>',
            $html
        );
        $html = (string)\preg_replace('/\*\*([^*\n]+)\*\*/', '<strong>$1</strong>', $html);

        return (string)\preg_replace('/(?<![*\w])\*([^*\n]+)\*(?![*\w])/', '<em>$1</em>', $html);
    }

    /**
     * Vergleicht zwei Fassungen zeilenweise.
     *
     * @return list<array{string, string}> Art (gleich, neu, weg) und Zeile
     */
    public static function diff(string $before, string $after): array
    {
        // Was nach so vielen Zeilen kommt, gilt als eine einzige.
        $a = \explode("\n", \str_replace("\r", '', $before), self::MAX_LINES);
        $b = \explode("\n", \str_replace("\r", '', $after), self::MAX_LINES);
        $same = static fn (string $line): array => ['gleich', $line];
        $most = \min(\count($a), \count($b));
        for ($first = 0; $first < $most && $a[$first] === $b[$first];) {
            $first++;
        }
        for ($last = 0; $last < $most - $first && $a[\count($a) - 1 - $last] === $b[\count($b) - 1 - $last];) {
            $last++;
        }
        $head = \array_map($same, \array_slice($a, 0, $first));
        $tail = \array_map($same, \array_slice($a, \count($a) - $last));
        $a = \array_slice($a, $first, \count($a) - $first - $last);
        $b = \array_slice($b, $first, \count($b) - $first - $last);
        $n = \count($a);
        $m = \count($b);
        if ($n * $m > 1000000) {
            return [...$head, ...\array_map(static fn (string $l): array => ['weg', $l], $a), ...\array_map(static fn (string $l): array => ['neu', $l], $b), ...$tail];
        }
        $lcs = \array_fill(0, $n + 1, \array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : \max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }
        $middle = [];
        for ($i = 0, $j = 0; $i < $n || $j < $m;) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                $middle[] = ['gleich', $a[$i++]];
                $j++;
            } elseif ($i < $n && ($j >= $m || $lcs[$i + 1][$j] >= $lcs[$i][$j + 1])) {
                $middle[] = ['weg', $a[$i++]];
            } else {
                $middle[] = ['neu', $b[$j++]];
            }
        }

        return [...$head, ...$middle, ...$tail];
    }
}
