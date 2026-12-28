<?php

declare(strict_types=1);

namespace MuLink\Ui;

/**
 * Bausteine einer Seite. Jede Umgebung stellt sie in ihrem eigenen Stil dar.
 */
final class Block
{
    /** @param array<string, mixed> $props */
    private function __construct(public readonly string $kind, public readonly array $props)
    {
    }

    /** Derselbe Baustein mit einzelnen anderen Angaben. @param array<string, mixed> $props */
    public function with(array $props): self
    {
        return new self($this->kind, $props + $this->props);
    }

    /**
     * Lässt nur einen Knopf hervorgehoben: den ersten sichtbaren, sonst den ersten in einem eingeklappten Bereich.
     * Für Seiten, auf denen mehrere Formulare je nach Lage nebeneinander stehen.
     *
     * @param list<Block> $blocks
     * @return list<Block>
     */
    public static function oneMain(array $blocks): array
    {
        $main = self::firstMain($blocks, false) ?? self::firstMain($blocks, true);

        return $main === null ? $blocks : self::keepMain($blocks, $main);
    }

    /** @param list<Block> $blocks */
    private static function firstMain(array $blocks, bool $closed): ?self
    {
        foreach ($blocks as $block) {
            if ($block->kind === 'form' && ($block->props['options']['style'] ?? 'primary') === 'primary') {
                return $block;
            }
            $found = $block->kind === 'section' || ($block->kind === 'details' && ($closed || $block->props['open'])) ? self::firstMain($block->props['blocks'], $closed) : null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @param list<Block> $blocks @return list<Block> */
    private static function keepMain(array $blocks, self $main): array
    {
        return \array_map(static fn (self $b): self => match (true) {
            $b === $main => $b,
            $b->kind === 'form' && ($b->props['options']['style'] ?? 'primary') === 'primary' => $b->with(['options' => ['style' => ''] + $b->props['options']]),
            $b->kind === 'section', $b->kind === 'details' => $b->with(['blocks' => self::keepMain($b->props['blocks'], $main)]),
            default => $b,
        }, $blocks);
    }

    /** @param list<Block> $blocks @param list<Button> $actions */
    public static function section(string $title, array $blocks, string $intro = '', array $actions = [], string $id = ''): self
    {
        return new self('section', \compact('title', 'blocks', 'intro', 'actions', 'id'));
    }

    /** Hinweis: info, success, warning, danger */
    public static function notice(string $text, string $tone = 'info', ?Button $action = null): self
    {
        return new self('notice', \compact('text', 'tone', 'action'));
    }

    /**
     * Tabelle, auf schmalen Bildschirmen als Karten. Dort steht die Überschrift neben jedem Wert. Mit `:clear` am Schlüssel
     * entfällt sie, weil der Wert für sich spricht, etwa bei Namen, Arten und Beteiligten. Marken und Knöpfe brauchen sie nie.
     *
     * @param array<string, string> $columns Schlüssel → Überschrift, mit `:num` am Schlüssel rechtsbündig, mit `:pick` für Kästchen zum Ankreuzen
     * @param list<array<string, string|int|bool|Inline|null>> $rows `_route` macht die Zeile anklickbar, `_strong` hebt sie hervor, `_sub` ordnet sie der vorigen unter, `_id` gibt ihr eine Sprungmarke
     */
    public static function table(array $columns, array $rows, string $empty = 'Noch keine Einträge.', string $caption = ''): self
    {
        return new self('table', \compact('columns', 'rows', 'empty', 'caption'));
    }

    /** Liste aus Einträgen mit Titel, Text und Zusätzen. @param list<array{title: string|Inline, text?: string, meta?: list<string|Inline>, route?: string, tone?: string, unread?: bool, entity?: mixed, actions?: list<Inline>}> $items */
    public static function items(array $items, string $empty = 'Noch keine Einträge.'): self
    {
        return new self('items', \compact('items', 'empty'));
    }

    /**
     * Formular. Es sendet an `$route`.
     *
     * @param list<Field|Block> $fields
     * @param array{style?: string, cancel?: string, confirm?: ?string, id?: string, params?: array<string, string>, method?: string, compact?: bool, wide?: bool, value?: array{0: string, 1: string}, secondary?: list<array{0: string, 1: string, 2: string}>} $options
     *        wide: so breit wie die Seite, für Formulare mit Tabelle, value: Name und Wert des Hauptknopfs, secondary: weitere Knöpfe mit Text, Name und Wert
     */
    public static function form(string $route, array $fields, string $submit = 'Speichern', array $options = []): self
    {
        return new self('form', \compact('route', 'fields', 'submit', 'options'));
    }

    /** Gruppe von Feldern in einem Formular. @param list<Field> $fields */
    public static function fieldset(string $title, array $fields, string $intro = '', bool $collapsed = false): self
    {
        return new self('fieldset', \compact('title', 'fields', 'intro', 'collapsed'));
    }

    /** Angaben als Liste aus Bezeichnung und Wert. Leere Werte entfallen. @param array<string, string|int|Inline|Block|null> $facts */
    public static function facts(array $facts): self
    {
        return new self('facts', ['facts' => \array_filter($facts, static fn ($v): bool => $v !== null && $v !== '')]);
    }

    /** Absätze mit einfacher Auszeichnung (siehe `Text`). */
    public static function text(string $text, bool $document = false): self
    {
        return new self('text', \compact('text', 'document'));
    }

    /** Text einer eigenen Seite. Seine Überschriften gliedern die ganze Seite. */
    public static function article(string $text): self
    {
        return new self('article', \compact('text'));
    }

    /** Verlauf. @param list<array{title: string|Inline, meta: list<string|Inline>, blocks?: list<Block>, tone?: string}> $entries */
    public static function timeline(array $entries): self
    {
        return new self('timeline', \compact('entries'));
    }

    /** Große Zahlen. @param list<array{label: string, value: string, note?: string, route?: string, tone?: string}> $tiles */
    public static function tiles(array $tiles): self
    {
        return new self('tiles', \compact('tiles'));
    }

    /** Karteikarten zum Wechseln der Ansicht. @param list<array{title: string, route: string, active: bool, count?: int, params?: array<string, string>}> $tabs */
    public static function tabs(array $tabs): self
    {
        return new self('tabs', \compact('tabs'));
    }

    /** @param list<Button> $buttons */
    public static function buttons(array $buttons): self
    {
        return new self('buttons', \compact('buttons'));
    }

    /** Einklappbarer Bereich. @param list<Block> $blocks */
    public static function details(string $title, array $blocks, bool $open = false): self
    {
        return new self('details', \compact('title', 'blocks', 'open'));
    }

    /** Langer Text zum Kopieren, etwa ein Zugangsschlüssel. */
    public static function copy(string $label, string $value, string $help = ''): self
    {
        return new self('copy', \compact('label', 'value', 'help'));
    }

    /**
     * Liniendiagramm oder Säulen.
     *
     * @param list<array{x: string, y: float, y2?: float}> $points
     * @param array{type?: string, unit?: string, title: string, label2?: string, label?: string} $options
     */
    public static function chart(array $points, array $options): self
    {
        return new self('chart', \compact('points', 'options'));
    }

    /** Unterschiede zweier Fassungen. */
    public static function diff(string $before, string $after): self
    {
        return new self('diff', \compact('before', 'after'));
    }

    /** Ausweis oder anderer Nachweis als Karte. @param array<string, string|Inline|null> $facts @param string $emblem Wappen oder Flagge des ausstellenden Staates */
    public static function document(string $title, string $issuer, string $holder, array $facts, string $status, string $tone, string $image = '', string $emblem = ''): self
    {
        return new self('document', \compact('title', 'issuer', 'holder', 'facts', 'status', 'tone', 'image', 'emblem'));
    }

    /** Mehrere Bausteine nebeneinander, auf schmalen Bildschirmen untereinander. @param list<list<Block>> $columns */
    public static function columns(array $columns): self
    {
        return new self('columns', \compact('columns'));
    }

    public static function pages(int $page, int $pages, string $route, array $params = []): self
    {
        return new self('pages', \compact('page', 'pages', 'route', 'params'));
    }

    /** Bild aus geprüfter Quelle (Daten-URI oder https). */
    public static function image(string $src, string $alt): self
    {
        return new self('image', \compact('src', 'alt') + ['route' => '', 'width' => 0, 'height' => 0]);
    }

    /** Bild, das dieser Staat selbst ausliefert. */
    public static function picture(string $route, string $alt, int $width, int $height): self
    {
        return new self('image', ['src' => ''] + \compact('alt', 'route', 'width', 'height'));
    }

    /**
     * Breiter Teil mit einer schmaleren Spalte daneben, auf schmalen Bildschirmen untereinander.
     *
     * @param list<Block> $main
     * @param list<Block> $side
     * @param bool $sideFirst Die Spalte steht links.
     * @param string $name Zusatz für die Gestaltung, wird zur Klasse `mu-split-<name>`
     */
    public static function split(array $main, array $side, bool $sideFirst = false, string $name = ''): self
    {
        return new self('split', \compact('main', 'side', 'sideFirst', 'name'));
    }
}
