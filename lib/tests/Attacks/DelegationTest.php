<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Identity\Actor;
use MuLink\Identity\Authority;
use MuLink\Identity\Entity;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;

/** Eine Behörde handelt für den Staat. Daraus darf niemand mehr machen, als ihm zusteht. */
final class DelegationTest extends AttackCase
{
    /** Selbst ein Amt mit allen Befugnissen verwaltet nur die Behörde, nie den Staat. */
    public function testFullOfficeNeverManagesTheState(): void
    {
        [, $a, $na] = $this->two();
        $minister = World::figure($a, $na, 'Rosa');
        $ministry = World::office($a, $na, 'Ministerium', 'Ministerin', $minister, ['*']);
        $a->entities()->setActsForState($ministry, true);
        $actor = Actor::figure($minister);
        $home = $na->entityId();
        self::assertTrue($a->authority()->may($actor, $home, 'treaty.open'));
        foreach ([...Authority::OWN, '*', 'office.*', 'app.*'] as $scope) {
            self::assertFalse($a->authority()->may($actor, $home, $scope), $scope);
            self::assertSame([], \array_filter($a->authority()->principals($actor, $scope), static fn (Entity $e): bool => $e->id === $home), $scope);
            self::assertNotContains($minister->id, $a->authority()->holdersOf($home, $scope), $scope);
        }

        $browser = new Browser($a, $na, new TestSession('konto-rosa'));
        $positions = \count($a->authority()->positions($home));
        $browser->post('behoerden/' . $home, ['_form' => 'proxy', 'holder' => $minister->address, 'title' => 'x', 'scopes' => ['treaty.*']]);
        $browser->post("behoerden/{$home}/aemter/neu", ['title' => 'Kanzlerin', 'scopes' => ['*']]);
        $browser->post('behoerden/neu', ['kind' => 'institution', 'name' => 'Schattenamt', 'acts_for_state' => '1']);
        $browser->post('anwendungen/neu', ['_form' => 'save', 'entity' => $home, 'name' => 'Bot', 'scopes' => ['treaty.*']]);
        self::assertSame([], $a->authority()->mandates($minister->id, $home));
        self::assertCount($positions, $a->authority()->positions($home));
        self::assertNull($a->entities()->byName($na, 'schattenamt'));
        self::assertSame(0, (int)$a->db->value('SELECT COUNT(*) FROM {app}'));
    }

    /** Einschalten kann nur, wer alles für den Staat darf, nicht wer die Behörde verwaltet. */
    public function testOnlyFullStateRightsTurnItOn(): void
    {
        [, $a, $na] = $this->two();
        $minister = World::figure($a, $na, 'Rosa');
        $ministry = World::office($a, $na, 'Ministerium', 'Ministerin', $minister, ['*']);
        $officer = World::figure($a, $na, 'Rolf');
        $a->authority()->grant($na, $a->entities()->local($na->entityId()), $officer, 'Personalreferat', ['office.manage', 'treaty.*'], Actor::system());
        foreach (['konto-rosa', 'konto-rolf'] as $account) {
            $browser = new Browser($a, $na, new TestSession($account));
            self::assertStringNotContainsString('name="acts_for_state"', $browser->get('behoerden/' . $ministry->id));
            $browser->post('behoerden/' . $ministry->id, ['_form' => 'state', 'acts_for_state' => '1']);
            self::assertFalse($a->entities()->local($ministry->id)->actsForState, $account);
        }
        $browser = new Browser($a, $na, new TestSession('konto-rolf'));
        $browser->post('behoerden/neu', ['kind' => 'institution', 'name' => 'Schattenamt', 'acts_for_state' => '1']);
        self::assertNull($a->entities()->byName($na, 'schattenamt'), 'Ohne das Recht entsteht auch keine halbe Behörde.');
    }

    /** Eine Vollmacht der Behörde gilt nicht für den Staat. Aus ihr wird auch kein Amt, das für ihn gilt. */
    public function testProxyOfTheInstitutionDoesNotReachTheState(): void
    {
        [, $a, $na] = $this->two();
        $minister = World::figure($a, $na, 'Rosa');
        $ministry = World::office($a, $na, 'Ministerium', 'Ministerin', $minister, ['*']);
        $a->entities()->setActsForState($ministry, true);
        $clerk = World::figure($a, $na, 'Rolf');
        $a->authority()->grant($na, $ministry, $clerk, 'Vertretung', ['*'], Actor::system());
        self::assertFalse($a->authority()->may(Actor::figure($clerk), $na->entityId(), 'treaty.open'));

        $route = 'behoerden/' . $ministry->id;
        $office = $a->authority()->positions($ministry->id)[0]['id'];
        $browser = new Browser($a, $na, new TestSession('konto-rolf'));
        $browser->post("{$route}/aemter/neu", ['title' => 'Staatssekretär', 'scopes' => ['treaty.*']]);
        self::assertStringContainsString('zählen nur deine Ämter', $browser->html);
        $browser->post($route, ['_form' => 'appoint', 'position' => $office, 'holder' => $clerk->address, 'replace' => '0']);
        $browser->post("{$route}/aemter/{$office}", ['title' => 'Ministerin', 'scopes' => ['*']]);
        self::assertCount(1, $a->authority()->positions($ministry->id));
        self::assertFalse($a->authority()->may(Actor::figure($clerk), $na->entityId(), 'treaty.open'));

        // Gegenprobe: Die Ministerin gibt weiter, was ihr eigenes Amt hergibt.
        $browser = new Browser($a, $na, new TestSession('konto-rosa'));
        $browser->post("{$route}/aemter/neu", ['title' => 'Staatssekretär', 'scopes' => ['treaty.*']]);
        self::assertCount(2, $a->authority()->positions($ministry->id));
    }

    /** Mit einem Amt, das für den Staat gilt, verschafft sich niemand bleibende Rechte bei anderen Behörden oder beim Staat. */
    public function testBorrowedRightsCannotBePassedOnElsewhere(): void
    {
        [, $a, $na] = $this->two();
        $minister = World::figure($a, $na, 'Rosa');
        $ministry = World::office($a, $na, 'Ministerium', 'Ministerin', $minister, ['treaty.*']);
        $a->entities()->setActsForState($ministry, true);
        $home = $a->entities()->local($na->entityId());
        $archive = $a->entities()->create($na, 'institution', 'Archiv');
        foreach ([$home, $archive] as $entity) {
            $a->authority()->grant($na, $entity, $minister, 'Personalreferat', ['office.manage'], Actor::system());
        }
        $browser = new Browser($a, $na, new TestSession('konto-rosa'));
        foreach ([$home, $archive] as $entity) {
            $browser->post('behoerden/' . $entity->id, ['_form' => 'proxy', 'holder' => $minister->address, 'title' => 'x', 'scopes' => ['treaty.*']]);
            self::assertStringContainsString('nur Befugnisse vergeben, die du selbst hast', $browser->html);
            $browser->post("behoerden/{$entity->id}/aemter/neu", ['title' => 'x', 'scopes' => ['treaty.*']]);
            self::assertStringContainsString('nur Befugnisse vergeben, die du selbst hast', $browser->html);
        }
    }

    /** Eine Regel der Automatik überdauert das Amt und darf deshalb nicht aus ihm entstehen. */
    public function testOfficeSetsNoAutomationForTheState(): void
    {
        [, $a, $na] = $this->two();
        $minister = World::figure($a, $na, 'Rosa');
        $ministry = World::office($a, $na, 'Ministerium', 'Ministerin', $minister, ['treaty.*', 'diplomacy.relations.*']);
        $a->entities()->setActsForState($ministry, true);
        $browser = new Browser($a, $na, new TestSession('konto-rosa'));
        $browser->post('automatik/neu/treaty', ['step' => 'negotiation|comment', 'party' => $na->entityId(), 'title' => 'x']);
        $browser->post('automatik/neu/diplomacy.relations', ['step' => 'proposed|accept', 'party' => $na->entityId(), 'title' => 'x']);
        self::assertSame([], $a->automations()->list($na));

        // Gegenprobe: Mit einem Amt beim Staat selbst entsteht die Regel.
        $a->authority()->grant($na, $a->entities()->local($na->entityId()), $minister, 'Beauftragte', ['diplomacy.relations.*'], Actor::system());
        $browser->post('automatik/neu/diplomacy.relations', ['step' => 'proposed|accept', 'party' => $na->entityId(), 'title' => 'x']);
        self::assertCount(1, $a->automations()->list($na), \strip_tags($browser->html));
    }

    /** Amtswechsel, Entlassung, Frist, Schließung und Ausschalten beenden die Befugnisse sofort. */
    public function testRightsEndAtOnce(): void
    {
        [$w, $a, $na] = $this->two();
        $minister = World::figure($a, $na, 'Rosa');
        $successor = World::figure($a, $na, 'Milan');
        $ministry = World::office($a, $na, 'Ministerium', 'Ministerin', $minister, ['treaty.*']);
        $a->entities()->setActsForState($ministry, true);
        $position = $a->authority()->positions($ministry->id)[0]['id'];
        $may = static fn (Entity $who): bool => $a->authority()->may(Actor::figure($who), $na->entityId(), 'treaty.open');
        self::assertTrue($may($minister));

        $a->authority()->appoint($na, $position, $successor, Actor::system());
        self::assertSame([false, true], [$may($minister), $may($successor)]);
        $a->authority()->appoint($na, $position, $minister, Actor::system(), $w->clock->now() + 60);
        self::assertSame([true, false], [$may($minister), $may($successor)]);
        $w->clock->advance(61);
        self::assertFalse($may($minister));

        $mandate = $a->authority()->appoint($na, $position, $minister, Actor::system());
        $a->authority()->updatePosition($na, $position, 'Ministerin', ['mail.send']);
        self::assertFalse($may($minister));
        $a->authority()->updatePosition($na, $position, 'Ministerin', ['treaty.*']);
        self::assertTrue($may($minister));
        $a->authority()->end($na, $mandate, Actor::system());
        self::assertFalse($may($minister));

        $a->authority()->appoint($na, $position, $minister, Actor::system());
        $a->entities()->setActsForState($ministry, false);
        self::assertFalse($may($minister));
        $a->entities()->setActsForState($ministry, true);
        $a->entities()->setStatus($ministry, 'retired');
        self::assertFalse($may($minister));
        self::assertFalse($a->authority()->knows(Actor::figure($minister), $na->entityId(), 'treaty.open'), 'Auch die Akten des Staates sind dann zu.');
        // Wieder eröffnen darf auch, wer nicht alles für den Staat darf. Der Schalter bleibt aus.
        $a->entities()->setStatus($ministry, 'active');
        self::assertFalse($may($minister));
    }

    /** Die Befugnisse gelten nur für den eigenen Staat, auch wenn mehrere auf demselben Server liegen. */
    public function testNeighbourOnTheSameServerIsOutOfReach(): void
    {
        [$w, $a, $na] = $this->two();
        $other = $w->state('', 'Tauris', $a);
        $minister = World::figure($a, $na, 'Rosa');
        $ministry = World::office($a, $na, 'Ministerium', 'Ministerin', $minister, ['*']);
        $a->entities()->setActsForState($ministry, true);
        self::assertTrue($a->authority()->may(Actor::figure($minister), $na->entityId(), 'mail.send'));
        self::assertFalse($a->authority()->may(Actor::figure($minister), $other->entityId(), 'mail.send'));
        self::assertNotContains($minister->id, $a->authority()->holdersOf($other->entityId(), 'mail.send'));
    }

    /** Eine Anwendung der Behörde ist kein Amt. Eine Anwendung der Ministerin darf nur, was ihr erlaubt ist, und nur, solange das Amt besteht. */
    public function testApplicationsGainNothingLasting(): void
    {
        [, $a, $na] = $this->two();
        $minister = World::figure($a, $na, 'Rosa');
        $ministry = World::office($a, $na, 'Ministerium', 'Ministerin', $minister, ['*']);
        $a->entities()->setActsForState($ministry, true);
        self::assertFalse($a->authority()->may(Actor::app($a->entities()->local($ministry->id), 'Bot', ['*']), $na->entityId(), 'treaty.open'));
        $own = Actor::app($minister, 'Bot', ['treaty.*']);
        self::assertTrue($a->authority()->may($own, $na->entityId(), 'treaty.open'));
        self::assertFalse($a->authority()->may($own, $na->entityId(), 'mail.send'));
        $a->authority()->closePosition($na, $a->authority()->positions($ministry->id)[0]['id'], Actor::system());
        self::assertFalse($a->authority()->may($own, $na->entityId(), 'treaty.open'));
    }

    /** Firmen, Banken und Vereine handeln nie für den Staat, auch nicht mit einem Eintrag in der Datenbank. */
    public function testOnlyInstitutionsQualify(): void
    {
        [, $a, $na] = $this->two();
        $owner = World::figure($a, $na, 'Rosa');
        $company = $a->entities()->create($na, 'company', 'Brauerei');
        $a->authority()->appoint($na, $a->authority()->createPosition($na, $company, 'Geschäftsführung', ['*']), $owner, Actor::system());
        $a->db->update('entity', ['acts_for_state' => true], ['id' => $company->id]);
        self::assertFalse($a->authority()->may(Actor::figure($owner), $na->entityId(), 'treaty.open'));
        $this->expectException(\MuLink\Support\UserError::class);
        $a->entities()->setActsForState($company, true);
    }
}
