<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

/** Liest den Aufbau einer Schriftdatei im Format WOFF2. Alles andere nimmt die Anwendung nicht an. */
final class FontFile
{
    public const MAX = 1000000;

    /** Stelle von `fvar` in der Liste bekannter Tabellen. Nur veränderliche Schriften haben sie. */
    private const FVAR = 47;

    /** @return array{variable: bool}|null null, wenn es keine brauchbare Schrift ist */
    public static function read(string $content): ?array
    {
        if (\strlen($content) < 60 || \strlen($content) > self::MAX || !\str_starts_with($content, 'wOF2')) {
            return null;
        }
        /** @var array{flavor: string, length: int, tables: int} $head */
        $head = \unpack('a4magic/a4flavor/Nlength/ntables', $content);
        if ($head['length'] !== \strlen($content) || $head['tables'] < 4 || $head['tables'] > 200 || !\in_array($head['flavor'], ["\x00\x01\x00\x00", 'OTTO', 'true'], true)) {
            return null;
        }
        $at = 48;
        $variable = false;
        for ($i = 0; $i < $head['tables']; $i++) {
            $flags = \ord($content[$at++] ?? "\0");
            $known = $flags & 0x3f;
            $tag = $known === 0x3f ? \substr($content, $at, 4) : '';
            $at += \strlen($tag);
            $variable = $variable || $known === self::FVAR || $tag === 'fvar';
            // Umrisse (glyf, loca) sind von Haus aus umgeformt, alle anderen Tabellen nur mit eigener Angabe.
            $transformed = \in_array($known, [10, 11], true) ? $flags >> 6 !== 3 : $flags >> 6 !== 0;
            foreach ($transformed ? [1, 2] : [1] as $ignored) {
                $number = self::number($content, $at);
                if ($number === null) {
                    return null;
                }
            }
        }

        return ['variable' => $variable];
    }

    /** Zahl in Schritten zu sieben Bit (UIntBase128). */
    private static function number(string $content, int &$at): ?int
    {
        $value = 0;
        for ($i = 0; $i < 5; $i++) {
            if (!isset($content[$at])) {
                return null;
            }
            $byte = \ord($content[$at++]);
            $value = $value << 7 | $byte & 0x7f;
            if (($byte & 0x80) === 0) {
                return $value;
            }
        }

        return null;
    }
}
