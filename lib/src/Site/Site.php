<?php

declare(strict_types=1);

namespace MuLink\Site;

use MuLink\Node;

/** Was ein Staat an seinem Auftritt selbst bestimmt: Startseite, eigene Seiten und Menü. Das Aussehen gehört der Umgebung. */
final class Site
{
    public readonly Files $files;

    public readonly Pages $pages;

    public readonly Home $home;

    public readonly Menu $menu;

    /** @var list<array{title: string, route: string}> Karteikarten der Einstellungen */
    private array $tabs = [['title' => 'Startseite', 'route' => 'verwaltung/startseite'], ['title' => 'Menü', 'route' => 'verwaltung/menue'], ['title' => 'Eigene Seiten', 'route' => 'verwaltung/seiten']];

    public function __construct(Node $node)
    {
        $this->files = new Files($node);
        $this->pages = new Pages($node);
        $this->home = new Home($node, $this->files);
        $this->menu = new Menu($node, $this->pages);
    }

    /** Die Umgebung stellt eine eigene Seite zum Auftritt voran, etwa für das Aussehen. */
    public function addTab(string $title, string $route): void
    {
        \array_unshift($this->tabs, \compact('title', 'route'));
    }

    /** @return list<array{title: string, route: string}> */
    public function tabs(): array
    {
        return $this->tabs;
    }
}
