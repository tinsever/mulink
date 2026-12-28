<?php

declare(strict_types=1);

namespace MuLink\Support;

use MuLink\Storage\Connection;

/**
 * Begrenzt die Häufigkeit von Anfragen.
 */
final class Limiter
{
    public function __construct(private readonly Connection $db, private readonly Clock $clock)
    {
    }

    /** Der Ort einer Anfrage. Ein Anschluss mit IPv6 hat Milliarden Adressen, gezählt wird deshalb das ganze Netz (/64). */
    public static function origin(string $clientIp): string
    {
        $bytes = \filter_var($clientIp, \FILTER_VALIDATE_IP) === false ? $clientIp : (string)\inet_pton($clientIp);
        if (\strlen($bytes) === 16) {
            // `::ffff:192.0.2.1` ist eine Adresse mit IPv4 in anderer Schreibweise.
            $bytes = \str_starts_with($bytes, \str_repeat("\0", 10) . "\xff\xff") ? \substr($bytes, 12) : \substr($bytes, 0, 8);
        }

        return \substr(\hash('sha256', $bytes), 0, 24);
    }

    /**
     * Netze, zu denen eine Adresse gehört, vom engsten zum weitesten. Ein Anschluss mit IPv6 bekommt oft ein /48 mit 65.536
     * Netzen, ein Mietserver leiht sich leicht noch mehr. Bei IPv4 ist nur die Adresse selbst aussagekräftig.
     *
     * @return array<int, string> Länge des Netzes → Kennung, die erste entspricht `origin()`
     */
    public static function nets(string $clientIp): array
    {
        $bytes = \filter_var($clientIp, \FILTER_VALIDATE_IP) === false ? '' : (string)\inet_pton($clientIp);
        if (\strlen($bytes) !== 16 || \str_starts_with($bytes, \str_repeat("\0", 10) . "\xff\xff")) {
            return [64 => self::origin($clientIp)];
        }
        $nets = [64 => self::origin($clientIp)];
        foreach ([48, 32] as $length) {
            $nets[$length] = $length . '-' . \substr(\hash('sha256', \substr($bytes, 0, \intdiv($length, 8))), 0, 24);
        }

        return $nets;
    }

    /** So viel mehr dürfen größere Netze, siehe `nets()`. */
    private const WIDER = [64 => 1, 48 => 2, 32 => 6];

    /** Wie `allow()` je Anschluss. Wer viele Netze mit IPv6 besitzt, bekommt nicht für jedes die volle Zahl. */
    public function allowFrom(string $bucket, string $clientIp, int $limit, int $seconds): bool
    {
        foreach (self::nets($clientIp) as $length => $net) {
            if (!$this->allow("{$bucket}:{$net}", $limit * self::WIDER[$length], $seconds)) {
                return false;
            }
        }

        return true;
    }

    /** Stand der Zählung, ohne selbst zu zählen */
    public function used(string $bucket): int
    {
        return (int)$this->db->value('SELECT hits FROM {rate} WHERE bucket = ? AND reset_at > ?', [self::key($bucket), $this->clock->now()]);
    }

    /** Zählt mehrere auf einmal, etwa Byte oder Millisekunden. */
    public function charge(string $bucket, int $amount, int $seconds): void
    {
        $bucket = self::key($bucket);
        $now = $this->clock->now();
        if ($amount < 1 || $this->db->insertIfMissing('rate', ['bucket' => $bucket, 'hits' => $amount, 'reset_at' => $now + $seconds])) {
            return;
        }
        if ($this->db->run('UPDATE {rate} SET hits = ?, reset_at = ? WHERE bucket = ? AND reset_at <= ?', [$amount, $now + $seconds, $bucket, $now]) === 0) {
            $this->db->run('UPDATE {rate} SET hits = hits + ? WHERE bucket = ?', [$amount, $bucket]);
        }
    }

    /** Nimmt eine Menge nur, wenn sie noch ganz unter die Grenze passt. Ein abgelehnter Versuch kostet nichts. */
    public function take(string $bucket, int $amount, int $limit, int $seconds): bool
    {
        if ($amount > $limit) {
            return false;
        }
        $bucket = self::key($bucket);
        $now = $this->clock->now();

        return $this->db->insertIfMissing('rate', ['bucket' => $bucket, 'hits' => $amount, 'reset_at' => $now + $seconds])
            || $this->db->run('UPDATE {rate} SET hits = ?, reset_at = ? WHERE bucket = ? AND reset_at <= ?', [$amount, $now + $seconds, $bucket, $now]) > 0
            || $this->db->run('UPDATE {rate} SET hits = hits + ? WHERE bucket = ? AND hits + ? <= ?', [$amount, $bucket, $amount, $limit]) > 0;
    }

    public function allow(string $bucket, int $limit, int $seconds): bool
    {
        $bucket = self::key($bucket);
        $now = $this->clock->now();
        if ($this->db->insertIfMissing('rate', ['bucket' => $bucket, 'hits' => 1, 'reset_at' => $now + $seconds])) {
            return true;
        }
        if ($this->db->run('UPDATE {rate} SET hits = 1, reset_at = ? WHERE bucket = ? AND reset_at <= ?', [$now + $seconds, $bucket, $now]) > 0) {
            return true;
        }
        $this->db->run('UPDATE {rate} SET hits = hits + 1 WHERE bucket = ?', [$bucket]);

        return (int)$this->db->value('SELECT hits FROM {rate} WHERE bucket = ?', [$bucket]) <= $limit;
    }

    /** Sekunden, bis die Zählung neu beginnt */
    public function wait(string $bucket): int
    {
        return \max(1, (int)$this->db->value('SELECT reset_at FROM {rate} WHERE bucket = ?', [self::key($bucket)]) - $this->clock->now());
    }

    private static function key(string $bucket): string
    {
        return \strlen($bucket) > 100 ? Codec::digest($bucket) : $bucket;
    }

    public function clear(string $bucket): void
    {
        $this->db->delete('rate', ['bucket' => self::key($bucket)]);
    }

    public function cleanup(): void
    {
        $this->db->run('DELETE FROM {rate} WHERE reset_at < ?', [$this->clock->now() - 3600]);
    }
}
