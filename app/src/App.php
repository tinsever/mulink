<?php

declare(strict_types=1);

namespace MuLink\Standalone;

use MuLink\Config;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Standalone\Accounts\Accounts;
use MuLink\Standalone\Accounts\Password;
use MuLink\Standalone\Http\Addresses;
use MuLink\Standalone\Mail\Mailer;
use MuLink\Standalone\Maintenance\BackgroundRun;
use MuLink\Standalone\Maintenance\Backups;
use MuLink\Standalone\Maintenance\Migration;
use MuLink\Standalone\Maintenance\OldConnection;
use MuLink\Standalone\Maintenance\Updater;
use MuLink\Standalone\Maintenance\WellKnown;
use MuLink\Storage\Connection;
use MuLink\Storage\PdoConnection;
use MuLink\Support\Server;
use MuLink\Version;

/**
 * Die eigenständige Anwendung: verbindet Konfiguration, Bibliothek und eigene Dienste.
 */
final class App
{
    public const SOFTWARE = 'MuLink Standalone';

    public readonly Configuration $config;

    public readonly Log $log;

    private ?Connection $connection = null;

    private ?Node $node = null;

    private ?Accounts $accounts = null;

    private ?Options $options = null;

    private ?Addresses $addresses = null;

    /** @var array<string, object> */
    private array $services = [];

    /** @param bool|null $rewriteSeen Ergebnis von `Input`: schreibt der Server Adressen gerade um? */
    public function __construct(public readonly Paths $paths, ?Configuration $config = null, private readonly ?bool $rewriteSeen = null, private readonly ?\MuLink\Support\Clock $clock = null, private readonly ?\MuLink\Http\Client $http = null)
    {
        $this->config = $config ?? Configuration::load($paths);
        $this->log = new Log($paths->data);
        $this->log->hide($this->config->secrets());
    }

    /** @param array<string, mixed> $settings Abschnitt `database` der Konfiguration */
    public static function connect(array $settings, Paths $paths): Connection
    {
        $prefix = (string)($settings['prefix'] ?? 'mulink_');
        if (($settings['driver'] ?? '') === 'mysql') {
            return PdoConnection::mysql((string)$settings['host'], (string)$settings['name'], (string)$settings['user'], (string)$settings['password'], (int)($settings['port'] ?? 3306), $prefix);
        }
        $file = (string)($settings['file'] ?? '');
        if ($file === '') {
            throw new \RuntimeException('In der Konfiguration fehlt die Datenbank.');
        }

        return PdoConnection::sqlite(\str_starts_with($file, '/') || \preg_match('#^[A-Za-z]:#', $file) === 1 ? $file : $paths->data($file), $prefix);
    }

    public function connection(): Connection
    {
        return $this->connection ??= self::connect($this->config->database(), $this->paths);
    }

    public function usesRewrite(): bool
    {
        // Unter Apache zeigt eine Marke bei jeder Anfrage, ob die Regeln der .htaccess gelten.
        return $this->config->get('rewrite') === true && $this->rewriteSeen !== false;
    }

    public function addresses(): Addresses
    {
        return $this->addresses ??= new Addresses($this->config->url(), $this->usesRewrite());
    }

    private function nodeConfig(): Config
    {
        $post = Server::bytes((string)\ini_get('post_max_size'));

        return new Config(
            $this->config->address(), $this->config->text('secret'), $this->addresses(), self::SOFTWARE, Version::NUMBER,
            [...$this->paths->moduleDirs(), ...\array_values(\array_filter((array)$this->config->get('module_dirs', []), \is_string(...)))], $this->config->allowsInsecure(),
            $post > 0 ? \max(65536, \min(4194304, $post - 65536)) : 4194304, new Password($this)
        );
    }

    public function node(): Node
    {
        if ($this->node === null) {
            $node = new Node($this->connection(), $this->nodeConfig(), $this->http, $this->clock, fn (\Throwable $e) => $this->log->exception($e));
            $this->node = $node;
            $node->boot();
            $node->accounts()->setDirectory($this->accounts());
            $node->notifications()->setOperatorAccounts(fn (string $stateId): array => $this->accounts()->operators());
            $node->notifications()->setGameMasterAccounts(fn (string $stateId): array => $this->accounts()->gameMasters($stateId));
            $node->backup()->setHost($this->exportHost(...), $this->restoreHost(...));
            $node->backup()->setServer($this->paths->data, 'php bin/console einspielen --datei=/pfad/zur/sicherung.mu --kennwort=…', 'Kopiere die Datei auf den Server, am besten außerhalb des Webordners. Öffne eine Kommandozeile im Ordner der Anwendung. Dann gib den Befehl ein.');
            // Erst nach der Transaktion, sonst stünde ein verworfener Stand in der Datei.
            $node->listen('profile.published', fn () => $node->defer(fn () => $this->wellKnown()->refresh()));
            Screens\Registry::register($this);
        }

        return $this->node;
    }

    /** Dieselbe Instanz, aber nur lesend und mit Nachsicht für fehlende Tabellen. */
    public function oldNode(): Node
    {
        $node = new Node(new OldConnection($this->connection()), $this->nodeConfig(), $this->http, $this->clock, fn (\Throwable $e) => $this->log->exception($e));
        $node->boot();
        $accounts = new Accounts($node);
        $options = new Options($node);
        $node->backup()->setHost(fn (): array => $this->hostData($accounts, new Mailer($node, $options)), static function (): void {
        });

        return $node;
    }

    public function options(): Options
    {
        return $this->options ??= new Options($this->node());
    }

    public function accounts(): Accounts
    {
        return $this->accounts ??= new Accounts($this->node());
    }

    public function mailer(): Mailer
    {
        return $this->services['mailer'] ??= new Mailer($this->node(), $this->options());
    }

    public function backups(): Backups
    {
        return $this->services['backups'] ??= new Backups($this);
    }

    public function migration(): Migration
    {
        return $this->services['migration'] ??= new Migration($this);
    }

    public function wellKnown(): WellKnown
    {
        return $this->services['wellKnown'] ??= new WellKnown($this);
    }

    public function updater(): Updater
    {
        return $this->services['updater'] ??= new Updater($this);
    }

    public function backgroundRun(): BackgroundRun
    {
        return $this->services['run'] ??= new BackgroundRun($this);
    }

    /** Adresse einer Seite für Mails, auch ohne laufende Anfrage. */
    public function pageUrl(string $route, string $stateId = ''): string
    {
        $state = $this->node()->states()->find($stateId) ?? $this->node()->states()->default();

        return $state instanceof State ? $this->addresses()->page($route, $state) : $this->config->url() . '/';
    }

    /** Adresse für den Selbsttest. Nur die Anwendung selbst kann sie bilden. */
    public function pingUrl(): string
    {
        $nonce = \bin2hex(\random_bytes(8)) . '.' . \time();

        return $this->config->url() . '/index.php?x=pruefung&t=' . $nonce . '.' . $this->pingMac($nonce);
    }

    private function pingMac(string $nonce): string
    {
        return \substr(\hash_hmac('sha256', 'pruefung:' . $nonce, $this->config->text('secret')), 0, 40);
    }

    public function checkPing(string $token): bool
    {
        $parts = \explode('.', $token);

        return \count($parts) === 3 && \hash_equals($this->pingMac($parts[0] . '.' . $parts[1]), $parts[2]) && \abs(\time() - (int)$parts[1]) < 120;
    }

    // Eigene Daten in Sicherungen

    /** @return array<string, mixed> */
    private function exportHost(): array
    {
        return $this->hostData($this->accounts(), $this->mailer());
    }

    /** @return array<string, mixed> */
    private function hostData(Accounts $accounts, Mailer $mailer): array
    {
        return ['host' => 'standalone', 'accounts' => $accounts->backup(), 'mailPassword' => $mailer->settings()['password']];
    }

    /** @param array<string, mixed> $extra Angaben der Umgebung, aus der die Sicherung stammt */
    private function restoreHost(array $extra): void
    {
        $this->accounts()->restore(\array_values(\array_filter((array)($extra['accounts'] ?? []), \is_array(...))));
        $settings = $this->node()->settings;
        $settings->forget();
        $options = $this->options();
        $mail = (array)$options->get('mail');
        // Das gespeicherte Kennwort ist mit dem Geheimnis der alten Instanz verschlossen.
        $mail['password'] = \is_string($extra['mailPassword'] ?? null) && $extra['mailPassword'] !== '' ? $this->node()->vault->seal($extra['mailPassword']) : '';
        $options->set('mail', $mail);
        foreach (['backup_last' => \time(), 'cron_seen' => 0, 'well_known_at' => 0, 'self_test' => null, 'backup_error' => '', 'maintenance' => false] as $name => $value) {
            $options->set($name, $value);
        }
        $options->set('version', Version::NUMBER);
        $options->set('schema', $this->migration()->fingerprint());
    }
}
