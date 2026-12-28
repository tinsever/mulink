<?php

declare(strict_types=1);

namespace MuLink\Identity;

/**
 * Was die Bibliothek über Konten wissen muss. Konten führt die Umgebung, etwa das Forum.
 */
interface AccountDirectory
{
    /**
     * Welche dieser Konten dürfen handeln? Gesperrte und gelöschte fehlen.
     *
     * @param list<string> $accountIds
     * @return list<string>
     */
    public function active(array $accountIds): array;

    /** Seit wann es das Konto gibt, als Unixzeit. null: unbekannt, dann gilt es nicht als neu. */
    public function since(string $accountId): ?int;
}
