<?php

declare(strict_types=1);

namespace MuLink\Standalone\Setup;

use MuLink\Config;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Modules\Areas;
use MuLink\Node;
use MuLink\Standalone\Accounts\WebSession;
use MuLink\Standalone\App;
use MuLink\Standalone\Http\Addresses;
use MuLink\Standalone\Http\Headers;
use MuLink\Standalone\Http\Input;
use MuLink\Standalone\Maintenance\Backups;
use MuLink\Standalone\Maintenance\Requirements;
use MuLink\Standalone\Screens\SelfTestScreen;
use MuLink\Standalone\Ui\Color;
use MuLink\Standalone\Ui\Design;
use MuLink\Standalone\Ui\Emblem;
use MuLink\Standalone\Ui\Frame;
use MuLink\Standalone\Ui\StandaloneRenderer;
use MuLink\Storage\BackupFile;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\Server;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;

/**
 * Einrichtung im Browser. Es gibt immer genau einen aktuellen Schritt, alle anderen Adressen führen dorthin.
 */
final class Wizard
{
    private const TITLES = ['datenbank' => 'Datenbank', 'konto' => 'Dein Konto', 'staat' => 'Dein Staat', 'sicherung' => 'Sicherung', 'schluessel' => 'Schlüssel'];
    private const WAYS = ['neu' => ['datenbank', 'konto', 'staat', 'schluessel'], 'sicherung' => ['datenbank', 'sicherung', 'schluessel']];

    private readonly SetupSession $session;

    private readonly Installer $installer;

    private readonly SetupCode $code;

    public function __construct(private App $app, private readonly Input $input)
    {
        $this->session = new SetupSession($app->paths, $input->base . '/', $input->https);
        $this->installer = new Installer($app->paths);
        $this->code = new SetupCode($app->paths);
    }

    public function handle(): void
    {
        $step = $this->session->isOwner() ? (string)$this->session->get('step') : 'start';
        if ($this->input->path !== $step && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !($this->input->path === 'wiederherstellungsdatei' && $step === 'schluessel')) {
            $this->finish(Response::redirect($this->address($step)));

            return;
        }
        $this->finish($this->result($step));
    }

    private function address(string $step): string
    {
        return $this->input->url() . '/index.php?r=' . $step;
    }

    private function result(string $step): Page|Response
    {
        try {
            $request = Request::fromGlobals($this->input->path);
            $error = null;
        } catch (UserError $e) {
            $request = new Request('POST', $this->input->path, [], \array_filter($_POST, \is_string(...)));
            $error = new UserError('Die Datei ist zu groß für diesen Server. Lege sie per FTP in den Ordner daten/sicherungen, dann erscheint sie hier zur Auswahl.', 'file');
        }
        if ($request->isPost() && $request->post === []) {
            $error = new UserError('Die Datei ist zu groß für diesen Server. Lege sie per FTP in den Ordner daten/sicherungen, dann erscheint sie hier zur Auswahl.', 'file');
        }
        $address = (string)\preg_replace('#^https?://#', '', $this->input->url());
        $node = $this->app->config->exists() ? $this->app->node() : new Node(new NullConnection(), new Config($address, \str_repeat('-', 32), new Addresses($this->input->url(), false)));
        $name = $this->session->get('name');
        $c = new Context($node, new State('', 'einrichtung', \is_string($name) ? $name : 'µLink', true, [], 'active', 0, $address, false, null), $request, $this->session, $step);
        $handler = match (true) {
            $this->input->path === 'wiederherstellungsdatei' && $step === 'schluessel' => fn (Context $c): Response => $this->recoveryFile(),
            $step === 'datenbank' => $this->database(...),
            $step === 'konto' => $this->account(...),
            $step === 'staat' => $this->state(...),
            $step === 'sicherung' => $this->restore(...),
            $step === 'schluessel' => $this->keys(...),
            default => $this->start(...),
        };
        if ($request->isPost()) {
            try {
                if ($error !== null) {
                    throw $error;
                }
                if ($this->session->isOwner() && !$this->session->checkCsrf($request->post($this->session->csrfField()))) {
                    throw new UserError('Bitte sende das Formular noch einmal ab.');
                }
                if ($this->session->isOwner() && $c->form() === 'neustart') {
                    $this->installer->discard();
                    $this->session->close();

                    return Response::redirect($this->address('start'), 303);
                }

                return $handler($c);
            } catch (UserError $e) {
                $c->error = $e;
            } catch (ProtocolError $e) {
                $c->error = new UserError($e->getMessage());
            }
        }
        $page = $handler($c);
        if ($page instanceof Page) {
            $page->context = $c;
            if ($c->error !== null) {
                $page->status = 422;
                $page->flash = ['text' => $c->error->getMessage(), 'tone' => 'danger'];
            }
        }

        return $page;
    }

    private function advance(string $step): Response
    {
        $this->session->set('step', $step);

        return Response::redirect($this->address($step), 303);
    }

    private function start(Context $c): Page|Response
    {
        $https = $this->input->https || Input::isLocalHost($this->input->host);
        $findings = Requirements::check($this->app->paths);
        $findings[] = match (true) {
            $this->input->https => ['title' => 'HTTPS', 'tone' => 'success', 'text' => ''],
            $https => ['title' => 'Testbetrieb ohne HTTPS', 'tone' => 'info', 'text' => 'Auf dem eigenen Rechner geht das. Andere Staaten können sich so nicht verbinden.'],
            default => ['title' => 'HTTPS fehlt', 'tone' => 'danger', 'text' => 'Rufe diese Seite mit https:// am Anfang auf. Geht das nicht, schalte bei deinem Anbieter ein Zertifikat ein, meist kostenlos.'],
        };
        $blocked = Requirements::isBlocked($findings);
        if ($c->isPost()) {
            if ($blocked) {
                return Response::redirect($this->address('start'), 303);
            }
            $this->code->assert($c->request->post('code'));
            // Reste einer Einrichtung, deren Browser verloren ging. Fertige Instanzen fasst das nie an.
            $this->installer->discard();
            $this->session->claim();
            $this->session->set('way', $c->post('way') === 'sicherung' ? 'sicherung' : 'neu');

            return $this->advance('datenbank');
        }
        $open = \array_values(\array_filter($findings, static fn (array $f): bool => $f['tone'] !== 'success'));
        $blocked || $this->code->prepare();
        $folder = \basename($this->app->paths->data);
        $ready = $blocked ? Block::notice('Der Server ist noch nicht bereit.', 'danger') : Block::notice($open === [] ? 'Der Server erfüllt alle Voraussetzungen.' : 'Der Server ist bereit. Ein Hinweis steht unten.', 'success');

        return new Page('µLink einrichten', [
            $ready,
            ...($this->session->isClaimed() ? [Block::notice('In einem anderen Browser hat die Einrichtung schon begonnen. Beginnst du hier von vorn, gehen die Eingaben dort verloren.', 'warning')] : []),
            ...($open === [] ? [] : [SelfTestScreen::findings($open)]),
            Block::facts(['Adresse deines Staates' => Inline::code($c->state->address)]),
            ...($blocked ? [Block::buttons([new Button('Noch einmal prüfen', 'start', [], 'rotate', true)])] : [
                Block::form('start', [
                    Field::text('code', 'Einrichtungscode', $c->old('code'), ['required' => true, 'max' => 60, 'autocomplete' => 'off', 'help' => "Er beweist, dass dir der Webspace gehört. Öffne den Ordner {$folder} mit deinem FTP-Programm oder in der Dateiverwaltung deines Anbieters. Dort liegt jetzt eine Datei „einrichtungscode-….txt“. Der Code steht in ihrem Namen, zum Beispiel ab3d-ef5h-jk7m."]),
                    Field::radio('way', 'Was möchtest du tun?', ['neu' => ['Einen neuen Staat einrichten', 'Dauert etwa fünf Minuten.'], 'sicherung' => ['Eine Sicherung einspielen', 'Für den Umzug von einem anderen Server oder aus einem Forum.']], (string)$c->old('way', 'neu'), ['required' => true]),
                ], 'Beginnen'),
            ]),
        ]);
    }

    private function database(Context $c): Page|Response
    {
        if ($c->isPost('zurueck')) {
            $this->session->close();

            return Response::redirect($this->address('start'), 303);
        }
        $drivers = \PDO::getAvailableDrivers();
        if ($c->isPost()) {
            @\set_time_limit(120);
            $database = $c->post('driver') === 'mysql'
                ? Installer::mysql($c->post('host'), (int)$c->post('port', '3306'), $c->post('dbname'), $c->post('user'), $c->request->post('dbpassword'), $c->post('prefix'))
                : Installer::sqlite();
            $this->app = $this->installer->prepare($this->input->url(), $database);

            return $this->advance($this->session->get('way') === 'sicherung' ? 'sicherung' : 'konto');
        }
        $options = [];
        if (\in_array('sqlite', $drivers, true)) {
            $options['sqlite'] = ['Eine Datei auf dem Webspace', 'Braucht keine Zugangsdaten und reicht für die meisten Staaten.'];
        }
        if (\in_array('mysql', $drivers, true)) {
            $options['mysql'] = ['MySQL oder MariaDB', 'Für viele gleichzeitige Besucher. Die Zugangsdaten stehen in der Verwaltung deines Webspace.'];
        }

        return new Page('Wo sollen die Daten liegen?', [Block::form('datenbank', [
            Field::radio('driver', 'Datenbank', $options, (string)$c->old('driver', \array_key_first($options)), ['required' => true]),
            ...(isset($options['mysql']) ? [Block::fieldset('Zugang zu MySQL oder MariaDB', [
                Field::text('host', 'Server', $c->old('host', 'localhost'), ['max' => 200]), Field::make('number', 'port', 'Port', $c->old('port', '3306'), ['min' => 1, 'max' => 65535]),
                Field::text('dbname', 'Name der Datenbank', $c->old('dbname'), ['max' => 64]), Field::text('user', 'Benutzer', $c->old('user'), ['max' => 80, 'autocomplete' => 'off']),
                Field::make('password', 'dbpassword', 'Kennwort', null, ['autocomplete' => 'off']), Field::text('prefix', 'Vorsatz der Tabellen', $c->old('prefix', 'mulink_'), ['max' => 20]),
            ])] : []),
        ], 'Prüfen und weiter')]);
    }

    private function account(Context $c): Page|Response
    {
        if ($c->isPost()) {
            $password = $c->request->post('password');
            if ($password !== $c->request->post('repeat')) {
                throw new UserError('Die beiden Kennwörter sind verschieden.', 'repeat');
            }
            $account = $this->app->accounts()->create($c->post('name'), $c->post('email'), $password, true);
            $this->session->set('account', $account->id);

            return $this->advance($this->app->node()->states()->all() === [] ? 'staat' : 'schluessel');
        }

        return new Page('Dein Konto als Betreiber', [Block::form('konto', [
            Field::text('name', 'Name', $c->old('name'), ['required' => true, 'max' => 40, 'autocomplete' => 'username', 'help' => 'Damit meldest du dich an. Deine Figuren im Spiel bekommen eigene Namen.']),
            Field::make('email', 'email', 'E-Mail-Adresse', $c->old('email'), ['max' => 190, 'autocomplete' => 'email', 'help' => 'Für vergessene Kennwörter. Andere sehen sie nicht.']),
            Field::make('password', 'password', 'Kennwort', null, ['required' => true, 'autocomplete' => 'new-password', 'help' => 'Mindestens 10 Zeichen.']),
            Field::make('password', 'repeat', 'Kennwort wiederholen', null, ['required' => true, 'autocomplete' => 'new-password']),
        ], 'Weiter')]);
    }

    private function state(Context $c): Page|Response
    {
        $modules = [];
        foreach ($this->app->node()->modules()->all() as $id => $module) {
            $needs = $this->app->node()->modules()->needs($id);
            $modules[$id] = [(string)$module->manifest['title'], (string)($module->manifest['description'] ?? '') . ($needs === [] ? '' : ' Schaltet auch ein: ' . \implode(', ', $needs) . '.')];
        }
        if ($c->isPost()) {
            $state = $this->installer->createState($this->app, $c->post('name'), $c->post('handle'), $c->post('description'), $c->post('color'), $c->postList('modules'), $c->post('extent') ?: Areas::WHOLE);
            $this->session->set('name', $state->name);

            return $this->advance('schluessel');
        }

        return new Page('Dein Staat', [Block::form('staat', [
            Field::text('name', 'Name', $c->old('name'), ['required' => true, 'max' => 120, 'placeholder' => 'Republik Navaria']),
            Field::text('handle', 'Kürzel', $c->old('handle'), ['required' => true, 'max' => 40, 'placeholder' => 'navaria', 'pattern' => '[a-z0-9]([a-z0-9\\-]*[a-z0-9])?', 'help' => 'Kleinbuchstaben, Ziffern und Bindestriche. Es lässt sich später nicht ändern.']),
            Field::textarea('description', 'Beschreibung', $c->old('description'), ['max' => 3000, 'rows' => 4, 'help' => 'Ein paar Sätze für Besucher und andere Staaten.']),
            Field::make('color', 'color', 'Farbe', $c->old('color', Color::FALLBACK), ['required' => true, 'help' => 'Sie prägt das Aussehen deiner Seiten.']),
            ...(isset($modules['bank']) ? [Field::radio('extent', 'Umfang', Areas::EXTENTS, $c->old('extent', Areas::WHOLE), ['required' => true, 'help' => 'Unter „Verwaltung“, „Bereiche“ änderst du das jederzeit.'])] : []),
            ...($modules === [] ? [] : [Field::checks('modules', 'Module', $modules, $c->old('modules', []), ['help' => 'Module schaltest du jederzeit ein und aus.'])]),
        ], 'Staat gründen')], 'Name, Beschreibung und Farbe kannst du später jederzeit ändern.');
    }

    private function restore(Context $c): Page|Response
    {
        $backups = $this->app->backups();
        $files = [];
        foreach ($backups->list() as $file) {
            $files[$file['name']] = $file['name'];
        }
        if ($c->isPost()) {
            Server::relax();
            $password = $c->request->post('password');
            $backup = $c->post('stored') !== ''
                ? BackupFile::open($backups->path($c->post('stored')), $password)
                : new BackupFile($c->request->open('file') ?? throw new UserError('Bitte wähle die Sicherung aus.', 'file'), $password);
            $this->app->node()->backup()->restore($backup);
            $state = $this->app->node()->states()->default() ?? throw new UserError('In der Sicherung steht kein Staat.', 'file');
            $this->session->set('name', $state->name);

            return $this->advance($this->app->accounts()->operators() === [] ? 'konto' : 'schluessel');
        }

        return new Page('Sicherung einspielen', [
            Block::notice('Läuft der Staat am alten Ort noch? Schalte ihn dort ab, bevor du hier fortfährst. Zwei gleichzeitige Fassungen bringen deine Partner durcheinander.', 'warning'),
            Block::form('sicherung', [
                ...($files === [] ? [] : [Field::select('stored', 'Datei auf dem Server', ['' => 'Keine'] + $files, $c->old('stored', \array_key_first($files)))]),
                Field::file('file', 'Datei von deinem Rechner', ['required' => $files === [], 'accept' => '.mu', 'help' => 'Dieser Server nimmt Dateien bis ' . Backups::limit('upload_max_filesize', 'post_max_size') . ' an. Größere legst du per FTP in den Ordner daten/sicherungen.']),
                Field::make('password', 'password', 'Kennwort der Sicherung', null, ['required' => true, 'autocomplete' => 'off']),
            ], 'Einspielen'),
        ]);
    }

    private function recoveryFile(): Response
    {
        $node = $this->app->node();
        $state = $node->states()->default() ?? throw new \LogicException('Es gibt noch keinen Staat.');
        $content = $node->states()->recoveryFile($state);
        $node->settings->set($state->id, 'recovery_saved', $node->clock->now());

        return Response::download($content, "wiederherstellung-{$state->handle}.json", 'application/json');
    }

    private function keys(Context $c): Page|Response
    {
        $node = $this->app->node();
        $state = $node->states()->default() ?? throw new \LogicException('Es gibt noch keinen Staat.');
        $new = $this->session->get('way') !== 'sicherung';
        if ($c->isPost()) {
            if ($new && $node->settings->get($state->id, 'recovery_saved') === null) {
                throw new UserError('Bitte lade zuerst die Wiederherstellungsdatei herunter.');
            }
            if ($c->post('sure') !== '1') {
                throw new UserError('Bitte bestätige, dass du alles sicher aufbewahrt hast.', 'sure');
            }

            return $this->complete();
        }

        return new Page($new ? 'Zwei Dinge für deinen Tresor' : 'Kennwort der neuen Sicherungen', [
            ...($new ? [Block::section('Wiederherstellungsdatei', [
                Block::text('Sie beweist, dass dir der Staat gehört. Nur mit ihr bekommst du ihn nach einem Einbruch oder Datenverlust zurück. Lege die Datei auf einen USB-Stick oder in deinen Passwortmanager, nicht auf diesen Server.'),
                Block::buttons([new Button('Datei herunterladen', 'wiederherstellungsdatei', [], 'download', true)]),
            ])] : []),
            Block::section($new ? 'Kennwort der Sicherungen' : '', [
                Block::text('Die Anwendung sichert jeden Tag alle Daten auf dem Server. Zum Einspielen einer dieser Sicherungen brauchst du das Kennwort hier. Es wird nur jetzt angezeigt. Lädst du später selbst eine Sicherung herunter, wählst du dafür ein eigenes Kennwort.'),
                Block::copy('Kennwort', $this->app->config->text('backup_password')),
            ]),
            Block::form('schluessel', [Field::checkbox('sure', $new ? 'Ich habe die Datei und das Kennwort sicher aufbewahrt' : 'Ich habe das Kennwort sicher aufbewahrt', false, ['required' => true])], 'Einrichtung abschließen'),
        ]);
    }

    /** Sperrt die Einrichtung, meldet das neue Konto an und führt zu den letzten Handgriffen. */
    private function complete(): Response
    {
        @\set_time_limit(120);
        $accountId = $this->session->get('account');
        $app = $this->app = $this->installer->complete($this->app, $this->input->rewriteSeen);
        $this->session->close();
        $state = $app->node()->states()->default() ?? throw new \LogicException('Es gibt noch keinen Staat.');
        $account = \is_string($accountId) ? $app->accounts()->find($accountId) : null;
        if ($account === null) {
            // Nach einer Sicherung gelten die Konten von dort, auch ihr zweiter Faktor.
            return Response::redirect($app->addresses()->page('anmelden', $state, ['zurueck' => \substr($app->addresses()->page('verwaltung/server/start', $state), \strlen($app->addresses()->base()) + 1)]), 303);
        }
        $web = new WebSession($app->node(), $app->accounts(), $app->options(), $app->addresses(), $this->input->base . '/', $app->config->isHttps());
        $web->logIn($account);
        $web->save();
        $web->sendCookie();
        $app->node()->audit()->add('', $account->id, 'Anwendung eingerichtet');

        return Response::redirect($app->addresses()->page('verwaltung/server/start', $state), 303);
    }

    private function finish(Page|Response $result): void
    {
        if ($result instanceof Page) {
            $nonce = \base64_encode(\random_bytes(16));
            $result = new Response($result->status, $this->render($result, $nonce), ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'] + Headers::page("'self' 'nonce-{$nonce}'", false, false));
        }
        $this->session->save();
        $result->send();
        if ($this->app->config->isInstalled()) {
            $this->app->node()->runDeferred();
        }
    }

    private function render(Page $page, string $nonce): string
    {
        $e = static fn (string $t): string => \htmlspecialchars($t, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $renderer = new StandaloneRenderer(Frame::asset($this->app, 'icons.svg'));
        $content = $renderer->content($page);
        $current = $page->context->route;
        $steps = '';
        if ($current !== 'start') {
            $way = self::WAYS[$this->session->get('way') === 'sicherung' ? 'sicherung' : 'neu'];
            if ($current === 'konto' && !\in_array('konto', $way, true)) {
                \array_splice($way, 2, 0, ['konto']);
            }
            $position = (int)\array_search($current, $way, true);
            foreach ($way as $i => $step) {
                $steps .= '<li' . ($i === $position ? ' aria-current="step"' : ($i < $position ? ' class="app-done"' : '')) . '><span>' . $e(self::TITLES[$step]) . '</span>' . ($i < $position ? '<span class="mu-visually-hidden"> erledigt</span>' : '') . '</li>';
            }
            $steps = '<nav class="app-steps" aria-label="Fortschritt"><ol>' . $steps . '</ol></nav>';
        }
        $design = Design::of($this->app, null);
        $flash = $page->flash === null ? '' : '<div class="app-flash">' . $renderer->block(Block::notice($page->flash['text'], $page->flash['tone'])) . '</div>';
        $restart = \in_array($current, ['start'], true) ? '' : '<form method="post" class="app-restart" action="' . $e($this->address($current)) . '" data-mu-confirm="Alle bisherigen Eingaben gehen verloren. Von vorn beginnen?"><input type="hidden" name="' . $this->session->csrfField() . '" value="' . $e($this->session->csrfToken()) . '"><input type="hidden" name="_form" value="' . ($current === 'datenbank' ? 'zurueck' : 'neustart') . '"><button type="submit" class="app-link">Von vorn beginnen</button></form>';
        $title = ($page->flash !== null ? 'Fehler: ' : '') . $page->title . ($current === 'start' ? '' : ' · µLink einrichten');

        return Frame::head($this->app, $design, $title, 'µLink', Emblem::plainIcon(Color::FALLBACK), $nonce, '<meta name="robots" content="noindex">') . '<body class="app app-setup"' . $design->attributes() . '><header class="app-head"><div class="app-head-inner"><span class="app-brand">'
            . '<span class="app-name"><span class="app-name-own">µLink</span> <span class="app-name-form">Einrichtung</span></span></span></div></header><div class="app-body"><main id="inhalt" class="app-main"><div class="app-content">' . $steps . '<header class="app-title"><h1>' . $e($page->title) . '</h1>' . ($page->intro === '' ? '' : '<p class="app-intro">' . $e($page->intro) . '</p>') . '</header>'
            . $flash . $content . $restart . '</div></main></div></body></html>';
    }
}
