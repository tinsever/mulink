<?php

declare(strict_types=1);

namespace MuLink\Crypto;

use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Version;

/**
 * Schlüsselakte eines Staates: eine Kette signierter Einträge. Der erste Stammschlüssel ergibt die Kennung des
 * Staates. Jeder weitere Eintrag ist mit dem Stammschlüssel des vorigen Eintrags unterschrieben.
 */
final class KeyLog
{
    /** Ein Schlüssel wechselt seinen Zustand nur in dieser Richtung. */
    private const STATUS = ['active' => 0, 'retired' => 1, 'revoked' => 2];

    /**
     * @param list<string> $entries
     * @param array<string, array{public: string, status: string, since: int, until: ?int, revoked: ?int}> $keys
     */
    private function __construct(
        public readonly string $state,
        public readonly array $entries,
        public readonly string $root,
        public readonly array $keys,
    ) {
    }

    public static function stateId(string $rootPublic): string
    {
        return 'mn_' . Codec::b32(\substr(\hash('sha256', $rootPublic, true), 0, 20));
    }

    public static function isStateId(mixed $value): bool
    {
        return \is_string($value) && \preg_match('/^mn_[a-z2-7]{32}$/D', $value) === 1;
    }

    /**
     * Baut einen neuen Eintrag.
     *
     * @param list<array<string, mixed>> $keys
     */
    public static function entry(
        string $state,
        int $seq,
        string $time,
        ?string $previous,
        string $rootPublic,
        array $keys,
        string $signingRootSecret,
    ): string {
        return Jws::sign(Jws::KEYS, $state . '#root', [
            'mulink' => '1.0',
            'state' => $state,
            'seq' => $seq,
            'time' => $time,
            'prev' => $previous === null ? null : Codec::digest($previous),
            'root' => Codec::b64($rootPublic),
            'keys' => $keys,
        ], $signingRootSecret);
    }

    /** Prüft die ganze Kette ab dem ersten Stammschlüssel. */
    public static function verify(string $state, mixed $entries): self
    {
        if (!self::isStateId($state) || !\is_array($entries) || $entries === [] || !\array_is_list($entries) || \count($entries) > 500) {
            throw new ProtocolError('invalid_signature', 'Die Schlüsselakte fehlt oder ist ungültig.');
        }
        $root = null;
        $previous = null;
        $keys = [];
        foreach ($entries as $seq => $compact) {
            $jws = Jws::parse($compact, Jws::KEYS);
            $p = $jws->payload;
            $newRoot = self::publicKey($p['root'] ?? null);
            if ($seq === 0) {
                if (self::stateId($newRoot) !== $state) {
                    throw new ProtocolError('invalid_signature', 'Der Stammschlüssel passt nicht zur Kennung des Staates.');
                }
                $root = $newRoot;
            }
            if (
                !Version::supports($p['mulink'] ?? null)
                || $jws->header['kid'] !== $state . '#root'
                || ($p['state'] ?? null) !== $state
                || ($p['seq'] ?? null) !== $seq
                || ($p['prev'] ?? null) !== $previous
                || !$jws->isSignedBy($root)
                || !\is_array($p['keys'] ?? null)
            ) {
                throw new ProtocolError('invalid_signature', 'Die Schlüsselakte ist nicht lückenlos unterschrieben.');
            }
            $entryTime = Clock::parse($p['time'] ?? null);
            $before = $keys;
            $keys = [];
            foreach ($p['keys'] as $key) {
                if (
                    !\is_array($key)
                    || !\is_string($key['kid'] ?? null)
                    || \preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $key['kid']) !== 1
                    || $key['kid'] === 'root'
                    || isset($keys[$key['kid']])
                    || !isset(self::STATUS[$key['status'] ?? ''])
                    || isset($key['until']) !== ($key['status'] !== 'active')
                ) {
                    throw new ProtocolError('invalid_signature', 'Die Schlüsselakte enthält einen ungültigen Schlüssel.');
                }
                $keys[$key['kid']] = [
                    'public' => self::publicKey($key['public'] ?? null),
                    'status' => $key['status'],
                    'since' => Clock::parse($key['since'] ?? null),
                    'until' => isset($key['until']) ? Clock::parse($key['until']) : null,
                    // Ein ausgemusterter Schlüssel kann erst Monate später widerrufen werden. `until` nennt dann die Ausmusterung.
                    'revoked' => $key['status'] === 'revoked' ? $before[$key['kid']]['revoked'] ?? $entryTime : null,
                ];
            }
            // Alte Unterschriften müssen prüfbar bleiben. Deshalb verschwindet kein Schlüssel und keiner ändert sich.
            foreach ($before as $kid => $old) {
                $new = $keys[$kid] ?? null;
                if (
                    $new === null || $new['public'] !== $old['public'] || $new['since'] !== $old['since']
                    || self::STATUS[$new['status']] < self::STATUS[$old['status']]
                    || ($old['until'] !== null && $new['until'] !== $old['until'])
                ) {
                    throw new ProtocolError('invalid_signature', "Die Schlüsselakte ändert den früheren Schlüssel {$kid}.");
                }
            }
            $root = $newRoot;
            $previous = Codec::digest($compact);
        }

        return new self($state, $entries, $root, $keys);
    }

    private static function publicKey(mixed $value): string
    {
        $public = Codec::unb64(\is_string($value) ? $value : '');
        if (\strlen($public) !== \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new ProtocolError('invalid_signature', 'Die Schlüsselakte enthält einen ungültigen Schlüssel.');
        }

        return $public;
    }

    /** Neue Akten müssen die bekannte Akte fortsetzen. Sonst hat sich jemand die Kennung angeeignet. */
    public function continues(self $known): bool
    {
        return \array_slice($this->entries, 0, \count($known->entries)) === $known->entries;
    }

    /**
     * Prüft eine Unterschrift. `$at` ist der behauptete Zeitpunkt der Unterschrift, der Schlüssel muss damals gültig
     * gewesen sein. Frisch eingehende Daten mit widerrufenem Schlüssel werden immer abgelehnt, weil der Zeitpunkt
     * gefälscht sein kann.
     */
    public function check(Jws $jws, int $at, bool $fresh = false): void
    {
        $key = $this->keys[$jws->keyName()] ?? null;
        if ($jws->signer() !== $this->state || $key === null) {
            throw new ProtocolError('unknown_key', 'Der verwendete Schlüssel steht nicht in der Schlüsselakte.');
        }
        if (!$jws->isSignedBy($key['public'])) {
            throw new ProtocolError('invalid_signature', 'Die Unterschrift stimmt nicht.');
        }
        if ($fresh && $key['status'] === 'revoked') {
            throw new ProtocolError('unknown_key', 'Der verwendete Schlüssel wurde widerrufen.');
        }
        if (!$this->covers($jws->keyName(), $at, $at)) {
            throw new ProtocolError('unknown_key', 'Der verwendete Schlüssel war zu diesem Zeitpunkt nicht gültig.');
        }
    }

    /** War der Schlüssel in dieser ganzen Zeit gültig? */
    public function covers(string $keyName, int $from, int $to): bool
    {
        $key = $this->keys[$keyName] ?? null;

        return $key !== null && $from >= $key['since'] - 600 && ($key['until'] === null || $to <= $key['until'] + 600);
    }

    /**
     * Ein Schritt mit einem widerrufenen Schlüssel gilt nur, wenn er vor dem Widerruf aufgenommen wurde. `$at` ist der
     * Zeitpunkt des Eintrags. Den hat der Protokollführer unterschrieben, nicht der Besitzer des Schlüssels.
     */
    public function checkRecorded(Jws $step, int $at): void
    {
        $key = $this->keys[$step->keyName()] ?? null;
        if (($key['revoked'] ?? null) !== null && $at > $key['revoked'] + 600) {
            throw new ProtocolError('invalid_signature', 'Der Schlüssel des Verfassers war schon widerrufen, als der Schritt aufgenommen wurde.');
        }
    }

    public function isRevoked(string $keyName): bool
    {
        return ($this->keys[$keyName]['status'] ?? null) === 'revoked';
    }

    /** Kurzer Vergleichswert, den zwei Betreiber sich vorlesen können. */
    public static function fingerprint(string $state): string
    {
        $digits = '';
        foreach (\str_split(\substr(\hash('sha256', 'mulink-fingerprint:' . $state, true), 0, 12), 2) as $pair) {
            $digits .= \str_pad((string)(\unpack('n', $pair)[1] % 10000), 4, '0', \STR_PAD_LEFT) . ' ';
        }

        return \rtrim($digits);
    }
}
