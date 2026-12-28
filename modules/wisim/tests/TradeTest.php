<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Num;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\ProtocolError;

require_once __DIR__ . '/EconomyCase.php';

/** Handel zwischen einem von Hand geführten und einem automatisierten Staat. */
final class TradeTest extends EconomyCase
{
    /** Brauerei mit Bestand, Preisliste und Automatik. @param array<string, mixed> $policy @return array{Entity, string} Firma und Ware */
    private function brewery(Country $c, array $policy, string $stock = '1200'): array
    {
        $milan = $c->figure('Milan');
        $brewery = $c->company('Brauerei Sorben', $milan, $c->asset() !== '');
        $beer = $c->wisim->goods()->create($c->state, 'Bier', 'Kiste', 'beverages');
        $c->wisim->stock()->move($c->state, 'anfang', $brewery->id, $beer, $stock, ['text' => 'Anfangsbestand']);
        $c->wisim->market()->save($c->state, $brewery->id, $beer, ['price' => '12.40', 'asset' => $c->asset(), 'export' => true, 'active' => true]);
        $c->wisim->companies()->setPolicy($c->state, $brewery->id, $policy + ['acceptOrders' => true, 'acceptMax' => '50000', 'requireStock' => true, 'invoice' => true]);
        $this->w->run();

        return [$brewery, $beer];
    }

    public function testManualStateBuysBeerFromAutomaticBrewery(): void
    {
        $na = $this->country('Navaria', 'manual');
        $so = $this->country('Sorben', 'full', 'TAL');
        $this->connect($na, $so);
        [$brewery, $beer] = $this->brewery($so, ['shipWhen' => 'paid', 'acceptReports' => true, 'acceptReportsMax' => '10000']);
        $clara = $na->figure('Clara');

        // Clara bestellt über die Marktseite, ohne eigenes Konto und ohne Lager.
        $browser = $na->browser('Clara');
        $browser->get('wirtschaft/markt');
        self::assertStringContainsString('Bier', $browser->html);
        self::assertStringContainsString('12,40 TAL', $browser->html);
        $browser->follow('#^wirtschaft/markt/.+#');
        $browser->submit('Verbindlich bestellen', ['quantity' => '500']);
        self::assertStringContainsString('Die Bestellung ist beim Verkäufer', $browser->html);
        $this->w->run();

        // Die Brauerei hat bestätigt, reserviert und berechnet.
        $order = $na->cases('trade.order')[0];
        self::assertSame('confirmed', $order->status);
        self::assertAmount('6200', $order->value('netTotal')['amount']);
        self::assertSame('500', $so->wisim->stock()->level($so->state, $brewery->id, $beer)['reserved']);
        $invoice = $na->cases('trade.invoice')[0];
        self::assertSame('issued', $invoice->status);
        self::assertSame($order->id, $invoice->value('order'));
        self::assertAmount('6200', $invoice->value('total')['amount']);

        // Bezahlt wird von Hand. Die Brauerei glaubt der Meldung bis zur eingestellten Grenze und versendet.
        $browser->get('wirtschaft/bestellungen/' . $order->id);
        self::assertStringContainsString((string)$invoice->value('number'), $browser->html);
        $browser->follow('#^wirtschaft/rechnungen/#');
        $browser->submit('Zahlung melden', ['method' => 'cash', 'paymentNote' => 'Im Forum übergeben']);
        self::assertStringContainsString('Die Zahlung ist gemeldet', $browser->html);
        $this->w->run();
        self::assertSame('paid', $na->case($invoice->id)->status);
        self::assertSame('in_delivery', $na->case($order->id)->status);
        self::assertSame('700', $so->stock($brewery, $beer));

        // Der Eingang wird auf der Bestellseite bestätigt.
        $browser->get('wirtschaft/bestellungen/' . $order->id);
        $browser->submit('Eingang bestätigen');
        $this->w->run(2);
        $this->w->run(2, 4 * 86400);
        foreach ([$na, $so] as $side) {
            $case = $side->case($order->id);
            self::assertSame('completed', $case->status);
            $line = $side->wisim->trade()->lines($side->state, $case);
            self::assertSame('500', Num::plain(\reset($line)['received']));
            self::assertSame('500', Num::plain(\reset($line)['shipped']));
        }
        $this->assertSameCase($order->id, $na, $so);
        $this->assertSameCase($invoice->id, $na, $so);
        self::assertSame([], $na->node->db->all('SELECT * FROM {bank_entry}'), 'Ohne Konten entsteht keine Buchung.');
        self::assertSame([], $na->node->db->all('SELECT * FROM {wisim_movement}'), 'Ohne Lager entsteht keine Bewegung.');
        self::assertSound($so);
        self::assertNoHolds($so);
        self::assertSame([], $so->node->db->all('SELECT * FROM {wisim_reservation}'));
    }

    /** Navaria kennt noch keine einzige Währung. Trotzdem darf aus 30 TAL von Sorben kein eigener TAL werden. */
    public function testFirstForeignInvoiceKeepsItsCurrencyAndRefusalsAreShown(): void
    {
        $na = $this->country('Navaria', 'manual');
        $so = $this->country('Sorben', 'accounts', 'TAL');
        $this->connect($na, $so);
        $na->node->db->run('DELETE FROM {bank_currency}');
        $clara = $na->figure('Clara');
        $milan = $so->figure('Milan');
        $invoice = $so->node->cases()->open($so->state, Country::actor($milan), 'trade.invoice', $milan->id, ['recipient' => [$clara->id]], [
            'items' => [['name' => 'Fass', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => ['amount' => '30', 'currency' => 'TAL', 'issuer' => $so->id]]],
        ]);
        $this->w->run();
        self::assertSame([], $na->node->ui()->currencies($na->state));
        $browser = $na->browser('Clara');
        $browser->get('wirtschaft/rechnungen/' . $invoice->id);
        self::assertStringContainsString('<option value="TAL@' . $so->id . '" selected>TAL (Sorben)</option>', $browser->html);

        // Lehnt der Aussteller sofort ab, steht der Grund da und die Eingaben bleiben erhalten.
        $refuse = true;
        $so->node->cases()->guard('trade.invoice', static function () use (&$refuse): void {
            if ($refuse) {
                throw new ProtocolError('rejected_by_policy', 'Heute nimmt niemand Meldungen an.');
            }
        });
        $browser->submit('Zahlung melden', ['method' => 'cash', 'paymentNote' => 'Im Hafen übergeben']);
        self::assertSame(422, $browser->page?->status);
        self::assertStringContainsString('Heute nimmt niemand Meldungen an.', $browser->html);
        self::assertStringContainsString('Im Hafen übergeben', $browser->html);
        self::assertStringNotContainsString('Die Zahlung ist gemeldet', $browser->html);
        self::assertSame(['issued', null], [$na->case($invoice->id)->status, $na->case($invoice->id)->pending]);
        $refuse = false;
        $browser->submit('Zahlung melden', ['method' => 'cash']);
        self::assertStringContainsString('Die Zahlung ist gemeldet', $browser->html);
        self::assertSame('reported', $so->case($invoice->id)->status);
        self::assertSame($so->id, $so->case($invoice->id)->value('paidAmount')['issuer']);
    }

    public function testBothSidesWithAccounts(): void
    {
        $na = $this->country('Navaria', 'stock', 'MAR');
        $so = $this->country('Sorben', 'full', 'TAL');
        $this->connect($na, $so);
        [$brewery, $beer] = $this->brewery($so, ['shipWhen' => 'paid']);
        $clara = $na->figure('Clara');
        $shop = $na->company('Kaufhaus Navaria', $clara, true);
        $account = $na->account($shop, '10000');
        $na->wisim->currencies()->configurePair($na->state, $na->asset(), $so->asset(), 'fixed', '1');
        $na->wisim->currencies()->setRate($na->state, $na->asset(), $so->asset(), '2', 'central_bank');
        $na->wisim->customs()->setRule($na->state, 'import', 'beverages', '', '10');
        $this->w->run();

        $browser = $na->browser('Clara');
        $browser->get('wirtschaft/markt');
        $browser->follow('#^wirtschaft/markt/.+#');
        self::assertStringContainsString('Einfuhrzoll von 10 %', $browser->html);
        $browser->submit('Verbindlich bestellen', ['quantity' => '500', 'buyer' => $shop->id]);
        $this->w->run();
        $order = $na->cases('trade.order')[0];
        $invoice = $na->cases('trade.invoice')[0];
        self::assertSame('issued', $invoice->status, $na->case($order->id)->status);
        $browser->get('wirtschaft/rechnungen/' . $invoice->id);
        $browser->submit('6.200,00 TAL (3.131,00 MAR von deinem Konto) überweisen');
        self::assertStringContainsString('Die Zahlung ist beauftragt', $browser->html);
        $this->w->run(4);

        // 6200 TAL kosten bei Kurs 2 und einem Prozent Aufschlag 3131 MAR.
        $payment = $na->cases('payment.transfer')[0];
        self::assertSame('completed', $payment->status, (string)$payment->value('reason', ''));
        self::assertSame($invoice->id, $payment->value('invoice'));
        self::assertSame('paid', $na->case($invoice->id)->status);
        self::assertAmount('6869', $na->balance($account));
        self::assertAmount('6200', $so->balance($so->wisim->ledger()->primary($so->state, $brewery->id)));
        self::assertMirrored($na, $na->bank()->id, $so, $so->bank()->id, $so->asset());

        // Versandt ist automatisch, beim Eingang wächst das Lager und der Zoll wird abgebucht.
        self::assertSame('in_delivery', $na->case($order->id)->status);
        $browser->get('wirtschaft/bestellungen/' . $order->id);
        $browser->submit('Eingang bestätigen', ['q1' => '498', 'receiptNote' => 'Zwei Kisten zerbrochen']);
        $this->w->run(2);
        $good = $na->wisim->goods()->all($na->state)[0];
        self::assertSame($so->id, $good['origin']);
        self::assertSame('498', $na->stock($shop, $good['id']));
        // Die zwei fehlenden Kisten schickt die Brauerei von selbst nach.
        self::assertSame('698', $so->stock($brewery, $beer));
        $line = $so->wisim->trade()->lines($so->state, $so->case($order->id));
        self::assertSame('498', Num::plain(\reset($line)['received']));
        self::assertSame('2', Num::plain(\reset($line)['transit']));
        $levy = $na->wisim->customs()->levies($na->state, ['kind' => 'import']);
        self::assertCount(1, $levy);
        // 498 Kisten zu 12,40 TAL sind 6175,20 TAL oder 3087,60 MAR, davon 10 Prozent.
        self::assertAmount('308.76', $levy[0]['amount']);
        self::assertSame('paid', $levy[0]['status']);
        $browser->get('wirtschaft/bestellungen/' . $order->id);
        $browser->submit('Eingang bestätigen');
        $this->w->run(2, 4 * 86400);
        self::assertSame('500', $na->stock($shop, $good['id']));
        self::assertSame('completed', $so->case($order->id)->status);
        self::assertSound($na, $so);
        self::assertNoHolds($na, $so);
        $this->assertSameCase($order->id, $na, $so);
        $this->assertSameCase($payment->id, $na, $so);
        self::assertSame([], $this->w->errors);
    }

    public function testPartialDeliveriesClaimAndReplacement(): void
    {
        $na = $this->country('Navaria', 'stock', 'MAR');
        $so = $this->country('Sorben', 'stock', 'TAL');
        $this->connect($na, $so);
        [$brewery, $beer] = $this->brewery($so, [], '100');
        $clara = $na->figure('Clara');
        $buyer = $na->browser('Clara');
        $seller = $so->browser('Milan');
        $buyer->get('wirtschaft/markt');
        $buyer->follow('#^wirtschaft/markt/.+#');
        $buyer->submit('Verbindlich bestellen', ['quantity' => '60']);
        $this->w->run();
        $id = $na->cases('trade.order')[0]->id;
        self::assertSame('submitted', $na->case($id)->status);

        // Ohne Automatik arbeitet der Verkäufer die Bestellung auf seiner Seite ab, in zwei Lieferungen.
        $seller->get('wirtschaft/bestellungen');
        self::assertStringContainsString('Clara', $seller->html);
        $seller->get('wirtschaft/bestellungen/' . $id);
        $seller->submit('Bestellung bestätigen');
        $this->w->run();
        self::assertSame('60', $so->wisim->stock()->level($so->state, $brewery->id, $beer)['reserved']);
        $seller->get('wirtschaft/bestellungen/' . $id);
        $seller->submit('Versand melden', ['q1' => '45', 'carrier' => 'Fähre Nordwind']);
        self::assertStringContainsString('LS-00001', $seller->html);
        $seller->submit('Versand melden', ['q1' => '20']);
        self::assertStringContainsString('15', $seller->page->flash['text'] ?? $seller->html, 'Mehr als bestellt geht nicht.');
        $seller->get('wirtschaft/bestellungen/' . $id);
        $seller->submit('Versand melden');
        $this->w->run();
        self::assertSame('40', $so->stock($brewery, $beer));

        $buyer->get('wirtschaft/bestellungen/' . $id);
        $buyer->submit('Eingang bestätigen');
        $this->w->run();
        $buyer->get('wirtschaft/bestellungen/' . $id);
        $buyer->submit('Eingang bestätigen');
        $this->w->run();
        $good = $na->wisim->goods()->all($na->state)[0]['id'];
        self::assertSame('60', $na->stock($clara, $good));

        // Reklamation über 5 Kisten, der Verkäufer sagt Ersatz zu und liefert nach.
        $buyer->get('wirtschaft/bestellungen/' . $id);
        $buyer->submit('Reklamation senden', ['q1' => '5', 'claimReason' => 'Verdorben']);
        $this->w->run();
        self::assertSame('claimed', $so->case($id)->status);
        $seller->get('wirtschaft/bestellungen/' . $id);
        $seller->submit('Antwort senden', ['resolution' => 'replacement']);
        $this->w->run();
        $seller->get('wirtschaft/bestellungen/' . $id);
        $seller->submit('Versand melden');
        $this->w->run();
        $buyer->get('wirtschaft/bestellungen/' . $id);
        $buyer->submit('Eingang bestätigen');
        $this->w->run(2);
        // Die fünf verdorbenen Kisten sind ausgesondert, fünf neue da.
        self::assertSame('60', $na->stock($clara, $good));
        self::assertSame('35', $so->stock($brewery, $beer));
        $this->assertSameCase($id, $na, $so);
        self::assertSame([], $this->w->errors);
    }

    public function testQuoteRefusalAndCancellation(): void
    {
        $na = $this->country('Navaria', 'manual');
        $so = $this->country('Sorben', 'stock', 'TAL');
        $this->connect($na, $so);
        [$brewery, $beer] = $this->brewery($so, []);
        $na->figure('Clara');
        $buyer = $na->browser('Clara');
        $seller = $so->browser('Milan');

        // Freie Anfrage ohne Preis, der Verkäufer macht ein Angebot, der Käufer nimmt an und storniert vor dem Versand.
        $buyer->get('wirtschaft/bestellungen/neu');
        $buyer->submit('Bestellung absenden', ['seller' => $brewery->address, 'items' => [['name' => 'Bier', 'quantity' => '10', 'unit' => 'Kiste', 'category' => 'beverages']]]);
        self::assertSame(200, $buyer->page->status, \strip_tags($buyer->html));
        $this->w->run();
        $id = $na->cases('trade.order')[0]->id;
        $seller->get('wirtschaft/bestellungen/' . $id);
        $seller->submit('Angebot senden', ['p0' => ['amount' => '11,50', 'unit' => $so->asset()]]);
        $this->w->run();
        self::assertSame('quoted', $na->case($id)->status);
        $buyer->get('wirtschaft/bestellungen/' . $id);
        self::assertStringContainsString('115,00 TAL', $buyer->html);
        $buyer->submit('Angebot über 115,00 TAL annehmen');
        $this->w->run();
        self::assertSame('confirmed', $so->case($id)->status);
        $buyer->get('wirtschaft/bestellungen/' . $id);
        $buyer->submit('Stornieren', ['reason' => 'Fest abgesagt']);
        $this->w->run();
        self::assertSame('cancelled', $so->case($id)->status);
        self::assertSame([], $so->node->db->all('SELECT * FROM {wisim_reservation}'));
        $this->assertSameCase($id, $na, $so);
    }

    /** Ausfall und verlorene Antworten in jedem Schritt von der Bestellung bis zum Eingang. */
    public function testOutagesDuringTheWholeTradeCountEverythingOnce(): void
    {
        $na = $this->country('Navaria', 'stock', 'MAR');
        $so = $this->country('Sorben', 'full', 'TAL');
        $this->connect($na, $so);
        [$brewery, $beer] = $this->brewery($so, ['shipWhen' => 'paid']);
        $shop = $na->company('Kaufhaus Navaria', $na->figure('Clara'), true);
        $account = $na->account($shop, '10000');
        $na->wisim->currencies()->configurePair($na->state, $na->asset(), $so->asset(), 'fixed', '0');
        $na->wisim->currencies()->setRate($na->state, $na->asset(), $so->asset(), '1', 'central_bank');
        $this->w->run();
        $na->node->entities()->resolve($brewery->address);
        $network = $this->w->network;
        $network->recorded = [];

        // Die Bestellung kommt an, die Antwort geht verloren.
        $network->loseResponses = ['sorben.example' => 1];
        $order = $na->wisim->market()->order($na->state, Actor::system('Clara'), $shop->id, $na->wisim->market()->listing($na->state, [])[0], '100');
        $network->loseResponses = ['navaria.example' => 3, 'sorben.example' => 1];
        $this->w->run(6, 600);
        self::assertCount(1, $so->cases('trade.order'));
        self::assertSame('confirmed', $na->case($order->id)->status);
        $invoice = $na->cases('trade.invoice');
        self::assertCount(1, $invoice);

        // Während der Zahlung fällt Sorben aus. Das Geld bleibt vorgemerkt.
        $so->isDown(true);
        $na->wisim->invoices()->pay($na->state, Actor::system('Clara'), $invoice[0]->id, $account->number, ['source' => $na->asset()]);
        $this->w->run(2, 60);
        self::assertSame('10000', $na->balance($account));
        self::assertAmount('8760', $na->available($account));
        // Nach dem Eingang der Zahlung versendet die Brauerei, aber jetzt ist Navaria nicht erreichbar.
        $so->isDown(false);
        $network->loseResponses = ['sorben.example' => 1];
        $na->node->run();
        $na->isDown(true);
        $this->w->run(3, 600);
        $na->isDown(false);
        $network->loseResponses = ['sorben.example' => 2, 'navaria.example' => 2];
        $this->w->run(8, 900);
        self::assertSame('in_delivery', $na->case($order->id)->status, $so->case($order->id)->status);
        self::assertSame('1100', $so->stock($brewery, $beer));

        // Der Eingang wird gemeldet, während Sorben schweigt.
        $so->isDown(true);
        $na->node->cases()->act($na->state, $order->id, Actor::system('Clara'), $shop->id, 'receive', []);
        $this->w->run(2, 60);
        $so->isDown(false);
        $network->loseResponses = ['sorben.example' => 1];
        $this->w->run(6, 900);

        // Alles kommt noch einmal an, vorwärts und rückwärts.
        foreach ([...$network->recorded, ...\array_reverse($network->recorded)] as [$url, $body, $host]) {
            if (\str_contains($url, '/inbox')) {
                $network->route($host, 'POST', $url, $body, []);
            }
        }
        $this->w->run(4, 86400);
        $good = $na->wisim->goods()->all($na->state)[0]['id'];
        self::assertSame('100', $na->stock($shop, $good));
        self::assertSame('1100', $so->stock($brewery, $beer));
        self::assertAmount('8760', $na->balance($account));
        self::assertAmount('1240', $so->balance($so->wisim->ledger()->primary($so->state, $brewery->id)));
        self::assertMirrored($na, $na->bank()->id, $so, $so->bank()->id, $so->asset());
        self::assertSame('completed', $na->case($order->id)->status);
        self::assertSame('paid', $na->case($invoice[0]->id)->status);
        foreach (['trade.order', 'trade.invoice', 'payment.transfer'] as $type) {
            self::assertCount(1, $na->cases($type), $type);
            self::assertCount(1, $so->cases($type), $type);
            $this->assertSameCase($na->cases($type)[0]->id, $na, $so);
        }
        self::assertSound($na, $so);
        self::assertNoHolds($na, $so);
        self::assertSame([], $so->node->db->all('SELECT * FROM {wisim_reservation}'));
    }

    /** Es zählt nur die letzte Reklamation. Mengen und Belege der ersten stehen danach nirgends mehr. */
    public function testSecondClaimReplacesTheFirst(): void
    {
        $c = $this->country('Navaria', 'stock', 'TAL');
        [$clara, $milan] = [$c->figure('Clara'), $c->figure('Milan')];
        $id = $c->open('trade.order', $clara, ['buyer' => [$clara->id], 'seller' => [$milan->id]], ['items' => [['name' => 'Rat', 'service' => true, 'quantity' => '10', 'unit' => 'Stunde', 'unitPrice' => $c->money('1')]]])->id;
        $c->act($id, $milan, 'confirm');
        $c->act($id, $milan, 'ship', ['deliveryNote' => 'L1', 'shipped' => [['position' => 1, 'quantity' => '10']]]);
        $c->act($id, $clara, 'receive', ['deliveryNote' => 'L1', 'received' => [['position' => 1, 'quantity' => '10']]]);
        $c->act($id, $clara, 'claim', ['claimReason' => 'Zu kurz', 'claimed' => [['position' => 1, 'quantity' => '4']]]);
        $page = $c->browser('Milan');
        self::assertStringContainsString('4 Stunden Rat', $page->get('wirtschaft/bestellungen/' . $id));
        $c->act($id, $milan, 'resolve', ['resolution' => 'rejected']);

        $c->act($id, $clara, 'claim', ['claimReason' => 'Unfreundlich']);
        self::assertNull($c->case($id)->value('claimed'));
        self::assertStringContainsString('Unfreundlich', $page->get('wirtschaft/bestellungen/' . $id));
        self::assertStringNotContainsString('4 Stunden Rat', $page->html);
        $c->act($id, $milan, 'resolve', ['resolution' => 'replacement']);
        self::assertSame('0', $c->wisim->trade()->lines($c->state, $c->case($id))[1]['open']);
    }
}
