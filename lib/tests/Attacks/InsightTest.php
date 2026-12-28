<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Identity\Actor;
use MuLink\Tests\Support\World;

/** Wer im eigenen Staat zu viel sieht oder entscheidet. */
final class InsightTest extends AttackCase
{
    /** N16: Laufende Verhandlungen zeigt auch die Seite des Partners nur den Beteiligten. */
    public function testNegotiationsStayConfidential(): void
    {
        [$w, $a, $na, , $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $a->authority()->appoint($na, $a->authority()->createPosition($na, $a->entities()->local($na->entityId()), 'Ministerin', ['*']), $clara, Actor::system());
        World::figure($a, $na, 'Mallory');
        $a->cases()->open($na, Actor::figure($clara), 'treaty', $na->entityId(), ['party' => [$sb->entityId()]], ['name' => 'Geheimer Beistandspakt', 'text' => 'Streng vertraulich.']);
        $w->run();
        foreach (['konto-mallory' => false, 'konto-clara' => true] as $account => $sees) {
            $browser = self::visitor($a, $na, $account);
            foreach (['diplomatie', 'diplomatie/' . $sb->id] as $page) {
                $browser->get($page);
                self::assertSame(200, $browser->page->status);
                self::assertSame($sees, \str_contains($browser->html, 'Geheimer Beistandspakt'), "{$page} für {$account}");
            }
        }
    }

    /** N17: Wer Ämter einer Behörde verwaltet, nimmt ihr durch Schließen nicht die Rechte für den Staat. */
    public function testClosingAnInstitutionNeedsItsRights(): void
    {
        [, $a, $na] = $this->two();
        $minister = World::figure($a, $na, 'Minister');
        $office = World::office($a, $na, 'Auswärtiges Amt', 'Minister', $minister, ['treaty.*', 'office.manage']);
        $a->entities()->setActsForState($office, true);
        $a->authority()->appoint($na, $a->authority()->createPosition($na, $office, 'Personalstelle', ['office.manage']), World::figure($a, $na, 'Personal'), Actor::system());
        $may = static fn (): bool => $a->authority()->may(Actor::figure($minister), $na->entityId(), 'treaty.open');
        self::assertTrue($may());
        $browser = self::visitor($a, $na, 'konto-personal');
        $browser->get('behoerden/' . $office->id);
        $browser->post('behoerden/' . $office->id, ['_form' => 'close']);
        $browser->post('behoerden/' . $office->id, ['_form' => 'status', 'status' => 'retired']);
        self::assertStringNotContainsString('>Schließen<', $browser->html);
        self::assertTrue($may());
        // Nach dem Wiedereröffnen muss jemand die Rechte für den Staat neu erteilen.
        $a->entities()->setStatus($a->entities()->local($office->id), 'retired');
        $a->entities()->setStatus($a->entities()->local($office->id), 'active');
        self::assertFalse($may());
        self::assertTrue($a->authority()->may(Actor::figure($minister), $office->id, 'treaty.open'));
    }
}
