<?php

declare(strict_types=1);

namespace MuLink\Standalone;

/**
 * Protokoll der Anwendung im Datenordner. Die erste Zeile verhindert, dass die Datei über das Web lesbar ist.
 */
final class Log
{
    private const GUARD = "<?php http_response_code(404); exit; __halt_compiler();\n";
    private const LIMIT = 1048576;

    /** @var list<string> */
    private array $secrets = [];

    public function __construct(private readonly string $dir)
    {
    }

    /** @param list<string> $secrets */
    public function hide(array $secrets): void
    {
        \usort($secrets, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        $this->secrets = $secrets;
    }

    /** Schreibt einen Fehler und liefert die Nummer, die auch auf der Fehlerseite steht. */
    public function exception(\Throwable $e): string
    {
        $lines = [];
        for ($error = $e, $depth = 0; $error !== null && $depth < 3; $error = $error->getPrevious(), $depth++) {
            $lines[] = ($depth === 0 ? '' : 'Ursache: ') . $error::class . ': ' . $error->getMessage() . ' (' . self::place($error->getFile(), $error->getLine()) . ')';
        }
        foreach (\array_slice($e->getTrace(), 0, 8) as $frame) {
            // Ohne Aufrufwerte, sie könnten Kennwörter enthalten.
            $lines[] = '  ' . (isset($frame['class']) ? $frame['class'] . '::' : '') . $frame['function'] . (isset($frame['file']) ? ' (' . self::place($frame['file'], $frame['line'] ?? 0) . ')' : '');
        }
        $known = $this->recent($lines[0]);
        if ($known !== null) {
            return $known;
        }
        $number = \strtoupper(\bin2hex(\random_bytes(3)));
        $this->write($number, \implode("\n", $lines));

        return $number;
    }

    /** Derselbe Fehler steht nur einmal je zehn Minuten im Protokoll, sonst verdrängt er alles andere. */
    private function recent(string $line): ?string
    {
        $file = $this->dir . '/protokoll.php';
        $size = \is_file($file) ? (int)@\filesize($file) : 0;
        if ($size === 0) {
            return null;
        }
        $line = \str_replace($this->secrets, '***', $line);
        $tail = (string)@\file_get_contents($file, false, null, \max(0, $size - 65536));
        $time = '';
        foreach (\explode("\n", $tail) as $entry) {
            if (\preg_match('/^\[([0-9: -]{19}) UTC\] ([0-9A-F]{6}) (.*)$/', $entry, $m) === 1 && \str_starts_with($line, $m[3]) && $m[3] !== '') {
                [$time, $number] = [$m[1], $m[2]];
            }
        }

        return $time !== '' && (int)\strtotime($time . ' UTC') > \time() - 600 ? $number : null;
    }

    public function note(string $text): void
    {
        $this->write('Hinweis', $text);
    }

    private static function place(string $file, int $line): string
    {
        $root = \dirname(__DIR__, 2);

        return (\str_starts_with($file, $root) ? \ltrim(\substr($file, \strlen($root)), '/\\') : \basename($file)) . ':' . $line;
    }

    private function write(string $label, string $text): void
    {
        $text = \str_replace($this->secrets, '***', $text);
        $file = $this->dir . '/protokoll.php';
        try {
            if (!\is_dir($this->dir)) {
                \error_log('MuLink ' . $label . ': ' . $text);

                return;
            }
            if (\is_file($file) && \filesize($file) > self::LIMIT) {
                @\rename($file, $this->dir . '/protokoll-alt.php');
            }
            $new = !\is_file($file);
            $entry = ($new ? self::GUARD : '') . '[' . \gmdate('Y-m-d H:i:s') . ' UTC] ' . $label . ' ' . \str_replace("\n", "\n    ", \mb_substr($text, 0, 6000)) . "\n";
            if (@\file_put_contents($file, $entry, \FILE_APPEND | \LOCK_EX) === false) {
                \error_log('MuLink ' . $label . ': ' . $text);
            } elseif ($new) {
                @\chmod($file, 0640);
            }
        } catch (\Throwable) {
            \error_log('MuLink ' . $label . ': ' . $text);
        }
    }

    /** Letzte Einträge, neueste zuerst. @return list<string> */
    public function tail(int $count = 30): array
    {
        $file = $this->dir . '/protokoll.php';
        if (!\is_file($file)) {
            return [];
        }
        $size = (int)\filesize($file);
        $content = (string)\file_get_contents($file, false, null, \max(0, $size - 65536));
        $entries = \preg_split('/^(?=\[\d{4}-\d{2}-\d{2} )/m', $content) ?: [];
        \array_shift($entries);

        return \array_slice(\array_reverse(\array_map(\trim(...), $entries)), 0, $count);
    }

    public function clear(): void
    {
        @\unlink($this->dir . '/protokoll.php');
        @\unlink($this->dir . '/protokoll-alt.php');
    }
}
