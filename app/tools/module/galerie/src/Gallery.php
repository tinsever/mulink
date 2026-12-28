<?php

declare(strict_types=1);

namespace MuLink\Standalone\Gallery;

use MuLink\Modules\Module;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;

/** Alle Bausteine auf einen Blick, mit erfundenen Inhalten. */
final class Gallery extends Module
{
    public function boot(): void
    {
        $ui = $this->node->ui();
        foreach (['' => $this->blocks(...), '/formulare' => $this->forms(...), '/dokumente' => $this->documents(...), '/diagramme' => $this->charts(...)] as $path => $handler) {
            $ui->route('entwicklung/galerie' . $path, $handler, ['module' => 'galerie', 'nav' => 'galerie', 'public' => true]);
        }
        $ui->nav('admin', 'galerie', 'Bausteine', 'entwicklung/galerie', ['icon' => 'shapes', 'sort' => 100, 'module' => 'galerie', 'public' => true, 'count' => static fn (): int => 3]);
    }

    private function tabs(string $active): Block
    {
        return Block::tabs(\array_map(static fn (string $title, string $path): array => ['title' => $title, 'route' => 'entwicklung/galerie' . $path, 'active' => $active === $path, 'count' => $path === '/formulare' ? 12 : 0], ['Bausteine', 'Formulare', 'Dokumente', 'Diagramme'], ['', '/formulare', '/dokumente', '/diagramme']));
    }

    private function blocks(Context $c): Page
    {
        $now = $this->node->clock->now();
        $figure = $c->figure();

        return new Page('Bausteine der Oberfläche', [
            $this->tabs(''),
            Block::notice('Der Entwurf ist gespeichert. Du findest ihn unter **Vorgänge**.'), Block::notice('Die Verbindung mit Tyrheim steht.', 'success', new Button('Partner ansehen', 'verwaltung/partner')),
            Block::notice('Die Frist endet morgen um 18:00 Uhr.', 'warning'), Block::notice('Bitte gib einen Betrag an.', 'danger'),
            Block::tiles([['label' => 'Offene Vorgänge', 'value' => '12', 'note' => '3 warten auf dich', 'route' => 'vorgaenge', 'tone' => 'warning'], ['label' => 'Einwohner', 'value' => '1.284'], ['label' => 'Staatskasse', 'value' => '48.250,00 TAL', 'tone' => 'success'], ['label' => 'Gescheiterte Nachrichten', 'value' => '2', 'tone' => 'danger']]),
            Block::section('Tabelle', [Block::table(['name' => 'Bezeichnung', 'state' => 'Stand', 'date' => 'Datum', 'amount:num' => 'Betrag', 'action' => ''], [
                ['_route' => 'vorgaenge', 'name' => Inline::stack('Antrag auf Staatsbürgerschaft', 'NAV-2026-0117'), 'state' => Inline::badge('In Arbeit', 'info'), 'date' => Inline::time($now), 'amount' => '120,00 TAL', 'action' => Inline::post('Übernehmen', 'entwicklung/galerie')],
                ['_route' => 'vorgaenge', 'name' => Inline::stack('Handelsabkommen über Salz und Fisch', 'NAV-2026-0116'), 'state' => Inline::badge('Angenommen', 'success'), 'date' => Inline::time($now - 86400), 'amount' => '24.800,00 TAL', 'action' => Inline::post('Löschen', 'entwicklung/galerie', [], 'danger', 'Wirklich löschen?')],
                ['_route' => 'vorgaenge', 'name' => Inline::stack('Beschwerde', 'NAV-2026-0115'), 'state' => Inline::badge('Abgelehnt', 'danger'), 'date' => Inline::time($now - 900000), 'amount' => '', 'action' => ''],
                ['_strong' => true, 'name' => 'Summe', 'amount' => '24.920,00 TAL'],
            ], 'Leer', 'Vorgänge im Dezember')], 'Auf schmalen Bildschirmen wird jede Zeile zu einer Karte.', [new Button('Filtern', 'vorgaenge', [], 'filter'), new Button('Neu', 'vorgaenge', [], 'plus', true)]),
            Block::section('Liste', [Block::items([
                ['title' => 'Note der Kanzlei von Tyrheim', 'text' => 'Wir bestätigen den Eingang Ihres Schreibens und schlagen den 14. März als Termin für die Unterzeichnung vor.', 'meta' => [Inline::time($now), 'Verbalnote', Inline::badge('Neu', 'info')], 'route' => 'post', 'unread' => true, 'entity' => $figure],
                ['title' => 'Einladung zum Hafenfest', 'meta' => [Inline::time($now - 500000), 'Einladung'], 'route' => 'post', 'entity' => $figure, 'actions' => [Inline::post('Zusagen', 'entwicklung/galerie'), Inline::post('Absagen', 'entwicklung/galerie')]],
                ['title' => 'Ohne Bild und Verweis', 'text' => 'Kurzer Text.', 'meta' => [Inline::muted('Entwurf')]],
            ])]),
            Block::section('Angaben und Text', [
                Block::facts(['Name' => 'Republik Navaria', 'Kürzel' => Inline::code('navaria'), 'Gegründet' => Inline::time('2019-05-01'), 'Webseite' => Inline::link('navaria.example', 'https://navaria.example', [], true), 'Vertretung' => $figure === null ? '' : Inline::entity($figure), 'Stand' => Inline::row(Inline::badge('Aktiv', 'success'), Inline::badge('Geprüft'))]),
                Block::text("Ein Absatz mit **wichtigem Text** und einem Verweis auf https://navaria.example.\n\n- Erstens\n- Zweitens\n\n1. Schritt eins\n2. Schritt zwei"),
            ]),
            Block::columns([
                [Block::section('Verlauf', [Block::timeline([
                    ['title' => 'Antrag eingereicht', 'meta' => ['Elin Vask', Inline::time($now - 400000)], 'tone' => 'info'], ['title' => 'Rückfrage der Behörde', 'meta' => ['Amt für Bürgerdienste', Inline::time($now - 300000)], 'tone' => 'warning', 'blocks' => [Block::text('Bitte reichen Sie den Nachweis über Ihren Wohnsitz nach.')]],
                    ['title' => 'Genehmigt', 'meta' => ['Amt für Bürgerdienste', Inline::time($now)], 'tone' => 'success'], ['title' => 'Bekannt gemacht', 'meta' => [Inline::time($now)]],
                ])])],
                [Block::section('Änderungen', [Block::diff("Artikel 1\nDie Hauptstadt ist Alvenport.\nArtikel 2", "Artikel 1\nDie Hauptstadt ist Neu-Alvenport.\nArtikel 2\nArtikel 3")]), Block::details('Weitere Angaben', [Block::text('Eingeklappter Inhalt.')]), Block::copy('Zugangsschlüssel', 'mulink_9f3kd02mfa83nd92mfla0', 'Du siehst ihn nur jetzt.')],
            ]),
            Block::section('Leer', [Block::items([], 'Noch keine Post.')]),
            Block::pages(2, 7, 'entwicklung/galerie'), Block::buttons([new Button('Hauptaktion', '', [], 'check', true), new Button('Nebenaktion', '', [], 'pen'), new Button('Ohne Zeichen', '')]),
        ], 'Hier lässt sich jede Änderung an Farben, Schrift und Abständen prüfen.', [new Button('Schreiben', 'post/neu', [], 'pen', true), new Button('Verbinden', 'verwaltung/partner', [], 'link')], ['' => 'Übersicht', 'verwaltung' => 'Technik'], Inline::badge('Entwicklung', 'info'));
    }

    private function forms(Context $c): Page
    {
        if ($c->isPost('alle')) {
            throw new UserError('Der Betreff fehlt.', 'subject');
        }

        return new Page('Formulare', [
            $this->tabs('/formulare'),
            Block::form('entwicklung/galerie/formulare', [Field::make('search', 'q', 'Suche', ''), Field::select('stand', 'Stand', ['' => 'Alle', 'offen' => 'Offen', 'zu' => 'Abgeschlossen'])], 'Suchen', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::form('entwicklung/galerie/formulare', [
                Field::text('subject', 'Betreff', $c->old('subject'), ['required' => true, 'help' => 'Kurz und aussagekräftig.', 'placeholder' => 'Antrag auf Überflug']), Field::textarea('body', 'Text', "Sehr geehrte Damen und Herren,\n", ['rows' => 5]),
                Field::entity('to', 'Empfänger', '', ['required' => true]), Field::select('type', 'Art', ['Post' => ['note' => 'Verbalnote', 'brief' => 'Brief'], 'Amtlich' => ['bescheid' => 'Bescheid']], 'brief'),
                Field::radio('way', 'Zustellung', ['now' => ['Sofort', 'Geht hinaus, sobald du absendest.'], 'later' => ['Später', 'Bleibt als Entwurf liegen.']], 'now', ['required' => true]), Field::radio('answer', 'Antwort', ['ja' => 'Erwünscht', 'nein' => 'Nicht nötig'], 'ja'),
                Field::checks('copies', 'In Kopie an', ['a' => 'Kanzlei', 'b' => 'Archiv', 'c' => 'Presseamt'], ['b']), Field::checkbox('secret', 'Vertraulich behandeln', true, ['help' => 'Nur Empfänger sehen den Text.']),
                Block::fieldset('Termin und Kosten', [Field::make('date', 'date', 'Datum', '2026-12-28'), Field::make('datetime', 'when', 'Beginn', '2026-12-28T18:30'), Field::make('number', 'count', 'Anzahl', '3', ['min' => 1]), Field::make('money', 'fee', 'Gebühr', ['amount' => '120.00', 'currency' => 'TAL'])], 'Diese Angaben stehen im Bescheid.'),
                Field::make('rows', 'items', 'Positionen', [['good' => 'Salz', 'amount' => '20'], ['good' => 'Fisch', 'amount' => '5']], ['fields' => [Field::text('good', 'Ware'), Field::make('number', 'amount', 'Menge'), Field::select('unit', 'Einheit', ['t' => 'Tonnen', 'kg' => 'Kilogramm'])]]),
                Field::make('color', 'color', 'Farbe', '#1d5c63'), Field::file('file', 'Anhang', ['help' => 'PDF oder Bild bis 2 MB.']), Field::make('password', 'pw', 'Kennwort', null, []), Field::make('static', 's', 'Absender', Inline::code('kanzlei@navaria.example')),
                Block::fieldset('Weitere Angaben', [Field::text('ref', 'Aktenzeichen')], '', true),
            ], 'Absenden', ['id' => 'alle', 'cancel' => 'entwicklung/galerie', 'secondary' => [['Als Entwurf speichern', 'draft', '1']]]),
        ]);
    }

    private function documents(Context $c): Page
    {
        return new Page('Dokumente und Ausweise', [
            $this->tabs('/dokumente'),
            Block::document('Reisepass', 'Republik Navaria', 'Elin Vask', ['Nummer' => 'NAV-P-004711', 'Geboren' => '14.03.1994', 'Staatsangehörigkeit' => 'Navaria', 'Gültig bis' => '31.12.2030'], 'Gültig', 'success', 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='),
            Block::document('Gewerbeschein', 'Amt für Wirtschaft', 'Alvenport Reederei', ['Nummer' => 'GEW-22', 'Tätigkeit' => 'Seefracht'], 'Widerrufen', 'danger'),
            Block::section('Freundschaftsvertrag', [Block::text("# Vertrag über Freundschaft und Handel\n\nDie Republik Navaria und das Königreich Tyrheim schließen den folgenden Vertrag.\n\n## Artikel 1\n\nBeide Seiten erkennen einander an und richten Vertretungen ein.\n\n## Artikel 2\n\n1. Waren aus dem Partnerland sind zollfrei.\n2. Ausgenommen sind:\n\n- Waffen\n- lebende Tiere", true)]),
        ]);
    }

    private function charts(Context $c): Page
    {
        $points = [];
        foreach (['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'] as $i => $month) {
            $points[] = ['x' => $month, 'y' => 100 + 18 * \sin($i / 1.7) + $i * 2, 'y2' => 98 + $i * 1.4];
        }

        return new Page('Diagramme', [
            $this->tabs('/diagramme'),
            Block::chart($points, ['title' => 'Wechselkurs des Talers', 'unit' => 'KRO', 'label' => 'Taler', 'label2' => 'Vorjahr']),
            Block::chart(\array_map(static fn (array $p): array => ['x' => $p['x'], 'y' => ($p['y'] - 110) * 12], $points), ['title' => 'Handelsbilanz', 'unit' => 'TAL', 'type' => 'bar']),
        ]);
    }
}
