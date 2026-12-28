<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Standalone\Maintenance\SelfTest;
use MuLink\Standalone\Ui\Frame;
use MuLink\Ui\Block;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Selbsttest, Datei für den Hauptordner und Fehlerprotokoll. */
final class SelfTestScreen extends Screen
{
    private const ROUTE = 'verwaltung/server/selbsttest';
    private const TONES = ['danger' => 'Handeln', 'warning' => 'Bitte ansehen', 'info' => 'Hinweis', 'success' => 'In Ordnung'];

    public function register(Ui $ui): void
    {
        $ui->route(self::ROUTE, $this->show(...), ['operator' => true, 'nav' => 'server']);
        $ui->route('verwaltung/server/mulink.json', $this->file(...), ['operator' => true, 'nav' => 'server']);
    }

    private function show(Context $c): Page|Response
    {
        $wellKnown = $this->app->wellKnown();
        if ($c->isPost('datei')) {
            $result = $wellKnown->install();

            return self::reportFile($c, $result, self::ROUTE);
        }
        if ($c->isPost('adressen')) {
            $this->app->config->save(['rewrite' => SelfTest::detectsRewrite($this->app) === true]);

            return $c->redirect(self::ROUTE, 'Die Adressen der Seiten sind jetzt kürzer.');
        }
        if ($c->isPost('protokoll')) {
            $this->app->log->clear();

            return $c->redirect(self::ROUTE, 'Das Fehlerprotokoll ist geleert.');
        }
        $test = new SelfTest($this->app);
        $findings = $test->run();
        $this->app->options()->set('self_test', ['at' => $this->app->node()->clock->now(), 'open' => \count(\array_filter($findings, static fn (array $f): bool => $f['tone'] === 'danger'))]);
        Frame::$probes = $test->probes();
        $blocks = [ServerTabs::block('selbsttest'), self::findings($findings)];
        if ($this->app->config->get('rewrite') !== true && SelfTest::detectsRewrite($this->app) === true) {
            $blocks[] = Block::section('Kurze Adressen', [Block::form(self::ROUTE, [], 'Kurze Adressen einschalten', ['id' => 'adressen', 'style' => ''])], 'Der Server kann Adressen umschreiben. Aus index.php?r=post wird dann post.');
        }
        if ($wellKnown->needsFile() && ($test->probes() !== [] || \in_array('Andere Staaten finden deinen Staat nicht', \array_column($findings, 'title'), true))) {
            $blocks[] = Block::section('Datei im Hauptordner', self::wellKnownHelp($wellKnown->url(), $wellKnown->file(), $wellKnown->redirectRule(), 'verwaltung/server/mulink.json', self::ROUTE), 'Andere Staaten suchen zuerst im Hauptordner der Domain, dann im Ordner der Anwendung.');
        }
        $entries = $this->app->log->tail();
        $blocks[] = Block::section('Fehlerprotokoll', $entries === [] ? [Block::text('Keine Einträge.')] : [
            Block::copy('Letzte Einträge', \implode("\n\n", $entries), 'Kennwörter und Schlüssel stehen hier nicht. Für eine Anfrage beim Support kannst du den Text kopieren.'), Block::form(self::ROUTE, [], 'Protokoll leeren', ['id' => 'protokoll', 'style' => '']),
        ]);

        return new Page('Server', $blocks);
    }

    /** @param list<array{title: string, tone: string, text: string}> $findings */
    public static function findings(array $findings): Block
    {
        return Block::table(['title' => 'Prüfung', 'state' => 'Ergebnis'], \array_map(static fn (array $f): array => ['title' => Inline::stack(Inline::strong($f['title']), $f['text']), 'state' => Inline::badge(self::TONES[$f['tone']], $f['tone'])], $findings));
    }

    public static function reportFile(Context $c, string $result, string $route): Response
    {
        return match ($result) {
            'written', 'dynamic' => $c->redirect($route, 'Die Datei ist angelegt.'),
            'own' => $c->redirect($route, 'Die Datei liegt jetzt im Ordner der Anwendung. Andere Staaten suchen auch dort.'),
            'foreign' => $c->redirect($route, 'Im Hauptordner antwortet schon eine andere Anwendung.', [], 'warning'),
            default => $c->redirect($route, 'PHP darf im Hauptordner nicht schreiben. Lade die Datei selbst hoch.', [], 'warning'),
        };
    }

    /** @return list<Block> */
    public static function wellKnownHelp(string $url, ?string $file, string $rule, string $download, string $route): array
    {
        return [
            Block::facts(['Adresse' => Inline::code($url), 'Ort auf dem Server' => $file === null ? '' : Inline::code($file)]),
            Block::form($route, [], 'Datei anlegen', ['id' => 'datei', 'style' => '']),
            Block::details('Selbst hochladen', [
                Block::text("1. Lade die Datei mulink.json herunter.\n2. Lege im Hauptordner deiner Domain einen Ordner mit dem Namen .well-known an. Der Punkt am Anfang gehört dazu.\n3. Lade die Datei in diesen Ordner hoch.\n4. Wiederhole das, wenn du Namen, Kürzel, Schlüssel oder Beschreibung deines Staates änderst."),
                Block::buttons([new \MuLink\Ui\Button('mulink.json herunterladen', $download, [], 'download')]),
                Block::copy('Oder diese Zeile in die .htaccess im Hauptordner', $rule, 'Sie leitet die Anfrage weiter und bleibt immer aktuell. Frag bei anderer Serversoftware deinen Anbieter.'),
            ]),
        ];
    }

    private function file(Context $c): Response
    {
        return Response::download($this->app->wellKnown()->content(), 'mulink.json', 'application/json');
    }
}
