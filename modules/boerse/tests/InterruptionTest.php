<?php

declare(strict_types=1);

namespace MuLink\Boerse\Tests;

use MuLink\Boerse\Securities;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;
use MuLink\WiSim\Tests\Country;

require_once __DIR__ . '/BoerseCase.php';

/** Gesperrte Konten, ausgesetzte Papiere und abgelaufene Aufträge. Wer damit nichts zu tun hat, merkt nichts davon. */
final class InterruptionTest extends BoerseCase
{
    /** Emission über 100 Aktien zu 5, Bert und Cora zeichnen je 50. @return array<string, mixed> */
    private function issue(): array
    {
        $c = $this->market();
        $anna = $this->trader($c, 'Anna');
        $bert = $this->trader($c, 'Bert', '1000');
        $cora = $this->trader($c, 'Cora', '1000');
        [$company, $security] = $this->listed($c, $anna[0]);
        $proceeds = $c->account($company);
        $id = self::boerse($c)->issues()->start($c->state, Actor::figure($anna[0]), $security, ['id' => Codec::uuid(), 'price' => '5', 'quantity' => 100, 'minimum' => 0, 'closes' => $this->w->clock->now() + 3600, 'account' => $proceeds->number]);
        self::subscribe($c, $bert, $id, 50);
        self::subscribe($c, $cora, $id, 50);

        return ['c' => $c, 'bert' => $bert, 'cora' => $cora, 'security' => $security, 'id' => $id, 'proceeds' => $proceeds];
    }

    private static function issued(Country $c, string $issue): string
    {
        return self::boerse($c)->issues()->get($c->state, $issue)['status'];
    }

    public function testFrozenSubscriberDropsOutAlone(): void
    {
        ['c' => $c, 'bert' => $bert, 'cora' => $cora, 'security' => $security, 'id' => $id, 'proceeds' => $proceeds] = $this->issue();
        $c->wisim->ledger()->setStatus($c->state, $cora[1]->number, 'frozen');
        $this->w->run(2, 7200);
        self::assertSame('allotted', self::issued($c, $id));
        self::assertAmount('50', self::units($c, $bert[2], $security));
        self::assertAmount('0', self::units($c, $cora[2], $security));
        self::assertAmount('750', $c->balance($bert[1]));
        self::assertAmount('250', $c->balance($proceeds));
        self::assertStringContainsString('gesperrt oder geschlossen', $c->notices('konto-cora'));
        self::assertNoHolds($c);
        self::assertBooks($c);
    }

    public function testIssueWithoutAnAccountIsCancelled(): void
    {
        ['c' => $c, 'bert' => $bert, 'id' => $id, 'proceeds' => $proceeds] = $this->issue();
        $c->wisim->ledger()->setStatus($c->state, $proceeds->number, 'closed');
        $this->w->run(2, 7200);
        self::assertSame('cancelled', self::issued($c, $id));
        self::assertStringContainsString('Emission abgesagt: BRAU', $c->notices('konto-anna'), 'Anna leitet die Firma und erfährt es.');
        self::assertAmount('1000', $c->available($bert[1]));
        self::assertNoHolds($c);
        self::assertBooks($c);
    }

    public function testSuspensionStopsSubscriptionAndAllotment(): void
    {
        ['c' => $c, 'bert' => $bert, 'security' => $security, 'id' => $id] = $this->issue();
        self::boerse($c)->securities()->suspend($c->state, $security, true, 'Verdacht auf falsche Angaben');
        try {
            self::subscribe($c, $bert, $id, 10);
            self::fail('Zeichnen ist während der Aussetzung nicht möglich.');
        } catch (UserError $e) {
            self::assertStringContainsString('ausgesetzt', $e->getMessage());
        }
        $this->w->run(2, 7200);
        self::assertSame('open', self::issued($c, $id));
        self::boerse($c)->securities()->suspend($c->state, $security, false, '');
        $this->w->run(2, 7200);
        self::assertSame('allotted', self::issued($c, $id));
        self::assertAmount('50', self::units($c, $bert[2], $security));
    }

    /** Der Hintergrundlauf räumt abgelaufene Aufträge nur ab und zu auf. Bis dahin darf keiner mehr ausgeführt werden. */
    public function testExpiredOrdersAreNeverExecuted(): void
    {
        $c = $this->market();
        $anna = $this->trader($c, 'Anna');
        $bert = $this->trader($c, 'Bert', '1000');
        [, $security] = $this->listed($c, $anna[0]);
        $old = self::order($c, $anna, $security, 'sell', 10, '5', null, $this->w->clock->now() + 3600);
        self::order($c, $anna, $security, 'sell', 10, '6');
        $this->w->clock->advance(7200);
        self::assertCount(1, self::boerse($c)->orders()->book($security, 'sell'));
        self::order($c, $bert, $security, 'buy', 10, '6');
        self::assertAmount('940', $c->balance($bert[1]));
        self::assertSame('expired', self::boerse($c)->orders()->find($c->state, $old['id'])['status'] ?? null);
        self::assertNoHoldsExcept($c, 0);
        self::assertBooks($c);
    }

    public function testFrozenDepotDoesNotStopTheRedemption(): void
    {
        $c = $this->market();
        $state = $c->node->entities()->local($c->state->entityId());
        World::office($c->node, $c->state, 'Finanzministerium', 'Minister', $c->figure('Minister'), ['*']);
        $treasury = $c->account($state, '100000');
        $bert = $this->trader($c, 'Bert', '1000');
        $cora = $this->trader($c, 'Cora', '1000');
        $boerse = self::boerse($c);
        $today = $c->wisim->depth()->day($this->w->clock->now());
        $id = $boerse->securities()->apply($c->state, Actor::system(), $state, ['kind' => 'bond', 'symbol' => 'NAV1', 'name' => 'Staatsanleihe', 'nominal' => '100', 'coupon' => '6', 'months' => 6, 'maturity' => $c->wisim->depth()->addDays($today, 100), 'account' => $treasury->number]);
        $issue = $boerse->issues()->start($c->state, Actor::system(), $id, ['id' => Codec::uuid(), 'price' => '100', 'quantity' => 10, 'minimum' => 0, 'closes' => $this->w->clock->now() + 60, 'account' => $treasury->number]);
        self::subscribe($c, $bert, $issue, 5);
        self::subscribe($c, $cora, $issue, 5);
        $this->w->run(1, 120);
        self::assertAmount('5', self::units($c, $bert[2], $id));
        $c->wisim->ledger()->setStatus($c->state, $cora[2]->number, 'frozen');
        $this->w->run(3, 40 * 86400);
        self::assertSame('ended', $boerse->securities()->get($c->state, $id)['status']);
        self::assertGreaterThan(1000, (float)$c->balance($bert[1]));
        self::assertSame($c->balance($bert[1]), $c->balance($cora[1]));
        self::assertAmount('0', self::units($c, $cora[2], $id));
        self::assertBooks($c);
    }

    /** Hunderte zufällige Aufträge und Streichungen. Danach ist jedes Stück und jeder Cent noch da. */
    public function testRandomTradingLosesNothing(): void
    {
        \mt_srand(7);
        $c = $this->market('0.7');
        $traders = [$this->trader($c, 'Anna', '3000'), $this->trader($c, 'Bert', '5000'), $this->trader($c, 'Cora', '800'), $this->trader($c, 'Dora', '50')];
        [, $security] = $this->listed($c, $traders[0][0]);
        $open = [];
        $refused = 0;
        for ($i = 0; $i < 300; $i++) {
            $trader = $traders[\mt_rand(0, 3)];
            try {
                $open[] = [$trader, self::order($c, $trader, $security, \mt_rand(0, 1) === 1 ? 'buy' : 'sell', \mt_rand(1, 25), \mt_rand(0, 5) === 0 ? null : \number_format(\mt_rand(700, 1300) / 100, 2, '.', ''))['id']];
            } catch (ProtocolError) {
                $refused++;
            }
            if (\mt_rand(0, 4) === 0 && $open !== []) {
                [$owner, $id] = $open[\array_rand($open)];
                try {
                    self::boerse($c)->orders()->cancel($c->state, Actor::figure($owner[0]), $id);
                } catch (UserError) {
                    // Schon ausgeführt oder gestrichen.
                }
            }
            foreach ($traders as $t) {
                self::assertGreaterThanOrEqual(0, (float)$c->available($t[1]));
                self::assertGreaterThanOrEqual(0, (float)$c->available($t[2], Securities::asset($security)));
            }
        }
        self::boerse($c)->orders()->cancelAll($c->state, $security, 'Ende');
        self::assertGreaterThan(20, $refused);
        self::assertNoHolds($c);
        self::assertBooks($c);
        self::assertAmount('8850', $c->wisim->currencies()->supply($c->state, $c->asset()));
    }
}
