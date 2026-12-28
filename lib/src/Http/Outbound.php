<?php

declare(strict_types=1);

namespace MuLink\Http;

use MuLink\Node;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;

/**
 * Alle Abrufe bei anderen Servern laufen hier durch. Wer eine Seite öffnet, belegt einen PHP-Prozess, solange ein anderer
 * Server auf sich warten lässt. Deshalb haben alle Abrufe eines Seitenaufrufs zusammen eine Frist, und wie oft und wie
 * viele gleichzeitig laufen, ist je Konto, je Herkunft und für den ganzen Server begrenzt.
 */
final class Outbound implements Client
{
    /** Besucher ohne Konto und Server, mit denen keine Verbindung besteht */
    public const GUEST = 'guest';

    /** Angemeldete Konten und ihre Anwendungen */
    public const ACCOUNT = 'account';

    /** Betreiber, Anwendungen staatlicher Stellen, verbundene Partner und die Zustellung an sie */
    public const TRUSTED = 'trusted';

    /** Sekunden je Seitenaufruf, Abrufe je Seitenaufruf, dann Abrufe und Sekunden Wartezeit je zehn Minuten */
    private const LIMITS = [
        self::GUEST => [8, 8, 40, 60],
        self::ACCOUNT => [15, 10, 60, 120],
        self::TRUSTED => [15, 200, null, null],
    ];

    /** So viele Abrufe laufen auf dem ganzen Server gleichzeitig, wenn der Betreiber nichts anderes einstellt. */
    public const PARALLEL = 6;

    /** So viele gleichzeitig je Konto und je Herkunft */
    private const SAME = 2;

    /** So viel Zeit braucht ein Abruf, damit sein Scheitern etwas über die Gegenstelle sagt, in Sekunden. */
    private const FAIR = 5;

    /** So lange gilt ein Server nach einem Fehlschlag als nicht erreichbar, in Sekunden. */
    private const FORGET = 60;

    /** null: keine Seite, sondern der Hintergrundlauf oder die Kommandozeile */
    private ?string $pool = null;

    private string $owner = '';

    private string $origin = '';

    private float $seconds;

    private float $spent = 0.0;

    /** Abrufe in diesem Seitenaufruf */
    private int $requests = 0;

    private int $most = \PHP_INT_MAX;

    public function __construct(private readonly Node $node, private readonly Client $client)
    {
        // Ohne Angabe gilt im Web die Frist einer Seite. Auf der Kommandozeile wartet kein Besucher.
        $this->seconds = \PHP_SAPI === 'cli' ? \INF : self::LIMITS[self::TRUSTED][0];
    }

    /** Eine Seite beginnt. @param string $owner Konto, Anwendung oder leer */
    public function page(string $pool, string $owner, string $clientIp): void
    {
        $this->pool = $pool;
        $this->owner = $owner;
        $this->origin = $clientIp === '' ? '' : Limiter::origin($clientIp);
        $this->seconds = self::LIMITS[$pool][0];
        $this->spent = 0.0;
        $this->requests = 0;
        $this->most = self::LIMITS[$pool][1];
    }

    /** Die Seite ist fertig. Was danach noch läuft, zählt für niemanden, die Frist gilt im Web aber weiter. */
    public function leave(): void
    {
        $this->pool = null;
        $this->most = \PHP_INT_MAX;
        if (\PHP_SAPI === 'cli') {
            $this->seconds = \INF;
        }
    }

    /** Während der Arbeit zeigt sich, wer da ist. Verbrauchte Zeit zählt weiter. */
    public function identify(string $pool, string $owner): void
    {
        if ($this->pool !== null) {
            $this->pool = $pool;
            $this->owner = $owner;
            $this->seconds = self::LIMITS[$pool][0];
            $this->most = self::LIMITS[$pool][1];
        }
    }

    /**
     * Zustellung an Partner. Sie zählt nicht zu den Abrufen dessen, der die Seite geöffnet hat, nutzt aber dieselbe Frist.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function delivering(callable $work): mixed
    {
        $before = [$this->pool, $this->owner, $this->origin, $this->seconds, $this->requests, $this->most];
        if ($this->pool !== null) {
            [$this->pool, $this->owner, $this->origin, $this->seconds, $this->requests, $this->most] = [self::TRUSTED, '', '', self::LIMITS[self::TRUSTED][0], 0, self::LIMITS[self::TRUSTED][1]];
        }
        try {
            return $work();
        } finally {
            [$this->pool, $this->owner, $this->origin, $this->seconds, $this->requests, $this->most] = $before;
        }
    }

    /**
     * Der Hintergrundlauf hat seine eigene Frist.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function background(float $seconds, callable $work): mixed
    {
        $before = [$this->pool, $this->seconds, $this->spent, $this->most];
        [$this->pool, $this->seconds, $this->spent, $this->most] = [null, $seconds, 0.0, \PHP_INT_MAX];
        try {
            return $work();
        } finally {
            [$this->pool, $this->seconds, $this->spent, $this->most] = $before;
        }
    }

    /**
     * Höchstens so viele Abrufe für eine Aufgabe, Umleitungen mitgezählt.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atMost(int $requests, callable $work): mixed
    {
        $before = $this->most;
        $this->most = \min($before, $this->requests + $requests);
        try {
            return $work();
        } finally {
            $this->most = $before;
        }
    }

    /** Sind für diese Aufgabe noch Abrufe übrig? */
    public function mayAsk(): bool
    {
        return $this->requests < $this->most;
    }

    /** Bleibt genug Zeit für einen Abruf, dessen Scheitern an der Gegenstelle läge? */
    public function hasTime(float $seconds = self::FAIR): bool
    {
        return $this->seconds - $this->spent >= $seconds;
    }

    /** Lohnt sich jetzt eine Zustellung, oder sind gerade alle Plätze belegt? */
    public function isFree(): bool
    {
        return $this->hasTime() && ($this->pool === null || $this->running() < $this->parallel());
    }

    /** Abrufe, die eine Seite schon ausgelöst hat. Im Hintergrund zählt niemand mit. */
    public function requests(): int
    {
        return $this->pool === null ? 0 : $this->requests;
    }

    public function parallel(): int
    {
        return \max(3, (int)$this->node->settings->get('', 'parallel_fetches', self::PARALLEL));
    }

    /** @param float|null $limit engere Zeitgrenze für diesen einen Abruf in Sekunden */
    public function send(string $method, string $url, string $body = '', array $headers = [], int $maxBytes = 1048576, ?float $limit = null): Response
    {
        $left = \min($this->seconds - $this->spent, $limit ?? \INF);
        if ($left < 0.05) {
            throw new ProtocolError('unavailable', 'Andere Server antworten gerade zu langsam. Bitte versuche es später noch einmal.');
        }
        if ($this->requests >= $this->most) {
            throw new ProtocolError('rate_limited', 'Auf einmal fragt dieser Server nur wenige Adressen ab. Bitte versuche es gleich noch einmal.');
        }
        $server = $this->pool === null || $this->pool === self::TRUSTED ? null : self::server($url);
        if ($server !== null) {
            $this->checkQuota();
            if ($this->node->limiter()->used($server) > 0) {
                throw new ProtocolError('unavailable', \parse_url($url, \PHP_URL_HOST) . ' hat gerade nicht geantwortet. Bitte versuche es in einer Minute noch einmal.');
            }
        }
        $slot = $this->pool === null || $this->node->db->inTransaction() ? null : $this->enter($left);
        if ($this->client instanceof SafeClient) {
            $this->client->allow($left, $this->most - $this->requests);
        }
        $start = \hrtime(true);
        try {
            return $this->client->send($method, $url, $body, $headers, $maxBytes);
        } catch (ProtocolError $e) {
            $took = (\hrtime(true) - $start) / 1e9;
            // Ein Abruf mit knapper Restzeit sagt nichts über die Gegenstelle. Sonst ließe sich ein fremder Server schlechtreden.
            if ($server !== null && $e->errorCode === 'unavailable' && ($left >= self::FAIR || $took < $left / 2)) {
                $this->node->limiter()->allow($server, 1, self::FORGET);
            }
            throw $e;
        } finally {
            $took = (\hrtime(true) - $start) / 1e9;
            $sent = $this->client instanceof SafeClient ? \max(1, $this->client->sent) : 1;
            $this->spent += $took;
            $this->requests += $sent;
            if ($slot !== null) {
                $this->node->db->delete('fetch', ['id' => $slot]);
            }
            if ($server !== null) {
                foreach ($this->buckets() as $bucket => $factor) {
                    $this->node->limiter()->charge("fetches:{$bucket}", $sent, 600);
                    $this->node->limiter()->charge("waiting:{$bucket}", (int)\ceil($took * 1000), 600);
                }
            }
        }
    }

    private static function server(string $url): string
    {
        $parts = \parse_url($url);

        return 'silent:' . \strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . ':' . ($parts['port'] ?? ''));
    }

    /** Wessen Abrufe hier zählen und wie viel Spielraum er hat. Hinter einem Anschluss sitzen oft mehrere Personen. @return array<string, int> */
    private function buckets(): array
    {
        return ($this->owner === '' ? [] : ["{$this->pool}:{$this->owner}" => 1]) + ($this->origin === '' ? [] : ["{$this->pool}-ip:{$this->origin}" => $this->owner === '' ? 1 : 3]);
    }

    private function checkQuota(): void
    {
        [, , $requests, $seconds] = self::LIMITS[$this->pool];
        foreach ($this->buckets() as $bucket => $factor) {
            foreach (["fetches:{$bucket}" => $requests * $factor, "waiting:{$bucket}" => $seconds * 1000 * $factor] as $name => $limit) {
                if ($this->node->limiter()->used($name) >= $limit) {
                    $wait = $this->node->limiter()->wait($name);
                    throw new ProtocolError('rate_limited', 'Von hier wurden in kurzer Zeit zu viele Adressen bei anderen Servern abgefragt. Weiter geht es in ' . (int)\ceil($wait / 60) . ' Minuten.', ['retryAfter' => $wait]);
                }
            }
        }
    }

    private function running(): int
    {
        return (int)$this->node->db->value('SELECT COUNT(*) FROM {fetch} WHERE until > ?', [$this->node->clock->now()]);
    }

    /** Belegt einen Platz. Erst eintragen, dann zählen: So kommen auch gleichzeitige Anfragen nicht über die Grenze. */
    private function enter(float $seconds): int
    {
        $now = $this->node->clock->now();
        $this->node->db->run('DELETE FROM {fetch} WHERE until <= ?', [$now]);
        // Stirbt der Prozess, wird sein Platz nach dieser Zeit wieder frei.
        $id = $this->node->db->insert('fetch', ['pool' => (string)$this->pool, 'owner' => $this->owner, 'origin' => $this->origin, 'until' => $now + (int)\ceil(\min($seconds, 30)) + 5]);
        $all = $guests = $others = $same = $sameOrigin = 0;
        foreach ($this->node->db->all('SELECT pool, owner, origin FROM {fetch} WHERE id < ? AND until > ?', [$id, $now]) as $row) {
            $all++;
            $guests += (int)($row['pool'] === self::GUEST);
            $others += (int)($row['pool'] !== self::TRUSTED);
            if ($row['pool'] === $this->pool) {
                $same += (int)($this->owner !== '' && $row['owner'] === $this->owner);
                $sameOrigin += (int)($this->origin !== '' && $row['origin'] === $this->origin);
            }
        }
        $limit = $this->parallel();
        // Fremde belegen höchstens ein Drittel, Fremde und Konten zusammen höchstens zwei Drittel. Der Rest gehört Partnern und Betreibern.
        $full = $all >= $limit
            || ($this->pool === self::GUEST && $guests >= \intdiv($limit, 3))
            || ($this->pool !== self::TRUSTED && ($others >= \intdiv($limit * 2, 3) || \max($same, $sameOrigin) >= self::SAME));
        if ($full) {
            $this->node->db->delete('fetch', ['id' => $id]);
            throw new ProtocolError('rate_limited', 'Dieser Server wartet gerade schon auf mehrere andere Server. Bitte versuche es gleich noch einmal.', ['retryAfter' => 10]);
        }

        return $id;
    }
}
