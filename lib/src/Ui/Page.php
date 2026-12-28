<?php

declare(strict_types=1);

namespace MuLink\Ui;

use MuLink\Support\Readable;

/**
 * Eine fertige Seite, bevor sie dargestellt wird.
 */
final class Page
{
    public string $title;

    public readonly string $intro;

    /** Hinweis aus der vorigen Aktion. @var array{text: string, tone: string}|null */
    public ?array $flash = null;

    /** Schlüssel des Menüpunkts */
    public string $nav = '';

    public int $status = 200;

    /** Feeds, auf die der Kopf der Seite verweist. @var list<array{title: string, type: string, url: string}> */
    public array $feeds = [];

    /** Zu welcher Anfrage die Seite gehört. Der Renderer braucht sie für Adressen und Fehlermeldungen. */
    public ?Context $context = null;

    /**
     * @param list<Block> $blocks
     * @param list<Button> $actions
     * @param array<string, string> $breadcrumbs Route → Titel
     */
    public function __construct(
        string $title,
        public array $blocks,
        string $intro = '',
        public array $actions = [],
        public array $breadcrumbs = [],
        public readonly string|Inline|null $badge = null,
    ) {
        // Das Forum setzt beides ohne unseren Renderer in seine Vorlagen.
        $this->title = Readable::text($title);
        $this->intro = Readable::text($intro);
    }
}
