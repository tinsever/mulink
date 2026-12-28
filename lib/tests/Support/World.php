<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Config;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Storage\Connection;
use MuLink\Storage\PdoConnection;
use MuLink\Support\Clock;

/**
 * Baut getrennte Instanzen mit eigenen Datenbanken und lässt die Zeit laufen.
 *
 * Mit MULINK_TEST_MYSQL=mysql://nutzer:kennwort@host:port laufen dieselben Tests gegen MySQL oder MariaDB.
 */
final class World
{
    public readonly Network $network;

    public readonly Clock $clock;

    /** @var list<Node> */
    public array $nodes = [];

    /** @var list<\Throwable> */
    public array $errors = [];

    /** @param list<string> $moduleDirs */
    public function __construct(private readonly array $moduleDirs = [])
    {
        $this->network = new Network();
        $this->clock = new Clock();
    }

    /** @param list<string>|null $moduleDirs andere Module als die der übrigen Instanzen */
    public function node(string $host, ?array $moduleDirs = null): Node
    {
        $node = new Node(
            self::database(),
            new Config($host, \str_repeat('geheim-', 6) . $host, new TestUrls($host), moduleDirs: $moduleDirs ?? $this->moduleDirs),
            $this->network,
            $this->clock,
            function (\Throwable $e): void {
                $this->errors[] = $e;
            }
        );
        $node->migrate();
        $node->boot();
        $node->notifications()->setOperatorAccounts(static fn (): array => ['betreiber']);
        $this->network->hosts[$host] = $node;
        $this->nodes[] = $node;

        return $node;
    }

    /** @var (callable(Connection): Connection)|null Hülle um jede neue Verbindung, etwa zum Zählen der Abfragen */
    public static $wrap = null;

    public static function database(): Connection
    {
        return self::$wrap === null ? self::open() : (self::$wrap)(self::open());
    }

    private static function open(): Connection
    {
        $url = \getenv('MULINK_TEST_MYSQL');
        if (\is_string($url) && $url !== '') {
            return DatabasePool::take($url);
        }

        return PdoConnection::sqlite(':memory:');
    }

    public function state(string $host, string $name, ?Node $node = null): State
    {
        return ($node ?? $this->node($host))->states()->create($name, \strtolower($name));
    }

    /** Hintergrundläufe aller Instanzen. */
    public function run(int $rounds = 3, int $advance = 0): void
    {
        for ($i = 0; $i < $rounds; $i++) {
            $this->clock->advance($advance);
            foreach ($this->nodes as $node) {
                $node->run();
            }
        }
        if ($this->errors !== []) {
            throw $this->errors[0];
        }
    }

    public function connect(Node $a, State $sa, Node $b, State $sb): void
    {
        $a->peers()->request($sa, $sb->address);
        $b->peers()->accept($sb, $sa->id);
        $this->run();
    }

    /** Figur mit eigenem Konto. */
    public static function figure(Node $node, State $state, string $name, ?string $account = null): Entity
    {
        return $node->entities()->create($state, 'person', $name, null, [], true, $account ?? 'konto-' . \strtolower($name));
    }

    /** Behörde mit einem Amt und dessen Inhaber. @param list<string> $scopes */
    public static function office(Node $node, State $state, string $institution, string $title, Entity $holder, array $scopes): Entity
    {
        $entity = $node->entities()->create($state, 'institution', $institution);
        $position = $node->authority()->createPosition($state, $entity, $title, $scopes);
        $node->authority()->appoint($state, $position, $holder, Actor::system());

        return $entity;
    }
}
