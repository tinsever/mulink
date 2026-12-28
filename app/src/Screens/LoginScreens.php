<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Standalone\Accounts\Account;
use MuLink\Standalone\Accounts\Accounts;
use MuLink\Standalone\Accounts\Passwords;
use MuLink\Standalone\Accounts\WebSession;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Anmelden, Registrieren, Einladung, Kennwort vergessen. */
final class LoginScreens extends Screen
{
    public function register(Ui $ui): void
    {
        $public = ['public' => true];
        $ui->route('anmelden', $this->login(...), $public);
        $ui->route('anmelden/code', $this->code(...), $public);
        $ui->route('abmelden', $this->logout(...), $public);
        $ui->route('registrieren', $this->registration(...), $public);
        $ui->route('einladung/{token}', $this->invitation(...), $public);
        $ui->route('bestaetigen/{token}', $this->confirm(...), $public);
        $ui->route('kennwort/vergessen', $this->forgotten(...), $public);
        $ui->route('kennwort/neu/{token}', $this->reset(...), $public);
        $ui->route('notzugang', $this->emergency(...), $public);
        $ui->route('darstellung', $this->theme(...), $public);
        // Besucher der Startseite sollen gleich sehen, wie sie mitmachen.
        $this->app->node()->site()->home->section('vorstellung', 'Vorstellung und Anmeldung', $this->about(...));
        $ui->route('impressum', fn (Context $c): Page => $this->legal('imprint', 'Impressum'), $public);
        $ui->route('datenschutz', fn (Context $c): Page => $this->legal('privacy', 'Datenschutz'), $public);
    }

    /** @return list<Block> */
    private function about(Context $c): array
    {
        $open = $this->app->options()->text('registration') === 'open';
        $website = $c->state->text('website');
        $text = $c->state->text('description');

        return [Block::split($text === '' ? [] : [Block::text($text)], [
            Block::buttons([...($open ? [new Button('Konto anlegen', 'registrieren', [], '', true)] : []), new Button('Anmelden', 'anmelden', [], '', !$open)]),
            Block::facts(['Adresse' => $c->state->address, 'Webseite' => Url::isWeb($website) ? Inline::link((string)\preg_replace('#^https?://|/$#', '', $website), $website, [], true) : null, 'Kontakt' => $c->state->text('contact')]),
        ], false, 'about')];
    }

    private function login(Context $c): Page|Response
    {
        $back = $c->isPost() || $c->error !== null ? $c->post('zurueck') : $c->query('zurueck');
        if ($c->session->accountId() !== null) {
            return Response::redirect($this->session($c)->returnUrl($back, $c->state));
        }
        if ($c->isPost()) {
            $account = $this->app->accounts()->authenticate($c->post('login'), $c->request->post('password'), $c->request->clientIp, $this->device());
            $long = $c->post('long') === '1';
            if ($account->hasSecondFactor) {
                $c->session->set('login', ['account' => $account->id, 'until' => $this->app->node()->clock->now() + 600, 'long' => $long, 'back' => $back]);

                return $c->redirect('anmelden/code');
            }

            return $this->enter($c, $account, $long, $back);
        }
        $links = [];
        if ($this->app->options()->get('registration') === 'open') {
            $links[] = new Button('Konto anlegen', 'registrieren');
        }
        $links[] = new Button('Kennwort vergessen', 'kennwort/vergessen');

        return new Page('Anmelden', [
            Block::form('anmelden', [
                Field::text('login', 'Name oder E-Mail', $c->old('login'), ['required' => true, 'autocomplete' => 'username', 'max' => 190]),
                Field::make('password', 'password', 'Kennwort', null, ['required' => true, 'autocomplete' => 'current-password']),
                Field::checkbox('long', 'Auf diesem Gerät angemeldet bleiben', (bool)$c->old('long', false)),
                Field::hidden('zurueck', $back),
            ], 'Anmelden'),
            Block::buttons($links),
        ]);
    }

    private function device(): ?string
    {
        return WebSession::device($this->app->config->isHttps(), \rtrim((string)\parse_url($this->app->config->url(), \PHP_URL_PATH), '/') . '/');
    }

    private function enter(Context $c, Account $account, bool $long, string $back): Response
    {
        $session = $this->session($c);
        $session->logIn($account, $long);

        return Response::redirect($session->returnUrl($back, $c->state), 303);
    }

    private function code(Context $c): Page|Response
    {
        $login = $c->session->get('login');
        if (!\is_array($login) || $login['until'] < $this->app->node()->clock->now()) {
            return $c->redirect('anmelden');
        }
        if ($c->isPost()) {
            $account = $this->app->accounts()->get($login['account']);
            $this->app->accounts()->assertMayLogIn($account);
            if (!$this->app->accounts()->checkSecondFactor($account, $c->post('code'))) {
                throw new UserError('Der Code stimmt nicht oder wurde schon verwendet.', 'code');
            }

            return $this->enter($c, $account, (bool)$login['long'], (string)$login['back']);
        }

        return new Page('Code eingeben', [
            Block::form('anmelden/code', [Field::text('code', 'Code aus deiner App', '', ['required' => true, 'autocomplete' => 'one-time-code', 'inputmode' => 'numeric', 'help' => 'Ohne Zugriff auf die App nimmst du einen deiner Wiederherstellungscodes.', 'max' => 20])], 'Anmelden', ['cancel' => 'anmelden']),
        ]);
    }

    private function logout(Context $c): Response
    {
        if ($c->isPost()) {
            $this->session($c)->logOut();
        }

        return Response::redirect($c->url(''), 303);
    }

    private function registration(Context $c): Page|Response
    {
        $options = $this->app->options();
        if ($c->session->accountId() !== null) {
            return $c->redirect('');
        }
        if ($options->get('registration') !== 'open') {
            return new Page('Konto anlegen', [Block::notice('Neue Konten gibt es hier nur auf Einladung. Wende dich an die Betreiber.'), Block::buttons([new Button('Anmelden', 'anmelden')])]);
        }
        $mail = $this->app->mailer()->isReady();
        if ($c->isPost()) {
            // Das Feld ist für Menschen unsichtbar. Wer es ausfüllt, ist ein Programm.
            if ($c->post('website') !== '' || !$this->app->node()->limiter()->allowFrom('register', $c->request->clientIp, 8, 3600)) {
                throw new UserError('Die Registrierung ist gerade nicht möglich. Bitte versuche es später noch einmal.');
            }
            $this->assertRepeated($c);
            $approval = (bool)$options->get('approval');
            if ($mail) {
                [$account, $owner] = $this->app->accounts()->register($c->post('name'), $c->post('email'), $c->request->post('password'));
                $this->sendConfirmation($c, $account, $owner);

                return $this->message('Fast fertig', 'Wir haben dir eine E-Mail geschickt. Öffne den Link darin, um deine Adresse zu bestätigen.');
            }
            // Ohne Versand lässt sich keine Adresse prüfen. Das Formular fragt dann nicht danach.
            $account = $this->app->accounts()->create($c->post('name'), '', $c->request->post('password'), false, $approval ? 'waiting' : 'active');
            if ($approval) {
                $this->announceWaiting($c, $account);

                return $this->message('Konto angelegt', 'Die Betreiber prüfen dein Konto. Danach kannst du dich anmelden.');
            }

            return $this->enter($c, $account, false, '');
        }

        return new Page('Konto anlegen', [
            Block::form('registrieren', [
                Field::text('name', 'Name des Kontos', $c->old('name'), ['required' => true, 'autocomplete' => 'username', 'max' => 40, 'help' => 'Andere Spieler sehen deine Figuren, nicht dein Konto.']),
                ...($mail ? [Field::make('email', 'email', 'E-Mail', $c->old('email'), ['required' => true, 'autocomplete' => 'email', 'max' => 190])] : []),
                ...$this->passwordFields(),
                Field::make('text', 'website', 'Lass dieses Feld bitte leer', '', ['autocomplete' => 'off', 'max' => 100]),
            ], 'Konto anlegen'),
            Block::buttons([new Button('Ich habe schon ein Konto', 'anmelden')]),
        ]);
    }

    /** @return list<Field> */
    private function passwordFields(): array
    {
        return [
            Field::make('password', 'password', 'Kennwort', null, ['required' => true, 'autocomplete' => 'new-password', 'help' => 'Mindestens ' . Passwords::MIN . ' Zeichen.']),
            Field::make('password', 'repeat', 'Kennwort wiederholen', null, ['required' => true, 'autocomplete' => 'new-password']),
        ];
    }

    private function assertRepeated(Context $c): void
    {
        if ($c->request->post('password') !== $c->request->post('repeat')) {
            throw new UserError('Die beiden Kennwörter unterscheiden sich.', 'repeat');
        }
    }

    private function message(string $title, string $text): Page
    {
        return new Page($title, [Block::notice($text, 'success'), Block::buttons([new Button('Zur Übersicht', '')])]);
    }

    /** @param Account|null $owner Wem die Adresse schon gehört. Nur diese Person erfährt davon, die Seite sagt nichts. */
    private function sendConfirmation(Context $c, Account $account, ?Account $owner): void
    {
        $token = $this->app->accounts()->createToken('confirm', $account->id, 3 * 86400);
        try {
            $owner !== null ? $this->app->mailer()->send((string)$owner->email, 'Du hast schon ein Konto', "Hallo {$owner->name},\n\njemand wollte mit deiner E-Mail-Adresse ein neues Konto anlegen ({$c->state->name}). Du hast hier schon eines, es heißt {$owner->name}. Melde dich damit an:\n\n" . $c->url('anmelden') . "\n\nKennst du dein Kennwort nicht mehr, vergibst du hier ein neues:\n\n" . $c->url('kennwort/vergessen') . "\n\nWarst du das nicht, brauchst du nichts zu tun.\n") : $this->app->mailer()->send((string)$account->email, 'Bitte bestätige deine E-Mail-Adresse', "Hallo {$account->name},\n\nmit diesem Link bestätigst du dein Konto ({$c->state->name}):\n\n" . $c->url('bestaetigen/' . $token) . "\n\nDer Link gilt drei Tage. Hast du kein Konto angelegt, brauchst du nichts zu tun.\n");
        } catch (UserError $e) {
            $this->app->log->exception($e);
            $this->app->accounts()->delete($account);
            throw new UserError('Die E-Mail zur Bestätigung ließ sich nicht verschicken. Bitte wende dich an die Betreiber.');
        }
    }

    private function announceWaiting(Context $c, Account $account): void
    {
        $this->app->node()->notifications()->operators($c->state->id, 'Neues Konto wartet auf Freigabe', $account->name, 'verwaltung/konten/' . $account->id);
    }

    private function confirm(Context $c): Page|Response
    {
        $accounts = $this->app->accounts();
        $token = $accounts->token('confirm', $c->param('token')) ?? throw new UserError('Dieser Link ist abgelaufen oder schon benutzt.', null, 404);
        $account = $accounts->get((string)$token['user_id']);
        if ($c->isPost()) {
            if (!$accounts->useToken('confirm', $c->param('token'))) {
                throw new UserError('Dieser Link ist schon benutzt.', null, 404);
            }
            if (isset($token['data']['email'])) {
                $accounts->setEmail($account, (string)$token['data']['email']);

                return $this->message('E-Mail bestätigt', 'Deine neue E-Mail-Adresse gilt ab sofort.');
            }
            if ($account->status === 'unconfirmed') {
                $approval = (bool)$this->app->options()->get('approval');
                $account = $accounts->setStatus($account, $approval ? 'waiting' : 'active');
                if ($approval) {
                    $this->announceWaiting($c, $account);

                    return $this->message('E-Mail bestätigt', 'Die Betreiber prüfen dein Konto. Danach kannst du dich anmelden.');
                }
            }

            return $c->redirect('anmelden', 'Deine E-Mail-Adresse ist bestätigt. Du kannst dich jetzt anmelden.');
        }

        // Erst der Knopf bestätigt. Manche Mailprogramme öffnen Links von selbst.
        return new Page('E-Mail bestätigen', [Block::form('bestaetigen/' . $c->param('token'), [Field::make('static', 'email', 'Adresse', (string)($token['data']['email'] ?? $account->email))], 'Adresse bestätigen')]);
    }

    private function invitation(Context $c): Page|Response
    {
        $accounts = $this->app->accounts();
        $invitation = $accounts->token('invite', $c->param('token')) ?? throw new UserError('Diese Einladung ist abgelaufen oder schon benutzt.', null, 404);
        if ($c->session->accountId() !== null) {
            return $c->redirect('', 'Du bist schon angemeldet. Die Einladung ist für neue Konten.', [], 'info');
        }
        $data = $invitation['data'];
        if ($c->isPost()) {
            if (!$this->app->node()->limiter()->allowFrom('invitation', $c->request->clientIp, 20, 3600)) {
                throw new UserError('Zu viele Versuche. Bitte warte eine Stunde.');
            }
            $this->assertRepeated($c);
            $account = $this->app->node()->db->transaction(function () use ($accounts, $c, $data): Account {
                $account = $accounts->create($c->post('name'), $c->post('email'), $c->request->post('password'), ($data['operator'] ?? false) === true);
                $accounts->setGameMasterOf($account, (array)($data['gameMasterOf'] ?? []));
                // Zuletzt, damit ein Tippfehler im Formular die Einladung nicht verbraucht.
                if (!$accounts->useToken('invite', $c->param('token'))) {
                    throw new UserError('Diese Einladung ist inzwischen benutzt.', null, 404);
                }

                return $accounts->get($account->id);
            });

            return $this->enter($c, $account, false, '');
        }

        return new Page('Willkommen', [
            Block::form('einladung/' . $c->param('token'), [
                Field::text('name', 'Name des Kontos', $c->old('name', (string)($data['name'] ?? '')), ['required' => true, 'autocomplete' => 'username', 'max' => 40, 'help' => 'Andere Spieler sehen deine Figuren, nicht dein Konto.']),
                Field::make('email', 'email', 'E-Mail', $c->old('email', (string)($data['email'] ?? '')), ['autocomplete' => 'email', 'max' => 190]),
                ...$this->passwordFields(),
            ], 'Konto anlegen'),
        ], $c->state->name . ' lädt dich ein. Lege dein Konto an.');
    }

    private function forgotten(Context $c): Page|Response
    {
        $mail = $this->app->mailer()->isReady();
        if (!$mail) {
            return new Page('Kennwort vergessen', [Block::notice('Dieser Server verschickt keine E-Mails. Bitte die Betreiber um einen Link für ein neues Kennwort.'), Block::buttons([new Button('Zurück', 'anmelden')])]);
        }
        if ($c->isPost()) {
            if (!$this->app->node()->limiter()->allowFrom('forgot', $c->request->clientIp, 5, 3600)) {
                throw new UserError('Zu viele Anfragen. Bitte versuche es in einer Stunde noch einmal.');
            }
            $account = $this->app->accounts()->byLogin($c->post('login'));
            if ($account?->email !== null && $account->isActive() && $this->app->node()->limiter()->allow('forgot:' . $account->id, 3, 3600)) {
                $token = $this->app->accounts()->createToken('reset', $account->id, 7200);
                $url = $c->url('kennwort/neu/' . $token);
                $state = $c->state->name;
                // Nach der Antwort, damit deren Dauer nicht verrät, ob es das Konto gibt.
                $this->app->node()->db->transaction(fn () => $this->app->node()->defer(function () use ($account, $url, $state): void {
                    try {
                        $this->app->mailer()->send((string)$account->email, 'Neues Kennwort', "Hallo {$account->name},\n\nmit diesem Link vergibst du ein neues Kennwort ({$state}):\n\n{$url}\n\nDer Link gilt zwei Stunden. Hast du kein neues Kennwort angefordert, brauchst du nichts zu tun.\n");
                    } catch (UserError $e) {
                        $this->app->log->exception($e);
                    }
                }));
            }

            return $this->message('E-Mail ist unterwegs', 'Gibt es zu deiner Angabe ein Konto mit E-Mail-Adresse, bekommst du gleich einen Link. Er gilt zwei Stunden.');
        }

        return new Page('Kennwort vergessen', [
            Block::form('kennwort/vergessen', [Field::text('login', 'Name oder E-Mail', $c->old('login'), ['required' => true, 'autocomplete' => 'username', 'max' => 190])], 'Link anfordern', ['cancel' => 'anmelden']),
        ], 'Du bekommst einen Link, mit dem du ein neues Kennwort vergibst.');
    }

    private function reset(Context $c): Page|Response
    {
        $accounts = $this->app->accounts();
        $token = $accounts->token('reset', $c->param('token')) ?? throw new UserError('Dieser Link ist abgelaufen oder schon benutzt.', null, 404);
        $account = $accounts->get((string)$token['user_id']);
        if ($c->isPost()) {
            $this->assertRepeated($c);
            Passwords::check($c->request->post('password'), [$account->name, (string)$account->email]);
            if (!$accounts->useToken('reset', $c->param('token'))) {
                throw new UserError('Dieser Link ist schon benutzt.', null, 404);
            }
            $accounts->setPassword($account, $c->request->post('password'));
            $this->session($c)->rememberDevice($account);
            $this->app->node()->audit()->add('', $account->id, 'Kennwort zurückgesetzt');

            return $c->redirect('anmelden', 'Dein neues Kennwort gilt ab sofort. Bitte melde dich an.');
        }

        return new Page('Neues Kennwort', [Block::form('kennwort/neu/' . $c->param('token'), [Field::make('static', 'name', 'Konto', $account->name), ...$this->passwordFields()], 'Kennwort speichern')]);
    }

    /**
     * Letzter Weg, wenn kein Betreiber mehr hineinkommt: Wer Dateien auf den Server legen kann, darf das Kennwort
     * eines Betreibers neu setzen. Der Code in der Datei hält alle anderen fern.
     */
    private function emergency(Context $c): Page|Response
    {
        $file = $this->app->paths->data('notzugang.txt');
        $code = \is_file($file) && \filemtime($file) > \time() - 3600 ? \trim((string)\file_get_contents($file)) : '';
        if (\strlen($code) < 12) {
            throw UserError::notFound();
        }
        $operators = [];
        foreach ($this->app->accounts()->operators() as $id) {
            $operators[$id] = $this->app->accounts()->get($id)->name;
        }
        if ($c->isPost()) {
            if (!$this->app->node()->limiter()->allow('emergency', 10, 3600)) {
                throw new UserError('Zu viele Versuche. Bitte warte eine Stunde.');
            }
            if (!\hash_equals($code, \trim($c->request->post('code')))) {
                throw new UserError('Der Code stimmt nicht mit der Datei überein.', 'code');
            }
            $this->assertRepeated($c);
            $account = $this->app->accounts()->get(isset($operators[$c->post('account')]) ? $c->post('account') : '');
            $this->app->accounts()->setPassword($account, $c->request->post('password'));
            $this->session($c)->rememberDevice($account);
            $this->app->accounts()->disableSecondFactor($account);
            $this->app->node()->audit()->add('', $account->id, 'Notzugang benutzt');
            @\unlink($file);

            return $c->redirect('anmelden', 'Das neue Kennwort gilt ab sofort. Der zweite Faktor ist ausgeschaltet.' . (\is_file($file) ? ' Lösche jetzt die Datei notzugang.txt.' : ''));
        }

        return new Page('Notzugang für Betreiber', [Block::form('notzugang', [
            Field::text('code', 'Code aus der Datei notzugang.txt', '', ['required' => true, 'autocomplete' => 'off']), Field::select('account', 'Betreiber', $operators, $c->old('account'), ['required' => true]), ...$this->passwordFields(),
        ], 'Kennwort setzen')]);
    }

    private function theme(Context $c): Response
    {
        $back = $c->post('back');
        if ($c->isPost()) {
            $value = $c->post('ansicht');
            $path = \rtrim((string)\parse_url($this->app->config->url(), \PHP_URL_PATH), '/') . '/';
            if (\in_array($value, ['light', 'dark'], true)) {
                \setcookie('mulink_ansicht', $value, ['expires' => \time() + 31536000, 'path' => $path, 'samesite' => 'Lax', 'secure' => $this->app->config->isHttps()]);
            } else {
                \setcookie('mulink_ansicht', '', ['expires' => 1, 'path' => $path]);
            }
        }

        return $c->redirect(\preg_match('#^[a-z0-9/._-]*$#i', $back) === 1 ? $back : '');
    }

    private function legal(string $option, string $title): Page
    {
        $text = $this->app->options()->text($option);
        if ($text === '') {
            throw UserError::notFound();
        }

        return new Page($title, [Block::text($text)]);
    }
}
