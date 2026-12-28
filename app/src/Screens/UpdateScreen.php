<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Standalone\Maintenance\Backups;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;
use MuLink\Version;

/** Neue Version einspielen und zurücknehmen. */
final class UpdateScreen extends Screen
{
    private const ROUTE = 'verwaltung/server/aktualisierung';

    public function register(Ui $ui): void
    {
        $ui->route(self::ROUTE, $this->show(...), ['operator' => true, 'nav' => 'server']);
        $ui->route(self::ROUTE . '/{id}', $this->confirm(...), ['operator' => true, 'nav' => 'server']);
    }

    private function show(Context $c): Page|Response
    {
        $updater = $this->app->updater();
        if ($c->isPost('hochladen')) {
            $this->assertPossible();
            $file = $c->request->files['package']['content'] ?? null;
            if ($c->post('waiting') !== '') {
                $id = $updater->stageWaiting($c->post('waiting'));
            } else {
                $id = $updater->stageUpload($file ?? throw new UserError('Bitte wähle das Paket aus.', 'package'));
            }

            return $c->redirect(self::ROUTE . '/' . $id);
        }
        if ($c->isPost('zurueck')) {
            $this->app->accounts()->confirm($this->account($c), $c->request->post('current'));
            $last = $updater->last() ?? throw new UserError('Der Rückweg ist nicht mehr möglich.');
            $this->audit($c, 'Aktualisierung zurückgenommen', ['status' => $last['to'] . ' → ' . $last['from']]);
            $response = $c->redirect(self::ROUTE, "Version {$last['from']} ist wiederhergestellt.");
            $this->session($c)->save();
            $updater->rollback($last['id']);
            $this->leave($response);
        }
        $obstacle = $updater->obstacle();
        $waiting = $updater->waiting();
        $last = $updater->last();
        $history = \array_reverse((array)$this->app->options()->get('version_history'));

        return new Page('Server', [
            ServerTabs::block('aktualisierung'),
            Block::facts(['Installiert' => Inline::strong('Version ' . Version::NUMBER), 'PHP' => \PHP_VERSION]),
            Block::section('Neue Version einspielen', $obstacle !== null ? [Block::notice($obstacle), Block::details('Aktualisieren per FTP', [$this->ftp()], true)] : [
                Block::form(self::ROUTE, [
                    ...($waiting === [] ? [] : [Field::select('waiting', 'Auf dem Server liegendes Paket', ['' => 'Keines'] + \array_combine($waiting, $waiting), $c->old('waiting', $waiting[0]))]),
                    Field::file('package', 'Paket', ['accept' => '.zip,application/zip', 'required' => $waiting === [], 'help' => 'Die ZIP-Datei von µLink Standalone. Dieser Server nimmt Dateien bis ' . Backups::limit('upload_max_filesize', 'post_max_size') . ' an.']),
                ], 'Paket prüfen', ['id' => 'hochladen']), Block::details('Stattdessen per FTP aktualisieren', [$this->ftp()]),
            ], 'Vor dem Austausch entsteht eine Sicherung. Daten, Konfiguration und eigene Module bleiben erhalten.'),
            ...($last === null ? [] : [Block::section('Rückweg', [Block::form(self::ROUTE, [Field::make('password', 'current', 'Kennwort deines Kontos', null, ['required' => true, 'autocomplete' => 'current-password'])], "Version {$last['from']} wiederherstellen", ['id' => 'zurueck', 'style' => 'danger'])], 'Am ' . $c->date((int)$last['at'], true) . " hast du von {$last['from']} auf {$last['to']} aktualisiert. Eine Woche lang kannst du die alten Dateien zurückholen.")]),
            Block::section('Verlauf', [Block::table(['version' => 'Version', 'at' => 'Seit'], \array_map(static fn (array $h): array => ['version' => $h['version'], 'at' => Inline::time((int)$h['at'])], $history))]),
        ]);
    }

    private function ftp(): Block
    {
        return Block::text("1. Entpacke das Paket auf deinem Rechner.\n2. Lade alle Dateien über die vorhandenen hoch. Der Ordner daten bleibt, wie er ist.\n3. Öffne die Anwendung. Sie sichert die Daten und stellt die Datenbank um.");
    }

    private function assertPossible(): void
    {
        $obstacle = $this->app->updater()->obstacle();
        if ($obstacle !== null) {
            throw new UserError($obstacle);
        }
    }

    private function confirm(Context $c): Page|Response
    {
        $updater = $this->app->updater();
        $id = $c->param('id');
        $info = $updater->inspect($id);
        if ($c->isPost('verwerfen')) {
            $updater->discard($id);

            return $c->redirect(self::ROUTE, 'Das Paket ist verworfen.', [], 'info');
        }
        if ($c->isPost('anwenden')) {
            $this->assertPossible();
            $this->app->accounts()->confirm($this->account($c), $c->request->post('current'));
            $this->audit($c, 'Aktualisierung eingespielt', ['status' => Version::NUMBER . ' → ' . $info['version']]);
            $token = Codec::token(24);
            \setcookie('mulink_rueckweg', $token, ['expires' => \time() + 604800, 'path' => \rtrim((string)\parse_url($this->app->config->url(), \PHP_URL_PATH), '/') . '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $this->app->config->isHttps()]);
            // Antwort und Sitzung vorbereiten, solange noch die alten Dateien liegen.
            $response = $c->redirect(self::ROUTE, "Version {$info['version']} ist eingespielt.");
            $this->session($c)->save();
            try {
                $updater->apply($id, $token);
            } catch (UserError $e) {
                $c->session->set('flash', null);
                throw $e;
            }
            $this->leave($response);
        }

        return new Page('Version ' . $info['version'] . ' einspielen', [
            Block::facts(['Installiert' => Version::NUMBER, 'Neu' => $info['version'], 'Geänderte Dateien' => (string)$info['changed'], 'Entfallende Dateien' => (string)$info['removed']]),
            ...($info['version'] === Version::NUMBER ? [Block::notice('Das ist die installierte Version. Fehlende oder veränderte Dateien werden dadurch wiederhergestellt.')] : []),
            ...($info['kept'] === [] ? [] : [Block::notice('Du hast ' . \implode(' und ', $info['kept']) . ' selbst angepasst. Deine Fassung bleibt erhalten.')]),
            Block::notice('Prüfsummen zeigen nur, dass das Paket unbeschädigt ist. Spiele nur Pakete aus einer Quelle ein, der du vertraust.', 'warning'),
            Block::form(self::ROUTE . '/' . $id, [Field::make('password', 'current', 'Kennwort deines Kontos', null, ['required' => true, 'autocomplete' => 'current-password'])], 'Jetzt einspielen', ['id' => 'anwenden']),
            Block::form(self::ROUTE . '/' . $id, [], 'Paket verwerfen', ['id' => 'verwerfen', 'style' => '']),
        ], 'Das Paket ist vollständig und unbeschädigt.', [], [self::ROUTE => 'Aktualisierung']);
    }

    /** Beendet die Anfrage sofort. Auf der Platte liegen jetzt andere Dateien als im Speicher. */
    private function leave(Response $response): never
    {
        $response->send();
        exit;
    }
}
