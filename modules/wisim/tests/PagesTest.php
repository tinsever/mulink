<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Num;
use MuLink\Identity\Actor;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;

require_once __DIR__ . '/EconomyCase.php';

/** Bedient die Wirtschaft wie im Browser, von der Einrichtung bis zur Auswertung. */
final class PagesTest extends EconomyCase
{
    private static function see(string $html, string ...$texts): void
    {
        $plain = \preg_replace('/\s+/u', ' ', \html_entity_decode(\strip_tags(\str_replace('<', ' <', $html))));
        foreach ($texts as $text) {
            self::assertStringContainsString($text, $plain);
        }
    }

    /** Warenkatalog und Firmenregister gehören allen. Ein einzelnes Konto füllt sie nicht. */
    public function testOneAccountCannotFillTheSharedCatalogue(): void
    {
        $c = $this->country('Navaria', 'manual');
        $c->figure('Clara');
        $browser = $c->browser('Clara');
        for ($i = 0; $i < 12; $i++) {
            $browser->get('wirtschaft/unternehmen/neu');
            $browser->submit('Gründen', ['name' => "Firma {$i}", 'purpose' => 'Nichts']);
        }
        self::see($browser->html, 'Neue Figuren und Firmen je Tag 10. Weiter geht es');
        self::assertCount(10, $c->wisim->companies()->all($c->state));
        $before = \count($c->wisim->goods()->all($c->state));
        for ($i = 0; $i < 55; $i++) {
            $browser->get('wirtschaft/lager/waren');
            $browser->submit('Ware anlegen', ['name' => "Ware {$i}", 'unit' => 'Stück', 'category' => 'other']);
        }
        self::see($browser->html, 'Neue Waren je Tag 50. Weiter geht es');
        self::assertCount($before + 50, $c->wisim->goods()->all($c->state));
    }

    public function testFromEmptyStateToRunningEconomy(): void
    {
        $c = $this->country('Navaria', 'manual');
        $clara = $c->figure('Clara');
        $c->figure('Milan');
        $gm = $c->gameMaster();
        $browser = $c->browser('Clara');

        // Grundeinrichtung
        $gm->get('wirtschaft/einstellungen');
        $gm->submit('Tiefe übernehmen', ['preset' => 'full']);
        self::see($gm->html, 'Die Simulationstiefe ist jetzt: Automatischer Kreislauf');
        self::see($gm->submit('Alles anlegen', ['name' => 'Taler', 'code' => 'zu lang!']), 'Kürzel');
        self::see($gm->submit('Alles anlegen', ['name' => 'Taler', 'code' => 'TAL', 'treasury' => '5.000', 'households' => '20.000']), 'Währung, Zentralbank und Konten sind angelegt');
        self::see($gm->submit('Einstellungen speichern', ['population' => '1500', 'invoiceDays' => '10', 'publishStatistics' => 'daily']), 'Die Einstellungen sind gespeichert');
        self::assertSame('TAL@' . $c->id, $c->asset());
        self::assertAmount('20000', $c->balance($c->wisim->households()->account($c->state)));

        // Unternehmen gründen
        $browser->get('wirtschaft/unternehmen');
        $browser->follow('#^wirtschaft/unternehmen/neu#');
        self::see($browser->submit('Gründen', ['name' => 'Brauerei Navaria', 'purpose' => 'Braut Bier für das ganze Land.', 'bank' => $c->bank()->id]), 'Brauerei Navaria ist gegründet', 'Braut Bier');
        $companyId = $c->wisim->companies()->all($c->state)[0]['entity_id'];
        $browser->get('wirtschaft/unternehmen/' . $companyId);
        self::see($browser->submit('Anteile übertragen', ['to' => 'Milan', 'shares' => '500']), 'Anteile');
        self::assertSame(['100'], \array_map('strval', \array_column($c->wisim->companies()->owners($c->state, $companyId), 'shares')));
        self::see($browser->submit('Anteile übertragen', ['to' => 'Milan', 'shares' => '40', 'text' => 'Schenkung']), 'Die Anteile gehören jetzt Milan', '40 %');
        self::see($browser->submit('Anteile ausgeben', ['to' => 'Milan', 'shares' => '100']), 'Milan hat neue Anteile erhalten', '70 %');

        // Waren und Lager: Im Kreislauf entsteht Ware nur beim Staat oder im Betrieb.
        $gm->get('wirtschaft/lager/waren');
        self::see($gm->submit('Warengruppe anlegen', ['title' => 'Hopfen und Malz']), 'Die Warengruppe steht jetzt zur Auswahl');
        self::see($gm->submit('Ware anlegen', ['name' => 'Gerste', 'unit' => 'Sack', 'category' => 'raw-materials']), 'Gerste steht jetzt im Katalog');
        self::see($gm->submit('Ware anlegen', ['name' => 'Bier', 'unit' => 'Kiste', 'category' => 'beverages']), 'Bier steht jetzt im Katalog');
        $goods = \array_column($c->wisim->goods()->all($c->state), 'id', 'name');
        $gm->get('wirtschaft/lager/waren/' . $goods['Bier']);
        self::see($gm->submit('Speichern', ['description' => 'Hell und süffig']), 'Die Änderungen sind gespeichert');
        $browser->get('wirtschaft/lager');
        self::see($browser->submit('Buchen', ['good' => $goods['Gerste'], 'mode' => 'in', 'quantity' => '500', 'text' => 'Fund']), 'nur die Lagerführung des Staates');
        self::assertSame('0', $c->wisim->stock()->level($c->state, $companyId, $goods['Gerste'])['quantity']);
        $gm->get('wirtschaft/lager');
        self::see($gm->submit('Buchen', ['holder' => $companyId, 'good' => $goods['Gerste'], 'mode' => 'in', 'quantity' => '500', 'text' => 'Anfangsbestand']), 'Der Bestand ist geändert');
        self::see($browser->get('wirtschaft/lager'), 'Gerste', '500 Säcke');
        self::see($browser->submit('Buchen', ['good' => $goods['Gerste'], 'mode' => 'out', 'quantity' => '20', 'text' => 'Mäuse']), 'Der Bestand ist geändert', '480');
        self::see($browser->submit('Umlagern', ['good' => $goods['Gerste'], 'quantity' => '30', 'to' => 'Milan', 'text' => 'Leihgabe']), 'Neues Lager: Milan');

        // Rezept, Betrieb und Lauf von Hand
        $gm->get('wirtschaft/produktion/rezepte');
        $gm->follow('#^wirtschaft/produktion/rezepte/neu#');
        self::see($gm->submit('Rezept speichern', ['name' => 'Bier brauen', 'inputs' => [['good' => $goods['Gerste'], 'quantity' => '2']], 'outputs' => [['good' => $goods['Bier'], 'quantity' => '5']], 'hours' => '6', 'wage' => '1,50']), 'Das Rezept ist gespeichert', 'Bier brauen');
        $browser->get('wirtschaft/produktion');
        $browser->follow('#^wirtschaft/produktion/betriebe/neu#');
        self::see($browser->submit('Speichern', ['name' => 'Sudhaus', 'capacity' => '20', 'stockLimit' => '400']), 'Sudhaus', 'Bier brauen');
        $plant = $c->wisim->production()->plants($c->state)[0]['id'];
        self::see($browser->html, 'Das Geld für die Löhne reicht nicht');
        $c->wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $c->wisim->ledger()->primary($c->state, $companyId)->number, '200', 'Gründungshilfe');
        $browser->get('wirtschaft/produktion/betriebe/' . $plant);
        self::see($browser->submit('Herstellung starten', ['batches' => '10']), 'Läuft');
        self::assertSame('430', $c->wisim->stock()->level($c->state, $companyId, $goods['Gerste'])['quantity']);
        $this->w->run(2, 7 * 3600);
        self::assertSame('50', $c->wisim->stock()->level($c->state, $companyId, $goods['Bier'])['quantity']);
        $browser->get("wirtschaft/produktion/betriebe/{$plant}/bearbeiten");
        self::see($browser->submit('Speichern', ['auto' => '1']), 'automatisch');

        // Haushalte
        $gm->get('wirtschaft/produktion/haushalte');
        self::see($gm->submit('Bedarf speichern', ['target' => \array_values(\array_filter($this->options($gm, 'target'), static fn (string $v): bool => \str_contains($v, $goods['Bier'])))[0], 'perCapita' => '0,02']), 'Bier');
        $gm->submit('Speichern', ['population' => '2000', 'publicSpending' => '10']);
        self::assertSame('10', (string)$c->wisim->depth()->setting($c->state, 'publicSpending'));

        // Angebot und Steuern
        $browser->get('wirtschaft/unternehmen/' . $companyId);
        $browser->follow('#^wirtschaft/angebote/neu#');
        self::see($browser->submit('Speichern und anbieten', ['good' => $goods['Bier'], 'price' => ['amount' => '8,00', 'unit' => $c->asset()], 'mode' => 'stock', 'priceMin' => '6', 'priceMax' => '10', 'targetDays' => '5']), 'steht am Markt');
        self::see($browser->submit('Zurückziehen'), 'vom Markt genommen');
        self::see($browser->submit('Wieder anbieten'), 'steht wieder am Markt');
        $gm->get('wirtschaft/zoll/saetze');
        self::see($gm->submit('Satz speichern', ['kind' => 'vat', 'rate' => '19']), 'Der Satz gilt ab sofort', '19 %');
        self::see($gm->submit('Satz speichern', ['kind' => 'vat', 'category' => 'beverages', 'rate' => '700']), 'Dieser Satz ist nicht möglich');
        $gm->get('wirtschaft/zoll/saetze');
        self::see($gm->submit('Speichern', ['importTax' => '1']), 'Die Regeln sind gespeichert');

        // Automatik mit Grenzen
        $browser->get("wirtschaft/unternehmen/{$companyId}/automatik");
        self::see($browser->submit('Regeln speichern', ['acceptOrders' => '1', 'acceptMax' => '2.000', 'invoice' => '1', 'shipWhen' => 'paid', 'payoutPercent' => '5', 'payoutReserve' => '100']), 'Die Regeln sind gespeichert');
        $policy = $c->wisim->companies()->activePolicy($c->state, $companyId);
        self::assertSame([true, '2000', 'paid'], [$policy['acceptOrders'], $policy['acceptMax'], $policy['shipWhen']]);

        // Milan bekommt ein Konto, Geld und bestellt. Alles andere läuft von selbst.
        $milan = $c->browser('Milan');
        $milan->get('bank/konten/neu');
        self::see($milan->submit('Konto eröffnen', ['title' => 'Haushaltskasse']), 'Das Konto ist eröffnet', 'Haushaltskasse');
        $account = $c->wisim->ledger()->primary($c->state, $c->node->entities()->byName($c->state, 'milan')->id);
        $gm->get('bank/waehrung');
        self::see($gm->submit('Buchen', ['direction' => 'in', 'amount' => ['amount' => '300', 'unit' => $c->asset()], 'account' => $account->formatted(), 'reason' => 'Begrüßungsgeld']), 'Die Geldmenge ist geändert', 'Begrüßungsgeld');
        $milan->get('wirtschaft/markt');
        $milan->follow('#^wirtschaft/markt/.+#');
        $milan->submit('Verbindlich bestellen', ['quantity' => '10']);
        $this->w->run(2);
        $milan->follow('#^wirtschaft/rechnungen/#');
        self::see($milan->html, '10', '95,20 TAL');
        self::see($milan->submit('95,20 TAL überweisen'), 'bezahlt');
        $this->w->run(2);
        $order = $c->cases('trade.order')[0];
        $milan->get('wirtschaft/bestellungen/' . $order->id);
        self::see($milan->submit('Eingang bestätigen'), 'Milan');
        self::assertAmount('204.8', $c->balance($account));
        self::see($milan->get('bank/konten/' . $account->number), '−95,20 TAL', '204,80 TAL', 'Begrüßungsgeld');
        $milan->get("bank/konten/{$account->number}/auszug");
        self::assertStringContainsString('text/csv', $milan->response->headers['Content-Type']);
        self::assertStringContainsString('-95,2;', $milan->response->body);

        // Ein paar Tage Kreislauf, dann Statistik und Ausfuhr als Tabelle
        $this->w->run(16, 21600);
        self::assertSound($c);
        self::see($browser->get('wirtschaft/statistik'), 'Umsatz');
        $browser->get('wirtschaft/statistik/export');
        self::assertStringContainsString('text/csv', $browser->response->headers['Content-Type']);
        self::assertGreaterThan(4, \substr_count($browser->response->body, "\n"));

        // Niemand läuft gegen eine Wand.
        $guest = new Browser($c->node, $c->state, new TestSession(null));
        foreach (['Clara' => $browser, 'Milan' => $milan, 'Spielleitung' => $gm, 'Gast' => $guest] as $who => $visitor) {
            self::assertGreaterThan(3, $visitor->crawl($who, 'wirtschaft'), $who);
        }
        self::see($guest->get('wirtschaft/markt'), 'Bier', 'Brauerei Navaria');
        $guest->follow('#^wirtschaft/markt/.+#');
        self::assertStringNotContainsString('Verbindlich bestellen', $guest->html);
        $browser->get("wirtschaft/unternehmen/{$companyId}/automatik");
        self::assertSame($clara->id, $browser->page->context->figure()->id);
        $browser->get('wirtschaft/unternehmen/' . $companyId);
        // Clara gehört nur die Hälfte. Es fehlt noch eine Stimme.
        self::see($browser->submit('Unternehmen auflösen'), 'Dein Vorschlag liegt bei den Eigentümern', 'Clara: ja');
        $gm->get('wirtschaft/unternehmen/' . $companyId);
        self::see($gm->submit('Zustimmen'), 'Der Vorschlag ist angenommen', 'Dieses Unternehmen ist aufgelöst');
        self::assertSame([], $c->wisim->market()->offers($c->state, ['sellers' => [$companyId], 'active' => true]));
        self::assertSame([], $this->w->errors);
    }

    /** Werte eines Auswahlfelds auf der offenen Seite. @return list<string> */
    private function options(Browser $browser, string $name): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $browser->html);
        $values = [];
        foreach ((new \DOMXPath($dom))->query("//select[@name='{$name}']//option") as $option) {
            $values[] = $option->getAttribute('value');
        }

        return $values;
    }

    /** Preislisten und Kurse kommen täglich. Sie haben eine eigene Ansicht und verdrängen keine Nachrichten. */
    public function testPricesDoNotCrowdOutTheNews(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $brewery = $c->company('Brauerei Navaria', $c->figure('Clara'), true);
        $c->node->events()->publish($c->state, Actor::system(), $brewery, 'news.article', 'Neues Sudhaus eröffnet');
        for ($day = 1; $day <= 25; $day++) {
            $c->node->events()->publish($c->state, Actor::system(), $brewery, 'trade.offer', "Preisliste Nummer {$day}");
        }
        $browser = $c->browser('Clara');
        foreach ([['', []], ['nachrichten', []], ['nachrichten', ['ansicht' => 'eigene']]] as [$route, $query]) {
            self::see($browser->get($route, $query), 'Neues Sudhaus eröffnet');
            self::assertStringNotContainsString('Preisliste Nummer', $browser->html);
        }
        $browser->get('nachrichten', ['ansicht' => 'zahlen']);
        self::see($browser->html, 'Preisliste Nummer 25', 'Preise und Kurse');
        self::assertStringNotContainsString('Neues Sudhaus', $browser->html);
        self::see($browser->get('nachrichten', ['thema' => 'trade.offer']), 'Preisliste Nummer 25');
        $browser->get('wirtschaft');
        self::assertSame('Das Programm übernimmt: Konten.', $browser->page?->intro);
        $c->depth('stock');
        $browser->get('wirtschaft');
        self::assertSame('Das Programm übernimmt: Konten, Lager, Steuern und Zoll.', $browser->page?->intro);
        $c->depth('manual');
        $browser->get('wirtschaft');
        self::assertSame('In diesem Staat läuft die Wirtschaft von Hand.', $browser->page?->intro);
    }

    public function testBanksCurrenciesAndAccounts(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $clara = $c->figure('Clara');
        $nora = $c->figure('Nora');
        $gm = $c->gameMaster();
        $gm->get('bank/banken');
        $gm->follow('#^bank/banken/neu#');
        self::see($gm->submit('Bank anlegen', ['name' => 'Handelsbank', 'head' => 'Nora']), 'Handelsbank kann jetzt Konten führen');
        $banks = \array_column($c->wisim->banks()->all($c->state), 'entity_id');
        $bank = \array_values(\array_diff($banks, [$c->bank()->id]))[0];
        $gm->get('bank/waehrung');
        self::see($gm->submit('Speichern', ['code' => 'PER', 'name' => 'Perlen', 'decimals' => '0']), 'Die Währung ist gespeichert');
        $pearls = 'PER@' . $c->id;
        self::see($gm->submit('Kurs speichern', ['base' => $c->asset(), 'quote' => $pearls, 'rate' => '4', 'mode' => 'fixed', 'spread' => '0']), 'Der Kurs ist gespeichert');
        $gm->follow('#^bank/waehrung/kurs#');
        self::assertSame(200, $gm->page->status);

        // Eigenes Geld liegt auf dem eigenen Konto, das Firmenkonto steht dahinter.
        $account = $c->account($clara, '100');
        $company = $c->company('Handelshaus', $clara, true);
        $c->account($company, '50');
        $browser = $c->browser('Clara');
        $browser->get('bank/ueberweisung');
        self::assertSame($account->number, $this->options($browser, 'from')[0]);
        $browser->get('bank/konten/' . $account->number);
        self::see($browser->submit('Umtauschen', ['amount' => ['amount' => '500', 'unit' => $c->asset()], 'to' => $pearls]), '100,00 TAL');
        self::see($browser->submit('Umtauschen', ['amount' => ['amount' => '25', 'unit' => $c->asset()], 'to' => $pearls]), 'Du hast 100 PER erhalten');
        self::assertAmount('75', $c->balance($account));
        self::assertAmount('100', $c->balance($account, $pearls));

        // Die Bankleitung verwaltet ihre Konten, andere dürfen das nicht.
        $theirs = $c->wisim->banks()->openAccount($c->state, $bank, $clara, 'current', $c->asset(), 'Sparbuch');
        $browser->post('bank/konten/' . $theirs->number, ['_form' => 'limit', 'limit' => '1000']);
        self::assertSame('0', $c->wisim->ledger()->get($c->state, $theirs->number)->creditLimit);
        $banker = $c->browser('Nora');
        $banker->get('bank/konten/' . $theirs->number);
        self::see($banker->submit('Grenze speichern', ['limit' => '30']), 'Die Grenze ist geändert');
        self::see($banker->submit('Konto sperren'), 'Das Konto ist gesperrt');
        $browser->get('bank/ueberweisung');
        self::assertNotContains($theirs->number, $this->options($browser, 'from'));
        $banker->get('bank/konten/' . $theirs->number);
        self::see($banker->submit('Konto freigeben'), 'Das Konto ist wieder frei');
        $browser->get('bank/ueberweisung');
        self::see($browser->submit('Überweisen', ['from' => $theirs->number, 'amount' => ['amount' => '30', 'unit' => $c->asset()], 'to' => $account->formatted(), 'purpose' => 'Überziehung']), 'überwiesen');
        self::assertAmount('-30', $c->balance($theirs));
        $browser->get('bank/konten/' . $theirs->number);
        self::see($browser->submit('Konto schließen'), 'Konto');
        self::assertSame('active', $c->wisim->ledger()->get($c->state, $theirs->number)->status, 'Mit Schulden lässt sich kein Konto schließen.');
        $browser->get('bank/ueberweisung');
        $browser->submit('Überweisen', ['from' => $account->number, 'amount' => ['amount' => '30', 'unit' => $c->asset()], 'to' => $theirs->formatted(), 'purpose' => 'Ausgleich']);
        $browser->get('bank/konten/' . $theirs->number);
        self::see($browser->submit('Konto schließen'), 'Das Konto ist geschlossen');

        // Fremde Konten bleiben fremd.
        $milan = $c->figure('Milan');
        $stranger = $c->browser('Milan');
        foreach (['', '/auszug'] as $path) {
            $stranger->get("bank/konten/{$account->number}{$path}");
            self::assertContains($stranger->page->status, [403, 404]);
            self::assertStringNotContainsString('75,00', $stranger->html);
        }
        $c->account($milan, '5');
        $stranger->post('bank/ueberweisung', ['from' => $account->number, 'amount' => ['amount' => '10', 'unit' => $c->asset()], 'to' => $c->wisim->ledger()->primary($c->state, $milan->id)->number, 'purpose' => 'Griff in die Kasse']);
        self::assertAmount('75', $c->balance($account));
        foreach (['wirtschaft/einstellungen', 'bank/waehrung', 'wirtschaft/zoll/saetze', 'wirtschaft/zoll/sanktionen', 'bank/banken/' . $bank] as $path) {
            foreach ([['_form' => 'preset', 'preset' => 'manual'], ['_form' => 'issue', 'direction' => 'in', 'amount' => ['amount' => '10', 'unit' => $c->asset()], 'account' => $account->number, 'reason' => 'x'], ['kind' => 'vat', 'rate' => '1'], ['kind' => 'state', 'state' => 'x', 'reason' => 'x'], ['_form' => 'config', 'clearingLimit' => '1']] as $post) {
                $stranger->post($path, $post);
            }
        }
        self::assertSame(['accounts'], $c->wisim->depth()->areas($c->state));
        self::assertAmount('155', $c->wisim->currencies()->supply($c->state, $c->asset()));
        self::assertSame([], $c->wisim->customs()->rules($c->state));
        self::assertSame($nora->id, $banker->page->context->figure()->id);
        self::assertSound($c);
        self::assertSame([], $this->w->errors);
    }

    public function testApi(): void
    {
        $c = $this->country('Navaria', 'stock', 'TAL');
        $clara = $c->figure('Clara');
        $milan = $c->figure('Milan');
        $from = $c->account($clara, '100');
        $to = $c->account($milan);
        $shop = $c->company('Handelshaus', $clara, true);
        $beer = $c->wisim->goods()->create($c->state, 'Bier', 'Kiste', 'beverages');
        $app = $c->node->apps()->create($c->state, $clara, 'Buchhaltung', ['bank.*', 'wisim.*', 'payment.transfer.*'], []);
        $reader = $c->node->apps()->create($c->state, $milan, 'Leser', ['bank.view'], []);
        $call = function (string $path, ?array $body = null, string $token = '') use ($c, $app): array {
            [$path, $query] = \explode('?', $path, 2) + ['', ''];
            $response = $this->w->network->send($body === null ? 'GET' : 'POST', "https://{$c->state->address}/{$c->state->handle}/mulink/api?path={$path}" . ($query === '' ? '' : "&{$query}"), $body === null ? '' : \json_encode($body), ['Authorization' => 'Bearer ' . ($token ?: $app['token']), 'Content-Type' => 'application/json']);

            return [$response->status, \json_decode($response->body, true)];
        };
        $money = static fn (string $amount): array => ['amount' => $amount, 'currency' => 'TAL', 'issuer' => $c->id];

        [$status, $overview] = $call('wisim');
        self::assertSame([200, ['accounts', 'stock', 'taxes'], 'TAL', 2], [$status, $overview['areas'], $overview['currency']['currency'], $overview['currency']['decimals']]);
        self::assertEqualsCanonicalizing([$from->number, $c->wisim->ledger()->primary($c->state, $shop->id)->number], \array_column($call('bank/accounts')[1]['accounts'], 'number'));

        // Überweisung: dieselbe Kennung bucht nur einmal.
        $transfer = ['from' => $from->number, 'to' => $to->formatted(), 'amount' => $money('12.50'), 'purpose' => 'Miete', 'step' => '11111111-1111-4111-8111-111111111111'];
        self::assertSame([201, 'booked'], [$call('bank/transfers', $transfer)[0], $call('bank/transfers', $transfer)[1]['status']]);
        self::assertAmount('87.5', $c->balance($from));
        self::assertSame('12.5', Num::plain($c->balance($to)));
        $entries = $call("bank/accounts/{$from->number}/entries")[1]['entries'];
        self::assertSame(['Miete', '-12.5', '87.5', 'TAL'], [$entries[0]['text'], Num::plain($entries[0]['amount']), Num::plain($entries[0]['balance']), $entries[0]['currency']]);
        self::assertSame(422, $call('bank/transfers', ['step' => 'x'] + $transfer)[0]);
        [$status, $error] = $call('bank/transfers', ['amount' => $money('500'), 'step' => '11111111-1111-4111-8111-111111111112'] + $transfer);
        self::assertSame([422, 'insufficient_funds'], [$status, $error['error']['code']]);
        self::assertSame(422, $call('bank/transfers', ['amount' => 12.5, 'step' => '11111111-1111-4111-8111-111111111113'] + $transfer)[0]);
        self::assertSame(422, $call("bank/accounts/{$from->number}/entries?from=gestern")[0]);

        // Lager und Angebote
        $move = ['holder' => $shop->id, 'good' => $beer, 'quantity' => '40', 'text' => 'Anlieferung', 'step' => '22222222-2222-4222-8222-222222222222'];
        self::assertTrue($call('wisim/stock', $move)[1]['new']);
        self::assertFalse($call('wisim/stock', $move)[1]['new']);
        self::assertSame('40', $call('wisim/stock?holder=' . $shop->id)[1]['stock'][0]['available']);
        self::assertSame([422, 'insufficient_stock'], (static function (array $r): array { return [$r[0], $r[1]['error']['code']]; })($call('wisim/stock', ['quantity' => '-41', 'step' => '22222222-2222-4222-8222-222222222223'] + $move)));
        $offer = $call('wisim/offers', ['seller' => $shop->id, 'good' => $beer, 'price' => $money('9.90'), 'deliveryDays' => 3]);
        self::assertSame(201, $offer[0]);
        $call('wisim/offers', ['seller' => $shop->id, 'good' => $beer, 'price' => $money('9.50')]);
        $offers = $call('wisim/offers?q=bier')[1]['offers'];
        self::assertCount(1, $offers);
        self::assertSame([$offer[1]['offer'], '9.5', 3], [$offers[0]['offer'], Num::plain($offers[0]['unitPrice']['amount']), $offers[0]['deliveryDays']]);
        // Ein neuer Preis lässt den Rest des Angebots, wie er ist.
        $c->wisim->market()->save($c->state, $shop->id, $beer, ['price' => '9.5', 'asset' => $c->asset(), 'mode' => 'stock', 'priceMin' => '5', 'priceMax' => '15', 'priceBase' => '10', 'targetDays' => 9]);
        $call('wisim/offers', ['seller' => $shop->id, 'good' => $beer, 'price' => $money('9.70')]);
        $kept = $c->wisim->market()->find($c->state, $offer[1]['offer']);
        self::assertSame(['9.7', '10', 'stock', 9], [$kept['price'], $kept['price_base'], $kept['mode'], (int)$kept['target_days']]);
        self::assertSame('Fass Bier', (static fn (array $goods): string => \array_column($goods, 'name', 'unit')['Fass'])((function () use ($call): array { $call('wisim/goods', ['name' => 'Fass Bier', 'unit' => 'Fass', 'category' => 'beverages']); return $call('wisim/goods')[1]['goods']; })()));

        // Eine Anwendung ohne Befugnis sieht und tut nichts.
        self::assertSame(404, $call("bank/accounts/{$from->number}", null, $reader['token'])[0]);
        self::assertContains($call('bank/transfers', ['step' => '33333333-3333-4333-8333-333333333333'] + $transfer, $reader['token'])[0], [403, 404]);
        self::assertContains($call('wisim/stock', ['step' => '33333333-3333-4333-8333-333333333334'] + $move, $reader['token'])[0], [403, 404]);
        self::assertContains($call('wisim/offers', ['seller' => $shop->id, 'good' => $beer, 'price' => $money('1')], $reader['token'])[0], [403, 404]);
        self::assertSame(404, $call('wisim/nichts')[0]);
        self::assertSame(200, $call('wisim/statistics?days=5')[0]);
        self::assertSame(200, $call('bank/rates')[0]);
        self::assertAmount('87.5', $c->balance($from));
        self::assertSound($c);
    }
}
