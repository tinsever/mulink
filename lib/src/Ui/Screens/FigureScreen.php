<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Identity\Login;
use MuLink\Support\Clock;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Figuren: anlegen, bearbeiten, Ämter, eigene Vollmachten, Freigaben, Umzug. */
final class FigureScreen extends Screen
{
    public function register(Ui $ui): void
    {
        $o = ['nav' => 'figuren'];
        $ui->route('figuren', $this->list(...), $o);
        $ui->route('figuren/neu', $this->create(...), $o);
        $ui->route('figuren/alle', $this->all(...), ['nav' => 'alle-figuren', 'gameMaster' => true]);
        $ui->route('figuren/{id}', $this->show(...), $o);
        $ui->nav('personal', 'figuren', 'Figuren', 'figuren', ['icon' => 'user', 'sort' => 50]);
        $ui->nav('state', 'alle-figuren', 'Alle Figuren', 'figuren/alle', ['icon' => 'users', 'under' => 'figuren', 'visible' => static fn (Context $c): bool => $c->isGameMaster()]);
    }

    private function list(Context $c): Page
    {
        $active = $c->figure()?->id;
        $items = [];
        foreach ($this->node->entities()->controlledBy($c->accountId(), $c->state) as $figure) {
            $offices = \array_map(static fn (array $o): string => "{$o['title']} ({$o['principal_name']})", $this->node->authority()->officesOf($figure->id));
            $items[] = [
                'title' => $figure->name, 'entity' => $figure, 'route' => 'figuren/' . $figure->id, 'text' => $offices === [] ? '' : \implode(', ', $offices),
                'meta' => \array_values(\array_filter([$figure->address, $figure->kind === 'player' ? Inline::badge($figure->kindTitle()) : null, $figure->id === $active ? Inline::badge('Aktiv', 'success') : null, $figure->status === 'active' ? null : Inline::badge($figure->status === 'moved' ? 'Umgezogen' : 'Ruht')])),
                'actions' => $figure->id === $active || $figure->status !== 'active' ? [] : [Inline::post('Mit dieser Figur handeln', 'figur-wechseln', ['figure' => $figure->id, 'back' => 'figuren'])],
            ];
        }

        return new Page('Figuren', [Block::items($items, 'Du hast noch keine Figur.')], 'Andere sehen nur die einzelne Figur. Welche Figuren zu dir gehören, weiß nur dieser Server.', $c->session->mayCreateFigures() ? [new Button('Figur anlegen', 'figuren/neu', [], 'plus', true)] : []);
    }

    private function all(Context $c): Page
    {
        $search = \mb_substr($c->query('suche'), 0, 100);
        $rows = [];
        $figures = \array_slice($this->node->entities()->listLocal($c->state, ['person', 'player'], false, $search), 0, 300);
        $holders = $this->node->entities()->accountsByEntity(\array_map(static fn (Entity $f): string => $f->id, $figures));
        $names = $c->session->namesOfAccounts(\array_merge(...\array_values($holders)));
        foreach ($figures as $figure) {
            $accounts = \array_map(static fn (string $id): string => $names[$id] ?? 'Gelöschtes Konto', $holders[$figure->id] ?? []);
            $rows[] = ['_route' => 'figuren/' . $figure->id, 'name' => Inline::entity($figure, false), 'kind' => $figure->kindTitle(), 'account' => $accounts === [] ? Inline::badge('Kein Konto', 'warning') : \implode(', ', $accounts), 'status' => match ($figure->status) { 'active' => '', 'moved' => Inline::badge('Umgezogen'), default => Inline::badge('Ruht') }];
        }

        return new Page('Alle Figuren', [
            Block::form('figuren/alle', [Field::make('search', 'suche', 'Suche', $search)], 'Suchen', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::table(['name' => 'Name', 'kind:clear' => 'Art', 'account:clear' => 'Konto', 'status' => ''], $rows, 'Keine Figuren gefunden.'),
        ], 'Die Zuordnung zu Konten sieht nur die Spielleitung. Behandle sie vertraulich.', [new Button('Figur anlegen', 'figuren/neu', [], 'plus', true)]);
    }

    private function create(Context $c): Page|Response
    {
        if (!$c->session->mayCreateFigures() && !$c->isGameMaster()) {
            throw UserError::denied('Du darfst keine weiteren Figuren anlegen.');
        }
        if ($c->isPost()) {
            $account = $c->accountId();
            if ($c->isGameMaster() && $c->post('account') !== '') {
                $account = $c->session->findAccount($c->post('account')) ?? throw new UserError('Dieses Konto gibt es nicht.', 'account');
            }
            $kind = $c->post('kind') === 'player' ? 'player' : 'person';
            if ($kind === 'player' && $account !== $c->accountId()) {
                throw new UserError('Selbst auftreten kann nur jeder für sich. Lege für ein anderes Konto eine Figur an.', 'kind');
            }
            $profile = ['description' => $c->post('description'), 'title' => $c->post('title'), 'pronouns' => $c->post('pronouns'), 'image' => StateScreen::readImage($c, 'image') ?? ''];
            $figure = $this->node->db->transaction(function () use ($c, $kind, $profile, $account): Entity {
                if (!$c->isGameMaster()) {
                    $this->node->quotas()->requireFigure($account);
                    $this->node->quotas()->spend($account, ['entities' => 1]);
                }

                return $this->node->entities()->create($c->state, $kind, $c->post('name'), $c->post('local_name') ?: null, $profile, $c->post('listed') === '1', $account);
            });
            if ($account === $c->accountId()) {
                $c->switchFigure($figure->id);
            }
            $back = $c->post('back');

            return $c->redirect($account === $c->accountId() && \preg_match('#^[a-z0-9/._-]+$#i', $back) === 1 ? $back : 'figuren/' . $figure->id, "{$figure->name} ist angelegt." . ($account === $c->accountId() ? ' Deine ersten Schritte stehen auf der Übersicht.' : ''));
        }

        return new Page('Figur anlegen', [Block::form('figuren/neu', [
            Field::radio('kind', 'Wer tritt auf?', [
                'person' => ['Eine Figur im Spiel', 'Sie kann Ämter übernehmen und Anträge stellen.'],
                'player' => ['Ich selbst als Spieler', 'Andere sehen dann, dass hier ein Mensch schreibt und keine Figur. Welche Figuren zu dir gehören, bleibt verborgen, außer du schreibst es selbst in die Beschreibung.'],
            ], (string)$c->old('kind', 'person'), ['required' => true]),
            Field::text('name', 'Name', $c->old('name'), ['required' => true, 'max' => 120, 'autocomplete' => 'off']),
            Field::text('local_name', 'Adresse vor dem @', $c->old('local_name'), ['max' => 40, 'help' => "Ohne Angabe wird sie aus dem Namen gebildet. Dahinter steht @{$c->state->address}. Sie lässt sich später nicht ändern."]),
            Field::text('title', 'Titel oder Beruf', $c->old('title'), ['max' => 120]), Field::text('pronouns', 'Pronomen', $c->old('pronouns'), ['max' => 40]),
            Field::textarea('description', 'Beschreibung', $c->old('description'), ['max' => 5000, 'rows' => 5]), Field::file('image', 'Bild', ['help' => 'PNG, JPEG oder WebP bis 250 KB.', 'accept' => 'image/png,image/jpeg,image/webp']),
            Field::checkbox('listed', 'Im Adressbuch zeigen', (bool)$c->old('listed', true), ['help' => 'Verborgene Figuren findet nur, wer die genaue Adresse kennt.']),
            ...($c->isGameMaster() ? [Field::text('account', 'Für ein anderes Konto', $c->old('account'), ['help' => 'Kontoname. Für eine eigene Figur bleibt das Feld leer.'])] : []),
            Field::hidden('back', (string)$c->old('back', $c->query('zurueck'))),
        ], 'Anlegen', ['cancel' => 'figuren'])], '', [], ['figuren' => 'Figuren']);
    }

    private function show(Context $c): Page|Response
    {
        $figure = $this->node->entities()->findLocal($c->param('id'));
        if ($figure === null || $figure->stateId !== $c->state->id || !\in_array($figure->kind, ['person', 'player'], true)) {
            throw UserError::notFound('Diese Figur');
        }
        $player = $figure->kind === 'player';
        $own = $this->node->entities()->isController($figure->id, $c->accountId());
        if (!$own && !$c->isGameMaster()) {
            throw UserError::denied('Diese Figur gehört nicht zu deinem Konto.');
        }
        $route = 'figuren/' . $figure->id;
        if ($c->isPost()) {
            return $this->change($c, $figure, $own, $route);
        }
        $blocks = [];
        if ($figure->status !== 'active') {
            $what = $player ? 'Dieser Spieler' : 'Diese Figur';
            $blocks[] = Block::notice($figure->status === 'moved' ? "{$what} ist in einen anderen Staat umgezogen." : "{$what} ruht. Post empfangen und handeln geht erst nach dem Aktivieren.", 'warning');
        }
        $authority = $this->node->authority();
        $rows = [];
        foreach ($authority->mandates($figure->id) as $m) {
            if ($m['id'] === '') {
                continue; // Das dürfen alle. Abgeben lässt es sich nicht.
            }
            $rows[] = [
                'title' => $m['title'], 'principal' => self::principal($m), 'kind' => $m['position_id'] !== null ? 'Amt' : 'Vollmacht', 'until' => $m['until'] === null ? 'Unbefristet' : Inline::day((int)$m['until']),
                'action' => Inline::post($m['position_id'] !== null ? 'Zurücktreten' : 'Niederlegen', $route, ['_form' => 'resign', 'mandate' => $m['id']], '', "„{$m['title']}“ wirklich aufgeben? Die Befugnisse enden sofort."),
            ];
        }
        // Ämter und Vollmachten haben nur Figuren. Wer selbst auftritt, spricht für niemanden sonst.
        $blocks[] = $player ? Block::notice('Hier trittst du selbst auf. Ämter und Vollmachten gibt es nur für Figuren.') : Block::section('Ämter und Vollmachten', [Block::table(['title' => 'Bezeichnung', 'principal' => 'Handelt für', 'kind:clear' => 'Art', 'until' => 'Bis', 'action' => ''], $rows, 'Noch keine Ämter.')]);
        $given = [];
        foreach ($authority->history($figure->id) as $m) {
            if ($m['ended_at'] === null && ($m['until'] === null || (int)$m['until'] >= $this->node->clock->now())) {
                $given[] = ['holder' => (string)$m['holder_name'], 'title' => $m['title'], 'until' => $m['until'] === null ? 'Unbefristet' : Inline::day((int)$m['until']), 'action' => Inline::post('Entziehen', $route, ['_form' => 'end', 'mandate' => $m['id']], '', 'Diese Vollmacht entziehen?')];
            }
        }
        $scopes = ['*' => 'Alles'] + ($this->node->areas()->isBuiltin($c->state, 'mail') ? ['mail.send' => 'Post lesen und schreiben'] : []);
        foreach ($this->node->areas()->openable($c->state) as $definition) {
            $scopes[$definition->type() . '.*'] = $definition->title();
        }
        $scopes += \array_diff_key($this->node->modules()->scopes($c->state), $scopes);
        if (!$player) {
            $blocks[] = Block::section('Wer für diese Figur handeln darf', [
                Block::table(['holder' => 'Figur', 'title' => 'Vollmacht', 'until' => 'Bis', 'action' => ''], $given, 'Niemand außer dir.'),
                Block::details('Vollmacht erteilen', [Block::form($route, [
                    Field::entity('holder', 'Bevollmächtigte Figur', $c->old('holder'), ['required' => true, 'kinds' => ['person']]), Field::text('title', 'Bezeichnung', $c->old('title', 'Vollmacht', 'proxy'), ['max' => 120]), Field::checks('scopes', 'Darf', $scopes, (array)$c->old('scopes', [])),
                    Field::make('date', 'until', 'Befristet bis', $c->old('until')),
                ], 'Erteilen', ['id' => 'proxy'])], $c->form() === 'proxy'),
            ]);
        }
        $consents = \array_map(static fn (array $r): array => [
            'name' => Inline::stack($r['client_name'], (string)\parse_url($r['client_id'], \PHP_URL_HOST)), 'scopes' => \implode(', ', \array_map(static fn (string $s): string => Login::SCOPES[$s] ?? $s, $r['scopes'])), 'used' => Inline::time((int)$r['last_used_at']),
            'action' => Inline::post('Entfernen', $route, ['_form' => 'forget', 'client' => $r['client_hash']]),
        ], $this->node->login()->consents($figure->id));
        if ($consents !== [] && !$this->node->areas()->isOff($c->state, 'login')) {
            $blocks[] = Block::section('Anmeldungen bei anderen Diensten', [Block::table(['name' => 'Dienst', 'scopes' => 'Freigegeben', 'used' => 'Zuletzt', 'action' => ''], $consents)], 'Beim nächsten Mal fragt die Anmeldung wieder nach, wenn du einen Dienst entfernst.');
        }
        \array_push($blocks, ...$this->node->ui()->extensions('figure', $c, $figure));
        $edit = Block::details('Angaben bearbeiten', [Block::form($route, [
            Field::text('name', 'Name', $c->old('name', $figure->name, 'edit'), ['required' => true, 'max' => 120]), Field::text('title', 'Titel oder Beruf', $c->old('title', $figure->text('title'), 'edit'), ['max' => 120]), Field::text('pronouns', 'Pronomen', $c->old('pronouns', $figure->text('pronouns'), 'edit'), ['max' => 40]),
            Field::textarea('description', 'Beschreibung', $c->old('description', $figure->text('description'), 'edit'), ['max' => 5000, 'rows' => 5]), Field::text('website', 'Webseite', $c->old('website', $figure->text('website'), 'edit'), ['max' => 500]),
            Field::file('image', 'Neues Bild', ['help' => 'PNG, JPEG oder WebP bis 250 KB.', 'accept' => 'image/png,image/jpeg,image/webp']), ...($figure->text('image') === '' ? [] : [Field::checkbox('remove_image', 'Bild entfernen', false)]),
            Field::checkbox('listed', 'Im Adressbuch zeigen', (bool)$c->old('listed', $figure->listed, 'edit')),
        ], 'Speichern', ['id' => 'edit'])], $c->form() === 'edit' || $c->query('bearbeiten') === '1');
        // Wer zum Bearbeiten kommt, soll das Formular nicht erst suchen.
        $blocks = $c->query('bearbeiten') === '1' ? [$edit, ...$blocks] : [...$blocks, $edit];
        $blocks[] = Block::details('Umzug in einen anderen Staat', [
            Block::text("Ein Umzug verbindet zwei Figuren öffentlich miteinander. So geht es:\n\n- Lege im neuen Staat eine Figur an und trage dort bei „Umgezogen von“ die alte Adresse ein.\n- Trage dann hier bei „Umgezogen nach“ die neue Adresse ein."),
            Block::form($route, [Field::entity('from', 'Umgezogen von', $c->old('from', $figure->movedFrom === null ? '' : ($this->node->entities()->find($figure->movedFrom)->address ?? $figure->movedFrom)), ['help' => 'Alte Adresse. Lass das Feld leer, um die Angabe zu entfernen.'])], 'Herkunft speichern', ['id' => 'from', 'style' => '']),
            Block::form($route, [Field::entity('to', 'Umgezogen nach', $c->old('to'), ['help' => 'Neue Adresse. Die neue Figur muss schon auf diese hier verweisen.'])], 'Umzug abschließen', ['id' => 'to', 'style' => 'danger', 'confirm' => 'Umzug abschließen? Diese Figur handelt danach nicht mehr.']),
        ], \in_array($c->form(), ['from', 'to'], true));
        if ($c->isGameMaster()) {
            $holders = $this->node->entities()->accountsOf($figure->id);
            $names = $c->session->namesOfAccounts($holders);
            $accounts = \array_map(static fn (string $id): array => [
                'name' => $names[$id] ?? 'Gelöschtes Konto', 'action' => Inline::post('Entfernen', $route, ['_form' => 'account-remove', 'account' => $id], '', 'Diesem Konto die Figur entziehen?'),
            ], $holders);
            $blocks[] = Block::details('Konten (nur Spielleitung)', [
                Block::table(['name' => 'Konto', 'action' => ''], $accounts, 'Kein Konto führt diese Figur.'), Block::form($route, [Field::text('account', 'Kontoname', $c->old('account'), ['required' => true])], 'Konto hinzufügen', ['id' => 'account-add', 'style' => '']),
            ], \str_starts_with($c->form(), 'account'));
        }
        if ($figure->status !== 'moved') {
            $blocks[] = $figure->status === 'active'
                ? Block::form($route, [], $player ? 'Ruhen lassen' : 'Figur ruhen lassen', ['id' => 'retire', 'style' => 'danger', 'confirm' => 'Wirklich ruhen lassen? Alle Akten bleiben erhalten.']) : Block::form($route, [], 'Wieder aktivieren', ['id' => 'activate']);
        }

        return new Page($figure->name, $blocks, $figure->address, [new Button('Öffentliches Profil', 'adressbuch/' . $figure->id, [], 'address-card'), new Button('Nachweise', 'nachweise', [], 'id-card')], ['figuren' => 'Figuren'], $player ? Inline::badge($figure->kindTitle()) : null);
    }

    /** @param array<string, mixed> $mandate */
    private static function principal(array $mandate): Inline
    {
        $link = Inline::link($mandate['principal_name'], 'adressbuch/' . $mandate['principal_id']);

        return $mandate['position_id'] !== null && $mandate['principal_kind'] === 'institution' && (bool)$mandate['principal_acts_for_state'] ? Inline::stack($link, 'Auch für den Staat') : $link;
    }

    private function change(Context $c, Entity $figure, bool $own, string $route): Response
    {
        $entities = $this->node->entities();
        $authority = $this->node->authority();
        $actor = $own && $figure->status === 'active' ? Actor::figure($figure, $c->accountId()) : Actor::system('Spielleitung');
        switch ($c->form()) {
            case 'resign':
                foreach ($authority->mandates($figure->id) as $m) {
                    if ($m['id'] === $c->post('mandate')) {
                        $authority->end($c->state, $m['id'], $actor);

                        return $c->redirect($route, "„{$m['title']}“ ist beendet.");
                    }
                }
                throw UserError::notFound('Dieses Amt');
            case 'end':
                foreach ($authority->history($figure->id) as $m) {
                    if ($m['id'] === $c->post('mandate')) {
                        $authority->end($c->state, $m['id'], $actor);

                        return $c->redirect($route, 'Die Vollmacht ist entzogen.');
                    }
                }
                throw UserError::notFound('Diese Vollmacht');
            case 'proxy':
                $holder = CaseForm::resolve($c, $c->post('holder'), 'holder');
                $authority->grant($c->state, $figure, $holder, $c->post('title'), $c->postList('scopes'), $actor, Clock::endOf($c->post('until') ?: null));

                return $c->redirect($route, "{$holder->name} darf jetzt für {$figure->name} handeln.");
            case 'forget':
                $this->node->login()->forgetConsent($figure->id, $c->post('client'));

                return $c->redirect($route, 'Der Dienst ist entfernt.');
            case 'edit':
                $image = StateScreen::readImage($c, 'image') ?? ($c->post('remove_image') === '1' ? '' : $figure->text('image'));
                $entities->update($figure, $c->post('name'), ['description' => $c->post('description'), 'title' => $c->post('title'), 'pronouns' => $c->post('pronouns'), 'website' => $c->post('website'), 'image' => $image], $c->post('listed') === '1');

                return $c->redirect($route, 'Gespeichert.');
            case 'from':
                $entities->movedFrom($figure, $c->post('from') === '' ? null : CaseForm::resolve($c, $c->post('from'), 'from')->id);

                return $c->redirect($route, 'Gespeichert. Schließe den Umzug jetzt in der alten Heimat ab.');
            case 'to':
                $target = CaseForm::resolve($c, $c->post('to'), 'to');
                if ($target->stateId !== $c->state->id) {
                    $target = $entities->refresh($target);
                }
                if ($target->id === $figure->id || $target->movedFrom !== $figure->id) {
                    throw new UserError("{$target->address} verweist noch nicht auf {$figure->address}. Trage dort zuerst „Umgezogen von“ ein.", 'to');
                }
                $entities->moveTo($figure, $target->id);

                return $c->redirect($route, "Der Umzug nach {$target->address} ist abgeschlossen.");
            case 'account-add':
            case 'account-remove':
                $c->requireGameMaster();
                $account = $c->form() === 'account-remove' ? $c->post('account') : ($c->session->findAccount($c->post('account')) ?? throw new UserError('Dieses Konto gibt es nicht.', 'account'));
                $c->form() === 'account-remove' ? $entities->removeController($figure, $account) : $entities->addController($figure, $account);
                $this->node->audit()->add($c->state->id, $c->accountId(), 'figure.' . $c->form(), ['figure' => $figure->id]);

                return $c->redirect($route, 'Gespeichert.');
            case 'retire':
            case 'activate':
                $status = $c->form() === 'retire' ? 'retired' : 'active';
                if ($figure->status !== 'moved' && $figure->status !== $status) {
                    $this->node->db->transaction(function () use ($c, $entities, $figure, $status): void {
                        // Sonst ließe sich jede Obergrenze umgehen: anlegen, stilllegen, die nächste anlegen, alle wecken.
                        if ($status === 'active' && !$c->isGameMaster()) {
                            if (!$c->session->mayCreateFigures()) {
                                throw new UserError('Du darfst keine weitere aktive Figur haben. Lege zuerst eine andere still.');
                            }
                            $this->node->quotas()->requireFigure($c->accountId());
                        }
                        $entities->setStatus($figure, $status);
                    });
                }

                return $c->redirect($route, $c->form() === 'retire' ? 'Die Figur ruht jetzt.' : 'Die Figur ist wieder aktiv.');
        }
        throw UserError::notFound('Diese Aktion');
    }
}
