<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Site\Home;
use MuLink\Site\Menu;
use MuLink\Site\Pages;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;
use MuLink\Ui\VisitorSession;

/** Auftritt eines Staates: Startseite zusammenstellen, eigene Seiten, Menü. Alles geht ohne JavaScript. */
final class SiteScreen extends Screen
{
    private const HOME = 'verwaltung/startseite';

    private const PAGES = 'verwaltung/seiten';

    private const MENU = 'verwaltung/menue';

    private const MARKUP = 'Eine Leerzeile trennt Absätze. # am Zeilenanfang macht eine Überschrift, - eine Liste. **Fett** und *kursiv* gehen auch. Webadressen werden zu Verweisen.';

    public function register(Ui $ui): void
    {
        $o = ['operator' => true, 'nav' => 'auftritt'];
        $ui->route('verwaltung/auftritt', fn (Context $c): Response => Response::redirect($c->url($this->node->site()->tabs()[0]['route'])), $o);
        $ui->route(self::HOME, $this->home(...), $o);
        $ui->route(self::HOME . '/vorschau', $this->preview(...), $o);
        $ui->route(self::HOME . '/abschnitt', $this->own(...), $o);
        $ui->route(self::PAGES, $this->pages(...), $o);
        $ui->route(self::PAGES . '/neu', $this->editPage(...), $o);
        $ui->route(self::PAGES . '/{slug}', $this->editPage(...), $o);
        $ui->route(self::MENU, $this->menu(...), $o);
        $ui->route(self::MENU . '/verweis', $this->link(...), $o);
        $ui->route('seiten/fremdbild/{id}', fn (Context $c): Response => $this->node->pictures()->response($c->param('id')), ['public' => true]);
        $ui->route('seiten/bild/{id}', fn (Context $c): Response => $this->node->site()->files->response($c->state->id, $c->param('id')), ['public' => true]);
        $ui->route('seiten/{slug}', $this->page(...), ['public' => true]);
        $ui->nav('admin', 'auftritt', 'Auftritt', 'verwaltung/auftritt', ['icon' => 'palette', 'sort' => 12, 'visible' => static fn (Context $c): bool => $c->isOperator()]);
    }

    /** Karteikarten aller Seiten zum Auftritt, auch derer, die die Umgebung beisteuert. */
    public static function tabs(Context $c, string $active): Block
    {
        return Block::tabs(\array_map(static fn (array $t): array => $t + ['active' => $t['route'] === $active], $c->node->site()->tabs()));
    }

    private function log(Context $c, string $action, string $name = ''): void
    {
        $this->node->audit()->add($c->state->id, $c->accountId(), $action, $name === '' ? [] : ['name' => $name]);
    }

    /** Zurück zur Liste, an die Stelle der bewegten Zeile. */
    private static function back(Context $c, string $route, string $row): Response
    {
        return Response::redirect($c->url($route) . '#' . $row, 303);
    }

    /** Verschiebt einen Schlüssel um einen Platz. @param list<string> $keys @return list<string> */
    private static function shift(array $keys, string $key, int $step): array
    {
        $at = \array_search($key, $keys, true);
        if ($at !== false && isset($keys[$at + $step])) {
            [$keys[$at], $keys[$at + $step]] = [$keys[$at + $step], $keys[$at]];
        }

        return $keys;
    }

    /** Knöpfe zum Verschieben einer Zeile. */
    private static function arrows(string $key, string $title, bool $first, bool $last, string $prefix = ''): Inline
    {
        return Inline::row(
            Inline::submit('↑', $prefix . 'hoch', $key, "„{$title}“ nach oben", 'arrow-up', $first),
            Inline::submit('↓', $prefix . 'runter', $key, "„{$title}“ nach unten", 'arrow-down', $last)
        );
    }

    /** Welche Zeile bewegt werden soll und wohin. @return array{string, int}|null */
    private static function move(Context $c, string $prefix = ''): ?array
    {
        return match (true) {
            $c->post($prefix . 'hoch') !== '' => [$c->post($prefix . 'hoch'), -1],
            $c->post($prefix . 'runter') !== '' => [$c->post($prefix . 'runter'), 1],
            default => null,
        };
    }

    // Startseite

    private static function audience(string $value): string
    {
        return isset(Home::AUDIENCES[$value]) ? $value : throw UserError::notFound();
    }

    private function home(Context $c): Page|Response
    {
        $home = $this->node->site()->home;
        if ($c->isPost()) {
            [$form, $audience] = \explode('-', $c->form(), 2) + ['', ''];
            $audience = self::audience($audience);
            if ($form === 'vorgabe') {
                $home->reset($c->state, $audience);
                $this->log($c, 'site.home');

                return $c->redirect(self::HOME, 'Reihenfolge und Auswahl entsprechen wieder der Vorgabe. Deine eigenen Abschnitte sind noch da.');
            }
            $order = $c->postList('order');
            $move = self::move($c);
            $home->arrange($c->state, $audience, $move === null ? $order : self::shift($order, ...$move), $c->postList('on'));
            if ($move !== null) {
                return self::back($c, self::HOME, "{$audience}-{$move[0]}");
            }
            $this->log($c, 'site.home');

            return $c->redirect(self::HOME, 'Gespeichert.');
        }
        $blocks = [self::tabs($c, self::HOME)];
        foreach (['guest' => 'Was Besucher sehen', 'member' => 'Was Angemeldete sehen'] as $audience => $title) {
            $entries = $home->entries($c->state, $audience);
            $rows = $order = [];
            foreach ($entries as $i => $entry) {
                $name = $entry['title'] === '' ? 'Ohne Überschrift' : $entry['title'];
                $order[] = Field::hidden('order[]', $entry['key']);
                $rows[] = \array_filter([
                    '_id' => "{$audience}-{$entry['key']}", 'on' => Inline::check('on[]', $entry['key'], "„{$name}“ zeigen", $entry['on']), 'title' => Inline::stack($name, $entry['hint']),
                    'move' => self::arrows($entry['key'], $name, $i === 0, $i === \count($entries) - 1),
                    'edit' => $entry['own'] === null ? '' : Inline::button('Bearbeiten', self::HOME . '/abschnitt', ['fuer' => $audience, 'id' => $entry['key']]),
                ], static fn (mixed $cell): bool => $cell !== '');
            }
            $blocks[] = Block::section($title, [
                Block::form(self::HOME, [...$order, Block::table(['on:pick' => 'Zeigen', 'title' => 'Abschnitt'] + (\array_column($rows, 'edit') === [] ? [] : ['edit' => '']) + ['move' => ''], $rows)], 'Speichern', ['id' => "ordnen-{$audience}", 'wide' => true]),
                ...(!$home->isChanged($c->state->id, $audience) ? [] : [Block::form(self::HOME, [], 'Zurück zur Vorgabe', ['id' => "vorgabe-{$audience}", 'style' => '', 'confirm' => 'Reihenfolge und Auswahl zurücksetzen? Eigene Abschnitte bleiben erhalten.'])]),
            ], '', [
                new Button('Eigener Abschnitt', self::HOME . '/abschnitt', ['fuer' => $audience], 'plus'),
                $audience === 'guest' ? new Button('Ansehen', self::HOME . '/vorschau', [], 'eye') : new Button('Ansehen', '', [], 'eye'),
            ]);
        }

        return new Page('Startseite', $blocks, 'Du bestimmst, was auf der Startseite steht und in welcher Reihenfolge.');
    }

    /** Die Startseite mit den Augen eines Besuchers. */
    private function preview(Context $c): Page
    {
        $visitor = new Context($this->node, $c->state, $c->request, new VisitorSession($c->session), '');
        $page = new Page($c->state->name, [
            Block::notice('So sehen Besucher die Startseite.', 'info', new Button('Zurück zu den Einstellungen', self::HOME, [], 'arrow-left')), ...$this->node->site()->home->blocks($visitor),
        ], $c->state->text('motto'));
        $page->context = $visitor;

        return $page;
    }

    private function own(Context $c): Page|Response
    {
        $site = $this->node->site();
        $audience = self::audience($c->isPost() ? $c->post('fuer') : $c->query('fuer', $c->post('fuer', 'guest')));
        $key = $c->post('id', $c->query('id'));
        $own = $key === '' ? null : $site->home->findOwn($c->state->id, $audience, $key) ?? throw UserError::notFound('Dieser Abschnitt');
        $params = ['fuer' => $audience] + ($own === null ? [] : ['id' => $key]);
        if ($c->isPost('loeschen') && $own !== null) {
            $site->home->deleteOwn($c->state, $audience, $key);
            $this->log($c, 'site.home', $own['title']);

            return $c->redirect(self::HOME, 'Der Abschnitt ist gelöscht.');
        }
        if ($c->isPost('abschnitt')) {
            $image = $c->post('ohne_bild') === '1' ? '' : ($own['image'] ?? '');
            if (isset($c->request->files['image'])) {
                $image = $site->files->addImage($c->state, $c->request->files['image']);
            }
            $links = $c->request->post['links'] ?? [];
            $key = $site->home->saveOwn($c->state, $audience, $own === null ? null : $key, [
                'title' => $c->post('title'), 'text' => $c->post('text'), 'image' => $image, 'alt' => $c->post('alt'), 'place' => $c->post('place'),
                'links' => \array_map(static fn (mixed $l): array => ['title' => \is_array($l) && \is_string($l['title'] ?? null) ? $l['title'] : '', 'route' => \is_array($l) && \is_string($l['route'] ?? null) ? $l['route'] : ''], \is_array($links) ? \array_values($links) : []),
            ]);
            $this->log($c, 'site.home', $c->post('title'));

            return self::back($c, self::HOME, "{$audience}-{$key}");
        }
        $file = $own === null ? null : $site->files->find($c->state->id, $own['image']);

        return new Page($own === null ? 'Eigener Abschnitt' : ($own['title'] === '' ? 'Abschnitt bearbeiten' : $own['title']), [
            Block::form(self::HOME . '/abschnitt', [
                Field::hidden('fuer', $audience), Field::hidden('id', $own === null ? '' : $key),
                Field::text('title', 'Überschrift', $c->old('title', $own['title'] ?? ''), ['max' => 120]),
                Field::textarea('text', 'Text', $c->old('text', $own['text'] ?? ''), ['rows' => 8, 'max' => 20000, 'help' => self::MARKUP]),
                Block::fieldset('Bild', [
                    ...($file === null ? [] : [Block::picture('seiten/bild/' . $file['id'], $own['alt'] ?? '', $file['width'], $file['height'])]),
                    Field::file('image', $file === null ? 'Bild' : 'Anderes Bild', ['accept' => 'image/png,image/jpeg,image/webp', 'help' => 'PNG, JPEG oder WebP. Große Bilder werden verkleinert.']),
                    ...($file === null ? [] : [Field::checkbox('ohne_bild', 'Bild entfernen', false)]),
                    Field::text('alt', 'Was ist auf dem Bild zu sehen?', $c->old('alt', $own['alt'] ?? ''), ['max' => 300, 'help' => 'Für alle, die das Bild nicht sehen können. Bleibt leer, wenn es nur schmückt.']),
                    Field::radio('place', 'Platz', Home::PLACES, (string)$c->old('place', $own['place'] ?? 'right')),
                ]),
                Field::make('rows', 'links', 'Verweise', $c->old('links', $own['links'] ?? []), ['empty' => 2, 'fields' => [Field::text('title', 'Beschriftung'), Field::text('route', 'Adresse', '', ['placeholder' => 'https://… oder register'])], 'help' => 'Sie erscheinen als Knöpfe unter dem Text.']),
            ], 'Speichern', ['id' => 'abschnitt', 'cancel' => self::HOME, 'params' => $params]),
            ...($own === null ? [] : [Block::form(self::HOME . '/abschnitt', [Field::hidden('fuer', $audience), Field::hidden('id', $key)], 'Abschnitt löschen', ['id' => 'loeschen', 'style' => 'danger', 'confirm' => 'Den Abschnitt löschen?', 'params' => $params])]),
        ], $audience === 'guest' ? 'Dieser Abschnitt steht auf der Startseite für Besucher.' : 'Dieser Abschnitt steht auf der Startseite für Angemeldete.', [], ['verwaltung/auftritt' => 'Auftritt', self::HOME => 'Startseite']);
    }

    // Eigene Seiten

    private function page(Context $c): Page
    {
        $page = $this->node->site()->pages->find($c->state->id, $c->param('slug'));
        // Ob es eine geschützte Seite gibt, geht Besucher nichts an.
        if ($page === null || (!$page['public'] && $c->session->accountId() === null)) {
            throw UserError::notFound('Diese Seite');
        }

        return new Page($page['title'], [
            $page['body'] === '' ? Block::notice('Hier steht noch nichts.') : Block::article($page['body']),
        ], '', $c->isOperator() ? [new Button('Bearbeiten', self::PAGES . '/' . $page['slug'], [], 'pen')] : []);
    }

    private function pages(Context $c): Page
    {
        $groups = $this->groups($c);

        return new Page('Eigene Seiten', [
            self::tabs($c, self::PAGES),
            Block::table(['title' => 'Seite', 'where:clear' => 'Verweis steht', 'public:clear' => 'Sichtbar für', 'updated:clear' => 'Geändert'], \array_map(static fn (array $p): array => [
                '_route' => self::PAGES . '/' . $p['slug'], 'title' => Inline::stack($p['title'], Pages::ROUTE . $p['slug']),
                'where' => \implode(' und ', \array_filter([$p['menu'] === '' ? '' : 'im Menü (' . ($groups[$p['menu']] ?? $p['menu']) . ')', $p['footer'] ? 'am Seitenende' : ''])) ?: 'nirgends',
                'public' => $p['public'] ? 'Alle' : 'Angemeldete', 'updated' => Inline::time($p['updated_at'], true),
            ], $this->node->site()->pages->list($c->state->id)), 'Noch keine eigenen Seiten. Lege zum Beispiel eine Geschichte deines Staates, Regeln oder ein Impressum an.'),
        ], 'Seiten mit eigenem Text, im Menü oder am Ende jeder Seite.', [new Button('Neue Seite', self::PAGES . '/neu', [], 'plus', true)]);
    }

    /** Gruppen, in die eigene Punkte passen. @return array<string, string> */
    private function groups(Context $c): array
    {
        $titles = \array_column($this->node->ui()->wholeMenu($c), 'title', 'key');
        $used = $this->node->ui()->usedGroups($c);
        $groups = [];
        foreach ($this->node->ui()->groups() as $key => $group) {
            if ($key !== Menu::FIXED && (isset($titles[$key]) || \in_array($key, $used, true))) {
                $title = ($titles[$key] ?? '') === '' ? $group['title'] : $titles[$key];
                $groups[$key] = $title === '' ? 'Allgemein' : $title;
            }
        }

        return $groups;
    }

    private function editPage(Context $c): Page|Response
    {
        $pages = $this->node->site()->pages;
        $slug = $c->param('slug');
        $route = self::PAGES . '/' . ($slug === '' ? 'neu' : $slug);
        $page = $slug === '' ? null : $pages->find($c->state->id, $slug) ?? throw UserError::notFound('Diese Seite');
        if ($c->isPost('loeschen') && $page !== null) {
            $pages->delete($c->state, $slug);
            $this->log($c, 'site.page-removed', $page['title']);

            return $c->redirect(self::PAGES, 'Die Seite ist gelöscht.');
        }
        $draft = null;
        if ($c->isPost('seite')) {
            $draft = [
                'title' => $c->post('title'), 'slug' => $c->post('slug'), 'body' => $c->post('body'), 'public' => $c->post('public') !== '0', 'menu' => $c->post('menu'), 'footer' => $c->post('footer') === '1',
            ];
            if ($c->post('vorschau') === '') {
                $saved = $pages->save($c->state, $slug, $draft);
                $this->log($c, $slug === '' ? 'site.page' : 'site.page-changed', $draft['title']);

                return $c->redirect('seiten/' . $saved, 'Gespeichert.');
            }
        }
        $value = static fn (string $name, mixed $default): mixed => $draft[$name] ?? $c->old($name, $page[$name] ?? $default);

        return new Page($page === null ? 'Neue Seite' : $page['title'], [
            ...($draft === null ? [] : [Block::section('Vorschau', [Block::article($draft['body'])], 'Noch nicht gespeichert.')]),
            Block::form($route, [
                Field::text('title', 'Titel', $value('title', ''), ['required' => true, 'max' => 120]),
                Field::textarea('body', 'Text', $value('body', ''), ['rows' => 16, 'max' => 100000, 'help' => self::MARKUP]),
                Field::text('slug', 'Adresse', $value('slug', ''), ['max' => 60, 'placeholder' => 'ergibt sich aus dem Titel', 'help' => 'Kleinbuchstaben, Ziffern und Bindestriche. Die Seite steht unter ' . $c->url('seiten') . '/…']),
                Field::radio('public', 'Wer darf sie lesen?', ['1' => 'Alle, auch Besucher', '0' => 'Nur Angemeldete'], (bool)$value('public', true) ? '1' : '0', ['required' => true]),
                Field::select('menu', 'Im Menü', ['' => 'Nicht im Menü'] + $this->groups($c), (string)$value('menu', ''), ['settled' => true, 'help' => 'Den genauen Platz bestimmst du danach unter „Menü“.']),
                Field::checkbox('footer', 'Verweis am Ende jeder Seite', (bool)$value('footer', false), ['help' => 'Üblich für Impressum und Datenschutz.']),
            ], 'Speichern', ['id' => 'seite', 'cancel' => self::PAGES, 'secondary' => [['Vorschau', 'vorschau', '1']]]),
            ...($page === null ? [] : [Block::form($route, [], 'Seite löschen', ['id' => 'loeschen', 'style' => 'danger', 'confirm' => 'Diese Seite endgültig löschen?'])]),
        ], '', [], ['verwaltung/auftritt' => 'Auftritt', self::PAGES => 'Eigene Seiten']);
    }

    // Menü

    private function menu(Context $c): Page|Response
    {
        $menu = $this->node->site()->menu;
        if ($c->isPost('vorgabe')) {
            $menu->reset($c->state);
            $this->log($c, 'site.menu');

            return $c->redirect(self::MENU, 'Das Menü entspricht wieder der Vorgabe. Deine eigenen Verweise sind noch da.');
        }
        $whole = $this->node->ui()->wholeMenu($c);
        if ($c->isPost()) {
            $row = $this->saveMenu($c, $whole);

            return $row === null ? $c->redirect(self::MENU, 'Gespeichert.') : self::back($c, self::MENU, $row);
        }
        $groups = $this->groups($c);
        $rows = $fields = $buttons = [];
        foreach ($whole as $i => $group) {
            $name = $groups[$group['key']] ?? $group['title'];
            $fields[] = Field::hidden('gruppen[]', $group['key']);
            $rows[] = [
                '_id' => 'gruppe-' . $group['key'], 'title' => $group['key'] === 'start' ? $name : Inline::input("bereich[{$group['key']}]", $group['title'], "Name des Bereichs „{$name}“", 60),
                'items' => \implode(', ', \array_column(\array_filter($group['items'], static fn (array $item): bool => !($item['hidden'] ?? false)), 'title')),
                'move' => self::arrows($group['key'], $name, $i === 0, $i === \count($whole) - 1, 'gruppe_'),
            ];
        }
        $fields[] = Block::section('Bereiche', [Block::table(['title' => 'Name', 'items:clear' => 'Inhalt', 'move' => ''], $rows)]);
        foreach ($whole as $group) {
            $rows = [];
            foreach ($group['items'] as $i => $item) {
                $fields[] = Field::hidden('order[]', $item['key']);
                $rows[] = $this->menuRow($item, $groups, $group['key'], $i === 0, $i === \count($group['items']) - 1);
                foreach ($item['sub'] ?? [] as $sub) {
                    $buttons[] = [
                        'on' => Inline::check('on[]', $sub['key'], "„{$sub['title']}“ zeigen", !$sub['hidden']),
                        'title' => Inline::input("titel[{$sub['key']}]", $sub['title'], "Name von „{$sub['title']}“", 60), 'place' => $item['title'],
                    ];
                }
            }
            $edit = \array_filter(\array_column($rows, 'edit'), static fn (mixed $cell): bool => $cell !== '') === [] ? [] : ['edit' => ''];
            $fields[] = Block::section($groups[$group['key']] ?? $group['title'], [Block::table(['on:pick' => 'Zeigen', 'title' => 'Punkt', 'group' => 'Bereich'] + $edit + ['move' => ''], $rows)]);
        }
        if ($buttons !== []) {
            $fields[] = Block::details('Knöpfe auf Seiten', [Block::text('Diese Seiten stehen nicht im Menü. Zu ihnen führt ein Knopf auf einer anderen Seite.'), Block::table(['on:pick' => 'Zeigen', 'title' => 'Knopf', 'place' => 'Steht auf der Seite'], $buttons)]);
        }

        return new Page('Menü', [
            self::tabs($c, self::MENU),
            Block::form(self::MENU, $fields, 'Speichern', ['id' => 'menue', 'wide' => true]),
            Block::form(self::MENU, [], 'Zurück zur Vorgabe', ['id' => 'vorgabe', 'style' => '', 'confirm' => 'Namen, Reihenfolge und Auswahl zurücksetzen? Eigene Verweise bleiben erhalten.']),
        ], 'Ausgeblendete Seiten bleiben über ihre Adresse erreichbar. Die Technik steht immer am Ende, damit du dich nicht aussperrst.', [new Button('Eigener Verweis', self::MENU . '/verweis', [], 'plus', true)]);
    }

    /** @param array<string, mixed> $item @param array<string, string> $groups @return array<string, string|Inline> */
    private function menuRow(array $item, array $groups, string $group, bool $first, bool $last): array
    {
        $key = $item['key'];
        [$hint, $edit] = match (true) {
            \str_starts_with($key, 'portal-') => ['Eigenes Portal. Name und Adresse gehören zum Bereich.', ''],
            \str_starts_with($key, 'seite-') => ['Eigene Seite', Inline::button('Bearbeiten', self::PAGES . '/' . \substr($key, 6))],
            \str_starts_with($key, 'link-') => ['Eigener Verweis', Inline::button('Bearbeiten', self::MENU . '/verweis', ['id' => \substr($key, 5)])],
            default => ['', ''],
        };

        return [
            '_id' => 'punkt-' . $key,
            'on' => Menu::isAlways($key) ? '' : Inline::check('on[]', $key, "„{$item['title']}“ zeigen", !($item['hidden'] ?? false)),
            'title' => Menu::hasOwnTitle($key) ? Inline::stack($item['title'], $hint) : Inline::input("titel[{$key}]", $item['title'], "Name von „{$item['title']}“", 60),
            'group' => Inline::select("gruppe[{$key}]", $groups, $group, "Bereich von „{$item['title']}“"),
            'move' => self::arrows($key, $item['title'], $first, $last), 'edit' => $edit,
        ];
    }

    /** @param list<array<string, mixed>> $whole @return string|null Sprungmarke, wenn eine Zeile bewegt wurde */
    private function saveMenu(Context $c, array $whole): ?string
    {
        $ui = $this->node->ui();
        $text = static fn (string $name, string $key, string $default): string => \is_array($c->request->post[$name] ?? null) && \is_string($c->request->post[$name][$key] ?? null) ? $c->request->post[$name][$key] : $default;
        $on = $c->postList('on');
        $defaults = $ui->defaults();
        $items = $order = $subs = [];
        foreach ($whole as $group) {
            foreach ($group['items'] as $item) {
                $items[$item['key']] = $item + ['at' => $group['key']];
                foreach ($item['sub'] ?? [] as $sub) {
                    $subs[$sub['key']] = $sub;
                }
            }
        }
        $move = self::move($c);
        $sent = \array_values(\array_unique(\array_filter($c->postList('order'), static fn (string $key): bool => isset($items[$key]))));
        // Bewegt wird innerhalb des Bereichs, in dem der Punkt gerade steht.
        foreach ($whole as $group) {
            $keys = \array_values(\array_filter($sent, static fn (string $key): bool => $items[$key]['at'] === $group['key']));
            \array_push($order, ...($move === null ? $keys : self::shift($keys, ...$move)));
        }
        $save = [];
        foreach ($order as $key) {
            $save[$key] = [
                'title' => $text('titel', $key, $items[$key]['title']), 'hidden' => !\in_array($key, $on, true), 'group' => $text('gruppe', $key, $items[$key]['at']),
                'default' => $defaults[$key]['title'] ?? $items[$key]['title'], 'home' => $defaults[$key]['group'] ?? $items[$key]['group'],
                'place' => (string)($items[$key]['place'] ?? ''),
            ];
        }
        foreach ($subs as $key => $sub) {
            $home = $defaults[$key]['group'] ?? $sub['group'];
            $save[$key] = ['title' => $text('titel', $key, $sub['title']), 'hidden' => !\in_array($key, $on, true), 'group' => $home, 'default' => $defaults[$key]['title'] ?? $sub['title'], 'home' => $home];
        }
        $known = $ui->groups();
        $areas = \array_values(\array_filter($c->postList('gruppen'), static fn (string $key): bool => isset($known[$key]) && $key !== Menu::FIXED));
        $area = self::move($c, 'gruppe_');
        $titles = [];
        foreach ($area === null ? $areas : self::shift($areas, ...$area) as $key) {
            $titles[$key] = $text('bereich', $key, $known[$key]['title']);
        }
        $this->node->site()->menu->save($c->state, $titles, $save, $known);
        if ($move === null && $area === null) {
            $this->log($c, 'site.menu');
        }

        return $move !== null ? 'punkt-' . $move[0] : ($area === null ? null : 'gruppe-' . $area[0]);
    }

    private function link(Context $c): Page|Response
    {
        $menu = $this->node->site()->menu;
        $id = $c->post('id', $c->query('id'));
        $link = \array_column($menu->links($c->state->id), null, 'id')[$id] ?? null;
        if ($id !== '' && $link === null) {
            throw UserError::notFound('Dieser Verweis');
        }
        if ($c->isPost('loeschen') && $link !== null) {
            $menu->deleteLink($c->state, $id);
            $this->log($c, 'site.menu', $link['title']);

            return $c->redirect(self::MENU, 'Der Verweis ist gelöscht.');
        }
        if ($c->isPost('verweis')) {
            $id = $menu->saveLink($c->state, $link === null ? null : $id, $c->post('title'), $c->post('route'), $c->post('group'), $c->post('public') !== '0');
            $this->log($c, 'site.menu', $c->post('title'));

            return self::back($c, self::MENU, 'punkt-link-' . $id);
        }
        $params = $link === null ? [] : ['id' => $id];

        return new Page($link === null ? 'Eigener Verweis' : $link['title'], [
            Block::form(self::MENU . '/verweis', [
                Field::hidden('id', $id),
                Field::text('title', 'Name', $c->old('title', $link['title'] ?? ''), ['required' => true, 'max' => 60]),
                Field::text('route', 'Adresse', $c->old('route', $link['route'] ?? ''), ['required' => true, 'max' => 500, 'placeholder' => 'https://wiki.example.org', 'help' => 'Eine Webadresse oder eine Seite dieses Staates, zum Beispiel register.']),
                Field::select('group', 'Bereich im Menü', $this->groups($c), $c->old('group', $link['group'] ?? 'start')),
                Field::radio('public', 'Wer sieht ihn?', ['1' => 'Alle, auch Besucher', '0' => 'Nur Angemeldete'], (string)$c->old('public', ($link['public'] ?? true) ? '1' : '0'), ['required' => true]),
            ], 'Speichern', ['id' => 'verweis', 'cancel' => self::MENU, 'params' => $params]),
            ...($link === null ? [] : [Block::form(self::MENU . '/verweis', [Field::hidden('id', $id)], 'Verweis löschen', ['id' => 'loeschen', 'style' => 'danger', 'confirm' => 'Diesen Verweis löschen?', 'params' => $params])]),
        ], '', [], ['verwaltung/auftritt' => 'Auftritt', self::MENU => 'Menü']);
    }
}
