<?php

declare(strict_types=1);

namespace MuLink\Boerse\Tests;

use MuLink\Boerse\Abroad;
use MuLink\Boerse\Issues;
use MuLink\Boerse\Securities;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;

require_once __DIR__ . '/BoerseCase.php';

/** Emission, Orderbuch, Deckung, Abrechnung, Dividenden, Anleihen, Aufträge aus dem Ausland. */
final class BoerseTest extends BoerseCase
{
    public function testPriceTimePriorityAndPartialFills(): void
    {
        $c = $this->market('0.5');
        $anna = $this->trader($c, 'Anna');
        $bert = $this->trader($c, 'Bert', '1000');
        $cora = $this->trader($c, 'Cora', '1000');
        [, $brau] = $this->listed($c, $anna[0]);
        $fees = $c->account($c->node->entities()->local(self::boerse($c)->venue()->entityId($c->state)));

        $first = self::order($c, $anna, $brau, 'sell', 10, '12.50');
        $second = self::order($c, $anna, $brau, 'sell', 10, '12.00');
        $third = self::order($c, $anna, $brau, 'sell', 10, '12.00');
        self::assertAmount('70', $c->available($anna[2], Securities::asset($brau)));

        // Bester Preis zuerst, bei gleichem Preis der ältere Auftrag, gehandelt wird zum wartenden Preis.
        $buy = self::order($c, $bert, $brau, 'buy', 15, '13');
        self::assertSame('filled', $buy['status']);
        self::assertSame([10, 5, 0], \array_map(static fn (array $o): int => (int)self::boerse($c)->orders()->find($c->state, $o['id'])['filled'], [$second, $third, $first]));
        // 15 × 12,00 = 180,00, Gebühr je Abschluss: 120 × 0,5 % = 0,60 und 60 × 0,5 % = 0,30
        self::assertAmount('819.10', $c->balance($bert[1]));
        self::assertAmount('179.10', $c->balance($anna[1]));
        self::assertAmount('1.80', $c->balance($fees));
        self::assertAmount('15', self::units($c, $bert[2], $brau));

        // Rest ins Buch, dann Ausführung in Teilen, bis das Geld genau verbraucht ist
        $open = self::order($c, $cora, $brau, 'buy', 30, '12.50');
        self::assertSame(['open', 15], [$open['status'], (int)$open['filled']]);
        self::order($c, $bert, $brau, 'sell', 7, '12');
        self::order($c, $bert, $brau, 'sell', 8, null);
        self::assertSame('filled', self::boerse($c)->orders()->find($c->state, $open['id'])['status']);
        self::assertAmount('30', self::units($c, $cora[2], $brau));
        self::assertAmount('0', self::units($c, $bert[2], $brau));
        self::assertAmount('70', self::units($c, $anna[2], $brau));
        self::assertNoHolds($c);
        self::assertBooks($c);

        // Kurse des Tages
        $day = self::boerse($c)->securities()->history($brau)[0];
        self::assertSame(['12', '12.5', '12', '12.5'], [$day['opening'], $day['highest'], $day['lowest'], $day['closing']]);
        self::assertSame(45, (int)$day['volume']);
        self::assertAmount((string)(45000 * 12.5), (string)\Brick\Math\BigDecimal::of(self::boerse($c)->securities()->get($c->state, $brau)['last_price'])->multipliedBy(45000));
    }

    public function testUncoveredOrdersChangeNothing(): void
    {
        $c = $this->market('1');
        $anna = $this->trader($c, 'Anna');
        $bert = $this->trader($c, 'Bert', '100');
        [, $brau] = $this->listed($c, $anna[0]);
        self::order($c, $anna, $brau, 'sell', 20, '10');
        $refused = static function (callable $work, string $code): void {
            try {
                $work();
                self::fail('Ein ungedeckter Auftrag darf nicht angenommen werden.');
            } catch (ProtocolError $e) {
                self::assertSame($code, $e->errorCode);
                self::assertStringContainsString('Nicht gedeckt', $e->getMessage());
            }
        };
        // 10 Stück kosten 100, dazu kommt 1 Gebühr.
        $refused(fn () => self::order($c, $bert, $brau, 'buy', 10, '10'), 'insufficient_funds');
        $refused(fn () => self::order($c, $bert, $brau, 'buy', 10, null), 'insufficient_funds');
        $refused(fn () => self::order($c, $bert, $brau, 'sell', 1, '10'), 'insufficient_stock');
        $refused(fn () => self::order($c, $anna, $brau, 'sell', 81, '10'), 'insufficient_stock');
        self::assertAmount('100', $c->available($bert[1]));
        self::assertAmount('80', $c->available($anna[2], Securities::asset($brau)));
        self::assertCount(0, self::boerse($c)->orders()->list($c->state, [$bert[0]->id]));

        // Ein offener Kauf merkt Geld vor. Ein zweiter kann dasselbe Geld nicht noch einmal ausgeben.
        $open = self::order($c, $bert, $brau, 'buy', 9, '9');
        self::assertAmount('18.19', $c->available($bert[1]));
        $refused(fn () => self::order($c, $bert, $brau, 'buy', 2, '9.5'), 'insufficient_funds');
        self::boerse($c)->orders()->cancel($c->state, Actor::figure($bert[0]), $open['id']);
        self::assertAmount('100', $c->available($bert[1]));
        self::assertSame('filled', self::order($c, $bert, $brau, 'buy', 9, '10')['status']);
        self::assertAmount('9.10', $c->balance($bert[1]));
        self::assertBooks($c);
    }

    public function testRepetitionSelfTradeExpiryAndSuspension(): void
    {
        $c = $this->market();
        $anna = $this->trader($c, 'Anna', '500');
        $bert = $this->trader($c, 'Bert', '500');
        [, $brau] = $this->listed($c, $anna[0]);
        $orders = self::boerse($c)->orders();

        // Dieselbe Kennung handelt nur einmal.
        self::order($c, $anna, $brau, 'sell', 50, '10');
        $id = Codec::uuid();
        self::order($c, $bert, $brau, 'buy', 5, '10', $id);
        self::order($c, $bert, $brau, 'buy', 5, '10', $id);
        self::assertAmount('5', self::units($c, $bert[2], $brau));
        self::assertAmount('450', $c->balance($bert[1]));

        // Niemand handelt mit sich selbst.
        $self = self::order($c, $anna, $brau, 'buy', 5, '10');
        self::assertSame(['cancelled', 0], [$self['status'], (int)$self['filled']]);
        self::assertStringContainsString('eigenen', $self['reason']);

        // Ohne Gegenangebot verfällt ein Auftrag zum besten Preis.
        $none = self::order($c, $bert, $brau, 'sell', 5, null);
        self::assertSame(['cancelled', 0], [$none['status'], (int)$none['filled']]);

        // Ablauf, Aussetzung, gesperrte Konten
        $short = self::order($c, $bert, $brau, 'buy', 5, '9', null, $this->w->clock->now() + 600);
        self::boerse($c)->securities()->suspend($c->state, $brau, true, 'Prüfung');
        try {
            self::order($c, $bert, $brau, 'buy', 1, '10');
            self::fail('Der Handel ist ausgesetzt.');
        } catch (UserError $e) {
            self::assertStringContainsString('ausgesetzt', $e->getMessage());
        }
        $this->w->run(1, 700);
        self::assertSame('expired', $orders->find($c->state, $short['id'])['status']);
        self::boerse($c)->securities()->suspend($c->state, $brau, false);
        $cora = $this->trader($c, 'Cora', '500');
        self::assertSame('filled', self::order($c, $cora, $brau, 'buy', 1, '10')['status']);
        self::assertNoHoldsExcept($c, 1);
        self::assertBooks($c);
    }

    public function testFrozenAccountsLeaveTheBook(): void
    {
        $c = $this->market();
        $anna = $this->trader($c, 'Anna');
        $bert = $this->trader($c, 'Bert', '500');
        $cora = $this->trader($c, 'Cora', '500');
        [, $brau] = $this->listed($c, $anna[0]);
        self::order($c, $anna, $brau, 'sell', 20, '10');
        self::order($c, $bert, $brau, 'buy', 20, '10');
        $frozen = self::order($c, $bert, $brau, 'sell', 5, '8');
        self::order($c, $anna, $brau, 'sell', 5, '9');
        $c->wisim->ledger()->setStatus($c->state, $bert[1]->number, 'frozen');
        $buy = self::order($c, $cora, $brau, 'buy', 5, '10');
        self::assertSame('filled', $buy['status']);
        self::assertSame('cancelled', self::boerse($c)->orders()->find($c->state, $frozen['id'])['status']);
        self::assertAmount('455', $c->balance($cora[1]));
        self::assertNoHolds($c);
        self::assertBooks($c);
    }

    public function testIssueAllotsFairlyAndDividendReachesEveryOwner(): void
    {
        self::assertSame([5, 4, 1], Issues::allot([10, 7, 4], 10));
        self::assertSame([3, 2], Issues::allot([3, 2], 10));

        $c = $this->market();
        $anna = $this->trader($c, 'Anna');
        $bert = $this->trader($c, 'Bert', '1000');
        $cora = $this->trader($c, 'Cora', '1000');
        $company = $c->company('Brauerei Navhafen', $anna[0], true);
        $account = $c->account($company);
        $boerse = self::boerse($c);
        $brau = $boerse->securities()->apply($c->state, Actor::figure($anna[0]), $company, ['kind' => 'share', 'symbol' => 'BRAU', 'name' => 'Brauerei Navhafen']);
        $issue = $boerse->issues()->start($c->state, Actor::figure($anna[0]), $brau, ['id' => Codec::uuid(), 'price' => '5', 'quantity' => 100, 'minimum' => 50, 'closes' => $this->w->clock->now() + 3600, 'account' => $account->number]);
        $subscribe = static fn (array $t, int $n, ?string $id = null) => $boerse->issues()->subscribe($c->state, Actor::figure($t[0]), $issue, ['id' => $id ?? Codec::uuid(), 'client' => $t[0]->id, 'depot' => $t[2]->number, 'account' => $t[1]->number, 'quantity' => $n]);
        $id = Codec::uuid();
        $subscribe($bert, 100, $id);
        $subscribe($bert, 100, $id);
        $subscribe($cora, 60);
        self::assertAmount('500', $c->available($bert[1]));
        try {
            $subscribe($cora, 100);
            $subscribe($cora, 100);
            self::fail('Zeichnungen müssen gedeckt sein.');
        } catch (ProtocolError $e) {
            self::assertSame('insufficient_funds', $e->errorCode);
        }
        $this->w->run(1, 4000);

        // Nachfrage 260 auf 100 Stück: 38, 23, 38 abgerundet, ein übriges Stück geht an die früheste Zeichnung.
        self::assertSame('allotted', $boerse->issues()->get($c->state, $issue)['status']);
        self::assertAmount('39', self::units($c, $bert[2], $brau));
        self::assertAmount('61', self::units($c, $cora[2], $brau));
        self::assertAmount('805', $c->available($bert[1]));
        self::assertAmount('695', $c->available($cora[1]));
        self::assertAmount('500', $c->balance($account));
        self::assertSame(200, (int)$c->wisim->companies()->find($c->state, $company->id)['shares']);
        self::assertNoHolds($c);
        self::assertBooks($c);

        // Dividende: Anna hält 100 Anteile nur im Firmenregister und bekommt trotzdem ihren Teil.
        $dividend = Codec::uuid();
        $declare = static fn (string $per, ?int $due = null, ?string $id = null) => $boerse->distributions()->declare($c->state, Actor::figure($anna[0]), $brau, ['id' => $id ?? Codec::uuid(), 'per' => $per, 'account' => $account->number, 'due' => $due]);
        $declare('0.25', null, $dividend);
        $declare('0.25', null, $dividend);
        self::assertAmount('450', $c->balance($account));
        self::assertAmount('25', $c->balance($anna[1]));
        self::assertAmount('814.75', $c->balance($bert[1]));
        self::assertAmount('710.25', $c->balance($cora[1]));

        // Zu viel versprochen: Sofort geht nicht, ein Termin gerät in Verzug und wird nachgeholt.
        try {
            $declare('5');
            self::fail('Die Dividende ist nicht gedeckt.');
        } catch (UserError $e) {
            self::assertSame('per', $e->field);
        }
        $late = $declare('5', $this->w->clock->now() + 86400);
        $this->w->run(1, 90000);
        self::assertSame('waiting', $boerse->distributions()->get($c->state, $late)['status']);
        self::assertAmount('450', $c->balance($account));
        $c->account($company, '1000');
        $this->w->run(1, 4000);
        self::assertSame('paid', $boerse->distributions()->get($c->state, $late)['status']);
        self::assertAmount('450', $c->balance($account));

        // Die tägliche Ausschüttung der Wirtschaft kennt die Eigentümer hinter der Verwahrung.
        $owners = \array_column($c->wisim->companies()->beneficiaries($c->state, $company->id), 'shares', 'owner_id');
        \ksort($owners);
        $expected = [$anna[0]->id => 100, $bert[0]->id => 39, $cora[0]->id => 61];
        \ksort($expected);
        self::assertSame($expected, $owners);

        // Ende des Handels: Die Anteile stehen wieder im Firmenregister.
        self::order($c, $bert, $brau, 'sell', 5, '9');
        $boerse->securities()->delist($c->state, $brau, Actor::system(), 'Rückzug von der Börse');
        self::assertSame(39, $c->wisim->companies()->sharesOf($c->state, $company->id, $bert[0]->id));
        self::assertSame(0, $c->wisim->companies()->sharesOf($c->state, $company->id, $boerse->venue()->entityId($c->state)));
        self::assertAmount('0', self::units($c, $bert[2], $brau));
        self::assertNoHolds($c);
        self::assertBooks($c);
        self::assertSame([], $this->w->errors);
    }

    public function testFailedIssueReturnsTheMoney(): void
    {
        $c = $this->market();
        $anna = $this->trader($c, 'Anna');
        $bert = $this->trader($c, 'Bert', '1000');
        [$company, $brau] = $this->listed($c, $anna[0]);
        $boerse = self::boerse($c);
        $issue = $boerse->issues()->start($c->state, Actor::figure($anna[0]), $brau, ['id' => Codec::uuid(), 'price' => '5', 'quantity' => 100, 'minimum' => 50, 'closes' => $this->w->clock->now() + 3600, 'account' => $c->account($company)->number]);
        $boerse->issues()->subscribe($c->state, Actor::figure($bert[0]), $issue, ['id' => Codec::uuid(), 'client' => $bert[0]->id, 'depot' => $bert[2]->number, 'account' => $bert[1]->number, 'quantity' => 49]);
        $this->w->run(1, 4000);
        self::assertSame('cancelled', $boerse->issues()->get($c->state, $issue)['status']);
        self::assertAmount('1000', $c->available($bert[1]));
        self::assertSame(100, (int)$c->wisim->companies()->find($c->state, $company->id)['shares']);
        self::assertBooks($c);
    }

    public function testBondPaysInterestAndIsRedeemed(): void
    {
        $c = $this->market();
        $state = $c->node->entities()->local($c->state->entityId());
        $minister = $c->figure('Minister');
        World::office($c->node, $c->state, 'Finanzministerium', 'Minister', $minister, ['*']);
        $treasury = $c->account($state, '100');
        $bert = $this->trader($c, 'Bert', '1000');
        $boerse = self::boerse($c);
        $depth = $c->wisim->depth();
        $today = $depth->day($this->w->clock->now());
        $maturity = $depth->addDays($today, 400);
        $id = $boerse->securities()->apply($c->state, Actor::system(), $state, ['kind' => 'bond', 'symbol' => 'NAV1', 'name' => 'Staatsanleihe', 'nominal' => '100', 'coupon' => '6', 'months' => 6, 'maturity' => $maturity, 'account' => $treasury->number]);
        $issue = $boerse->issues()->start($c->state, Actor::system(), $id, ['id' => Codec::uuid(), 'price' => '99', 'quantity' => 10, 'minimum' => 0, 'closes' => $this->w->clock->now() + 60, 'account' => $treasury->number]);
        $boerse->issues()->subscribe($c->state, Actor::figure($bert[0]), $issue, ['id' => Codec::uuid(), 'client' => $bert[0]->id, 'depot' => $bert[2]->number, 'account' => $bert[1]->number, 'quantity' => 10]);
        $this->w->run(1, 120);
        self::assertAmount('10', $c->balance($bert[1]));
        self::assertAmount('1090', $c->balance($treasury));

        // Zwei volle Halbjahre zu 3 je Stück, der Rest nach Tagen.
        $this->w->run(1, 370 * 86400);
        self::assertAmount('70', $c->balance($bert[1]));
        self::assertAmount('1030', $c->balance($treasury));
        $rest = $boerse->securities()->get($c->state, $id);
        self::assertSame($maturity, $rest['next_coupon']);
        $days = (new \DateTimeImmutable($rest['coupon_from']))->diff(new \DateTimeImmutable($maturity))->days;
        $last = \MuLink\Boerse\Distributions::couponPerUnit($rest);
        self::assertGreaterThan(0.4, (float)$last);
        self::assertLessThan(0.8, (float)$last, "{$days} Tage");

        // Am Ende reicht das Geld erst nicht. Gezahlt wird ganz oder gar nicht.
        $c->wisim->ledger()->transfer($c->state, 'test:weg', $treasury->number, $bert[1]->number, $c->asset(), '100');
        $this->w->run(2, 31 * 86400);
        self::assertAmount('10', self::units($c, $bert[2], $id));
        self::assertNotNull(\array_search('waiting', \array_column($boerse->distributions()->ofSecurity($c->state, $id), 'status'), true));
        $c->account($state, '200');
        $this->w->run(2, 4000);
        self::assertSame('ended', $boerse->securities()->get($c->state, $id)['status']);
        self::assertAmount('0', self::units($c, $bert[2], $id));
        $total = \MuLink\Bank\Num::of($last)->multipliedBy(10)->toScale(2, \Brick\Math\RoundingMode::HALF_UP);
        self::assertAmount((string)$total->plus(1170), $c->balance($bert[1]));
        self::assertNoHolds($c);
        self::assertBooks($c);
        self::assertSame([], $this->w->errors);
    }

    /** Ein Anleger aus einem anderen Staat handelt über den Vorgang, auch bei gestörter Verbindung. */
    public function testOrdersFromAbroad(): void
    {
        $c = $this->market('1');
        $s = $this->country('Sorben', 'manual');
        $s->node->modules()->setActive($s->state, 'boerse', true);
        $this->connect($c, $s);
        $anna = $this->trader($c, 'Anna');
        [, $brau] = $this->listed($c, $anna[0]);
        self::order($c, $anna, $brau, 'sell', 10, '10');
        $milan = $s->figure('Milan');
        $guest = $c->node->entities()->resolve('milan@sorben.example');
        $cash = $c->wisim->banks()->openAccount($c->state, $c->bank()->id, $guest);
        $c->wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $cash->number, '500', 'Startgeld');
        $depot = $c->wisim->banks()->openAccount($c->state, $c->bank()->id, $guest, 'depot');

        // Eine Zulassung erscheint sofort, die erste Kursliste erst nach dem Handelstag.
        $this->w->run(2, 5);
        $markets = self::boerse($s)->abroad()->markets($s->state);
        self::assertSame(['BRAU', ['code' => 'NAD', 'issuer' => $c->id]], [$markets[$c->id]['securities'][0]['symbol'], $markets[$c->id]['currency']]);
        $this->w->run(2, 86400);
        $markets = self::boerse($s)->abroad()->markets($s->state);
        self::assertSame('BRAU', $markets[$c->id]['securities'][0]['symbol']);
        $exchange = $markets[$c->id]['exchange']['id'];
        $s->node->entities()->resolve($markets[$c->id]['exchange']['address']);

        $open = fn (array $data): string => $s->node->cases()->open($s->state, Actor::figure($milan), 'securities.order', $milan->id, ['exchange' => [$exchange]], $data + ['symbol' => 'BRAU', 'account' => $cash->formatted(), 'depot' => $depot->formatted()])->id;
        $this->w->network->loseResponses['navaria.example'] = 2;
        $id = $open(['side' => 'buy', 'quantity' => 15, 'limit' => ['amount' => '10', 'currency' => 'NAD', 'issuer' => $c->id]]);
        $this->w->run(4, 300);
        $case = $s->case($id);
        self::assertSame(['working', 10], [$case->status, (int)$case->value('filled')]);
        self::assertSame('1.00', $case->value('executions')[0]['fee']['amount']);
        self::assertAmount('10', self::units($c, $depot, $brau));
        self::assertAmount('399', $c->balance($cash));
        self::assertAmount('348.50', $c->available($cash));

        self::order($c, $anna, $brau, 'sell', 2, '9');
        $this->w->run(3, 300);
        self::assertSame(12, (int)$s->case($id)->value('filled'));
        $s->node->cases()->act($s->state, $id, Actor::figure($milan), $milan->id, 'requestCancel');
        $this->w->run(3, 300);
        self::assertSame('cancelled', $s->case($id)->status);
        self::assertAmount('378.80', $c->available($cash));

        // Nicht gedeckt: Die Börse lehnt ab, mit Begründung, und bucht nichts.
        $refused = $open(['side' => 'sell', 'quantity' => 13, 'limit' => ['amount' => '10', 'currency' => 'NAD', 'issuer' => $c->id]]);
        $this->w->run(3, 300);
        self::assertSame('refused', $s->case($refused)->status);
        self::assertStringContainsString('Nicht gedeckt', (string)$s->case($refused)->value('reason'));
        self::assertAmount('12', self::units($c, $depot, $brau));
        self::assertBooks($c);
        self::assertSame([], $this->w->errors);
    }

    /** Viele kleine Ausführungen passen nicht in eine Meldung. Trotzdem erfährt der Auftraggeber von jeder. */
    public function testManyExecutionsAndLateCancellationAbroad(): void
    {
        $c = $this->market();
        $s = $this->country('Sorben', 'manual');
        $s->node->modules()->setActive($s->state, 'boerse', true);
        $this->connect($c, $s);
        $anna = $this->trader($c, 'Anna');
        [$company, $brau] = $this->listed($c, $anna[0]);
        foreach (['Bert' => 100, 'Cora' => 100, 'Doro' => 5] as $name => $units) {
            $seller = $this->trader($c, $name);
            $c->wisim->companies()->issueShares($c->state, $company->id, $seller[0]->id, $units, 'mehr-' . $name, 'Kapitalerhöhung', 'Test');
            self::boerse($c)->depots()->deposit($c->state, Actor::figure($seller[0]), $brau, $seller[2]->number, $units, Codec::uuid());
            for ($i = 0; $i < $units; $i++) {
                self::order($c, $seller, $brau, 'sell', 1, '1');
            }
        }
        $milan = $s->figure('Milan');
        $guest = $c->node->entities()->resolve('milan@sorben.example');
        $cash = $c->wisim->banks()->openAccount($c->state, $c->bank()->id, $guest);
        $c->wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $cash->number, '500', 'Startgeld');
        $depot = $c->wisim->banks()->openAccount($c->state, $c->bank()->id, $guest, 'depot');
        $venue = self::boerse($c)->venue()->entityId($c->state);
        $s->node->entities()->resolve($c->node->entities()->local($venue)->address);
        $open = fn (int $quantity): string => $s->node->cases()->open($s->state, Actor::figure($milan), 'securities.order', $milan->id, ['exchange' => [$venue]], [
            'symbol' => 'BRAU', 'account' => $cash->formatted(), 'depot' => $depot->formatted(), 'side' => 'buy', 'quantity' => $quantity, 'limit' => ['amount' => '1', 'currency' => 'NAD', 'issuer' => $c->id],
        ])->id;
        $id = $open(205);
        $this->w->run(4, 300);
        self::assertSame(['filled', 205], [$s->case($id)->status, (int)$s->case($id)->value('filled')]);
        $seen = [];
        foreach ($s->node->cases()->entries($s->state, $id) as $entry) {
            $seen += \array_column($entry['data']['executions'] ?? [], 'quantity', 'id');
        }
        self::assertSame([205, 205], [\count($seen), \array_sum($seen)]);

        // Der Auftrag fehlt im Orderbuch, als stünde nach einer Störung nur der Vorgang da. Eine Streichung legt ihn nicht erst an.
        $late = $open(5);
        $this->w->run(2, 300);
        self::assertSame('working', $s->case($late)->status);
        $lost = $open(3);
        self::assertSame(1, $c->node->db->run("DELETE FROM {job} WHERE kind = 'wisim' AND payload LIKE '%{$lost}%'"));
        $s->node->cases()->act($s->state, $lost, Actor::figure($milan), $milan->id, 'requestCancel');
        $this->w->run(3, 300);
        self::assertSame(['cancelled', 0], [$s->case($lost)->status, (int)$s->case($lost)->value('filled')]);
        self::assertNull(self::boerse($c)->orders()->find($c->state, Abroad::orderId($lost)));
        self::assertSame('working', $s->case($late)->status);
        self::assertNoHoldsExcept($c, 1);
        self::assertBooks($c);
        self::assertSame([], $this->w->errors);
    }

    /** Ein Preis in einer fremden Währung ist kein Preis in der Handelswährung. */
    public function testOrdersInAnotherCurrencyAreRefused(): void
    {
        $c = $this->market();
        $this->listed($c, $c->figure('Clara'));
        $milan = $c->figure('Milan');
        $c->account($milan, '1000');
        self::boerse($c)->depots()->open($c->state, $milan);
        $app = $c->app($milan, ['*']);
        $order = static fn (array $price): array => $app('POST', 'boerse/orders', ['security' => 'BRAU', 'side' => 'buy', 'quantity' => 5, 'price' => $price]);
        foreach ([['amount' => '100', 'currency' => 'YEN', 'issuer' => $c->id], ['amount' => '100', 'currency' => 'NAD', 'issuer' => 'mn_' . \str_repeat('a', 32)]] as $price) {
            $answer = $order($price);
            self::assertGreaterThanOrEqual(400, $answer['status']);
            self::assertStringContainsString('Diese Börse handelt in NAD', \json_encode($answer, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        }
        self::assertLessThan(300, $order($c->money('100'))['status']);
        self::assertLessThan(300, $order(['amount' => '90'])['status']);
        self::assertBooks($c);
    }
}
