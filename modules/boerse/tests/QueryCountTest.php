<?php

declare(strict_types=1);

namespace MuLink\Boerse\Tests;

use MuLink\Bank\Account;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Storage\Connection;
use MuLink\Support\Codec;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\CountingConnection;
use MuLink\Tests\Support\World;
use MuLink\WiSim\Tests\Country;

require_once __DIR__ . '/BoerseCase.php';

/** Keine Liste der Wirtschaft und der Börse stellt je Zeile eigene Abfragen. Auf Webspace steht die Datenbank oft auf einem anderen Rechner. */
final class QueryCountTest extends BoerseCase
{
    private Country $c;

    /** @var array{Entity, Account, Account} Lena handelt mit allen, dazu Girokonto und Depot */
    private array $lena;

    private Entity $shop;

    private string $good;

    private string $recipe;

    private int $filled = 0;

    /** @var array<string, string> Zweck → Adresse eines Vorgangs mit wenigen oder vielen Zeilen */
    private array $long = [];

    protected function tearDown(): void
    {
        World::$wrap = null;
    }

    private function begin(): void
    {
        World::$wrap = static fn (Connection $db): Connection => new CountingConnection($db);
        $this->c = $c = $this->market();
        $c->depth('full');
        $this->lena = $this->trader($c, 'Lena', '1000000');
        $this->shop = $c->company('Kontor', $this->lena[0], true);
        $c->wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $c->account($this->shop)->number, '1000000', 'Startgeld');
        $c->account($c->bank(), '1000000');
        $this->good = $c->wisim->goods()->create($c->state, 'Bier', 'Kiste', 'beverages');
        $c->wisim->stock()->move($c->state, 'anfang', $this->shop->id, $this->good, '100000', ['text' => 'Anfangsbestand']);
        $c->wisim->market()->save($c->state, $this->shop->id, $this->good, ['price' => '2', 'asset' => $c->asset(), 'active' => true]);
        $this->recipe = $c->wisim->production()->saveRecipe($c->state, null, 'Umfüllen', [['good' => $this->good, 'quantity' => '1']], [['good' => $this->good, 'quantity' => '1']], 24, '0');
    }

    /** @return array{name: string, quantity: string, unit: string, category: string, unitPrice: array{amount: string, currency: string, issuer: string}} */
    private function item(string $name): array
    {
        return ['name' => $name, 'quantity' => '1', 'unit' => 'Kiste', 'category' => 'beverages', 'unitPrice' => $this->c->money('2')];
    }

    /** Verlängert jede Liste um so viele Zeilen, immer mit anderen Beteiligten. */
    private function fill(int $rows): void
    {
        $c = $this->c;
        $wisim = $c->wisim;
        $boerse = self::boerse($c);
        [$lena, $account, $depot] = $this->lena;
        $actor = Country::actor($lena);
        for ($i = $this->filled; $i < $this->filled + $rows; $i++) {
            $trader = [$person] = $this->trader($c, "Person {$i}", '10000');
            [$company, $security] = $this->listed($c, $person, "AK{$i}");
            // Konten, Umsätze, Währungen, Banken
            $wisim->banks()->openAccount($c->state, $c->bank()->id, $lena, title: "Kasse {$i}");
            $wisim->payments()->transfer($c->state, $actor, ['from' => $account->number, 'to' => $trader[1]->number, 'amount' => '1', 'asset' => $c->asset(), 'purpose' => "Zahlung {$i}"]);
            $wisim->banks()->create($c->state, $c->node->entities()->create($c->state, 'bank', "Bank {$i}"));
            $wisim->ledger()->hold($c->state, "test:{$i}", $account->number, $c->asset(), '1', ['text' => "Vormerkung {$i}"]);
            // Waren, Lager, Markt
            $good = $wisim->goods()->create($c->state, "Ware {$i}", 'Kiste', $wisim->goods()->category($c->state, "gruppe-{$i}", "Gruppe {$i}"));
            foreach ([$this->shop, $company] as $n => $holder) {
                $wisim->stock()->move($c->state, "test:{$i}:{$n}", $holder->id, $good, '100', ['text' => 'Anfangsbestand']);
                $wisim->market()->save($c->state, $holder->id, $good, ['price' => '3', 'asset' => $c->asset(), 'active' => true]);
            }
            $wisim->stock()->move($c->state, "test:{$i}:bier", $this->shop->id, $this->good, '1', ['text' => "Zugang {$i}"]);
            $wisim->customs()->setRule($c->state, 'vat', "gruppe-{$i}", '', '7');
            $wisim->customs()->sanction($c->state, Actor::system(), ['kind' => 'entity', 'id' => $c->node->entities()->create($c->state, 'person', "Schmuggler {$i}")->id, 'reason' => 'Schmuggel']);
            // Produktion
            $wisim->production()->savePlant($c->state, null, $this->shop->id, ['name' => "Betrieb {$i}", 'recipe' => $wisim->production()->saveRecipe($c->state, null, "Rezept {$i}", [['good' => $good, 'quantity' => '1']], [['good' => $good, 'quantity' => '1']], 24, '1'), 'capacity' => 10]);
            $wisim->stock()->move($c->state, "test:{$i}:werk", $company->id, $this->good, '10', ['text' => 'Zutaten']);
            $wisim->production()->start($c->state, $wisim->production()->savePlant($c->state, null, $company->id, ['name' => "Werk {$i}", 'recipe' => $this->recipe, 'capacity' => 10]), 1);
            // Bestellungen, Rechnungen, Kredite
            $wisim->trade()->place($c->state, $actor, $lena->id, $company->id, [$this->item("Ware {$i}")]);
            $wisim->trade()->place($c->state, Country::actor($person), $person->id, $this->shop->id, [$this->item('Bier')]);
            $wisim->invoices()->issueTo($c->state, Country::actor($person), $company->id, $lena->id, [$this->item("Ware {$i}")]);
            $paid = $wisim->invoices()->issueTo($c->state, $actor, $this->shop->id, $person->id, [$this->item('Bier')]);
            $wisim->invoices()->pay($c->state, Country::actor($person), $paid->id, $trader[1]->number);
            $wisim->loans()->apply($c->state, $actor, $lena->id, $c->bank()->id, $c->asset(), '100', "Vorhaben {$i}");
            $loan = $wisim->loans()->apply($c->state, Country::actor($person), $person->id, $c->bank()->id, $c->asset(), '100', "Vorhaben {$i}");
            $c->act($loan->id, $c->bank(), 'offer', ['annualRate' => '6', 'installments' => 3, 'interval' => 'week']);
            $c->act($loan->id, $person, 'accept');
            $wisim->loans()->payOut($c->state, Actor::system(), $loan->id);
            // Anteile und Börse
            $wisim->companies()->issueShares($c->state, $this->shop->id, $person->id, 1, "test:{$i}");
            $wisim->companies()->issueShares($c->state, $company->id, $lena->id, 1, "test:{$i}");
            self::order($c, $trader, $security, 'sell', 5, '10');
            self::order($c, $this->lena, $security, 'buy', 6, '10');
            self::order($c, $trader, $security, 'sell', 1, (string)(20 + $i));
            self::order($c, $this->lena, $security, 'buy', 1, (string)(20 + $i));
            self::order($c, $trader, $security, 'sell', 1, (string)(30 + $i));
            $first = $boerse->securities()->all($c->state)[0];
            self::order($c, $trader, $first['id'], 'buy', 1, '0.' . (10 + $i));
            $boerse->securities()->recordPrice($c->state, $first['id'], (string)(5 + $i % 3), 1, '5');
            $boerse->issues()->start($c->state, Country::actor($person), $security, ['id' => Codec::uuid(), 'price' => '5', 'quantity' => 100, 'minimum' => 0, 'closes' => $this->w->clock->now() + 86400 * 20, 'account' => $c->account($company)->number]);
            $issue = $boerse->issues()->running($c->state, $security);
            $boerse->issues()->subscribe($c->state, $actor, $issue['id'], ['id' => Codec::uuid(), 'client' => $lena->id, 'depot' => $depot->number, 'account' => $account->number, 'quantity' => 1]);
            $c->account($company, '1000');
            $boerse->distributions()->declare($c->state, Country::actor($person), $security, ['id' => Codec::uuid(), 'per' => '0.5', 'account' => $c->account($company)->number, 'due' => null]);
        }
        $this->filled += $rows;
        $this->w->run(2);
        $items = \array_map(fn (int $i): array => $this->item("Posten {$i}"), \range(1, \min(40, $rows)));
        $this->long = [
            'wirtschaft/bestellungen' => 'wirtschaft/bestellungen/' . $wisim->trade()->place($c->state, $actor, $lena->id, $this->shop->id, $items)->id,
            'wirtschaft/rechnungen' => 'wirtschaft/rechnungen/' . $wisim->invoices()->issueTo($c->state, $actor, $this->shop->id, $lena->id, $items)->id,
        ];
    }

    /** Art der Seite ohne Kennungen, Nummern und Werte. */
    private static function kind(string $link): string
    {
        return (string)\preg_replace(['/mn_[a-z0-9.]+/', '/[0-9a-f]{8}-[0-9a-f-]{27}/', '/[0-9a-f]{40,}/', '/[A-Z]{4}\d{10}/', '/=[^&]*/'], ['*', '*', '*', '*', '=*'], $link);
    }

    /** Von jeder Art von Seite eine. @return array<string, string> */
    private function routes(Browser $browser): array
    {
        $browser->open('');
        $routes = ['wirtschaft' => 'wirtschaft', 'boerse' => 'boerse'];
        foreach ($browser->page->context->node->ui()->menu($browser->page->context) as $group) {
            foreach ($group['items'] as $item) {
                foreach ([$item, ...$item['sub']] as $entry) {
                    if (\preg_match('#^(wirtschaft|boerse)#', $entry['route']) === 1) {
                        $routes[self::kind($entry['route'])] = $entry['route'];
                    }
                }
            }
        }
        for ($i = 0; $i < \count($routes); $i++) {
            $browser->open(\array_values($routes)[$i]);
            foreach ($browser->links() as $next) {
                if (\preg_match('#^(wirtschaft|boerse)#', $next) === 1 && !\str_contains($next, 'seite=')) {
                    $routes[self::kind($next)] ??= $next;
                }
            }
        }

        return $routes;
    }

    /** Zählt die Abfragen wie in einem frischen Prozess. Der erste Aufruf legt an, was es danach gibt, etwa ein Konto der Bank. */
    private function queries(callable $work): int
    {
        $work();
        $this->c->node->entities()->forget();
        CountingConnection::$count = 0;
        CountingConnection::$seen = [];
        $work();

        return CountingConnection::$count;
    }

    /** @return callable(string): void */
    private static function reader(Browser $browser): callable
    {
        return static function (string $link) use ($browser): void {
            $browser->open($link);
            self::assertSame(200, $browser->page->status ?? 200, $link);
        };
    }

    /** Die häufigsten Abfragen der letzten Messung. */
    private static function repeated(): string
    {
        \arsort(CountingConnection::$seen);
        $lines = [];
        foreach (\array_slice(CountingConnection::$seen, 0, 4, true) as $sql => $times) {
            $lines[] = "{$times} mal " . \mb_substr((string)\preg_replace('/\s+/', ' ', $sql), 0, 140);
        }

        return \implode(' | ', $lines);
    }

    public function testListsAskOnceNoMatterHowLong(): void
    {
        $this->begin();
        $this->fill(3);
        $few = [];
        foreach (['Lena' => $this->c->browser('Lena'), 'Spielleitung' => $this->c->gameMaster()] as $who => $browser) {
            foreach ($this->routes($browser) + \array_combine(\array_map(static fn (string $kind): string => $kind . ' lang', \array_keys($this->long)), $this->long) as $kind => $link) {
                $few["{$who}: {$kind}"] = [self::reader($browser), $link];
            }
        }
        $call = $this->c->app($this->lena[0], ['*']);
        foreach (['bank/accounts', "bank/accounts/{$this->lena[1]->number}/entries&limit=200", 'wisim/stock', 'wisim/goods', 'wisim/offers', 'bank/rates', 'wisim/loans', 'wisim/statistics'] as $path) {
            $few["Schnittstelle: {$path}"] = [static fn (string $link) => self::assertSame(200, $call('GET', $link)['status'], $link), $path];
        }
        foreach (['', '/orders', '/depots'] as $path) {
            $few["Schnittstelle: boerse{$path}"] = [static fn (string $link) => self::assertSame(200, $call('GET', $link)['status'], $link), 'boerse' . $path];
        }
        $before = \array_map(fn (array $page): int => $this->queries(static fn () => $page[0]($page[1])), $few);
        $this->fill(20);
        $grown = [];
        foreach ($few as $name => [$open, $link]) {
            $link = \str_ends_with($name, ' lang') ? $this->long[\substr($name, \strpos($name, ': ') + 2, -5)] : $link;
            $after = $this->queries(static fn () => $open($link));
            if (\str_ends_with($name, ': wirtschaft')) {
                // Für „Zu erledigen“ prüft die Bibliothek die Rechte bei jedem Beteiligten einzeln.
                $after -= CountingConnection::$seen['SELECT * FROM {entity} WHERE id = ?'] ?? 0;
            }
            if ($after > $before[$name] + 3) {
                $grown[] = "{$name}: {$before[$name]} → {$after}, vor allem " . self::repeated();
            }
        }
        self::assertSame([], $grown);
        self::assertGreaterThan(90, \count($few));
    }

    public function testStatementIsReadInOneGo(): void
    {
        $this->begin();
        [$lena, $account] = $this->lena;
        $ledger = $this->c->wisim->ledger();
        for ($i = 0; $i < 60; $i++) {
            $ledger->transfer($this->c->state, "test:{$i}", $account->number, $this->c->account($this->c->figure("Person {$i}"))->number, $this->c->asset(), '1', ['text' => "Zahlung {$i}"]);
        }
        $browser = $this->c->browser('Lena');
        self::assertLessThan(30, $this->queries(static fn () => $browser->get("bank/konten/{$account->number}")));
        self::assertLessThan(15, $this->queries(static fn () => $browser->get("bank/konten/{$account->number}/auszug")));
        self::assertSame(62, \substr_count($browser->response->body, "\n"), 'Überschrift, Startgeld und 60 Zahlungen');
        self::assertStringContainsString('"Zahlung 59";"Person 59";-1;', $browser->response->body);
        self::assertStringContainsString('"Zahlung 0";"Person 0";-1;', $browser->response->body);
    }

    /** Der Zwischenspeicher einer Seite gilt nie für eine Buchung. */
    public function testBookingsReadAfresh(): void
    {
        $this->begin();
        $c = $this->c;
        $wisim = $c->wisim;
        $boerse = self::boerse($c);
        $wisim->reading(function () use ($c, $wisim, $boerse): void {
            self::assertTrue($wisim->isReading());
            self::assertSame('Bier', $wisim->goods()->name($c->state, $this->good));
            self::assertSame(2, $wisim->currencies()->decimals($c->state, $c->asset()));
            self::assertSame('open', $boerse->venue()->get($c->state)['status']);
            $c->node->db->transaction(function () use ($c, $wisim, $boerse): void {
                self::assertFalse($wisim->isReading());
                $c->node->db->update('wisim_good', ['name' => 'Malzbier'], ['id' => $this->good]);
                $c->node->db->update('bank_currency', ['decimals' => 3], ['asset' => $c->asset()]);
                $c->node->db->update('boerse_venue', ['status' => 'closed'], ['state_id' => $c->state->id]);
                self::assertSame('Malzbier', $wisim->goods()->name($c->state, $this->good));
                self::assertSame(3, $wisim->currencies()->decimals($c->state, $c->asset()));
                self::assertSame('closed', $boerse->venue()->get($c->state)['status']);
            });
        });
        self::assertFalse($wisim->isReading());
        self::assertSame('Malzbier', $wisim->goods()->name($c->state, $this->good));
    }
}
