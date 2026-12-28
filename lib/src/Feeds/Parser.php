<?php

declare(strict_types=1);

namespace MuLink\Feeds;

use MuLink\Http\SafeClient;
use MuLink\Http\Url;
use MuLink\Support\ProtocolError;

/**
 * Liest fremde Feeds: RSS 0.9 bis 2.0 und Atom. Was von außen kommt, gilt als böswillig. Deshalb liest er Stück für Stück mit
 * festen Grenzen, eigene Definitionen im Dokument sind verboten, und HTML wird zu reinem Text.
 */
final class Parser
{
    public const MAX_BYTES = 3145728;

    public const MAX_ITEMS = 300;

    private const MAX_NODES = 200000;

    private const MAX_DEPTH = 60;

    /** Zeichen je Angabe */
    private const MAX_FIELD = 200000;

    /** Zeichen im fertigen Text eines Beitrags */
    private const MAX_BODY = 40000;

    private const CONTENT = 'http://purl.org/rss/1.0/modules/content/';

    private const DC = 'http://purl.org/dc/elements/1.1/';

    /** Zeichensätze, die Feeds tatsächlich verwenden */
    private const ENCODINGS = ['utf-8' => 'UTF-8', 'us-ascii' => 'UTF-8', 'utf-16' => 'UTF-16', 'utf-16le' => 'UTF-16LE', 'utf-16be' => 'UTF-16BE', 'iso-8859-1' => 'Windows-1252', 'iso-8859-15' => 'ISO-8859-15', 'windows-1252' => 'Windows-1252'];

    /** Elemente, die beim Umwandeln einen neuen Absatz beginnen */
    private const BLOCKS = 'address|article|aside|blockquote|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|main|ol|p|pre|section|table|tr|ul';

    /**
     * @param string $contentType Angabe des Servers, wegen des Zeichensatzes
     * @param string $base Adresse des Feeds, für Verweise ohne Server
     * @return array{title: string, items: list<array{key: string, title: string, link: string, summary: string, body: string, at: int|null}>} Beiträge in der Reihenfolge des Feeds
     */
    public static function parse(string $xml, string $contentType, string $base): array
    {
        if (!\class_exists(\XMLReader::class)) {
            throw new ProtocolError('unsupported', 'Diesem Server fehlt die PHP-Erweiterung „xmlreader“. Ohne sie lassen sich keine Feeds einlesen.');
        }
        if (\strlen($xml) > self::MAX_BYTES) {
            throw new ProtocolError('too_large', 'Der Feed ist zu groß. Möglich sind 3 MB.');
        }
        // Gemerkte Fehler enthalten Text aus dem Dokument und zählen nicht zum Speicher von PHP. Deshalb merkt sich hier niemand etwas.
        $previous = \libxml_use_internal_errors(false);
        try {
            return self::read(self::prepare($xml, $contentType), $base);
        } finally {
            \libxml_use_internal_errors($previous);
        }
    }

    /** Adresse des Feeds, den eine gewöhnliche Webseite in ihrem Kopf nennt. */
    public static function discover(string $html, string $base): ?string
    {
        // Die Angaben stehen im Kopf. Mehr muss niemand durchsuchen.
        \preg_match_all('/<link\b[^>]{0,2000}>/i', \substr($html, 0, 200000), $links);
        foreach ($links[0] as $link) {
            $attributes = [];
            \preg_match_all('/\b(rel|type|href)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $link, $found, \PREG_SET_ORDER);
            foreach ($found as $m) {
                $attributes[\strtolower($m[1])] = \html_entity_decode($m[4] ?? $m[3] ?? $m[2], \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
            }
            if (\in_array('alternate', \preg_split('/\s+/', \strtolower($attributes['rel'] ?? '')) ?: [], true) && \in_array(\strtolower($attributes['type'] ?? ''), Outgoing::FORMATS, true) && ($attributes['href'] ?? '') !== '') {
                try {
                    return SafeClient::resolve($base, \trim($attributes['href']));
                } catch (ProtocolError) {
                    continue;
                }
            }
        }

        return null;
    }

    public static function isHtml(string $text): bool
    {
        return \preg_match('/^\s*(?:<\?xml[^>]*>\s*)?(?:<!--.{0,2000}?-->\s*)*<(?:!doctype\s+html|html|head|body)\b/is', \substr($text, 0, 5000)) === 1;
    }

    /** Bringt den Text nach UTF-8 und entfernt, was XML-Leser in die Irre führen kann. */
    private static function prepare(string $xml, string $contentType): string
    {
        $name = match (true) {
            \str_starts_with($xml, "\xEF\xBB\xBF") => 'utf-8',
            \str_starts_with($xml, "\xFF\xFE") => 'utf-16le',
            \str_starts_with($xml, "\xFE\xFF") => 'utf-16be',
            \preg_match('/^\s*<\?xml[^>]*\bencoding\s*=\s*["\']([A-Za-z0-9._-]{1,40})["\']/', \substr($xml, 0, 500), $m) === 1 => \strtolower($m[1]),
            \preg_match('/charset\s*=\s*"?([A-Za-z0-9._-]{1,40})/i', $contentType, $m) === 1 => \strtolower($m[1]),
            default => 'utf-8',
        };
        $encoding = self::ENCODINGS[$name] ?? throw new ProtocolError('unsupported', "Der Feed verwendet den Zeichensatz {$name}. Lesbar sind UTF-8, UTF-16, ISO-8859-1 und Windows-1252.");
        $xml = (string)\mb_convert_encoding($xml, 'UTF-8', $encoding);
        $xml = \ltrim((string)\preg_replace('/^\x{FEFF}/u', '', $xml));
        $xml = (string)\preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $xml);
        // Kommentare und Anweisungen braucht niemand. Ein offener Kommentar voller Striche kostet den XML-Leser viele GB.
        // Offene Teile gelten bis zum Schluss, sonst durchsucht jeder weitere Anfang den ganzen Rest noch einmal.
        $xml = \ltrim((string)\preg_replace('/<!\[CDATA\[.*?(?:\]\]>|\z)(*SKIP)(*FAIL)|<!--.*?(?:-->|\z)|<\?.*?(?:\?>|\z)/s', '', $xml));
        // Ein Verweis auf die Beschreibung von RSS 0.91 ist harmlos und fällt weg. Eigene Definitionen darf niemand mitbringen.
        $xml = (string)\preg_replace('/^<!DOCTYPE[^<>\[\]]*+>\s*/i', '', $xml);
        if (\strncasecmp($xml, '<!DOCTYPE', 9) === 0) {
            throw self::definitions();
        }
        // Ein einzelnes & kommt in Überschriften oft vor. Der XML-Leser bräche dort ab.
        $xml = (string)\preg_replace('/<!\[CDATA\[.*?(?:\]\]>|\z)(*SKIP)(*FAIL)|&(?!(?:#\d{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,30});)/is', '&amp;', $xml);
        if (\strlen($xml) > 2 * self::MAX_BYTES) {
            // Kein gewöhnlicher Text wächst dabei so stark.
            throw new ProtocolError('too_large', 'Der Feed ist zu umfangreich.');
        }

        // Viele Feeds verwenden Kürzel aus HTML, die XML nicht kennt.
        return (string)\preg_replace_callback('/&(?!(?:amp|lt|gt|quot|apos);)([a-z][a-z0-9]{1,30};)/i', static fn (array $m): string => \htmlspecialchars(\html_entity_decode($m[0], \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), \ENT_QUOTES | \ENT_XML1, 'UTF-8'), $xml);
    }

    /** @return array{title: string, items: list<array{key: string, title: string, link: string, summary: string, body: string, at: int|null}>} */
    private static function read(string $xml, string $base): array
    {
        $reader = new \XMLReader();
        // Kleine Fehler sind in Feeds alltäglich. Der Leser macht dann weiter, wo er kann (XML_PARSE_RECOVER = 1).
        // Bis libxml 2.9 verwirft er bei einem abgeschnittenen Ende auch das letzte Stück davor. Leerraum hält es davon fern.
        if ($xml === '' || !$reader->XML($xml . \str_repeat(' ', 2048), 'UTF-8', \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING | 1)) {
            throw self::invalid();
        }
        $title = $root = '';
        $items = [];
        $item = null;
        $itemDepth = $nodes = 0;
        $itemSpace = $field = '';
        $fieldDepth = 0;
        while (@$reader->read()) {
            if (++$nodes > self::MAX_NODES || $reader->depth > self::MAX_DEPTH) {
                throw new ProtocolError('too_large', 'Der Feed ist zu umfangreich oder zu tief verschachtelt.');
            }
            $type = $reader->nodeType;
            if ($type === \XMLReader::DOC_TYPE || $type === \XMLReader::ENTITY_REF) {
                throw self::definitions();
            }
            if ($type === \XMLReader::ELEMENT) {
                $depth = $reader->depth;
                $name = $reader->localName;
                $space = $reader->namespaceURI;
                $empty = $reader->isEmptyElement;
                if ($depth === 0) {
                    $root = \strtolower($name);
                    if (!\in_array($root, ['rss', 'rdf', 'feed'], true)) {
                        throw self::invalid();
                    }
                } elseif ($field !== '') {
                    // Auszeichnung innerhalb einer Angabe, etwa XHTML in Atom
                    if (\preg_match('/^(?:' . self::BLOCKS . '|br|li)$/i', $name) === 1) {
                        self::append($item, $title, $field, $name === 'li' ? "\n- " : "\n");
                    }
                } elseif ($item === null && $name === ($root === 'feed' ? 'entry' : 'item')) {
                    if (\count($items) >= self::MAX_ITEMS) {
                        break;
                    }
                    if (!$empty) {
                        $item = [];
                        $itemDepth = $depth;
                        $itemSpace = $space;
                    }
                } elseif ($item !== null && $depth === $itemDepth + 1) {
                    if ($name === 'link' && $space === $itemSpace && $root === 'feed') {
                        if (\in_array($reader->getAttribute('rel') ?? 'alternate', ['alternate', ''], true)) {
                            $item['link'] ??= (string)$reader->getAttribute('href');
                        }
                        continue;
                    }
                    $key = match (true) {
                        $space === self::CONTENT && $name === 'encoded' => 'content',
                        $space === self::DC && $name === 'date' => 'dcdate',
                        $space === $itemSpace && \in_array($name, ['title', 'link', 'guid', 'id', 'description', 'summary', 'content', 'pubDate', 'published', 'updated'], true) => $name,
                        default => '',
                    };
                    if ($key !== '' && !isset($item[$key]) && !$empty) {
                        if ($key === 'guid' && \strtolower((string)$reader->getAttribute('isPermaLink')) !== 'false') {
                            $item['permalink'] = '1';
                        }
                        if ($root === 'feed' && \in_array($reader->getAttribute('type'), ['text', 'xhtml', null], true)) {
                            $item['plain:' . $key] = '1';
                        }
                        $item[$key] = '';
                        $field = $key;
                        $fieldDepth = $depth;
                    }
                } elseif ($item === null && $title === '' && $name === 'title' && $depth === ($root === 'feed' ? 1 : 2) && !$empty) {
                    $field = 'channel';
                    $fieldDepth = $depth;
                }
            } elseif ($type === \XMLReader::TEXT || $type === \XMLReader::CDATA || $type === \XMLReader::WHITESPACE || $type === \XMLReader::SIGNIFICANT_WHITESPACE) {
                if ($field !== '') {
                    self::append($item, $title, $field, $reader->value);
                }
            } elseif ($type === \XMLReader::END_ELEMENT) {
                if ($field !== '' && $reader->depth <= $fieldDepth) {
                    $field = '';
                } elseif ($field !== '' && \preg_match('/^(?:' . self::BLOCKS . ')$/i', $reader->localName) === 1) {
                    self::append($item, $title, $field, "\n");
                } elseif ($item !== null && $reader->depth <= $itemDepth) {
                    $items[] = $item;
                    $item = null;
                }
            }
        }
        $reader->close();
        if ($root === '') {
            throw self::invalid();
        }

        return ['title' => self::line($title, 200), 'items' => self::finish($items, $base)];
    }

    /** @param array<string, string>|null $item */
    private static function append(?array &$item, string &$title, string $field, string $text): void
    {
        if ($field === 'channel') {
            $title = \substr($title . $text, 0, 2000);
        } elseif ($item !== null && \strlen($item[$field] ?? '') < self::MAX_FIELD) {
            $item[$field] = ($item[$field] ?? '') . \mb_strcut($text, 0, self::MAX_FIELD, 'UTF-8');
        }
    }

    /**
     * @param list<array<string, string>> $found
     * @return list<array{key: string, title: string, link: string, summary: string, body: string, at: int|null}>
     */
    private static function finish(array $found, string $base): array
    {
        $items = [];
        foreach ($found as $item) {
            $text = static fn (string $key): string => isset($item["plain:{$key}"]) ? self::plain($item[$key] ?? '') : self::text($item[$key] ?? '');
            $id = \trim($item['guid'] ?? $item['id'] ?? '');
            $link = \trim($item['link'] ?? '') ?: (isset($item['permalink']) ? $id : '');
            try {
                $link = $link === '' || \preg_match('#^(?!https?:)[a-z][a-z0-9+.-]*:#i', $link) === 1 ? '' : SafeClient::resolve($base, $link);
            } catch (ProtocolError) {
                $link = '';
            }
            $link = Url::isWeb($link) ? $link : '';
            $long = $text('content');
            $short = $text(isset($item['summary']) ? 'summary' : 'description');
            $body = $long === '' ? $short : $long;
            // Weblogs hängen an ihren Auszug oft „[…]“ an.
            $summary = self::cut((string)\preg_replace('/\s*\[(?:…|\.\.\.)\]\s*$/u', '…', $short === '' ? $body : $short), 600);
            $title = self::line($text('title'), 200) ?: self::line($summary, 120);
            if ($title === '' || ($id === '' && $link === '')) {
                continue;
            }
            $items[] = [
                'key' => $id !== '' ? $id : $link, 'title' => $title, 'link' => $link, 'summary' => $summary, 'body' => \mb_strlen($body) > self::MAX_BODY ? \mb_substr($body, 0, self::MAX_BODY) . '…' : $body,
                'at' => self::time($item['pubDate'] ?? $item['published'] ?? $item['dcdate'] ?? $item['updated'] ?? ''),
            ];
        }

        return $items;
    }

    /** HTML als reiner Text mit Absätzen und Aufzählungen. */
    public static function text(string $html): string
    {
        if (\preg_match('/<[a-z!\/]|&[a-z#]/i', $html) !== 1) {
            return self::plain($html);
        }
        $html = (string)\preg_replace('#<!--.*?(?:-->|$)#s', '', $html);
        $html = (string)\preg_replace('#<(script|style|iframe|noscript|template|svg|head|object|select)\b[^>]*>.*?(?:</\1\s*>|$)#is', ' ', $html);
        // In HTML zählen nur Elemente als Umbruch. Zeilen aus dem Quelltext würden mitten im Satz trennen.
        if (\preg_match('#<(?:br|li|' . self::BLOCKS . ')\b#i', $html) === 1) {
            $html = (string)\preg_replace('/\s+/u', ' ', $html);
        }
        $html = (string)\preg_replace(['#<br\b[^>]*>#i', '#<li\b[^>]*>#i', '#</?(?:' . self::BLOCKS . ')\b[^>]*>#i'], ["\n", "\n- ", "\n\n"], $html);

        return self::plain(\html_entity_decode(\strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
    }

    private static function plain(string $text): string
    {
        $text = \str_replace(["\r\n", "\r", "\u{A0}"], ["\n", "\n", ' '], $text);
        // Steuerzeichen und Zeichen, die die Schreibrichtung umkehren, könnten den Leser täuschen.
        $text = (string)\preg_replace('/[^\P{Cc}\n\t]|(?!\x{200D})\p{Cf}/u', '', $text);
        $text = (string)\preg_replace(['/[ \t]+/', '/ ?\n ?/', '/\n{3,}/', '/\n- (?=\n|$)/'], [' ', "\n", "\n\n", ''], $text);

        return \trim($text);
    }

    private static function line(string $text, int $max): string
    {
        return self::cut(\trim((string)\preg_replace('/\s+/u', ' ', self::plain($text))), $max);
    }

    /** Kürzt am Ende eines Wortes. */
    private static function cut(string $text, int $max): string
    {
        if (\mb_strlen($text) <= $max) {
            return $text;
        }
        $short = \mb_substr($text, 0, $max - 1);

        return \rtrim((string)\preg_replace('/\s+\S{0,40}$/u', '', $short), " \n,.;:") . '…';
    }

    private static function time(string $value): ?int
    {
        $value = \trim($value);
        // Nur vollständige Angaben. `strtotime` versteht sonst auch Wörter wie „tomorrow“.
        if (\strlen($value) > 60 || \preg_match('/^(?:[a-z]{3,9},?\s+)?\d{1,2}\s+[a-z]{3,9}\s+\d{2,4}\s+\d|^\d{4}-\d{2}-\d{2}(?:[T ]|$)/i', $value) !== 1) {
            return null;
        }
        $time = \strtotime($value);

        return $time === false || $time <= 0 ? null : $time;
    }

    private static function definitions(): ProtocolError
    {
        return new ProtocolError('invalid_data', 'Der Feed bringt eigene XML-Definitionen mit. Aus Sicherheitsgründen liest das Programm ihn nicht.');
    }

    private static function invalid(): ProtocolError
    {
        return new ProtocolError('invalid_data', 'Unter dieser Adresse steht kein lesbarer Feed. Gebraucht wird die Adresse von RSS oder Atom.');
    }
}
