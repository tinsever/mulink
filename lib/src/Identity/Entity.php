<?php

declare(strict_types=1);

namespace MuLink\Identity;

use MuLink\Support\Codec;

/**
 * Teilnehmer: Staat, Figur, Institution, Firma, Bank, Organisation oder Spieler.
 */
final class Entity
{
    public const KINDS = [
        'state' => 'Staat',
        'person' => 'Figur',
        'institution' => 'Behörde',
        'company' => 'Firma',
        'bank' => 'Bank',
        'organization' => 'Organisation',
        'player' => 'Spieler',
    ];

    /** Sprechen für den Staat. Alles andere gründen Spieler selbst. */
    public const AUTHORITIES = ['state', 'institution'];

    /** @param array<string, mixed> $profile */
    public function __construct(
        public readonly string $id,
        public readonly string $stateId,
        public readonly string $kind,
        public readonly string $name,
        public readonly string $address,
        public readonly array $profile = [],
        public readonly string $status = 'active',
        public readonly bool $listed = true,
        public readonly bool $isLocal = false,
        public readonly string $localName = '',
        public readonly ?string $movedTo = null,
        public readonly ?string $movedFrom = null,
        public readonly bool $actsForState = false,
    ) {
    }

    public static function isId(mixed $value): bool
    {
        return \is_string($value) && \preg_match('/^mn_[a-z2-7]{32}\.[a-z0-9]{1,40}$/D', $value) === 1;
    }

    /** Kurzform eines Teilnehmers aus fremder Hand: `id` und `name`, freiwillig `address` und `kind`. */
    public static function isReference(mixed $value): bool
    {
        $text = static fn (string $key): bool => \is_string($value[$key] ?? '') && \mb_strlen($value[$key] ?? '') <= 255;

        return \is_array($value) && self::isId($value['id'] ?? null) && $text('name') && \trim($value['name'] ?? '') !== '' && $text('address') && $text('kind');
    }

    public static function stateOf(string $id): string
    {
        return \explode('.', $id, 2)[0];
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row, string $stateAddress): self
    {
        return new self(
            $row['id'],
            $row['state_id'],
            $row['kind'],
            $row['name'],
            $row['local_name'] . '@' . $stateAddress,
            Codec::stored($row['profile']),
            $row['status'],
            (bool)$row['listed'],
            true,
            $row['local_name'],
            $row['moved_to'],
            $row['moved_from'],
            (bool)($row['acts_for_state'] ?? false)
        );
    }

    /** Tritt hier ein Mensch auf, mit einer Figur oder selbst? */
    /** Staat oder Behörde. Sie handeln im Auftrag des Staates und gehören keinem Spieler. */
    public function isOfficial(): bool
    {
        return $this->kind === 'state' || $this->kind === 'institution';
    }

    public function isPersonal(): bool
    {
        return $this->kind === 'person' || $this->kind === 'player';
    }

    public function isAuthority(): bool
    {
        return \in_array($this->kind, self::AUTHORITIES, true);
    }

    public function kindTitle(): string
    {
        return self::KINDS[$this->kind] ?? 'Teilnehmer';
    }

    public function text(string $field): string
    {
        $value = $this->profile[$field] ?? '';

        return \is_string($value) ? $value : '';
    }

    /** Kurzform für Vorgänge und Nachrichten. @return array{id: string, name: string, address: string, kind: string} */
    public function reference(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'address' => $this->address, 'kind' => $this->kind];
    }
}
