<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;

/**
 * Wofür eine Überweisung zahlt, wenn sie einen anderen Vorgang nennt. Ein Modul meldet das Feld der Vorgangsart
 * `payment.transfer` an, in dem dessen Kennung steht, siehe `Payments::serve()`.
 */
interface Purpose
{
    /**
     * Ist dafür noch so viel zu zahlen? Sonst UserError. Läuft in der Transaktion, die das Geld vormerkt oder bucht. Sonst kämen
     * zwei gleichzeitige Zahlungen beide durch.
     *
     * @param string $id Kennung aus dem Feld
     * @param array{amount: string, currency: string, issuer: string} $money
     * @param string $key Buchung oder Vorgang, der gerade entsteht oder wiederholt wird
     */
    public function admit(State $state, string $id, string $payeeId, array $money, string $key): void;

    /**
     * Im eigenen Staat ist gebucht. Läuft in der Transaktion der Buchung.
     *
     * @param array{payer: string, payee: string, amount: array{amount: string, currency: string, issuer: string}, key: string} $payment
     */
    public function booked(State $state, string $id, array $payment): void;

    /** Eine Überweisung zwischen zwei Staaten ist gutgeschrieben. Läuft in beiden Staaten. */
    public function credited(State $state, string $id, CaseFile $transfer): void;
}
