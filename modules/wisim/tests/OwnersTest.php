<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Identity\Actor;
use MuLink\Identity\Entity;

require_once __DIR__ . '/EconomyCase.php';

/** Eine Firma gehört ihren Eigentümern. Eine angestellte Leitung führt sie, entscheidet aber nicht über das Eigentum. */
final class OwnersTest extends EconomyCase
{
    private Country $c;

    /** @var array<string, Entity> */
    private array $people = [];

    /** Jede Figur gibt es nur einmal. */
    private function person(string $name): Entity
    {
        return $this->people[$name] ??= $this->c->figure($name);
    }

    private function hire(Entity $body, string $name, string $scope = 'wisim.company'): void
    {
        $position = $this->c->node->authority()->createPosition($this->c->state, $body, "Leitung {$name}", [$scope]);
        $this->c->node->authority()->appoint($this->c->state, $position, $this->person($name), Actor::system());
    }

    /** @return array<string, int> */
    private function owners(Entity $company): array
    {
        $owners = [];
        foreach ($this->c->wisim->companies()->owners($this->c->state, $company->id) as $o) {
            $owners[$this->c->node->entities()->name($o['owner_id'])] = $o['shares'];
        }
        \ksort($owners);

        return $owners;
    }

    private function dissolved(Entity $company): bool
    {
        return $this->c->wisim->companies()->isDissolved($this->c->state, $company->id);
    }

    public function testManagerNeedsTheOwnersForNewSharesAndDissolution(): void
    {
        $this->c = $this->country('Navaria', 'accounts', 'NAD');
        $brewery = $this->c->company('Brauerei', $this->person('Clara'), true);
        $this->hire($brewery, 'Milan');
        $route = 'wirtschaft/unternehmen/' . $brewery->id;
        $milan = $this->c->browser('Milan');
        $milan->get($route);
        $milan->submit('Anteile ausgeben', ['to' => $this->person('Milan')->address, 'shares' => '999900']);
        self::assertStringContainsString('Dein Vorschlag liegt bei den Eigentümern', $milan->html);
        self::assertStringNotContainsString('Zustimmen', $milan->html);
        self::assertSame(['Clara' => 100], $this->owners($brewery));
        self::assertStringContainsString('999.900 neue Anteile für Milan', $this->c->notices('konto-clara'));
        $proposal = $this->c->wisim->consents()->open($this->c->state, $brewery->id)[0]['id'];
        $milan->post($route, ['_form' => 'vote', 'proposal' => $proposal, 'how' => 'yes']);
        self::assertSame(['Clara' => 100], $this->owners($brewery));

        $clara = $this->c->browser('Clara');
        $clara->get($route);
        $clara->submit('Ablehnen');
        self::assertStringContainsString('Der Vorschlag ist abgelehnt', $clara->html);
        self::assertStringContainsString('Vorschlag abgelehnt', $this->c->notices('konto-milan'));

        $milan->get($route);
        $milan->submit('Anteile ausgeben', ['to' => $this->person('Milan')->address, 'shares' => '10']);
        $clara->get($route);
        $clara->submit('Zustimmen');
        self::assertSame(['Clara' => 100, 'Milan' => 10], $this->owners($brewery));

        $milan->get($route);
        $milan->submit('Unternehmen auflösen');
        self::assertFalse($this->dissolved($brewery));
        $milan->get($route);
        $milan->submit('Zurückziehen');
        self::assertSame([], $this->c->wisim->consents()->open($this->c->state, $brewery->id));

        // Clara hat die Mehrheit und entscheidet ohne Umweg. Milan erfährt es als Miteigentümer.
        $clara->get($route);
        $clara->submit('Anteile ausgeben', ['to' => $this->person('Rudi')->address, 'shares' => '5']);
        self::assertSame(['Clara' => 100, 'Milan' => 10, 'Rudi' => 5], $this->owners($brewery));
        self::assertStringContainsString('5 neue Anteile für Rudi', $this->c->notices('konto-milan'));
        $clara->get($route);
        $clara->submit('Unternehmen auflösen');
        self::assertTrue($this->dissolved($brewery));
    }

    /** Clara und Rudi halten je die Hälfte. Keiner entscheidet allein, zusammen schon. */
    public function testEqualOwnersDecideTogether(): void
    {
        $this->c = $this->country('Navaria', 'accounts', 'NAD');
        $brewery = $this->c->company('Brauerei', $this->person('Clara'), true);
        $this->c->wisim->companies()->transferShares($this->c->state, $brewery->id, $this->person('Clara')->id, $this->person('Rudi')->id, 50, 'half');
        $clara = $this->c->browser('Clara');
        $clara->get('wirtschaft/unternehmen/' . $brewery->id);
        $clara->submit('Unternehmen auflösen');
        self::assertFalse($this->dissolved($brewery));
        $rudi = $this->c->browser('Rudi');
        self::assertStringContainsString('Clara: ja', $rudi->get('wirtschaft/unternehmen/' . $brewery->id));
        $rudi->submit('Zustimmen');
        self::assertTrue($this->dissolved($brewery));
    }

    /** Die Leitung einer Holding gibt deren Beteiligungen nicht allein weg. Wem die Holding gehört, dem gehört auch die Tochter. */
    public function testManagerCannotGiveAwayTheHoldingsOfACompany(): void
    {
        $this->c = $this->country('Navaria', 'accounts', 'NAD');
        $clara = $this->person('Clara');
        $holding = $this->c->company('Holding', $clara, true);
        $mill = $this->c->company('Mühle', $clara, true);
        $this->c->wisim->companies()->transferShares($this->c->state, $mill->id, $clara->id, $holding->id, 100, 'in');
        $this->hire($holding, 'Milan');
        self::assertTrue($this->c->wisim->consents()->controls($this->c->state, Actor::figure($clara), $mill->id));
        self::assertFalse($this->c->wisim->consents()->controls($this->c->state, Actor::figure($this->person('Milan')), $mill->id));

        $milan = $this->c->browser('Milan');
        $milan->get('wirtschaft/unternehmen/' . $mill->id);
        $milan->submit('Anteile übertragen', ['from' => $holding->id, 'to' => $this->person('Milan')->address, 'shares' => '100']);
        self::assertStringContainsString('Dein Vorschlag liegt bei den Eigentümern von Holding', $milan->html);
        self::assertSame(['Holding' => 100], $this->owners($mill));
        $page = $this->c->browser('Clara');
        $page->get('wirtschaft/unternehmen/' . $holding->id);
        self::assertStringContainsString('100 Anteile an Mühle gehen an Milan', $page->html);
        $page->submit('Zustimmen');
        self::assertSame(['Milan' => 100], $this->owners($mill));

        // Clara selbst braucht keine Zustimmung.
        $this->c->wisim->companies()->transferShares($this->c->state, $mill->id, $this->person('Milan')->id, $holding->id, 100, 'back');
        $page->get('wirtschaft/unternehmen/' . $mill->id);
        $page->submit('Anteile übertragen', ['from' => $holding->id, 'to' => $this->person('Rudi')->address, 'shares' => '40']);
        self::assertSame(['Holding' => 60, 'Rudi' => 40], $this->owners($mill));
    }

    /** Wem die Firma in einem anderen Staat gehört, der kann hier nicht abstimmen. Dann entscheidet die Spielleitung. */
    public function testGameMasterDecidesForOwnersAbroad(): void
    {
        $this->c = $this->country('Navaria', 'accounts', 'NAD');
        $ma = $this->country('Marodien', 'manual');
        $this->connect($this->c, $ma);
        $rudi = $ma->figure('Rudi');
        $this->c->meet($rudi);
        $brewery = $this->c->company('Brauerei', $this->person('Clara'), true);
        $this->c->wisim->companies()->transferShares($this->c->state, $brewery->id, $this->person('Clara')->id, $rudi->id, 100, 'sold');
        $clara = $this->c->browser('Clara');
        $clara->get('wirtschaft/unternehmen/' . $brewery->id);
        $clara->submit('Anteile ausgeben', ['to' => $this->person('Clara')->address, 'shares' => '900']);
        self::assertSame(['Rudi' => 100], $this->owners($brewery));
        self::assertStringContainsString('Entscheide du für sie', $this->c->notices());
        $gm = $this->c->gameMaster();
        $gm->get('wirtschaft/unternehmen/' . $brewery->id);
        $gm->submit('Ablehnen');
        self::assertSame([], $this->c->wisim->consents()->open($this->c->state, $brewery->id));
        self::assertSame(['Rudi' => 100], $this->owners($brewery));
    }

    public function testShareCountHasAnUpperBound(): void
    {
        $this->c = $this->country('Navaria', 'accounts', 'NAD');
        $brewery = $this->c->company('Brauerei', $this->person('Clara'), true);
        $page = $this->c->browser('Clara');
        foreach (['9223372036854775807', '999999901'] as $shares) {
            $page->get('wirtschaft/unternehmen/' . $brewery->id);
            $page->submit('Anteile ausgeben', ['to' => $this->person('Clara')->address, 'shares' => $shares]);
            self::assertStringContainsString('höchstens 1.000.000.000 Anteile', $page->html);
        }
        $page->get('wirtschaft/unternehmen/' . $brewery->id);
        $page->submit('Anteile ausgeben', ['to' => $this->person('Clara')->address, 'shares' => '999999900']);
        self::assertSame(['Clara' => 1000000000], $this->owners($brewery));
    }

    /** Die Mühle verbraucht mehr, als sie einnimmt. @return array{Entity, string, \MuLink\Bank\Account} */
    private function mill(string $price): array
    {
        $this->c = $this->country('Navaria', 'full', 'NAD');
        $wisim = $this->c->wisim;
        $mill = $this->c->company('Mühle', $this->person('Clara'), true);
        $account = $this->c->account($mill, '100');
        $wisim->currencies()->issue($this->c->state, Actor::system(), $this->c->asset(), $wisim->households()->setUp($this->c->state, $this->c->bank()->id)->number, '10000', 'Start');
        $wisim->depth()->save($this->c->state, ['population' => 100]);
        $flour = $wisim->goods()->create($this->c->state, 'Mehl', 'kg', 'food');
        $recipe = $wisim->production()->saveRecipe($this->c->state, null, 'Mahlen', [], [['good' => $flour, 'quantity' => '10']], 24, '20');
        $wisim->production()->savePlant($this->c->state, null, $mill->id, ['name' => 'Werk', 'recipe' => $recipe, 'capacity' => 1, 'auto' => true]);
        $wisim->households()->saveDemand($this->c->state, 'good', $flour, '0.1');
        $wisim->market()->save($this->c->state, $mill->id, $flour, ['price' => $price, 'asset' => $this->c->asset()]);

        return [$mill, $flour, $account];
    }

    public function testLossIsExplained(): void
    {
        [$mill, , $account] = $this->mill('1');
        $page = $this->c->browser('Clara');
        $offer = $this->c->wisim->market()->offers($this->c->state, ['sellers' => [$mill->id]])[0]['id'];
        $page->get('wirtschaft/angebote/' . $offer);
        $page->submit('Speichern und anbieten', ['price' => ['amount' => '1,99', 'unit' => $this->c->asset()]]);
        self::assertStringContainsString('kosten zusammen 2,00', $page->html);
        $page->get('wirtschaft/angebote/' . $offer);
        $page->submit('Speichern und anbieten', ['price' => ['amount' => '1', 'unit' => $this->c->asset()]]);
        $this->w->run(12, 86400);
        self::assertStringContainsString('Werk steht still', $this->c->notices('konto-clara'));
        $result = $this->c->wisim->companies()->result($this->c->state, $mill->id);
        self::assertAmount($this->c->balance($account), (string)\MuLink\Bank\Num::of('100')->plus($result['result']), 'Startgeld und Ergebnis');
        $text = \strip_tags($page->get('wirtschaft/unternehmen/' . $mill->id));
        self::assertStringContainsString('Ergebnis der letzten 30 Tage', $text);
        self::assertStringContainsString('Verlust', $text);
        self::assertStringNotContainsString('Ergebnis der letzten 30 Tage', $this->c->browser('Rudi')->get('wirtschaft/unternehmen/' . $mill->id));
    }

    public function testDissolvedCompanyRests(): void
    {
        [$mill, $flour, $account] = $this->mill('3');
        $this->w->run(3, 86400);
        $page = $this->c->browser('Clara');
        $page->get('wirtschaft/unternehmen/' . $mill->id);
        $page->submit('Unternehmen auflösen');
        $before = [$this->c->stock($mill, $flour), $this->c->balance($account)];
        $this->w->run(5, 86400);
        self::assertSame($before, [$this->c->stock($mill, $flour), $this->c->balance($account)]);
        self::assertSame([], $this->c->wisim->production()->runs($this->c->state, [$mill->id], true));

        // Auch wer früher aufgelöst wurde und noch laufende Betriebe hat, stellt nichts mehr her.
        $this->c->node->db->update('wisim_plant', ['active' => true], ['company_id' => $mill->id]);
        $this->w->run(3, 86400);
        self::assertSame($before, [$this->c->stock($mill, $flour), $this->c->balance($account)]);
        $page->post('wirtschaft/angebote', ['_form' => 'active', 'offer' => $this->c->wisim->market()->offers($this->c->state, ['sellers' => [$mill->id]])[0]['id'], 'active' => '1']);
        self::assertStringContainsString('aufgelöst', $page->html);
        self::assertSound($this->c);
    }
}
