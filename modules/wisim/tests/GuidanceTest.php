<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Cases\CaseFile;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\WiSim\Unit;

require_once __DIR__ . '/EconomyCase.php';

/** Fehlt etwas, nennt die Seite den nächsten Schritt. Niemand soll raten müssen, warum kein Geld fließt. */
final class GuidanceTest extends EconomyCase
{
    private static function see(string $html, string ...$texts): void
    {
        foreach ($texts as $text) {
            self::assertStringContainsString($text, \html_entity_decode(\strip_tags($html)));
        }
    }

    private static function hidden(string $html, string ...$texts): void
    {
        foreach ($texts as $text) {
            self::assertStringNotContainsString($text, \html_entity_decode(\strip_tags($html)));
        }
    }

    /** @param list<string> $scopes */
    private static function appoint(Country $c, Entity $bank, string $figure, array $scopes): Browser
    {
        $position = $c->node->authority()->createPosition($c->state, $bank, 'Kreditabteilung', $scopes);
        $c->node->authority()->appoint($c->state, $position, $c->figure($figure), Actor::system());

        return $c->browser($figure);
    }

    /** Ein neuer Staat steht nicht vor einer leeren Seite. Wer eine Bank einrichtet, bekommt auch Konten. */
    public function testNewStateIsToldWhereToStart(): void
    {
        $c = $this->country('Navaria', 'manual');
        $c->figure('Clara');
        $gm = $c->gameMaster();
        self::see($gm->get('wirtschaft'), 'Womit fängst du an?', 'Ein ganzes Land', 'Von Hand');
        self::assertStringNotContainsString('Womit fängst du an?', $c->browser('Clara')->get('wirtschaft'));
        $gm->follow('#^wirtschaft/land#');
        self::see($gm->html, '1. Dein Land beschreiben');
        $gm->get('wirtschaft/einstellungen');
        self::see($gm->submit('Alles anlegen', ['name' => 'Taler', 'code' => 'TAL']), 'Währung, Zentralbank und Konten sind angelegt');
        self::assertTrue($c->wisim->depth()->has($c->state, 'accounts'));
        self::assertStringNotContainsString('Womit fängst du an?', $gm->get('wirtschaft'));
    }

    /** Von der Grundeinrichtung bis zum ausgezahlten Kredit, nur mit dem, was die Seiten vorschlagen. */
    public function testFirstLoanPaysRealMoney(): void
    {
        $c = $this->country('Navaria', 'manual');
        $clara = $c->figure('Clara');
        $gm = $c->gameMaster();
        $gm->get('wirtschaft/einstellungen');
        $gm->submit('Tiefe übernehmen', ['preset' => 'accounts']);
        $gm->submit('Alles anlegen', ['name' => 'Taler', 'code' => 'TAL', 'treasury' => '5.000', 'households' => '0']);
        self::see($gm->html, 'Aus der Staatskasse überweisen', 'Noch niemand', 'So kommt Geld zu den Spielern');
        $bank = $c->bank();
        $till = $c->wisim->ledger()->primary($c->state, $bank->id);
        self::assertNotNull($till, 'Die Zentralbank hat ein Geschäftskonto.');

        // Clara stellt einen Antrag. Es gibt weder ein Amt bei der Bank noch ein Konto.
        $customer = $c->browser('Clara');
        self::see($customer->get('wirtschaft/kredite/neu'), 'zurzeit kein Amt besetzt');
        $customer->submit('Antrag senden', ['amount' => ['amount' => '1000', 'unit' => $c->asset()], 'purpose' => 'Boot', 'installments' => '2']);
        self::see($customer->html, 'hat zurzeit kein besetztes Amt', 'Die Betreiber wissen Bescheid', 'Du hast noch kein Girokonto', 'Konto eröffnen');
        self::assertStringContainsString('Kein Amt ist besetzt', $c->notices());
        $case = $c->cases('bank.loan')[0];
        $route = 'wirtschaft/kredite/' . $case->id;
        self::see($gm->get($route), 'Amt besetzen');

        // Das Amt umfasst nur Konten und Kredite. Mehr braucht die Auszahlung nicht.
        $banker = self::appoint($c, $bank, 'Nora', ['bank.manage', 'bank.loan.*']);
        self::hidden($customer->get($route), 'Kein Amt ist besetzt');
        $banker->get($route);
        $banker->submit('Angebot senden', ['annualRate' => '0']);
        $customer->get('bank/konten/neu');
        $customer->submit('Konto eröffnen');
        $account = $c->wisim->ledger()->primary($c->state, $clara->id);
        self::assertNotNull($account);
        $customer->get($route);
        self::hidden($customer->html, 'noch kein Girokonto');
        $customer->submit('Angebot annehmen');
        $this->w->run(1);

        // Die Kasse der Bank ist leer. Beide erfahren den nächsten Schritt.
        self::see($banker->get($route), 'liegt nicht genug Geld', 'Damit entsteht nur die Schuld. Auf den Konten bewegt sich kein Geld.');
        self::hidden($banker->html, '1.000,00 TAL auszahlen');
        self::assertStringContainsString('lässt sich noch nicht auszahlen', $c->notices('konto-nora'));
        self::see($banker->html, 'Neues Geld schafft die Spielleitung');
        self::hidden($banker->html, 'Geld schaffen');
        $gm->get('bank/waehrung', ['konto' => $till->number]);
        self::assertStringContainsString('value="' . $till->number . '"', $gm->html);
        $gm->submit('Buchen', ['direction' => 'in', 'amount' => ['amount' => '1000', 'unit' => $c->asset()], 'reason' => 'Eigenkapital']);
        $banker->get($route);
        $banker->submit('1.000,00 TAL auszahlen');
        self::assertSame('active', $c->case($case->id)->status);
        self::assertAmount('1000', $c->balance($account));
        self::assertAmount('0', $c->balance($till));
        self::assertNoHolds($c);
        self::assertSound($c);
        self::assertSame([], $this->w->errors);
    }

    /** @return array{Entity, CaseFile} Clara hat ein Angebot über 100 von dieser Bank angenommen. */
    private function accepted(Country $c, Entity $bank, bool $account = true): array
    {
        $clara = $c->figure('Clara');
        $number = $account ? $c->account($clara)->number : '';
        $case = $c->open('bank.loan', $clara, ['customer' => [$clara->id], 'bank' => [$bank->id]], ['amount' => $c->money('100'), 'purpose' => 'Boot']);
        $c->act($case->id, $bank, 'offer', ['annualRate' => '0', 'installments' => 2, 'interval' => 'month']);
        $c->act($case->id, $clara, 'accept', $number === '' ? [] : ['payoutAccount' => $number]);
        $this->w->run(1);

        return [$clara, $c->case($case->id)];
    }

    /** Eine Bank ohne eigenes Konto kann keine Überweisung „festhalten“. Ihre Seite bietet an, das Konto zu eröffnen. */
    public function testBankWithoutAnAccountOpensOne(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $bank = $c->company('Kreditbüro', $c->figure('Milan'));
        $c->wisim->banks()->create($c->state, $bank);
        [$clara, $case] = $this->accepted($c, $bank);
        self::assertSame('accepted', $case->status);
        try {
            $c->act($case->id, $bank, 'disburse', ['payoutMethod' => 'transfer']);
            self::fail('Ohne Konto fließt kein Geld.');
        } catch (UserError $e) {
            self::assertStringContainsString('hat kein Girokonto', $e->getMessage());
        }
        $banker = $c->browser('Milan');
        self::see($banker->get('wirtschaft/kredite/' . $case->id), 'Kreditbüro hat kein Girokonto', 'Zur Seite der Bank');
        self::hidden($banker->html, 'Überweisung über die Verrechnung');
        $banker->follow('#^bank/banken/#');
        self::see($banker->html, 'Diese Bank hat noch kein eigenes Girokonto');
        $banker->submit('Geschäftskonto eröffnen');
        self::hidden($banker->html, 'noch kein eigenes Girokonto');
        $till = $c->wisim->ledger()->primary($c->state, $bank->id);
        self::assertNotNull($till);
        $c->wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $till->number, '100', 'Einlage');
        $banker->get('wirtschaft/kredite/' . $case->id);
        $banker->submit('100,00 TAL auszahlen');
        self::assertAmount('100', $c->balance($c->wisim->ledger()->primary($c->state, $clara->id)));
    }

    /** Clara hat ohne Konto angenommen. Eröffnet Clara später eines, zahlt die Bank darauf aus. */
    public function testAccountOpenedAfterAcceptingIsUsed(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $bank = $c->bank();
        $c->account($bank, '500');
        $banker = self::appoint($c, $bank, 'Nora', ['bank.manage', 'bank.loan.*']);
        [$clara, $case] = $this->accepted($c, $bank, false);
        self::see($banker->get('wirtschaft/kredite/' . $case->id), 'Clara hat kein Girokonto. Sobald es eines gibt, zahlst du hier mit einem Klick aus.');
        $account = $c->account($clara);
        $banker->get('wirtschaft/kredite/' . $case->id);
        $banker->submit('100,00 TAL auszahlen');
        self::assertAmount('100', $c->balance($account));
        self::assertAmount('400', $c->balance($c->account($bank)));
        self::assertSame('active', $c->case($case->id)->status);
        self::assertSound($c);
    }

    /** Bargeld bleibt möglich, aber die Seite sagt vorher und nachher, dass sich auf den Konten nichts bewegt. */
    public function testPayoutByHandSaysThatNothingIsBooked(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $bank = $c->bank();
        $banker = self::appoint($c, $bank, 'Nora', ['bank.manage', 'bank.loan.*']);
        [$clara, $case] = $this->accepted($c, $bank);
        $banker->get('wirtschaft/kredite/' . $case->id);
        $banker->submit('Auszahlung festhalten', ['payoutMethod' => 'cash']);
        self::see($banker->html, 'Auf den Konten hat sich nichts bewegt.');
        self::assertSame('active', $c->case($case->id)->status);
        self::assertAmount('0', $c->balance($c->account($clara)));
    }

    public function testAccountRequestAtAnUnstaffedBank(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $c->wisim->banks()->configure($c->state, $c->bank()->id, ['autoApprove' => false], true);
        $c->figure('Clara');
        $page = $c->browser('Clara');
        self::see($page->get('bank/konten/neu'), 'zurzeit kein Amt besetzt');
        $page->submit('Konto eröffnen');
        self::see($page->html, 'hat zurzeit kein besetztes Amt, die Betreiber wissen Bescheid');
        self::assertStringContainsString('Zentralbank Navaria: Kein Amt ist besetzt', $c->notices());
        self::appoint($c, $c->bank(), 'Nora', ['bank.manage', 'bank.account.*']);
        self::hidden($page->get('bank/konten/neu'), 'Kein Amt ist besetzt');
    }

    /** Wer im Ausland ein Konto will, findet die bekannten Banken schon als Knopf. */
    public function testAccountAbroadStartsWithTheBank(): void
    {
        $na = $this->country('Navaria', 'accounts', 'TAL');
        $so = $this->country('Sorben', 'accounts', 'SOK');
        $this->connect($na, $so);
        $na->meet($so->bank());
        $na->figure('Clara');
        $page = $na->browser('Clara');
        self::see($page->get('bank/konten/neu'), 'Zentralbank Sorben, Sorben', 'Andere Bank');
        $page->follow('#^vorgaenge/neu/bank.account.*an=#');
        self::assertStringContainsString('value="' . $so->bank()->address . '"', $page->html);
        $page->submit('Absenden');
        $this->w->run(2, 60);
        self::assertSame('active', $na->cases('bank.account')[0]->status);
    }

    /** Eine Rechnung in fremder Währung nennt auf dem Knopf beide Beträge. */
    public function testButtonNamesBothAmounts(): void
    {
        $c = $this->country('Navaria', 'accounts', 'BTL');
        $kr = $c->wisim->currencies()->define($c->state, 'KR', 'Krone', 2);
        $c->wisim->currencies()->setRate($c->state, $kr, $c->asset(), '0.5', 'central_bank');
        [$clara, $milan] = [$c->figure('Clara'), $c->figure('Milan')];
        $account = $c->account($clara, '1000');
        $c->account($milan);
        $invoice = $c->open('trade.invoice', $milan, ['recipient' => [$clara->id]], ['items' => [['name' => 'Bild', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => ['amount' => '170', 'currency' => 'KR', 'issuer' => $c->id]]]]);
        $page = $c->browser('Clara');
        $page->get('wirtschaft/rechnungen/' . $invoice->id);
        $page->submit('170,00 KR (85,00 BTL von deinem Konto) überweisen');
        self::assertAmount('915', $c->balance($account));
        self::assertSame('paid', $c->case($invoice->id)->status);
    }

    /** Bei einer neuen Ware sind Bezeichnung und Einheit Pflicht. Das Formular sagt es vorher. */
    public function testNewGoodNamesItsRequiredFields(): void
    {
        $c = $this->country('Navaria', 'stock', 'TAL');
        $c->company('Hof', $c->figure('Clara'), true);
        $page = $c->browser('Clara');
        $page->get('wirtschaft/angebote/neu');
        self::assertMatchesRegularExpression('/name="name"[^>]* required/', $page->html);
        $c->wisim->goods()->create($c->state, 'Bier', 'Flasche', 'beverages');
        self::see($page->get('wirtschaft/angebote/neu'), 'Bei einer neuen Ware nötig.', 'Dann sind Bezeichnung und Einheit Pflicht.');
    }

    public function testUnitsFollowTheQuantity(): void
    {
        self::assertSame(['Flasche', 'Flaschen', 'Flaschen', 'Fässer', 'Liter', 'Zauberstab'], [Unit::of('1', 'Flasche'), Unit::of('20', 'Flasche'), Unit::of('0.5', 'Flasche'), Unit::of('2', 'Fass'), Unit::of('2', 'Liter'), Unit::of('3', 'Zauberstab')]);
    }

    /** Der Staat steht nur hinter einer Währung, die es mehrmals gibt. */
    public function testStateIsNamedOnlyWhenCurrenciesClash(): void
    {
        $na = $this->country('Navaria', 'accounts', 'TAL');
        $so = $this->country('Sorben', 'accounts', 'SOK');
        $this->connect($na, $so);
        $clara = $na->figure('Clara');
        $milan = $so->figure('Milan');
        $so->meet($clara);
        $bill = static fn (array $price): string => 'wirtschaft/rechnungen/' . $so->open('trade.invoice', $milan, ['recipient' => [$clara->id]], ['items' => [['name' => 'Bild', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => $price]]])->id;
        $first = $bill($so->money('30'));
        $second = $bill(['amount' => '40', 'currency' => 'TAL', 'issuer' => $so->id]);
        $this->w->run(2);
        $na->wisim->currencies()->learn($na->state, 'TAL@' . $so->id);
        $page = $na->browser('Clara');
        self::see($page->get($first), '30,00 SOK');
        self::hidden($page->html, '30,00 SOK (Sorben)');
        self::see($page->get($second), '40,00 TAL (Sorben)');
    }

    /** Schafft über die Seite ein Amt nach einer Vorlage und besetzt es. */
    private static function hire(Country $c, Entity $body, string $template, string $figure): Browser
    {
        $gm = $c->gameMaster();
        $gm->get("behoerden/{$body->id}/aemter/neu", ['vorlage' => $template]);
        $gm->submit('Amt schaffen');
        $positions = \array_column($c->node->authority()->positions($body->id), 'id', 'title');
        $c->node->authority()->appoint($c->state, $positions[$c->node->modules()->offices($c->state)[$template]['office']], $c->figure($figure), Actor::system());

        return $c->browser($figure);
    }

    /** Jede Vorlage nennt nur Befugnisse, die es gibt. Unbekannte fielen sonst still weg. */
    public function testOfficeTemplatesNameKnownScopes(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        $known = $c->node->authority()->scopes($c->state);
        self::assertSame(['bankdirektion', 'zentralbank', 'staatskasse', 'finanzamt', 'unternehmensleitung'], \array_keys($c->node->modules()->offices($c->state)));
        foreach ($c->node->modules()->offices($c->state) as $key => $office) {
            self::assertSame([], \array_diff($office['scopes'], \array_keys($known)), $key);
            foreach ($office['kinds'] as $kind) {
                self::assertArrayHasKey($key, $c->node->authority()->templates($c->state, $kind));
            }
        }
    }

    /** Mit den Vorlagen für Bank und Unternehmen kommt ein Kredit vom Antrag bis auf das Konto. */
    public function testTemplatesForBankAndCompanyCoverALoan(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $brewery = $c->company('Brauerei', $c->figure('Clara'), true);
        $banker = self::hire($c, $c->bank(), 'bankdirektion', 'Nora');
        $manager = self::hire($c, $brewery, 'unternehmensleitung', 'Milan');

        $manager->get('wirtschaft/kredite/neu');
        $manager->submit('Antrag senden', ['customer' => $brewery->id, 'amount' => ['amount' => '1000', 'unit' => $c->asset()], 'purpose' => 'Sudkessel', 'installments' => '2']);
        $case = $c->cases('bank.loan')[0];
        self::assertSame($brewery->id, $case->partyId('customer'));
        $route = 'wirtschaft/kredite/' . $case->id;
        $banker->get($route);
        $banker->submit('Angebot senden', ['annualRate' => '0']);
        $manager->get($route);
        $manager->submit('Angebot annehmen');
        // Erst jetzt hat die Bank das Geld. Sonst flösse es gleich nach der Annahme.
        $c->account($c->bank(), '1000');
        $banker->get($route);
        $banker->submit('1.000,00 TAL auszahlen');
        self::assertAmount('1000', $c->balance($c->wisim->ledger()->primary($c->state, $brewery->id)));

        // Die Währung bleibt Sache der Zentralbank.
        $banker->get('bank/waehrung');
        self::hidden($banker->html, 'Geld schaffen oder einziehen');
        self::see(self::hire($c, $c->bank(), 'zentralbank', 'Olga')->get('bank/waehrung'), 'Geld schaffen oder einziehen');
    }

    /** Finanzamt und Staatskasse handeln für den Staat, sobald ihre Behörde das darf. */
    public function testTemplatesForTheStateCoverTaxesAndTreasury(): void
    {
        $c = $this->country('Navaria', 'stock', 'TAL');
        $body = $c->node->entities()->create($c->state, 'institution', 'Finanzministerium');
        $tax = self::hire($c, $body, 'finanzamt', 'Nora');
        $treasurer = self::hire($c, $body, 'staatskasse', 'Milan');
        self::hidden($tax->get('wirtschaft/zoll/saetze'), 'Satz speichern');
        $c->node->entities()->setActsForState($body, true);

        $tax->get('wirtschaft/zoll/saetze');
        self::see($tax->submit('Satz speichern', ['kind' => 'vat', 'rate' => '19']), 'Der Satz gilt ab sofort', '19 %');
        $treasury = $c->account($c->node->entities()->local($c->state->entityId()), '500');
        $clara = $c->account($c->figure('Clara'));
        $treasurer->get('bank/ueberweisung');
        $treasurer->submit('Überweisen', ['from' => $treasury->number, 'amount' => ['amount' => '30', 'unit' => $c->asset()], 'to' => $clara->formatted(), 'purpose' => 'Gehalt']);
        self::assertAmount('30', $c->balance($clara));
        self::hidden($treasurer->get('wirtschaft/zoll/saetze'), 'Satz speichern');
    }

    /** @return array<string, list<string>> Oberpunkte der Wirtschaft mit ihren Unterpunkten */
    private static function menu(Browser $browser): array
    {
        $browser->get('');
        $context = $browser->page?->context;
        self::assertNotNull($context);
        $menu = [];
        foreach ($context->node->ui()->menu($context) as $group) {
            foreach ($group['items'] as $item) {
                if (\preg_match('/^(bank|wisim)-/', $item['key'])) {
                    $menu[$item['title']] = \array_column($item['sub'], 'title');
                }
            }
        }

        return $menu;
    }

    /** Das Menü zeigt nur, was in der gewählten Tiefe gebraucht wird. */
    public function testMenuFollowsTheDepth(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        $c->figure('Clara');
        $full = self::menu($c->browser('Clara'));
        self::assertSame(['Lager', 'Produktion'], $full['Unternehmen']);
        self::assertSame(['Kredite', 'Banken und Währung'], $full['Konten']);
        self::assertArrayHasKey('Steuern und Zoll', $full);

        $c->depth('accounts');
        $accounts = self::menu($c->browser('Clara'));
        self::assertSame([], $accounts['Unternehmen']);
        self::assertSame(['Kredite', 'Banken und Währung'], $accounts['Konten']);
        self::assertArrayNotHasKey('Steuern und Zoll', $accounts);

        // Ohne Kontobuch bleibt der Kredit von Hand. Er rückt selbst ins Menü.
        $c->depth('manual');
        $manual = self::menu($c->browser('Clara'));
        self::assertArrayNotHasKey('Konten', $manual);
        self::assertArrayHasKey('Kredite', $manual);
        self::assertArrayNotHasKey('Banken und Währung', $manual);
        self::assertArrayHasKey('Banken und Währung', self::menu($c->gameMaster()), 'Die Spielleitung richtet hier Banken ein.');
    }
}
