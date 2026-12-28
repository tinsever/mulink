<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Feeds\Parser;
use MuLink\Support\ProtocolError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Feeds aus fremder Hand: viele Schreibweisen, manche mit böser Absicht. */
final class FeedParserTest extends TestCase
{
    private const BASE = 'https://bote.example/feed/';

    /** @return array{title: string, items: list<array<string, mixed>>} */
    private static function parse(string $xml, string $type = ''): array
    {
        return Parser::parse($xml, $type, self::BASE);
    }

    public function testReadsRssAsWeblogsWriteIt(): void
    {
        $feed = self::parse(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:atom="http://www.w3.org/2005/Atom">
            <channel><title>Der Bote</title><atom:link href="https://bote.example/feed" rel="self"/><link>https://bote.example</link><image><title>Bild</title></image>
            <item><title>Markt &#8211; er&ouml;ffnet &amp; voll</title><link>https://bote.example/markt?a=1&amp;b=2</link><atom:link href="https://falsch.example"/><dc:creator>Eva</dc:creator><pubDate>Mon, 28 Dec 2026 10:00:00 +0100</pubDate><category>Stadt</category>
            <guid isPermaLink="false">https://bote.example/?p=7</guid><description><![CDATA[<p>Kurz und gut &#8230; [&hellip;]</p>]]></description>
            <content:encoded><![CDATA[<h2>Lage</h2><p>Erste<br/>Zeile</p>
            <ul><li>Obst</li><li>Käse &lt;frisch&gt;</li></ul><style>p{}</style><!-- weg --><img src="x" onerror="alert(1)"><p>Schluss.</p>]]></content:encoded></item>
            <item><title/><description>Ohne Titel geht es auch.</description><guid>https://bote.example/8</guid></item>
            <item><title>Ohne Kennung und Link</title></item>
            </channel></rss>
            XML);
        self::assertSame('Der Bote', $feed['title']);
        self::assertCount(2, $feed['items']);
        [$first, $second] = $feed['items'];
        self::assertSame(['https://bote.example/?p=7', 'Markt – eröffnet & voll', 'https://bote.example/markt?a=1&b=2', \gmmktime(9, 0, 0, 12, 28, 2026)], [$first['key'], $first['title'], $first['link'], $first['at']]);
        self::assertSame('Kurz und gut ……', $first['summary']);
        self::assertSame("Lage\n\nErste\nZeile\n\n- Obst\n- Käse <frisch>\n\nSchluss.", $first['body']);
        self::assertSame(['Ohne Titel geht es auch.', 'https://bote.example/8', null], [$second['title'], $second['link'], $second['at']]);
    }

    public function testReadsAtomWithEveryKindOfText(): void
    {
        $feed = self::parse(<<<'XML'
            <feed xmlns="http://www.w3.org/2005/Atom"><title type="html">Bote &amp;amp; Co</title><id>x</id>
            <entry><id>tag:1</id><title>Eins &lt;b&gt;wörtlich&lt;/b&gt;</title><link rel="self" href="https://bote.example/self"/><link href="/eins"/><updated>2026-12-28T10:00:00Z</updated><published>2026-12-27T10:00:00Z</published><summary type="html">&lt;p&gt;Hallo&lt;/p&gt;</summary></entry>
            <entry><id>tag:2</id><title type="html">Zwei &lt;b&gt;fett&lt;/b&gt;</title><link rel="alternate" href="zwei"/><updated>2026-12-28T10:00:00Z</updated><content type="xhtml"><div xmlns="http://www.w3.org/1999/xhtml"><p>Ein <em>Absatz</em></p><ul><li>Punkt</li></ul></div></content></entry></feed>
            XML);
        self::assertSame('Bote & Co', \html_entity_decode($feed['title']));
        self::assertSame([['Eins <b>wörtlich</b>', 'https://bote.example/eins', 'Hallo', \gmmktime(10, 0, 0, 12, 27, 2026)], ['Zwei fett', 'https://bote.example/feed/zwei', "Ein Absatz\n\n- Punkt", \gmmktime(10, 0, 0, 12, 28, 2026)]], \array_map(static fn (array $i): array => [$i['title'], $i['link'], $i['body'], $i['at']], $feed['items']));
    }

    public function testReadsRssOneAndOldEncodings(): void
    {
        $rdf = '<?xml version="1.0" encoding="ISO-8859-1"?><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns="http://purl.org/rss/1.0/" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel rdf:about="x"><title>Müller</title></channel>'
            . '<item rdf:about="https://bote.example/1"><title>Grüße für 5 €</title><link>https://bote.example/1</link><dc:date>2026-12-28T10:00:00+01:00</dc:date></item></rdf:RDF>';
        $feed = self::parse((string)\mb_convert_encoding($rdf, 'Windows-1252', 'UTF-8'));
        self::assertSame(['Müller', 'Grüße für 5 €', 'https://bote.example/1'], [$feed['title'], $feed['items'][0]['title'], $feed['items'][0]['link']]);
        $utf16 = "\xFF\xFE" . \mb_convert_encoding('<rss><channel><title>Weit</title><item><title>Ä</title><link>https://bote.example/1</link></item></channel></rss>', 'UTF-16LE', 'UTF-8');
        self::assertSame('Ä', self::parse($utf16)['items'][0]['title']);
        $doctype = '<!DOCTYPE rss PUBLIC "-//Netscape Communications//DTD RSS 0.91//EN" "http://my.netscape.com/publish/formats/rss-0.91.dtd"><rss version="0.91"><channel><title>Alt</title><item><title>A</title><link>https://bote.example/1</link></item></channel></rss>';
        self::assertSame('A', self::parse($doctype)['items'][0]['title']);
        // Ohne Angabe im Dokument gilt, was der Server sagt.
        self::assertSame('Ü', self::parse("<rss><channel><item><title>\xDC</title><link>https://bote.example/1</link></item></channel></rss>", 'text/xml; charset=iso-8859-1')['items'][0]['title']);
    }

    /** @return array<string, array{string, string}> */
    public static function hostile(): array
    {
        $item = '<item><title>&x;</title><link>https://bote.example/1</link></item>';

        return [
            'external entity' => ['<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel>' . $item . '</channel></rss>', 'eigene XML-Definitionen'],
            'entity bomb' => ['<!DOCTYPE rss [<!ENTITY a "' . \str_repeat('x', 1000) . '"><!ENTITY x "' . \str_repeat('&a;', 1000) . '">]><rss><channel>' . $item . '</channel></rss>', 'eigene XML-Definitionen'],
            'parameter entity' => ['<!DOCTYPE rss [<!ENTITY % d SYSTEM "http://127.0.0.1/d.dtd"> %d;]><rss><channel>' . $item . '</channel></rss>', 'eigene XML-Definitionen'],
            'hidden behind a comment' => ['<!-- <rss> --><?a b?><!DOCTYPE rss [<!ENTITY x "y">]><rss><channel>' . $item . '</channel></rss>', 'eigene XML-Definitionen'],
            'too deep' => ['<rss><channel><item><title>A</title><link>https://bote.example/1</link><x>' . \str_repeat('<a>', 200) . \str_repeat('</a>', 200) . '</x></item></channel></rss>', 'verschachtelt'],
            'too many parts' => ['<rss><channel>' . \str_repeat('<a/>', 250000) . '</channel></rss>', 'umfangreich'],
            'too large' => ['<rss>' . \str_repeat(' ', Parser::MAX_BYTES) . '</rss>', 'zu groß'],
            'grows while reading' => ['<rss><channel><title>' . \str_repeat('&', 1500000) . '</title></channel></rss>', 'umfangreich'],
            'strange encoding' => ['<?xml version="1.0" encoding="UTF-7"?><rss/>', 'Zeichensatz'],
            'nothing' => ['', 'kein lesbarer Feed'],
            'something else' => ['<opml version="2.0"><body/></opml>', 'kein lesbarer Feed'],
        ];
    }

    #[DataProvider('hostile')]
    public function testHostileDocumentsAreRefused(string $xml, string $message): void
    {
        $this->expectException(ProtocolError::class);
        $this->expectExceptionMessage($message);
        self::parse($xml);
    }

    public function testHostileContentBecomesHarmless(): void
    {
        $items = '';
        foreach (['javascript:alert(1)', 'http://unsicher.example/1', 'https://bote.example/gut', 'data:text/html,x'] as $i => $link) {
            $items .= "<item><title>A{$i}\u{202E}\u{200B}\u{0007}</title><guid isPermaLink=\"false\">{$i}</guid><link>{$link}</link></item>";
        }
        $feed = self::parse('<rss><channel>' . $items . '</channel></rss>');
        self::assertSame(['', '', 'https://bote.example/gut', ''], \array_column($feed['items'], 'link'));
        self::assertSame('A0', $feed['items'][0]['title']);
        self::assertCount(Parser::MAX_ITEMS, self::parse('<rss><channel>' . \str_repeat('<item><title>A</title><guid>1</guid></item>', Parser::MAX_ITEMS + 50) . '</channel></rss>')['items']);
        self::assertNull(self::parse('<rss><channel><item><title>A</title><guid>1</guid><pubDate>tomorrow</pubDate></item></channel></rss>')['items'][0]['at']);
    }

    /**
     * Offene Anfänge ohne Ende: Jeder einzelne darf nicht wieder den ganzen Rest durchsuchen.
     * Bei offenen Kommentaren hob der XML-Leser zu jedem Fehler den ganzen Text auf, außerhalb der Speichergrenze von PHP: 40 KB kosteten 300 MB.
     */
    #[DataProvider('unfinished')]
    public function testUnfinishedPartsDoNotKeepTheServerBusy(string $xml): void
    {
        $start = \hrtime(true);
        try {
            self::parse($xml);
        } catch (ProtocolError) {
        }
        self::assertLessThan(1.5, (\hrtime(true) - $start) / 1e9);
        self::assertSame([], \libxml_get_errors());
    }

    public function testMistakesLeaveNoTraceOnTheServer(): void
    {
        $previous = \libxml_use_internal_errors(true);
        \libxml_clear_errors();
        try {
            $feed = self::parse('<rss><channel>' . \str_repeat('<item><title>A<!-- offen -- und -- zu --></title><guid>1</guid></item>', 100) . '<a></b>' . \str_repeat('&#0;', 100) . '</channel></rss>');
            self::assertSame('A', $feed['items'][0]['title']);
            self::assertSame([], \libxml_get_errors());
            self::assertTrue(\libxml_use_internal_errors(true), 'Einstellung des Servers bleibt');
        } finally {
            \libxml_use_internal_errors($previous);
        }
    }

    public function testCommentsAndInstructionsAnywhere(): void
    {
        $feed = self::parse(\str_repeat("<!-- a -->\n<?style b?>", 20000) . '<!DOCTYPE rss PUBLIC "-//Netscape//DTD RSS 0.91//EN" "http://my.netscape.com/publish/formats/rss-0.91.dtd"><!-- c --><rss><channel><title>Bo<!-- d -->te</title><item><title><![CDATA[<!-- e --><b>Gut</b>]]></title><guid>1</guid></item></channel></rss>');
        self::assertSame('Bote', $feed['title']);
        self::assertSame('Gut', $feed['items'][0]['title']);
        $this->expectExceptionMessage('Definitionen');
        self::parse('<!-- a --><!DOC<!-- b -->TYPE rss [<!ENTITY a "b">]><rss/>');
    }

    /** @return array<string, array{string}> */
    public static function unfinished(): array
    {
        $item = static fn (string $part): string => '<rss><channel><item><title>A</title><guid>1</guid><description><![CDATA[' . \str_repeat($part, \intdiv(150000, \strlen($part))) . ']]></description></item></channel></rss>';

        return [
            'cdata' => ['<rss><channel>' . \str_repeat('<![CDATA[', 13000)], 'comments' => [\str_repeat('<!--', 100000) . '<rss/>'], 'instructions' => ['<rss>' . \str_repeat('<?a', 100000)], 'many comments' => [\str_repeat('<!-- a -->', 30000) . '<rss/>'],
            'scripts' => [$item('<script')], 'breaks' => [$item('<br')], 'blocks' => [$item('</p')], 'pictures' => [$item('<svg>')], 'spaces' => [$item("\u{2003}[…")],
        ];
    }

    public function testBrokenFeedsStillGiveWhatIsReadable(): void
    {
        $feed = self::parse('<rss><channel><title>Bote</title><item><title>Kaffee & Kuchen</title><guid>1</guid></item><item><title>Zwei</title><guid>2</guid></item><item><title>Abgeschn');
        self::assertSame('Zwei', $feed['items'][1]['title']);
        self::assertStringStartsWith('Kaffee', $feed['items'][0]['title']);
    }
}
