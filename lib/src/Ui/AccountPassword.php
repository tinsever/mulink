<?php

declare(strict_types=1);

namespace MuLink\Ui;

use MuLink\Support\UserError;

/**
 * Fragt vor folgenreichen Schritten noch einmal nach dem Kennwort des Kontos. Eine offene Sitzung allein genügt dafür
 * nicht. Die Konten gehören der Umgebung, sie liefert deshalb die Umsetzung.
 */
interface AccountPassword
{
    /** Hat dieses Konto hier ein Kennwort? Wer sich über einen anderen Dienst anmeldet, hat keines. */
    public function has(string $accountId): bool;

    /** Begrenzt auch die Versuche. @throws UserError mit dem Feld `current`, wenn das Kennwort nicht stimmt */
    public function check(string $accountId, string $password): void;
}
