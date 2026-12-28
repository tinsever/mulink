<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Support\Readable;
use PHPUnit\Framework\TestCase;

final class ReadableTest extends TestCase
{
    /** Kein Name einer echten Sprache und kein Emoji leidet darunter. */
    public function testWritingOfAllLanguagesStays(): void
    {
        foreach ([
            'Zoë Müller-Łukasiewicz', 'Nguyễn Thị Ánh', "Nguye\u{302}\u{303}n", 'Ελλάδα', 'Україна', 'ישראל', 'شَرِكَةٌ', "می\u{200C}خواهم", "क्\u{200D}ष हिन्दी", 'ประเทศไทย', 'မြန်မာ', 'བོད་སྐད་', '日本国', '대한민국', 'ᚠᚢᚦ',
            '🇩🇪 Neustadt', "👩\u{200D}💻 Ada", "👨\u{200D}👩\u{200D}👧", "🙂\u{200D}↔\u{FE0F}", "👍🏽", "🏴\u{E0067}\u{E0062}\u{E0073}\u{E0063}\u{E0074}\u{E007F} Alba", "❤\u{FE0F}\u{200D}🔥", 'O’Brien & Söhne GmbH „Zur Post“',
        ] as $name) {
            self::assertSame($name, Readable::text($name));
            self::assertSame($name, Readable::name($name));
        }
        self::assertSame("Zeile 1\n\tZeile 2\r\n", Readable::text("Zeile 1\n\tZeile 2\r\n"));
        self::assertSame("a\xFFb", Readable::text("a\xFFb"), 'Kaputte Bytes behandelt der Renderer.');
    }

    public function testHiddenThingsDisappear(): void
    {
        foreach (["Melde\u{200B}amt", "Mel\u{202E}deamt", "Melde\u{AD}amt", "Melde\x07amt", "Melde\u{200D}amt", "Melde\u{200C}amt", "\u{FEFF}Meldeamt\u{2060}", "Meldeamt\u{E0041}\u{E0042}", "Melde\u{3164}amt", "\u{200D}Meldeamt\u{200D}", "Melde\u{200B}\u{200D}\u{200B}amt", "Melde\u{85}amt"] as $name) {
            self::assertSame('Meldeamt', Readable::text($name), \json_encode($name) ?: '');
        }
        self::assertSame('Melde amt', Readable::name("Melde\n\u{2003} amt "));
        self::assertSame('Meldeamt', Readable::name("Melde\u{200E}amt"));
        self::assertSame('M' . \str_repeat("\u{0315}", 3), Readable::text('M' . \str_repeat("\u{0315}", 110)));
        self::assertSame(Readable::NOTHING, Readable::text("\u{200B}\u{200B}"));
        foreach (["\u{200B}\u{200B}", "\u{3164}", '   ', "\u{301}\u{301}", "\u{2800}"] as $name) {
            self::assertSame('', Readable::name($name));
        }
    }

    public function testLookalikesShareAKey(): void
    {
        foreach (['MELDEAMT', 'Meldе' . 'amt', 'Μeldeamt', 'Melde-Amt', ...(\class_exists(\Normalizer::class) ? ['Mëldeamt', '𝐌𝐞𝐥𝐝𝐞𝐚𝐦𝐭', 'Ｍeldeamt'] : [])] as $name) {
            self::assertSame('meldeamt', Readable::key($name), $name);
        }
        self::assertSame(Readable::key('Außenministerium'), Readable::key('Aussenministerium'));
        self::assertSame(Readable::key('Bürgeramt'), Readable::key('Buergeramt'));
        self::assertNotSame(Readable::key('Meldeamt'), Readable::key('Meldeamt Nord'));
    }
}
