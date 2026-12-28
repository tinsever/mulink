<?php

declare(strict_types=1);

namespace MuLink\Support;

/**
 * Nimmt aus Texten heraus, was Leser täuscht: Steuerzeichen, unsichtbare Zeichen, umgekehrte Schreibrichtung und Türme aus
 * Akzenten. Schriften aller Sprachen und Emojis bleiben. Gespeicherte und unterschriebene Texte anderer ändert das nie,
 * es gilt für die Anzeige und für eigene neue Namen.
 */
final class Readable
{
    /** Steht für Text, der nur aus Unsichtbarem besteht. */
    public const NOTHING = '(nicht lesbar)';

    /** Flaggen wie die von Schottland bestehen aus einer schwarzen Fahne und unsichtbaren Buchstaben. */
    private const FLAG = '\x{1F3F4}[\x{E0030}-\x{E0039}\x{E0061}-\x{E007A}]{1,6}\x{E007F}(*SKIP)(*F)|';

    private const HIDDEN = '[\x{AD}\x{34F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{200B}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]';

    /** Verbinder gehören in Emojis und in Schriften wie Persisch oder Hindi. Zwischen lateinischen Buchstaben verstecken sie nur etwas. */
    private const JOINERS = '(?<![\p{L}\p{M}\p{S}])[\x{200C}\x{200D}]|(?<=[\p{Latin}\p{Greek}\p{Cyrillic}])[\x{200C}\x{200D}]|[\x{200C}\x{200D}](?![\p{L}\p{M}\p{S}])|[\x{200C}\x{200D}](?=[\p{Latin}\p{Greek}\p{Cyrillic}])';

    /** Mehr als drei Akzente trägt kein Buchstabe, mehr als acht Zeichen dieser Art braucht keine Schrift. */
    private const PILES = '(?:[\x{300}-\x{36F}\x{1AB0}-\x{1AFF}\x{1DC0}-\x{1DFF}\x{20D0}-\x{20FF}\x{FE20}-\x{FE2F}]{3})\K[\x{300}-\x{36F}\x{1AB0}-\x{1AFF}\x{1DC0}-\x{1DFF}\x{20D0}-\x{20FF}\x{FE20}-\x{FE2F}]+|\p{M}{8}\K\p{M}+';

    /** Buchstaben anderer Schriften, die wie lateinische aussehen */
    private const TWINS = [
        'а' => 'a', 'в' => 'b', 'е' => 'e', 'ѕ' => 's', 'і' => 'i', 'ј' => 'j', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'т' => 't', 'у' => 'y', 'х' => 'x', 'ԁ' => 'd', 'ӏ' => 'l', 'һ' => 'h', 'ԝ' => 'w', 'ԛ' => 'q',
        'α' => 'a', 'β' => 'b', 'ε' => 'e', 'ι' => 'i', 'κ' => 'k', 'μ' => 'm', 'ν' => 'v', 'ο' => 'o', 'ρ' => 'p', 'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'ı' => 'i', 'ł' => 'l', 'ø' => 'o', 'đ' => 'd',
    ];

    /** Text zum Anzeigen. Zeilenumbrüche und Tabulatoren bleiben. */
    public static function text(string $text): string
    {
        // Das meiste ist schlichter Text und muss nicht durch die Regeln.
        if ($text === '' || \preg_match('/[^\t\n\r\x20-\x7E\x{A0}-\x{AC}\x{AE}-\x{17F}\x{2010}-\x{2027}\x{2030}-\x{205E}\x{20AC}]/u', $text) !== 1) {
            return $text;
        }
        // Erst das Unsichtbare. Es könnte sonst Verbinder und Türme unterbrechen.
        $clean = \preg_replace('/' . self::FLAG . '(?![\t\n\r])\p{Cc}|' . self::HIDDEN . '/u', '', $text);
        $clean = $clean === null ? null : \preg_replace('/' . self::JOINERS . '/u', '', $clean);
        $clean = $clean === null ? null : \preg_replace('/' . self::PILES . '/u', '', $clean);
        if ($clean === null) {
            return $text;
        }

        return \trim($clean) === '' && \trim($text) !== '' ? self::NOTHING : $clean;
    }

    /** Ein Name in einer Zeile. Leer, wenn nichts Sichtbares darin steht. */
    public static function name(string $name): string
    {
        $name = \trim((string)\preg_replace(['/[\s\p{Z}]+/u', '/[\x{200E}\x{200F}\x{61C}]/u'], [' ', ''], self::text((string)\preg_replace('/\s+/u', ' ', $name))));

        return $name === self::NOTHING || \preg_match('/[\p{L}\p{N}\p{S}\p{P}]/u', $name) !== 1 ? '' : $name;
    }

    /** Zum Vergleichen: Gleich ist, was auf den ersten Blick gleich aussieht. */
    public static function key(string $name): string
    {
        $name = \strtr(\mb_strtolower(self::name($name)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        if (\class_exists(\Normalizer::class)) {
            $name = \mb_strtolower(\Normalizer::normalize($name, \Normalizer::FORM_KD) ?: $name);
        }

        return (string)\preg_replace('/[^\p{L}\p{N}]+/u', '', \strtr($name, self::TWINS));
    }
}
