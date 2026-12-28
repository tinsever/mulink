<?php

declare(strict_types=1);

namespace MuLink\Site;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\UserError;

/**
 * Ordnet das fertige Menü nach den Wünschen des Betreibers. Ob es einen Punkt gibt und wohin er führt, entscheiden vorher Kern,
 * Module und Bereiche. Hier geht es nur um Reihenfolge, Platz, Namen und Sichtbarkeit und um eigene Verweise.
 *
 * Gespeichert steht je Punkt nur, was von der Vorgabe abweicht. Die Technik bleibt außen vor, damit sich niemand aussperrt.
 *
 * @phpstan-type Link array{id: string, title: string, route: string, group: string, public: bool}
 */
final class Menu
{
    /** Diese Gruppe lässt sich nicht verändern. */
    public const FIXED = 'admin';

    /** Diese Punkte lassen sich umbenennen und verschieben, aber nicht ausblenden. */
    private const ALWAYS = ['start'];

    private const MAX_LINKS = 30;

    /** @var list<string> */
    private array $elsewhere = [];

    public function __construct(private readonly Node $node, private readonly Pages $pages)
    {
    }

    /** Diese Punkte zeigt die Umgebung nicht im Menü, sondern an anderer Stelle. In den Einstellungen fehlen sie deshalb. */
    public function elsewhere(string ...$keys): void
    {
        $this->elsewhere = \array_values($keys);
    }

    /**
     * Eigene Seiten und Verweise als Menüpunkte.
     *
     * @param bool $all auch, was nur Angemeldete sehen
     * @return list<array<string, mixed>>
     */
    public function own(string $stateId, bool $all): array
    {
        $items = [];
        foreach ($this->pages->list($stateId) as $page) {
            if ($page['menu'] !== '' && ($page['public'] || $all)) {
                $items[] = ['key' => 'seite-' . $page['slug'], 'title' => $page['title'], 'route' => Pages::ROUTE . $page['slug'], 'group' => $page['menu'], 'icon' => 'file-lines', 'sort' => 60, 'public' => $page['public']];
            }
        }
        foreach ($this->links($stateId) as $link) {
            if ($link['public'] || $all) {
                $items[] = ['key' => 'link-' . $link['id'], 'title' => $link['title'], 'route' => $link['route'], 'group' => $link['group'], 'icon' => \str_starts_with($link['route'], 'http') ? 'arrow-up-right-from-square' : 'link', 'sort' => 70, 'public' => $link['public']];
            }
        }

        return $items;
    }

    /**
     * Wendet Platz, Namen und Reihenfolge an.
     *
     * @param list<array{title: string, key: string, sort: int, items: list<array<string, mixed>>}> $menu
     * @param array<string, array{title: string, sort: int}> $groups alle bekannten Gruppen
     * @param bool $all auch ausgeblendete Punkte, dann mit `hidden`
     * @return list<array{title: string, key: string, sort: int, items: list<array<string, mixed>>}>
     */
    public function arrange(string $stateId, array $menu, array $groups, bool $all = false): array
    {
        $stored = $this->stored($stateId);
        if (!$all && $stored['groups'] === [] && $stored['items'] === [] && $stored['order'] === []) {
            return $menu;
        }
        $placed = [];
        foreach ($menu as $group) {
            if ($group['key'] === self::FIXED) {
                $placed[self::FIXED] = $group['items'];
                continue;
            }
            foreach ($group['items'] as $item) {
                $own = self::change($stored, $item);
                if ($all && \in_array($item['key'], $this->elsewhere, true)) {
                    continue;
                }
                $hidden = ($own['hidden'] ?? false) && !\in_array($item['key'], self::ALWAYS, true);
                if ($hidden && !$all) {
                    continue;
                }
                $item['hidden'] = $hidden;
                $item['title'] = self::rename($stored, $item);
                $item['sub'] = \array_values(\array_filter(\array_map(static fn (array $sub): array => ['title' => self::rename($stored, $sub), 'hidden' => (bool)($stored['items'][$sub['key']]['hidden'] ?? false)] + $sub, $item['sub'] ?? []), static fn (array $sub): bool => $all || !$sub['hidden']));
                $target = isset($groups[$own['group'] ?? '']) && $own['group'] !== self::FIXED ? $own['group'] : $group['key'];
                $placed[$target][] = $item;
            }
        }
        $order = \array_flip($stored['order']);
        $result = [];
        foreach ($placed as $key => $items) {
            $rank = static fn (array $item): int => $order[$item['key']] ?? $order[$item['place'] ?? ''] ?? \PHP_INT_MAX;
            // Punkte ohne eigenen Platz, etwa von einem neuen Modul, folgen in ihrer eigenen Reihenfolge am Ende.
            \usort($items, static fn (array $a, array $b): int => [$rank($a), $a['sort'] ?? 50] <=> [$rank($b), $b['sort'] ?? 50]);
            $own = $key === self::FIXED ? [] : $stored['groups'][$key] ?? [];
            $result[] = ['key' => (string)$key, 'title' => ($own['title'] ?? '') === '' ? $groups[$key]['title'] ?? (string)$key : $own['title'], 'sort' => $own['sort'] ?? $groups[$key]['sort'] ?? 50, 'items' => $items];
        }
        \usort($result, static fn (array $a, array $b): int => [$a['key'] === self::FIXED, $a['sort']] <=> [$b['key'] === self::FIXED, $b['sort']]);

        return $result;
    }

    /** Name eines Punkts, wie ihn der Betreiber festgelegt hat. @param array<string, mixed> $item */
    public function title(string $stateId, array $item): string
    {
        return $item['group'] === self::FIXED ? $item['title'] : self::rename($this->stored($stateId), $item);
    }

    /** @param array<string, mixed> $item */
    public function isHidden(string $stateId, array $item): bool
    {
        return $item['group'] !== self::FIXED && (bool)($this->stored($stateId)['items'][$item['key']]['hidden'] ?? false);
    }

    /** Darf der Betreiber diesen Punkt hier umbenennen? Portale, eigene Seiten und Verweise haben ihren Namen an anderer Stelle. */
    public static function hasOwnTitle(string $key): bool
    {
        return \preg_match('/^(portal|seite|link)-/', $key) === 1;
    }

    public static function isAlways(string $key): bool
    {
        return \in_array($key, self::ALWAYS, true);
    }

    /**
     * Speichert die Ordnung aller Punkte.
     *
     * @param array<string, string> $groups Gruppe → Name, in der neuen Reihenfolge
     * @param array<string, array{title: string, hidden: bool, group: string, default: string, home: string, place?: string}> $items Punkte in der neuen Reihenfolge, `default` ist der Name von Haus aus, `home` die Gruppe, `place` der Punkt, den ein Portal ersetzt
     * @param array<string, array{title: string, sort: int}> $known
     */
    public function save(State $state, array $groups, array $items, array $known): void
    {
        $stored = $this->stored($state->id);
        $kept = $stored['items'];
        $order = [];
        foreach ($items as $key => $item) {
            $title = \trim($item['title']);
            if (\mb_strlen($title) > 60) {
                throw new UserError('Namen im Menü dürfen höchstens 60 Zeichen haben.', 'title');
            }
            unset($kept[$key]);
            $change = \array_filter([
                'title' => $title === $item['default'] || self::hasOwnTitle($key) ? '' : $title,
                'hidden' => $item['hidden'] && !self::isAlways($key),
                'group' => $item['group'] !== $item['home'] && isset($known[$item['group']]) && $item['group'] !== self::FIXED ? $item['group'] : '',
            ]);
            $place = $item['place'] ?? '';
            if ($place !== '') {
                // Hier zählt auch „nicht geändert“. Sonst gälte weiter, was für den ersetzten Punkt gespeichert ist.
                $change = ['hidden' => $item['hidden'], 'group' => $change['group'] ?? $item['home']];
            }
            if ($change !== []) {
                $kept[$key] = $change;
            }
            // Der ersetzte Punkt bleibt daneben stehen und kommt an diese Stelle zurück, wenn das Portal wegfällt.
            \array_push($order, $key, ...($place === '' ? [] : [$place]));
        }
        $sorted = [];
        $position = 0;
        foreach ($groups as $key => $title) {
            $title = \trim($title);
            if (\mb_strlen($title) > 60) {
                throw new UserError('Namen im Menü dürfen höchstens 60 Zeichen haben.', 'title');
            }
            $sorted[$key] = ['title' => $title === ($known[$key]['title'] ?? '') ? '' : $title, 'sort' => $position++];
        }
        $this->store($state, ['groups' => $sorted + $stored['groups'], 'items' => $kept, 'order' => [...$order, ...\array_values(\array_diff($stored['order'], $order))], 'links' => $stored['links']]);
    }

    public function reset(State $state): void
    {
        $this->store($state, ['groups' => [], 'items' => [], 'order' => [], 'links' => $this->stored($state->id)['links']]);
    }

    /** @return list<Link> */
    public function links(string $stateId): array
    {
        return $this->stored($stateId)['links'];
    }

    /** @return string Kennung des Verweises */
    public function saveLink(State $state, ?string $id, string $title, string $route, string $group, bool $public): string
    {
        $title = \trim($title);
        if ($title === '' || \mb_strlen($title) > 60) {
            throw new UserError('Bitte gib dem Verweis einen Namen mit höchstens 60 Zeichen.', 'title');
        }
        $link = ['id' => $id ?? \bin2hex(\random_bytes(5)), 'title' => $title, 'route' => Target::clean($route, 'route'), 'group' => $group === self::FIXED || $group === '' ? 'start' : $group, 'public' => $public];
        $stored = $this->stored($state->id);
        $links = \array_column($stored['links'], null, 'id');
        if (!isset($links[$link['id']]) && \count($links) >= self::MAX_LINKS) {
            throw new UserError('Mehr als ' . self::MAX_LINKS . ' eigene Verweise sind nicht möglich.');
        }
        $links[$link['id']] = $link;
        // Der Verweis bringt seine Gruppe selbst mit. Eine frühere Verschiebung würde sie überstimmen.
        unset($stored['items']['link-' . $link['id']]['group']);
        $this->store($state, ['links' => \array_values($links)] + $stored);

        return $link['id'];
    }

    public function deleteLink(State $state, string $id): void
    {
        $stored = $this->stored($state->id);
        unset($stored['items']['link-' . $id]);
        $this->store($state, ['links' => \array_values(\array_filter($stored['links'], static fn (array $l): bool => $l['id'] !== $id)), 'order' => \array_values(\array_diff($stored['order'], ['link-' . $id]))] + $stored);
    }

    /** Was für einen Punkt gespeichert ist. Ein Portal übernimmt den Platz des Punkts, den es ersetzt (`place`). @param array<string, mixed> $stored @param array<string, mixed> $item @return array<string, mixed> */
    private static function change(array $stored, array $item): array
    {
        return ($stored['items'][$item['key']] ?? []) + ($stored['items'][$item['place'] ?? ''] ?? []);
    }

    /** @param array<string, mixed> $stored @param array<string, mixed> $item */
    private static function rename(array $stored, array $item): string
    {
        $title = self::hasOwnTitle($item['key']) ? '' : (string)($stored['items'][$item['key']]['title'] ?? '');

        return $title === '' ? $item['title'] : $title;
    }

    /** @return array{groups: array<string, array{title: string, sort: int}>, items: array<string, array<string, mixed>>, order: list<string>, links: list<Link>} */
    private function stored(string $stateId): array
    {
        /** @var array{groups: array<string, array{title: string, sort: int}>, items: array<string, array<string, mixed>>, order: list<string>, links: list<Link>} $stored */
        $stored = (array)$this->node->settings->get($stateId, 'menu', []) + ['groups' => [], 'items' => [], 'order' => [], 'links' => []];

        return $stored;
    }

    /** @param array<string, mixed> $menu */
    private function store(State $state, array $menu): void
    {
        $this->node->settings->set($state->id, 'menu', $menu);
    }
}
