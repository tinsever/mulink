<?php

declare(strict_types=1);

namespace MuLink\Identity;

use MuLink\Node;

/**
 * Fragt die Umgebung nach Konten. Ohne Auskunft gilt jedes Konto als aktiv und keines als neu.
 */
final class Accounts
{
    private ?AccountDirectory $directory = null;

    public function __construct(private readonly Node $node)
    {
    }

    public function setDirectory(AccountDirectory $directory): void
    {
        $this->directory = $directory;
    }

    /** Darf wenigstens eines dieser Konten handeln? Eine leere Liste heißt: Es gehört niemandem. @param list<string> $accountIds */
    public function anyActive(array $accountIds): bool
    {
        return $this->directory === null ? $accountIds !== [] : $accountIds !== [] && $this->directory->active($accountIds) !== [];
    }

    /** Alter eines Kontos in Sekunden, null: unbekannt */
    public function age(string $accountId): ?int
    {
        $since = $this->directory?->since($accountId);

        return $since === null ? null : \max(0, $this->node->clock->now() - $since);
    }

    /**
     * Konten hinter einem Teilnehmer. Figuren gehören ihren Spielern, für Firmen und Vereine zählt, wer dort alles darf.
     * Behörden und der Staat gehören niemandem.
     *
     * @return list<string>
     */
    public function behind(Entity $entity): array
    {
        if ($entity->isOfficial()) {
            return [];
        }
        $accounts = $this->node->entities()->accountsOf($entity->id);
        foreach ($entity->isPersonal() ? [] : $this->node->authority()->holdersOf($entity->id, 'app.manage') as $holder) {
            \array_push($accounts, ...$this->node->entities()->accountsOf($holder));
        }
        \sort($accounts);

        return \array_values(\array_unique($accounts));
    }
}
