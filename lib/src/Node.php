<?php

declare(strict_types=1);

namespace MuLink;

use MuLink\Crypto\Vault;
use MuLink\Http\Client;
use MuLink\Http\Outbound;
use MuLink\Http\SafeClient;
use MuLink\Storage\Connection;
use MuLink\Storage\Migrator;
use MuLink\Storage\Schema;
use MuLink\Support\Clock;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Eine Instanz mit allen Diensten. Die Umgebung (eigenständige Anwendung oder Forum) erzeugt genau ein Objekt.
 */
final class Node
{
    public readonly Settings $settings;

    public readonly Vault $vault;

    public readonly Clock $clock;

    public readonly Outbound $http;

    /** @var array<string, object> */
    private array $services = [];

    /** @var list<callable> */
    private array $deferred = [];

    private bool $running = false;

    /** @var array<string, list<callable>> */
    private array $listeners = [];

    /** @var callable(\Throwable): void */
    private $logger;

    private bool $booted = false;

    /** @param callable(\Throwable): void|null $logger */
    public function __construct(
        public readonly Connection $db,
        public readonly Config $config,
        ?Client $http = null,
        ?Clock $clock = null,
        ?callable $logger = null,
    ) {
        $this->clock = $clock ?? new Clock();
        $this->http = new Outbound($this, $http ?? new SafeClient($config->allowInsecure, 12, "MuLink/{$config->version}"));
        $this->settings = new Settings($db);
        $this->vault = new Vault($config->secret);
        $this->logger = $logger ?? static function (\Throwable $e): void {
            \error_log('MuLink: ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        };
    }

    /** Verdrahtet alle Dienste. Danach nimmt die Instanz Nachrichten an. */
    public function boot(): self
    {
        if (!$this->booted) {
            $this->booted = true;
            $this->peers();
            $this->cases();
            $this->mailbox();
            $this->events();
            $this->credentials();
            $this->automations();
            $this->diplomacy();
            $this->portals();
            $this->incomingFeeds();
            $this->extent()->offer('post', new Mail\MailKit($this), 90);
            $this->jobs()->on('subscribe-defaults', function ($state, array $p): void {
                foreach ($this->peers()->offers($p['peer'], 'events') ? Events\Events::DEFAULT_SUBSCRIPTIONS : [] as $topic) {
                    if ($this->areas()->hasTopic($state, $topic)) {
                        $this->events()->subscribe($state, $p['peer'], $topic);
                    } else {
                        $this->events()->subscribeLater($state, $p['peer'], $topic);
                    }
                }
            });
            $this->jobs()->on('fetch-events', fn ($state, array $p) => $this->events()->fetchPast($state, $p['peer'], $p['topics']));
            $this->jobs()->on('sync-entities', function ($state, array $p): void {
                if (($p['daily'] ?? false) === true) {
                    if ($this->states()->find($p['peer']) === null) {
                        $this->discovery()->refresh($p['peer']);
                    }
                    $this->cases()->reconcile($state, $p['peer']);
                }
                $next = $this->entities()->syncDirectory($p['peer'], $p['after'] ?? null, $p['page'] ?? 0);
                if ($next !== null) {
                    $this->jobs()->add($state->id, 'sync-entities', ['peer' => $p['peer']] + $next);
                }
            });
            $this->jobs()->on('case-list', fn ($state, array $p) => $this->cases()->askForList($state, $p['peer'], $p['after']));
            $this->listen('peer.connected', function (array $e): void {
                $this->jobs()->add($e['state'], 'sync-entities', ['peer' => $e['peer']]);
                if ($this->settings->get($e['state'], 'auto_subscribe', true) === true) {
                    $this->jobs()->add($e['state'], 'subscribe-defaults', ['peer' => $e['peer']]);
                }
            });
            $this->modules()->all();
        }

        return $this;
    }

    /** Legt fehlende Tabellen und Spalten an. */
    public function migrate(): void
    {
        (new Migrator($this->db))->migrate(Schema::core() + $this->modules()->tables());
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        return $this->services[$class] ??= new $class($this);
    }

    public function states(): Federation\States
    {
        return $this->service(Federation\States::class);
    }

    public function discovery(): Federation\Discovery
    {
        return $this->service(Federation\Discovery::class);
    }

    public function messenger(): Federation\Messenger
    {
        return $this->service(Federation\Messenger::class);
    }

    public function peers(): Federation\Peers
    {
        return $this->service(Federation\Peers::class);
    }

    public function directory(): Federation\Directory
    {
        return $this->service(Federation\Directory::class);
    }

    public function entities(): Identity\Entities
    {
        return $this->service(Identity\Entities::class);
    }

    /** Auskunft über Konten. Die Umgebung meldet sich dort mit `setDirectory()` an. */
    public function accounts(): Identity\Accounts
    {
        return $this->service(Identity\Accounts::class);
    }

    public function authority(): Identity\Authority
    {
        return $this->service(Identity\Authority::class);
    }

    public function login(): Identity\Login
    {
        return $this->service(Identity\Login::class);
    }

    public function definitions(): Cases\Definitions
    {
        return $this->service(Cases\Definitions::class);
    }

    public function cases(): Cases\Cases
    {
        return $this->service(Cases\Cases::class);
    }

    public function evidence(): Cases\Evidence
    {
        return $this->service(Cases\Evidence::class);
    }

    public function mailbox(): Mail\Mailbox
    {
        return $this->service(Mail\Mailbox::class);
    }

    public function events(): Events\Events
    {
        return $this->service(Events\Events::class);
    }

    public function bulletin(): Events\Bulletin
    {
        return $this->service(Events\Bulletin::class);
    }

    public function outgoingFeeds(): Feeds\Outgoing
    {
        return $this->service(Feeds\Outgoing::class);
    }

    public function incomingFeeds(): Feeds\Incoming
    {
        return $this->service(Feeds\Incoming::class);
    }

    public function credentials(): Credentials\Credentials
    {
        return $this->service(Credentials\Credentials::class);
    }

    public function modules(): Modules\Modules
    {
        return $this->service(Modules\Modules::class);
    }

    public function areas(): Modules\Areas
    {
        return $this->service(Modules\Areas::class);
    }

    public function extent(): Modules\Extent
    {
        return $this->service(Modules\Extent::class);
    }

    public function members(): Identity\Members
    {
        return $this->service(Identity\Members::class);
    }

    public function apps(): Apps\Apps
    {
        return $this->service(Apps\Apps::class);
    }

    public function api(): Apps\Api
    {
        return $this->service(Apps\Api::class);
    }

    public function portals(): Apps\Portals
    {
        return $this->service(Apps\Portals::class);
    }

    public function mcp(): Mcp\Server
    {
        return $this->service(Mcp\Server::class);
    }

    public function endpoint(): Http\Endpoint
    {
        return $this->service(Http\Endpoint::class);
    }

    public function blobs(): Services\Blobs
    {
        return $this->service(Services\Blobs::class);
    }

    /** Mengengrenzen je Konto */
    public function quotas(): Services\Quotas
    {
        return $this->service(Services\Quotas::class);
    }

    public function jobs(): Services\Jobs
    {
        return $this->service(Services\Jobs::class);
    }

    public function stream(): Services\Stream
    {
        return $this->service(Services\Stream::class);
    }

    public function notifications(): Services\Notifications
    {
        return $this->service(Services\Notifications::class);
    }

    public function preferences(): Services\Preferences
    {
        return $this->service(Services\Preferences::class);
    }

    public function alerts(): Services\Alerts
    {
        return $this->service(Services\Alerts::class);
    }

    public function audit(): Services\Audit
    {
        return $this->service(Services\Audit::class);
    }

    public function registers(): Services\Registers
    {
        return $this->service(Services\Registers::class);
    }

    public function offers(): Services\Offers
    {
        return $this->service(Services\Offers::class);
    }

    public function administration(): Services\Administration
    {
        return $this->service(Services\Administration::class);
    }

    public function diplomacy(): Services\Diplomacy
    {
        return $this->service(Services\Diplomacy::class);
    }

    public function automations(): Services\Automations
    {
        return $this->service(Services\Automations::class);
    }

    public function backup(): Storage\Backup
    {
        return $this->service(Storage\Backup::class);
    }

    /** Auftritt der Staaten: Startseite, eigene Seiten, Menü. */
    public function site(): Site\Site
    {
        return $this->service(Site\Site::class);
    }

    public function ui(): Ui\Ui
    {
        return $this->service(Ui\Ui::class);
    }

    public function pictures(): Services\Pictures
    {
        return $this->service(Services\Pictures::class);
    }

    public function limiter(): Limiter
    {
        return $this->services[Limiter::class] ??= new Limiter($this->db, $this->clock);
    }

    /** Meldet einen Zuhörer für innere Ereignisse an, etwa `peer.connected`. */
    public function listen(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    /** @param array<string, mixed> $data */
    public function fire(string $event, array $data): void
    {
        foreach ($this->listeners[$event] ?? [] as $listener) {
            $listener($data);
        }
    }

    /** Führt etwas nach der laufenden Transaktion aus, auch wenn diese scheitert. */
    public function defer(callable $work): void
    {
        if (!$this->db->inTransaction()) {
            $work();

            return;
        }
        $this->deferred[] = $work;
    }

    /** Erledigt aufgeschobene Arbeit und versendet fällige Nachrichten, solange keine Transaktion offen ist. */
    public function flush(int $messages = 5, int $seconds = 8): void
    {
        if ($this->db->inTransaction()) {
            return;
        }
        $this->runDeferred();
        if ($this->running) {
            return; // Der Hintergrundlauf versendet selbst und achtet dabei auf seine Zeit.
        }
        try {
            $this->http->delivering(fn (): int => $this->messenger()->deliverDue($messages, $seconds, false));
        } catch (\Throwable $e) {
            // Der Hintergrundlauf versucht es erneut, die Eingabe ist schon gespeichert.
            $this->log($e);
        }
        $this->runDeferred();
    }

    public function runDeferred(): void
    {
        while (!$this->db->inTransaction() && ($work = \array_shift($this->deferred)) !== null) {
            try {
                $work();
            } catch (\Throwable $e) {
                $this->log($e);
            }
        }
    }

    /**
     * Hintergrundlauf. Er darf beliebig oft und auch gleichzeitig aufgerufen werden.
     *
     * @return array<string, int>
     */
    public function run(int $seconds = 25): array
    {
        $this->running = true;
        try {
            // Auf der Kommandozeile wartet niemand. Nach einer Seite oder im Webserver soll der Lauf nicht viel länger dauern als geplant.
            return $this->http->background(\PHP_SAPI === 'cli' ? \max(120, 3 * $seconds) : $seconds + 12, fn (): array => $this->work($seconds));
        } finally {
            $this->running = false;
        }
    }

    /** @return array<string, int> */
    private function work(int $seconds): array
    {
        $start = \microtime(true);
        $left = static fn (): int => \max(1, (int)($seconds - (\microtime(true) - $start)));
        $result = ['messages' => 0, 'jobs' => 0];
        $this->runDeferred();
        $this->settings->set('', 'last_run', $this->clock->now());
        $daily = (int)$this->settings->get('', 'last_daily', 0) <= $this->clock->now() - 86400;
        if ($daily) {
            $this->settings->set('', 'last_daily', $this->clock->now());
            $this->guarded(fn () => $this->visitPeers());
        }
        for ($round = 0; $round < 5; $round++) {
            // Auch Aufgaben warten auf andere Server. Die Hälfte der Zeit bleibt für die Post.
            $jobs = $this->jobs()->runDue(50, \max(1, \intdiv($left(), 2)));
            $sent = $this->messenger()->deliverDue(50, $left());
            $this->runDeferred();
            $result['jobs'] += $jobs;
            $result['messages'] += $sent;
            if ($jobs + $sent === 0 || $left() <= 1) {
                break;
            }
        }
        $this->guarded(fn () => $this->cases()->runDeadlines());
        foreach ($this->states()->all() as $state) {
            foreach ($state->status === 'moved' ? [] : $this->modules()->active($state) as $module) {
                $this->guarded(fn () => $module->tick($state));
            }
        }
        $this->guarded(fn () => $this->incomingFeeds()->run((int)\ceil($left() / 2)));
        foreach ($this->states()->all() as $state) {
            $this->guarded(fn () => $this->bulletin()->run($state));
            $this->guarded(fn () => $this->alerts()->run($state));
        }
        $this->guarded(fn () => $this->apps()->deliverWebhooks($left()));
        if ($this->directory()->isEnabled()) {
            $this->guarded(fn () => $this->directory()->refresh(20, \min(5, $left())));
        }
        $this->guarded(fn () => $this->pictures()->fetchDue(30, \min(8, (int)\ceil($left() / 2))));
        if ($daily) {
            $this->guarded(fn () => $this->daily());
        }
        $this->messenger()->deliverDue(50, $left());
        $this->runDeferred();

        return $result;
    }

    /** Gleicht jeden Partner einmal am Tag ab. Als Aufgabe, denn ein langsamer Partner darf keinen Lauf aufhalten. */
    private function visitPeers(): void
    {
        foreach ($this->states()->all() as $state) {
            foreach ($this->peers()->connected($state) as $peer) {
                $this->jobs()->add($state->id, 'sync-entities', ['peer' => $peer['peer_id'], 'daily' => true], 0, "sync-entities:{$state->id}:{$peer['peer_id']}");
            }
        }
    }

    private function daily(): void
    {
        $now = $this->clock->now();
        $this->limiter()->cleanup();
        $this->stream()->cleanup();
        $this->notifications()->cleanup();
        $this->messenger()->cleanup();
        $this->peers()->cleanup();
        $this->discovery()->cleanup();
        $this->pictures()->cleanup();
        $this->db->run('DELETE FROM {login_code} WHERE expires_at < ?', [$now - 86400]);
        (new Migrator($this->db))->refreshStatistics();
    }

    private function guarded(callable $work): void
    {
        try {
            $work();
        } catch (ProtocolError | UserError) {
            // Vorübergehende Störung bei einem Partner. Die Verwaltung zeigt sie an.
        } catch (\Throwable $e) {
            $this->log($e);
        }
    }

    public function log(\Throwable $e): void
    {
        ($this->logger)($e);
    }

    /** Verwirft Zwischenspeicher, etwa nach dem Einspielen einer Sicherung. */
    public function forget(): void
    {
        $this->settings->forget();
        $this->states()->forget();
        $this->discovery()->forget();
        $this->entities()->forget();
        $this->modules()->forget();
        $this->ui()->forget();
    }
}
