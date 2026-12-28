<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

require_once __DIR__ . '/ConcurrencyCase.php';

/** Mehrere Prozesse zahlen im selben Augenblick. Jeder Betrag geht trotzdem nur einmal vom Konto ab. */
final class ConcurrencyTest extends ConcurrencyCase
{
    public function testTransfersOverdrawNothing(): void
    {
        $na = $this->states[0];
        self::assertSame(['gebucht', ...\array_fill(0, self::WORKERS - 1, 'insufficient_funds')], $this->race('transfer', ['amount' => '70'] + $na));
        $this->assertAccount(0, $na['from'], '30');
        $this->assertAccount(0, $na['to'], '70');
    }

    public function testTransfersAbroadOverdrawNothing(): void
    {
        [$na, $ma] = $this->states;
        self::assertSame(['gebucht', ...\array_fill(0, self::WORKERS - 1, 'insufficient_funds')], $this->race('transfer', ['amount' => '70', 'to' => $ma['to'], 'payee' => $ma['payee'], 'bank' => $ma['bank']] + $na));
        $this->assertAccount(0, $na['from'], '30');
        $this->assertAccount(1, $ma['to'], '70', 'TAL@' . $na['state']);
    }

    /** Marodien darf 100 schulden. Drei von fünf Zahlungen über 30 passen darunter. */
    public function testIncomingTransfersRespectTheLimit(): void
    {
        [$na, $ma] = $this->states;
        $this->race('transfer', ['amount' => '30', 'to' => $na['to'], 'payee' => $na['payee'], 'bank' => $na['bank']] + $ma);
        $this->assertAccount(0, $na['to'], '90', 'MAR@' . $ma['state']);
        $this->assertAccount(1, $ma['from'], '910');
    }
}
