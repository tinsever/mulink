<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Crypto\Jws;
use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Eigene Anwendungen: Zugangsschlüssel, Befugnisse, Schnittstelle und Webhooks. */
final class AppsTest extends TestCase
{
    /** @param array<string, mixed>|null $body @return array{int, array<string, mixed>} */
    private static function call(World $w, State $state, string $token, string $path, ?array $body = null): array
    {
        [$path, $query] = \explode('?', $path) + ['', ''];
        $response = $w->network->send(
            $body === null ? 'GET' : 'POST',
            "https://{$state->address}/{$state->handle}/mulink/api?path={$path}" . ($query === '' ? '' : '&' . $query),
            $body === null ? '' : Codec::json($body),
            ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']
        );

        return [$response->status, Codec::object($response->body)];
    }

    /** @return array{World, Node, State, Node, State} */
    private function pair(): array
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);

        return [$w, $a, $na, $b, $sb];
    }

    public function testAnAuthorityDecidesByProgram(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara Degen');
        $milan = World::figure($b, $sb, 'Milan Horn');
        $amt = World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $milan, ['*']);
        $app = $b->apps()->create($sb, $amt, 'Automatisches Visum', ['visa.application.*', 'mail.send', 'events.publish'], ['case.*'], 'https://bot.example/hook');

        // Der Webhook prüft die Unterschrift und entscheidet sofort über die Schnittstelle.
        $calls = 0;
        $broken = true;
        $w->network->services['https://bot.example/hook'] = function (string $body, array $headers) use ($w, $sb, $app, &$calls, &$broken): Response {
            $calls++;
            self::assertSame('sha256=' . \hash_hmac('sha256', $headers['X-MuLink-Time'] . '.' . $body, $app['secret']), $headers['X-MuLink-Signature']);
            foreach (Codec::object($body)['events'] as $event) {
                if ($event['topic'] !== 'case.visa.application') {
                    continue;
                }
                [, $case] = self::call($w, $sb, $app['token'], 'cases/' . $event['data']['case']);
                if (\in_array('grant', \array_column($case['actions'], 'action'), true)) {
                    // Dieselbe Schrittkennung bei jeder Wiederholung, also höchstens eine Entscheidung.
                    [$status] = self::call($w, $sb, $app['token'], "cases/{$case['id']}/actions", ['action' => 'grant', 'step' => 'a1b2c3d4-0000-4000-8000-00000000000a', 'data' => ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']]);
                    self::assertSame(201, $status);
                }
            }
            if ($broken) {
                $broken = false;

                return new Response(500, 'abgestürzt');
            }

            return new Response(200, 'ok');
        };

        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$a->entities()->resolve('einwanderungsamt@sorben.example')->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);
        $w->run();
        self::assertSame('granted', $a->cases()->get($na, $case->id)->status);
        self::assertStringContainsString('500', (string)$b->apps()->get($sb, $app['id'])['webhook_error']);
        $w->run(3, 120);
        self::assertGreaterThan(1, $calls);
        self::assertNull($b->apps()->get($sb, $app['id'])['webhook_error']);
        self::assertCount(1, $a->credentials()->list($na, 'held', [$clara->id]));

        // Wiederholung mit derselben Kennung ändert nichts, eine neue Entscheidung passt nicht mehr.
        $seq = $b->cases()->get($sb, $case->id)->headSeq;
        self::call($w, $sb, $app['token'], "cases/{$case->id}/actions", ['action' => 'grant', 'step' => 'a1b2c3d4-0000-4000-8000-00000000000a', 'data' => ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']]);
        self::assertSame($seq, $b->cases()->get($sb, $case->id)->headSeq);
        [$status, $error] = self::call($w, $sb, $app['token'], "cases/{$case->id}/actions", ['action' => 'grant', 'data' => ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']]);
        self::assertGreaterThanOrEqual(400, $status);
        self::assertArrayHasKey('error', $error);

        // Post und Bekanntmachung
        [$status] = self::call($w, $sb, $app['token'], 'mail', ['to' => ['clara.degen@navaria.example'], 'subject' => 'Willkommen', 'text' => 'Ihr Visum liegt bereit.', 'id' => $mail = Codec::uuid()]);
        self::assertSame(201, $status);
        self::call($w, $sb, $app['token'], 'mail', ['to' => ['clara.degen@navaria.example'], 'subject' => 'Willkommen', 'text' => 'Ihr Visum liegt bereit.', 'id' => $mail]);
        [$status] = self::call($w, $sb, $app['token'], 'events', ['topic' => 'news.article', 'title' => 'Tausendstes Visum']);
        self::assertSame(201, $status);
        $w->run();
        self::assertCount(1, $a->mailbox()->list([$clara->id], 'inbox'));

        // Der Verlauf nennt die Anwendung und lässt sich ab einer Marke fortsetzen.
        [, $stream] = self::call($w, $sb, $app['token'], 'stream');
        self::assertNotSame([], $stream['events']);
        [, $rest] = self::call($w, $sb, $app['token'], 'stream?after=' . \end($stream['events'])['id']);
        self::assertSame([], $rest['events']);
        self::assertSame([], $w->errors);
    }

    /** Alles, was eine Anwendung lesen darf, und die Fehler, die sie dabei bekommt. */
    public function testReadingThroughTheInterface(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara Degen');
        $milan = World::figure($b, $sb, 'Milan Horn');
        $amt = World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $milan, ['*']);
        $app = $b->apps()->create($sb, $amt, 'Aktenablage', ['*'], ['case.*', 'mail.received']);
        $get = static fn (string $path): array => self::call($w, $sb, $app['token'], $path);
        $photo = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $file = ['name' => 'pass.png', 'mediaType' => 'image/png', 'size' => \strlen((string)\base64_decode($photo)), 'digest' => \hash('sha256', (string)\base64_decode($photo)), 'content' => $photo];
        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$a->entities()->resolve('einwanderungsamt@sorben.example')->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10', 'documents' => [$file]]);
        $w->run();

        [, $me] = $get('me');
        self::assertSame([$sb->id, 'Aktenablage', [$amt->id]], [$me['state']['id'], $me['app']['name'], \array_column($me['actsFor'], 'id')]);
        self::assertSame([['id' => $na->id, 'name' => 'Navaria', 'address' => 'navaria.example', 'recognition' => 'none', 'theirRecognition' => 'none']], $get('partners')[1]['partners']);
        self::assertContains('visa.application', \array_column($get('definitions')[1]['definitions'], 'type'));

        // Teilnehmer suchen und nachschlagen, auch in anderen Staaten
        self::assertSame([$milan->id], \array_column($get('entities?q=milan&kind=person&state=' . $sb->id)[1]['entities'], 'id'));
        self::assertSame([$clara->id, $na->id], [($found = $get('entities?address=clara.degen@navaria.example')[1])['id'], $found['state']]);
        self::assertSame($clara->id, $get('entities/' . $clara->id)[1]['id']);
        self::assertGreaterThanOrEqual(400, $get('entities?address=niemand@navaria.example')[0]);

        // Vorgänge filtern, Verlauf, Datei und Beleg
        $ids = static fn (string $filter): array => \array_column($get('cases' . $filter)[1]['cases'], 'id');
        self::assertSame([$case->id], $ids('?type=visa.application&status=submitted&open=1'));
        self::assertSame([], $ids('?open=0'));
        self::assertSame([], $ids('?type=treaty'));
        self::assertSame([$case->id], $ids('?updatedAfter=2020-01-01T00:00:00Z'));
        self::assertSame([], $ids('?updatedAfter=2090-01-01T00:00:00Z'));
        self::assertSame([], $ids('?offset=1'));
        [, $one] = $get('cases/' . $case->id);
        self::assertSame(['open'], \array_column($one['entries'], 'action'));
        self::assertContains('grant', \array_column($one['actions'], 'action'));
        $digest = $one['data']['documents'][0]['digest'];
        $download = static fn (string $path): Response => $w->network->send('GET', "https://sorben.example/sorben/mulink/api?path={$path}", '', ['Authorization' => 'Bearer ' . $app['token']]);
        self::assertSame(\base64_decode($photo), $download("files/{$digest}&case={$case->id}")->body);
        self::assertSame(404, $download('files/' . \str_repeat('0', 64) . '&case=' . $case->id)->status);
        self::assertSame(404, $download("files/{$digest}&case=" . Codec::uuid())->status);
        self::assertTrue($a->evidence()->verify($get("cases/{$case->id}/evidence")[1])['valid']);

        // Entscheiden mit eigener Schrittnummer: Eine Wiederholung nach einem Abbruch ändert nichts.
        $grant = ['action' => 'grant', 'step' => Codec::uuid(), 'seq' => $one['seq'], 'data' => ['validFrom' => '2026-12-01', 'validUntil' => '2030-12-31']];
        self::assertSame([201, 'granted'], [($first = self::call($w, $sb, $app['token'], "cases/{$case->id}/actions", $grant))[0], $first[1]['status']]);
        self::assertSame($first[1]['seq'], self::call($w, $sb, $app['token'], "cases/{$case->id}/actions", $grant)[1]['seq']);
        self::assertSame(404, self::call($w, $sb, $app['token'], "cases/{$case->id}/unfug", $grant)[0]);
        [$status, $error] = self::call($w, $sb, $app['token'], "cases/{$case->id}/actions", ['action' => 'revoke', 'data' => ['grund' => 'x']]);
        self::assertSame([422, 'grund'], [$status, $error['error']['details']['field'] ?? null]);
        foreach (['step' => 'keine UUID', 'party' => 7, 'related' => 'keine UUID'] as $field => $value) {
            [$status, $error] = self::call($w, $sb, $app['token'], $field === 'related' ? 'cases' : "cases/{$case->id}/actions", [$field => $value] + $grant);
            self::assertSame([422, 'invalid_data'], [$status, $error['error']['code']], $field);
        }
        $w->run();
        $credential = $b->db->value("SELECT id FROM {credential} WHERE side = 'issued'");
        [, $check] = $get('credentials/' . $credential);
        self::assertSame([true, 'valid', 'Sorben'], [$check['authentic'], $check['status'], $check['issuer']]);
        self::assertGreaterThanOrEqual(400, $get('credentials/unfug')[0]);

        // Leere Angaben bleiben ein Objekt. Stellt ein Fremder dieselbe Nummer aus, muss die Anwendung sagen, wen sie meint.
        $same = $a->states()->sign($na, Jws::CREDENTIAL, [
            'mulink' => '1.0', 'id' => $credential, 'kind' => 'visa', 'title' => 'Fremdes Visum', 'issuer' => ['state' => $na->id, 'id' => $na->entityId(), 'name' => 'Navaria'],
            'subject' => $b->entities()->byName($sb, 'einwanderungsamt')->reference(), 'claims' => new \stdClass(), 'validFrom' => '2026-01-01', 'issuedAt' => $a->clock->iso(),
        ]);
        $raw = $download('credentials/' . $same)->body;
        self::assertStringContainsString('"claims":{}', $raw);
        self::assertSame('Navaria', \json_decode($raw, true)['issuer']);
        [$status, $error] = $get('credentials/' . $credential);
        self::assertSame([409, 'conflict'], [$status, $error['error']['code']]);
        self::assertSame('Sorben', $get("credentials/{$credential}&issuer={$sb->id}")[1]['issuer']);

        // Post und Bekanntmachungen
        $a->mailbox()->send($na, Actor::figure($clara), $clara, [$a->entities()->resolve('einwanderungsamt@sorben.example')], 'Danke', 'Für das Visum', [], null, Codec::uuid());
        $w->run();
        [, $mail] = $get('mail');
        self::assertSame(['Danke', 'Für das Visum', $clara->id, false], [$mail['mail'][0]['subject'], $mail['mail'][0]['text'], $mail['mail'][0]['from']['id'], $mail['mail'][0]['read']]);
        self::assertSame([], $get('mail?offset=1')[1]['mail']);
        self::assertSame(422, self::call($w, $sb, $app['token'], 'events', ['topic' => 'news.article', 'title' => 'x', 'data' => [1, 2]])[0]);
        self::call($w, $sb, $app['token'], 'events', ['topic' => 'news.article', 'title' => 'Zahlen', 'data' => ['leer' => new \stdClass()]]);
        $event = $w->network->send('GET', 'https://sorben.example/sorben/mulink/api?path=events&topic=news.*', '', ['Authorization' => 'Bearer ' . $app['token']]);
        self::assertStringContainsString('"data":{"leer":{}}', $event->body);
        self::assertSame(404, $get('gibt-es-nicht')[0]);
        self::assertSame([], $w->errors);
    }

    public function testAppsStayWithinTheirLimits(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara Degen');
        $milan = World::figure($b, $sb, 'Milan Horn');
        $amt = World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $milan, ['*']);
        $zoll = World::office($b, $sb, 'Zollamt', 'Leitung', $milan, ['*']);
        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$a->entities()->resolve('einwanderungsamt@sorben.example')->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);

        // Fremde Behörde, fehlende Befugnis, falscher oder gesperrter Schlüssel
        $other = $b->apps()->create($sb, $zoll, 'Zollprogramm', ['*'], ['*']);
        self::assertSame(404, self::call($w, $sb, $other['token'], 'cases/' . $case->id)[0]);
        self::assertSame([], self::call($w, $sb, $other['token'], 'cases')[1]['cases']);
        self::assertSame([], self::call($w, $sb, $other['token'], 'stream')[1]['events']);
        $reader = $b->apps()->create($sb, $amt, 'Statistik', ['api.read'], ['case.*']);
        $grant = ['action' => 'grant', 'data' => ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']];
        self::assertContains(self::call($w, $sb, $reader['token'], "cases/{$case->id}/actions", $grant)[0], [403, 404]);
        self::assertSame(403, self::call($w, $sb, $reader['token'], 'mail', ['to' => ['clara.degen@navaria.example'], 'subject' => 'x', 'text' => 'x'])[0]);
        self::assertSame(403, self::call($w, $sb, $reader['token'], 'events', ['topic' => 'news.article', 'title' => 'x'])[0]);
        self::assertSame(401, self::call($w, $sb, 'mulink_' . \str_repeat('x', 30), 'me')[0]);
        // Ein Schlüssel gilt nur in seinem Staat.
        self::assertSame(401, self::call($w, $na, $other['token'], 'me')[0]);
        $token = $b->apps()->renewToken($sb, $reader['id']);
        self::assertSame(401, self::call($w, $sb, $reader['token'], 'me')[0]);
        self::assertSame(200, self::call($w, $sb, $token, 'me')[0]);
        $b->apps()->update($sb, $reader['id'], 'Statistik', ['api.read'], [], '', false);
        self::assertSame(401, self::call($w, $sb, $token, 'me')[0]);
        self::assertSame('submitted', $b->cases()->get($sb, $case->id)->status);
        self::assertSame([], $w->errors);
    }

    public function testOnlyTheStateSpeaksForTheState(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $company = $b->entities()->create($sb, 'company', 'Morgenblatt');
        $paper = $b->apps()->create($sb, $company, 'Redaktion', ['*'], ['*']);
        $chancery = $b->apps()->create($sb, $b->entities()->local($sb->entityId()), 'Staatskanzlei', ['*'], ['*']);
        $b->events()->revoke($sb, $na->id, '*');
        $b->db->run("DELETE FROM {subscription} WHERE direction = 'in'");
        $data = ['state' => $na->id, 'status' => 'recognized'];

        // Eine Firma darf berichten, aber nicht für den Staat sprechen.
        self::assertSame(201, self::call($w, $sb, $paper['token'], 'events', ['topic' => 'news.article', 'title' => 'Wetter'])[0]);
        foreach (['diplomacy.recognition', 'economy.rate', 'trade.sanction', 'state.office'] as $topic) {
            self::assertSame(403, self::call($w, $sb, $paper['token'], 'events', ['topic' => $topic, 'title' => 'x', 'data' => $data])[0], $topic);
        }
        // Auch die Unterschrift eines anderen Staates macht aus einer Firma keine Regierung.
        $b->events()->publish($sb, Actor::system(), $company, 'diplomacy.recognition', 'Unfug', '', $data, ['notify' => [$na->id]]);
        $w->run();
        self::assertSame('none', $a->peers()->find($na, $sb->id)['their_recognition']);

        // Die Erklärung des Staates gilt auf beiden Seiten, auch ohne Abo und nur einmal.
        $declare = static fn (array $more = []): array => self::call($w, $sb, $chancery['token'], 'events', $more + ['topic' => 'diplomacy.recognition', 'title' => 'Wir erkennen Navaria an', 'summary' => 'Nach dem Besuch.', 'data' => $data, 'id' => 'a1b2c3d4-0000-4000-8000-00000000000b']);
        self::assertSame([201, ['id' => 'a1b2c3d4-0000-4000-8000-00000000000b', 'status' => 'published']], $declare());
        self::assertSame([201, ['id' => 'a1b2c3d4-0000-4000-8000-00000000000b', 'status' => 'published']], $declare());
        $w->run();
        self::assertSame('recognized', $b->peers()->find($sb, $na->id)['recognition']);
        self::assertSame(['recognized', 'Nach dem Besuch.'], [($peer = $a->peers()->find($na, $sb->id))['their_recognition'], $peer['their_recognition_note']]);
        self::assertSame('Wir erkennen Navaria an', $a->events()->list($na, ['topic' => 'diplomacy.recognition'])[0]['title']);
        self::assertGreaterThanOrEqual(400, $declare(['data' => ['state' => $na->id, 'status' => 'vielleicht'], 'id' => Codec::uuid()])[0]);
        self::assertSame(201, self::call($w, $sb, $chancery['token'], 'events', ['topic' => 'economy.rate', 'title' => 'Kurs', 'data' => ['currency' => ['code' => 'SOR']]])[0]);
        self::assertSame([], $w->errors);
    }

    /** Lehnt der Herausgeber ein Muster ab, gilt es auf beiden Seiten nicht als abonniert. */
    public function testDeniedPatternsAreNotSubscribed(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $office = $b->entities()->create($sb, 'institution', 'Presseamt');
        $b->events()->publish($sb, Actor::system(), $office, 'news.article', 'Von gestern');
        $a->db->run('DELETE FROM {subscription}');
        $b->db->run('DELETE FROM {subscription}');
        $a->db->run('DELETE FROM {event}');
        $b->events()->revoke($sb, $na->id, 'news.*');
        $a->events()->subscribe($na, $sb->id, 'news.*');
        $a->events()->subscribe($na, $sb->id, 'state.*');
        $w->run();
        self::assertSame(['news.*' => 'denied', 'state.*' => 'active'], \array_column($a->events()->subscriptions($na, 'out'), 'status', 'topic'));
        self::assertSame([], $a->events()->list($na), 'Auch Früheres holt niemand nach.');

        // Schickt der Herausgeber trotzdem etwas, nimmt es hier niemand an.
        $b->db->run("UPDATE {subscription} SET status = 'active'");
        $b->events()->publish($sb, Actor::system(), $office, 'news.article', 'Aus Versehen');
        $w->run();
        self::assertSame([], $a->events()->list($na));
        self::assertStringContainsString('rejected_by_policy', (string)$b->db->value("SELECT error FROM {message} WHERE direction = 'out' AND type = 'event.publish' ORDER BY id DESC LIMIT 1"));
    }
}
