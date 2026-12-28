<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Cases\Definition;
use MuLink\Cases\Fields;
use MuLink\Crypto\Jws;
use MuLink\Crypto\KeyLog;
use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Angriffe und Störungen, gegen die der Standard schützt. */
final class SecurityTest extends TestCase
{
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

    /** @return array{World, Node, State, Node, State, Node, State} */
    private function three(): array
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $c = $w->node('delmara.example');
        $dc = $w->state('', 'Delmara', $c);
        $w->connect($a, $na, $c, $dc);
        $w->connect($b, $sb, $c, $dc);

        return [$w, $a, $na, $b, $sb, $c, $dc];
    }

    private static function code(callable $work): string
    {
        try {
            $work();
        } catch (ProtocolError $e) {
            return $e->errorCode;
        }

        return '';
    }

    /** Verändert den Inhalt eines JWS, ohne neu zu unterschreiben. */
    private static function tamper(string $jws, callable $change): string
    {
        [$head, $body, $signature] = \explode('.', $jws);

        return $head . '.' . Codec::b64(Codec::json($change(Codec::object(Codec::unb64($body))))) . '.' . $signature;
    }

    private function visa(Node $a, State $na, Node $b, State $sb): array
    {
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $amt = World::office($b, $sb, 'Amt', 'Beamter', $milan, ['*']);
        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$amt->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);

        return [$case, $clara, $milan, $amt];
    }

    public function testKeyLogKeepsOldKeysVerifiable(): void
    {
        $root = \sodium_crypto_sign_seed_keypair(\str_repeat("\1", 32));
        $rootPublic = \sodium_crypto_sign_publickey($root);
        $secret = \sodium_crypto_sign_secretkey($root);
        $id = KeyLog::stateId($rootPublic);
        $k1 = ['kid' => 'k1', 'public' => Codec::b64(\str_repeat("\2", 32)), 'status' => 'active', 'since' => '2027-01-01T00:00:00Z'];
        $k2 = ['kid' => 'k2', 'public' => Codec::b64(\str_repeat("\3", 32)), 'status' => 'active', 'since' => '2027-02-01T00:00:00Z'];
        $first = KeyLog::entry($id, 0, '2027-01-01T00:00:00Z', null, $rootPublic, [$k1], $secret);
        $next = static fn (array $keys): array => [$first, KeyLog::entry($id, 1, '2027-02-01T00:00:00Z', $first, $rootPublic, $keys, $secret)];
        $retired = ['status' => 'retired', 'until' => '2027-02-01T00:00:00Z'] + $k1;

        self::assertCount(2, KeyLog::verify($id, $next([$retired, $k2]))->keys);
        foreach ([
            'verschwunden' => [$k2],
            'anderer Schlüssel' => [['public' => $k2['public']] + $retired, $k2],
            'anderer Beginn' => [['since' => '2026-01-01T00:00:00Z'] + $retired, $k2],
            'Ende fehlt' => [['status' => 'retired'] + $k1, $k2],
            'doppelt' => [$k1, $k1],
        ] as $why => $keys) {
            self::assertSame('invalid_signature', self::code(fn () => KeyLog::verify($id, $next($keys))), $why);
        }
        $log = $next([['status' => 'revoked'] + $retired, $k2]);
        $log[] = KeyLog::entry($id, 2, '2027-03-01T00:00:00Z', $log[1], $rootPublic, [$retired, $k2], $secret);
        self::assertSame('invalid_signature', self::code(fn () => KeyLog::verify($id, $log)), 'Widerruf rückgängig');
    }

    public function testNobodyCanClaimTheAddressOfAnotherState(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $fake = $w->node('falsch.example');
        $evil = $w->state('', 'Falsch', $fake);
        // Der Angreifer unterschreibt ein Profil mit der Adresse von Sorben.
        $payload = ['address' => 'sorben.example', 'name' => 'Sorben'] + Jws::parse($fake->states()->profileJws($evil), Jws::PROFILE)->payload;
        $fake->db->update('state', ['profile_jws' => $fake->states()->sign($evil, Jws::PROFILE, $payload)], ['id' => $evil->id]);

        self::assertSame('conflict', self::code(fn () => $a->discovery()->find('falsch.example')));
        self::assertNull($a->discovery()->known($evil->id));
        self::assertSame($sb->id, $a->discovery()->find('sorben.example')->id);
    }

    public function testOutsidersLearnNothingAboutACase(): void
    {
        [, $a, $na, $b, $sb, $c, $dc] = $this->three();
        [$case, , , $amt] = $this->visa($a, $na, $b, $sb);
        $spion = World::figure($c, $dc, 'Spion');
        $step = $c->states()->sign($dc, Jws::STEP, [
            'mulink' => '1.0', 'case' => $case->id, 'step' => Codec::uuid(), 'type' => 'visa.application', 'version' => 1, 'action' => 'withdraw', 'author' => $dc->id, 'role' => 'applicant',
            'party' => $spion->id, 'actor' => ['name' => 'Spion'], 'time' => $c->clock->iso(), 'base' => ['seq' => 0, 'digest' => ''], 'data' => new \stdClass(),
        ]);
        $c->messenger()->send($dc, $sb->id, 'case.step', ['step' => $step]);
        $c->flush();
        $receipt = Jws::parse($c->db->value("SELECT receipt FROM {message} WHERE type = 'case.step'"), Jws::RECEIPT)->payload;
        self::assertSame('rejected', $receipt['status']);
        self::assertSame('not_found', $receipt['error']['code']);
        self::assertSame([], $receipt['result']);
        self::assertNotSame('', $amt->id);
    }

    public function testWithdrawnStepStaysWithdrawnEvenIfItArrivesLater(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        [$case, $clara] = $this->visa($a, $na, $b, $sb);
        $w->network->down['sorben.example'] = true;
        $a->cases()->act($na, $case->id, Actor::figure($clara), $clara->id, 'withdraw');
        $late = $a->db->value("SELECT jws FROM {message} WHERE type = 'case.step' AND status = 'queued'");
        $w->network->down = [];
        $a->cases()->withdraw($na, $a->cases()->get($na, $case->id));
        $w->run();
        self::assertNull($a->cases()->get($na, $case->id)->pending);
        self::assertSame('submitted', $a->cases()->get($na, $case->id)->status);

        // Die alte Nachricht hing irgendwo im Netz und kommt erst jetzt an.
        $response = $b->messenger()->accept($sb, $late);
        self::assertSame(409, $response->status);
        self::assertSame('withdrawn', Jws::parse($response->decode()['receipt'], Jws::RECEIPT)->payload['error']['code']);
        self::assertSame('submitted', $b->cases()->get($sb, $case->id)->status);
    }

    public function testStepIdsAreBoundToTheirContent(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        [$case, $clara, $milan, $amt] = $this->visa($a, $na, $b, $sb);
        $b->cases()->act($sb, $case->id, Actor::figure($milan), $amt->id, 'ask', ['question' => 'Warum?']);
        $w->run();
        $a->cases()->act($na, $case->id, Actor::figure($clara), $clara->id, 'answer', ['answer' => 'Darum.']);
        $message = Jws::parse($a->db->value("SELECT jws FROM {message} WHERE type = 'case.step' ORDER BY id DESC"), Jws::MESSAGE)->payload;
        $step = Jws::parse($message['body']['step'], Jws::STEP)->payload;
        $step['data']['answer'] = 'Etwas anderes.';
        $jws = $a->states()->sign($na, Jws::MESSAGE, ['id' => Codec::uuid(), 'body' => ['step' => $a->states()->sign($na, Jws::STEP, $step)]] + $message);
        $response = $b->messenger()->accept($sb, $jws);
        self::assertSame('conflict', Jws::parse($response->decode()['receipt'], Jws::RECEIPT)->payload['error']['code']);
    }

    public function testRenewedMessagesKeepEmptyObjects(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        [$case, $clara] = $this->visa($a, $na, $b, $sb);
        $w->network->down['sorben.example'] = true;
        $a->cases()->act($na, $case->id, Actor::figure($clara), $clara->id, 'withdraw');
        $w->clock->advance(7200);
        $a->states()->rotateKey($na, true);
        $message = Jws::parse($a->db->value("SELECT jws FROM {message} WHERE type = 'case.step' AND status = 'queued'"), Jws::MESSAGE);
        self::assertSame($na->id . '#k2', $message->header['kid']);
        $step = $message->payload['body']['step'];
        self::assertSame($na->id . '#k2', Jws::parse($step, Jws::STEP)->header['kid']);
        self::assertStringContainsString('"data":{}', Codec::unb64(\explode('.', $step)[1]));
        $w->network->down = [];
        $w->run(3, 700);
        self::assertSame('withdrawn', $b->cases()->get($sb, $case->id)->status);
        self::assertSame('withdrawn', $a->cases()->get($na, $case->id)->status);
        self::assertSame([], $w->errors);
    }

    public function testRenewedStepsAreRecognizedAsTheSame(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        [$case, $clara] = $this->visa($a, $na, $b, $sb);
        $a->cases()->act($na, $case->id, Actor::figure($clara), $clara->id, 'withdraw');
        // Der Schritt ist angekommen, aber die Quittung ging verloren. Danach wird der Schlüssel widerrufen.
        $a->db->run("UPDATE {message} SET status = 'queued', receipt = NULL WHERE type = 'case.step'");
        $w->clock->advance(7200);
        $a->states()->rotateKey($na, true);
        $w->run(3, 700);
        self::assertSame([], $a->db->all("SELECT error FROM {message} WHERE type = 'case.step' AND status <> 'delivered'"));
        self::assertSame(2, $b->cases()->get($sb, $case->id)->headSeq);
        self::assertSame([], $w->errors);
    }

    public function testErrorPagesOfAWebServerAreTemporary(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $inbox = $a->discovery()->get($sb->id)->endpoint('inbox');
        foreach ([404, 403, 429, 502] as $status) {
            $w->network->static[$inbox] = new Response($status, '<h1>Wartung</h1>');
            $a->mailbox()->send($na, Actor::figure($clara), $clara, [$a->entities()->resolve('milan@sorben.example')], "Test {$status}", 'Hallo');
        }
        self::assertSame(4, (int)$a->db->value("SELECT COUNT(*) FROM {message} WHERE type = 'mail.send' AND status = 'queued'"));
        $w->network->static = [];
        $w->run(3, 700);
        self::assertCount(4, $b->mailbox()->list([$milan->id], 'inbox'));
    }

    public function testKeyChangeOfAThirdStateDoesNotStopACase(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $actors = [];
        foreach ([[$a, $na], [$b, $sb], [$c, $dc]] as [$node, $state]) {
            $figure = World::figure($node, $state, 'Leitung');
            $node->authority()->grant($state, $node->entities()->local($state->entityId()), $figure, 'Außenamt', ['*'], Actor::system());
            $actors[$state->id] = Actor::figure($figure);
        }
        $case = $a->cases()->open($na, $actors[$na->id], 'treaty', $na->entityId(), ['party' => [$sb->entityId(), $dc->entityId()]], ['name' => 'Dreierpakt', 'text' => 'Artikel 1']);
        $w->run();
        // Delmara tauscht den Schlüssel. Sorben erfährt davon nichts, bekommt aber den neuen Schritt über Navaria.
        $w->network->down['sorben.example'] = true;
        $c->states()->rotateKey($c->states()->get($dc->id));
        $c->cases()->act($c->states()->get($dc->id), $case->id, $actors[$dc->id], $dc->entityId(), 'agree');
        $w->run(1);
        $c->db->run("DELETE FROM {message} WHERE type = 'state.updated'");
        $w->network->down = [];
        $w->run(4, 700);
        self::assertSame(2, $b->cases()->get($sb, $case->id)->headSeq);
        self::assertNull($b->cases()->get($sb, $case->id)->frozen);
        self::assertCount(2, $b->discovery()->known($dc->id)->keys->entries);
    }

    public function testEvidenceBindsEverySignatureToItsRole(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        [$case, , $milan, $amt] = $this->visa($a, $na, $b, $sb);
        $b->cases()->act($sb, $case->id, Actor::figure($milan), $amt->id, 'refuse', ['reason' => 'Kein Platz']);
        $w->run();
        $file = $a->cases()->evidence($na, $case->id);
        $good = $c->evidence()->verify($file);
        self::assertSame([], $good['problems']);
        self::assertTrue($good['valid']);
        self::assertSame('refused', $good['status']);
        self::assertSame(1, $good['receipts']);

        // Delmara fälscht eine Quittung im Namen von Sorben.
        $forged = $file;
        $forged['keyLogs'][$dc->id] = $c->discovery()->get($dc->id)->keys->entries;
        $forged['receipts'][0]['receipt'] = $c->states()->sign($dc, Jws::RECEIPT, Jws::parse($file['receipts'][0]['receipt'], Jws::RECEIPT)->payload);
        self::assertFalse($c->evidence()->verify($forged)['valid']);

        // Der protokollführende Staat behauptet einen Zustand, den die Schritte nicht hergeben.
        $lie = $file;
        $lie['entries'][1] = $b->states()->sign($sb, Jws::ENTRY, ['status' => 'granted'] + Jws::parse($file['entries'][1], Jws::ENTRY)->payload);
        $result = $c->evidence()->verify($lie);
        self::assertFalse($result['valid']);
        self::assertSame('submitted', $result['status']);

        // Ein fremder Staat unterschreibt Einträge.
        $other = $file;
        $other['keyLogs'][$dc->id] = $forged['keyLogs'][$dc->id];
        $other['entries'][1] = $c->states()->sign($dc, Jws::ENTRY, ['host' => $dc->id] + Jws::parse($file['entries'][1], Jws::ENTRY)->payload);
        self::assertFalse($c->evidence()->verify($other)['valid']);

        // Der Eintrag nennt eine andere Vorgangsart als der Schritt.
        $mixed = $file;
        $mixed['entries'][1] = $b->states()->sign($sb, Jws::ENTRY, ['type' => 'licence.application'] + Jws::parse($file['entries'][1], Jws::ENTRY)->payload);
        self::assertFalse($c->evidence()->verify($mixed)['valid']);

        $changed = $file;
        $changed['entries'][1] = self::tamper($file['entries'][1], static fn (array $p): array => ['time' => '2020-01-01T00:00:00Z'] + $p);
        self::assertFalse($c->evidence()->verify($changed)['valid']);
    }

    public function testBackdatedRevocationDoesNotDestroyEvidence(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $w->clock->advance(86400);
        [$case] = $this->visa($a, $na, $b, $sb);
        $w->clock->advance(86400);
        // Sorben erklärt seinen Schlüssel rückwirkend für ungültig, um den Eintrag loszuwerden.
        $row = $b->db->one('SELECT * FROM {state} WHERE id = ?', [$sb->id]);
        $log = Codec::stored($row['key_log']);
        $first = Jws::parse($log[0], Jws::KEYS)->payload;
        $key = \sodium_crypto_sign_seed_keypair(\str_repeat("\7", 32));
        $log[] = KeyLog::entry($sb->id, 1, $w->clock->iso(), $log[0], Codec::unb64($row['root_public']), [
            ['status' => 'revoked', 'until' => $first['keys'][0]['since']] + $first['keys'][0],
            ['kid' => 'k2', 'public' => Codec::b64(\sodium_crypto_sign_publickey($key)), 'status' => 'active', 'since' => $w->clock->iso()],
        ], $b->vault->open($row['root_secret']));
        $profile = ['revision' => 99, 'time' => $w->clock->iso(), 'keyLog' => $log] + Jws::parse($b->states()->profileJws($sb), Jws::PROFILE)->payload;
        $a->discovery()->remember(\MuLink\Federation\Profile::verify(Jws::sign(Jws::PROFILE, $sb->id . '#k2', $profile, \sodium_crypto_sign_secretkey($key))));
        self::assertTrue($a->discovery()->known($sb->id)->keys->isRevoked('k1'));

        $file = $a->cases()->evidence($na, $case->id);
        self::assertCount(1, $file['keyLogs'][$sb->id]);
        $check = $a->evidence()->verify($file);
        self::assertTrue($check['valid']);
        self::assertStringContainsString('später widerrufen', $check['notes'][0]);
    }

    public function testEventsBelongToTheirPublisherAndMayArriveInAnyOrder(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $b->events()->subscribe($sb, $na->id, 'news.*');
        $source = $a->entities()->local($na->entityId())->reference();
        $event = static fn (array $more): string => $a->states()->sign($na, Jws::EVENT, $more + [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'topic' => 'news.article', 'origin' => $na->id, 'source' => $source, 'time' => $a->clock->iso(), 'title' => 'Titel', 'visibility' => 'public', 'data' => new \stdClass(),
        ]);
        $deliver = static function (string $jws) use ($a, $na, $b, $sb): array {
            $message = $a->states()->sign($na, Jws::MESSAGE, [
                'mulink' => '1.0', 'id' => Codec::uuid(), 'type' => 'event.publish', 'from' => $na->id, 'to' => $sb->id, 'time' => $a->clock->iso(), 'expires' => $a->clock->iso($a->clock->now() + 600), 'body' => ['event' => $jws],
            ]);

            return Jws::parse($b->messenger()->accept($sb, $message)->decode()['receipt'], Jws::RECEIPT)->payload;
        };
        $fremd = $deliver($event(['source' => ['id' => $sb->entityId(), 'name' => 'Sorben']]));
        self::assertSame('invalid_data', $fremd['error']['code']);

        $id = Codec::uuid();
        self::assertSame('accepted', $deliver($event(['title' => 'Zurückgezogen', 'replaces' => $id]))['status']);
        self::assertSame('accepted', $deliver($event(['id' => $id]))['status']);
        self::assertSame([], $b->events()->list($sb, ['id' => $id]));
        self::assertSame('conflict', $deliver($event(['id' => $id, 'title' => 'Andere Fassung']))['error']['code']);
        self::assertSame([], $w->errors);
    }

    public function testMailOfAnotherStateCannotBePushedAside(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $spion = World::figure($c, $dc, 'Spion');
        $id = Codec::uuid();
        $c->mailbox()->send($dc, Actor::figure($spion), $spion, [$c->entities()->resolve('milan@sorben.example')], 'Falsch', 'Falsch', [], null, $id);
        $a->mailbox()->send($na, Actor::figure($clara), $clara, [$a->entities()->resolve('milan@sorben.example')], 'Echt', 'Echt', [], null, $id);
        $w->run();
        // Kennungen vergibt jeder Staat selbst. Zweimal dieselbe aus zwei Staaten sind zwei Briefe.
        self::assertEqualsCanonicalizing(['Falsch', 'Echt'], \array_column($b->mailbox()->list([$milan->id], 'inbox'), 'subject'));
        self::assertSame('delivered', $a->mailbox()->list([$clara->id], 'sent')[0]['delivery'][$sb->id]);

        $b->events()->subscribe($sb, $na->id, 'news.*');
        $b->events()->subscribe($sb, $dc->id, 'news.*');
        $w->run();
        $event = static fn (Node $node, State $state, string $title): string => $node->states()->sign($state, Jws::EVENT, [
            'mulink' => '1.0', 'id' => $id, 'topic' => 'news.article', 'origin' => $state->id, 'source' => ['id' => $state->entityId(), 'name' => $state->name], 'time' => $node->clock->iso(), 'title' => $title,
            'visibility' => 'public', 'data' => new \stdClass(),
        ]);
        $c->messenger()->send($dc, $sb->id, 'event.publish', ['event' => $event($c, $dc, 'Falsch')]);
        $a->messenger()->send($na, $sb->id, 'event.publish', ['event' => $event($a, $na, 'Echt')]);
        $w->run();
        self::assertEqualsCanonicalizing(['Falsch', 'Echt'], \array_column($b->events()->list($sb, ['id' => $id]), 'title'));
        self::assertSame([], $w->errors);
    }

    public function testCredentialsNameTheirTrueIssuer(): void
    {
        [, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $clara = World::figure($a, $na, 'Clara');
        $payload = static fn (string $issuerState, Entity $issuer): array => [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'kind' => 'passport', 'title' => 'Reisepass', 'issuer' => ['state' => $issuerState, 'id' => $issuer->id, 'name' => 'Sorben'],
            'subject' => ['id' => $clara->id, 'name' => 'Clara'], 'claims' => new \stdClass(), 'validFrom' => '2026-01-01', 'issuedAt' => $c->clock->iso(), 'statusUrl' => 'https://delmara.example/',
        ];
        $forged = $c->states()->sign($dc, Jws::CREDENTIAL, $payload($sb->id, $b->entities()->local($sb->entityId())));
        self::assertFalse($a->credentials()->verify($na, $forged)['authentic']);
        self::assertSame('invalid_request', self::code(fn () => $b->credentials()->statusJws($sb, 'beliebiger Text')));
    }

    public function testLoginRejectsForeignAnswersAndUnclearServices(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara');
        $start = $b->login()->begin($sb, 'navaria.example', '/');
        \parse_str((string)\parse_url($start['url'], \PHP_URL_QUERY), $query);
        $request = $a->login()->request($query);
        $back = $a->login()->approve($na, $clara, $request, ['profile']);
        \parse_str((string)\parse_url($back, \PHP_URL_QUERY), $answer);
        foreach ([\array_diff_key($answer, ['iss' => 1]), ['iss' => 'https://falsch.example'] + $answer] as $wrong) {
            try {
                $b->login()->finish($sb, $wrong, $start['session']);
                self::fail('Eine Antwort ohne passenden Aussteller darf nicht gelten.');
            } catch (UserError $e) {
                self::assertStringContainsString('Heimatstaat', $e->getMessage());
            }
        }
        self::assertSame($clara->id, $b->login()->finish($sb, $answer, $start['session'])['id']);

        $client = ['client_id' => 'https://dienst.example/app', 'client_name' => 'Dienst', 'redirect_uris' => ['https://dienst.example/zurueck']];
        $ask = static fn (string $id): array => ['client_id' => $id, 'redirect_uri' => 'https://dienst.example/zurueck'] + $query;
        $w->network->static['https://dienst.example/app'] = Response::json($client);
        self::assertSame('Dienst', $a->login()->request($ask('https://dienst.example/app'))['name']);
        $w->network->static['https://dienst.example/app'] = new Response(200, Codec::json($client), [], true);
        $w->network->static['https://dienst.example/'] = Response::json(['client_id' => 'https://dienst.example/'] + $client);
        $w->network->static['https://dienst.example/geheim'] = Response::json(['client_id' => 'https://dienst.example/geheim', 'token_endpoint_auth_method' => 'private_key_jwt'] + $client);
        foreach (['https://dienst.example/app', 'https://dienst.example/', 'https://dienst.example/geheim', 'https://dienst.example/a/../app', 'https://dienst.example/app#x'] as $id) {
            try {
                $a->login()->request($ask($id));
                self::fail("{$id} darf nicht als Dienst gelten.");
            } catch (UserError) {
                self::addToAssertionCount(1);
            }
        }
        self::assertTrue(Url::isWeb('https://dienst.example/app'));
    }

    public function testForeignCaseTypesTravelWithTheirDescription(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $data = Codec::object((string)\file_get_contents(__DIR__ . '/../../spec/types/information.request.json'));
        $data['type'] = 'fischerei.example:quota.request';
        $definition = Definition::from($data);
        $a->definitions()->store($definition, $na->id);
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $amt = World::office($b, $sb, 'Fischereiamt', 'Leitung', $milan, ['*']);
        $parties = [];
        foreach ($definition->roles() as $role => $_) {
            $parties[$role] = [['state' => $role === $definition->opener() ? $na->id : $sb->id] + ($role === $definition->opener() ? $clara : $amt)->reference()];
        }
        $fields = [];
        foreach ($definition->action('open')['fields'] as $field) {
            if ($field['required'] ?? false) {
                $fields[$field['name']] = 'Fangmenge';
            }
        }
        $open = static function (array $description) use ($a, $na, $sb, $definition, $clara, $fields, $parties): array {
            $step = $a->states()->sign($na, Jws::STEP, [
                'mulink' => '1.0', 'case' => Codec::uuid(), 'step' => Codec::uuid(), 'type' => $definition->type(), 'version' => $description['version'], 'action' => 'open', 'author' => $na->id, 'role' => $definition->opener(),
                'party' => $clara->id, 'actor' => ['name' => 'Clara'], 'time' => $a->clock->iso(), 'base' => null, 'data' => $fields, 'title' => 'Fangmenge', 'parties' => $parties, 'definition' => $description,
            ]);
            $id = $a->messenger()->send($na, $sb->id, 'case.step', ['step' => $step]);
            $a->flush();

            return Jws::parse($a->db->value('SELECT receipt FROM {message} WHERE message_id = ?', [$id]), Jws::RECEIPT)->payload;
        };
        $receipt = $open($definition->data);
        self::assertSame('accepted', $receipt['status'], Codec::json($receipt['error'] ?? []));
        $case = $b->cases()->list($sb, [], 10)[0];
        self::assertSame($definition->type(), $case->type());

        // Im Beleg zählt die unterschriebene Beschreibung, auch wenn der Prüfer unter dem Namen etwas anderes führt.
        $file = $b->cases()->evidence($sb, $case->id);
        $other = $definition->data;
        $other['actions']['open']['fields'][] = ['name' => 'boat', 'type' => 'text', 'title' => 'Boot', 'required' => true];
        $b->definitions()->register($other, 'core');
        $result = $b->evidence()->verify($file);
        self::assertSame([], $result['problems']);
        self::assertSame($definition->digest, $result['definition']->digest);

        // Wer die Vorgangsart selbst anbietet, lässt sich keine abweichende Fassung unterschieben.
        self::assertSame('conflict', $open($definition->data)['error']['code']);
        self::assertSame('unsupported', $open(['version' => 7] + $definition->data)['error']['code']);
        $b->definitions()->register(\array_reverse($definition->data, true), 'core');
        self::assertSame('accepted', $open($definition->data)['status']);
        self::assertSame([], $w->errors);
    }

    public function testAForeignHostCannotImposeCases(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $deliver = static function (string $to) use ($a, $na, $clara, $sb): array {
            $member = $a->entities()->find($to)?->reference() ?? ['id' => $to, 'name' => 'Niemand', 'address' => 'niemand@sorben.example', 'kind' => 'person'];
            $case = $a->cases()->open($na, Actor::figure($clara), 'document.delivery', $clara->id, ['recipient' => [$member['id']]], ['kind' => 'decision', 'name' => 'Bescheid', 'text' => 'Text']);
            $receipt = $a->db->value("SELECT receipt FROM {message} WHERE type = 'case.entry' AND ref = ?", ['case:' . $case->id]);

            return [$case, Jws::parse($receipt, Jws::RECEIPT)->payload];
        };
        $a->entities()->resolve($milan->address);

        $b->peers()->setPolicy($sb, $na->id, ['blockedTypes' => ['document.*']]);
        [$blocked, $receipt] = $deliver($milan->id);
        self::assertSame('rejected_by_policy', $receipt['error']['code'] ?? $receipt['status']);
        self::assertNull($b->cases()->find($sb, $blocked->id));
        self::assertNull($a->cases()->get($na, $blocked->id)->frozen);

        // Auch der Umweg über fehlende Einträge führt nicht in die Akten.
        $a->cases()->act($na, $blocked->id, Actor::figure($clara), $clara->id, 'reply', ['reply' => 'Nachtrag']);
        $w->run();
        self::assertNull($b->cases()->find($sb, $blocked->id));

        $b->peers()->setPolicy($sb, $na->id, ['blockedTypes' => []]);
        [$open, $receipt] = $deliver($milan->id);
        self::assertSame('accepted', $receipt['status']);

        // Laufende Vorgänge gehen trotz der Sperre weiter.
        $b->peers()->setPolicy($sb, $na->id, ['blockedTypes' => ['document.*']]);
        $a->cases()->act($na, $open->id, Actor::figure($clara), $clara->id, 'reply', ['reply' => 'Nachtrag']);
        $w->run();
        self::assertSame(2, $b->cases()->get($sb, $open->id)->headSeq);

        $b->peers()->setPolicy($sb, $na->id, ['blockedTypes' => []]);
        $b->db->update('entity', ['status' => 'retired'], ['id' => $milan->id]);
        [$gone, $receipt] = $deliver($milan->id);
        self::assertSame('unknown_recipient', $receipt['error']['code'] ?? $receipt['status']);
        self::assertNull($b->cases()->find($sb, $gone->id));
    }

    public function testAnAbandonedServerStopsActing(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $a->entities()->resolve($milan->address);
        $case = $b->cases()->open($sb, Actor::figure($milan), 'document.delivery', $milan->id, ['recipient' => [$b->entities()->resolve($clara->address)->id]], [
            'kind' => 'note', 'name' => 'Note', 'text' => 'Text', 'replyUntil' => \substr($w->clock->iso(), 0, 10),
        ]);
        $b->states()->setStatus($sb, 'moved', 'neu.example');
        $w->run();
        // Der neue Server hat dieselben Schlüssel. Handelte der alte weiter, spaltete sich das Protokoll.
        $w->clock->advance(3 * 86400);
        $w->run();
        self::assertSame('served', $b->cases()->get($b->states()->get($sb->id), $case->id)->status);
        $a->cases()->act($na, $case->id, Actor::figure($clara), $clara->id, 'reply', ['reply' => 'Danke']);
        $w->run();
        self::assertSame(1, $b->cases()->get($b->states()->get($sb->id), $case->id)->headSeq);
        self::assertNotNull($a->cases()->get($na, $case->id)->pending);
        self::assertSame('moved', $a->discovery()->known($sb->id)?->status);
        $old = $b->states()->get($sb->id);
        foreach ([
            fn () => $b->events()->publish($old, Actor::figure($milan), $milan, 'news.article', 'Nachruf'),
            fn () => $b->mailbox()->send($old, Actor::figure($milan), $milan, [$b->entities()->resolve($clara->address)], 'Nachzügler', 'Text'),
        ] as $act) {
            try {
                $act();
                self::fail('Ein umgezogener Staat schreibt nichts Neues mehr.');
            } catch (UserError $e) {
                self::assertStringContainsString('ist umgezogen', $e->getMessage());
            }
        }
        self::assertSame('unavailable', Codec::stored($a->db->value("SELECT error FROM {message} WHERE type = 'case.step' AND status = 'queued'"))['code'] ?? null);
        $this->expectException(UserError::class);
        $b->cases()->act($b->states()->get($sb->id), $case->id, Actor::figure($milan), $milan->id, 'revoke', ['reason' => 'Irrtum']);
    }

    public function testDescriptionsMustBeUnambiguous(): void
    {
        $data = Codec::object((string)\file_get_contents(__DIR__ . '/../../spec/types/treaty.json'));
        self::assertSame('treaty', Definition::from($data)->type());
        $wrong = $data;
        $wrong['actions']['sign']['pins'] = ['annexes'];
        self::assertSame('invalid_data', self::code(fn () => Definition::from($wrong)));
        $wrong = $data;
        $wrong['actions']['revise']['fields'][1]['type'] = 'files';
        self::assertSame('invalid_data', self::code(fn () => Definition::from($wrong)));
        self::assertSame('invalid_data', self::code(fn () => Definition::from(['type' => "treaty\n"] + $data)));

        $data = Codec::object((string)\file_get_contents(__DIR__ . '/../../spec/types/visa.application.json'));
        $broken = [
            static function (array &$d): void { $d['actions']['grant']['issues']['subject'] = 'niemand'; },
            static function (array &$d): void { $d['actions']['grant']['issues']['validUntil'] = 'purpose'; },
            static function (array &$d): void { $d['actions']['grant']['issues']['claims'] = ['niemand']; },
            static function (array &$d): void { $d['actions']['grant']['when'] = 'most'; },
            static function (array &$d): void { $d['actions']['grant']['by'] = 'authority'; },
            static function (array &$d): void { $d['actions']['revoke']['credentialStatus'] = 'gone'; },
            static function (array &$d): void { $d['roles']['applicant']['kinds'] = 'person'; },
            static function (array &$d): void { $d['actions']['open']['fields'][] = ['name' => 'share', 'type' => 'decimal', 'title' => 'Anteil', 'min' => 'viel']; },
            static function (array &$d): void { $d['actions']['open']['fields'][] = ['name' => 'colour', 'type' => 'choice', 'title' => 'Farbe', 'options' => ['rot']]; },
            static function (array &$d): void { $d['actions']['open']['fields'][] = ['name' => 'items', 'type' => 'list', 'title' => 'Posten']; },
        ];
        self::assertSame('visa.application', Definition::from($data)->type());
        foreach ($broken as $i => $change) {
            $wrong = $data;
            $change($wrong);
            self::assertSame('invalid_data', self::code(fn () => Definition::from($wrong)), "Fall {$i}");
        }
    }

    public function testUnknownErrorCodesFollowTheirOwnHint(): void
    {
        [$w, $a, $na, , $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara');
        $inbox = $a->discovery()->get($sb->id)->endpoint('inbox');
        foreach ([[true, 'queued'], [false, 'failed']] as [$temporary, $status]) {
            $w->network->static[$inbox] = new Response(422, Codec::json(['error' => ['code' => 'quota_reached', 'message' => 'Heute nicht', 'temporary' => $temporary]]), ['Content-Type' => 'application/json']);
            $id = $a->messenger()->send($na, $sb->id, 'mail.send', ['mail' => ['id' => Codec::uuid()]]);
            $a->flush();
            self::assertSame($status, $a->db->value('SELECT status FROM {message} WHERE message_id = ?', [$id]));
        }
    }

    public function testRevocationIsFinal(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $amt = World::office($b, $sb, 'Amt', 'Beamter', $milan, ['*']);
        $id = $b->credentials()->issue($sb, Actor::figure($milan), $amt, $clara, 'certificate', 'Urkunde', []);
        $w->run();
        $b->credentials()->revoke($sb, Actor::figure($milan), $id, 'Irrtum');
        $w->run();
        self::assertSame('revoked', $a->credentials()->get($na, $id)['status']);
        $w->clock->advance(60);
        $b->messenger()->send($sb, $na->id, 'credential.status', ['status' => $b->states()->sign($sb, Jws::STATUS, ['mulink' => '1.0', 'credential' => $id, 'issuer' => $sb->id, 'status' => 'valid', 'checkedAt' => $b->clock->iso()])]);
        $w->run();
        self::assertSame('revoked', $a->credentials()->get($na, $id)['status']);
    }

    public function testOlderRecognitionDoesNotOverrideNewerOne(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $say = static fn (string $status, string $time): string => $b->states()->sign($sb, Jws::EVENT, [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'topic' => 'diplomacy.recognition', 'origin' => $sb->id, 'source' => ['id' => $sb->id . '.state', 'name' => 'Sorben'], 'time' => $time, 'title' => 'Erklärung',
            'visibility' => 'public', 'data' => ['state' => $na->id, 'status' => $status],
        ]);
        foreach ([$say('suspended', $b->clock->iso()), $say('recognized', $b->clock->iso($b->clock->now() - 300))] as $event) {
            $b->messenger()->send($sb, $na->id, 'event.publish', ['event' => $event]);
            $w->run();
        }
        self::assertSame('suspended', $a->peers()->find($na, $sb->id)['their_recognition']);
    }

    /** Ohne Abo kommt eine Anerkennung nur an, wenn der Staat selbst spricht. */
    public function testOnlyTheStateRecognizesWithoutASubscription(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $milan = World::figure($b, $sb, 'Milan');
        $say = static fn (string $source): string => $b->states()->sign($sb, Jws::EVENT, [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'topic' => 'diplomacy.recognition', 'origin' => $sb->id, 'source' => ['id' => $source, 'name' => 'Sorben'], 'time' => $b->clock->iso(), 'title' => 'Erklärung',
            'visibility' => 'public', 'data' => ['state' => $na->id, 'status' => 'recognized'],
        ]);
        $a->db->run("DELETE FROM {subscription} WHERE state_id = ? AND direction = 'out'", [$na->id]);
        $status = [];
        foreach ([$milan->id, $sb->id . '.state'] as $source) {
            $id = $b->messenger()->send($sb, $na->id, 'event.publish', ['event' => $say($source)]);
            $w->run();
            $row = $b->db->one('SELECT status, error FROM {message} WHERE message_id = ?', [$id]);
            $status[] = [$row['status'], \json_decode((string)$row['error'], true)['code'] ?? null, $a->peers()->find($na, $sb->id)['their_recognition']];
        }
        self::assertSame('rejected_by_policy', $status[0][1], \json_encode($status));
        self::assertNotSame('recognized', $status[0][2]);
        self::assertSame(['delivered', null, 'recognized'], $status[1]);
    }

    public function testExactValues(): void
    {
        $field = [['name' => 'at', 'type' => 'datetime', 'title' => 'Zeitpunkt']];
        self::assertSame('invalid_data', self::code(fn () => Fields::check($field, ['at' => 'morgen'])));
        foreach (['2027-02-30T00:00:00Z', '2027-01-01T24:00:00Z', '2027-01-01T00:00:60Z', '2027-01-01t00:00:00z', "2027-01-01T00:00:00Z\n", '2027-01-01'] as $time) {
            self::assertSame('invalid_request', self::code(fn () => Clock::parse($time)), $time);
        }
        self::assertSame(1798761600, Clock::parse('2027-01-01T02:00:00.5+02:00'));
        $field = ['name' => 'n', 'type' => 'decimal', 'title' => 'Zahl', 'max' => '999999999999999.99999998'];
        self::assertSame(['n' => '999999999999999.99999998'], Fields::check([$field], ['n' => '999999999999999.99999998']));
        self::assertSame('invalid_data', self::code(fn () => Fields::check([$field], ['n' => '999999999999999.99999999'])));
        self::assertSame('invalid_data', self::code(fn () => Fields::check([['type' => 'integer'] + $field], ['n' => 9007199254740992])));
    }

    public function testRequestsStayBoundToTheCheckedAddress(): void
    {
        $client = new \MuLink\Http\SafeClient();
        $invalid = ['https://example.org./x', 'http://93.184.215.14/', 'https://127.1/', 'https://2130706433/', 'https://0x7f000001/', 'https://a.0x7f/', 'https://%6cocalhost/', 'https://l\u{00f6}cal.example/', 'https://localhost\\@example.org/', 'https://nutzer@example.org/'];
        $internal = ['https://127.0.0.1/', 'https://[2001:0:4136:e378:8000:63bf:3fff:fdd2]/', 'https://[2002:7f00:1::]/', 'https://[::ffff:10.0.0.1]/', 'https://[64:ff9b::a00:1]/', 'https://100.64.0.1/'];
        foreach (\array_fill_keys($invalid, 'invalid_request') + \array_fill_keys($internal, 'unavailable') as $url => $code) {
            try {
                $client->send('GET', $url);
                self::fail($url);
            } catch (ProtocolError $e) {
                self::assertSame($code, $e->errorCode, $url);
            }
        }
    }

    /** Zehn Taler und zehn Goldmünzen sind nicht dasselbe. */
    public function testLimitsOfRulesNameACurrency(): void
    {
        $w = new World();
        [$a, $b] = [$w->node('navaria.example'), $w->node('sorben.example')];
        [$na, $sb] = [$w->state('', 'Navaria', $a), $w->state('', 'Sorben', $b)];
        $w->connect($a, $na, $b, $sb);
        $type = [
            'type' => 'muster.example:kauf', 'version' => 1, 'title' => 'Kauf', 'roles' => ['buyer' => ['title' => 'Käufer'], 'seller' => ['title' => 'Verkäufer']], 'opener' => 'buyer', 'host' => 'seller',
            'states' => ['offen' => ['title' => 'Offen'], 'ja' => ['title' => 'Angenommen', 'final' => true]],
            'actions' => ['open' => ['title' => 'Bestellen', 'to' => 'offen', 'fields' => [['name' => 'price', 'type' => 'money', 'title' => 'Preis', 'required' => true]]], 'accept' => ['title' => 'Annehmen', 'by' => ['seller'], 'from' => ['offen'], 'to' => 'ja']],
        ];
        $a->definitions()->register($type, 'core');
        $b->definitions()->register($type, 'core');
        $buyer = World::figure($a, $na, 'Clara');
        $seller = World::figure($b, $sb, 'Milan');
        $target = $a->entities()->resolve($seller->address)->id;
        $order = static function (string $amount, string $currency, string $issuer) use ($w, $a, $na, $b, $sb, $buyer, $target): string {
            $case = $a->cases()->open($na, Actor::figure($buyer), 'muster.example:kauf', $buyer->id, ['seller' => [$target]], ['price' => ['amount' => $amount, 'currency' => $currency, 'issuer' => $issuer]]);
            $w->run(2, 60);

            return $b->cases()->get($sb, $case->id)->status;
        };
        $rule = $b->automations()->save($sb, null, 'Klein', 'muster.example:kauf', 'offen', $seller->id, 'accept', [], ['maxField' => 'price', 'maxValue' => '10']);
        self::assertSame('ja', $order('10', 'TAL', $sb->id));
        self::assertSame('offen', $order('11', 'TAL', $sb->id));
        self::assertSame('offen', $order('10', 'GOLD', $na->id), 'Ohne Angabe zählt nur eigenes Geld.');
        $b->automations()->save($sb, $rule, 'Klein', 'muster.example:kauf', 'offen', $seller->id, 'accept', [], ['maxField' => 'price', 'maxValue' => '10', 'maxUnit' => "GOLD@{$na->id}"]);
        self::assertSame('ja', $order('10', 'GOLD', $na->id));
        self::assertSame('offen', $order('10', 'TAL', $sb->id));
    }
}
