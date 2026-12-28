<?php

declare(strict_types=1);

namespace MuLink\Bank;

/** Eine Art von Konto. Das Bankmodul kennt seine eigenen, andere Module melden weitere an, siehe `Kinds::add()`. */
final class Kind
{
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        /** Gehört es einem Kunden? Die übrigen führt die Bank für sich selbst. */
        public readonly bool $customer = false,
        /** Liegt darauf vor allem Geld? Sonst zeigt eine Liste statt des Guthabens einen Verweis auf den Bestand. */
        public readonly bool $money = true,
        /** Steht statt des Namens des Inhabers */
        public readonly string $holder = '',
        /** Kann ein Kunde ein solches Konto bei einer Bank beantragen? */
        public readonly bool $requestable = false,
        /** Darf die Bank ein Minus erlauben? */
        public readonly bool $overdraft = false,
        /** @var array{to?: string, from?: string, change?: string} Warum das Konto nichts empfängt, nichts überweist oder sich hier nicht ändern lässt */
        public readonly array $notes = [],
        /** Modul, zu dem die Art gehört, leer: Bank */
        public readonly string $module = '',
    ) {
    }
}
