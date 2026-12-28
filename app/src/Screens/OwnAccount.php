<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Standalone\Accounts\Passwords;
use MuLink\Standalone\Accounts\QrCode;
use MuLink\Standalone\Accounts\Totp;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Das eigene Konto: Angaben, Sicherheit, eigene Daten. */
final class OwnAccount extends Screen
{
    public function register(Ui $ui): void
    {
        $ui->route('konto', $this->profile(...));
        $ui->route('konto/sicherheit', $this->security(...), ['nav' => 'konto']);
        $ui->route('konto/zweiter-faktor', $this->secondFactor(...), ['nav' => 'konto']);
        $ui->route('konto/daten', $this->data(...), ['nav' => 'konto']);
    }

    private function tabs(string $active): Block
    {
        return Block::tabs([
            ['title' => 'Angaben', 'route' => 'konto', 'active' => $active === 'konto'], ['title' => 'Sicherheit', 'route' => 'konto/sicherheit', 'active' => $active === 'sicherheit'], ['title' => 'Meine Daten', 'route' => 'konto/daten', 'active' => $active === 'daten'],
        ]);
    }

    private function current(string $label = 'Aktuelles Kennwort'): Field
    {
        return Field::make('password', 'current', $label, null, ['required' => true, 'autocomplete' => 'current-password']);
    }

    private function profile(Context $c): Page|Response
    {
        $account = $this->account($c);
        $accounts = $this->app->accounts();
        $mail = $this->app->mailer()->isReady();
        if ($c->isPost('angaben')) {
            $email = \trim($c->post('email'));
            $changesEmail = $accounts::key($email) !== $accounts::key((string)$account->email);
            if ($changesEmail) {
                // Über die Adresse lässt sich ein neues Kennwort anfordern, deshalb die Rückfrage.
                $accounts->confirm($account, $c->request->post('current'));
                // Sonst ließe sich durchprobieren, welche Adressen hier ein Konto haben.
                if (!$this->app->node()->limiter()->allow('email:' . $account->id, 5, 86400)) {
                    throw new UserError('Du hast deine E-Mail-Adresse heute schon oft geändert. Bitte versuche es morgen noch einmal.', 'email', 429);
                }
            }
            $account = $accounts->rename($account, $c->post('name'));
            if ($changesEmail && $email !== '' && $mail) {
                $valid = $accounts::validEmail($email);
                $token = $accounts->createToken('confirm', $account->id, 86400, ['email' => $valid]);
                $this->app->mailer()->send((string)$valid, 'Neue E-Mail-Adresse bestätigen', "Hallo {$account->name},\n\nmit diesem Link bestätigst du deine neue Adresse:\n\n" . $c->url('bestaetigen/' . $token) . "\n\nDer Link gilt einen Tag.\n");
                $accounts->setNotify($account, $c->post('notify') === '1');

                return $c->redirect('konto', 'Gespeichert. Deine neue E-Mail-Adresse gilt, sobald du den Link in unserer E-Mail öffnest.');
            }
            if ($changesEmail) {
                $account = $accounts->setEmail($account, $email);
            }
            $accounts->setNotify($account, $c->post('notify') === '1');

            return $c->redirect('konto', 'Gespeichert.');
        }

        return new Page('Mein Konto', [
            $this->tabs('konto'),
            Block::form('konto', [
                Field::text('name', 'Name des Kontos', $c->old('name', $account->name), ['required' => true, 'max' => 40, 'autocomplete' => 'username', 'help' => 'Damit meldest du dich an. Im Spiel sieht man nur deine Figuren.']),
                Field::make('email', 'email', 'E-Mail', $c->old('email', (string)$account->email), ['max' => 190, 'autocomplete' => 'email', 'help' => $mail ? 'Für ein vergessenes Kennwort und Mitteilungen.' : 'Dieser Server verschickt zurzeit keine E-Mails.']),
                ...($mail ? [Field::checkbox('notify', 'Neue Mitteilungen auch per E-Mail schicken', (bool)$c->old('notify', $account->notify))] : []),
                Field::make('password', 'current', 'Aktuelles Kennwort', null, ['autocomplete' => 'current-password', 'help' => 'Nur nötig, wenn du die E-Mail-Adresse änderst.']),
            ], 'Speichern', ['id' => 'angaben']),
        ]);
    }

    private function security(Context $c): Page|Response
    {
        $account = $this->account($c);
        $accounts = $this->app->accounts();
        $session = $this->session($c);
        if ($c->isPost('kennwort')) {
            $accounts->confirm($account, $c->request->post('current'));
            if ($c->request->post('password') !== $c->request->post('repeat')) {
                throw new UserError('Die beiden Kennwörter unterscheiden sich.', 'repeat');
            }
            $accounts->setPassword($account, $c->request->post('password'), $session->sessionId());
            $session->rememberDevice($account);
            $this->audit($c, 'Kennwort geändert');

            return $c->redirect('konto/sicherheit', 'Dein neues Kennwort gilt. Andere Geräte sind abgemeldet.');
        }
        if ($c->isPost('geraete')) {
            $accounts->endSessions($account->id, $session->sessionId());

            return $c->redirect('konto/sicherheit', 'Alle anderen Geräte sind abgemeldet.');
        }
        $devices = [];
        foreach ($accounts->sessions($account->id) as $row) {
            $current = $row['id'] === $session->sessionId();
            $devices[] = ['device' => $current ? Inline::row($row['agent'], Inline::badge('Dieses Gerät', 'info')) : $row['agent'], 'since' => Inline::time((int)$row['created_at']), 'seen' => Inline::time((int)$row['seen_at'])];
        }

        return new Page('Mein Konto', [
            $this->tabs('sicherheit'),
            Block::section('Zweiter Faktor', [$account->hasSecondFactor
                ? Block::notice('Bei jeder Anmeldung fragen wir zusätzlich nach einem Code aus deiner App. ' . ($account->recoveryCodes === 0 ? 'Deine Wiederherstellungscodes sind aufgebraucht.' : "Du hast noch {$account->recoveryCodes} Wiederherstellungscodes."), $account->recoveryCodes < 3 ? 'warning' : 'success', new Button('Verwalten', 'konto/zweiter-faktor'))
                : Block::notice($account->isOperator ? 'Dein Konto verwaltet die Technik. Ein zweiter Faktor schützt es, auch wenn jemand dein Kennwort kennt.' : 'Mit einem zweiten Faktor reicht dein Kennwort allein nicht zum Anmelden.', $account->isOperator ? 'warning' : 'info', new Button('Einrichten', 'konto/zweiter-faktor', [], 'shield-halved', true))]),
            Block::section('Kennwort ändern', [Block::form('konto/sicherheit', [
                $this->current(), Field::make('password', 'password', 'Neues Kennwort', null, ['required' => true, 'autocomplete' => 'new-password', 'help' => 'Mindestens ' . Passwords::MIN . ' Zeichen.']),
                Field::make('password', 'repeat', 'Neues Kennwort wiederholen', null, ['required' => true, 'autocomplete' => 'new-password']),
            ], 'Kennwort ändern', ['id' => 'kennwort'])]),
            Block::section('Angemeldete Geräte', [Block::table(['device' => 'Gerät', 'since' => 'Angemeldet', 'seen' => 'Zuletzt benutzt'], $devices), ...(\count($devices) > 1 ? [Block::form('konto/sicherheit', [], 'Alle anderen abmelden', ['id' => 'geraete', 'style' => ''])] : [])]),
        ]);
    }

    private function secondFactor(Context $c): Page|Response
    {
        $account = $this->account($c);
        $accounts = $this->app->accounts();
        $crumbs = ['konto/sicherheit' => 'Sicherheit'];
        $codes = $this->once($c, 'recovery');
        if (\is_array($codes)) {
            return new Page('Wiederherstellungscodes', [
                Block::notice('Diese Codes siehst du nur jetzt. Drucke sie aus oder speichere sie in deinem Kennwortspeicher.', 'warning'),
                Block::copy('Deine Codes', \implode("\n", $codes), 'Jeder Code gilt einmal und ersetzt die App, wenn du sie verlierst.'), Block::buttons([new Button('Fertig', 'konto/sicherheit', [], '', true)]),
            ], '', [], $crumbs);
        }
        if ($account->hasSecondFactor) {
            if ($c->isPost()) {
                $accounts->confirm($account, $c->request->post('current'));
                if ($c->form() === 'codes') {
                    $c->session->set('recovery', $accounts->renewRecoveryCodes($account));

                    return $c->redirect('konto/zweiter-faktor');
                }
                $accounts->disableSecondFactor($account);
                $this->audit($c, 'Zweiter Faktor ausgeschaltet');

                return $c->redirect('konto/sicherheit', 'Der zweite Faktor ist ausgeschaltet.');
            }

            return new Page('Zweiter Faktor', [
                Block::section('Neue Wiederherstellungscodes', [Block::form('konto/zweiter-faktor', [$this->current()], 'Neue Codes erzeugen', ['id' => 'codes', 'style' => ''])], 'Die alten Codes gelten dann nicht mehr.'),
                Block::section('Ausschalten', [Block::form('konto/zweiter-faktor', [$this->current()], 'Zweiten Faktor ausschalten', ['id' => 'aus', 'style' => 'danger'])]),
            ], '', [], $crumbs);
        }
        $secret = $c->session->get('totp');
        if (!\is_string($secret)) {
            $secret = Totp::newSecret();
            $c->session->set('totp', $secret);
        }
        if ($c->isPost()) {
            $accounts->confirm($account, $c->request->post('current'));
            $codes = $accounts->enableSecondFactor($account, $secret, $c->post('code'));
            $c->session->set('totp', null);
            $c->session->set('recovery', $codes);
            $this->audit($c, 'Zweiter Faktor eingeschaltet');

            return $c->redirect('konto/zweiter-faktor', 'Der zweite Faktor ist eingeschaltet.');
        }

        return new Page('Zweiter Faktor', [
            Block::columns([
                [Block::section('1. App verbinden', [Block::image(QrCode::dataUri(Totp::uri($secret, $account->name, $c->state->name)), 'QR-Code für deine App'), Block::copy('Schlüssel zum Abtippen', \trim(\chunk_split($secret, 4, ' ')))], 'Scanne den Code mit einer App für Einmalcodes, etwa Aegis, 2FAS oder dem Kennwortspeicher deines Telefons.')],
                [Block::section('2. Bestätigen', [Block::form('konto/zweiter-faktor', [Field::text('code', 'Code aus der App', '', ['required' => true, 'inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'max' => 10]), $this->current()], 'Einschalten')])],
            ]),
        ], '', [], $crumbs);
    }

    private function data(Context $c): Page|Response
    {
        $account = $this->account($c);
        $accounts = $this->app->accounts();
        if ($c->isPost('auskunft')) {
            return Response::download((string)\json_encode($accounts->export($account), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), 'meine-daten-' . \date('Y-m-d') . '.json', 'application/json');
        }
        if ($c->isPost('loeschen')) {
            $accounts->confirm($account, $c->request->post('current'));
            if ($c->post('sure') !== '1') {
                throw new UserError('Bitte bestätige, dass du dein Konto löschen möchtest.', 'sure');
            }
            $this->audit($c, 'Konto gelöscht');
            $accounts->delete($account);
            $this->session($c)->logOut();

            return $c->redirect('', 'Dein Konto ist gelöscht.');
        }

        return new Page('Mein Konto', [
            $this->tabs('daten'),
            Block::section('Auskunft', [Block::form('konto/daten', [], 'Daten herunterladen', ['id' => 'auskunft', 'style' => ''])], 'Die Datei enthält alles, was zu deinem Konto und deinen Figuren gespeichert ist, auch deine Post.'),
            Block::section('Konto löschen', [Block::details('Konto endgültig löschen', [Block::form('konto/daten', [
                Block::text('Konto, Mitteilungen und Anmeldungen werden gelöscht. Deine Figuren gehören zum Staat und ruhen danach. Vorgänge und Post, an denen andere beteiligt sind, bleiben als Belege erhalten.'),
                $this->current(), Field::checkbox('sure', 'Ich möchte mein Konto endgültig löschen', false),
            ], 'Konto löschen', ['id' => 'loeschen', 'style' => 'danger'])], $c->error !== null && $c->form() === 'loeschen')]),
        ]);
    }
}
