<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Behörden, die für den Staat handeln. Missbrauch prüft `Attacks\DelegationTest`. */
final class OfficeTest extends TestCase
{
    /** @return array{World, Node, State, Node, State, Entity, Entity} */
    private function ministry(bool $acts = true): array
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $minister = World::figure($a, $na, 'Rosa Amsel');
        $ministry = World::office($a, $na, 'Außenministerium', 'Außenministerin', $minister, ['treaty.*', 'diplomacy.recognize', 'events.publish']);
        $a->entities()->setActsForState($ministry, $acts);

        return [$w, $a, $na, $b, $sb, $minister, $a->entities()->local($ministry->id)];
    }

    public function testMinistryActsForTheStateAndSignsWithItsOffice(): void
    {
        [$w, $a, $na, $b, $sb, $minister] = $this->ministry();
        $browser = new Browser($a, $na, new TestSession('konto-rosa amsel'));
        $browser->get('diplomatie');
        self::assertStringContainsString('Vertrag vorschlagen', $browser->html);
        $browser->get('vorgaenge/neu/treaty');
        self::assertSame(200, $browser->page?->status, $browser->html);

        $partner = $a->entities()->resolve($sb->address);
        $case = $a->cases()->open($na, Actor::figure($minister), 'treaty', $na->entityId(), ['party' => [$na->entityId(), $partner->id]], ['name' => 'Freundschaftsvertrag', 'text' => 'Beide Staaten sind Freunde.']);
        $w->run();
        $entry = $b->cases()->entries($sb, $case->id)[0];
        self::assertSame('Außenministerin (Außenministerium)', $entry['actor']['office']);
        self::assertSame($na->entityId(), $entry['party_id']);

        $a->diplomacy()->declare($na, Actor::figure($minister), $sb->id, 'recognized', 'Willkommen.');
        self::assertSame('recognized', $a->peers()->find($na, $sb->id)['recognition']);
    }

    /** Lange Namen passen in das Feld des Protokolls. */
    public function testOfficeInEvidenceStaysWithinTheLimit(): void
    {
        [, $a, $na] = $this->ministry();
        $holder = World::figure($a, $na, 'Karl');
        $office = World::office($a, $na, \str_repeat('Amt', 36), \str_repeat('Ä', 120), $holder, ['mail.send']);
        $a->entities()->setActsForState($office, true);
        $title = $a->authority()->require(Actor::figure($holder), $na->entityId(), 'mail.send')['office'];
        self::assertLessThanOrEqual(200, \mb_strlen($title));
        self::assertStringEndsWith('…)', $title);
    }

    public function testHintExplainsWhatIsMissing(): void
    {
        [, $a, $na, , $sb, $minister] = $this->ministry(false);
        $browser = new Browser($a, $na, new TestSession('konto-rosa amsel'));
        foreach (['diplomatie', 'diplomatie/' . $sb->id, 'vorgaenge/neu', 'vorgaenge/neu/treaty'] as $route) {
            $browser->get($route);
            self::assertStringContainsString('gilt nur für „Außenministerium“', $browser->html, $route);
            self::assertStringContainsString('„Darf für den Staat handeln“ einschalten', $browser->html, $route);
        }
        self::assertStringNotContainsString('Vertrag vorschlagen</', $browser->get('diplomatie'));
        $this->expectException(UserError::class);
        $this->expectExceptionMessage('gilt nur für „Außenministerium“');
        $a->diplomacy()->declare($na, Actor::figure($minister), $sb->id, 'recognized', '');
    }

    /** Mit Vollmacht und Amt in derselben Behörde zählt der Weg, der weiterhilft. */
    public function testHintPrefersTheOfficeOverAProxy(): void
    {
        [, $a, $na, , , $minister, $ministry] = $this->ministry(false);
        $a->authority()->grant($na, $ministry, $minister, 'Stellvertretung', ['*'], Actor::system());
        self::assertStringContainsString('„Außenministerin“ gilt nur für „Außenministerium“', $a->authority()->missing(Actor::figure($minister), $na->entityId(), 'treaty.open'));
        $proxy = World::figure($a, $na, 'Karl');
        $a->authority()->grant($na, $ministry, $proxy, 'Stellvertretung', ['*'], Actor::system());
        self::assertStringContainsString('beim Staat selbst', $a->authority()->missing(Actor::figure($proxy), $na->entityId(), 'treaty.open'));
    }

    public function testChancellorTurnsItOnAndOff(): void
    {
        [, $a, $na, , , $minister, $ministry] = $this->ministry(false);
        $chancellor = World::figure($a, $na, 'Clara');
        $home = $a->entities()->local($na->entityId());
        $a->authority()->appoint($na, $a->authority()->createPosition($na, $home, 'Kanzlerin', ['*']), $chancellor, Actor::system());
        $may = static fn (): bool => $a->authority()->may(Actor::figure($minister), $na->entityId(), 'treaty.open');

        $browser = new Browser($a, $na, new TestSession('konto-clara'));
        $browser->get('behoerden/' . $ministry->id);
        self::assertStringContainsString('Darf für den Staat handeln', $browser->html);
        $browser->post('behoerden/' . $ministry->id, ['_form' => 'state', 'acts_for_state' => '1']);
        self::assertTrue($may());
        self::assertContains($minister->id, $a->authority()->holdersOf($na->entityId(), 'treaty.open'), 'Sie bekommt Mitteilungen zu Verträgen.');
        self::assertStringContainsString('Behörden, die für den Staat handeln', $browser->get('behoerden/' . $na->entityId()));
        self::assertSame(1, (int)$a->db->value("SELECT COUNT(*) FROM {audit} WHERE action = 'entity.state-on'"));

        $browser->post('behoerden/' . $ministry->id, ['_form' => 'state']);
        self::assertFalse($may());
    }

    /** Ein Kästchen beim Anlegen genügt. Für Firmen gibt es die Möglichkeit nicht. */
    public function testNewInstitutionMayActForTheState(): void
    {
        [, $a, $na] = $this->ministry();
        $browser = new Browser($a, $na, new TestSession('leitung', gameMaster: true));
        $browser->get('behoerden/neu');
        $browser->submit('Anlegen', ['name' => 'Justizministerium', 'acts_for_state' => '1']);
        self::assertTrue($a->entities()->byName($na, 'justizministerium')?->actsForState);
        $browser->get('behoerden/neu');
        $browser->submit('Anlegen', ['name' => 'Brauerei', 'kind' => 'company', 'acts_for_state' => '1']);
        self::assertStringContainsString('können nur Behörden', $browser->html);
        self::assertNull($a->entities()->byName($na, 'brauerei'));
    }
}
