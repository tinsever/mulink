<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

use MuLink\Federation\State;
use MuLink\Standalone\Accounts\WebSession;
use MuLink\Standalone\App;
use MuLink\Support\Readable;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Screens\CaseScreen;
use MuLink\Version;

/**
 * Rahmen aller Seiten: Kopf, Menü, Figur, Konto. Das HTML ist für alle Vorlagen gleich.
 */
final class Frame
{
    /** Seiten ohne Menü, etwa die Anmeldung. */
    private const NARROW = '#^(anmelden|registrieren|einladung|kennwort|bestaetigen|notzugang)(/|$)#';

    /** Cookie des Notausgangs: Dieser Browser zeigt kein eigenes CSS. */
    public const PLAIN = 'mulink_schlicht';

    /** @var list<array{url: string, label: string, expect: string, absent: bool}> Prüfungen, die der Browser übernimmt */
    public static array $probes = [];

    private readonly StandaloneRenderer $renderer;

    public function __construct(private readonly App $app, private readonly WebSession $session)
    {
        $this->renderer = new StandaloneRenderer(self::asset($app, 'icons.svg'));
    }

    /** Adresse einer Datei mit einer Kennung, die sich bei jeder Änderung ändert. */
    public static function asset(App $app, string $file): string
    {
        $path = $app->paths->root . '/assets/' . $file;
        if (!\is_file($path)) {
            // Im Quelltext kommen die Dateien der Bibliothek über index.php.
            return self::base($app) . '/index.php?datei=' . $file . '&v=' . (int)@\filemtime($app->paths->library . '/resources/ui/' . $file);
        }

        return self::base($app) . '/assets/' . $file . '?v=' . \substr(\md5(Version::NUMBER . \filemtime($path) . \filesize($path)), 0, 8);
    }

    public static function base(App $app): string
    {
        return $app->config->url() === '' ? \MuLink\Standalone\Http\Plain::base() : (string)\parse_url($app->config->url(), \PHP_URL_PATH);
    }

    private static function e(string|int|null $text): string
    {
        return \htmlspecialchars(Readable::text((string)$text), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    private function icon(string $name, string $class = ''): string
    {
        return Icons::svg($name, self::asset($this->app, 'icons.svg'), $class);
    }

    /** @param array<string, string|int> $params */
    private function url(Page $page, string $route, array $params = []): string
    {
        return self::e($page->context->url($route, $params));
    }

    /** @param array<string, string> $fields */
    private function post(Page $page, string $route, array $fields, string $button): string
    {
        $html = '<form method="post" action="' . $this->url($page, $route) . '"><input type="hidden" name="' . $this->session->csrfField() . '" value="' . self::e($this->session->csrfToken()) . '">';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }

        return $html . $button . '</form>';
    }

    /** Kopf der HTML-Seite, auch für die Einrichtung. */
    public static function head(App $app, Design $design, string $title, string $name, string $icon, string $nonce, string $extra = '', bool $withOwnCss = false): string
    {
        $theme = $design->scheme();
        $link = static fn (string $url): string => '<link rel="stylesheet" href="' . self::e($url) . '">';
        $css = \implode('', \array_map(static fn (string $file): string => $link(self::asset($app, $file)), ['mu.css', 'app.css', $design->stylesheet()]));
        $own = $withOwnCss ? \implode('', \array_map($link, $design->ownStylesheets())) : '';
        $preload = $design->preload();

        return '<!doctype html><html lang="de" data-theme="' . $theme . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . self::e($title) . '</title>'
            . '<meta name="color-scheme" content="' . ($theme === 'auto' ? 'light dark' : $theme) . '">' . $extra . '<link rel="icon" href="' . self::e($icon) . '">'
            . ($preload === '' ? '' : '<link rel="preload" href="' . self::e($preload) . '" as="font" type="font/woff2" crossorigin>')
            . $css . '<style nonce="' . $nonce . '">' . $design->style($name) . '</style>' . $own
            . '<script src="' . self::e(self::asset($app, 'mu.js')) . '" defer></script><script src="' . self::e(self::asset($app, 'app.js')) . '" defer></script></head>';
    }

    public function render(Page $page, string $nonce): string
    {
        $context = $page->context ?? throw new \LogicException('Die Seite hat keinen Bezug zur Anfrage.');
        $state = $context->state;
        $draft = $this->session->isOperator() ? (new DesignStore($this->app))->draft($state, $this->session->accountId()) : null;
        $design = Design::of($this->app, $state, $draft);
        // Wer das Aussehen ändert, braucht eine Seite, die kein eigenes CSS verstellt.
        $editing = $this->session->isOperator() && \str_starts_with($context->route, 'verwaltung/aussehen');
        $plain = ($_COOKIE[self::PLAIN] ?? '') === '1';
        $content = $this->renderer->content($page);
        $home = $context->route === '';
        // Besucher sehen auf der Startseite den Staat, Angemeldete ihre Arbeit.
        $front = $home && $context->session->accountId() === null;
        $heading = $home && !$front ? 'Übersicht' : $page->title;
        $lead = $home && !$front ? $this->lead($page) : [$page->title, $page->intro];
        $error = ($page->flash['tone'] ?? '') === 'danger';
        $title = ($error ? 'Fehler: ' : '') . ($front || $heading === $state->name ? $state->name : $heading . ' · ' . $state->name);
        $narrow = \preg_match(self::NARROW, $context->route) === 1;
        $robots = $context->session->accountId() !== null || $narrow || $page->status !== 200 ? '<meta name="robots" content="noindex">' : '<meta name="description" content="' . self::e(\mb_strimwidth((string)\preg_replace('/\s+/u', ' ', $state->text('description')), 0, 160, '…')) . '">';
        $feeds = \implode('', \array_map(static fn (array $f): string => '<link rel="alternate" type="' . self::e($f['type']) . '" title="' . self::e($f['title']) . '" href="' . self::e($f['url']) . '">', $page->feeds));
        $html = self::head($this->app, $design, $title, $state->name, Emblem::icon($this->app, $state), $nonce, $robots . $feeds, !$editing && !$plain);
        $html .= '<body class="app' . ($narrow ? ' app-narrow' : '') . ($front ? ' app-front' : ($home ? ' app-home' : '')) . '"' . $design->attributes() . '><a class="app-skip" href="#inhalt">Zum Inhalt springen</a>';
        $html .= $this->header($page, $state, $design, $narrow);
        $html .= '<div class="app-body">' . ($narrow ? '' : $this->navigation($page, $design)) . '<main id="inhalt" class="app-main" tabindex="-1">' . ($front ? $this->hero($page, $state, $design) : '') . ($narrow ? '' : $this->banner($design, $front))
            . '<div class="app-content">' . ($front ? '' : $this->heading($page, $lead[0], $lead[1], $content)) . $this->maintenance($page) . ($page->flash === null ? '' : $this->flash($page->flash))
            . $content . $this->probes() . '</div></main></div>';

        return $html . $this->footer($page, $state) . $this->bar($page, $draft !== null, $plain) . '</body></html>';
    }

    private function header(Page $page, State $state, Design $design, bool $narrow): string
    {
        $html = '<header class="app-head"><div class="app-head-inner">';
        if (!$narrow) {
            $html .= '<button type="button" class="app-menu-button" popovertarget="menue">' . $this->icon('bars') . '<span>Menü</span></button>';
        }
        $html .= '<a class="app-brand" href="' . $this->url($page, '') . '">' . ($this->logo($design, $state) ?: Emblem::html($this->app, $state) . Wordmark::html($state->name)) . '</a>';
        $figure = $narrow ? '' : $this->figure($page);

        return $html . '<div class="app-tools">' . $this->states($page) . $this->tools($page, $design, $narrow) . '</div>' . ($figure === '' ? '' : '<div class="app-acting">' . $figure . '</div>') . '</div></header>';
    }

    private function tools(Page $page, Design $design, bool $narrow): string
    {
        // Die Vorschau für Besucher hat keinen angemeldeten Bezug.
        $account = $page->context->session->accountId() === null ? null : $this->session->account();
        if ($account === null) {
            if ($narrow) {
                return '';
            }
            $guest = $page->context->guest();

            return ($guest === null ? '' : '<span class="app-guest">' . self::e($guest['name'] ?? '') . '</span>') . '<a class="app-tool" href="' . self::e($this->session->loginUrl($page->context->url($page->context->route))) . '">' . $this->icon('right-to-bracket') . '<span>Anmelden</span></a>';
        }
        $unread = $this->app->node()->notifications()->unread($account->id);
        $count = $unread > 99 ? '99+' : (string)$unread;
        $label = $unread === 0 ? 'Mitteilungen' : "Mitteilungen, {$count} ungelesen";
        $html = '<a class="app-tool app-bell" href="' . $this->url($page, 'mitteilungen') . '" aria-label="' . $label . '" title="Mitteilungen"' . ($page->nav === 'mitteilungen' ? ' aria-current="page"' : '') . '>' . $this->icon('bell') . ($unread === 0 ? '' : '<span class="app-dot" aria-hidden="true">' . $count . '</span>') . '</a>';
        $role = $account->isOperator ? 'Betreiber' : ($this->session->isGameMaster($page->context->state->id) ? 'Spielleitung' : 'Spielkonto');
        $html .= '<details class="app-drop" data-app-drop><summary class="app-tool" title="Konto">' . $this->icon('circle-user') . '<span class="app-tool-name">' . self::e($account->name) . '</span>' . $this->icon('chevron-down', 'app-chevron') . '</summary><div class="app-drop-panel">'
            . '<p class="app-drop-head"><strong>' . self::e($account->name) . '</strong><span>' . $role . '</span></p><ul><li><a href="' . $this->url($page, 'konto') . '">' . $this->icon('gear') . 'Mein Konto</a></li></ul>' . ($design->choices['scheme'] === 'auto' ? $this->themes($page) : '')
            . $this->post($page, 'abmelden', [], '<button type="submit" class="app-drop-button">' . $this->icon('right-from-bracket') . 'Abmelden</button>') . '</div></details>';

        return $html;
    }

    private function themes(Page $page): string
    {
        $current = $_COOKIE['mulink_ansicht'] ?? '';
        $buttons = '';
        foreach (['auto' => ['Automatisch', 'circle-half-stroke'], 'light' => ['Hell', 'sun'], 'dark' => ['Dunkel', 'moon']] as $value => [$title, $icon]) {
            $active = $current === $value || ($value === 'auto' && !\in_array($current, ['light', 'dark'], true));
            $buttons .= '<button type="submit" name="ansicht" value="' . $value . '" aria-pressed="' . ($active ? 'true' : 'false') . '" title="' . $title . '">' . $this->icon($icon) . '<span class="mu-visually-hidden">' . $title . '</span></button>';
        }

        return $this->post($page, 'darstellung', ['back' => $page->context->route], '<div class="app-themes" role="group" aria-label="Darstellung" data-app-themes data-app-cookie-path="' . self::e(self::base($this->app)) . '/">' . $buttons . '</div>');
    }

    private function states(Page $page): string
    {
        $states = $this->app->node()->states()->all();
        if (\count($states) < 2) {
            return '';
        }
        $html = '<details class="app-drop app-states" data-app-drop><summary class="app-tool">' . $this->icon('flag') . '<span class="app-tool-name">Staaten</span>' . $this->icon('chevron-down', 'app-chevron') . '</summary><div class="app-drop-panel"><ul>';
        foreach ($states as $state) {
            $html .= '<li><a href="' . self::e($this->app->addresses()->page('', $state)) . '"' . ($state->id === $page->context->state->id ? ' aria-current="true"' : '') . '>' . (Emblem::html($this->app, $state) ?: '<span class="app-emblem-none"></span>') . '<span>' . self::e($state->name) . '</span></a></li>';
        }

        return $html . '</ul></div></details>';
    }

    /**
     * Das Menü hat drei Teile: was man täglich braucht, offen und ganz oben, die Bereiche des Spiels zum Aufklappen
     * und davon getrennt die Technik für Betreiber. Mitteilungen stehen als Glocke im Kopf.
     */
    private function navigation(Page $page, Design $design): string
    {
        $daily = $areas = $titles = $more = $technical = [];
        foreach ($this->app->node()->ui()->menu($page->context) as $group) {
            foreach ($group['items'] as $item) {
                if ($item['key'] === 'mitteilungen') {
                    continue;
                }
                match (true) {
                    $group['key'] === 'admin' => $technical[] = $item,
                    $item['key'] === 'start', $group['key'] === 'personal' => $daily[] = $item,
                    $group['key'] === 'start' => $more[] = $item,
                    default => $areas[$group['key']][] = $item,
                };
            }
            $titles[$group['key']] = $group['title'];
        }
        // Wenige Punkte, etwa für Besucher, brauchen keine Bereiche.
        if (\array_sum(\array_map(\count(...), $areas)) + \count($daily) <= 7) {
            $daily = \array_merge($daily, ...\array_values($areas));
            $areas = [];
        }
        $html = '<nav class="app-nav" id="menue" popover aria-label="Hauptmenü" data-app-cookie-path="' . self::e(self::base($this->app)) . '/"><div class="app-nav-head"><span>Menü</span><button type="button" class="app-tool" popovertarget="menue" popovertargetaction="hide" autofocus>' . $this->icon('xmark') . '<span class="mu-visually-hidden">Menü schließen</span></button></div>';
        $html .= '<ul class="app-nav-flat app-nav-daily">' . $this->items($page, $daily) . '</ul>';
        foreach ($areas as $key => $items) {
            $html .= \count($items) === 1 ? '<ul class="app-nav-flat">' . $this->items($page, $items) . '</ul>' : $this->area($page, $design, $key, $titles[$key], $items);
        }
        $html .= $more === [] ? '' : '<ul class="app-nav-flat app-nav-more">' . $this->items($page, $more) . '</ul>';

        return $html . ($technical === [] ? '' : $this->area($page, $design, 'admin', 'Technik', $technical)) . '</nav>';
    }

    /** @param list<array<string, mixed>> $items */
    private function area(Page $page, Design $design, string $key, string $title, array $items): string
    {
        $current = \in_array($page->nav, \array_column($items, 'key'), true);
        // In der Spalte bleiben Bereiche offen, die jemand geöffnet hat. In der Zeile sind es Aufklappmenüs, immer nur eines.
        $open = $design->menu === 'side' && ($current || \in_array($key, \explode(',', \is_string($_COOKIE['mulink_menue'] ?? null) ? $_COOKIE['mulink_menue'] : ''), true));

        return '<details class="app-nav-area' . ($key === 'admin' ? ' app-nav-technical' : '') . ($current ? ' app-nav-current' : '') . '" data-app-area="' . self::e($key) . '"' . ($design->menu === 'top' ? ' name="menue" data-app-drop' : '') . ($open ? ' open' : '') . '><summary>'
            . ($key === 'admin' ? $this->icon('gear') : '') . '<span>' . self::e($title) . '</span>' . self::count((int)\array_sum(\array_column($items, 'count'))) . $this->icon('chevron-down', 'app-chevron') . '</summary><ul>' . $this->items($page, $items) . '</ul></details>';
    }

    /** @param list<array<string, mixed>> $items */
    private function items(Page $page, array $items): string
    {
        $html = '';
        foreach ($items as $item) {
            $html .= '<li><a href="' . $this->url($page, $item['route']) . '"' . ($item['key'] === $page->nav ? ' aria-current="page"' : '') . '>' . $this->icon((string)($item['icon'] ?? 'circle-dot')) . '<span>' . self::e($item['title']) . '</span>' . self::count((int)$item['count']) . '</a></li>';
        }

        return $html;
    }

    private static function count(int $count): string
    {
        return $count > 0 ? '<span class="app-count">' . ($count > 99 ? '99+' : $count) . '<span class="mu-visually-hidden"> offen</span></span>' : '';
    }

    /** Die Figur, mit der man gerade handelt, und der Wechsel zu einer anderen. */
    private function figure(Page $page): string
    {
        $c = $page->context;
        if ($c->session->accountId() === null) {
            return '';
        }
        if (!$this->app->node()->members()->showsFigure($c->state, $c->figures())) {
            return '';
        }
        $figure = $c->figure();
        if ($figure === null) {
            return $c->session->mayCreateFigures() ? '<a class="app-figure app-figure-empty" href="' . $this->url($page, 'figuren/neu') . '">' . $this->icon('user-plus') . '<span>Figur anlegen</span></a>' : '';
        }
        $offices = $this->app->node()->authority()->officesOf($figure->id);
        $sub = $figure->kind === 'player' ? $figure->kindTitle() . ', ' . $figure->address : ($offices === [] ? $figure->address : $offices[0]['title'] . (\count($offices) > 1 ? ' und ' . (\count($offices) - 1) . ' weitere' : ''));
        $html = '<details class="app-figure" data-app-drop><summary>' . $this->renderer->avatar($figure) . '<span class="app-figure-text"><span class="app-figure-label">Du handelst als</span> <span class="app-figure-name">' . self::e($figure->name) . '</span> <span class="app-figure-sub">' . self::e($sub) . '</span></span>' . $this->icon('chevron-down', 'app-chevron') . '</summary><div class="app-drop-panel app-figure-panel">';
        foreach ($c->figures() as $other) {
            if ($other->id !== $figure->id) {
                $html .= $this->post($page, 'figur-wechseln', ['figure' => $other->id, 'back' => $c->route], '<button type="submit" class="app-drop-button">' . $this->renderer->avatar($other) . '<span>' . self::e($other->name . ($other->kind === 'player' ? " ({$other->kindTitle()})" : '')) . '</span></button>');
            }
        }

        return $html . '<a class="app-drop-button" href="' . $this->url($page, 'figuren') . '">' . $this->icon('users') . '<span>Figuren verwalten</span></a></div></details>';
    }

    /** Auftritt des Staates auf der Startseite für Besucher. */
    private function hero(Page $page, State $state, Design $design): string
    {
        $logo = $this->logo($design, $state);

        return '<header class="app-hero"><div class="app-hero-inner">' . ($logo === '' ? Emblem::html($this->app, $state) : '') . '<div class="app-hero-text">' . ($logo === '' ? Wordmark::html($state->name, 'h1') : '<h1 class="app-hero-logo">' . $logo . '</h1>')
            . ($page->intro === '' ? '' : '<p class="app-motto">' . self::e($page->intro) . '</p>') . '</div></div></header>';
    }

    /** Eigenes Logo statt Wappen und Name oder leer. */
    private function logo(Design $design, State $state): string
    {
        $logo = $design->choices['logo'];

        return $logo === null ? '' : '<img class="app-logo' . ($logo['ground'] === '' ? '' : ' app-logo-' . $logo['ground']) . '" src="' . self::e($design->file($logo['id'])) . '" width="' . $logo['width'] . '" height="' . $logo['height'] . '" alt="' . self::e($state->name) . '">';
    }

    /** Kopfbild als eigener Streifen. Darauf steht nie Text, deshalb bleibt alles lesbar. */
    private function banner(Design $design, bool $front): string
    {
        $banner = $design->choices['banner'];

        return $banner === null || (!$front && !$banner['everywhere']) ? '' : '<div class="app-banner app-banner-' . $banner['focus'] . '"><img src="' . self::e($design->file($banner['id'])) . '" width="' . $banner['width'] . '" height="' . $banner['height'] . '" alt="' . self::e($banner['alt']) . '"></div>';
    }

    /** Über der Übersicht steht, was ansteht, und darunter, für wen man handelt. @return array{string, string} */
    private function lead(Page $page): array
    {
        $c = $page->context;
        $figure = $c->figure();
        if ($figure === null) {
            return ['Willkommen', ''];
        }
        $due = CaseScreen::countTodo($c);
        $offices = \array_map(static fn (array $o): string => "{$o['title']} ({$o['principal_name']})", \array_slice($this->app->node()->authority()->officesOf($figure->id), 0, 3));

        return [match ($due) {
            0 => 'Nichts zu erledigen',
            1 => '1 Vorgang wartet auf dich',
            default => "{$due} Vorgänge warten auf dich",
        }, \implode(', ', [$figure->name, ...$offices])];
    }

    private function heading(Page $page, string $title, string $intro, string $content): string
    {
        $html = '';
        if ($page->breadcrumbs !== []) {
            $html .= '<nav class="app-crumbs" aria-label="Pfad"><ol>';
            foreach ($page->breadcrumbs as $route => $crumb) {
                $html .= '<li><a href="' . $this->url($page, (string)$route) . '">' . self::e($crumb) . '</a></li>';
            }
            $html .= '</ol></nav>';
        }
        $actions = \implode('', \array_map($this->renderer->button(...), $page->actions));
        if (\str_contains($content, 'class="mu-credential') || \str_contains($content, 'class="mu-document-text')) {
            $actions .= '<button type="button" class="mu-button" data-app-print hidden>' . $this->icon('print') . '<span>Drucken</span></button>';
        }

        return '<header class="app-title">' . $html . '<div class="app-title-line"><h1>' . self::e($title) . '</h1>' . ($page->badge === null ? '' : $this->renderer->mark($page->badge)) . '</div>'
            . ($intro === '' ? '' : '<p class="app-intro">' . self::e($intro) . '</p>') . ($actions === '' ? '' : '<div class="app-actions">' . $actions . '</div>') . '</header>';
    }

    /** @param array{text: string, tone: string} $flash */
    private function flash(array $flash): string
    {
        return '<div class="app-flash">' . $this->renderer->block(Block::notice($flash['text'], $flash['tone'])) . '</div>';
    }

    private function maintenance(Page $page): string
    {
        if (!$this->session->isOperator() || !(bool)$this->app->options()->get('maintenance') || $page->context->route === 'verwaltung/server') {
            return '';
        }

        return $this->renderer->block(Block::notice('Der Wartungsmodus ist eingeschaltet. Nur Betreiber sehen die Seiten.', 'warning', new Button('Einstellungen', 'verwaltung/server')));
    }

    /** Was der Server über sich selbst nicht prüfen kann, prüft der Browser. */
    private function probes(): string
    {
        if (self::$probes === []) {
            return '';
        }

        return '<section class="mu-section" data-app-probes="' . self::e((string)\json_encode(self::$probes, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)) . '" hidden><header class="mu-section-head"><h2>Prüfung aus deinem Browser</h2></header><ul class="app-probes" role="status"></ul></section>';
    }

    private function footer(Page $page, State $state): string
    {
        $own = $this->app->node()->site()->pages->footer($state->id, $page->context->session->accountId() !== null);
        $links = '';
        foreach ($own as $link) {
            $links .= '<a href="' . $this->url($page, $link['route']) . '">' . self::e($link['title']) . '</a>';
        }
        foreach (['imprint' => ['impressum', 'Impressum'], 'privacy' => ['datenschutz', 'Datenschutz']] as $option => [$route, $title]) {
            $value = $this->app->options()->text($option);
            // Eine eigene Seite des Staates ersetzt die gleichnamige des Servers.
            if ($value !== '' && !\in_array($route, \array_column($own, 'slug'), true)) {
                $links .= '<a href="' . (\preg_match('#^https?://\S+$#', $value) === 1 ? self::e($value) : $this->url($page, $route)) . '">' . $title . '</a>';
            }
        }

        return '<footer class="app-foot"><div class="app-foot-inner"><p class="app-print-only">' . self::e($state->name) . ', ' . self::e($page->context->url($page->context->route)) . '</p><p class="app-foot-text">' . self::e($state->name) . ' ist ein Staat im µLink-Netz.</p>'
            . ($links === '' ? '' : '<p class="app-foot-links">' . $links . '</p>') . '</div></footer>';
    }

    /** Leiste am unteren Rand: Entwurf der Gestaltung oder ausgeschaltetes CSS. */
    private function bar(Page $page, bool $isDraft, bool $plain): string
    {
        $c = $page->context;
        $on = '<a class="mu-button" href="' . self::e(\MuLink\Http\Url::with($c->url($c->route), ['gestaltung' => 'an'])) . '"><span>Wieder einschalten</span></a>';
        if ($isDraft) {
            $back = \str_starts_with($c->route, 'verwaltung/aussehen/entwurf') ? '' : $c->route;
            $links = '<a class="mu-button" href="' . $this->url($page, 'verwaltung/startseite/vorschau') . '"><span>Als Besucher</span></a><a class="mu-button" href="' . $this->url($page, 'verwaltung/aussehen') . '"><span>Weiter gestalten</span></a>';

            return '<aside class="app-bar" aria-label="Entwurf der Gestaltung"><p><strong>' . ($plain ? 'Dein Entwurf ohne eigenes CSS.' : 'Dein Entwurf.') . '</strong> <span>Alle anderen sehen noch die bisherige Gestaltung.</span></p><div class="app-bar-buttons">' . $links . ($plain ? $on : '')
                . $this->post($page, 'verwaltung/aussehen/entwurf', ['was' => 'verwerfen', 'zurueck' => $back], '<button type="submit" class="mu-button">Verwerfen</button>')
                . $this->post($page, 'verwaltung/aussehen/entwurf', ['was' => 'uebernehmen', 'zurueck' => $back], '<button type="submit" class="mu-button mu-primary">Übernehmen</button>') . '</div></aside>';
        }

        return !$plain ? '' : '<aside class="app-bar" aria-label="Notausgang"><p>Dieser Browser zeigt die Seiten ohne eigenes CSS.</p><div class="app-bar-buttons">'
            . ($this->session->isOperator() ? '<a class="mu-button" href="' . $this->url($page, 'verwaltung/aussehen/css') . '"><span>CSS bearbeiten</span></a>' : '') . $on . '</div></aside>';
    }
}
