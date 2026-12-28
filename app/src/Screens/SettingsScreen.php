<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Http\Response;
use MuLink\Standalone\Accounts\Accounts;
use MuLink\Standalone\App;
use MuLink\Standalone\Http\Proxies;
use MuLink\Standalone\Maintenance\BackgroundRun;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Betrieb der Anwendung: Registrierung, Wartung, Hintergrundlauf, E-Mail, rechtliche Seiten. */
final class SettingsScreen extends Screen
{
    public function register(Ui $ui): void
    {
        $o = ['operator' => true, 'nav' => 'server'];
        $ui->route('verwaltung/server', $this->general(...), $o);
        $ui->route('verwaltung/server/mail', $this->mail(...), $o);
        $ui->nav('admin', 'server', 'Server', 'verwaltung/server', ['icon' => 'server', 'sort' => 95, 'visible' => static fn (Context $c): bool => $c->isOperator()]);
        $ui->setBackground(fn (): array => $this->app->backgroundRun()->cron());
    }

    private function general(Context $c): Page|Response
    {
        $options = $this->app->options();
        $route = 'verwaltung/server';
        if ($c->isPost('lauf')) {
            @\set_time_limit(120);
            $result = $this->app->backgroundRun()->run('manual', 20);

            return $c->redirect($route, $result === null ? 'Es läuft schon ein Hintergrundlauf.' : "Fertig. Zugestellte Nachrichten: {$result['messages']}, erledigte Aufgaben: {$result['jobs']}.", [], $result === null ? 'info' : 'success');
        }
        if ($c->isPost('wartung')) {
            $options->set('maintenance', $c->post('maintenance') === '1');
            $options->set('maintenance_text', \mb_substr($c->post('maintenance_text'), 0, 1000));
            $this->audit($c, $c->post('maintenance') === '1' ? 'Wartungsmodus eingeschaltet' : 'Wartungsmodus ausgeschaltet');

            return $c->redirect($route, $c->post('maintenance') === '1' ? 'Der Wartungsmodus ist eingeschaltet.' : 'Der Wartungsmodus ist ausgeschaltet.');
        }
        if ($c->isPost('konten')) {
            $options->set('registration', $c->post('registration') === 'open' ? 'open' : 'closed');
            $options->set('approval', $c->post('approval') === '1');
            $options->set('figures', $c->post('figures') === '1');
            $this->audit($c, 'Regeln für Konten geändert');

            return $c->redirect($route, 'Gespeichert.');
        }
        if ($c->isPost('recht')) {
            foreach (['imprint', 'privacy'] as $name) {
                $options->set($name, \mb_substr($c->post($name), 0, 30000));
            }

            return $c->redirect($route, 'Gespeichert.');
        }
        if ($c->isPost('vorschaltserver')) {
            $this->app->config->save(['trusted_proxies' => Proxies::parse($c->post('proxies'))]);
            $this->audit($c, 'Vorschaltserver geändert');

            return $c->redirect($route, 'Gespeichert. Prüfe jetzt unten, ob dort deine eigene Adresse steht.');
        }
        $run = $options->get('run');
        $running = (int)$run['at'] > 0;
        $cron = $this->app->backgroundRun()->cron();

        return new Page('Server', [
            ServerTabs::block(''),
            Block::section('Hintergrundlauf', [
                Block::notice("{$cron['title']}. {$cron['text']}", $cron['tone']),
                Block::facts([
                    'Cronjob zuletzt' => $cron['at'] > 0 ? Inline::time($cron['at']) : 'Noch nie',
                    'Letzter Lauf' => $running ? Inline::time((int)$run['at']) : 'Noch keiner', 'Ausgelöst durch' => $running ? BackgroundRun::SOURCES[$run['source']] ?? '' : '',
                    'Dauer' => $running ? \number_format((float)$run['seconds'], 1, ',', '.') . ' Sekunden' : '', 'Fehler' => $run['error'] === '' ? '' : Inline::badge($run['error'], 'danger'),
                ]),
                Block::form($route, [], 'Jetzt ausführen', ['id' => 'lauf', 'style' => '']),
                Block::details('Cronjob einrichten', self::cronHelp($this->app), $cron['at'] === 0),
            ], 'Er stellt Nachrichten zu, prüft Fristen und legt Sicherungen an.'),
            Block::section('Wartungsmodus', [Block::form($route, [
                Field::checkbox('maintenance', 'Seiten nur für Betreiber zeigen', (bool)$c->old('maintenance', (bool)$options->get('maintenance'), 'wartung')),
                Field::textarea('maintenance_text', 'Hinweis für Besucher', $c->old('maintenance_text', $options->text('maintenance_text'), 'wartung'), ['rows' => 2, 'max' => 1000]),
            ], 'Speichern', ['id' => 'wartung'])], 'Andere Staaten erreichen deinen Server weiterhin.'),
            Block::section('Konten', [Block::form($route, [
                Field::radio('registration', 'Neue Konten', ['closed' => ['Nur auf Einladung', 'Du lädst Personen unter „Benutzerkonten“ ein.'], 'open' => ['Offen für alle', 'Jeder kann sich registrieren.']], (string)$c->old('registration', $options->text('registration'), 'konten'), ['required' => true]),
                Field::checkbox('approval', 'Betreiber geben neue Konten frei', (bool)$c->old('approval', (bool)$options->get('approval'), 'konten'), ['help' => 'Gilt für die offene Registrierung.']),
                Field::checkbox('figures', 'Spieler legen ihre Figuren selbst an', (bool)$c->old('figures', (bool)$options->get('figures'), 'konten')),
            ], 'Speichern', ['id' => 'konten'])]),
            $this->proxies($c, $route),
            Block::section('Rechtliche Seiten', [Block::form($route, [
                Field::textarea('imprint', 'Impressum', $c->old('imprint', $options->text('imprint'), 'recht'), ['rows' => 4, 'help' => 'Ein Text oder die Adresse einer vorhandenen Seite.']),
                Field::textarea('privacy', 'Datenschutzerklärung', $c->old('privacy', $options->text('privacy'), 'recht'), ['rows' => 4, 'help' => 'Ein Text oder die Adresse einer vorhandenen Seite.']),
            ], 'Speichern', ['id' => 'recht'])], 'Verweise darauf stehen am Ende jeder Seite.'),
        ]);
    }

    private function proxies(Context $c, string $route): Block
    {
        $state = Proxies::state();
        $trusted = $this->app->config->trustedProxies();

        return Block::section('Vorschaltserver', [
            ...($state['problem'] === 'unlisted' ? [Block::notice("Diese Anfrage kam über {$state['sender']}. Ist das dein Vorschaltserver, dann trage die Adresse ein.", 'warning')] : []),
            Block::facts(['Deine Adresse aus Sicht dieses Servers' => $state['visitor'], 'Weitergereicht von' => $state['trusted'] ? $state['sender'] : null]),
            Block::form($route, [
                Field::textarea('proxies', 'Adressen oder Netze', $c->old('proxies', \implode("\n", $trusted), 'vorschaltserver'), ['rows' => 3, 'max' => 5000, 'placeholder' => '172.18.0.0/16', 'help' => 'Eine Angabe je Zeile. Trage nur eigene Server ein. Wer hier steht, bestimmt, welche Adresse ein Besucher hat.']),
            ], 'Speichern', ['id' => 'vorschaltserver']),
        ], 'Nur nötig, wenn Besucher über einen anderen Server hierher kommen, etwa Traefik, Pangolin, Cloudflare oder einen Tunnel. Sonst bleibt das Feld leer.');
    }

    /** @return list<Block> */
    public static function cronHelp(App $app): array
    {
        $php = @\is_executable(\PHP_BINDIR . '/php') ? \PHP_BINDIR . '/php' : 'php';

        return [
            Block::text('Lege in der Verwaltung deines Webspace einen Cronjob an, am besten jede Minute. Geht das nur seltener, reichen auch fünf oder fünfzehn Minuten. Nimm eine der beiden Formen.'),
            Block::copy('Befehl', $php . ' ' . $app->paths->root . '/cron.php'),
            Block::copy('Adresse zum Aufrufen', $app->config->url() . '/cron.php?key=' . $app->config->text('cron_key'), 'Wer die Adresse kennt, kann nur den Lauf anstoßen.'),
        ];
    }

    private function mail(Context $c): Page|Response
    {
        $mailer = $this->app->mailer();
        $stored = $mailer->settings();
        $route = 'verwaltung/server/mail';
        if ($c->isPost()) {
            $transport = \in_array($c->post('transport'), ['none', 'mail', 'smtp'], true) ? $c->post('transport') : 'none';
            $settings = [
                'transport' => $transport, 'from' => $transport === 'none' ? $c->post('from') : (Accounts::validSender($c->post('from'))), 'host' => \trim($c->post('host')), 'port' => (int)$c->post('port', '587'),
                'encryption' => \in_array($c->post('encryption'), ['tls', 'ssl', 'none'], true) ? $c->post('encryption') : 'tls', 'user' => $c->post('user'), 'password' => $c->request->post('mail_password') !== '' ? $c->request->post('mail_password') : ($c->post('user') === $stored['user'] && \trim($c->post('host')) === $stored['host'] ? $stored['password'] : ''),
            ];
            if ($transport === 'smtp' && (\preg_match('/^[A-Za-z0-9.-]+$/', $settings['host']) !== 1 || $settings['port'] < 1 || $settings['port'] > 65535)) {
                throw new UserError('Bitte gib Server und Port an, zum Beispiel smtp.example.org und 587.', 'host');
            }
            // Über diesen Weg gehen die Links für neue Kennwörter.
            $this->app->accounts()->confirm($this->account($c), $c->request->post('current'));
            if ($transport !== 'none' && $c->post('test') !== '') {
                $to = Accounts::validSender($c->post('test'), 'test');
                $mailer->send($to, 'Testnachricht: ' . $c->state->name, "Der E-Mail-Versand funktioniert.\n", $settings);
            }
            $mailer->save($settings);
            $this->audit($c, 'E-Mail-Versand geändert');

            return $c->redirect($route, $transport === 'none' ? 'Der E-Mail-Versand ist ausgeschaltet.' : ($c->post('test') === '' ? 'Gespeichert.' : 'Gespeichert. Die Testnachricht ist verschickt. Schau in dein Postfach.'));
        }

        return new Page('Server', [
            ServerTabs::block('mail'),
            Block::form($route, [
                Field::radio('transport', 'Versand', ['none' => 'Keine E-Mails verschicken', 'mail' => ['Über den Webspace', 'Braucht keine Zugangsdaten. Manche Anbieter erlauben nur Absender der eigenen Domain.'], 'smtp' => ['Über ein Postfach (SMTP)', 'Am zuverlässigsten. Die Zugangsdaten stehen bei deinem E-Mail-Anbieter.']], (string)$c->old('transport', $stored['transport']), ['required' => true]),
                Field::make('email', 'from', 'Absender', $c->old('from', $stored['from']), ['max' => 190, 'placeholder' => 'staat@example.org']),
                Block::fieldset('Zugang zum Postfach', [
                    Field::text('host', 'Server', $c->old('host', $stored['host']), ['max' => 200, 'placeholder' => 'smtp.example.org']), Field::make('number', 'port', 'Port', $c->old('port', (string)$stored['port']), ['min' => 1, 'max' => 65535]),
                    Field::select('encryption', 'Verschlüsselung', ['tls' => 'STARTTLS (meist Port 587)', 'ssl' => 'TLS (meist Port 465)', 'none' => 'Keine'], $c->old('encryption', $stored['encryption'])),
                    Field::text('user', 'Benutzername', $c->old('user', $stored['user']), ['max' => 200, 'autocomplete' => 'off']), Field::make('password', 'mail_password', 'Kennwort', null, ['autocomplete' => 'new-password', 'help' => $stored['password'] === '' ? '' : 'Lass das Feld leer, um das gespeicherte Kennwort zu behalten.']),
                ], 'Nur für den Versand über ein Postfach.'),
                Field::make('email', 'test', 'Testnachricht an', $c->old('test', (string)$this->account($c)->email), ['max' => 190, 'help' => 'Gespeichert wird nur, wenn der Versand klappt. Lass das Feld leer, um ohne Test zu speichern.']),
                Field::make('password', 'current', 'Kennwort deines Kontos', null, ['required' => true, 'autocomplete' => 'current-password', 'help' => 'Über den Versand laufen auch die Links für neue Kennwörter.']),
            ]),
        ], 'E-Mails braucht die Anwendung für vergessene Kennwörter, Einladungen und Mitteilungen.');
    }
}
