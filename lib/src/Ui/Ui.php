<?php

declare(strict_types=1);

namespace MuLink\Ui;

use MuLink\Cases\Definition;
use MuLink\Federation\State;
use MuLink\Http\Outbound;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Modules\Areas;
use MuLink\Modules\Extent;
use MuLink\Node;
use MuLink\Site\Menu;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Findet zu einer Adresse den Bildschirm und fängt verständliche Fehler ab.
 */
final class Ui
{
    /** @var array<string, callable> */
    private array $presented = [];

    /** @var list<array{pattern: string, regex: string, handler: callable, options: array<string, mixed>}> */
    private array $routes = [];

    /** @var array<string, array{title: string, sort: int, simoff?: bool}> */
    private array $groups = [];

    /** @var list<array<string, mixed>> */
    private array $nav = [];

    /** Zahl der Abschnitte ohne eigenen Schlüssel */
    private int $widgets = 0;

    /** @var array<string, array{check: callable, sort: int, module: string}> */
    private array $steps = [];

    /** @var array<string, list<callable>> */
    private array $extensions = [];

    /** @var array<string, bool> Zwischenspeicher, siehe reaches() */
    private array $reached = [];

    /** @var callable|null */
    private $currencies = null;

    /** @var callable|null */
    private $background = null;

    public function __construct(private readonly Node $node)
    {
        foreach (['start' => ['', 0], 'personal' => ['Meine Figuren', 10], 'state' => ['Staat', 20], 'world' => ['International', 30], 'economy' => ['Wirtschaft', 40], 'admin' => ['Technik', 90]] as $key => [$title, $sort]) {
            $this->groups[$key] = ['title' => $title, 'sort' => $sort];
        }
        Screens\Registry::register($this);
    }

    public function node(): Node
    {
        return $this->node;
    }

    /**
     * Meldet eine Seite an.
     *
     * @param string $pattern etwa `vorgaenge/{id}`
     * @param callable(Context): (Page|Response) $handler
     * @param array{public?: bool, operator?: bool, gameMaster?: bool, figure?: bool, module?: string, area?: string, abroad?: bool, when?: callable, nav?: string} $options
     *        public: auch ohne Anmeldung, figure: braucht eine Figur, nav: Schlüssel des aktiven Menüpunkts, area: Bereich, siehe `Areas`,
     *        abroad: Die Seite bleibt, auch wenn ein eigenes Portal den Bereich führt, etwa weil sie Angaben anderer Staaten zeigt,
     *        when: `fn(State, array $params): bool`, ob es die Seite mit diesen Platzhaltern gibt. Sonst entfallen Verweise darauf.
     */
    public function route(string $pattern, callable $handler, array $options = []): void
    {
        $regex = '#^' . \preg_replace('/\\\\\{([a-z]+)\\\\\}/', '(?P<$1>[^/]+)', \preg_quote($pattern, '#')) . '$#';
        $this->routes[] = \compact('pattern', 'regex', 'handler', 'options');
        $this->reached = [];
    }

    /** Gibt es die Seite in diesem Staat, oder gehört sie zu etwas Abgeschaltetem? Wer sie öffnen darf, ist damit nicht gesagt. */
    public function reaches(State $state, string $route): bool
    {
        if (\preg_match('#^[a-z]+:#', $route) === 1) {
            return true;
        }
        $path = \trim((string)\strtok($route . '?', '?#'), '/');
        // Kennungen führen alle zur selben Seite. Nur Vorgangsarten machen einen Unterschied, und die enthalten einen Punkt.
        $key = $state->id . ' ' . \preg_replace('/[0-9a-f]{8}-[0-9a-f-]{27}|(?<=\/)\d+(?=\/|$)/', '0', $path);

        return $this->reached[$key] ??= $this->hasRoute($state, $path);
    }

    private function hasRoute(State $state, string $path): bool
    {
        foreach ($this->routes as $route) {
            $o = $route['options'];
            if (\preg_match($route['regex'], $path, $m) !== 1 || (isset($o['module']) && !$this->node->modules()->isActive($state, $o['module']))) {
                continue;
            }

            $mode = isset($o['area']) ? $this->node->areas()->mode($state, $o['area']) : Areas::BUILTIN;

            return ($mode === Areas::BUILTIN || ($mode === Areas::PORTAL && ($o['abroad'] ?? false))) && (!isset($o['when']) || $o['when']($state, $m));
        }

        return false;
    }

    /** Verwirft das Wissen über erreichbare Seiten, wenn sich Bereiche oder Module ändern. */
    public function forget(): void
    {
        $this->reached = [];
    }

    /**
     * Meldet einen Menüpunkt an.
     *
     * @param array{icon?: string, sort?: int, visible?: callable, count?: callable, module?: string, area?: string, public?: bool, under?: string, in?: list<string>, small?: string, smallUnder?: string} $options
     *        small: Titel im kleinen Umfang, wo keine Gruppe ihn erklärt, smallUnder: sein Platz dort,
     *        in: Umfänge, in denen es den Punkt gibt, siehe `Modules\Extent`. Ohne Angabe nur im ganzen Staat,
     *        under: Schlüssel eines anderen Punkts. Der Unterpunkt steht dann nicht im Menü, sondern als Knopf auf dessen Seite.
     */
    public function nav(string $group, string $key, string $title, string $route, array $options = []): void
    {
        $this->nav[] = \compact('group', 'key', 'title', 'route') + $options + ['sort' => 50];
    }

    public function group(string $key, string $title, int $sort): void
    {
        $this->groups[$key] = \compact('title', 'sort');
    }

    /**
     * Abschnitt der Startseite: `fn(Context): ?Block`. Mit Schlüssel und Titel kann der Betreiber ihn ordnen und ausschalten.
     *
     * @param array{for?: list<string>, sort?: int, on?: bool, module?: string, area?: string, hint?: string} $options siehe `Site\Home::section()`
     */
    public function dashboard(callable $widget, string $key = '', string $title = '', array $options = []): void
    {
        $this->node->site()->home->section($key === '' ? 'zusatz-' . ++$this->widgets : $key, $title === '' ? 'Zusatz' : $title, static fn (Context $c): array => \array_values(\array_filter([$widget($c)])), $options + ['sort' => 40]);
    }

    /**
     * Meldet einen ersten Schritt für neue Figuren an: `fn(Context, Entity $figure): ?array{title, text, route, button, done}`.
     * Ohne Ergebnis fehlt der Schritt, etwa weil in diesem Staat gerade niemand zuständig ist.
     *
     * @param array{sort?: int, module?: string} $options
     */
    public function step(string $id, callable $check, array $options = []): void
    {
        $this->steps[$id] = ['check' => $check, 'sort' => $options['sort'] ?? 50, 'module' => $options['module'] ?? ''];
    }

    /** Erste Schritte, die diese Figur in diesem Staat wirklich gehen kann. @return list<array{id: string, title: string, text: string, route: string, button: string, done: bool}> */
    public function steps(Context $c, Entity $figure): array
    {
        $found = [];
        $steps = $this->steps;
        \uasort($steps, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        foreach ($steps as $id => $step) {
            if ($step['module'] !== '' && !$this->node->modules()->isActive($c->state, $step['module'])) {
                continue;
            }
            try {
                $result = $step['check']($c, $figure);
            } catch (\Throwable $e) {
                // Ein gestörtes Modul darf die Übersicht nicht lahmlegen.
                $this->node->log($e);
                $result = null;
            }
            if ($result !== null) {
                $found[] = ['id' => $id] + $result;
            }
        }

        return $found;
    }

    /**
     * Ergänzt vorhandene Seiten: `case:<Vorgangsart>` (fn(Context, CaseFile): list<Block>), `new:<Vorgangsart>` (fn(Context): list<Block>, über dem Formular), `entity` (fn(Context, Entity): list<Block>),
     * `partner` (fn(Context, string $stateId): list<Block>), `backup` (fn(Context): list<Block>).
     */
    public function extend(string $place, callable $extension): void
    {
        $this->extensions[$place][] = $extension;
    }

    /** @return list<Block> */
    public function extensions(string $place, mixed ...$args): array
    {
        $blocks = [];
        foreach ($this->extensions[$place] ?? [] as $extension) {
            \array_push($blocks, ...$extension(...$args));
        }

        return $blocks;
    }

    /**
     * Ein Modul zeigt eine seiner Vorgangsarten so, wie es sie in diesem Staat gibt, etwa ohne Felder für ein Modul, das hier
     * aus ist: `fn(State, array $data): array`. Protokoll und Schnittstelle nehmen weiter die ganze Beschreibung.
     */
    public function present(string $type, callable $change): void
    {
        $this->presented[$type] = $change;
    }

    public function shown(State $state, Definition $definition): Definition
    {
        $change = $definition->own ? $this->presented[$definition->type()] ?? null : null;

        return $change === null ? $definition : $definition->shownAs($change($state, $definition->data));
    }

    /** Ein Modul liefert die Währungen für Geldfelder: `fn(State): array<string "CODE@staat", string $title>`. */
    public function setCurrencies(callable $provider): void
    {
        $this->currencies = $provider;
    }

    /** @return array<string, string> */
    public function currencies(State $state): array
    {
        return $this->currencies === null ? [] : ($this->currencies)($state);
    }

    /** Die Umgebung weiß genauer, ob ihr Cronjob arbeitet: `fn(): array{tone: string, title: string, text: string, at: int, route?: string}`. */
    public function setBackground(callable $check): void
    {
        $this->background = $check;
    }

    /** Wie es um den Hintergrundlauf steht. `at` ist der letzte Lauf. @return array{tone: string, title: string, text: string, at: int, route?: string} */
    public function background(): array
    {
        if ($this->background !== null) {
            return ($this->background)();
        }
        $last = (int)$this->node->settings->get('', 'last_run', 0);

        return ['at' => $last] + match (true) {
            $last === 0 => ['tone' => 'danger', 'title' => 'Der Hintergrundlauf fehlt', 'text' => 'Ohne ihn werden Nachrichten nur zugestellt, wenn jemand eine Seite öffnet. Wie du ihn einrichtest, steht in der Anleitung für Betreiber.'],
            $last < $this->node->clock->now() - 3600 => ['tone' => 'danger', 'title' => 'Der Hintergrundlauf steht still', 'text' => 'Prüfe den Cronjob.'],
            default => ['tone' => 'success', 'title' => 'Hintergrundlauf', 'text' => 'Er arbeitet.'],
        };
    }

    /** Gehört der Punkt zum Umfang des Staates? @param array<string, mixed> $item */
    private function fits(State $state, array $item): bool
    {
        return \in_array($this->node->extent()->of($state), $item['in'] ?? [Extent::WHOLE], true);
    }

    /**
     * Seiten für Betreiber, die im kleinen Umfang nicht im Menü stehen.
     *
     * @return list<array{title: string, route: string}>
     */
    public function advanced(Context $c): array
    {
        $items = \array_filter($this->nav, fn (array $item): bool => $item['group'] === 'admin' && !$this->fits($c->state, $item) && $this->isVisible($c, ['in' => Extent::EVERY] + $item));

        return \array_values(\array_map(static fn (array $item): array => ['title' => $item['title'], 'route' => $item['route']], $items));
    }

    /** Gibt es den Punkt in diesem Staat? Wer ihn sieht, ist damit nicht gesagt. @param array<string, mixed> $item */
    private function exists(Context $c, array $item): bool
    {
        return $this->fits($c->state, $item)
            && (!isset($item['module']) || $this->node->modules()->isActive($c->state, $item['module']))
            && (!isset($item['area']) || $this->node->areas()->isBuiltin($c->state, $item['area']))
            && $this->reaches($c->state, $item['route']);
    }

    /** @param array<string, mixed> $item */
    private function isVisible(Context $c, array $item): bool
    {
        return $this->exists($c, $item)
            && ($c->session->accountId() !== null || ($item['public'] ?? false))
            && (!isset($item['visible']) || $item['visible']($c));
    }

    /** @param array<string, mixed> $item */
    private static function count(Context $c, array $item): int
    {
        return isset($item['count']) && $c->session->accountId() !== null ? (int)$item['count']($c) : 0;
    }

    /**
     * Menü für die aktuelle Person. Unterpunkte stehen in `sub`, ihre Zahlen zählen beim Oberpunkt mit.
     * Wer den Oberpunkt nicht sieht, findet den Unterpunkt selbst im Menü.
     *
     * @return list<array{title: string, key: string, items: list<array<string, mixed>>}>
     */
    public function menu(Context $c): array
    {
        return $this->arrange($c, [...\array_filter($this->nav, fn (array $item): bool => $this->isVisible($c, $item)), ...$this->portals($c, $c->session->accountId() !== null), ...\array_filter(
            $this->node->site()->menu->own($c->state->id, $c->session->accountId() !== null),
            fn (array $item): bool => $this->reaches($c->state, $item['route'])
        )]);
    }

    /**
     * Alle Punkte, die in diesem Staat irgendjemand sehen kann, auch ausgeblendete (`hidden`). Für die Einstellungen des Menüs.
     *
     * @return list<array{title: string, key: string, items: list<array<string, mixed>>}>
     */
    public function wholeMenu(Context $c): array
    {
        $items = \array_filter($this->nav, fn (array $item): bool => $this->exists($c, $item) && $item['group'] !== Menu::FIXED);

        return $this->arrange($c, [...\array_map(static fn (array $item): array => \array_diff_key($item, ['count' => 1]), $items), ...$this->portals($c, true), ...$this->node->site()->menu->own($c->state->id, true)], true);
    }

    /** Name und Gruppe jedes angemeldeten Punkts von Haus aus. @return array<string, array{title: string, group: string}> */
    public function defaults(): array
    {
        return \array_map(static fn (array $item): array => ['title' => $item['title'], 'group' => $item['group']], \array_column($this->nav, null, 'key'));
    }

    /** Gruppen, in denen es hier von Haus aus etwas gibt. Wirtschaft etwa fehlt ohne ein Modul dafür. @return list<string> */
    public function usedGroups(Context $c): array
    {
        return \array_values(\array_unique(\array_column(\array_filter($this->nav, fn (array $item): bool => $this->exists($c, $item)), 'group')));
    }

    /** Alle Gruppen des Menüs. @return array<string, array{title: string, sort: int}> */
    public function groups(): array
    {
        return \array_map(static fn (array $g): array => ['title' => $g['title'], 'sort' => $g['sort']], $this->groups);
    }

    /**
     * @param list<array<string, mixed>> $visible
     * @return list<array{title: string, key: string, items: list<array<string, mixed>>}>
     */
    private function arrange(Context $c, array $visible, bool $all = false): array
    {
        if ($this->node->extent()->isPlain($c->state)) {
            // So wenige Punkte brauchen keine Überschriften.
            $visible = \array_map(static fn (array $item): array => ['group' => 'start', 'title' => $item['small'] ?? $item['title'], 'under' => $item['smallUnder'] ?? $item['under'] ?? null] + $item, $visible);
        }
        // Module melden ihre Punkte in der Reihenfolge ihrer Namen an. Es zählt die Reihenfolge, die sie nennen.
        \usort($visible, static fn (array $a, array $b): int => ($a['sort'] ?? 50) <=> ($b['sort'] ?? 50));
        $keys = \array_column($visible, 'key');
        $groups = $sub = [];
        foreach ($visible as $item) {
            $item['count'] = self::count($c, $item);
            if (\in_array($item['under'] ?? null, $keys, true)) {
                $sub[$item['under']][] = $item;
            } else {
                $groups[$item['group']][] = $item;
            }
        }
        foreach ($groups as &$items) {
            foreach ($items as &$item) {
                $item['sub'] = $sub[$item['key']] ?? [];
                $item['count'] += \array_sum(\array_column($item['sub'], 'count'));
            }
            unset($item);
        }
        unset($items);
        $menu = [];
        foreach ($groups as $key => $items) {
            $menu[] = ['key' => $key, 'title' => $this->groups[$key]['title'] ?? $key, 'sort' => $this->groups[$key]['sort'] ?? 50, 'items' => $items];
        }
        \usort($menu, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return $this->node->site()->menu->arrange($c->state->id, $menu, $this->groups(), $all);
    }

    /**
     * Menüpunkte zu eigenen Portalen. Sie stehen dort, wo sonst der Bereich steht, mehrere Bereiche mit einem Portal nur einmal.
     * `place` nennt den ersetzten Punkt: Hat der Betreiber ihn verschoben oder ausgeblendet, gilt das auch für das Portal.
     *
     * @param bool $all auch, was nur Angemeldete sehen
     * @return list<array<string, mixed>>
     */
    private function portals(Context $c, bool $all): array
    {
        $nav = \array_column($this->nav, null, 'key');
        $items = [];
        foreach ($this->node->areas()->all() as $key => $area) {
            $portal = $this->node->areas()->portal($c->state, $key);
            if ($portal === null) {
                continue;
            }
            $place = $nav[$area['nav'] ?? ''] ?? ['group' => 'state', 'icon' => 'building-columns', 'sort' => 15, 'public' => true];
            if ($all || ($place['public'] ?? false)) {
                $items["{$portal['title']} {$portal['url']}"] ??= ['key' => 'portal-' . $key, 'title' => $portal['title'], 'route' => $portal['url'], 'place' => $area['nav'] ?? ''] + \array_intersect_key($place, ['group' => 1, 'icon' => 1, 'sort' => 1, 'public' => 1]);
            }
        }

        return \array_values($items);
    }

    /** Verarbeitet eine Anfrage. Das Ergebnis ist eine Seite für den Renderer oder eine fertige Antwort. */
    public function handle(State $state, Request $request, Session $session): Page|Response
    {
        $account = $session->accountId();
        $this->node->http->page($account === null ? Outbound::GUEST : ($session->isOperator() ? Outbound::TRUSTED : Outbound::ACCOUNT), (string)$account, $request->clientIp);
        try {
            return $this->answer($state, $request, $session);
        } finally {
            $this->node->http->leave();
        }
    }

    private function answer(State $state, Request $request, Session $session): Page|Response
    {
        $path = \trim($request->path, '/');
        $c = new Context($this->node, $state, $request, $session, $path);
        try {
            foreach ($this->routes as $route) {
                if (\preg_match($route['regex'], $path, $m) !== 1) {
                    continue;
                }
                $o = $route['options'];
                if ((isset($o['module']) && !$this->node->modules()->isActive($state, $o['module'])) || (isset($o['area']) && $this->node->areas()->isOff($state, $o['area']))) {
                    continue;
                }
                $c = new Context($this->node, $state, $request, $session, $path, \array_filter($m, \is_string(...), \ARRAY_FILTER_USE_KEY));
                if (!($o['public'] ?? false) && $session->accountId() === null) {
                    return Response::redirect($session->loginUrl($c->url($path, \array_filter($request->query, \is_string(...)))));
                }
                if (($o['operator'] ?? false) && !$session->isOperator()) {
                    throw UserError::denied('Die Technik verwalten nur die Betreiber.');
                }
                $this->node->members()->welcome($state, $session);
                if ($o['gameMaster'] ?? false) {
                    $c->requireGameMaster();
                }
                if (($o['figure'] ?? false) && $c->figure() === null) {
                    return $c->redirect('figuren/neu', 'Lege zuerst eine Figur an. Mit ihr handelst du im Spiel.', ['zurueck' => $path], 'info');
                }
                $portal = isset($o['area']) && !($o['abroad'] ?? false) ? $this->node->areas()->portal($state, $o['area']) : null;
                $handler = $portal === null ? $route['handler'] : static fn (): Page => new Page($portal['title'], [
                    Block::notice("{$state->name} führt diesen Bereich in einem eigenen Portal.", 'info', new Button('Zum Portal', $portal['url'], [], 'arrow-right', true)),
                ]);

                $answer = fn (): Page|Response => $this->decorate($c, $this->call($c, $handler), $o);

                return $request->method === 'GET' ? $this->node->authority()->reading($answer) : $answer();
            }
            throw UserError::notFound();
        } catch (UserError $e) {
            $page = new Page($e->status === 404 ? 'Nicht gefunden' : ($e->status === 403 ? 'Kein Zugriff' : 'Das hat nicht geklappt'), [
                Block::notice($e->getMessage(), $e->status === 403 ? 'warning' : 'danger'),
                $e->figure !== null
                    ? Block::form('figur-wechseln', [Field::hidden('figure', $e->figure->id), Field::hidden('back', $path)], 'Weiter als ' . $e->figure->name)
                    : Block::buttons([new Button('Zur Übersicht', '', [], 'house', true)]),
            ]);
            $page->status = $e->status;
            $page->context = $c;

            return $page;
        } catch (ProtocolError $e) {
            $page = new Page('Das hat nicht geklappt', [Block::notice($c->isOperator() ? $e->detail() : $e->getMessage(), 'danger'), Block::buttons([new Button('Zur Übersicht', '', [], 'house', true)])]);
            $page->status = $e->isTemporary() ? 503 : 422;
            $page->context = $c;

            return $page;
        }
    }

    private function call(Context $c, callable $handler): Page|Response
    {
        if (!$c->request->isPost()) {
            return $handler($c);
        }
        try {
            if (!$c->session->checkCsrf($c->request->post($c->session->csrfField()))) {
                throw new UserError('Die Sitzung ist abgelaufen. Deine Eingaben sind noch da. Bitte sende das Formular noch einmal ab.');
            }

            return $handler($c);
        } catch (UserError $e) {
            if (\in_array($e->status, [403, 404], true)) {
                throw $e;
            }
            $c->error = $e;
        } catch (ProtocolError $e) {
            $c->error = new UserError($c->isOperator() ? $e->detail() : $e->getMessage(), isset($e->details['field']) ? (string)$e->details['field'] : null);
        }
        // Dieselbe Seite noch einmal, jetzt mit Fehlermeldung und den bisherigen Eingaben.
        $page = $handler($c);
        if ($page instanceof Page) {
            $page->status = 422;
        }

        return $page;
    }

    /** @param array<string, mixed> $options */
    private function decorate(Context $c, Page|Response $page, array $options): Page|Response
    {
        if ($page instanceof Page) {
            // Eine Vorschau bringt ihren eigenen Bezug mit.
            $page->context ??= $c;
            $page->nav = (string)($options['nav'] ?? \explode('/', $c->route)[0]);
            $page->feeds = [...$this->node->outgoingFeeds()->links($c->state), ...$page->feeds];
            $flash = $c->session->get('flash');
            if (\is_array($flash)) {
                $page->flash = $flash;
                $c->session->set('flash', null);
            }
            if ($c->error !== null) {
                $page->flash = ['text' => $c->error->getMessage(), 'tone' => 'danger'];
            }
            $end = $this->ending($c->state);
            if ($end !== null) {
                \array_unshift($page->blocks, $end);
            }
            $this->relate($c, $page);
            (new Pruner($this, $c))->page($page);
            if ($c->session->accountId() !== null) {
                $this->node->notifications()->markRouteRead($c->session->accountId(), $c->route);
            }
        }

        return $page;
    }

    /** Verbindet Ober- und Unterpunkte des Menüs: Knöpfe auf der einen Seite, der Rückweg auf der anderen. */
    private function relate(Context $c, Page $page): void
    {
        $items = \array_column($this->nav, null, 'key');
        $item = $items[$page->nav] ?? null;
        $parent = $items[$item['under'] ?? ''] ?? null;
        $menu = $this->node->site()->menu;
        if ($item !== null && $item['group'] === 'admin' && $this->node->extent()->isPlain($c->state) && !$this->fits($c->state, $item)) {
            // Im kleinen Umfang führt nur diese Seite hierher.
            $page->breadcrumbs = ['einstellungen' => 'Einstellungen'] + $page->breadcrumbs;
            $page->nav = 'umfang';
        } elseif ($parent !== null && $this->isVisible($c, $parent)) {
            $page->breadcrumbs = [$parent['route'] => $menu->title($c->state->id, $parent)] + $page->breadcrumbs;
            $page->nav = $parent['key'];
        } elseif ($item !== null && $item['route'] === $c->route) {
            // Heißt der Punkt im Menü anders, heißt auch seine Seite so.
            $page->title = $page->title === $item['title'] ? $menu->title($c->state->id, $item) : $page->title;
            foreach ($this->nav as $sub) {
                if (($sub['under'] ?? null) === $item['key'] && $this->isVisible($c, $sub) && !$menu->isHidden($c->state->id, $sub)) {
                    $count = self::count($c, $sub);
                    $page->actions[] = new Button($menu->title($c->state->id, $sub) . ($count > 0 ? " ({$count})" : ''), $sub['route'], [], (string)($sub['icon'] ?? ''));
                }
            }
        }
    }

    /** Umzug und Ende betreffen jeden Besucher, auf jeder Seite. */
    private function ending(State $state): ?Block
    {
        $target = (string)$state->successor === '' ? null : new Button('Zur neuen Adresse', "https://{$state->successor}", [], 'arrow-right', true);

        return match ($state->status) {
            'moved' => Block::notice("{$state->name} ist umgezogen. Hier lässt sich nur noch nachlesen, Neues geschieht unter **{$state->successor}**.", 'warning', $target),
            'closed' => Block::notice("{$state->name} hat den Betrieb eingestellt. Belege und Akten bleiben lesbar.", 'warning', $target),
            'closing' => Block::notice("{$state->name} stellt den Betrieb bald ein. Lade wichtige Belege rechtzeitig herunter.", 'warning', $target),
            default => null,
        };
    }
}
