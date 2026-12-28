<?php

declare(strict_types=1);

namespace MuLink\Federation;

use MuLink\Crypto\Jws;
use MuLink\Crypto\KeyLog;
use MuLink\Support\Clock;
use MuLink\Support\ProtocolError;
use MuLink\Version;

/**
 * Geprüftes Profil eines Staates.
 */
final class Profile
{
    /** So groß darf ein Profil als JWS sein. Ein Server hält viele davon zugleich vor, auch die von Fremden. */
    public const MAX_BYTES = 131072;

    private const TEXTS = ['description' => 3000, 'language' => 35, 'website' => 2000, 'contact' => 300, 'color' => 7, 'flag' => self::MAX_BYTES, 'successor' => 300];

    /** @param array{endpoints: array<string, string>, capabilities: list<array<string, mixed>>, peers: list<array<string, string>>, limits: array{maxMessageBytes: int}} $data nur Angaben, die der Standard kennt, mit geprüften Typen */
    private function __construct(
        public readonly string $id,
        public readonly string $address,
        public readonly string $name,
        public readonly string $status,
        public readonly int $revision,
        public readonly array $data,
        public readonly KeyLog $keys,
        public readonly string $jws,
    ) {
    }

    public static function verify(mixed $compact): self
    {
        if (\is_string($compact) && \strlen($compact) > self::MAX_BYTES) {
            throw new ProtocolError('too_large', 'Das Profil des Staates ist zu groß. Erlaubt sind ' . \number_format(self::MAX_BYTES, 0, ',', '.') . ' Byte.');
        }

        return self::stored($compact);
    }

    /** Ein Profil aus der eigenen Datenbank. Die Grenze galt schon beim Annehmen. */
    public static function stored(mixed $compact): self
    {
        $jws = Jws::parse($compact, Jws::PROFILE);
        $p = $jws->payload;
        if (!Version::supports($p['mulink'] ?? null)) {
            throw new ProtocolError('unsupported', 'Der Staat verwendet eine nicht unterstützte Protokollversion.');
        }
        if (!KeyLog::isStateId($p['id'] ?? null)) {
            throw new ProtocolError('invalid_request', 'Die Kennung des Staates ist ungültig.');
        }
        $keys = KeyLog::verify($p['id'], $p['keyLog'] ?? null);
        $keys->check($jws, Clock::parse($p['time'] ?? null), true);
        $name = $p['name'] ?? null;
        $address = $p['address'] ?? null;
        $data = self::clean($p);
        if (
            !\is_string($name) || \trim($name) === '' || \mb_strlen($name) > 120 || !\is_string($address) || \trim($address) === '' || \mb_strlen($address) > 255
            || !\is_int($p['revision'] ?? null) || !isset($data['endpoints']['inbox'])
        ) {
            throw new ProtocolError('invalid_data', 'Im Profil fehlen Pflichtangaben.');
        }
        $status = \in_array($p['status'] ?? null, ['active', 'closing', 'closed', 'moved'], true) ? $p['status'] : 'active';

        return new self($p['id'], $address, $name, $status, $p['revision'], $data, $keys, (string)$compact);
    }

    /**
     * Behält nur, was der Standard kennt. Angaben mit falschem Typ fallen weg, das Profil gilt trotzdem.
     *
     * @param array<string, mixed> $p
     * @return array{endpoints: array<string, string>, capabilities: list<array<string, mixed>>, peers: list<array<string, string>>, limits: array{maxMessageBytes: int}}
     */
    private static function clean(array $p): array
    {
        $list = static fn (string $field, int $max): array => \is_array($p[$field] ?? null) ? \array_slice($p[$field], 0, $max) : [];
        $text = static fn (mixed $value, int $max): bool => \is_string($value) && \trim($value) !== '' && \mb_strlen($value) <= $max;
        $web = static fn (mixed $value): bool => $text($value, 2000) && \preg_match('#^https?://\S+$#iD', $value) === 1;
        $data = ['endpoints' => \array_filter($list('endpoints', 100), $web), 'capabilities' => [], 'peers' => [], 'limits' => ['maxMessageBytes' => 1048576]];
        foreach ($list('capabilities', 500) as $item) {
            $versions = \is_array($item) ? $item['versions'] ?? [1] : null;
            $versions = \is_array($versions) ? \array_values(\array_filter(\array_slice($versions, 0, 100), \is_int(...))) : [];
            if ($versions !== [] && $text($item['id'] ?? null, 100)) {
                $data['capabilities'][] = ['id' => $item['id'], 'versions' => $versions]
                    + ($text($item['title'] ?? null, 200) ? ['title' => $item['title']] : []) + ($web($item['definition'] ?? null) ? ['definition' => $item['definition']] : []);
            }
        }
        foreach ($list('peers', 200) as $item) {
            if (\is_array($item) && KeyLog::isStateId($item['id'] ?? null) && $text($item['address'] ?? null, 255)) {
                $data['peers'][] = ['id' => $item['id'], 'address' => $item['address'], 'name' => $text($item['name'] ?? null, 120) ? $item['name'] : \mb_substr($item['address'], 0, 120)];
            }
        }
        $limit = \is_array($p['limits'] ?? null) ? $p['limits']['maxMessageBytes'] ?? null : null;
        if ($limit !== null) {
            $data['limits']['maxMessageBytes'] = \is_int($limit) ? \max(65536, $limit) : 65536;
        }
        foreach (self::TEXTS as $field => $max) {
            if (\is_string($p[$field] ?? null)) {
                $data[$field] = \mb_substr($p[$field], 0, $max);
            }
        }

        return $data;
    }

    public function endpoint(string $name): ?string
    {
        return $this->data['endpoints'][$name] ?? null;
    }

    /** Höchste gemeinsame Version einer Fähigkeit, sonst null. */
    public function capability(string $id): ?int
    {
        foreach ($this->data['capabilities'] as $capability) {
            if ($capability['id'] === $id) {
                return \max($capability['versions']);
            }
        }

        return null;
    }

    public function supports(string $id, int $version = 1): bool
    {
        foreach ($this->data['capabilities'] as $capability) {
            if ($capability['id'] === $id) {
                return \in_array($version, $capability['versions'], true);
            }
        }

        return false;
    }

    /** @return list<array{id: string, versions: list<int>, title?: string, definition?: string}> */
    public function capabilities(): array
    {
        return $this->data['capabilities'];
    }

    /** @return list<array{id: string, address: string, name: string}> */
    public function peers(): array
    {
        return $this->data['peers'];
    }

    public function text(string $field): string
    {
        $value = $this->data[$field] ?? '';

        return \is_string($value) ? $value : '';
    }

    public function maxMessageBytes(): int
    {
        return $this->data['limits']['maxMessageBytes'];
    }
}
