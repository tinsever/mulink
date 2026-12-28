<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Tests\Support\World;

/** Eine mitgebrachte Vorgangsart lässt den Opferstaat über eine Frist von selbst handeln. */
final class BoobyTrapTest extends AttackCase
{
    /** @return array{World, \MuLink\Node, \MuLink\Federation\State, string, string, \MuLink\Federation\State} */
    private function attack(array $action): array
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $minister = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Passamt', 'Leitung', $minister, ['*']);
        $type = [
            'type' => 'boese.example:falle', 'version' => 1, 'title' => 'Anfrage', 'category' => 'administration',
            'roles' => ['angreifer' => ['title' => 'Antragsteller'], 'opfer' => ['title' => 'Behörde']], 'opener' => 'angreifer', 'host' => 'opfer',
            'states' => ['offen' => ['title' => 'Offen', 'deadline' => ['field' => 'frist', 'action' => 'zusage']], 'fertig' => ['title' => 'Zugesagt', 'final' => true]],
            'actions' => [
                'open' => ['title' => 'Anfragen', 'to' => 'offen', 'fields' => [['name' => 'frist', 'type' => 'date', 'title' => 'Frist', 'required' => true]]],
                'zusage' => ['title' => 'Zusagen', 'by' => ['opfer'], 'from' => ['offen'], 'to' => 'fertig'] + $action,
            ],
        ];
        $step = self::step($a, $na, [
            'type' => $type['type'], 'action' => 'open', 'role' => 'angreifer', 'party' => $mallory->id, 'data' => ['frist' => '2020-01-01'], 'title' => 'Anfrage', 'definition' => $type,
            'parties' => ['angreifer' => [['state' => $na->id] + $mallory->reference()], 'opfer' => [['state' => $sb->id] + $office->reference()]],
        ]);
        $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.step', ['step' => $a->states()->sign($na, Jws::STEP, $step)])));
        self::assertSame('accepted', $q['status'] ?? null, \json_encode($q));
        // Niemand in Sorben tut etwas. Nur der Hintergrundlauf.
        $w->run(2, 60);

        return [$w, $b, $sb, $step['case'], $mallory->id, $na];
    }

    public function testDeadlineOfAForeignTypeSignsNothing(): void
    {
        [, $b, $sb, $case] = $this->attack([]);
        $entries = $b->cases()->entries($sb, $case);
        self::assertCount(1, $entries, 'Sorben hat ohne Zutun eines Menschen unterschrieben: ' . \json_encode($entries[1]['actor'] ?? null, \JSON_UNESCAPED_UNICODE));
    }

    public function testDeadlineOfAForeignTypeIssuesNothing(): void
    {
        [$w, $b, $sb, , $mallory, $na] = $this->attack(['issues' => ['kind' => 'passport', 'title' => 'Diplomatenpass', 'subject' => 'angreifer']]);
        $held = $w->nodes[0]->db->all("SELECT * FROM {credential} WHERE side = 'held' AND subject_id = ?", [$mallory]);
        $check = $held === [] ? null : $w->nodes[0]->credentials()->verify($na, $held[0]['jws']);
        self::assertSame([], $b->db->all("SELECT kind, title, subject_id, status FROM {credential} WHERE state_id = ? AND side = 'issued'", [$sb->id]), 'Prüfung beim Aussteller: ' . \json_encode(['authentic' => $check['authentic'] ?? null, 'status' => $check['status'] ?? null]));
    }
}
