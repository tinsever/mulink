<?php

declare(strict_types=1);

namespace MuLink\Feeds;

/**
 * Schreibt einen Feed als RSS 2.0 oder Atom 1.0. Alle Angaben sind reiner Text, nur `html` ist fertiges HTML.
 */
final class Document
{
    /** Mehr nimmt kein Feed auf. Ältere Beiträge fallen dann weg. */
    public const MAX_BYTES = 1048576;

    /**
     * @param string $id feste Kennung des Feeds
     * @param string $link Seite, zu der er gehört
     * @param list<array{id: string, title: string, link: string, summary: string, html: string, author: string, category: string, published: int, updated: int}> $entries neueste zuerst
     */
    public function __construct(
        private readonly string $id,
        private readonly string $title,
        private readonly string $description,
        private readonly string $link,
        private readonly string $author,
        private readonly string $language,
        private readonly array $entries,
    ) {
    }

    /** @param string $self Adresse, unter der dieser Feed steht */
    public function rss(string $self): string
    {
        $head = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/">' . "\n<channel>\n"
            . self::tag('title', $this->title) . self::tag('link', $this->link) . self::tag('description', $this->description === '' ? $this->title : $this->description)
            . self::tag('language', $this->language) . '<atom:link href="' . self::e($self) . '" rel="self" type="application/rss+xml"/>' . "\n"
            . ($this->entries === [] ? '' : self::tag('lastBuildDate', self::date($this->updated())));

        return $head . $this->entries(static fn (array $e): string => "<item>\n"
            . self::tag('title', $e['title']) . self::tag('link', $e['link']) . '<guid isPermaLink="false">' . self::e($e['id']) . "</guid>\n"
            . self::tag('pubDate', self::date($e['published'])) . self::tag('dc:creator', $e['author']) . self::tag('category', $e['category'])
            // In RSS ist die Beschreibung selbst HTML, deshalb wird der Text zweimal maskiert.
            . self::tag('description', \htmlspecialchars($e['summary'], \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8')) . ($e['html'] === '' ? '' : self::tag('content:encoded', $e['html']))
            . "</item>\n", \strlen($head)) . "</channel>\n</rss>\n";
    }

    public function atom(string $self): string
    {
        $head = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<feed xmlns="http://www.w3.org/2005/Atom" xml:lang="' . self::e($this->language) . "\">\n"
            . self::tag('id', $this->id) . self::tag('title', $this->title) . ($this->description === '' ? '' : self::tag('subtitle', $this->description)) . self::tag('updated', self::iso($this->updated()))
            . '<author>' . \trim(self::tag('name', $this->author)) . "</author>\n"
            . '<link rel="self" type="application/atom+xml" href="' . self::e($self) . "\"/>\n" . '<link rel="alternate" type="text/html" href="' . self::e($this->link) . "\"/>\n";

        return $head . $this->entries(static fn (array $e): string => "<entry>\n"
            . self::tag('id', $e['id']) . self::tag('title', $e['title']) . '<link rel="alternate" href="' . self::e($e['link']) . "\"/>\n"
            . self::tag('published', self::iso($e['published'])) . self::tag('updated', self::iso(\max($e['published'], $e['updated'])))
            . '<author>' . \trim(self::tag('name', $e['author'])) . "</author>\n" . '<category term="' . self::e($e['category']) . "\"/>\n"
            . ($e['summary'] === '' ? '' : '<summary type="text">' . self::e($e['summary']) . "</summary>\n") . ($e['html'] === '' ? '' : '<content type="html">' . self::e($e['html']) . "</content>\n")
            . "</entry>\n", \strlen($head)) . "</feed>\n";
    }

    /** @param callable(array<string, mixed>): string $write */
    private function entries(callable $write, int $size): string
    {
        $xml = '';
        foreach ($this->entries as $entry) {
            $next = $write($entry);
            if ($size + \strlen($xml) + \strlen($next) > self::MAX_BYTES) {
                break;
            }
            $xml .= $next;
        }

        return $xml;
    }

    private function updated(): int
    {
        return $this->entries === [] ? 0 : \max(\array_map(static fn (array $e): int => \max($e['published'], $e['updated']), $this->entries));
    }

    private static function tag(string $name, string $value): string
    {
        return "<{$name}>" . self::e($value) . "</{$name}>\n";
    }

    /** Maskiert und lässt weg, was XML 1.0 nicht darstellen kann. */
    private static function e(string $value): string
    {
        $value = \htmlspecialchars($value, \ENT_QUOTES | \ENT_XML1 | \ENT_SUBSTITUTE, 'UTF-8');

        return (string)\preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
    }

    private static function date(int $time): string
    {
        return \gmdate('D, d M Y H:i:s', $time) . ' GMT';
    }

    private static function iso(int $time): string
    {
        return \gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
