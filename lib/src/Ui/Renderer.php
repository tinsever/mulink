<?php

declare(strict_types=1);

namespace MuLink\Ui;

use MuLink\Identity\Entity;
use MuLink\Support\Readable;

/**
 * Macht aus Bausteinen HTML. Umgebungen passen Klassen und einzelne Methoden an ihren Stil an.
 *
 * Alle Texte werden hier maskiert. Bildschirme liefern nie fertiges HTML.
 */
class Renderer
{
    protected Context $c;

    private int $ids = 0;

    /** Steht die Fehlermeldung schon an einem Feld? Mehrere Gruppen von Kästchen teilen sich einen Namen. */
    private bool $reported = false;

    /** @var array<string, string>|null Währungen zur Auswahl, für alle Felder einer Seite nur einmal gelesen */
    private ?array $currencies = null;

    /** Inhalt der Seite ohne Rahmen, Überschrift und Menü. */
    public function content(Page $page): string
    {
        $this->c = $page->context ?? throw new \LogicException('Die Seite stammt nicht aus Ui::handle().');

        $this->reported = false;
        $this->currencies = null;

        return $this->blocks($page->blocks);
    }

    protected static function e(string|int|float|null $text): string
    {
        return \htmlspecialchars(Readable::text((string)$text), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    protected function id(string $prefix = 'mu'): string
    {
        return $prefix . '-' . ++$this->ids;
    }

    /** @param list<Block> $blocks */
    public function blocks(array $blocks): string
    {
        return \implode('', \array_map($this->block(...), $blocks));
    }

    public function block(Block $block): string
    {
        $p = $block->props;

        return match ($block->kind) {
            'section' => $this->section($p['title'], $this->blocks($p['blocks']), $p['intro'], $p['actions'], $p['id']),
            'notice' => $this->notice($p['text'], $p['tone'], $p['action'] ?? null),
            'table' => $this->table($p['columns'], $p['rows'], $p['empty'], $p['caption']),
            'items' => $this->items($p['items'], $p['empty']),
            'form' => $this->form($p['route'], $p['fields'], $p['submit'], $p['options']),
            'fieldset' => $this->fieldset($p['title'], $p['fields'], $p['intro'], $p['collapsed'], $p['optional'] ?? false),
            'facts' => $this->facts($p['facts']),
            'text' => $this->text($p['text'], $p['document']),
            'article' => '<div class="mu-text mu-article">' . Text::html($p['text'], 2) . '</div>',
            'timeline' => $this->timeline($p['entries']),
            'tiles' => $this->tiles($p['tiles']),
            'tabs' => $this->tabs($p['tabs']),
            'buttons' => $this->buttons($p['buttons']),
            'details' => $this->details($p['title'], $this->blocks($p['blocks']), $p['open']),
            'copy' => $this->copy($p['label'], $p['value'], $p['help']),
            'chart' => $this->chart($p['points'], $p['options']),
            'diff' => $this->diff($p['before'], $p['after']),
            'document' => $this->document($p),
            'columns' => $this->columns($p['columns']),
            'pages' => $this->pages($p['page'], $p['pages'], $p['route'], $p['params']),
            'image' => $this->image($p['route'] === '' ? $this->c->picture($p['src']) : $this->c->url($p['route']), $p['alt'], $p['width'], $p['height']),
            'split' => $this->split($p['main'], $p['side'], $p['sideFirst'], $p['name']),
            default => throw new \LogicException("Unbekannter Baustein {$block->kind}."),
        };
    }

    /** @param array<string, string|int> $params */
    protected function url(string $route, array $params = []): string
    {
        return self::e($this->c->url($route, $params));
    }

    // Teile einer Zeile

    public function inline(string|int|Inline|null $value): string
    {
        if (!$value instanceof Inline) {
            return self::e($value);
        }
        $p = $value->props;

        return match ($value->kind) {
            'link' => '<a href="' . $this->url($p['route'], $p['params']) . '"' . ($p['external'] ? ' rel="noopener" target="_blank"' : '') . '>' . self::e($p['text']) . '</a>',
            'button' => '<a class="' . $this->buttonClass('', true) . '" href="' . $this->url($p['route'], $p['params']) . '">' . self::e($p['text']) . '</a>',
            'badge' => $this->badge($p['text'], $p['tone']),
            'time' => $this->time($p['time'], $p['dateOnly']),
            'stack' => '<span class="mu-stack"><span class="mu-stack-main">' . $this->inline($p['main']) . '</span>' . ($p['sub'] === null || $p['sub'] === '' ? '' : '<span class="mu-stack-sub">' . $this->inline($p['sub']) . '</span>') . '</span>',
            'code' => '<code class="mu-code">' . self::e($p['text']) . '</code>',
            'muted' => '<span class="mu-muted">' . self::e($p['text']) . '</span>',
            'strong' => '<strong>' . self::e($p['text']) . '</strong>',
            'row' => '<span class="mu-inline">' . \implode(' ', \array_map($this->inline(...), $p['parts'])) . '</span>',
            'entity' => $this->entity($p['entity'], $p['link']),
            'state' => '<span class="mu-entity mu-state"><span class="mu-emblem-box">' . $this->emblem($p['emblem']) . '</span><span class="mu-stack"><span class="mu-entity-name">' . self::e($p['name']) . '</span><span class="mu-stack-sub">' . self::e($p['sub']) . '</span></span></span>',
            'post' => $this->postButton($p),
            'check' => '<label class="mu-pick"><input type="checkbox" name="' . self::e($p['name']) . '" value="' . self::e($p['value']) . '"' . ($p['checked'] ? ' checked' : '') . self::follows($p['follows']) . '><span class="mu-visually-hidden">' . self::e($p['label']) . '</span></label>',
            'input' => '<input type="text" class="mu-cell-input" name="' . self::e($p['name']) . '" value="' . self::e($p['value']) . '" maxlength="' . (int)$p['max'] . '" aria-label="' . self::e($p['label']) . '"' . self::follows($p['follows']) . '>',
            'select' => '<select class="mu-cell-input" name="' . self::e($p['name']) . '" aria-label="' . self::e($p['label']) . '">' . $this->options($p['options'], $p['value']) . '</select>',
            'submit' => $this->rowSubmit($p),
            default => throw new \LogicException("Unbekannter Zeilenbaustein {$value->kind}."),
        };
    }

    private static function follows(string $value): string
    {
        return $value === '' ? '' : ' data-mu-follows="' . self::e($value) . '"';
    }

    protected function badge(string $text, string $tone): string
    {
        return '<span class="mu-badge mu-' . self::e($tone) . '">' . self::e($text) . '</span>';
    }

    protected function time(int|string|null $time, bool $dateOnly): string
    {
        if ($time === null || $time === '') {
            return '';
        }
        $unix = \is_int($time) ? $time : (int)\strtotime($time);
        if (\is_string($time) && \preg_match('/^\d{4}-\d{2}-\d{2}$/', $time) === 1) {
            return '<time datetime="' . self::e($time) . '">' . self::e(\implode('.', \array_reverse(\explode('-', $time)))) . '</time>';
        }

        return '<time datetime="' . \gmdate('Y-m-d\TH:i:s\Z', $unix) . '">' . self::e($this->c->date($unix, !$dateOnly)) . '</time>';
    }

    protected function entity(Entity $entity, bool $link): string
    {
        $name = '<span class="mu-entity-name">' . self::e($entity->name) . '</span>';
        $html = $this->avatar($entity) . '<span class="mu-stack">' . $name . '<span class="mu-stack-sub">' . self::e($entity->address) . '</span></span>';

        return $link ? '<a class="mu-entity" href="' . $this->url('adressbuch/' . $entity->id) . '">' . $html . '</a>' : '<span class="mu-entity">' . $html . '</span>';
    }

    public function avatar(Entity $entity, string $class = ''): string
    {
        $image = $this->c->picture($entity->text('image'));
        if ($image !== '') {
            return '<img class="mu-avatar ' . $class . '" src="' . self::e($image) . '" alt="" loading="lazy">';
        }
        $initials = '';
        foreach (\array_slice(\preg_split('/[\s-]+/u', $entity->name) ?: [], 0, 2) as $part) {
            $initials .= \mb_strtoupper(\mb_substr($part, 0, 1));
        }

        return '<span class="mu-avatar mu-avatar-' . (\hexdec(\substr(\md5($entity->id), 0, 2)) % 6) . ' ' . $class . '" aria-hidden="true">' . self::e($initials) . '</span>';
    }

    /** Wappen oder Flagge eines Staates in eigenen Proportionen. Ohne Bild bleibt die Stelle leer. */
    protected function emblem(string $src): string
    {
        $src = $this->c->picture($src);

        return $src === '' ? '' : '<img class="mu-emblem" src="' . self::e($src) . '" alt="" loading="lazy">';
    }

    public static function isImage(string $src): bool
    {
        return \preg_match('#^(https://[^\s"\'<>]+|data:image/(png|jpeg|webp|gif);base64,[A-Za-z0-9+/=]+)$#', $src) === 1;
    }

    /** @param array<string, mixed> $p */
    protected function postButton(array $p): string
    {
        $hidden = $p['hidden'] + ['_step' => \MuLink\Support\Codec::uuid()];

        return '<form method="post" action="' . $this->url($p['route']) . '" class="mu-inline-form"' . $this->confirm($p['confirm']) . '>' . $this->hidden($hidden)
            . '<button type="submit" class="' . $this->buttonClass($p['style'], true) . '">' . self::e($p['text']) . '</button></form>';
    }

    /** @param array<string, mixed> $p */
    private function rowSubmit(array $p): string
    {
        $icon = $p['icon'] === '' ? '' : $this->icon($p['icon']);

        return '<button type="submit" class="' . $this->buttonClass('', true) . ' mu-row-submit" name="' . self::e($p['name']) . '" value="' . self::e($p['value']) . '" title="' . self::e($p['label']) . '"' . ($p['disabled'] ? ' disabled' : '') . ' formnovalidate>'
            . ($icon === '' ? '<span aria-hidden="true">' . self::e($p['text']) . '</span>' : $icon) . '<span class="mu-visually-hidden">' . self::e($p['label']) . '</span></button>';
    }

    protected function confirm(?string $text): string
    {
        return $text === null || $text === '' ? '' : ' data-mu-confirm="' . self::e($text) . '"';
    }

    /** @param array<string, string> $values */
    protected function hidden(array $values): string
    {
        $values[$this->c->session->csrfField()] = $this->c->session->csrfToken();
        $html = '';
        foreach ($values as $name => $value) {
            $html .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }

        return $html;
    }

    protected function buttonClass(string $style, bool $small = false): string
    {
        return 'mu-button' . match ($style) {
            'primary' => ' mu-primary', 'danger' => ' mu-danger-button', default => '',
        } . ($small ? ' mu-small' : '');
    }

    protected function icon(string $name): string
    {
        return '';
    }

    public function button(Button $b): string
    {
        return '<a class="' . $this->buttonClass($b->primary ? 'primary' : '') . '" href="' . $this->url($b->route, $b->params) . '">' . ($b->icon === '' ? '' : $this->icon($b->icon)) . '<span>' . self::e($b->text) . '</span></a>';
    }

    // Bausteine

    /** @param list<Button> $actions */
    protected function section(string $title, string $html, string $intro, array $actions, string $id): string
    {
        $head = $title === '' ? '' : '<h2>' . self::e($title) . '</h2>';
        $head .= $actions === [] ? '' : '<div class="mu-section-actions">' . \implode('', \array_map($this->button(...), $actions)) . '</div>';

        return '<section class="mu-section"' . ($id === '' ? '' : ' id="' . self::e($id) . '"') . '>' . ($head === '' ? '' : '<header class="mu-section-head">' . $head . '</header>')
            . ($intro === '' ? '' : '<p class="mu-intro">' . self::e($intro) . '</p>') . $html . '</section>';
    }

    protected function notice(string $text, string $tone, ?Button $action = null): string
    {
        return '<div class="mu-notice mu-' . self::e($tone) . '" role="' . ($tone === 'danger' ? 'alert' : 'status') . '"><p>' . Text::inline($text) . '</p>' . ($action === null ? '' : $this->button($action)) . '</div>';
    }

    /**
     * @param array<string, string> $columns
     * @param list<array<string, mixed>> $rows
     */
    protected function table(array $columns, array $rows, string $empty, string $caption): string
    {
        if ($rows === []) {
            return $this->empty($empty);
        }
        $clear = self::clearColumns($columns, $rows);
        $class = static fn (string $key): string => match (true) {
            \str_ends_with($key, ':num') => ' class="mu-num"',
            \str_ends_with($key, ':pick') => ' class="mu-pick-cell"',
            isset($clear[$key]) => ' class="mu-clear"',
            default => '',
        };
        $picks = \array_filter($rows, static fn (array $row): bool => \array_filter($row, static fn (mixed $cell): bool => $cell instanceof Inline && $cell->kind === 'check' && $cell->props['name'] === 'pick[]') !== []) !== [];
        // Erst das Programm im Browser zeigt den Knopf. Ohne JavaScript täte er nichts.
        $html = $picks ? '<p class="mu-pick-all"><button type="button" class="' . $this->buttonClass('') . '" data-mu-pick-all hidden>Alle ankreuzen</button></p>' : '';
        $html .= '<div class="mu-table-wrap"><table class="' . $this->tableClass() . '">' . ($caption === '' ? '' : '<caption>' . self::e($caption) . '</caption>') . '<thead><tr>';
        foreach ($columns as $key => $title) {
            $html .= '<th scope="col"' . $class($key) . '>' . ($title === '' ? '<span class="mu-visually-hidden">Aktion</span>' : self::e($title)) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $rank = \implode(' ', \array_filter([($row['_strong'] ?? false) ? 'mu-strong' : '', ($row['_sub'] ?? false) ? 'mu-sub' : '']));
            $html .= '<tr' . (isset($row['_id']) ? ' id="' . self::e($row['_id']) . '"' : '') . ($rank === '' ? '' : ' class="' . $rank . '"') . '>';
            $first = true;
            foreach ($columns as $key => $title) {
                $pick = \str_ends_with($key, ':pick');
                $cell = $this->inline($row[self::columnName($key)] ?? '');
                if ($first && !$pick && isset($row['_route'])) {
                    $cell = '<a class="mu-row-link" href="' . $this->url($row['_route']) . '">' . $cell . '</a>';
                }
                $html .= '<td data-label="' . self::e($title) . '"' . $class($key) . '>' . $cell . '</td>';
                $first = $first && $pick;
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    private static function columnName(string $key): string
    {
        return \str_replace([':num', ':pick', ':clear'], '', $key);
    }

    /**
     * Spalten, deren Werte auf dem Telefon ohne Überschrift auskommen: so gekennzeichnete, solche ohne Überschrift und die
     * einzige Spalte mit Marken. Bei mehreren Markenspalten muss dabeistehen, was welche bedeutet.
     *
     * @param array<string, string> $columns
     * @param list<array<string, mixed>> $rows
     * @return array<string, true>
     */
    private static function clearColumns(array $columns, array $rows): array
    {
        $clear = $badges = [];
        foreach ($columns as $key => $title) {
            if ($title === '' || \str_ends_with($key, ':clear')) {
                $clear[$key] = true;
                continue;
            }
            $cells = \array_filter(\array_column($rows, self::columnName($key)), static fn (mixed $cell): bool => $cell !== null && $cell !== '');
            if ($cells !== [] && \array_filter($cells, static fn (mixed $cell): bool => !$cell instanceof Inline || $cell->kind !== 'badge') === []) {
                $badges[$key] = true;
            }
        }

        return $clear + (\count($badges) === 1 ? $badges : []);
    }

    protected function tableClass(): string
    {
        return 'mu-table';
    }

    protected function empty(string $text): string
    {
        return '<p class="mu-empty">' . self::e($text) . '</p>';
    }

    /** @param list<array<string, mixed>> $items */
    protected function items(array $items, string $empty): string
    {
        if ($items === []) {
            return $this->empty($empty);
        }
        $html = '<ul class="mu-items">';
        foreach ($items as $item) {
            $title = $this->inline($item['title']);
            if (isset($item['route'])) {
                $title = '<a class="mu-item-link" href="' . $this->url($item['route']) . '">' . $title . '</a>';
            }
            $html .= '<li class="mu-item' . (($item['unread'] ?? false) ? ' mu-unread' : '') . '">' . (($item['entity'] ?? null) instanceof Entity ? $this->avatar($item['entity']) : '')
                . '<div class="mu-item-body"><div class="mu-item-title">' . $title . (($item['unread'] ?? false) ? ' <span class="mu-visually-hidden">ungelesen</span>' : '') . '</div>'
                . (($item['text'] ?? '') === '' ? '' : '<p class="mu-item-text">' . self::e($item['text']) . '</p>')
                . (($item['meta'] ?? []) === [] ? '' : '<div class="mu-item-meta">' . \implode('', \array_map(fn ($m): string => '<span>' . $this->inline($m) . '</span>', $item['meta'])) . '</div>') . '</div>'
                . (($item['actions'] ?? []) === [] ? '' : '<div class="mu-item-actions">' . \implode('', \array_map($this->inline(...), $item['actions'])) . '</div>') . '</li>';
        }

        return $html . '</ul>';
    }

    /** @param array<string, mixed> $facts */
    protected function facts(array $facts): string
    {
        $html = '';
        foreach ($facts as $label => $value) {
            $html .= '<div><dt>' . self::e($label) . '</dt><dd>' . ($value instanceof Block ? $this->block($value) : self::breakAddress($this->inline($value))) . '</dd></div>';
        }

        return $html === '' ? '' : '<dl class="mu-facts">' . $html . '</dl>';
    }

    /** Lange Adressen brechen nach dem @ um, nicht mitten im Wort. */
    private static function breakAddress(string $html): string
    {
        return \preg_match('/^[^\s@<]+@[^\s@<]+$/D', $html) === 1 ? \str_replace('@', '@<wbr>', $html) : $html;
    }

    protected function text(string $text, bool $document): string
    {
        return '<div class="' . ($document ? 'mu-document-text' : 'mu-text') . '">' . Text::html($text) . '</div>';
    }

    /** @param list<array<string, mixed>> $entries */
    protected function timeline(array $entries): string
    {
        $html = '<ol class="mu-timeline">';
        foreach ($entries as $entry) {
            $html .= '<li class="mu-tone-' . self::e($entry['tone'] ?? 'neutral') . '"><div class="mu-timeline-title">' . $this->inline($entry['title']) . '</div><div class="mu-item-meta">'
                . \implode('', \array_map(fn ($m): string => '<span>' . $this->inline($m) . '</span>', $entry['meta'])) . '</div>' . $this->blocks($entry['blocks'] ?? []) . '</li>';
        }

        return $html . '</ol>';
    }

    /** @param list<array<string, string>> $tiles */
    protected function tiles(array $tiles): string
    {
        $html = '<div class="mu-tiles">';
        foreach ($tiles as $tile) {
            $inner = '<span class="mu-tile-label">' . self::e($tile['label']) . '</span><span class="mu-tile-value">' . self::e($tile['value']) . '</span>' . (($tile['note'] ?? '') === '' ? '' : '<span class="mu-tile-note">' . self::e($tile['note']) . '</span>');
            $class = 'mu-tile mu-tone-' . self::e($tile['tone'] ?? 'neutral');
            $html .= isset($tile['route']) ? '<a class="' . $class . '" href="' . $this->url($tile['route']) . '">' . $inner . '</a>' : '<div class="' . $class . '">' . $inner . '</div>';
        }

        return $html . '</div>';
    }

    /** @param list<array<string, mixed>> $tabs */
    protected function tabs(array $tabs): string
    {
        $html = '<nav class="mu-tabs" aria-label="Ansicht"><ul>';
        foreach ($tabs as $tab) {
            $html .= '<li><a href="' . $this->url($tab['route'], $tab['params'] ?? []) . '"' . ($tab['active'] ? ' aria-current="page"' : '') . '>' . self::e($tab['title']) . (($tab['count'] ?? 0) > 0 ? ' <span class="mu-count">' . (int)$tab['count'] . '</span>' : '') . '</a></li>';
        }

        return $html . '</ul></nav>';
    }

    /** @param list<Button> $buttons */
    protected function buttons(array $buttons): string
    {
        return '<div class="mu-buttons">' . \implode('', \array_map($this->button(...), $buttons)) . '</div>';
    }

    protected function details(string $title, string $html, bool $open): string
    {
        return '<details class="mu-details"' . ($open ? ' open' : '') . '><summary>' . self::e($title) . '</summary><div class="mu-details-body">' . $html . '</div></details>';
    }

    protected function copy(string $label, string $value, string $help): string
    {
        $id = $this->id('copy');

        return '<div class="mu-copy"><label for="' . $id . '">' . self::e($label) . '</label><textarea id="' . $id . '" readonly rows="' . \min(12, \array_sum(\array_map(static fn (string $line): int => 1 + (int)(\strlen($line) / 70), \explode("\n", $value)))) . '" spellcheck="false">' . self::e($value) . '</textarea>'
            . '<button type="button" class="' . $this->buttonClass('', true) . '" data-mu-copy="' . $id . '" hidden>Kopieren</button>' . ($help === '' ? '' : '<small>' . self::e($help) . '</small>') . '</div>';
    }

    protected function diff(string $before, string $after): string
    {
        $html = '';
        foreach (Text::diff($before, $after) as [$kind, $line]) {
            $html .= match ($kind) {
                'neu' => '<ins><span class="mu-visually-hidden">Neu: </span>' . (self::e($line) ?: '&nbsp;') . '</ins>',
                'weg' => '<del><span class="mu-visually-hidden">Gestrichen: </span>' . (self::e($line) ?: '&nbsp;') . '</del>',
                default => '<span>' . (self::e($line) ?: '&nbsp;') . '</span>',
            };
        }

        return '<div class="mu-diff">' . $html . '</div>';
    }

    /** @param array<string, mixed> $p */
    protected function document(array $p): string
    {
        $image = $this->c->picture($p['image']);

        return '<article class="mu-credential mu-tone-' . self::e($p['tone']) . '"><header>' . $this->emblem($p['emblem']) . '<span>' . self::e($p['issuer']) . '</span>' . $this->badge($p['status'], $p['tone']) . '</header><h2>' . self::e($p['title']) . '</h2>'
            . '<div class="mu-credential-body">' . ($image === '' ? '' : '<img src="' . self::e($image) . '" alt="">') . '<div><p class="mu-credential-holder">' . self::e($p['holder']) . '</p>' . $this->facts(\array_filter($p['facts'], static fn ($v): bool => $v !== null && $v !== '')) . '</div></div></article>';
    }

    /** @param list<list<Block>> $columns */
    protected function columns(array $columns): string
    {
        return '<div class="mu-columns">' . \implode('', \array_map(fn (array $blocks): string => '<div>' . $this->blocks($blocks) . '</div>', $columns)) . '</div>';
    }

    /** @param array<string, string> $params */
    protected function pages(int $page, int $pages, string $route, array $params): string
    {
        if ($pages <= 1) {
            return '';
        }
        $html = '<nav class="mu-pages" aria-label="Seiten">';
        if ($page > 1) {
            $html .= '<a href="' . $this->url($route, ['seite' => $page - 1] + $params) . '" rel="prev">Zurück</a>';
        }
        $html .= '<span>Seite ' . $page . ' von ' . $pages . '</span>';
        if ($page < $pages) {
            $html .= '<a href="' . $this->url($route, ['seite' => $page + 1] + $params) . '" rel="next">Weiter</a>';
        }

        return $html . '</nav>';
    }

    private function image(string $src, string $alt, int $width, int $height): string
    {
        return $src !== '' ? '<img class="mu-image" src="' . self::e($src) . '" alt="' . self::e($alt) . '"' . ($width > 0 && $height > 0 ? ' width="' . $width . '" height="' . $height . '"' : '') . '>' : '';
    }

    /** @param list<Block> $main @param list<Block> $side */
    private function split(array $main, array $side, bool $sideFirst, string $name): string
    {
        $parts = ['<div class="mu-split-main">' . $this->blocks($main) . '</div>', '<div class="mu-split-side">' . $this->blocks($side) . '</div>'];

        return '<div class="mu-split' . ($sideFirst ? ' mu-split-left' : '') . ($main === [] ? ' mu-split-alone' : '') . ($name === '' ? '' : ' mu-split-' . self::e($name)) . '">' . \implode('', \array_slice($parts, $main === [] ? 1 : 0)) . '</div>';
    }

    /**
     * Diagramm als SVG mit einer Tabelle für Vorleseprogramme.
     *
     * @param list<array{x: string, y: float, y2?: float}> $points
     * @param array<string, string> $options
     */
    protected function chart(array $points, array $options): string
    {
        if (\count($points) < 2) {
            return $this->empty('Für ein Diagramm fehlen noch Werte.');
        }
        $w = 640;
        $h = 220;
        $left = 56;
        $bottom = 26;
        $values = \array_merge(\array_column($points, 'y'), \array_filter(\array_column($points, 'y2'), \is_numeric(...)));
        $bars = ($options['type'] ?? 'line') === 'bar';
        [$low, $top, $gap] = self::scale((float)\min($values), (float)\max($values), $bars);
        $y = static fn (float $v): float => \round(8 + ($h - $bottom - 8) * (1 - ($v - $low) / ($top - $low)), 1);
        $step = ($w - $left - 8) / ($bars ? \count($points) : \count($points) - 1);
        $x = static fn (int $i): float => \round($left + $i * $step + ($bars ? $step / 2 : 0), 1);
        $unit = $options['unit'] ?? '';
        $format = static fn (float $v): string => \number_format($v, \abs($v) >= 100 || \floor($v) === $v ? 0 : 2, ',', '.');
        $svg = $labels = '';
        // An der Achse ist wenig Platz. Große Zahlen stehen deshalb in Millionen oder Milliarden da.
        [$divisor, $magnitude] = CaseForm::magnitude(\max(\abs($low), \abs($top)));
        $decimals = \max(0, \strlen(\rtrim(\substr(\strrchr(\number_format($gap / $divisor, 8, '.', ''), '.') ?: '.', 1), '0')));
        for ($i = 0; $i <= (int)\round(($top - $low) / $gap); $i++) {
            $v = \round($low + $gap * $i, 8);
            $svg .= '<line class="mu-chart-grid" x1="' . $left . '" x2="' . $w . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/>';
            $labels .= '<text class="mu-chart-label" x="' . ($left - 8) . '" y="' . ($y($v) + 4) . '" text-anchor="end">' . self::e(($v < 0 ? '−' : '') . \number_format(\abs($v) / $divisor, $decimals, ',', '.')) . '</text>';
        }
        // Tage stehen an der Achse ohne Jahr. In der Tabelle und am Punkt steht das volle Datum.
        $isDaily = \array_filter($points, static fn (array $p): bool => \preg_match('/^\d\d\.\d\d\.\d{4}$/D', $p['x']) !== 1) === [] && \count($points) <= 366;
        $every = (int)\max(1, \ceil(\count($points) / 6));
        foreach ($points as $i => $point) {
            if ($i % $every === 0) {
                $labels .= '<text class="mu-chart-label mu-chart-x' . ($i / $every % 2 === 1 ? ' mu-chart-spare' : '') . '" x="' . $x($i) . '" y="' . ($h - 6) . '" text-anchor="' . ($i === 0 && !$bars && !$isDaily ? 'start' : 'middle') . '">' . self::e($isDaily ? \substr($point['x'], 0, 6) : $point['x']) . '</text>';
            }
        }
        if ($bars) {
            foreach ($points as $i => $point) {
                $width = \min(36, $step * 0.7);
                $a = $y(\max(0.0, $point['y']));
                $b = $y(\min(0.0, $point['y']));
                $svg .= '<rect class="mu-chart-bar" x="' . \round($x($i) - $width / 2, 1) . '" width="' . \round($width, 1) . '" y="' . $a . '" height="' . \max(1, $b - $a) . '" rx="3"><title>' . self::e($point['x'] . ': ' . $format($point['y']) . ' ' . $unit) . '</title></rect>';
            }
        } else {
            foreach (['y2' => 'mu-chart-line2', 'y' => 'mu-chart-line'] as $key => $class) {
                $path = [];
                foreach ($points as $i => $point) {
                    if (isset($point[$key])) {
                        $path[] = $x($i) . ',' . $y((float)$point[$key]);
                    }
                }
                $svg .= \count($path) > 1 ? '<polyline class="' . $class . '" points="' . \implode(' ', $path) . '"/>' : '';
            }
            foreach ($points as $i => $point) {
                $svg .= '<circle class="mu-chart-dot" cx="' . $x($i) . '" cy="' . $y((float)$point['y']) . '" r="' . (\count($points) > 60 ? 2 : 3.5) . '"><title>' . self::e($point['x'] . ': ' . $format((float)$point['y']) . ' ' . $unit) . '</title></circle>';
            }
        }
        $second = isset($options['label2']);
        $rows = '';
        foreach ($points as $point) {
            $rows .= '<tr><th scope="row">' . self::e($point['x']) . '</th><td>' . self::e($format((float)$point['y']) . ' ' . $unit) . '</td>' . ($second ? '<td>' . (isset($point['y2']) ? self::e($format((float)$point['y2']) . ' ' . $unit) : '') . '</td>' : '') . '</tr>';
        }

        return '<figure class="mu-chart"><figcaption>' . self::e($options['title']) . ($unit . $magnitude === '' ? '' : ' <span class="mu-muted">in ' . self::e(\trim("{$magnitude} {$unit}")) . '</span>') . ($second ? '<span class="mu-legend"><span class="mu-legend-1">' . self::e($options['label'] ?? '') . '</span><span class="mu-legend-2">' . self::e($options['label2']) . '</span></span>' : '') . '</figcaption>'
            . '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . self::e($options['title']) . '">' . $svg . $labels . '</svg>'
            . '<details class="mu-details"><summary>Werte als Tabelle</summary><table class="' . $this->tableClass() . '"><thead><tr><th scope="col">Zeitpunkt</th><th scope="col">' . self::e($options['label'] ?? 'Wert') . '</th>' . ($second ? '<th scope="col">' . self::e($options['label2']) . '</th>' : '') . '</tr></thead><tbody>' . $rows . '</tbody></table></details></figure>';
    }

    /**
     * Achse mit runden Werten. Sie beginnt bei null, außer alle Werte liegen weit darüber und dicht beieinander, etwa bei Kursen.
     *
     * @return array{float, float, float} unterster Wert, oberster Wert, Abstand der Linien
     */
    private static function scale(float $min, float $max, bool $fromZero): array
    {
        if ($min > 0 && ($fromZero || $min === $max || $min < $max / 2)) {
            $min = 0.0;
        } elseif ($max < 0 && ($fromZero || $min === $max || $max > $min / 2)) {
            $max = 0.0;
        }
        $span = $max - $min ?: 1.0;
        $unit = 10 ** \floor(\log10($span / 4));
        foreach ([1, 2, 5, 10] as $factor) {
            if ($factor * $unit >= $span / 4 * 0.9999) {
                break;
            }
        }
        $gap = $factor * $unit;
        $low = \floor($min / $gap + 1e-9) * $gap;

        return [$low, \max(\ceil(($min + $span) / $gap - 1e-9) * $gap, $low + $gap), $gap];
    }

    // Formulare

    /**
     * @param list<Field|Block> $fields
     * @param array<string, mixed> $options
     */
    protected function form(string $route, array $fields, string $submit, array $options): string
    {
        $get = ($options['method'] ?? 'post') === 'get';
        $id = (string)($options['id'] ?? '');
        $html = '';
        $multipart = false;
        foreach ($fields as $field) {
            $html .= $field instanceof Field ? $this->field($field, $id) : $this->block($field);
            $multipart = $multipart || self::hasFile($field);
        }
        $hidden = $get ? $this->getHidden($route) : $this->hidden(['_form' => $id, '_step' => $this->c->error !== null ? $this->c->stepId() : \MuLink\Support\Codec::uuid()]);
        $value = isset($options['value']) ? ' name="' . self::e($options['value'][0]) . '" value="' . self::e($options['value'][1]) . '"' : '';
        $buttons = '<button type="submit" class="' . $this->buttonClass($options['style'] ?? 'primary') . '"' . $value . '>' . self::e($submit) . '</button>';
        foreach ($options['secondary'] ?? [] as [$text, $name, $value]) {
            $buttons .= '<button type="submit" class="' . $this->buttonClass('') . '" name="' . self::e($name) . '" value="' . self::e($value) . '" formnovalidate>' . self::e($text) . '</button>';
        }
        if (isset($options['cancel'])) {
            $buttons .= '<a class="' . $this->buttonClass('') . '" href="' . $this->url($options['cancel']) . '">Abbrechen</a>';
        }

        // Mit der Eingabetaste drückt der Browser den ersten Knopf. Das darf keiner aus einer Zeile sein.
        $html = (\str_contains($html, ' mu-row-submit"') ? '<button type="submit" class="mu-visually-hidden" tabindex="-1" aria-hidden="true"></button>' : '') . $html;

        return '<form class="' . $this->formClass(($options['compact'] ?? false) === true) . (($options['wide'] ?? false) === true ? ' mu-form-wide' : '') . '"' . ($get ? $this->getMethod() : ' method="post"') . ' action="' . $this->url($route, $get ? [] : ($options['params'] ?? [])) . '"' . ($multipart ? ' enctype="multipart/form-data"' : '') . $this->confirm($options['confirm'] ?? null) . ($id === '' ? '' : ' id="form-' . self::e($id) . '"') . '>'
            . $hidden . $html . $this->submitRow($buttons) . '</form>';
    }

    /** Angabe der Methode bei Filtern und Suchen. */
    protected function getMethod(): string
    {
        return ' method="get"';
    }

    /** GET-Formulare verlieren die Parameter ihrer Adresse, deshalb wandern sie in versteckte Felder. */
    protected function getHidden(string $route): string
    {
        \parse_str((string)\parse_url($this->c->url($route), \PHP_URL_QUERY), $query);
        $html = '';
        foreach ($query as $name => $value) {
            $html .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e(\is_string($value) ? $value : '') . '">';
        }

        return $html;
    }

    private static function hasFile(Field|Block $item): bool
    {
        if ($item instanceof Field) {
            return $item->type === 'file';
        }
        foreach ($item->props['fields'] ?? [] as $field) {
            if (self::hasFile($field)) {
                return true;
            }
        }

        return false;
    }

    protected function formClass(bool $compact): string
    {
        return 'mu-form' . ($compact ? ' mu-form-compact' : '');
    }

    protected function submitRow(string $buttons): string
    {
        return '<div class="mu-form-buttons">' . $buttons . '</div>';
    }

    /** @param list<Field> $fields */
    protected function fieldset(string $title, array $fields, string $intro, bool $collapsed, bool $optional = false): string
    {
        $html = \implode('', \array_map(fn (Field|Block $f): string => $f instanceof Field ? $this->field($f) : $this->block($f), $fields));
        if ($collapsed) {
            return $this->details($title, ($intro === '' ? '' : '<p class="mu-intro">' . self::e($intro) . '</p>') . $html, false);
        }

        return '<fieldset class="mu-fieldset' . ($optional ? ' mu-choice' : '') . '"><legend>' . self::e($title) . '</legend>' . ($intro === '' ? '' : '<p class="mu-intro">' . self::e($intro) . '</p>') . $html . '</fieldset>';
    }

    public function field(Field $f, string $form = ''): string
    {
        $p = $f->props;
        if ($f->type === 'hidden') {
            return '<input type="hidden" name="' . self::e($f->name) . '" value="' . self::e((string)$p['value']) . '">';
        }
        $id = $this->id('feld');
        $error = $this->c->error !== null && $this->c->error->field === $f->name && ($form === '' || $this->c->form() === $form) && !$this->reported ? $this->c->error->getMessage() : null;
        $this->reported = $this->reported || $error !== null;
        $describedBy = \implode(' ', \array_filter([($p['help'] ?? '') === '' ? null : $id . '-hilfe', $error === null ? null : $id . '-fehler']));
        $required = ($p['required'] ?? false) === true;
        $common = ' id="' . $id . '" name="' . self::e($f->name) . '"' . ($required ? ' required' : '') . ($describedBy === '' ? '' : ' aria-describedby="' . $describedBy . '"') . ($error === null ? '' : ' aria-invalid="true"');
        foreach (['placeholder', 'autocomplete', 'min', 'step', 'inputmode', 'pattern', 'accept'] as $name) {
            if (isset($p[$name])) {
                $common .= ' ' . $name . '="' . self::e((string)$p[$name]) . '"';
            }
        }
        $value = $p['value'];
        $text = \is_scalar($value) ? (string)$value : '';
        $length = isset($p['max']) && !\in_array($f->type, ['number', 'date', 'datetime'], true) ? ' maxlength="' . (int)$p['max'] . '"' : (isset($p['max']) ? ' max="' . self::e((string)$p['max']) . '"' : '');
        $group = null;
        $control = match ($f->type) {
            'textarea' => '<textarea' . (($p['code'] ?? false) === true ? ' class="mu-code-input" spellcheck="false" autocapitalize="none"' : '') . $common . $length . ' rows="' . (int)($p['rows'] ?? 6) . '">' . "\n" . self::e($text) . '</textarea>',
            'number' => '<input type="number"' . $common . $length . (isset($p['step']) ? '' : ' step="1"') . ' value="' . self::e($text) . '">',
            'date' => '<input type="date"' . $common . $length . ' value="' . self::e($text) . '">',
            'datetime' => '<input type="datetime-local"' . $common . ' value="' . self::e($text) . '">',
            'password' => '<input type="password"' . $common . $length . '>',
            'file' => '<input type="file"' . \str_replace('name="' . self::e($f->name) . '"', 'name="' . self::e($f->name) . (($p['multiple'] ?? false) ? '[]' : '') . '"', $common) . (($p['multiple'] ?? false) ? ' multiple' : '') . '>',
            'select' => '<select' . $common . '>' . $this->options($p['options'], $text) . '</select>',
            'entity' => $this->entityInput($f, $common, $value),
            'static' => '<div class="mu-static" id="' . $id . '">' . ($value instanceof Inline ? $this->inline($value) : self::e($text)) . '</div>',
            'money' => $this->moneyInput($f, $id, $describedBy, $error !== null),
            'rows' => $this->rowsInput($f, $id),
            'radio', 'checks' => $group = $this->choices($f, $id),
            'checkbox' => '',
            default => '<input type="' . (\in_array($f->type, ['email', 'url', 'search', 'color', 'tel'], true) ? $f->type : 'text') . '"' . $common . $length . ' value="' . self::e($text) . '">',
        };
        $help = (($p['help'] ?? '') === '' ? '' : '<small class="mu-help" id="' . $id . '-hilfe">' . self::e($p['help']) . '</small>') . ($error === null ? '' : '<small class="mu-error" id="' . $id . '-fehler">' . self::e($error) . '</small>');
        if ($f->type === 'checkbox') {
            return $this->fieldRow('', '<label class="mu-check"><input type="checkbox" value="1"' . $common . ($value ? ' checked' : '') . '> <span>' . self::e($f->label) . '</span></label>' . $help, $error !== null, null, false);
        }

        // Eine Auswahl, die immer einen Wert hat, kann niemand leer lassen. `settled`: Auch der leere Wert ist eine Wahl, ein leeres Textfeld bekommt den Vorschlag.
        $settled = $f->type === 'static' || ($p['settled'] ?? false) || \in_array($f->type, ['select', 'radio'], true) && ($text !== '' && !\array_key_exists('', $p['options']));

        return $this->fieldRow($f->label, $control . $help, $error !== null, $group === null && $f->type !== 'rows' ? ($f->type === 'money' ? $id . '-betrag' : $id) : null, $required || $settled);
    }

    /** Eine Zeile aus Beschriftung und Eingabe. Ohne `$for` entsteht eine Gruppe. */
    protected function fieldRow(string $label, string $control, bool $hasError, ?string $for, bool $required): string
    {
        $mark = $required || $label === '' ? '' : ' <span class="mu-optional">optional</span>';
        $class = 'mu-field' . ($hasError ? ' mu-has-error' : '');
        if ($label === '') {
            return "<div class=\"{$class}\">{$control}</div>";
        }

        return $for !== null
            ? "<div class=\"{$class}\"><label for=\"{$for}\">" . self::e($label) . $mark . "</label>{$control}</div>"
            : "<fieldset class=\"{$class} mu-field-group\"><legend>" . self::e($label) . $mark . "</legend>{$control}</fieldset>";
    }

    /** @param array<string, string|array<string, string>> $options */
    protected function options(array $options, string $value): string
    {
        $html = '';
        foreach ($options as $key => $label) {
            $html .= \is_array($label)
                ? '<optgroup label="' . self::e((string)$key) . '">' . $this->options($label, $value) . '</optgroup>'
                : '<option value="' . self::e((string)$key) . '"' . ((string)$key === $value ? ' selected' : '') . '>' . self::e($label) . '</option>';
        }

        return $html;
    }

    private function choices(Field $f, string $id): string
    {
        $html = '<div class="mu-choices">';
        $values = \array_map(\strval(...), (array)$f->props['value']);
        $i = 0;
        foreach ($f->props['options'] as $key => $label) {
            $i++;
            [$title, $note, $image] = (\is_array($label) ? $label : [$label]) + ['', '', ''];
            $html .= '<label class="mu-check"><input type="' . ($f->type === 'radio' ? 'radio' : 'checkbox') . '" id="' . $id . '-' . $i . '" name="' . self::e($f->name) . ($f->type === 'radio' ? '' : '[]') . '" value="' . self::e((string)$key) . '"' . (\in_array((string)$key, $values, true) ? ' checked' : '') . ($f->type === 'radio' && ($f->props['required'] ?? false) ? ' required' : '') . '> ' . (self::isImage($image) ? '<img class="mu-choice-image" src="' . self::e($image) . '" alt="">' : '') . '<span>' . self::e($title) . ($note === '' ? '' : '<small>' . self::e($note) . '</small>') . '</span></label>';
        }

        return $html . '</div>';
    }

    private function entityInput(Field $f, string $common, mixed $value): string
    {
        $text = $value instanceof Entity ? $value->address : (\is_string($value) ? $value : '');
        $list = $this->id('liste');
        $kinds = $f->props['kinds'] ?? null;
        $options = '';
        foreach ($this->c->node->entities()->search($this->c->state, '', $kinds, null, 300) as $entity) {
            $options .= '<option value="' . self::e($entity->address) . '">' . self::e($entity->name) . '</option>';
        }

        return '<input type="text" inputmode="email" autocapitalize="none" spellcheck="false" list="' . $list . '"' . (isset($f->props['placeholder']) ? '' : ' placeholder="name@staat.example"') . $common . ' value="' . self::e($text) . '"' . (($f->props['multiple'] ?? false) ? ' data-mu-multiple' : '') . '><datalist id="' . $list . '">' . $options . '</datalist>';
    }

    private function moneyInput(Field $f, string $id, string $describedBy, bool $invalid): string
    {
        $value = \is_array($f->props['value']) ? $f->props['value'] : [];
        $currencies = $f->props['currencies'] ?? ($this->currencies ??= $this->c->node->ui()->currencies($this->c->state));
        $selected = isset($value['currency'], $value['issuer']) ? $value['currency'] . '@' . $value['issuer'] : '';
        $html = '<div class="mu-money"><input type="text" inputmode="decimal" id="' . $id . '-betrag" name="' . self::e($f->name) . '[amount]" value="' . self::e(\str_replace('.', ',', (string)($value['amount'] ?? ''))) . '" placeholder="0,00"' . (($f->props['required'] ?? false) ? ' required' : '') . ($describedBy === '' ? '' : ' aria-describedby="' . $describedBy . '"') . ($invalid ? ' aria-invalid="true"' : '') . '>';
        if ($currencies === [] && ($selected === '' || $value['issuer'] === $this->c->state->id)) {
            return $html . '<input type="text" name="' . self::e($f->name) . '[currency]" value="' . self::e((string)($value['currency'] ?? '')) . '" placeholder="TAL" maxlength="8" aria-label="Währung" autocapitalize="characters"></div>';
        }
        if ($selected !== '' && !isset($currencies[$selected])) {
            $currencies[$selected] = $value['currency'] . ' (' . $this->c->stateName($value['issuer']) . ')';
        }

        return $html . '<select name="' . self::e($f->name) . '[unit]" aria-label="Währung">' . $this->options($currencies, $selected) . '</select></div>';
    }

    private function rowsInput(Field $f, string $id): string
    {
        $rows = \is_array($f->props['value']) ? \array_values($f->props['value']) : [];
        $empty = (int)($f->props['empty'] ?? 3);
        $count = \max(\count($rows) + ($rows === [] ? $empty : 1), 1);
        $columns = $f->props['fields'];
        $html = '<div class="mu-table-wrap"><table class="' . $this->tableClass() . ' mu-rows" id="' . $id . '" data-mu-rows="' . self::e($f->name) . '"><thead><tr>';
        foreach ($columns as $column) {
            $html .= '<th scope="col">' . self::e($column->label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        for ($i = 0; $i < $count; $i++) {
            $html .= '<tr>';
            foreach ($columns as $column) {
                $value = $rows[$i][$column->name] ?? ($column->props['value'] ?? '');
                $name = self::e("{$f->name}[{$i}][{$column->name}]");
                $label = self::e($column->label . ', Zeile ' . ($i + 1));
                if ($column->type === 'money') {
                    $money = Field::make('money', "{$f->name}[{$i}][{$column->name}]", $column->label, \is_array($value) ? $value : null, $column->props['money'] ?? []);
                    $cell = $this->moneyInput($money, $this->id('feld'), '', false);
                } elseif ($column->type === 'select') {
                    $cell = '<select name="' . $name . '" aria-label="' . $label . '">' . $this->options($column->props['options'], (string)$value) . '</select>';
                } else {
                    $cell = '<input type="' . ($column->type === 'number' ? 'text" inputmode="decimal' : ($column->type === 'date' ? 'date' : 'text')) . '" name="' . $name . '" value="' . self::e(\is_scalar($value) ? (string)$value : '') . '" aria-label="' . $label . '"' . (isset($column->props['placeholder']) ? ' placeholder="' . self::e($column->props['placeholder']) . '"' : '') . '>';
                }
                $html .= '<td data-label="' . self::e($column->label) . '">' . $cell . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div><button type="button" class="' . $this->buttonClass('', true) . '" data-mu-add-row="' . $id . '" hidden>Zeile hinzufügen</button>';
    }
}
