<?php

declare(strict_types=1);

namespace MuLink\Bank;

/** Alle Arten von Konten. Bleibt nach dem Entfernen eines Moduls eine unbekannte übrig, entscheidet der Inhaber, wem sie gehört. */
final class Kinds
{
    /** @var array<string, Kind> */
    private array $kinds = [];

    public function __construct()
    {
        $this->add(new Kind('current', 'Girokonto', customer: true, requestable: true, overdraft: true));
        foreach (['issue' => 'Geldschöpfung', 'clearing' => 'Verrechnung mit Partnerbank', 'exchange' => 'Währungsumtausch', 'reserve' => 'Geldreserven', 'result' => 'Gewinn und Verlust der Bank'] as $key => $title) {
            $this->add(new Kind($key, $title));
        }
    }

    public function add(Kind $kind): void
    {
        $this->kinds[$kind->key] = $kind;
    }

    /** @return array<string, Kind> */
    public function all(): array
    {
        return $this->kinds;
    }

    /** @param bool $customer für eine unbekannte Art: Hat das Konto einen anderen Inhaber als die Bank? */
    public function get(string $key, bool $customer = false): Kind
    {
        return $this->kinds[$key] ?? new Kind($key, $customer ? 'Konto' : 'Konto der Bank', customer: $customer);
    }

    public function find(string $key): ?Kind
    {
        return $this->kinds[$key] ?? null;
    }

    /** Arten mit einer Eigenschaft, etwa für `Ledger::accounts()`. @param callable(Kind): bool $test @return list<string> */
    public function with(callable $test): array
    {
        return \array_values(\array_map(static fn (Kind $k): string => $k->key, \array_filter($this->kinds, $test)));
    }

    /** @return list<string> */
    public function customers(): array
    {
        return $this->with(static fn (Kind $k): bool => $k->customer);
    }
}
