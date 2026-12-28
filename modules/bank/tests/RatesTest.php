<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Bank\Num;
use MuLink\Identity\Actor;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

require_once __DIR__ . '/BankCase.php';

/** Wechselkurse, die ein Staat von einem Partner übernimmt. */
final class RatesTest extends BankCase
{
    /** Navaria folgt dem Kurs von Marodien. Zu Beginn kostet 1 NAD 2 MAR. @return array{Country, Country} */
    private function follower(): array
    {
        $na = $this->country('Navaria', 'builtin', 'NAD');
        $ma = $this->country('Marodien', 'builtin', 'MAR');
        $this->connect($na, $ma);
        $na->module->currencies()->learn($na->state, $ma->asset());
        $na->module->currencies()->setRate($na->state, $na->asset(), $ma->asset(), '2', 'central_bank');
        $na->module->currencies()->configurePair($na->state, $na->asset(), $ma->asset(), 'partner');

        return [$na, $ma];
    }

    /** Marodien veröffentlicht: 1 MAR = $rate NAD. */
    private function publish(Country $na, Country $ma, string $rate): void
    {
        $this->w->clock->advance(60);
        $ma->node->events()->publish($ma->state, Actor::system(), $ma->bank(), 'economy.rate', 'Kurs', '', ['currency' => ['code' => 'MAR', 'issuer' => $ma->id, 'name' => 'Mark', 'decimals' => 2], 'rates' => [['currency' => 'NAD', 'issuer' => $na->id, 'rate' => $rate, 'mode' => 'central_bank']]]);
        $this->w->run(2, 2);
    }

    private static function rate(Country $na, Country $ma): string
    {
        return (string)$na->module->currencies()->pair($na->state, $na->asset(), $ma->asset())['rate'];
    }

    public function testLargeJumpsWaitForTheCentralBank(): void
    {
        [$na, $ma] = $this->follower();
        $this->publish($na, $ma, '0.48');
        self::assertSame('2.08333333', self::rate($na, $ma), 'Kleine Schritte gelten sofort.');
        $this->publish($na, $ma, '10000000');
        self::assertSame('2.08333333', self::rate($na, $ma));
        self::assertStringContainsString('Kurssprung bei MAR', $na->notices(), 'Bei der Zentralbank hat niemand ein Amt, also erfahren es die Betreiber.');

        // Clara kann den Sprung nicht ausnutzen.
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '100');
        $na->module->currencies()->exchange($na->state, Country::actor($clara), $account->number, $na->asset(), $ma->asset(), '10');
        self::assertAmount('20.83', $na->balance($account, $ma->asset()));

        // Viele kleine Schritte an einem Tag führen auch nicht weiter.
        foreach (['0.45', '0.42', '0.39', '0.36'] as $rate) {
            $this->publish($na, $ma, $rate);
        }
        self::assertSame('2.38095238', self::rate($na, $ma), 'Höchstens 20 Prozent über dem Kurs der Zentralbank.');

        $page = $na->gameMaster();
        $page->get('bank/waehrung');
        self::assertStringContainsString('einen neuen Kurs gemeldet, der noch nicht gilt', $page->html);
        $page->follow('#^bank/waehrung/kurs#');
        $page->submit('Neuen Kurs übernehmen');
        self::assertSame('2.77777778', self::rate($na, $ma));
        self::assertStringNotContainsString('noch nicht gilt', $page->get('bank/waehrung'));
        $this->publish($na, $ma, '0.35');
        self::assertSame('2.85714286', self::rate($na, $ma), 'Nach der Übernahme zählt der neue Kurs als Grundlage.');
    }

    /** Der Kehrwert dieses Kurses rundet auf null. Danach muss alles weiterlaufen. */
    public function testUselessRatesStopNothing(): void
    {
        [$na, $ma] = $this->follower();
        $this->publish($na, $ma, '9999999999');
        self::assertSame('2', self::rate($na, $ma));
        $this->publish($na, $ma, '0.4');
        self::assertSame('2', self::rate($na, $ma), '25 Prozent sind zu viel.');
        $this->publish($na, $ma, '0.5');
        self::assertSame('2', self::rate($na, $ma));
        self::assertCount(3, \array_filter(\iterator_to_array($na->node->events()->each($na->state, ['topic' => 'economy.rate', 'own' => false], 50), false), static fn (array $e): bool => $e['data']['rates'] !== []));
        self::assertSame([], $ma->node->db->all("SELECT type, status FROM {message} WHERE direction = 'out' AND status = 'queued'"));
    }

    /** Beide Staaten folgen einander. Der Austausch der Kurse kommt trotzdem zur Ruhe. */
    public function testTwoFollowersComeToRest(): void
    {
        [$na, $ma] = $this->follower();
        $ma->module->currencies()->learn($ma->state, $na->asset());
        $ma->module->currencies()->setRate($ma->state, $ma->asset(), $na->asset(), '0.33333333', 'central_bank');
        $ma->module->currencies()->configurePair($ma->state, $ma->asset(), $na->asset(), 'partner');
        $na->module->currencies()->setRate($na->state, $na->asset(), $ma->asset(), '3', 'central_bank');
        $this->w->run(6, 600);
        $count = static fn (): int => \count($na->node->events()->list($na->state, ['topic' => 'economy.rate'], 200));
        $before = $count();
        $this->w->run(6, 600);
        self::assertSame($before, $count());
    }

    /** Zwei eigene Währungen mit je einem Kurs in beide Richtungen: Hin- und Rücktausch darf kein Geld schaffen. */
    public function testOppositeRatesNeverYieldAProfit(): void
    {
        $c = $this->country('Navaria', 'builtin', 'NAD');
        $currencies = $c->module->currencies();
        $nad = $c->asset();
        $gld = $currencies->define($c->state, 'GLD', 'Gulden', 2);
        $gm = $c->gameMaster();
        $save = static function (string $base, string $quote, string $rate) use ($gm): string {
            $gm->get('bank/waehrung');

            return $gm->submit('Kurs speichern', ['base' => $base, 'quote' => $quote, 'rate' => $rate, 'mode' => 'fixed']);
        };
        self::assertStringNotContainsString('Gegenrichtung', $save($nad, $gld, '2'));
        self::assertStringNotContainsString('Gegenrichtung', $save($gld, $nad, '0,4'), 'Ein ungünstigerer Rückkurs ist erlaubt.');
        self::assertStringContainsString('Der Kurs der Gegenrichtung passte nicht mehr dazu und ist jetzt 1 NAD = 0,33333333 GLD', $save($gld, $nad, '3'));
        self::assertSame('0.33333333', $currencies->pair($c->state, $nad, $gld)['rate']);

        // Kurse aus einer älteren Version widersprechen sich noch.
        $c->node->db->update('bank_pair', ['rate' => '2'], ['state_id' => $c->state->id]);
        $clara = $c->figure('Clara');
        $account = $c->account($clara, '100');
        for ($i = 0; $i < 3; $i++) {
            $got = $currencies->exchange($c->state, Country::actor($clara), $account->number, $nad, $gld, $c->balance($account));
            $currencies->exchange($c->state, Country::actor($clara), $account->number, $gld, $nad, $got);
        }
        self::assertLessThanOrEqual(100.0, (float)$c->balance($account));
    }

    /** Ein Partner streicht seiner Währung die Nachkommastellen. Was schon auf Konten liegt, bleibt überweisbar. */
    public function testFewerDecimalsWaitForFinerBalances(): void
    {
        [$na, $ma] = $this->follower();
        $currencies = $na->module->currencies();
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '100');
        $currencies->exchange($na->state, Country::actor($clara), $account->number, $na->asset(), $ma->asset(), '5.27');
        self::assertAmount('10.54', $na->balance($account, $ma->asset()));
        $currencies->learn($na->state, $ma->asset(), 'Mark', 0);
        self::assertSame(2, $currencies->decimals($na->state, $ma->asset()));
        $currencies->exchange($na->state, Country::actor($clara), $account->number, $ma->asset(), $na->asset(), '10.54');
        self::assertAmount('0', $na->balance($account, $ma->asset()));
        $currencies->learn($na->state, $ma->asset(), 'Mark', 0);
        self::assertSame(0, $currencies->decimals($na->state, $ma->asset()), 'Ohne Guthaben gelten die Angaben des Partners.');
    }

    /** Den Marktkurs bewegen Kunden, die umtauschen. Ein Ausgleich zwischen den Banken ist kein Umtausch. */
    public function testSettlementLeavesTheMarketRateAlone(): void
    {
        [$na, $ma] = $this->follower();
        $currencies = $na->module->currencies();
        $currencies->configurePair($na->state, $na->asset(), $ma->asset(), 'market', '0', '2');
        $clara = $na->figure('Clara');
        $rudi = $ma->figure('Rudi');
        $account = $na->account($clara, '1000');
        $na->module->payments()->transfer($na->state, Country::actor($clara), ['from' => $account->number, 'amount' => '500', 'asset' => $na->asset(), 'to' => $ma->account($rudi)->number, 'purpose' => 'Gruß', 'bank' => $ma->bank()->id, 'payee' => $rudi->id]);
        $this->w->run(3);
        $case = $na->open('payment.settlement', $na->bank(), ['debtorBank' => [$na->bank()->id], 'creditorBank' => [$ma->bank()->id]], ['amount' => $na->money('500'), 'method' => 'exchange', 'counterAmount' => $ma->money('1000')]);
        $this->w->run(2);
        $ma->act($case->id, $ma->bank(), 'confirm');
        $this->w->run(2, 86400);
        self::assertSame('settled', $na->node->cases()->get($na->state, $case->id)->status);
        self::assertSame('2', self::rate($na, $ma));

        $currencies->exchange($na->state, Country::actor($clara), $account->number, $na->asset(), $ma->asset(), '100');
        $this->w->run(2, 86400);
        self::assertSame('1.96', self::rate($na, $ma), 'Ein echter Umtausch zählt.');
    }

    /** Hundert Mal hin und zurück in krummen Beträgen: Niemand gewinnt an der Rundung, und jede Einheit hat eine Herkunft. */
    public function testExchangeAndRoundingCreateNoMoney(): void
    {
        $na = $this->country('Navaria', 'builtin', 'NAD');
        $ma = $this->country('Marodien', 'builtin', 'MAR');
        $this->connect($na, $ma);
        $currencies = $na->module->currencies();
        [$nad, $mar] = [$na->asset(), $ma->asset()];
        $currencies->learn($na->state, $mar);
        $clara = $na->figure('Clara');
        $account = $na->account($clara, '1000');
        foreach (['3', '0.37', '1.00001'] as $rate) {
            $currencies->setRate($na->state, $nad, $mar, $rate, 'central_bank');
            $worth = $na->balance($account);
            foreach (['0.01', '0.03', '0.99', '7.77', '33.33'] as $amount) {
                $before = Num::of($na->balance($account, $mar));
                try {
                    $currencies->exchange($na->state, Country::actor($clara), $account->number, $nad, $mar, $amount);
                } catch (UserError | ProtocolError) {
                    continue; // Aus so wenig wird in der anderen Währung nichts.
                }
                $got = Num::of($na->balance($account, $mar))->minus($before);
                self::assertTrue($got->isLessThanOrEqualTo(Num::of($amount)->multipliedBy($rate)), "{$amount} zu {$rate}");
                try {
                    $currencies->exchange($na->state, Country::actor($clara), $account->number, $mar, $nad, Num::plain($got));
                } catch (UserError | ProtocolError) {
                    // Der kleine Rest bleibt in der anderen Währung liegen.
                }
            }
            self::assertTrue(Num::of($na->balance($account))->isLessThanOrEqualTo($worth), "Kurs {$rate}: Kein Gewinn aus dem Hin und Her.");
        }
        foreach ([$nad, $mar] as $asset) {
            $origin = $currencies->origin($na->state, $asset);
            self::assertAmount($origin['total'], (string)Num::sum([$origin['issued'], $origin['overdrawn'], $origin['exchanged'], $origin['abroad']]));
        }
        self::assertAmount('1000', $currencies->origin($na->state, $nad)['issued']);
        self::assertSound($na);
    }
}
