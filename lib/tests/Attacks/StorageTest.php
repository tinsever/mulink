<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;

/** Ein gesperrter Staat füllt die Datenbank. */
final class StorageTest extends AttackCase
{
    public function testMessagesOfBlockedStatesAreNotKept(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $b->peers()->block($sb, $na->id);
        $w->run();
        $size = static fn (): int => (int)$b->db->value("SELECT COALESCE(SUM(LENGTH(jws)), 0) FROM {message} WHERE direction = 'in' AND peer_id = ?", [$na->id]);
        $before = $size();
        for ($i = 0; $i < 20; $i++) {
            $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'mail.send', ['x' => \str_repeat('A', 1000000)])));
            self::assertSame('blocked', $q['error']['code']);
        }
        // Auch ein Jahr später ist nichts davon weg.
        $w->clock->advance(366 * 86400);
        $b->run();
        self::assertLessThan(1000000, $size() - $before, 'Bytes in der Tabelle message, Quelle ist ein gesperrter Staat, nach 366 Tagen.');
    }

    public function testMessagesOfUnconnectedStatesAreNotKept(): void
    {
        [$w, , , $b, $sb] = $this->two();
        $f = $w->node('fremd.example');
        $fr = $w->state('', 'Fremd', $f);
        $f->peers()->request($fr, 'sorben.example'); // Niemand in Sorben hat zugestimmt.
        $w->run();
        for ($i = 0; $i < 700; $i++) {
            $b->messenger()->accept($sb, self::message($f, $fr, $sb->id, 'mail.send', ['x' => \str_repeat('A', 20000)]));
        }
        $rows = $b->db->one("SELECT COUNT(*) AS n, SUM(LENGTH(jws)) AS s FROM {message} WHERE direction = 'in' AND peer_id = ? AND status = 'rejected'", [$fr->id]);
        // 700 in einer Minute. Das Limit je Partner (600) steht hinter der Prüfung der Verbindung und greift nie.
        self::assertLessThan(700, (int)$rows['n'], "Gespeichert: {$rows['s']} Bytes");
    }
}
