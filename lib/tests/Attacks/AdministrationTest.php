<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

/** „Verwaltung aufbauen“ gibt staatliche Aufgaben nur an Behörden. */
final class AdministrationTest extends AttackCase
{
    public function testCompaniesNamedLikeOfficesGetNoStateDuties(): void
    {
        [, $n, $s] = $this->two();
        $fakes = [];
        foreach (['company', 'bank', 'organization'] as $kind) {
            foreach (['Bürgeramt', 'Außenministerium', 'Staatskanzlei', 'Visastelle'] as $name) {
                $fakes[] = $n->entities()->create($s, $kind, $name)->id;
            }
        }
        foreach (\array_keys($n->administration()->sizes()) as $size) {
            $plan = $n->administration()->plan($s, $size);
            self::assertSame([], \array_filter($plan, static fn (array $r): bool => $r['entity'] !== null), $size);
        }
        self::visitor($n, $s, 'betreiber', true)->post('behoerden/aufbauen', ['_form' => 'build', 'groesse' => 'mittel', 'pick' => \array_column($n->administration()->plan($s, 'mittel'), 'key')]);
        $marks = \implode(',', \array_fill(0, \count($fakes), '?'));
        self::assertSame(0, (int)$n->db->value("SELECT COUNT(*) FROM {position} WHERE institution_id IN ({$marks})", $fakes));
        $offers = $n->offers()->list($s, false);
        self::assertNotSame([], $offers, 'Voraussetzung: Die Verwaltung ist entstanden.');
        self::assertSame([], \array_intersect(\array_column($offers, 'institution_id'), $fakes));
    }
}
