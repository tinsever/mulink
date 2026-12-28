<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Federation\Address;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Storage\BackupFile;
use MuLink\Support\ProtocolError;
use MuLink\Support\Server;
use MuLink\Support\TimeZones;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Technik des Servers: Zustand, Staatsprofil, Schlüssel, Umzug, Sicherung, Einstellungen, Protokoll. */
final class SystemScreen extends Screen
{
    private const ACTIONS = [
        'peer.request' => 'Verbindung angefragt', 'peer.accept' => 'Verbindung angenommen', 'peer.decline' => 'Verbindung abgelehnt', 'peer.end' => 'Verbindung beendet', 'peer.block' => 'Staat gesperrt', 'peer.unblock' => 'Sperre aufgehoben',
        'peer.alert-cleared' => 'Warnung entfernt', 'peer.policy' => 'Regeln für Partner geändert', 'subscription.add' => 'Abo angelegt', 'subscription.remove' => 'Abo beendet', 'subscription.revoke' => 'Abo eines Partners beendet', 'subscription.allow' => 'Abo eines Partners wieder erlaubt', 'message.retry' => 'Nachricht neu versendet',
        'state.update' => 'Staatsprofil geändert', 'state.create' => 'Staat angelegt', 'state.status' => 'Betriebsstand geändert', 'key.rotate' => 'Schlüssel getauscht', 'key.compromised' => 'Schlüssel widerrufen', 'key.older' => 'Alle bisherigen Schlüssel widerrufen', 'key.root' => 'Stammschlüssel ersetzt',
        'key.recovery' => 'Wiederherstellungsdatei geladen', 'key.root-removed' => 'Stammschlüssel vom Server entfernt', 'backup.export' => 'Sicherung erstellt', 'backup.restore' => 'Sicherung eingespielt', 'settings.save' => 'Einstellungen geändert', 'limits.save' => 'Grenzen geändert', 'directory.settings' => 'Verzeichnis geändert',
        'module.on' => 'Modul eingeschaltet', 'module.off' => 'Modul ausgeschaltet', 'module.settings' => 'Modul eingestellt', 'areas.save' => 'Bereiche geändert', 'app.create' => 'Anwendung angeschlossen', 'app.update' => 'Anwendung geändert', 'app.token' => 'Zugangsschlüssel erneuert', 'app.remove' => 'Anwendung entfernt', 'app.portal' => 'Anwendung als Portal gekennzeichnet', 'app.portal.end' => 'Kennzeichnung als Portal entfernt', 'person.link' => 'Personen mit einem Portal verknüpft', 'person.end' => 'Verknüpfung mit einem Portal beendet',
        'automation.save' => 'Regel gespeichert', 'automation.remove' => 'Regel gelöscht', 'automation.backlog' => 'Regel auf wartende Vorgänge angewendet', 'entity.created' => 'Teilnehmer angelegt', 'administration.built' => 'Verwaltung aufgebaut', 'entity.state-on' => 'Behörde darf für den Staat handeln', 'entity.state-off' => 'Behörde handelt nicht mehr für den Staat', 'case.unfrozen' => 'Vorgang wieder freigegeben', 'case.conflict' => 'Widersprüchlicher Vorgang', 'job.failed' => 'Aufgabe gescheitert',
        'site.home' => 'Startseite geändert', 'site.menu' => 'Menü geändert', 'site.design' => 'Gestaltung geändert', 'site.design-reset' => 'Gestaltung zurückgesetzt', 'site.page' => 'Eigene Seite angelegt', 'site.page-changed' => 'Eigene Seite geändert', 'site.page-removed' => 'Eigene Seite gelöscht',
        'figure.account-add' => 'Konto einer Figur zugeordnet', 'figure.account-remove' => 'Konto von einer Figur getrennt',
    ];

    public function register(Ui $ui): void
    {
        $o = ['operator' => true, 'nav' => 'verwaltung'];
        $ui->route('verwaltung', $this->overview(...), $o);
        $ui->route('verwaltung/staat', $this->state(...), ['nav' => 'staat'] + $o);
        $ui->route('verwaltung/staaten', $this->states(...), $o);
        $ui->route('verwaltung/schluessel', $this->keys(...), ['nav' => 'schluessel'] + $o);
        $ui->route('verwaltung/umzug', $this->move(...), $o);
        $ui->route('verwaltung/sicherung', $this->backup(...), ['nav' => 'sicherung'] + $o);
        $ui->route('verwaltung/einstellungen', $this->settings(...), ['nav' => 'einstellungen'] + $o);
        $ui->route('verwaltung/protokoll', $this->audit(...), $o);
        $visible = static fn (Context $c): bool => $c->isOperator();
        $ui->nav('admin', 'verwaltung', 'Zustand', 'verwaltung', ['icon' => 'gauge', 'sort' => 0, 'visible' => $visible]);
        $ui->nav('admin', 'staat', 'Staatsprofil', 'verwaltung/staat', ['icon' => 'flag', 'sort' => 10, 'visible' => $visible]);
        $ui->nav('admin', 'schluessel', 'Schlüssel', 'verwaltung/schluessel', ['icon' => 'key', 'under' => 'staat', 'visible' => $visible]);
        $ui->nav('admin', 'sicherung', 'Sicherung', 'verwaltung/sicherung', ['icon' => 'box-archive', 'under' => 'verwaltung', 'visible' => $visible]);
        $ui->nav('admin', 'einstellungen', 'Grundeinstellungen', 'verwaltung/einstellungen', ['icon' => 'sliders', 'sort' => 90, 'visible' => $visible]);
    }

    /** @param array<string, mixed> $detail */
    private function log(Context $c, string $action, array $detail = [], string $stateId = ''): void
    {
        $this->node->audit()->add($stateId ?: $c->state->id, $c->accountId(), $action, $detail);
    }

    private function overview(Context $c): Page|Response
    {
        $state = $c->state;
        if ($c->isPost()) {
            $this->node->discovery()->checkOwn($state);

            return $c->redirect('verwaltung', "Alles in Ordnung. Andere Staaten finden dich unter {$state->address}.");
        }
        $db = $this->node->db;
        $now = $this->node->clock->now();
        $settings = $this->node->settings;
        $count = static fn (string $sql, array $params = []): int => (int)$db->value($sql, $params);
        $invited = \count($this->node->peers()->list($state, 'invited'));
        $waiting = $count("SELECT COUNT(*) FROM {message} WHERE state_id = ? AND direction = 'out' AND status = 'queued'", [$state->id]);
        $failed = $count("SELECT COUNT(*) FROM {message} WHERE state_id = ? AND direction = 'out' AND status = 'failed'", [$state->id]);
        $checks = [];
        $add = static function (string $tone, string $title, string $text, string $route = '') use (&$checks): void {
            $checks[] = ['title' => $title, 'text' => $text, 'tone' => $tone, 'meta' => [Inline::badge(['success' => 'In Ordnung', 'warning' => 'Bitte ansehen', 'danger' => 'Handeln', 'info' => 'Hinweis'][$tone], $tone)]] + ($route === '' ? [] : ['route' => $route]);
        };
        if ($state->status !== 'active') {
            $add('info', ['closing' => 'Dein Staat kündigt sein Ende an', 'closed' => 'Dein Staat ist geschlossen', 'moved' => 'Dein Staat ist umgezogen'][$state->status], 'Den Betriebsstand änderst du unter „Umzug und Ende“.', 'verwaltung/umzug');
        }
        $run = $this->node->ui()->background();
        $add($run['tone'], $run['title'], $run['text'] . ($run['at'] > 0 ? ' Zuletzt am ' . $c->date($run['at'], true) . '.' : ''), $run['route'] ?? '');
        $onServer = $db->value('SELECT root_secret FROM {state} WHERE id = ?', [$state->id]);
        if ($settings->get($state->id, 'recovery_saved') === null) {
            $add('danger', 'Wiederherstellungsdatei fehlt', 'Lade die Datei herunter und bewahre sie außerhalb des Servers auf. Nur sie beweist nach einem Einbruch oder Datenverlust, dass dir der Staat gehört.', 'verwaltung/schluessel');
        } else {
            $add('success', 'Wiederherstellungsdatei', 'Geladen am ' . $c->date((int)$settings->get($state->id, 'recovery_saved')) . '.' . ($onServer === null || $onServer === '' ? ' Der Stammschlüssel liegt nicht mehr auf dem Server.' : ''), 'verwaltung/schluessel');
        }
        $backup = (int)$settings->get('', 'last_backup', 0);
        if ($backup < $now - 30 * 86400) {
            $add('warning', $backup === 0 ? 'Noch keine Sicherung' : 'Die letzte Sicherung ist alt', $backup === 0 ? 'Erstelle eine Sicherung und bewahre sie an einem anderen Ort auf.' : 'Sie stammt vom ' . $c->date($backup) . '.', 'verwaltung/sicherung');
        } else {
            $add('success', 'Sicherung', 'Zuletzt am ' . $c->date($backup) . '.', 'verwaltung/sicherung');
        }
        foreach ($this->node->backup()->capacity()->warnings() as $warning) {
            $add('warning', $warning['title'], $warning['text'], 'verwaltung/sicherung');
        }
        foreach ($this->node->modules()->errors as $id => $message) {
            $add('danger', "Das Modul „{$id}“ lässt sich nicht laden", $message, 'verwaltung/module');
        }
        $frozen = $count('SELECT COUNT(*) FROM {case} WHERE state_id = ? AND frozen IS NOT NULL', [$state->id]);
        if ($frozen > 0) {
            $add('danger', $frozen === 1 ? 'Ein Vorgang ist angehalten' : "{$frozen} Vorgänge sind angehalten", 'Die Gegenseite hat widersprüchliche Einträge geschickt. Der Vorgang bleibt stehen, bis du entscheidest.', 'vorgaenge?ansicht=angehalten');
        }
        $broken = $count("SELECT COUNT(*) FROM {audit} WHERE state_id = ? AND action = 'job.failed' AND at > ?", [$state->id, $now - 7 * 86400]);
        if ($broken > 0) {
            $add('warning', $broken === 1 ? 'Eine Aufgabe ist gescheitert' : "{$broken} Aufgaben sind gescheitert", 'Einzelheiten stehen im Protokoll.', 'verwaltung/protokoll');
        }
        $restored = (int)$settings->get('', 'restored_at', 0);
        if ($restored > $now - 7 * 86400) {
            $add('info', 'Sicherung eingespielt', 'Am ' . $c->date($restored, true) . '. Vorgänge werden mit den Partnern abgeglichen. Post und Ereignisse seit der Sicherung fehlen hier.');
        }
        $alerts = \array_filter($this->node->peers()->list($state), static fn (array $p): bool => $p['alert'] !== null);
        foreach ($alerts as $peer) {
            $add('danger', 'Warnung: ' . $peer['name'], $peer['alert'], 'verwaltung/partner/' . $peer['peer_id']);
        }

        return new Page('Zustand', [
            Block::tiles([
                ['label' => 'Offene Anfragen', 'value' => (string)$invited, 'route' => 'verwaltung/partner', 'tone' => $invited > 0 ? 'warning' : 'neutral'],
                ['label' => 'Verbundene Staaten', 'value' => (string)\count($this->node->peers()->connected($state)), 'route' => 'verwaltung/partner'],
                ['label' => 'Wartende Nachrichten', 'value' => (string)$waiting, 'route' => 'verwaltung/zustellung'],
                ['label' => 'Gescheiterte Nachrichten', 'value' => (string)$failed, 'route' => 'verwaltung/zustellung', 'tone' => $failed > 0 ? 'danger' : 'neutral'],
            ]),
            Block::items($checks),
            Block::form('verwaltung', [], 'Erreichbarkeit von außen prüfen', ['style' => '']),
            // Im Profil steht der Name des Programms in ASCII.
            Block::facts(['Adresse' => Inline::code($state->address), 'Kennung' => Inline::code($state->id), 'Programm' => \str_replace('MuLink', 'µLink', $this->node->config->software) . ' ' . $this->node->config->version, 'Protokoll' => \MuLink\Version::PROTOCOL, 'PHP' => \PHP_VERSION]),
        ], '', [
            new Button('Umzug und Ende', 'verwaltung/umzug', [], 'truck'), new Button('Weitere Staaten', 'verwaltung/staaten', [], 'layer-group'), new Button('Protokoll', 'verwaltung/protokoll', [], 'list'),
        ]);
    }

    private function state(Context $c): Page|Response
    {
        $state = $c->state;
        if ($c->isPost()) {
            $website = $c->post('website');
            if ($website !== '' && !Url::isWeb($website)) {
                throw new UserError('Die Webseite muss mit https:// oder http:// beginnen.', 'website');
            }
            if ($c->post('color') !== '' && \preg_match('/^#[0-9a-f]{6}$/i', $c->post('color')) !== 1) {
                throw new UserError('Bitte wähle eine Farbe.', 'color');
            }
            $flag = $c->post('flag_remove') === '1' ? '' : (StateScreen::readImage($c, 'flag', 50) ?? $state->text('flag'));
            $this->node->states()->update($state, $c->post('name'), [
                'motto' => \mb_substr($c->post('motto'), 0, 200), 'description' => \mb_substr($c->post('description'), 0, 3000), 'flag' => $flag, 'website' => $website, 'contact' => \mb_substr($c->post('contact'), 0, 300), 'color' => \strtolower($c->post('color')),
            ]);
            $this->node->flush();
            $this->log($c, 'state.update');

            return $c->redirect('verwaltung/staat', 'Gespeichert. Deine Partner bekommen das neue Profil.');
        }
        $old = static fn (string $name): string => (string)$c->old($name, $state->text($name));

        return new Page('Staatsprofil', [
            ...(\MuLink\Ui\Renderer::isImage($state->text('flag')) ? [Block::image($state->text('flag'), 'Flagge: ' . $state->name)] : []),
            Block::form('verwaltung/staat', [
                Field::text('name', 'Name des Staates', $c->old('name', $state->name), ['required' => true, 'max' => 120]),
                Field::text('motto', 'Wahlspruch', $old('motto'), ['max' => 200, 'help' => 'Steht auf deiner Startseite.']),
                Field::textarea('description', 'Beschreibung', $old('description'), ['max' => 3000, 'rows' => 5]),
                Field::file('flag', 'Flagge', ['accept' => 'image/png,image/jpeg,image/webp', 'help' => 'PNG, JPEG oder WebP bis 50 KB.']),
                ...($state->text('flag') === '' ? [] : [Field::checkbox('flag_remove', 'Flagge entfernen')]),
                Field::make('color', 'color', 'Farbe', $old('color') ?: '#1a1b1f'),
                Field::text('website', 'Webseite', $old('website'), ['max' => 300, 'placeholder' => 'https://']),
                Field::text('contact', 'Kontakt zu den Betreibern', $old('contact'), ['max' => 300, 'help' => 'Öffentlich sichtbar, etwa ein Forenname oder eine E-Mail-Adresse.']),
            ]),
        ], 'So sehen dich andere Staaten. Adresse: ' . $state->address);
    }

    private function states(Context $c): Page|Response
    {
        if ($c->isPost()) {
            $state = $this->node->states()->create($c->post('name'), $c->post('handle'));
            $this->log($c, 'state.create', ['name' => $state->name], $state->id);

            return $c->redirect('verwaltung/staaten', "{$state->name} ist angelegt.");
        }

        return new Page('Staaten auf diesem Server', [
            Block::table(['name' => 'Staat', 'address:clear' => 'Adresse', 'open' => ''], \array_map(fn ($s): array => [
                '_strong' => $s->id === $c->state->id, 'name' => $s->name, 'address' => Inline::code($s->address), 'open' => $s->id === $c->state->id ? Inline::muted('Du bist hier') : Inline::link('Öffnen', $this->node->config->urls->page('', $s)),
            ], \array_values($this->node->states()->all()))),
            Block::section('Staat hinzufügen', [Block::form('verwaltung/staaten', [
                Field::text('name', 'Name', $c->old('name'), ['required' => true, 'max' => 120]),
                Field::text('handle', 'Kürzel', $c->old('handle'), ['required' => true, 'max' => 40, 'placeholder' => 'navaria', 'help' => 'Kleinbuchstaben, Ziffern und Bindestriche. Es wird Teil der Adresse und lässt sich später nicht ändern.']),
            ], 'Anlegen')], 'Eine Installation kann mehrere Staaten beherbergen. Jeder hat eigene Schlüssel, Figuren, Partner und Module.'),
        ], '', [], ['verwaltung' => 'Zustand']);
    }

    private function keys(Context $c): Page|Response
    {
        $states = $this->node->states();
        $state = $c->state;
        $route = 'verwaltung/schluessel';
        if ($c->isPost()) {
            $file = $c->request->files['recovery']['content'] ?? null;
            switch ($c->form()) {
                case 'download':
                    $c->requirePassword();
                    $content = $states->recoveryFile($state);
                    $this->node->settings->set($state->id, 'recovery_saved', $this->node->clock->now());
                    $this->log($c, 'key.recovery');

                    return Response::download($content, "wiederherstellung-{$state->handle}.json", 'application/json');
                case 'rotate':
                    $c->requirePassword();
                    $older = $c->post('reason') === 'backup';
                    $compromised = $older || $c->post('reason') === 'compromised';
                    $states->rotateKey($state, $compromised, $file, $older);
                    $this->node->flush();
                    $this->log($c, $older ? 'key.older' : ($compromised ? 'key.compromised' : 'key.rotate'));

                    return $older
                        ? $c->redirect($route, 'Alle bisherigen Schlüssel sind widerrufen. Alle Partner erfahren davon. Lag der Stammschlüssel damals auf dem Server, steckt auch er in der Sicherung. Ersetze ihn dann als Nächstes.', [], 'warning')
                        : $c->redirect($route, $compromised ? 'Der alte Schlüssel ist widerrufen. Alle Partner erfahren davon.' : 'Der neue Schlüssel ist aktiv. Alte Belege bleiben gültig.');
                case 'root':
                    if ($c->post('sure') !== '1') {
                        throw new UserError('Bitte bestätige, dass du danach die neue Datei lädst.', 'sure');
                    }
                    $c->requirePassword();
                    $states->rotateRoot($state, $file);
                    $this->node->settings->set($state->id, 'recovery_saved', null);
                    $this->node->flush();
                    $this->log($c, 'key.root');

                    return $c->redirect($route, 'Der Stammschlüssel ist ersetzt. Lade jetzt die neue Wiederherstellungsdatei. Die alte ist wertlos.', [], 'warning');
                case 'remove':
                    if ($this->node->settings->get($state->id, 'recovery_saved') === null) {
                        throw new UserError('Lade zuerst die Wiederherstellungsdatei.');
                    }
                    if ($c->post('sure') !== '1') {
                        throw new UserError('Bitte bestätige, dass du die Datei sicher aufbewahrt hast.', 'sure');
                    }
                    $c->requirePassword();
                    $states->removeRootSecret($state);
                    $this->log($c, 'key.root-removed');

                    return $c->redirect($route, 'Der Stammschlüssel liegt nicht mehr auf dem Server.');
            }
            throw UserError::notFound('Diese Aktion');
        }
        $stored = $this->node->db->value('SELECT root_secret FROM {state} WHERE id = ?', [$state->id]);
        $onServer = $stored !== null && $stored !== '';
        $titles = ['active' => ['Aktiv', 'success'], 'retired' => ['Abgelöst', 'neutral'], 'revoked' => ['Widerrufen', 'danger']];
        $recovery = $onServer ? [] : [Field::file('recovery', 'Wiederherstellungsdatei', ['required' => true, 'accept' => '.json,application/json', 'help' => 'Der Stammschlüssel liegt nicht auf dem Server. Die Datei wird nur für diesen Schritt gelesen.'])];
        $blocks = [Block::section('Wiederherstellungsdatei', $onServer ? [
            Block::text('Diese Datei enthält den Stammschlüssel. Mit ihr holst du deinen Staat nach einem Datenverlust zurück oder sperrst einen gestohlenen Schlüssel. Wer sie hat, kann sich als dein Staat ausgeben.'),
            Block::form($route, $c->passwordField(), 'Datei laden', ['id' => 'download', 'style' => $this->node->settings->get($state->id, 'recovery_saved') === null ? 'primary' : '']),
        ] : [Block::notice('Der Stammschlüssel liegt nur in deiner Wiederherstellungsdatei.', 'success')])];
        $blocks[] = Block::section('Betriebsschlüssel', [
            Block::table(['kid' => 'Schlüssel', 'status:clear' => 'Stand', 'since' => 'Seit', 'until' => 'Bis'], \array_map(static fn (array $k): array => [
                'kid' => Inline::code($k['kid']), 'status' => Inline::badge(...$titles[$k['status']]), 'since' => Inline::time((int)$k['since'], true), 'until' => $k['until'] === null ? '' : Inline::time((int)$k['until'], true),
            ], $states->keys($state))),
            Block::details('Schlüssel tauschen', [Block::form($route, [
                Field::radio('reason', 'Anlass', ['routine' => ['Vorsorglich', 'Alte Unterschriften bleiben gültig.'], 'compromised' => ['Der Schlüssel ist in fremde Hände geraten', 'Der alte Schlüssel gilt sofort als widerrufen. Partner lehnen alles Neue ab, das mit ihm unterschrieben ist.'], 'backup' => ['Eine alte Sicherung ist in fremde Hände geraten', 'Der jetzige und alle früheren Schlüssel gelten sofort als widerrufen. Belege von vorher bleiben gültig.']], (string)$c->old('reason', 'routine', 'rotate'), ['required' => true]),
                ...$recovery, ...$c->passwordField(),
            ], 'Schlüssel tauschen', ['id' => 'rotate'])], $c->error !== null && $c->form() === 'rotate'),
        ], 'Mit diesem Schlüssel unterschreibt der Server jeden Tag. Tausche ihn nach einem Wechsel im Betreiberteam.');
        $blocks[] = Block::section('Stammschlüssel', [
            Block::details('Stammschlüssel ersetzen', [Block::form($route, [
                Block::text('Nötig, wenn die Wiederherstellungsdatei oder eine Sicherung mit dem Stammschlüssel in fremde Hände geraten ist. Die Kennung deines Staates bleibt gleich.'), ...$recovery,
                Field::checkbox('sure', 'Ich lade danach die neue Datei', false), ...$c->passwordField(),
            ], 'Ersetzen', ['id' => 'root', 'style' => 'danger'])], $c->error !== null && $c->form() === 'root'),
            ...($onServer ? [Block::details('Vom Server entfernen', [Block::form($route, [
                Block::text('Wer in den Server einbricht, bekommt dann nur den Betriebsschlüssel. Für jeden Schlüsseltausch brauchst du danach die Datei.'),
                Field::checkbox('sure', 'Ich habe die Datei an zwei Orten gesichert', false), ...$c->passwordField(),
            ], 'Entfernen', ['id' => 'remove', 'style' => 'danger'])], $c->error !== null && $c->form() === 'remove')] : []),
        ]);

        return new Page('Schlüssel', $blocks, 'Mit Schlüsseln beweist dein Staat, dass Nachrichten und Belege von ihm stammen.');
    }

    private function move(Context $c): Page|Response
    {
        $state = $c->state;
        if ($c->isPost()) {
            $status = $c->post('status');
            $successor = $c->post('successor');
            if (!\in_array($status, ['active', 'closing', 'closed', 'moved'], true)) {
                throw new UserError('Bitte wähle einen Stand.', 'status');
            }
            if ($status === 'moved' && $successor === '') {
                throw new UserError('Bitte gib die neue Adresse an.', 'successor');
            }
            if ($successor !== '') {
                $successor = Address::state($successor);
            }
            $this->node->states()->setStatus($state, $status, $status === 'active' ? null : $successor);
            $this->node->flush(50, 20);
            $this->log($c, 'state.status', ['status' => $status, 'successor' => $successor]);

            return $c->redirect('verwaltung/umzug', 'Gespeichert. Deine Partner bekommen Bescheid.');
        }

        return new Page('Umzug und Ende', [
            Block::section('Auf einen anderen Server oder eine andere Adresse umziehen', [Block::text(
                "1. Erstelle hier unter „Sicherung“ eine Sicherung.\n2. Installiere das Programm am neuen Ort. Das geht als eigenständige Anwendung oder im Forum.\n3. Spiele dort die Sicherung ein. Der neue Server meldet sich von selbst bei allen Partnern. Die Kennung deines Staates, alle Vorgänge und Belege bleiben gültig.\n"
                . "4. Wähle danach hier „Umgezogen“ und gib die neue Adresse an. Betreibe nicht beide Server gleichzeitig weiter."
            ), Block::buttons([new Button('Zur Sicherung', 'verwaltung/sicherung', [], 'box-archive')])]),
            Block::section('Betriebsstand', [Block::form('verwaltung/umzug', [
                Field::radio('status', 'Stand', [
                    'active' => ['In Betrieb', 'Der normale Stand.'], 'closing' => ['Schließt bald', 'Partner werden gewarnt und können Belege sichern. Alles läuft weiter.'],
                    'closed' => ['Geschlossen', 'Der Server nimmt nichts Neues mehr an. Belege bleiben prüfbar, auch wenn der Server später verschwindet.'], 'moved' => ['Umgezogen', 'Dieser Server verweist auf die neue Adresse.'],
                ], (string)$c->old('status', $state->status), ['required' => true]),
                Field::text('successor', 'Neue Adresse oder Nachfolger', $c->old('successor', $state->successor ?? ''), ['max' => 300, 'placeholder' => 'neu.example']),
            ])]),
        ], '', [], ['verwaltung' => 'Zustand']);
    }

    private function backup(Context $c): Page|Response
    {
        $route = 'verwaltung/sicherung';
        $console = $this->node->backup()->console();
        if ($c->isPost()) {
            Server::relax();
            if ($c->form() === 'export') {
                if ($c->request->post('password') !== $c->request->post('repeat')) {
                    throw new UserError('Die beiden Kennwörter stimmen nicht überein.', 'repeat');
                }
                $c->requirePassword();
                $file = $this->node->backup()->temporary($c->request->post('password'));
                $this->node->settings->set('', 'last_backup', $this->node->clock->now());
                $this->log($c, 'backup.export');

                return Response::download($file, "sicherung-{$c->state->handle}-" . \gmdate('Y-m-d', $this->node->clock->now()) . '.mu');
            }
            if ($c->form() === 'restore') {
                $c->requirePassword();
                $backup = new BackupFile($c->request->open('file') ?? throw new UserError('Bitte wähle eine Sicherung aus.', 'file'), $c->request->post('password'));
                if ($c->post('sure') !== '1') {
                    throw new UserError('Bitte bestätige, dass die heutigen Daten ersetzt werden.', 'sure');
                }
                $account = $c->accountId();
                $this->node->backup()->restore($backup);
                $this->node->flush(50, 20);
                $this->node->audit()->add('', $account, 'backup.restore', ['from' => $backup->head['time']]);

                return Response::redirect($this->node->config->urls->page('', $this->node->states()->default() ?? $c->state), 303);
            }
            throw UserError::notFound('Diese Aktion');
        }

        return new Page('Sicherung', [
            Block::section('Sicherung herunterladen', [Block::form($route, [
                Field::make('password', 'password', 'Kennwort der Sicherung', null, ['required' => true, 'autocomplete' => 'new-password', 'help' => 'Mindestens 10 Zeichen. Du wählst es für jede Datei neu. Ohne das Kennwort ist die Datei wertlos.']),
                Field::make('password', 'repeat', 'Kennwort wiederholen', null, ['required' => true, 'autocomplete' => 'new-password']), ...$c->passwordField(),
            ], 'Sicherung laden', ['id' => 'export'])], 'Die Datei enthält alle Staaten dieses Servers mit Daten und Schlüsseln. Sie ist verschlüsselt.'),
            Block::section('Sicherung einspielen', [Block::details('Datei auswählen', [Block::form($route, [
                Block::notice('Alle heutigen Daten werden ersetzt. Danach gleicht der Server die Vorgänge mit den Partnern ab und holt fehlende Schritte nach. Eine ältere Sicherung bringt auch zurück, was du seitdem entzogen hast, etwa Ämter und Zugänge von Anwendungen.', 'warning'),
                Field::file('file', 'Sicherung', ['required' => true, 'accept' => '.mu', 'help' => 'Dieser Server nimmt Dateien bis ' . Server::limit('upload_max_filesize', 'post_max_size') . ' an.']),
                Field::make('password', 'password', 'Kennwort der Sicherung', null, ['required' => true, 'autocomplete' => 'off']), ...$c->passwordField(),
                Field::checkbox('sure', 'Die heutigen Daten dürfen ersetzt werden', false),
            ], 'Einspielen', ['id' => 'restore', 'style' => 'danger'])], $c->error !== null && $c->form() === 'restore'), Block::details('Wenn die Datei zu groß ist oder es zu lange dauert', [
                Block::text('Deine Daten umfassen etwa ' . Server::format($this->node->backup()->capacity()->size()) . ". Bei einigen hundert MB kann das Einspielen Minuten dauern.\n\nMeldet der Webserver vorher einen Fehler, warte etwas. Sieh dann unter „Zustand“ nach. Dort steht, ob die Sicherung eingespielt ist. Wenn nicht, sind deine bisherigen Daten unverändert. Eine halb eingespielte Sicherung gibt es nicht."),
                ...($console === null ? [] : [Block::copy('Ohne Grenzen auf der Kommandozeile', $console['command'], $console['help'])]),
            ])], 'Auch zum Umziehen: Eine Sicherung aus dem Forum läuft in der eigenständigen Anwendung und umgekehrt.'),
            ...$this->node->ui()->extensions('backup', $c),
        ]);
    }

    private function settings(Context $c): Page|Response
    {
        $settings = $this->node->settings;
        $id = $c->state->id;
        $events = $this->node->areas()->hasEvents($c->state);
        if ($c->isPost()) {
            $zone = $c->post('timezone');
            if (!\in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
                throw new UserError('Bitte wähle eine Zeitzone.', 'timezone');
            }
            foreach (['auto_accept', ...($events ? ['auto_subscribe'] : []), 'share_peers'] as $name) {
                $settings->set($id, $name, $c->post($name) === '1');
            }
            $settings->set('', 'timezone', $zone);
            $this->node->states()->publish($id);
            $this->log($c, 'settings.save');

            return $c->redirect('verwaltung/einstellungen', 'Gespeichert.');
        }
        $current = (string)$settings->get('', 'timezone', 'Europe/Berlin');

        return new Page('Grundeinstellungen', [Block::form('verwaltung/einstellungen', [
            Field::checkbox('auto_accept', 'Verbindungsanfragen sofort annehmen', (bool)$c->old('auto_accept', $settings->get($id, 'auto_accept', false) === true), ['help' => 'Sonst entscheidest du bei jeder Anfrage selbst.']),
            ...($events ? [Field::checkbox('auto_subscribe', $this->node->areas()->isOff($c->state, 'news') ? 'Meldungen neuer Partner abonnieren' : 'Nachrichten neuer Partner abonnieren', (bool)$c->old('auto_subscribe', $settings->get($id, 'auto_subscribe', true) === true))] : []),
            Field::checkbox('share_peers', 'Partner im öffentlichen Profil nennen', (bool)$c->old('share_peers', $settings->get($id, 'share_peers', true) === true), ['help' => 'So finden andere Staaten über dich zueinander.']),
            Field::select('timezone', 'Zeitzone', TimeZones::options($current), $c->old('timezone', $current), ['help' => 'Gilt für alle Staaten dieses Servers.']),
        ])]);
    }

    private function audit(Context $c): Page
    {
        $page = $c->page();
        $rows = $this->node->audit()->list($c->state->id, 50, ($page - 1) * 50);
        $count = (int)$this->node->db->value("SELECT COUNT(*) FROM {audit} WHERE state_id = ? OR state_id = ''", [$c->state->id]);
        $names = $c->session->namesOfAccounts(\array_map(\strval(...), \array_column($rows, 'account_id')));

        return new Page('Protokoll', [
            Block::table(['at' => 'Zeit', 'action' => 'Was', 'who:clear' => 'Wer', 'detail:clear' => 'Einzelheiten'], \array_map(static function (array $r) use ($c, $names): array {
                $detail = $r['detail'];
                $parts = [];
                if (\is_string($detail['peer'] ?? null)) {
                    $parts[] = $c->stateName($detail['peer']);
                }
                foreach (['name', 'title', 'module', 'status', 'error', 'kind'] as $key) {
                    if (\is_string($detail[$key] ?? null) && $detail[$key] !== '') {
                        $parts[] = $detail[$key];
                    }
                }
                $case = \is_string($detail['case'] ?? null) ? $detail['case'] : null;

                return [
                    '_route' => $case === null ? null : 'vorgaenge/' . $case, 'at' => Inline::time((int)$r['at']), 'action' => self::ACTIONS[$r['action']] ?? $r['action'],
                    'who' => $r['account_id'] === 'system' ? Inline::muted('Von selbst') : ($names[$r['account_id']] ?? 'Unbekanntes Konto'), 'detail' => \mb_strimwidth(\implode(', ', $parts), 0, 200, '…'),
                ];
            }, $rows)),
            Block::pages($page, (int)\ceil($count / 50), 'verwaltung/protokoll'),
        ], 'Änderungen an der Technik und Fehler im Hintergrund.', [], ['verwaltung' => 'Zustand']);
    }
}
