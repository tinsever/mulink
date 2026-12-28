<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Abnahmefall 1: Verbindung ohne Zentrale, Visum, Widerruf, keine sichtbare Nebenidentität. */
final class VisaTest extends TestCase
{
    public function testVisaFromApplicationToRevocation(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        self::assertTrue($a->peers()->isConnected($na, $sb->id));
        self::assertTrue($b->peers()->isConnected($sb, $na->id));

        // Ein Spieler führt zwei Figuren.
        $clara = World::figure($a, $na, 'Clara Degen', 'konto-7');
        $nebenfigur = World::figure($a, $na, 'Geheimer Zweitname', 'konto-7');
        $beamter = World::figure($b, $sb, 'Milan Horn');
        $amt = World::office($b, $sb, 'Einwanderungsamt', 'Visabeamter', $beamter, ['visa.application.*']);

        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$a->entities()->resolve('einwanderungsamt@sorben.example')->id]], [
            'purpose' => 'Staatsbesuch', 'arrival' => '2027-01-10',
            'documents' => [['name' => 'einladung.txt', 'mediaType' => 'text/plain', 'digest' => Codec::digest('Hallo'), 'content' => \base64_encode('Hallo')]],
        ]);
        self::assertSame('submitted', $case->status);
        $hosted = $b->cases()->get($sb, $case->id);
        self::assertSame('submitted', $hosted->status);
        self::assertArrayNotHasKey('content', $hosted->value('documents')[0]);

        // Ohne Amt keine Entscheidung
        $fremd = World::figure($b, $sb, 'Niemand');
        try {
            $b->cases()->act($sb, $case->id, Actor::figure($fremd), $amt->id, 'grant', ['validFrom' => '2027-01-01', 'validUntil' => '2027-12-31']);
            self::fail('Ohne Amt darf niemand entscheiden.');
        } catch (UserError $e) {
            self::assertSame(403, $e->status);
        }

        $b->cases()->act($sb, $case->id, Actor::figure($beamter), $amt->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']);
        $w->run();
        self::assertSame('granted', $a->cases()->get($na, $case->id)->status);
        $held = $a->credentials()->list($na, 'held', [$clara->id]);
        self::assertCount(1, $held);
        $held = [$a->credentials()->get($na, $held[0]['id'])];
        self::assertSame('Staatsbesuch', $held[0]['claims']['purpose']);
        $check = $a->credentials()->verify($na, $held[0]['jws']);
        self::assertTrue($check['authentic']);
        self::assertSame('valid', $check['status']);

        $b->cases()->act($sb, $case->id, Actor::figure($beamter), $amt->id, 'revoke', ['reason' => 'Falsche Angaben']);
        $w->run();
        self::assertSame('revoked', $a->cases()->get($na, $case->id)->status);
        $check = $a->credentials()->verify($na, $held[0]['jws']);
        self::assertSame('revoked', $check['status']);
        self::assertTrue($check['live']);

        // Nichts, was die Instanz verlässt, nennt die Nebenfigur oder das Konto.
        foreach ($w->network->log as [, $url, $body]) {
            $plain = $url . $body;
            foreach (\explode('.', $body) as $part) {
                $plain .= (string)\base64_decode(\strtr($part, '-_', '+/'));
            }
            self::assertStringNotContainsString($nebenfigur->id, $plain);
            self::assertStringNotContainsString('konto-7', $plain);
        }
        self::assertStringNotContainsString('konto-7', Codec::json($a->entities()->signedProfile($na, $clara)));
        self::assertSame([], $w->errors);
    }

    public function testRepeatedDeliveryAndLostResponses(): void
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $clara = World::figure($a, $na, 'Clara');
        $beamter = World::figure($b, $sb, 'Milan');
        $amt = World::office($b, $sb, 'Amt', 'Beamter', $beamter, ['*']);
        $amtId = $a->entities()->resolve('amt@sorben.example')->id;

        // Der Server verarbeitet den Antrag, die Antwort geht dreimal verloren.
        $w->network->loseResponses['sorben.example'] = 3;
        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$amtId]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);
        self::assertSame('_sending', $case->status);
        $w->run(6, 700);
        self::assertSame('submitted', $a->cases()->get($na, $case->id)->status);
        self::assertCount(1, $b->cases()->entries($sb, $case->id));

        // Alle bisherigen Nachrichten noch einmal zustellen: nichts ändert sich.
        foreach ($w->network->recorded as [$url, $body, $host]) {
            if (\str_contains($url, '/inbox')) {
                self::assertContains($w->network->route($host, 'POST', $url, $body, [])->status, [200, 409, 401, 403]);
            }
        }
        self::assertCount(1, $b->cases()->entries($sb, $case->id));
        self::assertCount(1, $a->cases()->entries($na, $case->id));

        // Entscheidung, während der Heimatstaat aus ist.
        $w->network->down['navaria.example'] = true;
        $b->cases()->act($sb, $case->id, Actor::figure($beamter), $amt->id, 'refuse', ['reason' => 'Kein Platz']);
        $w->run(2, 100);
        self::assertSame('submitted', $a->cases()->get($na, $case->id)->status);
        // Zugleich zieht die Antragstellerin zurück. Der protokollführende Staat war schneller.
        try {
            $a->cases()->act($na, $case->id, Actor::figure($clara), $clara->id, 'withdraw');
            self::fail('Clara erfährt sofort, dass schon entschieden wurde.');
        } catch (UserError $e) {
            self::assertSame('Der Vorgang hat sich inzwischen geändert.', $e->getMessage());
        }
        $w->network->down = [];
        $w->run(4, 700);
        $own = $a->cases()->get($na, $case->id);
        self::assertSame('refused', $own->status);
        self::assertNull($own->pending);
        self::assertNull($own->frozen);
        self::assertSame($b->cases()->get($sb, $case->id)->headDigest, $own->headDigest);
    }
}
