<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Tests\ConcurrencyCase;

require_once \dirname(__DIR__, 2) . '/bank/tests/ConcurrencyCase.php';

/** Eine Rechnung, die mehrere Prozesse im selben Augenblick bezahlen. */
final class InvoiceConcurrencyTest extends ConcurrencyCase
{
    protected const ADDON = __DIR__ . '/concurrent.php';

    /** Fünf Klicks auf „überweisen“ bezahlen eine Rechnung einmal, im eigenen Staat und über die Grenze. */
    public function testInvoicesArePaidOnce(): void
    {
        [$na, $ma] = $this->states;
        self::assertSame(1, \array_count_values($this->race('invoice', $na))['gebucht']);
        $this->assertAccount(0, $na['from'], '60');
        self::assertSame(1, \array_count_values($this->race('invoice', ['invoice' => $ma['invoice']] + $na))['gebucht']);
        $this->assertAccount(0, $na['from'], '20');
        $this->assertAccount(1, $ma['to'], '40', 'TAL@' . $na['state']);
    }
}
