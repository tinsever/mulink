<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Standalone\Accounts\Account;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Konten verwalten und einladen. */
final class AccountAdministration extends Screen
{
    private const PER_PAGE = 50;

    public function register(Ui $ui): void
    {
        $o = ['operator' => true, 'nav' => 'konten'];
        $ui->route('verwaltung/konten', $this->list(...), $o);
        $ui->route('verwaltung/konten/neu', $this->create(...), $o);
        $ui->route('verwaltung/konten/einladungen', $this->invitations(...), $o);
        $ui->route('verwaltung/konten/{id}', $this->show(...), $o);
        $ui->nav('admin', 'konten', 'Benutzerkonten', 'verwaltung/konten', [
            'icon' => 'users-gear', 'sort' => 15, 'visible' => static fn (Context $c): bool => $c->isOperator(), 'count' => fn (Context $c): int => $c->isOperator() ? $this->app->accounts()->count('', 'waiting') : 0,
        ]);
    }

    private function tabs(string $active): Block
    {
        $open = \count($this->app->accounts()->invitations());

        return Block::tabs([
            ['title' => 'Alle Konten', 'route' => 'verwaltung/konten', 'active' => $active === 'alle'], ['title' => 'Warten auf Freigabe', 'route' => 'verwaltung/konten', 'params' => ['stand' => 'waiting'], 'active' => $active === 'waiting', 'count' => $this->app->accounts()->count('', 'waiting')],
            ['title' => 'Einladungen', 'route' => 'verwaltung/konten/einladungen', 'active' => $active === 'einladungen', 'count' => $open],
        ]);
    }

    private function status(Account $account): Inline
    {
        return Inline::badge($account->statusTitle(), match (true) {
            $account->status === 'locked' => 'danger', $account->isActive() && $account->hasPassword => 'success', default => 'warning',
        });
    }

    private function roles(Account $account): string
    {
        $states = \array_filter(\array_map(fn (string $id): ?string => $this->app->node()->states()->find($id)?->name, $account->gameMasterOf));

        return $account->isOperator ? 'Betreiber' : ($states === [] ? 'Spieler' : 'Spielleitung ' . \implode(', ', $states));
    }

    private function list(Context $c): Page
    {
        $accounts = $this->app->accounts();
        $search = \mb_substr($c->query('suche'), 0, 100);
        $status = $c->query('stand') === 'waiting' ? 'waiting' : '';
        $page = $c->page();
        $total = $accounts->count($search, $status);

        return new Page('Benutzerkonten', [
            $this->tabs($status === '' ? 'alle' : 'waiting'),
            ...($total <= 10 && $search === '' ? [] : [Block::form('verwaltung/konten', [Field::make('search', 'suche', 'Name oder E-Mail', $search, ['required' => true])], 'Suchen', ['method' => 'get', 'compact' => true])]),
            Block::table(['name' => 'Konto', 'role:clear' => 'Rolle', 'status:clear' => 'Stand', 'login' => 'Letzte Anmeldung'], \array_map(fn (Account $a): array => [
                '_route' => 'verwaltung/konten/' . $a->id, 'name' => Inline::stack($a->name, $a->email), 'role' => $this->roles($a), 'status' => $this->status($a), 'login' => $a->lastLoginAt === null ? Inline::muted('Noch nie') : Inline::time($a->lastLoginAt),
            ], $accounts->list($search, $status, self::PER_PAGE, ($page - 1) * self::PER_PAGE)), $search === '' ? 'Hier wartet niemand.' : 'Kein Konto passt zu deiner Suche.'),
            Block::pages($page, (int)\ceil($total / self::PER_PAGE), 'verwaltung/konten', \array_filter(['suche' => $search, 'stand' => $status])),
        ], '', [new Button('Einladen', 'verwaltung/konten/einladungen', [], 'user-plus', true), new Button('Konto anlegen', 'verwaltung/konten/neu', [], 'plus')]);
    }

    /** @return array<string, string> */
    private function stateOptions(): array
    {
        return \array_map(static fn ($s): string => $s->name, $this->app->node()->states()->all());
    }

    /** @return list<Field> */
    private function roleFields(Context $c, bool $operator, array $gameMasterOf, string $form): array
    {
        return [
            Field::checkbox('operator', 'Betreiber', (bool)$c->old('operator', $operator, $form), ['help' => 'Darf die gesamte Technik verwalten, auch Schlüssel, Sicherungen und andere Konten.']),
            Field::checks('states', 'Spielleitung für', $this->stateOptions(), (array)$c->old('states', $gameMasterOf, $form), ['help' => 'Verwaltet Behörden, Ämter und alle Figuren.']),
        ];
    }

    /** Wer an eine offene Sitzung gerät, soll sich damit keinen eigenen Zugang verschaffen. */
    private function confirm(Context $c): void
    {
        $this->app->accounts()->confirm($this->account($c), $c->request->post('current'));
    }

    private static function current(string $help = ''): Field
    {
        return Field::make('password', 'current', 'Kennwort deines Kontos', null, ['autocomplete' => 'current-password', 'help' => $help] + ($help === '' ? ['required' => true] : []));
    }

    private function create(Context $c): Page|Response
    {
        if ($c->isPost()) {
            if ($c->post('operator') === '1' || $c->postList('states') !== []) {
                $this->confirm($c);
            }
            $accounts = $this->app->accounts();
            $account = $accounts->create($c->post('name'), $c->post('email'), null, $c->post('operator') === '1');
            $accounts->setGameMasterOf($account, $c->postList('states'));
            $this->audit($c, 'Konto angelegt', ['name' => $account->name]);
            $c->session->set('link', $c->url('kennwort/neu/' . $accounts->createToken('reset', $account->id, 7 * 86400, [], 1, $c->accountId())));

            return $c->redirect('verwaltung/konten/' . $account->id, 'Das Konto ist angelegt.');
        }

        return new Page('Konto anlegen', [Block::form('verwaltung/konten/neu', [
            Field::text('name', 'Name des Kontos', $c->old('name'), ['required' => true, 'max' => 40]), Field::make('email', 'email', 'E-Mail', $c->old('email'), ['max' => 190]), ...$this->roleFields($c, false, [], ''), self::current('Nur nötig, wenn das Konto besondere Rechte bekommt.'),
        ], 'Anlegen', ['cancel' => 'verwaltung/konten'])], 'Du bekommst danach einen Link, mit dem die Person ihr Kennwort festlegt.', [], ['verwaltung/konten' => 'Benutzerkonten']);
    }

    private function show(Context $c): Page|Response
    {
        $accounts = $this->app->accounts();
        $account = $accounts->get($c->param('id'));
        $route = 'verwaltung/konten/' . $account->id;
        $own = $account->id === $c->accountId();
        if ($c->isPost()) {
            switch ($c->form()) {
                case 'angaben':
                    $states = $c->postList('states');
                    // Über die E-Mail-Adresse lässt sich ein neues Kennwort anfordern.
                    if (($c->post('operator') === '1') !== $account->isOperator || \array_diff($states, $account->gameMasterOf) !== [] || $accounts::key($c->post('email')) !== $accounts::key((string)$account->email)) {
                        $this->confirm($c);
                    }
                    $account = $accounts->setEmail($accounts->rename($account, $c->post('name')), $c->post('email'));
                    $account = $accounts->setOperator($account, $c->post('operator') === '1');
                    $accounts->setNote($accounts->setGameMasterOf($account, $c->postList('states')), $c->post('note'));
                    $this->audit($c, 'Konto geändert', ['name' => $account->name]);

                    return $c->redirect($own && !$accounts->get($account->id)->isOperator ? '' : $route, 'Gespeichert.');
                case 'freigeben':
                    $accounts->setStatus($account, 'active');
                    $this->audit($c, 'Konto freigegeben', ['name' => $account->name]);
                    if ($account->email !== null && $this->app->mailer()->isReady()) {
                        try {
                            $this->app->mailer()->send($account->email, 'Dein Konto ist freigegeben', "Hallo {$account->name},\n\ndein Konto ist freigegeben ({$c->state->name}). Hier meldest du dich an:\n\n" . $c->url('anmelden') . "\n");
                        } catch (UserError $e) {
                            return $c->redirect($route, 'Das Konto ist freigegeben, aber die E-Mail dazu ließ sich nicht verschicken.', [], 'warning');
                        }
                    }

                    return $c->redirect($route, 'Das Konto ist freigegeben.');
                case 'sperren':
                    if ($own) {
                        throw new UserError('Dein eigenes Konto kannst du nicht sperren.');
                    }
                    !$account->isOperator || $this->confirm($c);
                    $accounts->setStatus($account, $account->status === 'locked' ? 'active' : 'locked');
                    $this->audit($c, $account->status === 'locked' ? 'Sperre eines Kontos aufgehoben' : 'Konto gesperrt', ['name' => $account->name]);

                    return $c->redirect($route, $account->status === 'locked' ? 'Die Sperre ist aufgehoben.' : 'Das Konto ist gesperrt und überall abgemeldet.');
                case 'link':
                    if ($own) {
                        throw new UserError('Dein eigenes Kennwort änderst du unter „Mein Konto“.');
                    }
                    $this->confirm($c);
                    $c->session->set('link', $c->url('kennwort/neu/' . $accounts->createToken('reset', $account->id, 7 * 86400, [], 1, $c->accountId())));
                    $this->audit($c, 'Link für neues Kennwort erzeugt', ['name' => $account->name]);

                    return $c->redirect($route);
                case 'faktor':
                    $this->confirm($c);
                    $accounts->disableSecondFactor($account);
                    $this->audit($c, 'Zweiter Faktor eines Kontos entfernt', ['name' => $account->name]);

                    return $c->redirect($route, 'Der zweite Faktor ist entfernt. Die Person meldet sich wieder nur mit Kennwort an.');
                case 'loeschen':
                    if ($own) {
                        throw new UserError('Dein eigenes Konto löschst du unter „Mein Konto“.');
                    }
                    !$account->isOperator || $this->confirm($c);
                    $accounts->delete($account);
                    $this->audit($c, 'Konto gelöscht', ['name' => $account->name]);

                    return $c->redirect('verwaltung/konten', "Das Konto {$account->name} ist gelöscht.");
            }
            throw UserError::notFound('Diese Aktion');
        }
        $link = $this->once($c, 'link');
        $figures = $this->app->node()->entities()->controlledBy($account->id);
        $blocks = \is_string($link) ? [Block::copy('Link für das Kennwort', $link, 'Gib den Link nur dieser Person. Er gilt sieben Tage und genau einmal. Du siehst ihn nur jetzt.')] : [];
        if ($account->status === 'waiting') {
            $blocks[] = Block::form($route, [Block::notice('Dieses Konto wartet auf deine Freigabe.', 'warning')], 'Freigeben', ['id' => 'freigeben']);
        }
        $blocks[] = Block::form($route, [
            Field::text('name', 'Name des Kontos', $c->old('name', $account->name, 'angaben'), ['required' => true, 'max' => 40]),
            Field::make('email', 'email', 'E-Mail', $c->old('email', (string)$account->email, 'angaben'), ['max' => 190]),
            ...$this->roleFields($c, $account->isOperator, $account->gameMasterOf, 'angaben'),
            Field::textarea('note', 'Interne Notiz', $c->old('note', $account->note, 'angaben'), ['rows' => 2, 'max' => 1000, 'help' => 'Die Person sieht die Notiz nur in ihrer Auskunft über gespeicherte Daten.']),
            self::current('Nur nötig, wenn du Rechte oder die E-Mail-Adresse änderst.'),
        ], 'Speichern', ['id' => 'angaben']);
        $blocks[] = Block::section('Figuren', [Block::items(\array_map(static fn ($e): array => ['title' => Inline::entity($e)], $figures), 'Dieses Konto führt keine Figur.')]);
        $actions = $own ? [] : [Block::details('Neues Kennwort', [Block::form($route, [self::current()], 'Link für neues Kennwort erzeugen', ['id' => 'link', 'style' => ''])], $c->error !== null && $c->form() === 'link')];
        if ($account->hasSecondFactor) {
            $actions[] = Block::form($route, [self::current()], 'Zweiten Faktor entfernen', ['id' => 'faktor', 'style' => '', 'confirm' => 'Den zweiten Faktor von ' . $account->name . ' entfernen? Vergewissere dich vorher, dass die Bitte wirklich von dieser Person kommt.']);
        }
        if (!$own) {
            $password = $account->isOperator ? [self::current()] : [];
            $actions[] = Block::form($route, $password, $account->status === 'locked' ? 'Sperre aufheben' : 'Konto sperren', ['id' => 'sperren', 'style' => '']);
            $actions[] = Block::form($route, $password, 'Konto löschen', ['id' => 'loeschen', 'style' => 'danger', 'confirm' => "Das Konto {$account->name} endgültig löschen? Seine Figuren ruhen danach."]);
        }
        $blocks[] = Block::section('Zugang', [Block::facts(['Angelegt' => Inline::time($account->createdAt, true), 'Letzte Anmeldung' => $account->lastLoginAt === null ? 'Noch nie' : Inline::time($account->lastLoginAt), 'Zweiter Faktor' => $account->hasSecondFactor ? 'Eingerichtet' : 'Nicht eingerichtet']), ...$actions]);

        return new Page($account->name, $blocks, '', [], ['verwaltung/konten' => 'Benutzerkonten'], $this->status($account));
    }

    private function invitations(Context $c): Page|Response
    {
        $accounts = $this->app->accounts();
        $route = 'verwaltung/konten/einladungen';
        if ($c->isPost('zurueckziehen')) {
            $accounts->revokeInvitation($c->post('id'));

            return $c->redirect($route, 'Die Einladung ist zurückgezogen.');
        }
        if ($c->isPost('einladen')) {
            $days = \max(1, \min(90, (int)$c->post('days', '14')));
            $uses = \max(1, \min(500, (int)$c->post('uses', '1')));
            $operator = $c->post('operator') === '1';
            $email = $accounts::validEmail($c->post('email'));
            if ($uses > 1 && ($operator || $c->postList('states') !== [])) {
                throw new UserError('Einladungen mit besonderen Rechten gelten nur für eine Person.', 'uses');
            }
            if ($operator || $c->postList('states') !== []) {
                $this->confirm($c);
            }
            $token = $accounts->createToken('invite', null, $days * 86400, \array_filter(['email' => $email, 'operator' => $operator, 'gameMasterOf' => $c->postList('states'), 'label' => \mb_substr($c->post('label'), 0, 80)]), $uses, $c->accountId());
            $link = $c->url('einladung/' . $token);
            $this->audit($c, 'Einladung erstellt', ['title' => $c->post('label') ?: (string)$email]);
            $c->session->set('link', $link);
            if ($email !== null && $this->app->mailer()->isReady()) {
                try {
                    $this->app->mailer()->send($email, 'Einladung: ' . $c->state->name, "Hallo,\n\n{$c->state->name} lädt dich ein. Mit diesem Link legst du dein Konto an:\n\n{$link}\n\nDie Einladung gilt {$days} Tage.\n");

                    return $c->redirect($route, "Die Einladung ist an {$email} unterwegs.");
                } catch (UserError $e) {
                    return $c->redirect($route, $e->getMessage() . ' Gib den Link selbst weiter.', [], 'warning');
                }
            }

            return $c->redirect($route, 'Die Einladung ist erstellt.');
        }
        $link = $this->once($c, 'link');
        $names = $this->stateOptions();

        return new Page('Benutzerkonten', [
            $this->tabs('einladungen'),
            ...(\is_string($link) ? [Block::copy('Einladungslink', $link, 'Du siehst den Link nur jetzt.')] : []),
            Block::section('Neue Einladung', [Block::form($route, [
                Field::text('label', 'Für wen', $c->old('label'), ['max' => 80, 'help' => 'Nur für deine Übersicht.']), Field::make('email', 'email', 'E-Mail', $c->old('email'), ['max' => 190, 'help' => $this->app->mailer()->isReady() ? 'Dann verschicken wir den Link gleich.' : 'Wird im Formular vorausgefüllt.']),
                Field::make('number', 'uses', 'Für wie viele Personen', $c->old('uses', '1'), ['min' => 1, 'max' => 500, 'required' => true]), Field::make('number', 'days', 'Gültig für Tage', $c->old('days', '14'), ['min' => 1, 'max' => 90, 'required' => true]),
                Block::fieldset('Besondere Rechte', [...$this->roleFields($c, false, [], 'einladen'), self::current('Nur nötig, wenn du hier Rechte vergibst.')], '', $c->error === null || $c->error->field !== 'current'),
            ], 'Einladung erstellen', ['id' => 'einladen'])]),
            Block::section('Offene Einladungen', [Block::table(['label' => 'Für wen', 'rights' => 'Rechte', 'uses:num' => 'Plätze', 'until' => 'Gültig bis', 'action' => ''], \array_map(static fn (array $i): array => [
                'label' => $i['data']['label'] ?? $i['data']['email'] ?? 'Ohne Angabe', 'uses' => (int)$i['uses'], 'until' => Inline::time((int)$i['expires_at'], true),
                'rights' => ($i['data']['operator'] ?? false) === true ? 'Betreiber' : (($i['data']['gameMasterOf'] ?? []) === [] ? 'Spieler' : 'Spielleitung ' . \implode(', ', \array_intersect_key($names, \array_flip($i['data']['gameMasterOf'])))),
                'action' => Inline::post('Zurückziehen', $route, ['_form' => 'zurueckziehen', 'id' => $i['id']]),
            ], $accounts->invitations()), 'Keine offenen Einladungen.')]),
        ]);
    }
}
