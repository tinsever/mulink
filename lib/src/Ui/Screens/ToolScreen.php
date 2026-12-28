<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Apps\Apps;
use MuLink\Cases\Definition;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Services\Automations;
use MuLink\Services\Stream;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Module, angeschlossene Anwendungen und einfache Regeln. */
final class ToolScreen extends Screen
{
    public function register(Ui $ui): void
    {
        $operator = static fn (Context $c): bool => $c->isOperator();
        $ui->route('verwaltung/module', $this->modules(...), ['operator' => true, 'nav' => 'module']);
        $ui->route('verwaltung/module/{id}', $this->module(...), ['operator' => true, 'nav' => 'module']);
        $ui->route('anwendungen', $this->apps(...), ['nav' => 'anwendungen']);
        $ui->route('anwendungen/{id}', $this->app(...), ['nav' => 'anwendungen']);
        $ui->route('automatik', $this->rules(...), ['nav' => 'automatik']);
        $ui->route('automatik/neu/{type}', $this->rule(...), ['nav' => 'automatik']);
        $ui->route('automatik/{id}', $this->rule(...), ['nav' => 'automatik']);
        $ui->route('automatik/{id}/wartende', $this->waiting(...), ['nav' => 'automatik']);
        $ui->nav('admin', 'module', 'Module', 'verwaltung/module', ['icon' => 'puzzle-piece', 'sort' => 40, 'visible' => $operator]);
        $ui->nav('admin', 'anwendungen', 'Anwendungen', 'anwendungen', ['icon' => 'plug', 'under' => 'module', 'visible' => $operator]);
        $ui->nav('personal', 'automatik', 'Automatik', 'automatik', ['icon' => 'robot', 'under' => 'vorgaenge', 'visible' => fn (Context $c): bool => self::parties($c, 'x') !== []]);
    }

    /** @param array<string, mixed> $detail */
    private function log(Context $c, string $action, array $detail = []): void
    {
        $this->node->audit()->add($c->state->id, $c->accountId(), $action, $detail);
    }

    // Module

    private function modules(Context $c): Page|Response
    {
        $modules = $this->node->modules();
        if ($c->isPost()) {
            $on = $c->post('do') === 'on';
            $added = $on ? $modules->enable($c->state, $c->post('id')) : [];
            if (!$on) {
                $modules->setActive($c->state, $c->post('id'), false);
            }
            $this->node->flush();
            $this->log($c, $on ? 'module.on' : 'module.off', ['module' => $c->post('id')]);

            return $c->redirect('verwaltung/module/' . \rawurlencode($c->post('id')), $on ? 'Das Modul ist eingeschaltet.' . ($added === [] ? '' : ' Dazu gehört auch: ' . \implode(', ', $added) . '.') : 'Das Modul ist ausgeschaltet. Seine Daten bleiben erhalten.');
        }
        $items = [];
        foreach ($modules->all() as $id => $module) {
            $active = $modules->isActive($c->state, $id);
            $items[] = ['title' => $module->manifest['title'], 'text' => (string)($module->manifest['description'] ?? ''), 'route' => 'verwaltung/module/' . $id, 'meta' => [Inline::badge($active ? 'Eingeschaltet' : 'Ausgeschaltet', $active ? 'success' : 'neutral'), 'Version ' . $module->manifest['version']]];
        }

        return new Page('Module', [
            ...\array_map(static fn (string $id, string $error): Block => Block::notice("„{$id}“ lässt sich nicht laden: {$error}", 'danger'), \array_keys($modules->errors), $modules->errors),
            Block::items($items, 'Keine Module vorhanden.'),
        ], 'Module ergänzen Vorgänge, Seiten und Regeln. Ausgeschaltete Module hinterlassen keine Spuren in der Oberfläche.');
    }

    private function module(Context $c): Page|Response
    {
        $modules = $this->node->modules();
        $module = $modules->find($c->param('id')) ?? throw UserError::notFound('Dieses Modul');
        $id = $module->id();
        $manifest = $module->manifest;
        $fields = \array_values(\array_filter((array)($manifest['settings'] ?? []), fn (array $f): bool => !isset($f['area']) || !$this->node->areas()->isOff($c->state, $f['area'])));
        $route = 'verwaltung/module/' . $id;
        if ($c->isPost()) {
            if ($fields === []) {
                throw UserError::notFound('Diese Aktion');
            }
            $data = CaseForm::data($c, $fields);
            foreach ($fields as $f) {
                if (($f['required'] ?? false) === true && !isset($data[$f['name']])) {
                    throw new UserError("Bitte fülle „{$f['title']}“ aus.", $f['name']);
                }
            }
            // Geleerte Felder fallen weg. Angaben, die nicht im Formular stehen, bleiben.
            $modules->saveSettings($c->state, $id, $data + \array_diff_key($modules->settings($c->state, $id), \array_flip(\array_column($fields, 'name'))));
            $this->log($c, 'module.settings', ['module' => $id]);

            return $c->redirect($route, 'Gespeichert.');
        }
        $active = $modules->isActive($c->state, $id);
        $types = \array_values(\array_filter(\array_map(fn (string $f): ?Definition => $this->node->definitions()->find(\basename($f, '.json')), \glob($module->path . '/types/*.json') ?: [])));
        $blocks = [
            Block::text((string)($manifest['description'] ?? '')),
            Block::facts([
                'Version' => $manifest['version'], 'Vorgänge' => \implode(', ', \array_map(static fn (Definition $d): string => $d->title(), $types)), 'Befugnisse' => \implode(', ', $module->scopes()), 'Baut auf' => \implode(', ', $modules->needs($id)),
            ]),
            Block::form('verwaltung/module', [Field::hidden('id', $id), Field::hidden('do', $active ? 'off' : 'on')], $active ? 'Ausschalten' : 'Einschalten', [
                'style' => $active ? '' : 'primary', 'confirm' => $active ? 'Das Modul ausschalten? Seine Daten bleiben erhalten, neue Vorgänge dieser Arten sind dann nicht möglich.' : null,
            ]),
        ];
        if ($active && $fields !== []) {
            $blocks[] = Block::section('Einstellungen', [Block::form($route, CaseForm::fields($c, $fields, $modules->settings($c->state, $id)))]);
        }
        if ($active && \is_string($manifest['settingsRoute'] ?? null)) {
            $blocks[] = Block::buttons([new Button('Einstellungen', $manifest['settingsRoute'], [], 'sliders')]);
        }

        return new Page($manifest['title'], $blocks, '', [], ['verwaltung/module' => 'Module'], Inline::badge($active ? 'Eingeschaltet' : 'Ausgeschaltet', $active ? 'success' : 'neutral'));
    }

    // Anwendungen

    /** @param array<string, mixed> $app */
    private static function mayApp(Context $c, array $app): bool
    {
        return $c->isOperator() || $c->may($app['entity_id'], 'app.manage');
    }

    /** Teilnehmer, für die jemand Anwendungen anschließen darf. @return array<string, string> */
    private function appOwners(Context $c): array
    {
        $options = $c->principalOptions('app.manage');
        if ($c->isOperator()) {
            foreach ($this->node->entities()->search($c->state, '', ['state', 'institution', 'company', 'bank', 'organization'], $c->state->id, 500) as $entity) {
                $options[$entity->id] ??= "{$entity->name} ({$entity->kindTitle()})";
            }
        }

        return $options;
    }

    private function apps(Context $c): Page
    {
        $apps = \array_values(\array_filter($this->node->apps()->list($c->state), static fn (array $a): bool => self::mayApp($c, $a)));

        return new Page('Anwendungen', [Block::table(['name' => 'Anwendung', 'entity' => 'Handelt für', 'used' => 'Zuletzt benutzt', 'status:clear' => 'Stand'], \array_map(fn (array $a): array => [
            '_route' => 'anwendungen/' . $a['id'], 'name' => $a['name'], 'entity' => $a['entity_name'], 'used' => $a['last_used_at'] === null ? Inline::muted('Noch nie') : Inline::time((int)$a['last_used_at']),
            'status' => !(bool)$a['active'] ? Inline::badge('Abgeschaltet') : ($this->node->apps()->isBlocked($a) ? Inline::badge('Konto gesperrt', 'danger') : ((bool)$a['webhook_paused'] ? Inline::badge('Meldungen ruhen', 'warning') : (($a['webhook_error'] ?? null) !== null ? Inline::badge('Meldungen gestört', 'warning') : Inline::badge(match (true) { (bool)$a['portal'] => 'Portal des Staates', (bool)$a['read_only'] => 'Darf nur lesen', default => 'Aktiv' }, 'success')))),
        ], $apps), 'Noch keine Anwendungen.')], 'Eigene Programme, Bots und Spielwelten handeln über eine Schnittstelle für eine Figur, eine Behörde oder ein Unternehmen.', [new Button('Anwendung anschließen', 'anwendungen/neu', [], 'plus', true), new Button('Schnittstelle nachschlagen', 'anwendungen/schnittstelle', [], 'book'), new Button('Programme mit KI', 'anwendungen/ki', [], 'robot')]);
    }

    private function app(Context $c): Page|Response
    {
        $apps = $this->node->apps();
        $new = $c->param('id') === 'neu';
        $app = $new ? null : $apps->get($c->state, $c->param('id'));
        if ($app !== null && !self::mayApp($c, $app)) {
            throw UserError::denied();
        }
        $route = 'anwendungen/' . $c->param('id');
        $owners = $this->appOwners($c);
        if ($new && $owners === []) {
            throw UserError::denied('Du brauchst eine Figur oder ein Amt mit der Befugnis „Anwendungen anschließen“.');
        }
        if ($c->isPost()) {
            return $this->changeApp($c, $app, $owners, $route);
        }
        $blocks = [];
        $fresh = $c->session->get('app-secret');
        if (\is_array($fresh) && $app !== null && ($fresh['id'] ?? '') === $app['id']) {
            $c->session->set('app-secret', null);
            $blocks[] = Block::notice('Kopiere die Schlüssel jetzt. Sie werden nur dieses eine Mal angezeigt.', 'warning');
            $blocks[] = Block::copy('Zugangsschlüssel', $fresh['token'], 'Die Anwendung schickt ihn bei jeder Anfrage mit: Authorization: Bearer …');
            if (isset($fresh['secret'])) {
                $blocks[] = Block::copy('Geheimnis für Meldungen', $fresh['secret'], 'Damit prüft die Anwendung, dass Meldungen von hier stammen.');
            }
        }
        $topics = $this->topics($c);
        $draft = $new && $c->isGameMaster() ? $this->node->portals()->proposal($c->state, $c->query('bereich')) : null;
        $form = [
            Field::text('name', 'Name', $c->old('name', $app['name'] ?? $draft['name'] ?? ''), ['required' => true, 'max' => 100, 'placeholder' => 'Brauereisteuerung']),
            $new ? Field::select('entity', 'Handelt für', $owners, $c->old('entity', $c->query('fuer') ?: ($draft['entity'] ?? '')), ['required' => true]) : Field::make('static', 'entity', 'Handelt für', $app['entity_name']),
            Field::checks('topics', 'Meldungen', $topics, (array)$c->old('topics', $app['topics'] ?? $draft['topics'] ?? [])),
            Field::text('webhook', 'Adresse für Meldungen', $c->old('webhook', $app['webhook_url'] ?? ''), ['max' => 500, 'placeholder' => 'https://', 'help' => 'Hierhin schickt der Server jede neue Meldung (Webhook). Ohne Adresse holt die Anwendung Meldungen selbst ab.']),
            ...($new ? [] : [Field::checkbox('active', 'Eingeschaltet', (bool)$c->old('active', (bool)$app['active']))]),
            Field::checkbox('read_only', 'Darf nur lesen', (bool)$c->old('read_only', $app['read_only'] ?? false), ['help' => 'Der Zugangsschlüssel kann dann nichts verändern, auch wenn die Befugnisse mehr zulassen. Das passt für Anzeigen und Auswertungen.']),
            Field::make('number', 'rate', 'Anfragen je Minute', $c->old('rate', (string)($app['rate_limit'] ?? Apps::RATE)), ['min' => Apps::RATE_MIN, 'max' => Apps::RATE_MAX, 'help' => 'Wer mehr schickt, bekommt eine Fehlermeldung mit der Wartezeit.']),
            ...(!$c->isOperator() || ($app !== null && !$app['portal'] && !\in_array($app['entity_kind'], Entity::AUTHORITIES, true)) ? [] : [Field::checkbox('portal', 'Eigenes Portal des Staates', (bool)$c->old('portal', $app['portal'] ?? $draft !== null), ['help' => 'Nur für das Bürgerportal oder die Website deines Staates. Es führt Bereiche, entscheidet deren Vorgänge und erscheint Nutzern als Portal des Staates. Ein Programm mit KI ist kein Portal.'])]),
            ...StateScreen::scopeFields($c, (array)$c->old('scopes', $app['scopes'] ?? $draft['scopes'] ?? [])),
        ];
        if ($app !== null && $this->node->apps()->isBlocked($app)) {
            $blocks[] = Block::notice('Das Konto hinter dieser Anwendung ist gesperrt oder gelöscht. Solange das so ist, kann sie nichts tun und bekommt keine Meldungen.', 'warning');
        }
        if ($app !== null && (bool)$app['webhook_paused']) {
            $blocks[] = Block::notice('Meldungen ruhen. Die Adresse hat ' . Apps::SLOW_TIMES . ' Mal hintereinander zu langsam geantwortet. Sie soll jede Meldung in höchstens drei Sekunden annehmen und erst danach bearbeiten.', 'warning');
            $blocks[] = Block::form($route, [], 'Zustellung wieder aufnehmen', ['id' => 'resume', 'style' => '']);
        } elseif ($app !== null && $app['webhook_error'] !== null) {
            $blocks[] = Block::notice('Die Adresse für Meldungen antwortet nicht: ' . $app['webhook_error'], 'warning');
        }
        $blocks[] = Block::form($route, $form, $new ? 'Anschließen' : 'Speichern', ['id' => 'save', 'cancel' => 'anwendungen']);
        if ($app !== null) {
            $blocks[] = Block::section('Zugang', [
                Block::copy('Adresse der Schnittstelle', $this->node->config->urls->endpoint('api', $c->state)),
                ...($this->node->mcp()->isEnabled($c->state) ? [Block::copy('Adresse für Programme mit KI', $this->node->mcp()->url($c->state))] : []),
                Block::buttons([new Button('Schnittstelle nachschlagen', 'anwendungen/schnittstelle', [], 'book')]),
                Block::form($route, [], 'Neuen Zugangsschlüssel erzeugen', ['id' => 'token', 'style' => '', 'confirm' => 'Der alte Zugangsschlüssel gilt dann nicht mehr. Fortfahren?']),
                Block::form($route, [], 'Anwendung entfernen', ['id' => 'remove', 'style' => 'danger', 'confirm' => 'Die Anwendung verliert sofort den Zugang. Fortfahren?']),
            ]);
        }

        $persons = $app !== null && $app['portal'] && $c->isGameMaster() && \MuLink\Identity\Authority::covers($app['scopes'], 'credential.issue') ? [new Button('Verknüpfte Personen', "anwendungen/{$app['id']}/personen", [], 'users')] : [];

        return new Page($new ? 'Anwendung anschließen' : $app['name'], $blocks, $draft === null ? '' : 'Angekreuzt ist nur, was das Portal für seine Bereiche braucht.' . ($c->isOperator() ? '' : ' Als Portal des Staates kennzeichnet es ein Betreiber.'), $persons, ['anwendungen' => 'Anwendungen']);
    }

    /** Themen, die eine Anwendung bekommen kann. @return array<string, string> */
    private function topics(Context $c): array
    {
        $mail = $this->node->areas()->hasTopic($c->state, 'mail.received') ? ['mail.received' => 'Eingehende Post'] : [];

        $cases = [];
        foreach ($this->node->definitions()->active($c->state) as $type => $definition) {
            if ($this->node->areas()->portalFor($c->state, $type) !== null) {
                $cases['case.' . $type] = 'Vorgänge: ' . $definition->title();
            }
        }

        return ['*' => 'Alles', 'case.*' => $cases === [] ? 'Vorgänge' : 'Alle Vorgänge'] + $cases + $mail + ['credential.received' => 'Neue Nachweise', 'person.*' => 'Verknüpfte Personen'] + $this->node->modules()->topics($c->state);
    }

    /**
     * Niemand gibt über eine Anwendung mehr weiter, als er selbst darf. Meldungen zählen mit: Sie tragen Inhalte, und wer
     * ein Thema bekommt, darf die Vorgänge dazu lesen.
     *
     * @param list<string> $scopes
     * @param list<string> $topics
     */
    private function mayHand(Context $c, Entity $entity, array $scopes, array $topics): void
    {
        if ($c->isOperator() || $c->isGameMaster()) {
            return;
        }
        StateScreen::mayGrant($c, $scopes, $entity);
        $passes = fn (string $scope): bool => $c->figure() !== null && $this->node->authority()->mayPass($c->actor(), $entity, $scope, false);
        foreach ($topics as $topic) {
            $definition = $this->node->definitions()->find(\substr($topic, 5));
            $allowed = match (true) {
                $topic === 'mail.received' => $passes('mail.send'),
                Stream::matches(['person.*'], $topic) => $passes('credential.issue'),
                \str_starts_with($topic, 'case.') && $definition !== null => \array_filter(\array_keys($definition->actions()), static fn (string $action): bool => $passes($definition->scope($action))) !== [],
                // Öffentliche Ereignisse kann jeder lesen.
                !Stream::matches([$topic], 'mail.received') && !Stream::matches([$topic], 'credential.received') && $topic !== '*' && !\str_starts_with($topic, 'case.') => true,
                default => $passes('*'),
            };
            if (!$allowed) {
                throw new UserError('Meldungen enthalten Inhalte. Deshalb kannst du nur Meldungen weitergeben, die du selbst lesen darfst.', 'topics');
            }
        }
    }

    /** @param array<string, mixed>|null $app @param array<string, string> $owners */
    private function changeApp(Context $c, ?array $app, array $owners, string $route): Response
    {
        $apps = $this->node->apps();
        if ($c->form() === 'save') {
            $entityId = $app['entity_id'] ?? $c->post('entity');
            if ($app === null && !isset($owners[$entityId])) {
                throw new UserError('Bitte wähle, für wen die Anwendung handelt.', 'entity');
            }
            $entity = $this->node->entities()->local($entityId);
            $scopes = $c->postList('scopes');
            // Beibehalten darf man, was schon erteilt war. Eine neue Adresse gibt dagegen alles an jemand anderen weiter.
            $moved = $app !== null && $c->post('webhook') !== '' && $c->post('webhook') !== $app['webhook_url'];
            // Darf ein Schlüssel nicht mehr nur lesen, gewinnt er alle seine Befugnisse neu.
            $widened = $app !== null && $app['read_only'] && $c->post('read_only') !== '1';
            $rate = $c->post('rate') === '' ? Apps::RATE : (int)$c->post('rate');
            if ($rate < Apps::RATE_MIN || $rate > Apps::RATE_MAX) {
                throw new UserError('Bitte gib eine Zahl von ' . Apps::RATE_MIN . ' bis ' . Apps::RATE_MAX . ' an.', 'rate');
            }
            $this->mayHand($c, $entity, \array_values(\array_diff($scopes, $moved || $widened ? [] : $app['scopes'] ?? [])), \array_values(\array_diff($c->postList('topics'), $moved ? [] : $app['topics'] ?? [])));
            // Der Host dieser Adresse gilt Nutzern als Portal des Staates.
            if ($app !== null && $app['portal'] && $moved && !$c->isOperator()) {
                throw new UserError('Die Adresse eines Portals ändert nur ein Betreiber.', 'webhook');
            }
            $portal = $c->isOperator() ? $c->post('portal') === '1' : null;
            if ($app === null) {
                $created = $apps->create($c->state, $entity, $c->post('name'), $scopes, $c->postList('topics'), $c->post('webhook'), $c->post('read_only') === '1', $rate, $portal === true, $c->accountId());
                $c->session->set('app-secret', $created);
                $this->log($c, 'app.create', ['name' => $c->post('name')]);
                if ($portal === true) {
                    $this->log($c, 'app.portal', ['name' => $c->post('name')]);
                }

                return $c->redirect('anwendungen/' . $created['id'], 'Die Anwendung ist angeschlossen.');
            }
            $topics = [...$c->postList('topics'), ...\array_values(\array_diff($app['topics'], \array_keys($this->topics($c)), $c->postList('topics')))];
            $apps->update($c->state, $app['id'], $c->post('name'), StateScreen::keepHidden($c, $app['scopes'], $scopes), $topics, $c->post('webhook'), $c->post('active') === '1', $c->post('read_only') === '1', $rate, $portal);
            $this->log($c, 'app.update', ['name' => $app['name']]);
            if ($portal !== null && $portal !== $app['portal']) {
                $this->log($c, $portal ? 'app.portal' : 'app.portal.end', ['name' => $app['name']]);
            }

            return $c->redirect($route, 'Gespeichert.');
        }
        if ($app !== null && $c->form() === 'token') {
            // Wer den Schlüssel in der Hand hat, kann alles, was die Anwendung kann.
            $this->mayHand($c, $this->node->entities()->local($app['entity_id']), $app['scopes'], $app['topics']);
            $c->session->set('app-secret', ['id' => $app['id'], 'token' => $apps->renewToken($c->state, $app['id'])]);
            $this->log($c, 'app.token', ['name' => $app['name']]);

            return $c->redirect($route, 'Der alte Zugangsschlüssel ist ungültig.');
        }
        if ($app !== null && $c->form() === 'resume') {
            $apps->resume($c->state, $app['id']);

            return $c->redirect($route, 'Die Zustellung geht weiter. Verpasste Meldungen folgen.');
        }
        if ($app !== null && $c->form() === 'remove') {
            $apps->remove($c->state, $app['id']);
            $this->log($c, 'app.remove', ['name' => $app['name']]);

            return $c->redirect('anwendungen', 'Die Anwendung ist entfernt.');
        }
        throw UserError::notFound('Diese Aktion');
    }

    // Automatik

    /** Teilnehmer, für die jemand eine Aktion automatisieren darf. @return array<string, string> */
    private static function parties(Context $c, string $scope): array
    {
        $kinds = ['state', 'institution', 'company', 'bank', 'organization'];
        $options = \array_filter($c->principalOptions($scope === 'x' ? null : $scope, $kinds), static fn (string $id): bool => $scope === 'x' || $c->holds($id, $scope), \ARRAY_FILTER_USE_KEY);
        if ($c->isGameMaster()) {
            foreach ($c->node->entities()->search($c->state, '', $kinds, $c->state->id, 500) as $entity) {
                $options[$entity->id] ??= "{$entity->name} ({$entity->kindTitle()})";
            }
        }

        return $options;
    }

    /** Eine Regel überdauert das Amt. Für den Staat legt sie deshalb nur an, wer dort selbst ein Amt hat. */
    private function mayRule(Context $c, string $partyId, Definition $definition, string $action): bool
    {
        return $c->isGameMaster() || $c->holds($partyId, $definition->scope($action));
    }

    private function rules(Context $c): Page|Response
    {
        $rules = [];
        foreach ($this->node->automations()->list($c->state) as $rule) {
            $definition = $this->node->definitions()->find($rule['type']);
            if ($definition !== null && $this->node->definitions()->isActive($c->state, $rule['type']) && $this->mayRule($c, $rule['party_id'], $definition, $rule['action'])) {
                $rules[] = $rule + ['definition' => $definition];
            }
        }
        if ($c->isPost()) {
            foreach ($rules as $rule) {
                if ($rule['id'] === $c->post('id')) {
                    $this->node->automations()->remove($c->state, $rule['id']);
                    $this->log($c, 'automation.remove', ['title' => $rule['title']]);

                    return $c->redirect('automatik', 'Die Regel ist gelöscht.');
                }
            }
            throw UserError::notFound('Diese Regel');
        }
        $types = [];
        foreach ($this->node->definitions()->active($c->state) as $definition) {
            if ($this->node->areas()->portalFor($c->state, $definition->type()) !== null) {
                continue;
            }
            $definition = $this->node->ui()->shown($c->state, $definition);
            $types[] = ['title' => $definition->title(), 'text' => $definition->description(), 'route' => 'automatik/neu/' . \rawurlencode($definition->type())];
        }
        \usort($types, static fn (array $a, array $b): int => \strcoll($a['title'], $b['title']));

        return new Page('Automatik', [
            Block::table(['title' => 'Regel', 'when' => 'Wenn', 'then' => 'Dann', 'last' => 'Zuletzt', 'status:clear' => 'Stand'], \array_map(function (array $r) use ($c): array {
                $definition = $r['definition'];

                return [
                    '_route' => 'automatik/' . $r['id'], 'title' => Inline::stack($r['title'], $this->node->entities()->find($r['party_id'])?->name), 'when' => Inline::stack("{$definition->title()}: " . ($definition->state($r['on_status'])['title'] ?? $r['on_status']), self::idle($r)),
                    'then' => (string)($definition->action($r['action'])['title'] ?? $r['action']), 'last' => $r['last_run_at'] === null ? Inline::muted('Noch nie') : Inline::time((int)$r['last_run_at']),
                    'status' => match (true) {
                        !(bool)$r['active'] => Inline::badge('Aus'),
                        $this->node->areas()->portalFor($c->state, $r['type']) !== null => Inline::stack(Inline::badge('Ruht', 'neutral'), 'Neue Vorgänge bearbeitet das Portal'),
                        $this->node->automations()->isRunning($r) => Inline::stack(Inline::badge('Aktiv', 'success'), 'Bearbeitet wartende Vorgänge'),
                        $r['last_error'] !== null => Inline::stack(Inline::badge('Fehler', 'danger'), $r['last_error']),
                        default => Inline::badge('Aktiv', 'success'),
                    },
                ];
            }, $rules), 'Noch keine Regeln. Ohne Regeln entscheiden Menschen über jeden Vorgang.'),
            Block::section('Neue Regel', [Block::details('Für welche Art von Vorgang?', [Block::items($types)], $rules === [])]),
        ], 'Regeln erledigen wiederkehrende Entscheidungen' . ($this->node->areas()->isBuiltin($c->state, 'visa') ? ', etwa die Freigabe von Touristenvisa für befreundete Staaten.' : '.'));
    }

    private function rule(Context $c): Page|Response
    {
        $rule = null;
        if ($c->param('id') !== '') {
            foreach ($this->node->automations()->list($c->state) as $candidate) {
                $rule = $candidate['id'] === $c->param('id') ? $candidate : $rule;
            }
            $rule ?? throw UserError::notFound('Diese Regel');
        }
        $type = $rule['type'] ?? $c->param('type');
        $definition = $this->node->definitions()->find($type);
        if ($definition === null || !$this->node->definitions()->isActive($c->state, $type)) {
            throw UserError::notFound('Diese Vorgangsart');
        }
        $definition = $this->node->ui()->shown($c->state, $definition);
        if ($rule !== null && !$this->mayRule($c, $rule['party_id'], $definition, $rule['action'])) {
            throw UserError::denied();
        }
        $route = $rule === null ? 'automatik/neu/' . $type : 'automatik/' . $rule['id'];
        $steps = [];
        foreach ($definition->actions() as $name => $action) {
            if ($name === 'open' || ($action['internal'] ?? false) === true) {
                continue;
            }
            foreach ((array)($action['from'] ?? []) as $from) {
                $steps["{$from}|{$name}"] = ($definition->state($from)['title'] ?? $from) . ' → ' . $action['title'];
            }
        }
        $step = $rule === null ? ($c->isPost() || $c->error !== null ? $c->post('step') : $c->query('schritt')) : "{$rule['on_status']}|{$rule['action']}";
        $crumbs = ['automatik' => 'Automatik'];
        if (!isset($steps[$step])) {
            return new Page('Neue Regel', [Block::form($route, [
                Field::select('schritt', 'Wenn der Vorgang diesen Stand erreicht, dann', $steps, '', ['required' => true, 'help' => 'Links steht der Stand, rechts die Aktion.']),
            ], 'Weiter', ['method' => 'get'])], $definition->title(), [], $crumbs);
        }
        [$status, $name] = \explode('|', $step, 2);
        $action = $definition->action($name);
        $fields = self::ruleFields($action['fields'] ?? []);
        $parties = self::parties($c, $definition->scope($name));
        if ($rule !== null) {
            $parties += [$rule['party_id'] => $this->node->entities()->find($rule['party_id'])->name ?? ''];
        }
        $numbers = ['' => 'Keine Grenze'];
        $money = [];
        foreach ($definition->fields() as $field) {
            if (\in_array($field['type'], ['integer', 'decimal', 'money'], true)) {
                $numbers[$field['name']] = $field['title'];
                if ($field['type'] === 'money') {
                    $money[] = $field['name'];
                }
            }
        }
        $units = $money === [] ? [] : $this->node->ui()->currencies($c->state);
        if ($c->isPost()) {
            if (!isset($parties[$c->post('party')]) || !$this->mayRule($c, $c->post('party'), $definition, $name)) {
                throw new UserError('Bitte wähle, für wen die Regel gilt.', 'party');
            }
            $data = CaseForm::data($c, $fields);
            foreach ($fields as $f) {
                if (($f['required'] ?? false) === true && !isset($data[$f['name']])) {
                    throw new UserError("Bitte fülle „{$f['title']}“ aus.", $f['name']);
                }
                if (($f['relative'] ?? false) === true && isset($data[$f['name']])) {
                    $data[$f['name']] = "+{$data[$f['name']]}d";
                }
            }
            $conditions = \array_filter(['states' => \array_values(\array_intersect($c->postList('states'), \array_keys($c->partnerOptions())))]);
            if ($c->post('maxField') !== '') {
                if (!isset($numbers[$c->post('maxField')])) {
                    throw new UserError('Bitte wähle eine Angabe für die Grenze.', 'maxField');
                }
                $conditions += ['maxField' => $c->post('maxField'), 'maxValue' => CaseForm::decimal($c->post('maxValue'), 'Höchstens', 'maxValue')];
                if ($units !== [] && \in_array($c->post('maxField'), $money, true)) {
                    if (!isset($units[$c->post('maxUnit')])) {
                        throw new UserError('Bitte wähle die Währung der Grenze.', 'maxUnit');
                    }
                    $conditions['maxUnit'] = $c->post('maxUnit');
                }
            }
            if ($c->post('idleDays') !== '') {
                if (!\ctype_digit($c->post('idleDays')) || \strlen($c->post('idleDays')) > 3) {
                    throw new UserError('Möglich sind 1 bis ' . Automations::MAX_DAYS . ' Tage.', 'idleDays');
                }
                $conditions['idleDays'] = (int)$c->post('idleDays');
            }
            $id = $this->node->automations()->save($c->state, $rule['id'] ?? null, $c->post('title'), $type, $status, $c->post('party'), $name, $data, $conditions, $rule === null || $c->post('active') === '1');
            $this->log($c, 'automation.save', ['title' => $c->post('title') ?: $definition->title()]);
            $saved = $this->node->automations()->get($c->state, $id);
            $open = $saved !== null && (bool)$saved['active'] && $this->node->automations()->waiting($c->state, $saved)['count'] > 0;

            return $c->redirect($open ? "automatik/{$id}/wartende" : 'automatik', 'Die Regel ist gespeichert. Sie gilt für alles, was ab jetzt diesen Stand erreicht.');
        }
        $values = $rule['data'] ?? [];
        foreach ($fields as $f) {
            if (($f['relative'] ?? false) === true && \is_string($values[$f['name']] ?? null)) {
                $values[$f['name']] = (int)\trim($values[$f['name']], '+d');
            }
        }
        $partners = $c->partnerOptions();
        $form = [
            Field::hidden('step', $step),
            Field::make('static', 'when', 'Ablauf', $steps[$step]),
            Field::text('title', 'Bezeichnung', $c->old('title', $rule['title'] ?? ''), ['max' => 200, 'placeholder' => $definition->title() . ': ' . $action['title']]),
            Field::select('party', 'Handelt für', $parties, $c->old('party', $rule['party_id'] ?? ''), ['required' => true]),
            ...($fields === [] ? [] : [Block::fieldset('Angaben', CaseForm::fields($c, $fields, $values))]),
            Block::fieldset('Bedingungen', [
                ...($partners === [] ? [] : [Field::checks('states', 'Nur bei diesen Staaten', $partners, (array)$c->old('states', $rule['conditions']['states'] ?? []), ['help' => 'Ohne Auswahl gilt die Regel für alle.'])]),
                ...(\count($numbers) === 1 ? [] : [Field::select('maxField', 'Nur bis zu einer Grenze bei', $numbers, $c->old('maxField', $rule['conditions']['maxField'] ?? '')), Field::text('maxValue', 'Höchstens', $c->old('maxValue', \str_replace('.', ',', (string)($rule['conditions']['maxValue'] ?? ''))), ['inputmode' => 'decimal', 'max' => 30])]),
                Field::make('number', 'idleDays', 'Erst nach so vielen Tagen ohne Bearbeitung', $c->old('idleDays', (string)($rule['conditions']['idleDays'] ?? '')), ['min' => 1, 'max' => Automations::MAX_DAYS, 'help' => 'Leer: sofort. Beispiel: Bei 14 handelt die Regel, wenn sich zwei Wochen lang nichts getan hat.']),
                ...($units === [] ? [] : [Field::select('maxUnit', 'Währung der Grenze', $units, $c->old('maxUnit', $rule['conditions']['maxUnit'] ?? ''), ['help' => 'Beträge in anderen Währungen erledigt die Regel nicht.'])]),
            ]),
            ...($rule === null ? [] : [Field::checkbox('active', 'Eingeschaltet', (bool)$c->old('active', (bool)$rule['active']))]),
        ];

        return new Page($rule === null ? 'Neue Regel' : $rule['title'], [
            ...(($rule['last_error'] ?? null) === null ? [] : [Block::notice('Beim letzten Mal: ' . $rule['last_error'], 'warning')]),
            Block::form($route, $form, 'Speichern', ['cancel' => 'automatik']),
            ...($rule === null ? [] : [Block::form('automatik', [Field::hidden('id', $rule['id'])], 'Regel löschen', ['style' => 'danger', 'confirm' => 'Diese Regel löschen?'])]),
        ], $definition->title(), $rule === null || !(bool)$rule['active'] ? [] : [new Button('Wartende Vorgänge', "automatik/{$rule['id']}/wartende", [], 'clock')], $crumbs);
    }

    /** Frist einer Regel in Worten. @param array<string, mixed> $rule */
    private static function idle(array $rule): ?string
    {
        $days = (int)($rule['conditions']['idleDays'] ?? 0);

        return $days === 0 ? null : 'Nach ' . ($days === 1 ? 'einem Tag' : "{$days} Tagen") . ' ohne Bearbeitung';
    }

    private static function cases(int $count, bool $more = false): string
    {
        return ($more ? 'mindestens ' : '') . ($count === 1 ? '1 wartenden Vorgang' : \number_format($count, 0, ',', '.') . ' wartende Vorgänge');
    }

    /** Vorgänge, die schon vor der Regel warteten: Vorschau, Start und Stand des Durchgangs. */
    private function waiting(Context $c): Page|Response
    {
        $automations = $this->node->automations();
        $rule = $automations->get($c->state, $c->param('id')) ?? throw UserError::notFound('Diese Regel');
        $definition = $this->node->definitions()->find($rule['type']);
        if ($definition === null || !$this->node->definitions()->isActive($c->state, $rule['type']) || !$this->mayRule($c, $rule['party_id'], $definition, $rule['action'])) {
            throw UserError::denied();
        }
        $route = "automatik/{$rule['id']}/wartende";
        if ($c->isPost()) {
            if ($c->post('nur') === 'neue') {
                return $c->redirect('automatik', 'Die Regel gilt nur für neue Vorgänge. Die wartenden bleiben, wie sie sind.');
            }
            $started = $automations->applyToWaiting($c->state, $rule['id']);
            if ($started) {
                $this->log($c, 'automation.backlog', ['title' => $rule['title']]);
            }

            return $c->redirect($route, $started ? 'Die Regel wird jetzt auf die wartenden Vorgänge angewendet.' : 'Die Regel arbeitet die wartenden Vorgänge schon ab.', [], $started ? 'success' : 'info');
        }
        $running = $automations->isRunning($rule);
        $blocks = $rule['backlog'] === null ? [] : $this->pass($rule['backlog'], $running, $route);
        if (!(bool)$rule['active']) {
            $blocks[] = Block::notice('Die Regel ist ausgeschaltet. Schalte sie ein, um sie auf wartende Vorgänge anzuwenden.');
        } elseif (!$running) {
            ['count' => $count, 'later' => $later, 'more' => $more, 'cases' => $cases] = $automations->waiting($c->state, $rule);
            if ($count === 0) {
                $blocks[] = Block::text($more ? 'Unter den ältesten wartenden Vorgängen passt keiner auf diese Regel.' : 'Gerade wartet kein weiterer Vorgang, auf den diese Regel passt.');
            } else {
                $days = (int)($rule['conditions']['idleDays'] ?? 0);
                $blocks[] = Block::section('Auch auf wartende Vorgänge anwenden?', [
                    Block::facts(['Aktion' => (string)($definition->action($rule['action'])['title'] ?? $rule['action']), 'Handelt für' => $this->node->entities()->find($rule['party_id'])?->name, 'Frist' => self::idle($rule)]),
                    ...($later === 0 ? [] : [Block::notice(($later === $count ? 'Bei keinem davon ist die Frist schon um.' : "Bei {$later} davon ist die Frist noch nicht um.") . ' Die Regel handelt dort, sobald sich ' . ($days === 1 ? 'einen Tag' : "{$days} Tage") . ' lang nichts getan hat.')]),
                    Block::form($route, [], 'Auch auf ' . self::cases($count, $more) . ' anwenden', [
                        'confirm' => 'Die Regel auf ' . self::cases($count, $more) . ' anwenden? Das lässt sich nicht zurücknehmen.', 'secondary' => [['Nur auf neue anwenden', 'nur', 'neue']],
                    ]),
                    CaseScreen::table($c, $cases, '', $count > \count($cases) ? 'Die ersten ' . \count($cases) . ', die ältesten zuerst' : 'Die ältesten zuerst'),
                ], 'Die Regel gilt sonst nur für Vorgänge, die ab jetzt diesen Stand erreichen. ' . ($count === 1 && !$more ? 'Schon jetzt wartet ein passender Vorgang.' : 'Schon jetzt warten ' . ($more ? 'mindestens ' : '') . \number_format($count, 0, ',', '.') . ' passende Vorgänge.'));
            }
        }

        return new Page('Wartende Vorgänge', $blocks, $rule['title'], [], ['automatik' => 'Automatik', "automatik/{$rule['id']}" => $rule['title']]);
    }

    /** Stand eines Durchgangs. @param array<string, mixed> $pass @return list<Block> */
    private function pass(array $pass, bool $running, string $route): array
    {
        $handled = $pass['done'] + $pass['sent'] + $pass['later'] + $pass['skipped'];
        $total = ($pass['more'] ? 'mindestens ' : '') . $pass['total'];
        $blocks = [match (true) {
            $running => Block::notice("Die Regel arbeitet die wartenden Vorgänge im Hintergrund ab. Bisher sind es {$handled} von {$total}.", 'info', new Button('Stand neu laden', $route)),
            $pass['finished'] === null => Block::notice("Der Durchgang ist stehen geblieben. Bearbeitet sind {$handled} von {$total} Vorgängen. Du kannst ihn neu starten.", 'warning'),
            $pass['stopped'] => Block::notice("Der Durchgang endete, weil die Regel geändert wurde. Bearbeitet sind {$handled} von {$total} Vorgängen.", 'warning'),
            default => Block::notice('Die Regel hat alle wartenden Vorgänge durchgesehen.', 'success'),
        }];
        $facts = ['Erledigt' => $pass['done']] + \array_filter(['Wird übermittelt' => $pass['sent'], 'Frist läuft noch' => $pass['later'], 'Übersprungen' => $pass['skipped']]);
        $gone = !$running && $pass['finished'] !== null && !$pass['stopped'] ? $pass['total'] - $handled : 0;
        $blocks[] = Block::section('Letzter Durchgang', [
            Block::facts(['Beginn' => Inline::time($pass['started']), 'Ende' => $pass['finished'] === null ? null : Inline::time($pass['finished'])] + \array_map(\strval(...), $facts)),
            ...($gone > 0 ? [Block::text(($gone === 1 ? '1 Vorgang wartete' : "{$gone} Vorgänge warteten") . ' nicht mehr, als die Regel an der Reihe war.')] : []),
            ...($pass['reasons'] === [] ? [] : [Block::details('Übersprungene Vorgänge', [Block::table(['title' => 'Vorgang', 'reason:clear' => 'Grund'], \array_map(static fn (array $r): array => [
                '_route' => 'vorgaenge/' . $r['case'], 'title' => $r['title'], 'reason' => $r['reason'],
            ], $pass['reasons']), '', $pass['skipped'] > \count($pass['reasons']) ? 'Die ersten ' . \count($pass['reasons']) . ' von ' . $pass['skipped'] : '')], $pass['skipped'] <= 10)]),
        ]);

        return $blocks;
    }

    /**
     * Felder einer Aktion für eine Regel. Ein Datum wird zum Abstand in Tagen, Dateien und Listen entfallen.
     *
     * @param list<array<string, mixed>> $fields
     * @return list<array<string, mixed>>
     */
    private static function ruleFields(array $fields): array
    {
        $result = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'date') {
                $f = ['type' => 'integer', 'title' => $f['title'] . ' (Tage ab heute)', 'relative' => true, 'min' => 0, 'max' => 9999, 'help' => 'Beispiel: 90 steht für heute in 90 Tagen.'] + $f;
            } elseif (\in_array($f['type'], ['files', 'list', 'datetime', 'reference'], true)) {
                if (($f['required'] ?? false) === true) {
                    throw new UserError("Diese Aktion braucht jedes Mal eigene Angaben („{$f['title']}“) und eignet sich nicht für eine Regel.");
                }
                continue;
            }
            $result[] = $f;
        }

        return $result;
    }
}
