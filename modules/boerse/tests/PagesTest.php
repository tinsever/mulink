<?php

declare(strict_types=1);

namespace MuLink\Boerse\Tests;

use MuLink\Boerse\Boerse;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\World;
use MuLink\WiSim\Tests\Country;

require_once __DIR__ . '/BoerseCase.php';

/** Bedient die Börse wie im Browser, von der Einrichtung bis zur Dividende. */
final class PagesTest extends BoerseCase
{
    private static function see(string $html, string ...$texts): void
    {
        foreach ($texts as $text) {
            self::assertStringContainsString($text, \html_entity_decode(\strip_tags($html)));
        }
    }

    public function testFromFoundationToDividend(): void
    {
        $c = $this->country('Navaria', 'accounts', 'NAD');
        $master = $c->gameMaster();
        $c->node->modules()->setActive($c->state, 'boerse', true);
        self::see($master->get('boerse'), 'noch keine Börse');
        $master->follow('#^boerse/verwaltung#');
        self::see($master->submit('Börse eröffnen'), 'Die Börse ist eröffnet', 'Alles stimmt überein');
        $module = $c->node->modules()->find('boerse');
        self::assertInstanceOf(Boerse::class, $module);
        $exchange = $c->node->entities()->local($module->venue()->entityId($c->state));
        $fees = $c->account($exchange);
        $master->get('boerse/verwaltung');
        self::see($master->submit('Speichern', ['fee' => '1,5']), 'Für Gebühren braucht die Börse ein Konto');
        self::see($master->submit('Speichern', ['fee' => '1,5', 'feeAccount' => $fees->number]), 'Gespeichert');

        $annaFigure = $c->figure('Anna');
        $bertFigure = $c->figure('Bert');
        $company = $c->company('Brauerei Navhafen', $annaFigure, true);
        $c->account($annaFigure);
        $c->account($bertFigure, '1000');
        $anna = $c->browser('Anna');
        $bert = $c->browser('Bert');

        // Zulassung
        $anna->get('boerse');
        $anna->follow('#^boerse/emittent$#');
        $anna->follow('#^boerse/emittent/aktie#');
        self::see($anna->submit('Zulassung beantragen', ['name' => 'Brauerei Navhafen', 'symbol' => 'b!']), 'Das Kürzel hat 2 bis 8 Zeichen');
        self::see($anna->submit('Zulassung beantragen', ['symbol' => 'brau', 'description' => 'Wir brauen **Bier**.']), 'Der Antrag liegt bei der Börse');
        $id = $anna->page->context->param('id');
        self::assertSame(404, (function () use ($bert, $id): int { $bert->get('boerse/wertpapier/' . $id); return $bert->page->status; })());
        self::see($master->get('boerse/verwaltung'), 'Antrag: Brauerei Navhafen (BRAU)');
        self::see($master->submit('Zulassen'), 'Zugelassen');

        // Emission
        $anna->get('boerse/emittent/' . $id);
        self::see($anna->submit('Emission starten', ['quantity' => '50', 'price' => '10,00', 'minimum' => '20']), 'Die Zeichnung läuft');
        $bert->get('boerse');
        $bert->follow('#^boerse/wertpapier/#');
        self::see($bert->submit('Zeichnen', ['units' => '500']), 'Möglich sind 1 bis 50 Stück');
        self::see($bert->submit('Zeichnen', ['units' => '30']), 'Gezeichnet');
        self::see($bert->get('boerse/auftraege'), 'Brauerei Navhafen', 'Gezeichnet');
        $anna->get('boerse/emittent/' . $id);
        self::see($anna->html, '30 Stück von 1 Anleger');
        self::see($anna->submit('Jetzt zuteilen'), 'Die Stücke sind zugeteilt');
        self::see($bert->get('boerse/depot'), 'Brauerei Navhafen', '300,00 NAD');

        // Gründeranteile einliefern und verkaufen
        $anna->get('boerse/depot');
        self::see($anna->submit('Eröffnen'), 'Das Depot ist eröffnet');
        self::see($anna->submit('Einliefern', ['count' => '200']), 'nur 100 Anteile');
        self::see($anna->submit('Einliefern', ['count' => '40']), 'handelbar');
        $anna->get('boerse/wertpapier/' . $id);
        self::see($anna->submit('Auftrag erteilen', ['side' => 'sell', 'quantity' => '41', 'price' => '11']), 'Nicht gedeckt: Im Depot sind 40 Stück');
        self::see($anna->submit('Auftrag erteilen', ['side' => 'sell', 'quantity' => '20', 'price' => '11']), 'Der Auftrag steht im Orderbuch');
        $bert->get('boerse/wertpapier/' . $id);
        self::see($bert->html, '11,00');
        self::see($bert->submit('Auftrag erteilen', ['quantity' => '100', 'price' => '11']), 'Nicht gedeckt: Auf dem Konto sind 700,00 NAD verfügbar, der Auftrag braucht 1.116,50 NAD einschließlich Gebühr.');
        self::see($bert->submit('Auftrag erteilen', ['quantity' => '25', 'price' => '11']), 'Sofort ausgeführt: 20 Stück. Der Rest steht im Orderbuch.');
        $bert->get('boerse/auftraege');
        self::see($bert->submit('Streichen'), 'Der Auftrag ist gestrichen');
        self::see($bert->html, 'Durchschnittspreis', '11,00 NAD');
        self::see($c->browser('Anna')->get('mitteilungen'), 'Verkauft: 20 BRAU');

        // Dividende auf 130 Aktien: 30 + 20 Bert, 20 Anna im Depot, 60 Anna im Firmenregister
        $anna->get('boerse/emittent/' . $id);
        self::see($anna->submit('Dividende beschließen', ['per' => '0,50']), 'Die Dividende ist gezahlt');
        self::see($bert->get('boerse/depot'), 'Dividende: Bert', '25,00 NAD');
        self::see($bert->get('adressbuch/' . $company->id), 'An der Börse');

        // Anleihe des Unternehmens
        $anna->get('boerse/emittent/anleihe');
        self::see($anna->submit('Zulassung beantragen', ['name' => 'Bieranleihe', 'symbol' => 'BIER1', 'maturity' => '2020-01-01']), 'Die Fälligkeit muss in der Zukunft liegen');
        $accounts = \array_values(\array_filter($c->wisim->ledger()->accounts($c->state, ['holders' => [$company->id]]), static fn ($a): bool => $a->kind === 'current'));
        self::see($anna->submit('Zulassung beantragen', ['maturity' => \gmdate('Y-m-d', $this->w->clock->now() + 400 * 86400), 'account' => $accounts[0]->number]), 'Der Antrag liegt bei der Börse');
        $master->get('boerse/verwaltung');
        self::see($master->submit('Ablehnen', ['reason' => 'Erst nach der nächsten Prüfung']), 'Abgelehnt');
        self::see($anna->get('boerse/emittent'), 'Erst nach der nächsten Prüfung');

        // Aussetzen und fortsetzen
        self::see($master->submit('Handel aussetzen', ['reason' => 'Prüfung der Bücher']), 'Der Handel ist ausgesetzt');
        self::see($bert->get('boerse/wertpapier/' . $id), 'Prüfung der Bücher');
        self::see($master->submit('Handel fortsetzen'), 'Der Handel läuft wieder');

        $this->w->run(2, 90000);
        foreach (['Anna' => $anna, 'Bert' => $bert, 'Spielleitung' => $master] as $who => $browser) {
            self::assertGreaterThan(3, $browser->crawl($who, 'boerse'));
        }
        $guest = new Browser($c->node, $c->state, new \MuLink\Tests\Support\TestSession(null));
        self::see($guest->get('boerse/wertpapier/' . $id), 'Zum Handeln meldest du dich mit einer Figur an');
        self::assertSame([], $module->depots()->audit($c->state));
        self::assertSame([], $this->w->errors);
    }

    /** Börse mit Clara als Leitung. @return array{Country, Entity} */
    private function staffed(): array
    {
        $c = $this->country('Navaria', 'accounts', 'NAD');
        $c->node->modules()->setActive($c->state, 'boerse', true);
        $exchange = World::office($c->node, $c->state, 'Börse Navaria', 'Börsenleitung', $c->figure('Clara'), ['*']);
        self::boerse($c)->venue()->open($c->state, $exchange, $c->asset());
        self::boerse($c)->venue()->configure($c->state, '0', '', false, true);

        return [$c, $exchange];
    }

    /** Die Vorlagen nennen nur Befugnisse, die es gibt, und reichen von der Zulassung bis zum Handel. */
    public function testWithoutAnExchangeEveryPathLeadsToTheOverview(): void
    {
        $c = $this->country('Navaria', 'accounts', 'NAD');
        $c->node->modules()->setActive($c->state, 'boerse', true);
        $c->figure('Anna');
        $anna = $c->browser('Anna');
        self::assertStringNotContainsString('boerse/depot', $anna->get('boerse'), 'Ohne Börse gibt es keine Karteikarte „Depot“.');
        foreach (['boerse/depot', 'boerse/auftraege', 'boerse/emittent', 'boerse/emittent/aktie', 'boerse/wertpapier/' . \str_repeat('a', 8)] as $route) {
            self::see($anna->get($route), 'noch keine Börse');
            self::assertSame(200, $anna->page->status, $route);
        }
    }

    public function testOfficeTemplatesCoverTheWork(): void
    {
        [$c, $exchange] = $this->staffed();
        $module = self::boerse($c);
        $module->venue()->configure($c->state, '0', '', true, true);
        $offices = \array_intersect_key($c->node->modules()->offices($c->state), ['boersenleitung' => 1, 'wertpapiere' => 1]);
        self::assertCount(2, $offices);
        foreach ($offices as $key => $office) {
            self::assertSame([], \array_diff($office['scopes'], \array_keys($c->node->authority()->scopes($c->state))), $key);
            self::assertArrayHasKey($key, $c->node->authority()->templates($c->state, 'institution'));
        }
        $company = $c->company('Brauerei Navhafen', $c->figure('Anna'), true);
        $browser = [];
        foreach ([['boersenleitung', $exchange, 'Olga'], ['wertpapiere', $company, 'Milan']] as [$key, $body, $figure]) {
            $gm = $c->gameMaster();
            $gm->get("behoerden/{$body->id}/aemter/neu", ['vorlage' => $key]);
            $gm->submit('Amt schaffen');
            $positions = \array_column($c->node->authority()->positions($body->id), 'id', 'title');
            $c->node->authority()->appoint($c->state, $positions[$offices[$key]['office']], $c->figure($figure), Actor::system());
            $browser[$key] = $c->browser($figure);
        }
        $issuer = $browser['wertpapiere'];
        $issuer->get('boerse/emittent/aktie');
        self::see($issuer->submit('Zulassung beantragen', ['issuer' => $company->id, 'name' => 'Brauerei Navhafen', 'symbol' => 'BRAU']), 'Der Antrag liegt bei der Börse');
        self::assertStringNotContainsString('Zulassen', $issuer->get('boerse/verwaltung'));
        $browser['boersenleitung']->get('boerse/verwaltung');
        self::see($browser['boersenleitung']->submit('Zulassen'), 'Zugelassen');
        $issuer->get('boerse/emittent/' . $module->securities()->all($c->state)[0]['id']);
        // Milan ist angestellt. Über neue Aktien entscheidet Anna, der die Firma gehört.
        self::see($issuer->submit('Emission starten', ['quantity' => '50', 'price' => '10,00']), 'Dein Vorschlag liegt bei den Eigentümern');
        self::assertSame([], $module->issues()->open($c->state));
        $anna = $c->browser('Anna');
        self::see($anna->get('wirtschaft/unternehmen/' . $company->id), '50 neue Aktien BRAU zu 10');
        self::see($anna->submit('Zustimmen'), 'Der Vorschlag ist angenommen');
        self::assertSame(50, (int)$module->issues()->open($c->state)[0]['quantity']);
    }

    /** Die Börse verwahrt Aktien für andere. Über die Firmenseite kann niemand sie weggeben oder dorthin übertragen. */
    public function testSharesInCustodyStayOutOfTheRegister(): void
    {
        [$c, $exchange] = $this->staffed();
        $anna = $this->trader($c, 'Anna');
        [$company, $security] = $this->listed($c, $anna[0]);
        $page = $c->browser('Clara');
        $page->get('wirtschaft/unternehmen/' . $company->id);
        self::assertStringNotContainsString('Anteile übertragen', $page->html);
        $page->post('wirtschaft/unternehmen/' . $company->id, ['_form' => 'shares', 'from' => $exchange->id, 'to' => 'clara@navaria.example', 'shares' => '100']);
        self::assertBooks($c);
        self::assertAmount('100', self::units($c, $anna[2], $security));

        // Auch der umgekehrte Weg führt nur über das Depot.
        $second = $c->company('Mühle', $anna[0]);
        $page = $c->browser('Anna');
        $page->get('wirtschaft/unternehmen/' . $second->id);
        self::see($page->submit('Anteile übertragen', ['to' => $exchange->address, 'shares' => '10']), 'Depot');
        self::assertSame(100, $c->wisim->companies()->sharesOf($c->state, $second->id, $anna[0]->id));
    }

    /** Ein Depot sperrt die Börse auf ihrer eigenen Seite. Ein nachgebautes Formular ändert daran nichts. */
    public function testForgedFormDoesNotFreezeADepot(): void
    {
        [$c] = $this->staffed();
        $depot = $this->trader($c, 'Anna')[2];
        $page = $c->browser('Clara');
        self::assertStringNotContainsString('Konto sperren', $page->get('bank/konten/' . $depot->number));
        $page->post('bank/konten/' . $depot->number, ['_form' => 'status', 'status' => 'frozen']);
        self::assertSame('active', $c->wisim->ledger()->get($c->state, $depot->number)->status);
    }

    /** Anna gründet und lässt ihre Firma zu, hat aber noch kein Depot. Die Seite sagt, wo ihre Anteile sind. */
    public function testFounderWithoutADepotFindsTheShares(): void
    {
        [$c] = $this->staffed();
        $anna = $c->figure('Anna');
        $company = $c->company('Brauerei', $anna, true);
        self::boerse($c)->securities()->apply($c->state, Actor::figure($anna), $company, ['kind' => 'share', 'symbol' => 'BRAU', 'name' => 'Brauerei']);
        $page = $c->browser('Anna');
        self::see($page->get('boerse/depot'), 'Im Firmenregister stehen Anteile', '100 BRAU (Anna)', 'Eröffne unten ein Depot');
        $page->submit('Eröffnen');
        self::assertStringNotContainsString('Eröffne unten ein Depot', $page->get('boerse/depot'));
        self::see($page->submit('Einliefern', ['count' => '100']), 'handelbar');
    }

    /** Milan will an einer Börse im Ausland handeln. Konto und Depot beantragt Milan mit zwei Knöpfen, die Bank steht schon da. */
    public function testAccountsAbroadStartWithTheRightBank(): void
    {
        [$c] = $this->staffed();
        $s = $this->country('Sorben', 'manual');
        $s->node->modules()->setActive($s->state, 'boerse', true);
        $this->connect($c, $s);
        $this->listed($c, $c->figure('Anna'));
        $this->w->run(3, 86400);
        $s->figure('Milan');
        $page = $s->browser('Milan');
        foreach (['Girokonto dort eröffnen' => 'current', 'Depot dort eröffnen' => 'depot'] as $title => $kind) {
            self::see($page->get('boerse/ausland'), $title);
            $page->follow("#^vorgaenge/neu/bank.account.*accountKind={$kind}#");
            self::assertStringContainsString($c->bank()->address, $page->html);
            self::assertStringContainsString('name="accountKind" value="' . $kind . '" checked', $page->html);
            $page->submit('Absenden');
            $this->w->run(3, 60);
        }
        $cases = $s->cases('bank.account');
        self::assertSame(['active', 'active'], \array_map(static fn ($case): string => $case->status, $cases));
        self::assertStringNotContainsString('dort eröffnen', $page->get('boerse/ausland'));
    }

    public function testApi(): void
    {
        $c = $this->country('Navaria', 'accounts', 'NAD');
        $c->node->modules()->setActive($c->state, 'boerse', true);
        $module = $c->node->modules()->find('boerse');
        self::assertInstanceOf(Boerse::class, $module);
        $venue = $c->node->entities()->create($c->state, 'institution', 'Börse Navaria');
        $module->venue()->open($c->state, $venue, $c->asset());
        $module->venue()->configure($c->state, '0', '', false, true);
        $anna = $c->figure('Anna');
        $c->account($anna, '100');
        $company = $c->company('Brauerei', $anna, true);
        $id = $module->securities()->apply($c->state, Actor::figure($anna), $company, ['kind' => 'share', 'symbol' => 'BRAU', 'name' => 'Brauerei']);
        $module->depots()->deposit($c->state, Actor::figure($anna), $id, $module->depots()->open($c->state, $anna)->number, 100, 'test');
        $app = $c->node->apps()->create($c->state, $anna, 'Händler', ['boerse.trade'], ['exchange.*']);
        $call = function (string $path, ?array $body = null) use ($c, $app): array {
            $response = $this->w->network->send($body === null ? 'GET' : 'POST', "https://{$c->state->address}/{$c->state->handle}/mulink/api?path={$path}", $body === null ? '' : \json_encode($body), ['Authorization' => 'Bearer ' . $app['token'], 'Content-Type' => 'application/json']);

            return [$response->status, \json_decode($response->body, true)];
        };
        $order = ['id' => '11111111-1111-4111-8111-111111111111', 'security' => 'BRAU', 'side' => 'sell', 'quantity' => 10, 'price' => '2.50'];
        [$status, $placed] = $call('boerse/orders', $order);
        self::assertSame([201, 'open'], [$status, $placed['status']]);
        self::assertSame($placed['id'], $call('boerse/orders', $order)[1]['id']);
        self::assertCount(1, $call('boerse/orders')[1]['orders']);
        self::assertSame(10, $call('boerse/securities/BRAU')[1]['asks'][0]['quantity']);
        self::assertSame(90, $call('boerse/depots')[1]['depots'][0]['positions'][0]['available']);
        [$status, $error] = $call('boerse/orders', ['quantity' => 95, 'id' => null] + $order);
        self::assertSame([422, 'insufficient_stock'], [$status, $error['error']['code']]);
        self::assertSame('cancelled', $call("boerse/orders/{$placed['id']}/cancel", [])[1]['status']);
        self::assertSame(404, $call('boerse/orders/22222222-2222-4222-8222-222222222222')[0]);
        self::assertSame('BRAU', $call('boerse')[1]['securities'][0]['symbol']);
    }
}
