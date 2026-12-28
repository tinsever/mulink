<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;

/** Ein unbeteiligter dritter Staat, der nur die Kennung eines Vorgangs kennt. */
final class OutsiderTest extends AttackCase
{
    private function situation(): array
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Amt', 'Beamter', $milan, ['*']);
        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$office->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);
        $w->run();
        $spy = World::figure($c, $dc, 'Spion');
        $entry = function (string $caseId, int $seq) use ($c, $dc, $spy): string {
            $step = self::step($c, $dc, [
                'case' => $caseId, 'type' => 'visa.application', 'action' => 'open', 'role' => 'applicant', 'party' => $spy->id, 'title' => 'x', 'data' => ['purpose' => 'x', 'arrival' => '2027-01-10'],
                'parties' => ['applicant' => [['state' => $dc->id] + $spy->reference()], 'authority' => [['state' => $dc->id, 'id' => $dc->entityId(), 'name' => 'x', 'kind' => 'state']]],
            ]);

            return $c->states()->sign($dc, Jws::ENTRY, [
                'mulink' => '1.0', 'case' => $caseId, 'type' => 'visa.application', 'version' => 1, 'host' => $dc->id, 'seq' => $seq, 'prev' => null, 'time' => $c->clock->iso(), 'status' => 'submitted',
                'step' => $c->states()->sign($dc, Jws::STEP, $step),
            ]);
        };

        return [$w, $a, $na, $b, $sb, $c, $dc, $case, $entry];
    }

    public function testOutsiderCannotFreezeACase(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc, $case, $entry] = $this->situation();
        foreach ([[$a, $na], [$b, $sb]] as [$node, $state]) {
            $node->messenger()->accept($state, self::message($c, $dc, $state->id, 'case.entry', ['entry' => $entry($case->id, 1)]));
            $node->flush();
        }
        self::assertSame([null, null], [$a->cases()->get($na, $case->id)->frozen, $b->cases()->get($sb, $case->id)->frozen]);
    }

    public function testOutsiderLearnsNothing(): void
    {
        [, $a, $na, , , $c, $dc, $case, $entry] = $this->situation();
        $query = fn (string $id): array => \array_intersect_key(self::receipt($a->messenger()->accept($na, self::message($c, $dc, $na->id, 'case.entry', ['entry' => $entry($id, 90)])))['error'], ['code' => 1, 'details' => 1]);
        self::assertSame($query(Codec::uuid()), $query($case->id));
    }

    public function testClaimInCaseListFreezesNothing(): void
    {
        [$w, $a, $na, , , $c, $dc, $case] = $this->situation();
        // Delmara antwortet auf case.list mit einem Vorgang, an dem es nicht beteiligt ist.
        $id = $a->messenger()->send($na, $dc->id, 'case.list', ['after' => null]);
        $row = $a->db->one('SELECT * FROM {message} WHERE message_id = ?', [$id]);
        $inbox = $a->discovery()->get($dc->id)->endpoint('inbox');
        $asked = [];
        $w->network->services[$inbox] = function (string $body) use ($c, $dc, $na, $case, &$asked): \MuLink\Http\Response {
            $m = Jws::parse(\json_decode($body, true)['message'], Jws::MESSAGE);
            $asked[] = [$m->payload['type'], $m->payload['body']['after'] ?? null];
            $r = $c->states()->sign($dc, Jws::RECEIPT, [
                'mulink' => '1.0', 'message' => $m->payload['id'], 'digest' => $m->digest(), 'from' => $dc->id, 'to' => $na->id, 'time' => $c->clock->iso(), 'status' => 'accepted',
                'result' => ['cases' => [['case' => $case->id, 'seq' => 1, 'digest' => \str_repeat('A', 43)]], 'next' => null],
            ]);

            return \MuLink\Http\Response::json(['receipt' => $r]);
        };
        $w->run(3, 700);
        self::assertNotNull($row);
        self::assertSame('delivered', $a->db->value('SELECT status FROM {message} WHERE message_id = ?', [$id]), (string)$a->db->value('SELECT error FROM {message} WHERE message_id = ?', [$id]));
        self::assertNull($a->cases()->get($na, $case->id)->frozen);
        self::assertSame([['case.list', null], ['case.sync', 0]], $asked, 'Bliebe die Nachfrage aus, wüsste Delmara, dass es den Vorgang gibt.');
    }

    /** Wer die Nummer eines Nachweises kennt, kann ihn nicht mit einem eigenen verdrängen. */
    public function testForeignCredentialWithTheSameNumberChangesNothing(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Amt', 'Beamter', $milan, ['*']);
        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$office->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);
        $w->run();
        $w->network->down['navaria.example'] = true;
        $b->cases()->act($sb, $case->id, Actor::figure($milan), $office->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']);
        $id = (string)$b->db->value("SELECT id FROM {credential} WHERE side = 'issued'");
        $fake = $c->states()->sign($dc, Jws::CREDENTIAL, [
            'mulink' => '1.0', 'id' => $id, 'kind' => 'visa', 'title' => 'Falsches Visum', 'issuer' => ['state' => $dc->id, 'id' => $dc->entityId(), 'name' => 'Delmara'], 'subject' => $clara->reference(),
            'claims' => new \stdClass(), 'validFrom' => '2026-01-01', 'issuedAt' => $c->clock->iso(),
        ]);
        self::assertSame('accepted', self::receipt($a->messenger()->accept($na, self::message($c, $dc, $na->id, 'credential.issue', ['credential' => $fake])))['status']);
        $w->network->down = [];
        $w->run(3, 700);
        $after = $a->cases()->get($na, $case->id);
        self::assertSame(['granted', null], [$after->status, $after->frozen]);
        $title = static fn (?string $issuer): string => $a->credentials()->get($na, $id, null, $issuer)['title'];
        self::assertSame(['Falsches Visum', $title(null)], [$title($dc->id), $title($sb->id)], 'Ohne Aussteller zählt der Nachweis aus dem Vorgang.');
        self::assertNotSame($title($sb->id), $title($dc->id));
        // Der Widerruf des einen lässt den anderen in Ruhe.
        $b->credentials()->revoke($sb, Actor::figure($milan), $id, 'Irrtum');
        $w->run();
        $status = static fn (string $issuer): string => $a->credentials()->get($na, $id, 'held', $issuer)['status'];
        self::assertSame(['revoked', 'valid'], [$status($sb->id), $status($dc->id)]);
        $links = \array_map(static fn (array $n): string => (string)($n['route'] ?? $n['link'] ?? ''), $a->db->all("SELECT * FROM {notification} WHERE kind = 'credential'"));
        self::assertContains("nachweise/{$id}?von={$sb->id}", $links, \json_encode($links));
    }

    /** Ist ein Vorgang wegen einer falschen Unterschrift angehalten, laufen weitere Einträge trotzdem durch. */
    public function testFrozenCaseTakesNoEntries(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $milan, ['*']);
        $case = $a->cases()->open($na, \MuLink\Identity\Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$a->entities()->resolve($office->address)->id]], ['purpose' => 'Reise', 'arrival' => '2031-01-10']);
        $w->run();
        $a->db->run("UPDATE {case} SET frozen = 'Die Unterschrift zu Eintrag 1 ließ sich nicht bestätigen' WHERE id = ?", [$case->id]);
        $b->cases()->act($sb, $case->id, \MuLink\Identity\Actor::figure($milan), $office->id, 'grant', ['validFrom' => '2030-01-01', 'validUntil' => '2032-12-31']);
        $w->run();
        $state = $a->cases()->get($na, $case->id);
        self::assertNotNull($state->frozen);
        self::assertSame('submitted', $state->status, 'Nachweise bei Clara: ' . \json_encode($a->db->value('SELECT COUNT(*) FROM {credential} WHERE state_id = ?', [$na->id])));
    }
}
