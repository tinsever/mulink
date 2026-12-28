<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Tests\Support\World;
use MuLink\Version;

/** Angaben in falscher Form werden mit dem richtigen Fehler abgelehnt und nicht zurechtgebogen. */
final class StrictFormTest extends AttackCase
{
    public function testAListIsNoObject(): void
    {
        self::assertSame([], Codec::object(' {}'));
        $this->expectException(ProtocolError::class);
        Codec::object('[]');
    }

    public function testVersionHasNoLineBreak(): void
    {
        self::assertTrue(Version::supports('1.7'));
        self::assertFalse(Version::supports("1.0\n"));
    }

    public function testNotesHaveALimit(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        foreach (['link.request', 'link.decline', 'link.end'] as $type) {
            $body = $type === 'link.request' ? ['address' => $na->address, 'profile' => $a->states()->profileJws($na)] : [];
            foreach ([\str_repeat('ä', 1001), ['x']] as $note) {
                $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, $type, $body + ['note' => $note])));
                self::assertSame('invalid_data', $q['error']['code'] ?? '', $type);
            }
        }
        self::assertTrue($b->peers()->isConnected($sb, $na->id), 'Eine abgelehnte Nachricht ändert nichts.');
    }

    /** Spec 04 §3: Erst die Form des Umschlags, dann Empfänger und Absender. */
    public function testTheEnvelopeIsCheckedFirst(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $stranger = $w->state('fremd.example', 'Fremd');
        foreach ([['body' => []], ['body' => [1]], ['body' => 'x'], ['time' => '2026-01-15'], ['time' => 'gestern'], ['expires' => 'x'], ['expires' => null]] as $wrong) {
            foreach ([[$a, $na, $sb->id], [$a, $na, $na->id], [$w->nodes[2], $stranger, $sb->id]] as [$node, $sender, $to]) {
                $r = $b->messenger()->accept($sb, self::message($node, $sender, $to, 'link.end', [], $wrong));
                self::assertSame([400, 'invalid_request'], [$r->status, self::receipt($r)['error']['code'] ?? ''], (string)\json_encode($wrong));
            }
        }
        self::assertTrue($b->peers()->isConnected($sb, $na->id));
    }

    public function testEndlessRedirectsAreTemporary(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $w->network->static['https://weit.example/.well-known/mulink.json'] = new Response(302, '', ['location' => 'https://weit.example/']);
        try {
            $b->discovery()->find('weit.example');
            self::fail('Dort meldet sich kein Staat.');
        } catch (ProtocolError $e) {
            self::assertSame('unavailable', $e->errorCode);
        }
    }

    public function testSyncNeedsACase(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        foreach ([[], ['case' => 'x', 'after' => 0], ['case' => Codec::uuid()], ['case' => Codec::uuid(), 'after' => -1], ['case' => Codec::uuid(), 'after' => '3'], ['case' => Codec::uuid(), 'after' => 0, 'withdraw' => 'x']] as $body) {
            $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.sync', $body)));
            self::assertSame('invalid_data', $q['error']['code'] ?? '', \json_encode($body));
        }
        $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.sync', ['case' => Codec::uuid(), 'after' => 0])));
        self::assertFalse($q['result']['known']);

        // Zurücknehmen kann einen Schritt nur, wer das Protokoll führt.
        $clara = World::figure($a, $na, 'Clara');
        World::office($b, $sb, 'Amt', 'Leitung', World::figure($b, $sb, 'Milan'), ['*']);
        $case = $a->cases()->open($na, Actor::figure($clara), 'application.general', $clara->id, ['authority' => [$a->entities()->resolve('amt@sorben.example')->id]], ['subject' => 'x', 'text' => 'x']);
        $w->run();
        $ask = ['case' => $case->id, 'after' => 0, 'withdraw' => Codec::uuid()];
        self::assertSame('invalid_request', self::receipt($a->messenger()->accept($na, self::message($b, $sb, $na->id, 'case.sync', $ask)))['error']['code']);
        self::assertTrue(self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.sync', $ask)))['result']['withdrawn']);
    }

    public function testCredentialsAreCompleteAndKeepTheirContent(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $milan = World::figure($b, $sb, 'Milan');
        $good = [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'kind' => 'visa', 'title' => 'Visum', 'issuer' => ['state' => $na->id, 'id' => $na->entityId(), 'name' => 'Navaria'], 'subject' => $milan->reference(),
            'claims' => new \stdClass(), 'validFrom' => '2030-01-01', 'validUntil' => '2030-02-28', 'issuedAt' => $a->clock->iso(),
        ];
        $send = static fn (array $c): string => (static fn (array $q): string => $q['error']['code'] ?? $q['status'])(self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'credential.issue', ['credential' => $a->states()->sign($na, Jws::CREDENTIAL, $c)]))));
        foreach ([['title' => ''], ['title' => \str_repeat('x', 201)], ['claims' => []], ['claims' => 'x'], ['validFrom' => '2030-02-30'], ['validFrom' => 'bald'], ['validUntil' => 'nie'], ['issuer' => ['name' => 7] + $good['issuer']], ['subject' => ['id' => $milan->id]]] as $wrong) {
            self::assertSame('invalid_data', $send($wrong + $good), \json_encode($wrong));
        }
        foreach (['title', 'claims', 'validFrom', 'issuedAt'] as $field) {
            self::assertSame('invalid_data', $send(\array_diff_key($good, [$field => 1])), $field);
        }
        self::assertSame(['accepted', 'accepted', 'conflict'], [$send($good), $send($good), $send(['title' => 'Diplomatenpass'] + $good)]);
        self::assertSame('Visum', $b->credentials()->get($sb, $good['id'], 'held')['title']);
    }

    /** Spec 07 §5: Ein Nachweis mit falscher Unterschrift macht dem echten Platz, der bekannte Status bleibt. */
    public function testTheGenuineCredentialReplacesAnUnverifiedOne(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Amt', 'Beamter', $milan, ['*']);
        $case = $a->cases()->open($na, \MuLink\Identity\Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$office->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);
        $w->run();
        $b->cases()->act($sb, $case->id, \MuLink\Identity\Actor::figure($milan), $office->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']);
        $w->run();
        $held = fn (): array => \array_map(static fn (array $row): string => $a->credentials()->get($na, $row['id'], 'held', $row['issuer_id'])['jws'], $a->credentials()->list($na, 'held', [$clara->id]));
        $genuine = $held()[0];
        $a->db->run('UPDATE {credential} SET jws = ? WHERE state_id = ?', [\substr($genuine, 0, -86) . \str_repeat('A', 86), $na->id]);
        self::assertFalse($a->credentials()->holds($na, $clara->id, 'visa'), 'Eine falsche Unterschrift öffnet keine Tür.');
        $send = static fn (string $jws): string => (static fn (array $q): string => $q['error']['code'] ?? $q['status'])(self::receipt($a->messenger()->accept($na, self::message($b, $sb, $na->id, 'credential.issue', ['credential' => $jws]))));
        self::assertSame('accepted', $send($genuine));
        self::assertSame([$genuine], $held());
        self::assertTrue($a->credentials()->holds($na, $clara->id, 'visa'));
    }

    /** Spec 05 §3: Der Protokollführer achtet auf die Adresse eines dritten Staates, die übrigen nehmen den Eintrag an. */
    public function testThirdPartiesNeedAnAddress(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $dora = World::figure($c, $dc, 'Dora');
        $type = [
            'type' => 'test.example:dreier', 'version' => 1, 'title' => 'Zu dritt', 'roles' => ['a' => ['title' => 'A'], 'b' => ['title' => 'B'], 'c' => ['title' => 'C']], 'opener' => 'a', 'host' => 'b',
            'states' => ['fertig' => ['title' => 'Fertig', 'final' => true]], 'actions' => ['open' => ['title' => 'Senden', 'to' => 'fertig']],
        ];
        $party = static fn (\MuLink\Identity\Entity $e, array $more = []): array => $more + ['state' => $e->stateId, 'id' => $e->id, 'name' => $e->name, 'kind' => $e->kind];
        $step = fn (array $third): array => self::step($a, $na, [
            'type' => $type['type'], 'action' => 'open', 'role' => 'a', 'party' => $clara->id, 'title' => 'x', 'definition' => $type, 'parties' => ['a' => [$party($clara)], 'b' => [$party($milan)], 'c' => [$party($dora, $third)]],
        ]);
        $send = fn (array $third): string => (static fn (array $q): string => $q['error']['code'] ?? $q['status'])(self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.step', ['step' => $a->states()->sign($na, Jws::STEP, $step($third))]))));
        self::assertSame(['invalid_data', 'invalid_data', 'invalid_data', 'accepted'], [$send([]), $send(['address' => '']), $send(['address' => 'dora']), $send(['address' => $dora->address])]);

        $s = $step([]);
        $entry = $b->states()->sign($sb, Jws::ENTRY, [
            'mulink' => '1.0', 'case' => $s['case'], 'type' => $type['type'], 'version' => 1, 'host' => $sb->id, 'seq' => 1, 'prev' => null, 'time' => $b->clock->iso(), 'status' => 'fertig', 'step' => $a->states()->sign($na, Jws::STEP, $s),
        ]);
        $q = self::receipt($c->messenger()->accept($dc, self::message($b, $sb, $dc->id, 'case.entry', ['entry' => $entry])));
        self::assertSame('accepted', $q['status'], \json_encode($q, \JSON_UNESCAPED_UNICODE));
    }

    /** Spec 01 §6: Ein leeres Objekt ist `{}`, auch tief im Inhalt und auf dem Weg zu den Anwendungen. */
    public function testEmptyObjectsStayObjects(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $b->events()->subscribe($sb, $na->id, 'news.*');
        $w->run();
        $source = $a->entities()->local($na->entityId());
        $a->events()->publish($na, \MuLink\Identity\Actor::system(), $source, 'news.article', 'Titel', '', ['innen' => new \stdClass(), 'liste' => []]);
        $a->events()->publish($na, \MuLink\Identity\Actor::system(), $source, 'news.article', 'Leer', '', []);
        $w->run();
        foreach ([[$a, $na], [$b, $sb]] as [$node, $state]) {
            $found = \array_column(\array_filter(\json_decode(Codec::json($node->stream()->read($state, 0, ['news.*'], null))), static fn (object $e): bool => isset($e->data->event)), 'data');
            self::assertSame(['{"innen":{},"liste":[]}', '{}'], \array_map(static fn (object $e): string => Codec::json($e->data), $found), $state->name);
        }
    }

    /** Wer eben noch viel geschrieben hat, ist nach dem Ende der Verbindung nicht sofort an der Grenze für Fremde. */
    public function testStrangersHaveTheirOwnLimit(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        for ($i = 0; $i < 40; $i++) {
            self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.list', [])));
        }
        self::assertSame('accepted', self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'link.end', [])))['status']);
        self::assertSame('not_connected', self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.list', [])))['error']['code']);
    }

    /** Hat der Partner um Zurückhaltung gebeten, löst seine nächste Nachricht keinen neuen Schwall aus. */
    public function testRateLimitedMessagesKeepWaiting(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $later = $a->clock->now() + 900;
        foreach (['rate_limited' => $later, 'unavailable' => $a->clock->now()] as $code => $expected) {
            $a->db->run("DELETE FROM {message} WHERE direction = 'out'");
            $w->network->down['sorben.example'] = true;
            $a->messenger()->send($na, $sb->id, 'case.list', []);
            $a->db->run("UPDATE {message} SET attempts = 1, next_at = ?, error = ? WHERE direction = 'out'", [$later, Codec::json(['code' => $code, 'message' => 'x'])]);
            $a->messenger()->wake($sb->id);
            $next = (int)$a->db->value("SELECT next_at FROM {message} WHERE direction = 'out'");
            // Zwischen Vorbereitung und Wecken kann die Uhr eine Sekunde weiterspringen.
            self::assertThat($next, self::logicalAnd(self::greaterThanOrEqual($expected), self::lessThanOrEqual(\max($expected, $a->clock->now()))), $code);
        }
        $a->messenger()->wake($sb->id, true);
        self::assertLessThanOrEqual($a->clock->now(), (int)$a->db->value("SELECT next_at FROM {message} WHERE direction = 'out'"));
    }

    public function testDescriptionOfTheLogin(): void
    {
        [$w, $a, $na] = $this->two();
        $data = \json_decode($a->endpoint()->handle($na, 'openid', new Request('GET', '', [], [], '', [], '', []))->body, true);
        self::assertSame(['https://navaria.example', ['EdDSA'], ['S256']], [$data['issuer'], $data['id_token_signing_alg_values_supported'], $data['code_challenge_methods_supported']]);
    }
}
