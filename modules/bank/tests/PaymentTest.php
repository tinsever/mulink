<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;

require_once __DIR__ . '/BankCase.php';

/** Zahlungen zwischen Staaten, auch bei schlechter Verbindung. */
final class PaymentTest extends BankCase
{
    private Country $na;

    private Country $so;

    private Entity $clara;

    private Entity $milan;

    private Account $from;

    private Account $to;

    private function twoBanks(): void
    {
        $this->na = $this->country('Navaria', 'builtin', 'MAR');
        $this->so = $this->country('Sorben', 'builtin', 'TAL');
        $this->connect($this->na, $this->so);
        $this->clara = $this->na->figure('Clara');
        $this->milan = $this->so->figure('Milan');
        $this->from = $this->na->account($this->clara, '1000');
        $this->to = $this->so->account($this->milan);
        // Wer eine Überweisung ausfüllt, hat Empfänger und Bank schon nachgeschlagen.
        $this->na->node->entities()->resolve($this->milan->address);
        $this->na->node->entities()->resolve($this->so->bank()->address);
    }

    /** @param array<string, mixed> $change */
    private function pay(string $amount, array $change = []): ?CaseFile
    {
        return $this->na->module->payments()->transfer($this->na->state, Country::actor($this->clara), $change + [
            'from' => $this->from->number, 'amount' => $amount, 'asset' => $this->na->asset(), 'to' => $this->to->number, 'purpose' => 'Für das Fest', 'bank' => $this->so->bank()->id, 'payee' => $this->milan->id,
        ]);
    }

    /** Beide Bücher stimmen, sind gespiegelt und halten nichts mehr fest. */
    private function assertClean(string $left, string $arrived): void
    {
        $mar = $this->na->asset();
        self::assertAmount($left, $this->na->balance($this->from), 'Konto des Zahlers');
        self::assertAmount($left, $this->na->available($this->from), 'Verfügbar beim Zahler');
        self::assertAmount($arrived, $this->so->balance($this->to, $mar), 'Konto des Empfängers');
        self::assertMirrored($this->na, $this->na->bank()->id, $this->so, $this->so->bank()->id, $mar);
        self::assertSound($this->na, $this->so);
        self::assertNoHolds($this->na, $this->so);
    }

    public function testMoneyIsHeldThenBookedOnBothSides(): void
    {
        $this->twoBanks();
        $this->so->isDown(true);
        $case = $this->pay('250');
        self::assertNotNull($case->pending);
        self::assertSame('1000', $this->na->balance($this->from), 'Vor der Gutschrift wird nichts gebucht.');
        self::assertSame('750', $this->na->available($this->from));
        $this->w->run(2);
        self::assertSame('750', $this->na->available($this->from));
        $this->so->isDown(false);
        $this->w->run(4, 600);
        self::assertSame('completed', $this->na->case($case->id)->status);
        $this->assertSameCase($case->id, $this->na, $this->so);
        $this->assertClean('750', '250');
        foreach ([[$this->na, $this->from, 'Milan'], [$this->so, $this->to, 'Clara']] as [$c, $account, $other]) {
            self::assertSame($other, $c->module->payments()->counterparties($c->state, $c->module->ledger()->statement($c->state, $account->number))[0], 'Der Auszug nennt die andere Seite.');
        }
    }

    public function testLostResponsesAndRepeatedDeliveryBookOnce(): void
    {
        $this->twoBanks();
        $this->w->network->recorded = [];
        // Jede Seite verliert mehrmals die Antwort, obwohl die andere die Nachricht schon verarbeitet hat.
        $this->w->network->loseResponses = ['sorben.example' => 2, 'navaria.example' => 2];
        $step = '8f14e45f-ceea-467f-a1d2-0f1a3b5c7d9e';
        $case = $this->pay('250', ['step' => $step]);
        self::assertSame($case->id, $this->pay('250', ['step' => $step])->id, 'Derselbe Auftrag zählt nur einmal.');
        $this->w->run(8, 900);
        self::assertSame('completed', $this->na->case($case->id)->status);
        $this->assertClean('750', '250');

        // Alle Nachrichten kommen noch zweimal an, auch in umgekehrter Reihenfolge.
        $recorded = $this->w->network->recorded;
        foreach ([...$recorded, ...\array_reverse($recorded)] as [$url, $body, $host]) {
            if (\str_contains($url, '/inbox')) {
                self::assertContains($this->w->network->route($host, 'POST', $url, $body, [])->status, [200, 409, 401, 403]);
            }
        }
        $this->w->run(4, 60);
        $this->assertClean('750', '250');
        $this->assertSameCase($case->id, $this->na, $this->so);
        self::assertCount(1, $this->so->cases('payment.transfer'));
    }

    public function testOutageBetweenAcceptanceAndCredit(): void
    {
        $this->twoBanks();
        $case = null;
        // Die Bank des Empfängers nimmt den Auftrag an, dann fällt der Zahlerstaat aus.
        $this->w->network->loseResponses = ['sorben.example' => 1];
        $case = $this->pay('100');
        $this->na->isDown(true);
        $this->so->node->run();
        $this->so->node->run();
        self::assertSame('completed', $this->so->case($case->id)->status);
        self::assertSame('100', $this->so->balance($this->to, $this->na->asset()));
        self::assertSame('900', $this->na->available($this->from), 'Der Zahler weiß noch nichts, sein Geld bleibt vorgemerkt.');
        $this->na->isDown(false);
        $this->w->run(5, 900);
        $this->assertSameCase($case->id, $this->na, $this->so);
        $this->assertClean('900', '100');
    }

    public function testClearRefusalsReleaseTheMoney(): void
    {
        $this->twoBanks();
        $otto = $this->so->figure('Otto');
        $wrong = \MuLink\Bank\Ledger::number('ZENT', '00000001');
        $cases = [
            'gibt es kein Konto' => ['to' => $wrong],
            'gehört nicht zu Otto' => ['payee' => $otto->id],
        ];
        foreach ($cases as $message => $change) {
            $case = $this->pay('10', $change);
            $this->w->run(2);
            $case = $this->na->case($case->id);
            self::assertSame('_rejected', $case->status);
            self::assertStringContainsString($message, (string)$case->value('_error'));
            $this->assertClean('1000', '0');
        }
        $this->so->module->currencies()->learn($this->so->state, $this->na->asset());
        $this->so->module->currencies()->setAccepted($this->so->state, $this->na->asset(), false);
        $case = $this->pay('10');
        $this->w->run(2);
        self::assertStringContainsString('nimmt MAR nicht an', (string)$this->na->case($case->id)->value('_error'));
        $this->assertClean('1000', '0');

        // Zu wenig Geld und falsche Eingaben scheitern schon beim Absenden.
        foreach (['reicht nicht' => ['amount' => '1000.01'], 'Nachkommastellen' => ['amount' => '1.005'], 'größer als null' => ['amount' => '0']] as $message => $change) {
            try {
                $this->pay('1', $change);
                self::fail($message);
            } catch (UserError | \MuLink\Support\ProtocolError $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->assertClean('1000', '0');
    }

    public function testClearingLimitAndSettlement(): void
    {
        $this->twoBanks();
        $mar = $this->na->asset();
        $clearing = $this->so->module->banks()->clearing($this->so->state, $this->so->bank()->id, $this->na->bank()->id);
        $this->so->module->ledger()->setLimit($this->so->state, $clearing->number, '300');
        $this->pay('200');
        $this->w->run(3);
        $case = $this->pay('150');
        $this->w->run(3);
        self::assertStringContainsString('Verrechnungslimit', (string)$this->na->case($case->id)->value('_error'));
        $this->assertClean('800', '200');

        // Die Zentralbanken gleichen über ihre Seiten aus, danach ist wieder Platz.
        $head = $this->na->figure('Nora');
        $boss = $this->so->figure('Sina');
        foreach ([[$this->na, $head], [$this->so, $boss]] as [$c, $person]) {
            $position = $c->node->authority()->createPosition($c->state, $c->bank(), 'Bankleitung', ['*']);
            $c->node->authority()->appoint($c->state, $position, $person, Actor::system());
        }
        $nora = $this->na->browser('Nora');
        $nora->get('bank/banken/' . $this->na->bank()->id);
        self::assertStringContainsString('200,00 MAR', $nora->html);
        self::assertStringContainsString('schulden wir', $nora->html);
        $nora->follow('#/ausgleich#');
        $nora->submit('Ausgleich vorschlagen', ['amount' => '180', 'method' => 'reserve']);
        self::assertStringContainsString('Der Vorschlag liegt bei der Partnerbank', $nora->html);
        $this->w->run(2);
        $settlement = $this->na->cases('payment.settlement')[0];
        $sina = $this->so->browser('Sina');
        $sina->get('bank/banken/' . $this->so->bank()->id);
        self::assertStringContainsString('bekommen wir', $sina->html);
        $sina->get('vorgaenge/' . $settlement->id);
        $sina->submit('Ausgleich bestätigen');
        $this->w->run(2);
        self::assertSame('settled', $this->na->case($settlement->id)->status);
        self::assertAmount('20', $this->na->module->payments()->positions($this->na->state, $this->na->bank()->id)[0]['owed']);
        self::assertAmount('-20', $this->so->module->payments()->positions($this->so->state, $this->so->bank()->id)[0]['owed']);
        $this->assertClean('800', '200');
        $this->pay('150');
        $this->w->run(3);
        $this->assertClean('650', '350');

        // Mehr als die Schuld lässt sich nicht ausgleichen, auch nicht in zwei gleichzeitigen Vorschlägen.
        $propose = fn (string $amount): CaseFile => $this->na->node->cases()->open($this->na->state, Country::actor($head), 'payment.settlement', $this->na->bank()->id, ['debtorBank' => [$this->na->bank()->id], 'creditorBank' => [$this->so->bank()->id]], ['amount' => Money::of($mar, $amount), 'method' => 'waiver']);
        $propose('100');
        $this->expectException(UserError::class);
        $propose('100');
    }

    public function testForeignCustomerOpensAndUsesAnAccount(): void
    {
        $this->twoBanks();
        $browser = $this->na->browser('Clara');
        $browser->get('bank/konten/neu');
        $browser->follow('#^vorgaenge/neu/bank.account#');
        $browser->submit('Absenden', ['party_bank' => $this->so->bank()->address, 'currency' => 'TAL', 'purpose' => 'Reisekasse']);
        self::assertSame(200, $browser->page->status, \strip_tags($browser->html));
        $this->w->run(3);
        $case = $this->na->cases('bank.account')[0];
        self::assertSame('active', $case->status);
        $number = (string)$case->value('accountNumber');
        $account = $this->so->module->ledger()->find($this->so->state, $number);
        self::assertSame($this->clara->id, $account->holderId);
        $this->so->module->currencies()->issue($this->so->state, Actor::system(), $this->so->asset(), $account->number, '80', 'Test');

        // Vom Auslandskonto an Milan im selben Staat: Die Bank führt das Protokoll und bucht intern.
        $browser->get('bank/ueberweisung');
        $browser->submit('Überweisen', [
            'from' => $this->so->bank()->id . '|' . $number, 'amount' => ['amount' => '30', 'unit' => $this->so->asset()], 'to' => $this->to->formatted(), 'purpose' => 'Miete', 'payee' => $this->milan->address, 'bank' => $this->so->bank()->address,
        ]);
        self::assertSame(200, $browser->page->status, \strip_tags($browser->html));
        $this->w->run(3);
        self::assertSame('50', $this->so->balance($account));
        self::assertSame('30', $this->so->balance($this->to));

        // Zurück ins eigene Land: Zuerst gibt die fremde Bank frei, dann schreibt die eigene gut.
        $browser->get('bank/ueberweisung');
        $browser->submit('Überweisen', [
            'from' => $this->so->bank()->id . '|' . $number, 'amount' => ['amount' => '20', 'unit' => $this->so->asset()], 'to' => $this->from->formatted(), 'purpose' => 'Rest', 'payee' => $this->clara->address, 'bank' => $this->na->bank()->address,
        ]);
        $this->w->run(5);
        self::assertSame('30', $this->so->balance($account));
        self::assertSame('20', $this->na->balance($this->from, $this->so->asset()));

        // Kontoauszug auf Anfrage, danach Schließung erst mit leerem Konto.
        $browser->get('vorgaenge/' . $case->id);
        $browser->submit('Kontoauszug anfordern');
        $this->w->run(3);
        $case = $this->na->case($case->id);
        self::assertAmount('30', $case->value('balances')[0]['closing']);
        self::assertCount(3, $case->value('entries'));
        $browser->get('bank/konten');
        self::assertStringContainsString('30,00 TAL', $browser->html);
        $browser->get('vorgaenge/' . $case->id);
        $browser->submit('Konto schließen');
        $this->w->run(2);
        self::assertSame('active', $this->na->case($case->id)->status);
        $this->so->module->ledger()->transfer($this->so->state, 'leeren', $account->number, $this->to->number, $this->so->asset(), '30');
        $browser->get('vorgaenge/' . $case->id);
        $browser->submit('Konto schließen');
        $this->w->run(2);
        self::assertSame('closed', $this->na->case($case->id)->status);
        self::assertSame('closed', $this->so->module->ledger()->get($this->so->state, $number)->status);
        self::assertMirrored($this->na, $this->na->bank()->id, $this->so, $this->so->bank()->id, $this->so->asset());
        self::assertSound($this->na, $this->so);
        self::assertNoHolds($this->na, $this->so);
        self::assertSame([], $this->w->errors);
    }

    public function testSelfTransfersInOneState(): void
    {
        $this->twoBanks();
        $otto = $this->na->figure('Otto');
        $target = $this->na->account($otto);
        $browser = $this->na->browser('Clara');
        $browser->get('bank/ueberweisung', ['von' => $this->from->number]);
        $browser->submit('Überweisen', ['amount' => ['amount' => '1.250,00', 'unit' => $this->na->asset()], 'to' => $target->formatted(), 'purpose' => 'Miete']);
        self::assertStringContainsString('reicht nicht aus', $browser->html);
        $browser->submit('Überweisen', ['amount' => ['amount' => '125,50', 'unit' => $this->na->asset()]]);
        self::assertStringContainsString('125,50 MAR sind überwiesen', $browser->html);
        self::assertSame('874.5', $this->na->balance($this->from));
        self::assertSame('125.5', $this->na->balance($target));
        self::assertSame([], $this->na->cases('payment.transfer'));

        // Fremde Konten bleiben verschlossen.
        $browser->get('bank/konten/' . $target->number);
        self::assertSame(404, $browser->page->status);
        $this->expectException(UserError::class);
        $this->na->module->payments()->transfer($this->na->state, Country::actor($otto), ['from' => $this->from->number, 'to' => $target->number, 'amount' => '1', 'asset' => $this->na->asset(), 'purpose' => 'Diebstahl']);
    }
}
