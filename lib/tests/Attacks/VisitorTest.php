<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;

/** Was Besucher ohne Konto auslösen. */
final class VisitorTest extends AttackCase
{
    /** Die öffentliche Seite „neu“ ruft jede eingegebene Adresse ab, ohne Grenze. */
    public function testVisitorsTriggerFewRequests(): void
    {
        [$w, $a, $na] = $this->two();
        $count = function (string $page, string $field) use ($w, $a, $na): int {
            $w->network->log = [];
            $browser = new Browser($a, $na, new TestSession(null));
            for ($i = 0; $i < 200; $i++) {
                try {
                    $browser->post($page, [$field => "opfer{$i}.example"]);
                } catch (\MuLink\Support\ProtocolError | \MuLink\Support\UserError) {
                }
            }

            return \count($w->network->log);
        };
        $guest = $count('gast', 'address');
        $fresh = $count('neu', 'home');
        self::assertLessThan(100, $fresh, "Abrufe bei 200 Versuchen: Gastanmeldung {$guest}, „neu“ {$fresh}");
    }
}
