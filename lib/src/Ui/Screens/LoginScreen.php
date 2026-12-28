<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Federation\Address;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Identity\Login;
use MuLink\Modules\Areas;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Freigabe der eigenen Identität für fremde Dienste, Anmeldung als Gast und Verweise aus anderen Staaten. */
final class LoginScreen extends Screen
{
    public function register(Ui $ui): void
    {
        $ui->route('anmeldung/freigabe', $this->consent(...), ['nav' => 'figuren', 'area' => 'login']);
        $guest = ['public' => true, 'nav' => 'start', 'area' => 'login'];
        $ui->route('gast', $this->guest(...), $guest);
        $ui->route('gast/zurueck', $this->back(...), $guest);
        $ui->route('gast/ende', $this->leave(...), $guest);
        $ui->route('neu', $this->compose(...), ['public' => true]);
        $ui->dashboard($this->guestWidget(...), 'zu-gast', 'Anmeldung für Gäste', ['for' => ['guest'], 'sort' => 40, 'hint' => 'Für Besucher, die in einem anderen Staat zu Hause sind']);
    }

    private function consent(Context $c): Page|Response
    {
        $login = $this->node->login();
        $source = $c->isPost() || $c->error !== null ? $c->request->post : $c->request->query;
        $request = $login->request($source);
        if ($c->isPost()) {
            if ($c->post('decision') === 'deny') {
                return Response::redirect($login->deny($c->state, $request));
            }
            $figure = null;
            foreach ($c->figures() as $candidate) {
                $figure = $candidate->id === $c->post('figure') ? $candidate : $figure;
            }

            return Response::redirect($login->approve($c->state, $figure ?? throw new UserError('Bitte wähle eine Figur.', 'figure'), $request, $c->postList('scopes'), $c->postList('credentials')));
        }
        if ($c->figure() === null) {
            return new Page("Bei „{$request['name']}“ anmelden", [Block::notice('Du brauchst dafür eine Figur. Lege eine an und starte die Anmeldung beim Dienst danach noch einmal.', 'info', new Button('Figur anlegen', 'figuren/neu', [], 'plus', true))]);
        }
        $figures = [];
        $credentials = [];
        foreach ($c->figures() as $figure) {
            $figures[$figure->id] = [$figure->name, $figure->address];
            foreach ($this->node->credentials()->list($c->state, 'held', [$figure->id]) as $credential) {
                if ($credential['status'] === 'valid') {
                    $credentials[$credential['id']] = "{$credential['title']} ({$figure->name})";
                }
            }
        }
        $optional = \array_diff_key(\array_intersect_key(Login::SCOPES, \array_flip($request['scopes'])), ['openid' => 1]);
        $fields = [];
        foreach (['client_id', 'redirect_uri', 'response_type', 'scope', 'state', 'nonce', 'code_challenge', 'code_challenge_method'] as $name) {
            if (\is_string($source[$name] ?? null)) {
                $fields[] = Field::hidden($name, $source[$name]);
            }
        }
        $fields[] = Field::radio('figure', 'Mit welcher Figur?', $figures, (string)$c->old('figure', $c->figure()->id), ['required' => true]);
        if ($optional !== []) {
            $fields[] = Field::checks('scopes', 'Zusätzlich freigeben', $optional, (array)$c->old('scopes', \array_values(\array_diff(\array_keys($optional), ['credentials']))));
        }
        if (isset($optional['credentials']) && $credentials !== []) {
            $fields[] = Field::checks('credentials', 'Welche Nachweise?', $credentials, (array)$c->old('credentials', []), ['help' => 'Nur Nachweise der gewählten Figur werden übermittelt.']);
        }

        return new Page("Bei „{$request['name']}“ anmelden", [
            Block::notice("Der Dienst **{$request['host']}** bekommt Name und Adresse der gewählten Figur. Dein Konto und deine anderen Figuren bleiben verborgen."),
            ...($this->node->portals()->isOwn($c->state, $request['host']) ? [Block::notice('Das ist ein eigenes Portal deines Staates. Es kann die Figur danach unter einer eigenen Nummer führen und ihr Nachweise ausstellen. Auf der Seite der Figur kannst du das beenden.')] : []),
            Block::form('anmeldung/freigabe', $fields, 'Freigeben und anmelden', ['value' => ['decision', 'allow'], 'secondary' => [['Abbrechen', 'decision', 'deny']]]),
        ]);
    }

    private function guest(Context $c): Page|Response
    {
        if ($c->isPost()) {
            $this->limit($c);
            try {
                $begin = $this->node->login()->begin($c->state, $c->post('address'), $c->post('back'));
            } catch (ProtocolError $e) {
                throw new UserError($e->forStrangers()->getMessage(), 'address');
            }
            $c->session->set('login:' . $c->state->id, $begin['session']);

            return Response::redirect($begin['url']);
        }
        $guest = $c->guest();

        return new Page('Als Gast anmelden', [
            ...($guest === null ? [] : [Block::notice("Du bist angemeldet: {$guest['name']} ({$guest['stateName']}).", 'success', new Button('Abmelden', 'gast/ende'))]),
            Block::form('gast', [
                Field::text('address', 'Deine Adresse oder die deines Staates', $c->old('address'), ['required' => true, 'max' => 250, 'placeholder' => 'clara@navaria.example', 'autocomplete' => 'username', 'inputmode' => 'email']), Field::hidden('back', (string)$c->old('back', $c->query('zurueck'))),
            ], 'Weiter zum Heimatstaat'),
        ], 'Du bestätigst die Anmeldung bei deinem Heimatstaat. Dein Kennwort bleibt dort.');
    }

    /** Besucher ohne Konto lösen Abrufe bei fremden Servern aus. Das hat Grenzen. */
    private function limit(Context $c): void
    {
        if (!$this->node->limiter()->allow('guest:' . Limiter::origin($c->request->clientIp), 20, 300)) {
            throw new UserError('Zu viele Versuche. Bitte warte einige Minuten.');
        }
    }

    private function back(Context $c): Response
    {
        $session = $c->session->get('login:' . $c->state->id);
        $c->session->set('login:' . $c->state->id, null);
        $guest = $this->node->login()->finish($c->state, $c->request->query, \is_array($session) ? $session : []);
        $c->session->set('guest:' . $c->state->id, $guest + ['since' => $this->node->clock->now()]);
        $this->node->fire('guest.arrived', ['state' => $c->state->id, 'guest' => $guest]);
        $back = (string)$session['return'];

        return $c->redirect(\preg_match('#^[a-z0-9/._-]*$#i', $back) === 1 ? $back : '', "Willkommen, {$guest['name']}.");
    }

    private function leave(Context $c): Response
    {
        $c->session->set('guest:' . $c->state->id, null);

        return $c->redirect('', 'Du bist als Gast abgemeldet.');
    }

    private function guestWidget(Context $c): ?Block
    {
        if ($this->node->areas()->isOff($c->state, 'login')) {
            return null;
        }
        $guest = $c->guest();
        if ($guest === null) {
            return $c->session->accountId() !== null ? null : Block::notice('Du kommst aus einem anderen Staat? Melde dich mit deiner Heimatadresse an.', 'info', new Button('Als Gast anmelden', 'gast', [], 'right-to-bracket'));
        }

        return Block::section('Zu Gast', [Block::facts([
            'Name' => $guest['name'], 'Adresse' => Inline::code($guest['address']), 'Heimatstaat' => $guest['stateName'], 'Ämter' => \implode(', ', \array_map(static fn (array $o): string => "{$o['title']} ({$o['institution']})", $guest['offices'])),
        ])], '', [new Button('Abmelden', 'gast/ende')]);
    }

    /**
     * Verweise aus fremden Oberflächen. Ohne eigenes Konto geht es nach Eingabe der Heimatadresse dort weiter.
     * Beispiel: `neu?an=<Kennung>&art=visa.application`.
     */
    private function compose(Context $c): Page|Response
    {
        $to = $c->query('an');
        $type = $c->query('art', 'mail');
        if ($c->isPost()) {
            $this->limit($c);
            $home = $c->post('home');
            try {
                $profile = $this->node->discovery()->locate(\str_contains($home, '@') ? Address::split($home)[1] : $home);
            } catch (ProtocolError $e) {
                throw new UserError($e->forStrangers()->getMessage(), 'home');
            }
            $target = $profile->endpoint('compose') ?? throw new UserError("{$profile->name} bietet das nicht an.", 'home');

            return Response::redirect(Url::with($target, ['an' => $c->post('an'), 'art' => $c->post('art')]));
        }
        if ($c->session->accountId() === null && $c->query('anmelden') === '1') {
            return Response::redirect($c->session->loginUrl($c->url('neu', ['an' => $to, 'art' => $type])));
        }
        $area = $type === 'mail' ? 'mail' : Areas::ofType($type);
        if ($c->session->accountId() !== null && $area !== '' && $this->node->areas()->isOff($c->state, $area)) {
            return new Page('Hier nicht möglich', [Block::notice("{$c->state->name} nutzt den Bereich „{$this->node->areas()->all()[$area]['title']}“ nicht.")]);
        }
        if ($c->session->accountId() !== null) {
            return $c->redirect($type === 'mail' ? 'post/neu' : 'vorgaenge/neu/' . (\preg_match(\MuLink\Cases\Definition::NAME, $type) === 1 ? $type : 'x'), '', ['an' => $to]);
        }

        return new Page('In deinem Heimatstaat fortfahren', [Block::form('neu', [
            Field::text('home', 'Deine Adresse oder die deines Staates', $c->old('home'), ['required' => true, 'max' => 250, 'placeholder' => 'clara@navaria.example', 'inputmode' => 'email']), Field::hidden('an', (string)$c->old('an', $to)), Field::hidden('art', (string)$c->old('art', $type)),
        ], 'Weiter')], 'Du handelst immer über deinen eigenen Staat. Wir leiten dich dorthin weiter.', [new Button('Hier anmelden', 'neu', ['an' => $to, 'art' => $type, 'anmelden' => '1'])]);
    }
}
