<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Ui\Block;

/** Karteikarten der Seiten rund um den Server. */
final class ServerTabs
{
    private const TABS = ['' => 'Betrieb', 'mail' => 'E-Mail', 'sicherungen' => 'Sicherungsplan', 'aktualisierung' => 'Aktualisierung', 'selbsttest' => 'Selbsttest'];

    public static function block(string $active): Block
    {
        $tabs = [];
        foreach (self::TABS as $key => $title) {
            $tabs[] = ['title' => $title, 'route' => 'verwaltung/server' . ($key === '' ? '' : '/' . $key), 'active' => $active === $key];
        }

        return Block::tabs($tabs);
    }
}
