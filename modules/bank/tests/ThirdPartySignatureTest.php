<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Crypto\Jws;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;

require_once __DIR__ . '/BankCase.php';

/**
 * Navaria (Angreifer) räumt das Konto einer Kundin aus Delmara bei der Bank von Sorben.
 * Weder Delmara noch die Kundin unterschreiben etwas. Alle drei Staaten sind erreichbar.
 */
final class ThirdPartySignatureTest extends BankCase
{
    public function testNobodyDebitsAccountsWithAForgedSignature(): void
    {
        $na = $this->country('Navaria', 'builtin', 'MAR');
        $so = $this->country('Sorben', 'builtin', 'TAL');
        $de = $this->country('Delmara', 'manual', '');
        $this->connect($na, $so);
        $this->connect($de, $so);
        $this->connect($na, $de);
        $mallory = $na->figure('Mallory');
        $target = $na->account($mallory);
        $dora = $de->figure('Dora');
        $so->node->entities()->resolve($dora->address);
        $account = $so->account($so->node->entities()->find($dora->id), '1000');
        $na->node->entities()->resolve($so->bank()->address);
        self::assertAmount('1000', $so->balance($account));

        // Der Schritt „von Delmara“ trägt eine Unterschrift mit einem frei erfundenen Schlüssel.
        $key = \sodium_crypto_sign_secretkey(\sodium_crypto_sign_keypair());
        $ref = static fn (Country $c, $e): array => ['state' => $c->id] + $e->reference();
        $step = Jws::sign(Jws::STEP, $de->id . '#k99', [
            'mulink' => '1.0', 'case' => Codec::uuid(), 'step' => Codec::uuid(), 'type' => 'payment.transfer', 'version' => 1, 'action' => 'open', 'author' => $de->id, 'role' => 'payer', 'party' => $dora->id,
            'actor' => ['name' => 'Dora', 'id' => $dora->id], 'time' => $this->w->clock->iso(), 'base' => null, 'title' => 'Überweisung',
            'data' => ['amount' => ['amount' => '1000', 'currency' => 'TAL', 'issuer' => $so->id], 'payerAccount' => $account->formatted(), 'payeeAccount' => $target->formatted(), 'purpose' => 'Danke'],
            'parties' => ['payer' => [$ref($de, $dora)], 'payee' => [$ref($na, $mallory)], 'payerBank' => [$ref($so, $so->bank())], 'payeeBank' => [$ref($na, $na->bank())]],
        ], $key);
        // Navaria lässt in der eigenen Software nur die Prüfung der Unterschrift weg und nimmt den Schritt in sein Protokoll auf.
        $append = new \ReflectionMethod($na->node->cases(), 'append');
        $na->node->db->transaction(fn () => $append->invoke($na->node->cases(), $na->state, Jws::parse($step, Jws::STEP)));
        $na->node->db->run("DELETE FROM {message} WHERE peer_id = ? AND direction = 'out' AND status = 'queued'", [$de->id]); // Delmara erfährt nichts.
        $this->w->run(5, 60);

        self::assertSame([], $so->cases('payment.transfer'));
        self::assertSame('1000', $so->balance($account), 'Dora hat nichts überwiesen.');
    }
}
