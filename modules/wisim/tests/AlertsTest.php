<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Account;
use MuLink\Identity\Actor;
use MuLink\Services\Alert;
use MuLink\Tests\Support\World;

require_once __DIR__ . '/EconomyCase.php';

/** Was die Wirtschaft dem Lagebericht meldet, mit Grund und ohne fremde Firmeninterna. */
final class AlertsTest extends EconomyCase
{
    /** @return array<string, Alert> */
    private static function alerts(Country $c): array
    {
        $found = [];
        foreach ($c->node->alerts()->all($c->state) as $alert) {
            if (\str_starts_with($alert->id, 'wisim.')) {
                $found[$alert->id] = $alert;
            }
        }

        return $found;
    }

    private function days(int $days): void
    {
        $this->w->run($days * 2, 43200);
    }

    private static function text(string $html): string
    {
        return \html_entity_decode(\trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $html)))));
    }

    public function testShortageNamesThePlantAndItsMissingInput(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        $wisim = $c->wisim;
        $clara = $c->figure('Clara');
        $bakery = $c->company('Bäckerei Sonnenau', $clara, true);
        $c->account($bakery, '5000');
        $wisim->currencies()->issue($c->state, Actor::system(), $c->asset(), $wisim->households()->account($c->state)->number, '500000', 'Startgeld');
        $flour = $wisim->goods()->create($c->state, 'Mehl', 'Sack', 'raw-materials');
        $bread = $wisim->goods()->create($c->state, 'Brot', 'Laib', 'food');
        $recipe = $wisim->production()->saveRecipe($c->state, null, 'Brot backen', [['good' => $flour, 'quantity' => '1']], [['good' => $bread, 'quantity' => '10']], 24, '0');
        $plant = $wisim->production()->savePlant($c->state, null, $bakery->id, ['name' => 'Backstube', 'recipe' => $recipe, 'capacity' => 10, 'auto' => true]);
        $wisim->market()->save($c->state, $bakery->id, $bread, ['price' => '3', 'asset' => $c->asset(), 'active' => true]);
        $wisim->stock()->move($c->state, 'start', $bakery->id, $bread, '250', ['kind' => 'inventory', 'text' => 'Anfang']);
        $wisim->depth()->save($c->state, ['population' => 1000]);
        $wisim->households()->saveDemand($c->state, 'good', $bread, '0.1');
        $this->w->run();

        // Der Vorrat reicht zweieinhalb Tage, der dritte Tag ist noch kein Engpass.
        $this->days(4);
        self::assertSame([], self::alerts($c));
        $this->days(3);
        $alerts = \array_values(self::alerts($c));
        self::assertCount(1, $alerts);
        self::assertSame('Engpass: Brot', $alerts[0]->title);
        self::assertSame('danger', $alerts[0]->tone);
        self::assertSame('Die Haushalte bekommen nichts davon. Der Betrieb „Backstube“ steht. Es fehlt: Mehl.', $alerts[0]->text);
        self::assertSame('wirtschaft/produktion/betriebe/' . $plant, $alerts[0]->route);

        // Die eigene Firma und die Spielleitung sehen den Punkt, andere Firmen nicht.
        $nora = $c->figure('Nora');
        $c->company('Mühle Ostwind', $nora, true);
        foreach ([$c->gameMaster(), $c->browser('Clara')] as $browser) {
            self::assertStringContainsString('Engpass: Brot', self::text($browser->get('')));
            $browser->open($alerts[0]->route);
            self::assertSame(200, $browser->page?->status);
        }
        self::assertStringNotContainsString('Engpass: Brot', self::text($c->browser('Nora')->get('')));

        // Mit Mehl läuft der Betrieb wieder, und der Punkt verschwindet.
        $wisim->stock()->move($c->state, 'mehl', $bakery->id, $flour, '500', ['kind' => 'inventory', 'text' => 'Lieferung']);
        $this->days(3);
        self::assertSame([], self::alerts($c));
    }

    public function testShortageKnowsWhenMoneyOrOffersAreMissing(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        $wisim = $c->wisim;
        $clara = $c->figure('Clara');
        $shop = $c->company('Laden', $clara, true);
        $tea = $wisim->goods()->create($c->state, 'Tee', 'Dose', 'beverages');
        $wisim->market()->save($c->state, $shop->id, $tea, ['price' => '5', 'asset' => $c->asset(), 'active' => true]);
        $wisim->stock()->move($c->state, 'start', $shop->id, $tea, '100000', ['kind' => 'inventory', 'text' => 'Anfang']);
        $wisim->depth()->save($c->state, ['population' => 1000, 'publicSpending' => '0']);
        $wisim->households()->saveDemand($c->state, 'good', $tea, '0.1');
        $wisim->households()->saveDemand($c->state, 'category', 'food', '1');
        $this->w->run();
        $this->days(5);
        $texts = \array_column(self::alerts($c), 'text', 'title');
        self::assertStringContainsString('Den Haushalten fehlt das Geld.', $texts['Engpass: Tee']);
        self::assertStringContainsString('Niemand bietet sie zu einem üblichen Preis an.', $texts['Engpass: ' . $wisim->goods()->categoryTitle($c->state, 'food')]);
        self::assertStringContainsString('Tee', self::text($c->gameMaster()->get('lagebericht')));
    }

    public function testWaitingArrivalsAndImportNotes(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $account = $c->account($c->figure('Clara'));
        $bank = $c->bank();
        $partner = \substr($c->id, 0, -4) . 'aaaa.bank';
        $money = ['amount' => '999999', 'currency' => 'TAL', 'issuer' => $c->id];
        self::assertInstanceOf(Account::class, $account);
        self::assertFalse($c->wisim->arrivals()->receive($c->state, $account, $partner, $money, 'k1', ['text' => 'Zahlung von Geheimrat']));
        $alerts = self::alerts($c);
        self::assertSame(['wisim.arrivals:' . $bank->id], \array_keys($alerts));
        $alert = $alerts['wisim.arrivals:' . $bank->id];
        self::assertSame('warning', $alert->tone);
        self::assertStringNotContainsString('Geheimrat', $alert->title . $alert->text);
        self::assertSame('bank/banken/' . $bank->id, $alert->route);

        // Nur wer bei der Bank arbeitet, sieht den Eingang, dazu die Spielleitung.
        World::office($c->node, $c->state, 'Kasse', 'Leitung', $c->figure('Nora'), ['bank.manage']);
        self::assertStringNotContainsString('Zahlungseingang wartet', self::text($c->browser('Nora')->get('')));
        $position = $c->node->authority()->createPosition($c->state, $bank, 'Kasse', ['bank.manage']);
        $c->node->authority()->appoint($c->state, $position, $c->figure('Milan'), Actor::system());
        self::assertStringContainsString('Ein Zahlungseingang wartet', self::text($c->browser('Milan')->get('')));

        $c->wisim->arrivals()->decide($c->state, Actor::system('Test'), $bank->id, 'k1', false);
        $note = 'Für GUL gibt es keinen Kurs. Lege ihn unter „Währung und Kurse“ fest.';
        $c->wisim->depth()->save($c->state, ['nation' => ['sectors' => ['rohoel' => ['mode' => 'import', 'note' => $note], 'erz' => ['mode' => 'import', 'note' => $note], 'holz' => ['mode' => 'local', 'note' => 'alt'], 'stahl' => ['mode' => 'import', 'note' => '']]]]);
        $alerts = \array_values(self::alerts($c));
        self::assertCount(1, $alerts);
        self::assertSame('Die Einfuhr stockt: Rohöl, Eisenerz', $alerts[0]->title);
        self::assertSame($note, $alerts[0]->text);
        self::assertSame('bank/waehrung', $alerts[0]->route);
        $master = $c->gameMaster();
        $master->open($alerts[0]->route);
        self::assertSame(200, $master->page?->status);
    }
}
