<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Identity\Actor;
use MuLink\Tests\Support\World;

/** Die Domain eines Partners läuft ab und jemand anderes kauft sie. */
final class LostDomainTest extends AttackCase
{
    public function testNewOwnerOfTheDomainGetsNoMail(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        World::figure($b, $sb, 'Milan');
        $milan = $a->entities()->resolve('milan@sorben.example');
        // Neuer Besitzer: eigener Staat unter derselben Adresse. Er kennt Navaria nicht und schreibt nur mit.
        $fresh = $w->node('sorben.example');
        $w->state('', 'Sorben', $fresh);
        $w->clock->advance(2 * 86400);
        $a->run(); // Der tägliche Abgleich bemerkt, dass sich ein anderer Staat meldet.
        $errors = (string)$a->db->value('SELECT error FROM {known_state} WHERE id = ?', [$sb->id]);
        self::assertStringContainsString('ein anderer Staat', $errors);
        $w->network->recorded = [];
        $a->mailbox()->send($na, Actor::figure($clara), $clara, [$milan], 'Vertraulich', 'Das Passwort der Staatsbank lautet Rosenkohl.');
        $w->clock->advance(3600);
        $a->run();
        $leaked = \array_filter($w->network->recorded, static fn (array $r): bool => \str_contains(\base64_decode(\strtr(\explode('.', \json_decode($r[1], true)['message'])[1], '-_', '+/')), 'Rosenkohl'));
        self::assertCount(0, $leaked, 'So oft ging die Post im Klartext an den neuen Besitzer. Warnung beim Partner: ' . \json_encode($a->db->value('SELECT alert FROM {peer} WHERE peer_id = ?', [$sb->id])));
    }
}
