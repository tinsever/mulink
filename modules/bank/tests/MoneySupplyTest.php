<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;

require_once __DIR__ . '/BankCase.php';

/** Neues Geld entsteht nur durch die Zentralbank oder in einem Rahmen, den sie gesetzt hat. Alles ist sichtbar. */
final class MoneySupplyTest extends BankCase
{
    /** Milan leitet eine Geschäftsbank, Nora die Zentralbank. @return array{Country, Entity} */
    private function commercialBank(): array
    {
        $c = $this->country('Navaria', 'builtin', 'NAD');
        $gm = $c->gameMaster();
        $gm->get('bank/banken/neu');
        $gm->submit('Bank anlegen', ['name' => 'Milans Bank', 'head' => $c->figure('Milan')->address]);
        $bank = \array_values(\array_filter($c->module->banks()->all($c->state), static fn (array $b): bool => !$b['central']))[0]['entity'];
        $position = $c->node->authority()->createPosition($c->state, $c->bank(), 'Leitung', ['bank.central']);
        $c->node->authority()->appoint($c->state, $position, $c->figure('Nora'), Actor::system());

        return [$c, $bank];
    }

    private static function assertOrigin(Country $c): void
    {
        $origin = $c->module->currencies()->origin($c->state, $c->asset());
        self::assertAmount($origin['total'], (string)\MuLink\Bank\Num::sum([$origin['issued'], $origin['overdrawn'], $origin['exchanged'], $origin['abroad']]), 'Die Teile ergeben das Guthaben');
    }

    public function testBankCannotOverdrawItsOwnTill(): void
    {
        [$c, $bank] = $this->commercialBank();
        $till = $c->module->ledger()->primary($c->state, $bank->id);
        $milan = $c->browser('Milan');
        $milan->get('bank/konten/' . $till->number);
        $milan->submit('Grenze speichern', ['limit' => '1000000000']);
        self::assertStringContainsString('nur die Zentralbank', $milan->html);
        self::assertAmount('0', $c->available($till));

        // Die Zentralbank darf es, und das Geld zählt.
        $c->module->banks()->grantOverdraft($c->state, $till->number, '500', true);
        $clara = $c->account($c->figure('Clara'));
        $c->module->ledger()->transfer($c->state, 'gift', $till->number, $clara->number, $c->asset(), '300');
        self::assertAmount('300', $c->module->currencies()->supply($c->state, $c->asset()));
        self::assertOrigin($c);
        self::assertSound($c);
    }

    public function testCustomerOverdraftsStayWithinTheFrameOfTheCentralBank(): void
    {
        [$c, $bank] = $this->commercialBank();
        $c->module->save($c->state, ['overdraftLimit' => '1000']);
        $accounts = \array_map(fn (string $name): string => $c->module->banks()->openAccount($c->state, $bank->id, $c->figure($name))->number, ['Clara', 'Rudi']);
        $milan = $c->browser('Milan');
        $milan->get('bank/konten/' . $accounts[0]);
        $milan->submit('Grenze speichern', ['limit' => '700']);
        self::assertStringContainsString('Die Grenze ist geändert', $milan->html);
        $milan->get('bank/konten/' . $accounts[1]);
        $milan->submit('Grenze speichern', ['limit' => '301']);
        self::assertStringContainsString('höchstens 300 möglich', $milan->html);
        $c->module->ledger()->transfer($c->state, 'spent', $accounts[0], $accounts[1], $c->asset(), '700');
        self::assertAmount('700', $c->module->currencies()->supply($c->state, $c->asset()));

        // Milan kann den eigenen Rahmen nicht ändern, Nora schon.
        $milan->get('bank/banken/' . $bank->id);
        self::assertStringContainsString('Zurzeit im Minus', $milan->html);
        self::assertStringNotContainsString('Grenzen speichern', $milan->html);
        $nora = $c->browser('Nora');
        $nora->get('bank/banken/' . $bank->id);
        $nora->submit('Grenzen speichern', ['overdraftLimit' => '1500']);
        self::assertStringContainsString('Die Grenzen dieser Bank sind geändert', $nora->html);
        $milan->get('bank/banken/' . $bank->id);
        $milan->submit('Regeln speichern');
        self::assertSame('1500', $c->module->banks()->overdrafts($c->state, $bank->id)['frame']);
        $milan->get('bank/konten/' . $accounts[1]);
        $milan->submit('Grenze speichern', ['limit' => '301']);
        self::assertStringContainsString('Die Grenze ist geändert', $milan->html);

        $nora->get('bank/waehrung');
        self::assertStringContainsString('Konten im Minus', $nora->html);
        self::assertStringContainsString('700,00', $nora->html);
        self::assertOrigin($c);
    }

    public function testBankCannotRaiseThePartnerLimitAboveTheStateDefault(): void
    {
        [$c, $bank] = $this->commercialBank();
        $milan = $c->browser('Milan');
        $milan->get('bank/banken/' . $bank->id);
        $milan->submit('Regeln speichern', ['clearingLimit' => '100001']);
        self::assertStringContainsString('erlaubt nur die Zentralbank', $milan->html);
        $milan->get('bank/banken/' . $bank->id);
        $milan->submit('Regeln speichern', ['clearingLimit' => '900']);
        self::assertStringContainsString('Die Regeln sind gespeichert', $milan->html);
        $clearing = $c->module->banks()->clearing($c->state, $bank->id, 'mn_' . \str_repeat('a', 32) . '.state');
        $milan->get('bank/banken/' . $bank->id);
        $milan->submit('Limit speichern', ['account' => $clearing->number, 'limit' => '5000000']);
        self::assertStringContainsString('erlaubt nur die Zentralbank', $milan->html);
    }

    /** Ein Partner schuldet einer Geschäftsbank eigenes Geld. Der Ausgleich darf es nicht umsonst im Umlauf lassen. */
    public function testSettlementNeedsAnEquivalent(): void
    {
        [$na, $bank] = $this->commercialBank();
        $ma = $this->country('Marodien', 'builtin', 'MAR');
        $this->connect($na, $ma);
        $ma->meet($bank);
        $clara = $na->module->banks()->openAccount($na->state, $bank->id, $na->figure('Clara'));
        $clearing = $na->module->banks()->clearing($na->state, $bank->id, $ma->bank()->id)->number;
        $na->module->ledger()->transfer($na->state, 'in', $clearing, $clara->number, $na->asset(), '100');
        $ma->module->ledger()->post($ma->state, 'out', [
            ['account' => $ma->module->ledger()->internal($ma->state, $ma->bank()->id, 'result')->number, 'asset' => $na->asset(), 'amount' => '-100'],
            ['account' => $ma->module->banks()->clearing($ma->state, $ma->bank()->id, $bank->id)->number, 'asset' => $na->asset(), 'amount' => '100'],
        ], ['force' => true]);
        self::assertAmount('100', $na->module->currencies()->origin($na->state, $na->asset())['abroad']);
        $propose = function (array $data) use ($na, $ma, $bank): string {
            $case = $ma->open('payment.settlement', $ma->bank(), ['debtorBank' => [$ma->bank()->id], 'creditorBank' => [$bank->id]], $data + ['amount' => $na->money('100')]);
            $this->w->run(2);

            return $case->id;
        };
        $refused = function (string $id, string $why) use ($na, $ma, $bank): void {
            try {
                $na->act($id, $bank, 'confirm');
                self::fail('Der Ausgleich hätte abgelehnt werden müssen.');
            } catch (UserError $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
            $ma->act($id, $ma->bank(), 'withdraw');
            $this->w->run(2);
        };
        $refused($propose(['method' => 'exchange', 'counterAmount' => $ma->money('1')]), 'keinen Kurs');
        $na->module->currencies()->setRate($na->state, $na->asset(), $ma->asset(), '2', 'central_bank');
        $refused($propose(['method' => 'exchange', 'counterAmount' => $ma->money('1')]), 'zu niedrig');
        $waiver = $propose(['method' => 'waiver']);
        try {
            $na->act($waiver, $bank, 'confirm');
            self::fail('Der Erlass hätte abgelehnt werden müssen.');
        } catch (UserError $e) {
            self::assertStringContainsString('trägt die Bank selbst', $e->getMessage());
        }

        // Mit eigenem Geld kann die Bank die Schuld erlassen. Danach ist nicht mehr im Umlauf als geschaffen wurde.
        $till = $na->module->ledger()->primary($na->state, $bank->id);
        $na->module->currencies()->issue($na->state, Actor::system(), $na->asset(), $till->number, '150', 'Test');
        $na->act($waiver, $bank, 'confirm');
        $this->w->run(2);
        self::assertAmount('50', $na->balance($till));
        self::assertAmount('100', $na->balance($clara));
        self::assertAmount('150', $na->module->currencies()->supply($na->state, $na->asset()));
        self::assertAmount('0', $na->module->currencies()->origin($na->state, $na->asset())['abroad']);
        self::assertSound($na, $ma);
    }
}
