<?php

declare(strict_types=1);

namespace MuLink\Standalone;

use MuLink\Federation\State;
use MuLink\Modules\Extent;
use MuLink\Standalone\Accounts\Account;
use MuLink\Standalone\Http\Input;
use MuLink\Standalone\Http\Moved;
use MuLink\Standalone\Maintenance\SelfTest;
use MuLink\Standalone\Setup\Installer;
use MuLink\Standalone\Ui\Color;
use MuLink\Standalone\Ui\DesignFiles;
use MuLink\Standalone\Ui\DesignStore;
use MuLink\Storage\BackupFile;
use MuLink\Support\ProtocolError;
use MuLink\Support\Server;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Kommandozeile für Betreiber mit Zugang zum Server und für Tests mit mehreren Instanzen.
 */
final class Console
{
    private const HELP = <<<'TEXT'
        Verwendung: php bin/console <Befehl> [--daten=ORDNER] [Optionen]

        einrichten       Neuen Server einrichten
                         --adresse=https://staat.example --staat="Republik Navaria" --kuerzel=navaria
                         [--beschreibung=… --farbe=#1d5c63 --module=wisim,flughafen]
                         [--umfang=einfach]   Nur Bank und Flughafen, oder was --module nennt: bank, flughafen, post.
                                          Mit wirtschaft kommen Firmen und Markt dazu. Sonst ist es ein ganzer Staat.
                         [--name=Betreiber --email=… --kennwort=…]   Ohne Kennwort wird eines erzeugt.
                         [--mysql=server:3306/datenbank --benutzer=… --dbkennwort=… --vorsatz=mulink_]   Sonst SQLite.
                         [--kurz]       Der Server schreibt Adressen um.
                         [--unsicher]   HTTP und interne Adressen erlauben. Nur für Tests auf dem eigenen Rechner.
        staat            Weiteren Staat anlegen: --staat=… --kuerzel=… [--beschreibung=… --farbe=… --module=… --umfang=…]
        konto            Konto anlegen: --name=… [--email=… --kennwort=… --betreiber --spielleitung=kuerzel]
        kennwort         Neues Kennwort setzen und den zweiten Faktor entfernen: --name=… [--kennwort=…]
        lauf             Hintergrundlauf ausführen: [--sekunden=50]
        status           Zustand anzeigen
        selbsttest       Erreichbarkeit und Schutz der Daten prüfen
        sicherung        Sicherung anlegen: [--ziel=DATEI --kennwort=…]
        einspielen       Sicherung einspielen, ersetzt alle Daten: --datei=… [--kennwort=…]
        schluesseldatei  Wiederherstellungsdatei ausgeben: [--kuerzel=…]
        adresse          Adresse des Servers ändern: --adresse=…
        wartung          Wartungsmodus: an oder aus
        gestaltung       Eigenes CSS abschalten, falls eine Seite nicht mehr zu bedienen ist: --kuerzel=…
                         [--alles]      Die ganze Gestaltung zurücksetzen
        server           Testserver starten: [--port=8000 --prozesse=4]

        TEXT;

    /** @var array<string, string> */
    private array $options = [];

    /** @var list<string> */
    private array $arguments = [];

    private ?App $app = null;

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $console = new self();
        foreach ($argv as $argument) {
            if (\preg_match('/^--([a-z]+)(?:=(.*))?$/s', $argument, $m) === 1) {
                $console->options[$m[1]] = $m[2] ?? '1';
            } else {
                $console->arguments[] = $argument;
            }
        }
        try {
            $command = (string)\array_shift($console->arguments);

            return $console->run(isset($console->options['hilfe']) || isset($console->options['help']) || $command === '-h' ? 'hilfe' : $command);
        } catch (UserError|ProtocolError $e) {
            \fwrite(\STDERR, $e->getMessage() . "\n");
        } catch (\Throwable $e) {
            \fwrite(\STDERR, $e::class . ': ' . $e->getMessage() . "\n");
        }

        return 1;
    }

    private function option(string $name, ?string $default = null): string
    {
        return $this->options[$name] ?? $default ?? throw new UserError("Es fehlt --{$name}=…");
    }

    private function say(string $text): void
    {
        echo $text . "\n";
    }

    private function paths(): Paths
    {
        $data = $this->option('daten', '');
        // Auf der Kommandozeile zählt der Ordner, in dem man gerade steht.
        if ($data !== '' && \preg_match('#^(/|[A-Za-z]:[\\\\/])#', $data) !== 1) {
            $data = \getcwd() . '/' . $data;
        }

        return Paths::detect($data);
    }

    private function app(): App
    {
        if ($this->app === null) {
            $app = new App($this->paths());
            if (!$app->config->isInstalled()) {
                throw new UserError('Die Anwendung ist noch nicht eingerichtet. Datenordner: ' . $app->paths->data);
            }
            if ($app->migration()->isNeeded() && !$app->migration()->run()) {
                throw new UserError('Die Anwendung wird gerade aktualisiert.');
            }
            $this->app = $app;
        }

        return $this->app;
    }

    private function run(string $command): int
    {
        switch ($command) {
            case 'einrichten':
                return $this->install();
            case 'staat':
                $state = $this->createState($this->app());
                $this->app()->node()->audit()->add($state->id, 'kommandozeile', 'state.create', ['name' => $state->name]);
                $this->finish();
                $this->say("{$state->name}: {$state->address}");

                return 0;
            case 'konto':
                [$account, $password] = $this->createAccount($this->app(), isset($this->options['betreiber']));
                if (isset($this->options['spielleitung'])) {
                    $state = $this->app()->node()->states()->byHandle($this->option('spielleitung')) ?? throw new UserError('Diesen Staat gibt es hier nicht.');
                    $this->app()->accounts()->setGameMasterOf($account, [$state->id]);
                }
                $this->say("Konto {$account->name} ist angelegt." . ($password === null ? '' : " Kennwort: {$password}"));

                return 0;
            case 'kennwort':
                $accounts = $this->app()->accounts();
                $account = $accounts->byLogin($this->option('name')) ?? throw new UserError('Dieses Konto gibt es nicht.');
                $password = $this->option('kennwort', '') ?: Configuration::readablePassword();
                $accounts->setPassword($account, $password);
                $accounts->disableSecondFactor($account);
                $this->app()->node()->audit()->add('', 'kommandozeile', 'Kennwort gesetzt', ['name' => $account->name]);
                $this->say(isset($this->options['kennwort']) ? 'Das neue Kennwort gilt ab sofort.' : "Neues Kennwort: {$password}");

                return 0;
            case 'lauf':
                $result = $this->app()->backgroundRun()->run('cli', \max(1, (int)$this->option('sekunden', '50')));
                $this->app()->node()->runDeferred();
                $this->say($result === null ? 'Es läuft schon ein Hintergrundlauf.' : "Nachrichten: {$result['messages']}, Aufgaben: {$result['jobs']}");

                return 0;
            case 'status':
                return $this->status();
            case 'selbsttest':
                $marks = ['danger' => 'FEHLER ', 'warning' => 'WARNUNG', 'info' => 'HINWEIS', 'success' => 'OK     '];
                $findings = (new SelfTest($this->app()))->run();
                foreach ($findings as $finding) {
                    $this->say($marks[$finding['tone']] . ' ' . $finding['title'] . ($finding['text'] === '' ? '' : ': ' . $finding['text']));
                }

                return \in_array('danger', \array_column($findings, 'tone'), true) ? 1 : 0;
            case 'sicherung':
                return $this->backup();
            case 'einspielen':
                Server::relax();
                $backup = BackupFile::open($this->option('datei'), $this->option('kennwort', '') ?: $this->app()->config->text('backup_password'));
                $this->say("Die Datei ist vollständig. Sie stammt vom {$backup->head['time']} und hat {$backup->count} Zeilen. Jetzt werden die Daten ersetzt.");
                $this->app()->node()->backup()->restore($backup);
                $this->finish();
                $this->say('Die Sicherung ist eingespielt. Ist sie älter, prüfe Kennwörter, Ämter und Zugänge von Anwendungen.' . ($this->app()->accounts()->operators() === [] ? ' Sie enthält keinen Betreiber. Lege einen an: konto --name=… --betreiber' : ''));

                return 0;
            case 'schluesseldatei':
                $states = $this->app()->node()->states();
                $state = (isset($this->options['kuerzel']) ? $states->byHandle($this->option('kuerzel')) : $states->default()) ?? throw new UserError('Diesen Staat gibt es hier nicht.');
                $this->say($states->recoveryFile($state));
                $this->app()->node()->settings->set($state->id, 'recovery_saved', $this->app()->node()->clock->now());

                return 0;
            case 'adresse':
                Moved::change($this->app(), $this->url(), 'kommandozeile');
                $this->say('Die neue Adresse gilt.');

                return 0;
            case 'wartung':
                $mode = $this->arguments[0] ?? '';
                if (!\in_array($mode, ['an', 'aus'], true)) {
                    throw new UserError('Schreib an oder aus dazu.');
                }
                $this->app()->options()->set('maintenance', $mode === 'an');
                $this->say('Der Wartungsmodus ist ' . ($mode === 'an' ? 'eingeschaltet.' : 'ausgeschaltet.'));

                return 0;
            case 'gestaltung':
                return $this->resetDesign();
            case 'server':
                return $this->server();
            case '':
            case 'hilfe':
                echo self::HELP;

                return 0;
        }
        throw new UserError("Den Befehl {$command} gibt es nicht. Eine Übersicht zeigt: php bin/console hilfe");
    }

    private function url(): string
    {
        $url = \rtrim($this->option('adresse'), '/');
        if (\preg_match('#^https?://([^/\s?\#]+)(/[^\s?\#]*)?$#', $url, $m) !== 1) {
            throw new UserError('Die Adresse muss mit https:// beginnen.');
        }
        if (!\str_starts_with($url, 'https://') && !Input::isLocalHost($m[1]) && !isset($this->options['unsicher'])) {
            throw new UserError('Ohne HTTPS können sich andere Staaten nicht verbinden.');
        }

        return $url;
    }

    private function install(): int
    {
        $url = $this->url();
        $this->option('staat');
        $this->option('kuerzel');
        $database = Installer::sqlite();
        if (isset($this->options['mysql'])) {
            if (\preg_match('#^([^/:]+)(?::(\d+))?/(.+)$#', $this->option('mysql'), $m) !== 1) {
                throw new UserError('Schreib --mysql=server:3306/datenbank');
            }
            $database = Installer::mysql($m[1], (int)($m[2] ?: 3306), $m[3], $this->option('benutzer'), $this->option('dbkennwort', ''), $this->option('vorsatz', 'mulink_'));
        }
        $installer = new Installer($this->paths());
        $app = $installer->prepare($url, $database, ['allow_insecure' => isset($this->options['unsicher'])]);
        try {
            $state = $this->createState($app);
            $this->options += ['name' => 'Betreiber'];
            [$account, $password] = $this->createAccount($app, true);
        } catch (\Throwable $e) {
            $installer->discard();
            throw $e;
        }
        $this->app = $installer->complete($app, isset($this->options['kurz']));
        if (isset($this->options['kurz'])) {
            $this->app->config->save(['rewrite' => true]);
        }
        $this->finish();
        $this->say("{$state->name} ist eingerichtet: {$url}/");
        $this->say("Kennung: {$state->id}");
        $this->say("Betreiber: {$account->name}" . ($password === null ? '' : ", Kennwort: {$password}"));
        $this->say('Datenordner: ' . $this->app->paths->data);
        $this->say('Kennwort der Sicherungen: ' . $this->app->config->text('backup_password'));

        return 0;
    }

    private function createState(App $app): State
    {
        $modules = \array_values(\array_filter(\array_map(\trim(...), \explode(',', $this->option('module', '')))));
        $unknown = \array_diff($modules, \array_keys($app->node()->modules()->all()), \array_keys($app->node()->extent()->kits()));
        if ($unknown !== []) {
            throw new UserError('Dieses Modul gibt es nicht: ' . \implode(', ', $unknown) . '. Vorhanden sind: ' . \implode(', ', \array_keys($app->node()->modules()->all())));
        }

        return (new Installer($app->paths))->createState($app, $this->option('staat'), $this->option('kuerzel'), $this->option('beschreibung', ''), $this->option('farbe', Color::FALLBACK), $modules, $this->option('umfang', Extent::WHOLE));
    }

    /** @return array{Account, ?string} Konto und das erzeugte Kennwort */
    private function createAccount(App $app, bool $operator): array
    {
        $generated = isset($this->options['kennwort']) ? null : Configuration::readablePassword();
        $account = $app->accounts()->create($this->option('name'), $this->option('email', ''), $generated ?? $this->option('kennwort'), $operator);

        return [$account, $generated];
    }

    private function finish(): void
    {
        $this->app()->node()->runDeferred();
    }

    private function status(): int
    {
        $app = $this->app();
        $node = $app->node();
        $run = $app->options()->get('run');
        $this->say('Version:      ' . Version::NUMBER . ', PHP ' . \PHP_VERSION);
        $this->say('Adresse:      ' . $app->config->url());
        $this->say('Datenordner:  ' . $app->paths->data);
        $this->say('Datenbank:    ' . $app->connection()->driver());
        $this->say('Letzter Lauf: ' . ((int)$run['at'] === 0 ? 'keiner' : \date('d.m.Y H:i T', (int)$run['at']) . ' (' . $run['source'] . ')' . ($run['error'] === '' ? '' : ', Fehler: ' . $run['error'])));
        $this->say('Wartung:      ' . ($app->options()->get('maintenance') ? 'an' : 'aus'));
        foreach ($node->states()->all() as $state) {
            $peers = \count($node->peers()->connected($state));
            $this->say("Staat:        {$state->name}, {$state->address}, {$state->id}, verbundene Staaten: {$peers}, Module: " . (\implode(', ', \array_keys($node->modules()->active($state))) ?: 'keine'));
        }
        $this->say('Konten:       ' . $app->accounts()->count());

        return 0;
    }

    private function backup(): int
    {
        $app = $this->app();
        if (!isset($this->options['ziel'])) {
            $this->say($app->paths->data('sicherungen/' . $app->backups()->create('hand')));

            return 0;
        }
        Server::relax();
        $app->node()->backup()->save($this->option('ziel'), $this->option('kennwort', '') ?: $app->config->text('backup_password'));
        @\chmod($this->option('ziel'), 0600);
        $this->say($this->option('ziel'));

        return 0;
    }

    /** Notausgang für eine Gestaltung, die sich im Browser nicht mehr ändern lässt. */
    private function resetDesign(): int
    {
        $app = $this->app();
        $state = $app->node()->states()->byHandle($this->option('kuerzel')) ?? throw new UserError('Diesen Staat gibt es hier nicht.');
        $all = isset($this->options['alles']);
        (new DesignStore($app))->reset($state, !$all);
        $folder = (new DesignFiles($app))->folder($state->handle);
        $moved = \is_file($folder . '/' . DesignFiles::STYLE) && \rename($folder . '/' . DesignFiles::STYLE, $folder . '/stil.aus.css');
        $app->node()->audit()->add($state->id, 'kommandozeile', 'site.design-reset', []);
        $this->say(($all ? "{$state->name} hat wieder die übliche Vorlage." : 'Eigenes CSS ist abgeschaltet.') . ($moved ? " Die Datei stil.css im Gestaltungsordner heißt jetzt stil.aus.css." : ''));

        return 0;
    }

    private function server(): int
    {
        $paths = $this->paths();
        $port = (int)$this->option('port', '8000');
        $environment = ['PHP_CLI_SERVER_WORKERS' => (string)\max(1, (int)$this->option('prozesse', '4')), 'MULINK_DATA' => $paths->data] + \getenv();
        $arguments = ['-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M', '-S', "127.0.0.1:{$port}", '-t', $paths->root, $paths->root . '/bin/router.php'];
        $watches = \function_exists('pcntl_fork') && \function_exists('pcntl_exec') && \function_exists('posix_setpgid');
        // Unter einer anderen Adresse als der eingerichteten zeigt die Anwendung nur die Seite für einen Umzug.
        $config = Configuration::load($paths);
        $url = $config->isInstalled() && \parse_url($config->url(), \PHP_URL_PORT) === $port ? $config->url() : "http://localhost:{$port}";
        $this->say("{$url}/ mit dem Datenordner {$paths->data}. Beenden mit Strg+C" . ($watches ? ' oder kill ' . \getmypid() : '') . '.');
        if (!$watches) {
            $process = \proc_open([\PHP_BINARY, ...$arguments], [\STDIN, \STDOUT, \STDERR], $pipes, null, $environment);

            return $process === false ? 1 : \proc_close($process);
        }
        // PHP lässt beim Beenden seine Helferprozesse zurück. In einer eigenen Gruppe enden alle zusammen.
        $server = \pcntl_fork();
        if ($server === 0) {
            \posix_setpgid(0, 0);
            \pcntl_exec(\PHP_BINARY, $arguments, $environment);
            exit(1);
        }
        if ($server < 0) {
            return 1;
        }
        $stopped = false;
        \pcntl_async_signals(true);
        foreach ([\SIGINT, \SIGTERM, \SIGHUP] as $signal) {
            \pcntl_signal($signal, static function () use ($server, &$stopped): void {
                $stopped = true;
                \posix_kill(-$server, \SIGTERM);
            });
        }
        while (\pcntl_waitpid($server, $status, \WNOHANG) === 0) {
            \usleep(100000);
        }

        return $stopped ? 0 : 1;
    }
}
