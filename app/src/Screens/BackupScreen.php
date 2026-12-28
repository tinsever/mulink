<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Storage\BackupFile;
use MuLink\Support\Server;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Automatische Sicherungen auf dem Server. */
final class BackupScreen extends Screen
{
    private const REASONS = ['automatisch' => 'Automatisch', 'aktualisierung' => 'Vor einer Aktualisierung', 'hand' => 'Von Hand', 'eigene' => 'Eigene Datei'];

    public function register(Ui $ui): void
    {
        $ui->route('verwaltung/server/sicherungen', $this->show(...), ['operator' => true, 'nav' => 'server']);
        $ui->route('verwaltung/server/sicherungen/{name}', $this->download(...), ['operator' => true, 'nav' => 'server']);
        $ui->extend('backup', fn (): array => [Block::section('Sicherungen auf dem Server', [
            Block::buttons([new Button('Zum Sicherungsplan', 'verwaltung/server/sicherungen', [], 'server')]),
        ], ($this->app->options()->get('backup_interval') === 'off' ? 'Die Anwendung könnte auch von selbst sichern, das ist zurzeit ausgeschaltet.' : 'Die Anwendung sichert auch von selbst.') . ' Diese Sicherungen haben ein anderes Kennwort. Du hast es bei der Einrichtung bekommen. Ist eine Datei zu groß zum Hochladen, lege sie per FTP in den Ordner sicherungen im Datenordner. Einspielen kannst du sie dann auf der Seite mit dem Sicherungsplan.')]);
    }

    private function show(Context $c): Page|Response
    {
        $route = 'verwaltung/server/sicherungen';
        $options = $this->app->options();
        $backups = $this->app->backups();
        if ($c->isPost()) {
            switch ($c->form()) {
                case 'plan':
                    $options->set('backup_interval', \in_array($c->post('interval'), ['daily', 'weekly', 'off'], true) ? $c->post('interval') : 'daily');
                    $options->set('backup_keep', \max(1, \min(60, (int)$c->post('keep', '7'))));
                    $this->audit($c, 'Sicherungsplan geändert');

                    return $c->redirect($route, 'Gespeichert.');
                case 'jetzt':
                    $backups->create('hand');
                    $this->audit($c, 'Sicherung auf dem Server erstellt');

                    return $c->redirect($route, 'Die Sicherung liegt auf dem Server.');
                case 'loeschen':
                    $this->app->accounts()->confirm($this->account($c), $c->request->post('current'));
                    $backups->delete($c->post('name'));
                    $this->audit($c, 'Sicherung auf dem Server gelöscht', ['name' => $c->post('name')]);

                    return $c->redirect($route, 'Die Sicherung ist gelöscht.');
                case 'kennwort':
                    $this->app->accounts()->confirm($this->account($c), $c->request->post('current'));
                    $new = $c->request->post('password');
                    if ($new !== '' && \mb_strlen($new) < 10) {
                        throw new UserError('Das Kennwort der Sicherung braucht mindestens 10 Zeichen.', 'password');
                    }
                    $new = $new === '' ? \MuLink\Standalone\Configuration::readablePassword() : $new;
                    $this->app->config->save(['backup_password' => $new]);
                    $c->session->set('backup-password', $this->app->node()->vault->seal($new));
                    $this->audit($c, 'Kennwort der Sicherungen geändert');

                    return $c->redirect($route, 'Das neue Kennwort gilt für alle künftigen Sicherungen. Ältere behalten ihr altes.');
                case 'einspielen':
                    if ($c->post('sure') !== '1') {
                        throw new UserError('Bitte bestätige, dass die heutigen Daten ersetzt werden.', 'sure');
                    }
                    $this->app->accounts()->confirm($this->account($c), $c->request->post('current'));
                    Server::relax();
                    $password = $c->request->post('backup_password');
                    $backup = BackupFile::open($backups->path($c->post('name')), $password === '' ? $this->app->config->text('backup_password') : $password);
                    $account = $c->accountId();
                    $this->app->node()->backup()->restore($backup);
                    $this->app->node()->audit()->add('', $account, 'backup.restore', ['from' => $backup->head['time']]);

                    return Response::redirect($this->app->pageUrl('anmelden'), 303);
            }
            throw UserError::notFound('Diese Aktion');
        }
        $sealed = $this->once($c, 'backup-password');
        $files = $backups->list();
        $names = [];
        foreach ($files as $file) {
            $names[$file['name']] = $c->date($file['time'], true) . ', ' . (self::REASONS[$file['reason']] ?? $file['reason']);
        }
        $error = $options->text('backup_error');

        return new Page('Server', [
            ServerTabs::block('sicherungen'),
            ...(\is_string($sealed) ? [Block::copy('Kennwort der Sicherungen', $this->app->node()->vault->open($sealed), 'Bewahre es außerhalb des Servers auf. Du siehst es nur jetzt.')] : []),
            ...($error === '' ? [] : [Block::notice('Die letzte automatische Sicherung ist gescheitert: ' . $error, 'danger')]),
            Block::section('Plan', [Block::form($route, [
                Field::select('interval', 'Automatisch sichern', ['daily' => 'Täglich', 'weekly' => 'Wöchentlich', 'off' => 'Nicht'], $c->old('interval', $options->text('backup_interval'), 'plan')),
                Field::make('number', 'keep', 'So viele aufbewahren', $c->old('keep', (string)$options->get('backup_keep'), 'plan'), ['min' => 1, 'max' => 60, 'required' => true]),
            ], 'Speichern', ['id' => 'plan'])], 'Die Sicherungen liegen verschlüsselt im Datenordner. Hole ab und zu eine auf deinen eigenen Rechner, denn mit dem Server wären auch sie verloren.'),
            Block::section('Sicherungen auf dem Server', [
                Block::table(['time' => 'Zeit', 'reason:clear' => 'Anlass', 'size:num' => 'Größe'], \array_map(static fn (array $f): array => [
                    'time' => Inline::link($c->date($f['time'], true), $route . '/' . $f['name']), 'reason' => self::REASONS[$f['reason']] ?? $f['reason'], 'size' => \number_format(\max(1, $f['size'] / 1024), 0, ',', '.') . ' KB',
                ], $files)),
                Block::form($route, [], 'Jetzt sichern', ['id' => 'jetzt', 'style' => '']),
                ...($files === [] ? [] : [Block::details('Sicherung löschen', [Block::form($route, [
                    Field::select('name', 'Sicherung', $names, $c->old('name', '', 'loeschen'), ['required' => true]), Field::make('password', 'current', 'Kennwort deines Kontos', null, ['required' => true, 'autocomplete' => 'current-password']),
                ], 'Löschen', ['id' => 'loeschen', 'style' => 'danger', 'confirm' => 'Diese Sicherung löschen?'])], $c->error !== null && $c->form() === 'loeschen')]),
            ], '', [new Button('Sicherung für den eigenen Rechner', 'verwaltung/sicherung', [], 'download')]),
            Block::section('Kennwort der Sicherungen auf dem Server', [Block::details('Kennwort ändern', [Block::form($route, [
                Field::make('password', 'password', 'Neues Kennwort', null, ['autocomplete' => 'new-password', 'help' => 'Lass das Feld leer, um eines zu erzeugen.']), Field::make('password', 'current', 'Kennwort deines Kontos', null, ['required' => true, 'autocomplete' => 'current-password']),
            ], 'Kennwort ändern', ['id' => 'kennwort'])], $c->error !== null && $c->form() === 'kennwort')], 'Alle Sicherungen auf dem Server benutzen dasselbe Kennwort. Du hast es bei der Einrichtung bekommen, es steht auch in der Konfigurationsdatei. Eine Sicherung, die du selbst herunterlädst, hat dagegen ein eigenes Kennwort. Das wählst du beim Herunterladen.'),
            ...($files === [] ? [] : [Block::section('Einspielen', [Block::details('Sicherung vom Server einspielen', [Block::form($route, [
                Block::notice('Alle heutigen Daten werden ersetzt, auch die Konten. Danach meldest du dich neu an. Eine ältere Sicherung bringt auch alte Kennwörter, entzogene Ämter und Zugänge von Anwendungen zurück.', 'warning'), Field::select('name', 'Sicherung', $names, $c->old('name', '', 'einspielen'), ['required' => true]),
                Field::make('password', 'backup_password', 'Kennwort der Sicherung', null, ['autocomplete' => 'off', 'help' => 'Lass das Feld leer, wenn es das heutige Kennwort ist.']), Field::make('password', 'current', 'Kennwort deines Kontos', null, ['required' => true, 'autocomplete' => 'current-password']),
                Field::checkbox('sure', 'Die heutigen Daten dürfen ersetzt werden', false),
            ], 'Einspielen', ['id' => 'einspielen', 'style' => 'danger'])], $c->error !== null && $c->form() === 'einspielen')], 'Große Dateien legst du per FTP in den Ordner sicherungen im Datenordner.')]),
        ]);
    }

    private function download(Context $c): Response
    {
        $path = $this->app->backups()->path($c->param('name'));
        $this->audit($c, 'Sicherung vom Server geladen', ['name' => \basename($path)]);

        return Response::download(@\fopen($path, 'rb') ?: throw UserError::notFound('Diese Sicherung'), \basename($path));
    }
}
