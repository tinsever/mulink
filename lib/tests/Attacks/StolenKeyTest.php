<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;

/** Spec 02 §5: „Ein Dieb mit einem widerrufenen Schlüssel kann sie also nicht mehr einliefern.“ */
final class StolenKeyTest extends AttackCase
{
    public function testRevokedKeyNoLongerSignsATreaty(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $chef = [];
        foreach ([[$a, $na], [$b, $sb]] as [$node, $state]) {
            $figure = World::figure($node, $state, 'Leitung');
            $node->authority()->grant($state, $node->entities()->local($state->entityId()), $figure, 'Außenamt', ['*'], Actor::system());
            $chef[$state->id] = Actor::figure($figure);
        }
        // Navaria hat den Betriebsschlüssel von Delmara gestohlen. Delmara merkt es und widerruft ihn.
        $dc = $c->states()->get($dc->id);
        [$name, $secret] = self::stolen($c, $dc);
        $beforeRevocation = $c->clock->iso();
        $w->clock->advance(3 * 86400);
        $c->states()->rotateKey($dc, true);
        $w->run(3);
        self::assertTrue($b->discovery()->known($dc->id)->keys->isRevoked($name), 'Sorben kennt den Widerruf.');
        $w->clock->advance(30 * 86400);

        $case = $a->cases()->open($na, $chef[$na->id], 'treaty', $na->entityId(), ['party' => [$sb->entityId(), $dc->entityId()]], ['name' => 'Pakt', 'text' => 'Artikel 1']);
        $w->run(1);
        $b->cases()->act($sb, $case->id, $chef[$sb->id], $sb->entityId(), 'agree');
        $a->cases()->act($na, $case->id, $chef[$na->id], $na->entityId(), 'agree');
        $w->run(1);
        $before = $b->cases()->get($sb, $case->id);
        self::assertSame('negotiation', $before->status);
        $step = Jws::sign(Jws::STEP, $dc->id . '#' . $name, [
            'mulink' => '1.0', 'case' => $case->id, 'step' => Codec::uuid(), 'type' => 'treaty', 'version' => 1, 'action' => 'agree', 'author' => $dc->id, 'role' => 'party', 'party' => $dc->entityId(),
            'actor' => ['name' => 'Kanzler', 'office' => 'Kanzler'], 'time' => $beforeRevocation, 'base' => ['seq' => $before->headSeq, 'digest' => $before->headDigest], 'data' => new \stdClass(),
            'pins' => ['name' => Codec::digest('Pakt'), 'text' => Codec::digest('Artikel 1')],
        ], $secret);
        $entry = $a->states()->sign($na, Jws::ENTRY, [
            'mulink' => '1.0', 'case' => $case->id, 'type' => 'treaty', 'version' => 1, 'host' => $na->id, 'seq' => $before->headSeq + 1, 'prev' => $before->headDigest, 'time' => $a->clock->iso(), 'status' => 'signature', 'step' => $step,
        ]);
        $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.entry', ['entry' => $entry])));
        $w->run(2, 700);
        $after = $b->cases()->get($sb, $case->id);
        self::assertSame('negotiation', $after->status, \sprintf('Quittung %s, angehalten: %s. Der Schritt ist auf %s datiert, der Vorgang wurde erst einen Monat später eröffnet.', $q['status'], \json_encode($after->frozen), $beforeRevocation));
    }

    /** Aus einer alten Sicherung kommt ein Schlüssel, der längst ersetzt ist. Er steht als ordentlich ausgemustert in der Akte. */
    public function testReplacedKeySignsNoNewMessages(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        [$name, $secret] = self::stolen($a, $na);
        $w->clock->advance(86400);
        $then = $a->clock->iso();
        $a->states()->rotateKey($na);
        $w->run(3);
        $forge = static fn (string $time, int $expires): string => (static fn (array $q): string => $q['error']['code'] ?? $q['status'])(self::receipt($b->messenger()->accept($sb, Jws::sign(Jws::MESSAGE, $na->id . '#' . $name, [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'type' => 'link.end', 'from' => $na->id, 'to' => $sb->id, 'time' => $time, 'expires' => $b->clock->iso($expires), 'body' => new \stdClass(),
        ], $secret))));
        $w->clock->advance(61 * 86400);
        self::assertSame('unknown_key', $forge($b->clock->iso(), $b->clock->now() + 600));
        self::assertSame('invalid_request', $forge($then, $b->clock->now() + 600));
        // Zwei Tage Abstand, denn die Uhr läuft weiter und eine Laufzeit über 60 Tagen wäre schon formal falsch.
        self::assertSame('expired', $forge($then, $b->clock->now() - 2 * 86400));
        self::assertTrue($b->peers()->isConnected($sb, $na->id));
    }

    /** Spec 02 §5: Maßgeblich ist der Widerruf und nicht die frühere Ausmusterung. */
    public function testLateRevocationKeepsWhatWasRecordedInTime(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        World::office($b, $sb, 'Amt', 'Leitung', World::figure($b, $sb, 'Milan'), ['*']);
        $a->entities()->resolve('amt@sorben.example');
        // Der Schritt wartet, während Navaria den Schlüssel tauscht, und kommt erst am nächsten Tag ins Protokoll.
        $w->network->down['sorben.example'] = true;
        $case = $a->cases()->open($na, Actor::figure($clara), 'application.general', $clara->id, ['authority' => [$a->entities()->resolve('amt@sorben.example')->id]], ['subject' => 'Antrag', 'text' => 'Bitte.']);
        $w->clock->advance(60);
        $a->states()->rotateKey($na);
        $w->clock->advance(86400);
        $w->network->down = [];
        $w->run(3, 60);
        self::assertSame(1, $b->cases()->get($sb, $case->id)->headSeq);
        $file = $b->cases()->evidence($sb, $case->id);

        // Wochen später stellt sich heraus, dass auch der frühere Schlüssel in fremden Händen ist.
        $w->clock->advance(20 * 86400);
        $a->states()->rotateKey($a->states()->get($na->id), true, null, true);
        $w->run(3);
        $keys = $b->discovery()->known($na->id)->keys;
        self::assertSame([true, true, false], [$keys->isRevoked('k1'), $keys->isRevoked('k2'), $keys->isRevoked('k3')]);
        self::assertTrue($b->evidence()->verify($file)['valid']);
        self::assertTrue($b->evidence()->verify($b->cases()->evidence($sb, $case->id))['valid']);
        // Navaria verliert sein Protokoll und lädt den Eintrag nach.
        foreach (['case', 'case_entry', 'case_party'] as $table) {
            $a->db->delete($table, ['state_id' => $na->id]);
        }
        $a->cases()->reconcile($a->states()->get($na->id), $sb->id);
        $w->run(3, 60);
        self::assertSame(1, $a->cases()->get($na, $case->id)->headSeq);
        self::assertSame([], $w->errors);
    }

    /** Der Test spielt den Diebstahl nach: Er liest den Schlüssel der eigenen Testinstanz. @return array{string, string} */
    private static function stolen(\MuLink\Node $node, \MuLink\Federation\State $state): array
    {
        $row = $node->db->one("SELECT kid, secret FROM {state_key} WHERE state_id = ? AND status = 'active'", [$state->id]);

        return [$row['kid'], $node->vault->open($row['secret'])];
    }
}
