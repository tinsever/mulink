<?php

declare(strict_types=1);

namespace MuLink\Ui;

/**
 * Nimmt Verweise auf Seiten heraus, die es in diesem Staat gerade nicht gibt: Ein Bereich oder Modul ist abgeschaltet, oder ein
 * eigenes Portal führt ihn. So muss nicht jede Seite wissen, was sonst noch eingeschaltet ist. Texte bleiben stehen, Knöpfe und
 * Formulare entfallen, leere Abschnitte auch.
 */
final class Pruner
{
    public function __construct(private readonly Ui $ui, private readonly Context $c)
    {
    }

    public function page(Page $page): void
    {
        $page->actions = $this->buttons($page->actions);
        $page->breadcrumbs = \array_filter($page->breadcrumbs, fn (int|string $route): bool => $this->reaches((string)$route), \ARRAY_FILTER_USE_KEY);
        $page->blocks = $this->blocks($page->blocks);
    }

    private function reaches(string $route): bool
    {
        return $this->ui->reaches($this->c->state, $route);
    }

    /** @param list<mixed> $blocks @return list<mixed> */
    private function blocks(array $blocks): array
    {
        return \array_values(\array_filter(\array_map(fn (mixed $b): mixed => $b instanceof Block ? $this->block($b) : $b, $blocks), static fn (mixed $b): bool => $b !== null));
    }

    private function block(Block $block): ?Block
    {
        $p = $block->props;
        switch ($block->kind) {
            case 'section':
            case 'details':
                $p['blocks'] = $this->blocks($p['blocks']);
                if (isset($p['actions'])) {
                    $p['actions'] = $this->buttons($p['actions']);
                }

                return $p['blocks'] === [] && $block->props['blocks'] !== [] ? null : $block->with($p);
            case 'form':
                if (!$this->reaches($p['route'])) {
                    return null;
                }
                $p['fields'] = $this->blocks($p['fields']);

                return $block->with($p);
            case 'fieldset':
                return $block->with(['fields' => $this->blocks($p['fields'])]);
            case 'notice':
                return $p['action'] === null || $this->reaches($p['action']->route) ? $block : $block->with(['action' => null]);
            case 'buttons':
                $p['buttons'] = $this->buttons($p['buttons']);

                return $p['buttons'] === [] && $block->props['buttons'] !== [] ? null : $block->with($p);
            case 'tiles':
            case 'tabs':
                $list = \array_values(\array_filter($p[$block->kind], fn (array $t): bool => !isset($t['route']) || $this->reaches($t['route'])));

                return $list === [] && $p[$block->kind] !== [] ? null : $block->with([$block->kind => $list]);
            case 'items':
                return $block->with(['items' => \array_map($this->item(...), $p['items'])]);
            case 'table':
                return $block->with(['rows' => \array_map($this->row(...), $p['rows'])]);
            case 'facts':
            case 'document':
                return $block->with(['facts' => \array_filter(\array_map($this->value(...), $p['facts']), static fn (mixed $v): bool => $v !== null && $v !== '')]);
            case 'timeline':
                return $block->with(['entries' => \array_map(fn (array $e): array => ['title' => $this->value($e['title']), 'meta' => \array_map($this->value(...), $e['meta'])] + (isset($e['blocks']) ? ['blocks' => $this->blocks($e['blocks'])] : []) + $e, $p['entries'])]);
            case 'split':
                $p['main'] = $this->blocks($p['main']);
                $p['side'] = $this->blocks($p['side']);

                return $p['main'] === [] && $p['side'] === [] ? null : $block->with($p);
            case 'columns':
                return $block->with(['columns' => \array_values(\array_filter(\array_map($this->blocks(...), $p['columns']), static fn (array $c): bool => $c !== []))]);
            default:
                return $block;
        }
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function item(array $item): array
    {
        if (isset($item['route']) && !$this->reaches($item['route'])) {
            unset($item['route']);
        }
        foreach (['meta', 'actions'] as $key) {
            if (isset($item[$key])) {
                $item[$key] = \array_values(\array_filter(\array_map($this->value(...), $item[$key]), static fn (mixed $v): bool => $v !== '' && $v !== null));
            }
        }

        return ['title' => $this->value($item['title'])] + $item;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function row(array $row): array
    {
        if (isset($row['_route']) && !$this->reaches((string)$row['_route'])) {
            unset($row['_route']);
        }

        return \array_map($this->value(...), $row);
    }

    /** @param list<Button> $buttons @return list<Button> */
    private function buttons(array $buttons): array
    {
        return \array_values(\array_filter($buttons, fn (Button $b): bool => $this->reaches($b->route)));
    }

    private function value(mixed $value): mixed
    {
        if ($value instanceof Block) {
            return $this->block($value);
        }
        if (!$value instanceof Inline) {
            return $value;
        }

        return match ($value->kind) {
            'link' => $this->reaches($value->props['route']) ? $value : $value->props['text'],
            'button', 'post' => $this->reaches($value->props['route']) ? $value : '',
            'stack' => Inline::stack($this->value($value->props['main']), $this->value($value->props['sub'])),
            'row' => Inline::row(...\array_filter(\array_map($this->value(...), $value->props['parts']), static fn (mixed $v): bool => $v !== '')),
            default => $value,
        };
    }
}
