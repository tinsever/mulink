<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Config;
use MuLink\Federation\State;
use MuLink\Modules\Modules;
use MuLink\Node;
use MuLink\Settings;
use MuLink\Storage\BackupFile;
use wcf\data\package\PackageCache;
use wcf\event\mulink\ModuleCollecting;
use wcf\system\background\BackgroundQueueHandler;
use wcf\system\background\job\MulinkBackgroundJob;
use wcf\system\event\EventHandler;
use wcf\system\SingletonFactory;
use wcf\system\WCF;

use function wcf\functions\exception\logThrowable;

/**
 * Zugang zum Knoten. Normale Seiten des Forums laden ihn nicht.
 */
final class MulinkHandler extends SingletonFactory
{
    public const PACKAGE = 'com.tinsever.wcf.mulink';

    public const SOFTWARE = 'MuLink für WoltLab Suite';

    /** Alles in Ordnung */
    public const READY = 'ready';

    /** Es gibt noch keinen Staat. */
    public const EMPTY = 'empty';

    /** Das Forum ist unter einer anderen Adresse erreichbar als bei der letzten Bestätigung. */
    public const MOVED = 'moved';

    /** Die Datei mit dem Geheimnis fehlt oder gehört zu einer anderen Installation. */
    public const SECRET = 'secret';

    /** Dem Server fehlt eine Funktion. */
    public const UNSUPPORTED = 'unsupported';

    private const ADDRESS = 'woltlab_address';

    private const FINGERPRINT = 'woltlab_fingerprint';

    private ?Node $node = null;

    private ?MulinkConnection $connection = null;

    private ?Settings $settings = null;

    public static function loadLibrary(): void
    {
        require_once WCF_DIR . 'lib/mulink/autoload.php';
    }

    public static function coreModuleDirectory(): string
    {
        return WCF_DIR . 'lib/mulink/modules';
    }

    public function connection(): MulinkConnection
    {
        self::loadLibrary();

        return $this->connection ??= new MulinkConnection();
    }

    /** Einstellungen der Instanz. Sie sind auch lesbar, wenn das Geheimnis fehlt. */
    public function settings(): Settings
    {
        return $this->settings ??= new Settings($this->connection());
    }

    public function hasStates(): bool
    {
        return $this->connection()->value('SELECT 1 FROM {state}') !== null;
    }

    public function status(): string
    {
        if ($this->missingFeatures() !== []) {
            return self::UNSUPPORTED;
        }
        if (!$this->hasStates()) {
            return self::EMPTY;
        }
        if (!MulinkSecret::isValid($this->settings())) {
            return self::SECRET;
        }

        return $this->confirmedAddress() === MulinkAddress::protocol() ? self::READY : self::MOVED;
    }

    /** @return list<string> Funktionen, die dem Server fehlen */
    public function missingFeatures(): array
    {
        return \array_values(\array_filter(['sodium_crypto_sign_detached', 'sodium_crypto_secretbox', 'gzencode', 'mb_strtolower'], static fn (string $f): bool => !\function_exists($f)));
    }

    /** Adresse, unter der die Staaten bei Partnern bekannt sind. */
    public function confirmedAddress(): string
    {
        $address = $this->settings()->get('', self::ADDRESS);

        return \is_string($address) && $address !== '' ? $address : MulinkAddress::protocol();
    }

    public function isReady(): bool
    {
        return $this->status() === self::READY;
    }

    /**
     * Der Knoten mit allen Diensten.
     *
     * Eine Kopie des Forums unter anderer Adresse darf nicht im Namen des Originals handeln. Solange Betreiber einen
     * Umzug nicht bestätigen, gibt es deshalb keinen Knoten.
     */
    public function node(): Node
    {
        if ($this->node === null) {
            $status = $this->status();
            if (!\in_array($status, [self::READY, self::EMPTY], true)) {
                throw new MulinkException(WCF::getLanguage()->get('wcf.mulink.status.' . $status));
            }
            if ($status === self::EMPTY) {
                MulinkSecret::create($this->settings());
                $this->settings()->set('', self::ADDRESS, MulinkAddress::protocol());
            }
            $this->node = $this->build();
        }

        return $this->node;
    }

    /** @return list<string> Ordner mit Modulen, auch aus anderen Paketen */
    private function moduleDirectories(): array
    {
        $event = new ModuleCollecting();
        $event->register(self::coreModuleDirectory());
        EventHandler::getInstance()->fire($event);

        return $event->getDirectories();
    }

    /**
     * Alle installierten Module, unabhängig von einem Staat.
     *
     * @param string|null $directory weiterer Ordner, dessen Paket gerade erst installiert wird
     */
    public function describeModules(?string $directory = null): Modules
    {
        self::loadLibrary();
        $directories = $this->moduleDirectories();
        if ($directory !== null && !\in_array(\rtrim($directory, '/'), $directories, true)) {
            $directories[] = \rtrim($directory, '/');
        }
        // Das Geheimnis ist hier belanglos: Dieser Knoten liest nur Beschreibungen.
        $config = new Config('localhost', \str_repeat('-', 32), new MulinkUrls(), moduleDirs: $directories);

        return (new Node($this->connection(), $config, logger: logThrowable(...)))->modules();
    }

    private function build(): Node
    {
        self::loadLibrary();

        $node = new Node(
            $this->connection(),
            new Config(
                $this->confirmedAddress(),
                (string)MulinkSecret::read(),
                new MulinkUrls(),
                self::SOFTWARE,
                PackageCache::getInstance()->getPackageByIdentifier(self::PACKAGE)?->packageVersion ?? \MuLink\Version::NUMBER,
                $this->moduleDirectories(),
                // Nur für Prüfstände: `config.inc.php` um define('MULINK_ALLOW_INSECURE', true) ergänzen.
                \defined('MULINK_ALLOW_INSECURE') && \constant('MULINK_ALLOW_INSECURE') === true,
                password: new MulinkPassword(),
            ),
            logger: logThrowable(...),
        );
        $node->accounts()->setDirectory(new MulinkAccountDirectory());
        $node->notifications()->setTransport(static fn (array $row) => MulinkNotifier::getInstance()->deliver($row));
        $node->notifications()->setOperatorAccounts(static fn (string $stateId): array => MulinkNotifier::getInstance()->operators());
        $node->notifications()->setGameMasterAccounts(static fn (string $stateId): array => MulinkNotifier::getInstance()->gameMasters());
        $node->backup()->setHost(MulinkAccounts::export(...), function (array $extra) use ($node): void {
            // Die Sicherung bringt die Einstellungen ihrer alten Umgebung mit.
            MulinkSecret::remember($node->settings);
            $node->settings->set('', self::ADDRESS, $node->config->address);
            MulinkAccounts::restore($node, $extra);
        });
        $node->backup()->setServer(\TMP_DIR, 'mulink einspielen /pfad/zur/sicherung.mu', 'Kopiere die Datei auf den Server, am besten außerhalb des Webordners. Öffne eine Kommandozeile im Hauptordner des Forums. Starte php cli.php und melde dich als Betreiber an. Gib dann den Befehl ein.');
        $node->boot();
        $node->listen('profile.published', static function () use ($node): void {
            $node->defer(static fn () => MulinkWellKnown::write($node));
        });

        return $node;
    }

    /** Verwirft den Knoten, etwa nach einem Umzug oder neuem Geheimnis. */
    public function reset(): void
    {
        $this->node = null;
        $this->settings = null;
    }

    /**
     * Arbeit im Hintergrund. Gleichzeitige Läufe schaden nicht.
     *
     * @return array<string, int>|null null, wenn µLink nicht bereit ist
     */
    public function run(int $seconds): ?array
    {
        if (!$this->isReady()) {
            return null;
        }
        $node = $this->node();
        $this->synchronize();

        return $node->run($seconds);
    }

    /** Stößt den Versand nach einer Aktion an, ohne auf den nächsten Hintergrundlauf zu warten. */
    public function poke(): void
    {
        BackgroundQueueHandler::getInstance()->enqueueIn(new MulinkBackgroundJob());
        BackgroundQueueHandler::getInstance()->forceCheck();
    }

    /**
     * Veröffentlicht die Profile neu, wenn sich Module, Version oder Adressen geändert haben. Das passiert auch durch
     * Installation oder Entfernen von Paketen, also ohne dass µLink davon erfährt.
     */
    public function synchronize(): void
    {
        $node = $this->node();
        $default = $node->states()->default();
        $fingerprint = \sha1(\implode('|', [
            $node->config->address, $node->config->version, $default === null ? '' : $node->config->urls->page('neu', $default),
            ...\array_map(static fn ($m): string => $m->id() . ':' . $m->manifest['version'], \array_values($node->modules()->all())),
        ]));
        if ($node->settings->get('', self::FINGERPRINT) !== $fingerprint) {
            $node->settings->set('', self::FINGERPRINT, $fingerprint);
            foreach ($node->states()->all() as $state) {
                $node->states()->publish($state->id);
                $node->peers()->announceProfile($node->states()->get($state->id));
            }
        }
        MulinkWellKnown::write($node);
    }

    /**
     * Gibt ein verlorenes Geheimnis auf. Die gespeicherten Schlüssel sind danach unlesbar, deshalb nur direkt vor dem
     * Einspielen einer Sicherung.
     */
    public function abandonSecret(): void
    {
        MulinkSecret::remember($this->settings(), MulinkSecret::replace());
        $this->settings()->set('', self::ADDRESS, MulinkAddress::protocol());
        $this->reset();
    }

    /** Ersetzt alle Daten durch eine geprüfte Sicherung, auch wenn das Geheimnis der heutigen Daten verloren ist. */
    public function restore(BackupFile $backup): void
    {
        if ($this->status() === self::SECRET) {
            $this->abandonSecret();
        }
        $this->node()->backup()->restore($backup);
        $this->node()->audit()->add('', (string)WCF::getUser()->userID, 'backup.restore', ['from' => $backup->head['time']]);
        $this->reset();
        $this->synchronize();
    }

    /** Übernimmt die neue Adresse des Forums und meldet den Umzug allen Partnern. */
    public function confirmMove(): void
    {
        $this->settings()->set('', self::ADDRESS, MulinkAddress::protocol());
        $this->reset();
        $this->synchronize();
        $this->poke();
    }

    /** Staat zu einer Seitenadresse. */
    public function stateByHandle(?string $handle): ?State
    {
        return $handle === null ? $this->node()->states()->default() : $this->node()->states()->byHandle($handle);
    }
}
