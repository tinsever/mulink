<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Bank\Ledger;
use MuLink\Bank\Money;
use MuLink\Support\ProtocolError;

require_once __DIR__ . '/BankCase.php';

/** Kontobuch: Buchungssätze, Vormerkungen und Grenzen. */
final class LedgerTest extends BankCase
{
    private function fails(string $code, callable $work): void
    {
        try {
            $work();
        } catch (ProtocolError $e) {
            self::assertSame($code, $e->errorCode, $e->getMessage());

            return;
        }
        self::fail("Erwartet war der Fehler {$code}.");
    }

    public function testAccountNumbersCatchTypos(): void
    {
        $this->country('Navaria', 'builtin');
        $number = Ledger::number('NABA', '12345678');
        self::assertMatchesRegularExpression('/^NABA\d{10}$/', $number);
        self::assertTrue(Ledger::isValidNumber($number));
        self::assertSame($number, Ledger::normalize(' ' . \strtolower(Ledger::format($number)) . ' '));
        for ($i = 4; $i < 14; $i++) {
            $wrong = $number;
            $wrong[$i] = (string)(((int)$wrong[$i] + 1) % 10);
            self::assertFalse(Ledger::isValidNumber($wrong), $wrong);
        }
        for ($i = 6; $i < 13; $i++) {
            $swapped = $number;
            [$swapped[$i], $swapped[$i + 1]] = [$number[$i + 1], $number[$i]];
            if ($swapped !== $number) {
                self::assertFalse(Ledger::isValidNumber($swapped), $swapped);
            }
        }
    }

    public function testPostingsHoldsAndLimits(): void
    {
        $c = $this->country('Navaria', 'builtin', 'TAL');
        $ledger = $c->module->ledger();
        $tal = $c->asset();
        $clara = $c->account($c->figure('Clara'), '100');
        $otto = $c->account($c->figure('Otto'));

        // Derselbe Schlüssel bucht nie zweimal, auch nicht mit anderem Betrag.
        self::assertTrue($ledger->transfer($c->state, 'a', $clara->number, $otto->number, $tal, '30')['new']);
        self::assertFalse($ledger->transfer($c->state, 'a', $clara->number, $otto->number, $tal, '30')['new']);
        self::assertFalse($ledger->transfer($c->state, 'a', $clara->number, $otto->number, $tal, '50')['new']);
        self::assertSame('70', $c->balance($clara));

        // Vorgemerktes Geld ist nicht mehr verfügbar, die Einlösung bucht und löst zugleich.
        $ledger->hold($c->state, 'h1', $clara->number, $tal, '60');
        $ledger->hold($c->state, 'h1', $clara->number, $tal, '60');
        self::assertSame('10', $c->available($clara));
        $this->fails('insufficient_funds', fn () => $ledger->transfer($c->state, 'b', $clara->number, $otto->number, $tal, '10.01'));
        $this->fails('insufficient_funds', fn () => $ledger->hold($c->state, 'h2', $clara->number, $tal, '10.01'));
        $ledger->transfer($c->state, 'c', $clara->number, $otto->number, $tal, '55', ['holds' => ['h1']]);
        self::assertSame('15', $c->balance($clara));
        self::assertSame('15', $c->available($clara));
        self::assertFalse($ledger->release($c->state, 'h1'));

        // Nach einer Freigabe darf dieselbe Kennung neu vormerken.
        $ledger->hold($c->state, 'h3', $clara->number, $tal, '5');
        self::assertTrue($ledger->release($c->state, 'h3'));
        self::assertFalse($ledger->release($c->state, 'h3'));
        $ledger->hold($c->state, 'h3', $clara->number, $tal, '7');
        self::assertSame('8', $c->available($clara));
        $ledger->release($c->state, 'h3');

        // Überziehung bis zur Grenze, gesperrte Konten nehmen nur Gutschriften an.
        $ledger->setLimit($c->state, $clara->number, '20');
        $ledger->transfer($c->state, 'd', $clara->number, $otto->number, $tal, '35');
        self::assertSame('-20', $c->balance($clara));
        $this->fails('insufficient_funds', fn () => $ledger->transfer($c->state, 'e', $clara->number, $otto->number, $tal, '0.01'));
        $ledger->setStatus($c->state, $otto->number, 'frozen');
        $this->fails('rejected_by_policy', fn () => $ledger->transfer($c->state, 'f', $otto->number, $clara->number, $tal, '1'));
        $this->fails('conflict', fn () => $ledger->setStatus($c->state, $otto->number, 'closed'));
        $ledger->setStatus($c->state, $otto->number, 'active');
        self::assertTrue($ledger->reverse($c->state, 'd', 'Irrtum'));
        self::assertFalse($ledger->reverse($c->state, 'd', 'Irrtum'));
        self::assertSame('15', $c->balance($clara));

        // Ein Satz, der nicht aufgeht, wird nie gebucht. Mehrere Werte in einem Satz gehen je Wert auf.
        try {
            $ledger->post($c->state, 'g', [['account' => $clara->number, 'asset' => $tal, 'amount' => '-1'], ['account' => $otto->number, 'asset' => $tal, 'amount' => '2']]);
            self::fail('Der Satz geht nicht auf.');
        } catch (\LogicException) {
            self::assertNull($ledger->transaction($c->state, 'g'));
        }
        $clearing = $ledger->internal($c->state, $c->bank()->id, 'reserve');
        $ledger->post($c->state, 'h', [
            ['account' => $clara->number, 'asset' => $tal, 'amount' => '-5'], ['account' => $otto->number, 'asset' => $tal, 'amount' => '5'],
            ['account' => $clara->number, 'asset' => 'sec:abc', 'amount' => '3'], ['account' => $clearing->number, 'asset' => 'sec:abc', 'amount' => '-3'],
        ]);
        self::assertSame('3', $c->balance($clara, 'sec:abc'));
        self::assertSame(['TAL', $c->id], Money::parts($tal));
        self::assertSound($c);
        self::assertNoHolds($c);
        self::assertSame('100', $c->module->currencies()->supply($c->state, $tal));
    }
}
