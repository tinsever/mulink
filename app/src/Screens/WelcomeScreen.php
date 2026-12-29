<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Standalone\Maintenance\SelfTest;
use MuLink\Standalone\Ui\Frame;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Letzte Handgriffe nach der Einrichtung. */
final class WelcomeScreen extends Screen
{
    private const ROUTE = 'verwaltung/server/start';

    public function register(Ui $ui): void
    {
        $ui->route(self::ROUTE, $this->show(...), ['operator' => true, 'nav' => 'server']);
    }

    private function show(Context $c): Page|Response
    {
        $wellKnown = $this->app->wellKnown();
        if ($c->isPost('datei')) {
            return SelfTestScreen::reportFile($c, $wellKnown->install(), self::ROUTE);
        }
        $test = new SelfTest($this->app);
        // Der Cronjob steht gleich darunter als eigener Punkt.
        $findings = \array_values(\array_filter($test->run(), static fn (array $f): bool => \in_array($f['tone'], ['danger', 'warning'], true) && $f['title'] !== 'Der Cronjob fehlt'));
        Frame::$probes = $test->probes();
        $missing = $wellKnown->needsFile() && \array_filter($findings, static fn (array $f): bool => \str_starts_with($f['title'], 'Andere Staaten')) !== [];

        return new Page('Dein Server', [
            Block::facts(['Adresse' => Inline::code($c->state->address)]),
            Block::section('Selbsttest', [
                $findings === [] ? Block::notice($test->probes() === [] ? 'Dein Staat ist von außen erreichbar, und die Daten sind geschützt.' : 'Auf dem Server ist alles in Ordnung.', 'success') : SelfTestScreen::findings($findings),
                ...($missing ? SelfTestScreen::wellKnownHelp($wellKnown->url(), $wellKnown->file(), $wellKnown->redirectRule(), 'verwaltung/server/mulink.json', self::ROUTE) : []),
                Block::buttons([new Button('Noch einmal prüfen', self::ROUTE, [], 'rotate')]),
            ]),
            Block::section('Cronjob einrichten', SettingsScreen::cronHelp($this->app), 'Er stellt Nachrichten zu, prüft Fristen und legt Sicherungen an. Ohne ihn geschieht das nur, wenn jemand Seiten aufruft.'),
            Block::section('Wie es weitergeht', [Block::items($this->app->node()->extent()->isPlain($c->state) ? [
                ['title' => 'Mitglieder einladen', 'text' => 'Mit einem Link zum Registrieren.', 'route' => 'verwaltung/konten/einladungen'],
                ['title' => 'Partnerländer und Bausteine', 'text' => 'Verbinden, einschalten, ausschalten.', 'route' => 'einstellungen'],
                ['title' => 'Profil ergänzen', 'text' => 'Flagge, Farbe und eine Beschreibung.', 'route' => 'verwaltung/staat'],
            ] : [
                ['title' => 'Eine Figur anlegen', 'text' => 'Mit ihr handelst du im Spiel.', 'route' => 'figuren/neu'],
                ['title' => 'Verwaltung aufbauen', 'text' => 'Behörden, Ämter und Leistungen in einem Schritt.', 'route' => 'behoerden/aufbauen'],
                ['title' => 'Personen einladen', 'text' => 'Mitspieler bekommen einen Link zum Registrieren.', 'route' => 'verwaltung/konten/einladungen'],
                ['title' => 'Neue Mitspieler begrüßen', 'text' => 'Der Willkommenstext steht bei neuen Figuren auf der Übersicht.', 'route' => 'figuren/willkommen'],
                ['title' => 'Mit einem Staat verbinden', 'text' => 'Dafür reicht seine Adresse.', 'route' => 'verwaltung/partner'],
                ['title' => 'Staatsprofil ergänzen', 'text' => 'Flagge, Wahlspruch und Kontakt.', 'route' => 'verwaltung/staat'],
            ])]),
        ], '', [new Button('Zur Übersicht', '', [], 'house', true)]);
    }
}
