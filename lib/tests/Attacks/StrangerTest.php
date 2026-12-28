<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;
use MuLink\Tests\Support\World;

/** Was Staaten ohne Verbindung hinterlassen, auslösen und erfahren. */
final class StrangerTest extends AttackCase
{
    private static function ask(Node $node, State $to, Node $from, State $state, ?string $address = null, string $ip = '', ?string $profile = null): Response
    {
        return $node->messenger()->accept($to, self::message($from, $state, $to->id, 'link.request', ['address' => $address ?? $state->address, 'profile' => $profile ?? $from->states()->profileJws($state)]), $ip);
    }

    /** Ein Profil mit zusätzlichen Angaben, richtig unterschrieben und unter der Adresse auch abrufbar. */
    private static function padded(World $w, Node $node, State $state, array $more): string
    {
        $payload = Jws::parse($node->states()->profileJws($state), Jws::PROFILE)->payload;
        $profile = $node->states()->sign($state, Jws::PROFILE, ['revision' => $payload['revision'] + 1, 'time' => $node->clock->iso()] + $more + $payload);
        $w->network->static["https://{$state->address}/.well-known/mulink.json"] = Response::json(['mulink' => '1.0', 'states' => [['address' => $state->address, 'default' => true, 'profile' => $profile]]]);

        return $profile;
    }

    /** N13: Ein Profil hat eine Größe, und wer nie verbunden war, verschwindet wieder. */
    public function testStrangersLeaveNothingBehind(): void
    {
        [$w, $a, $na, , $sb] = $this->two();
        $x = $w->node('fremd.example');
        $sx = $w->state('', 'Fremd', $x);
        $large = self::padded($w, $x, $sx, ['ballast' => \str_repeat('x', 100000)]);
        self::assertGreaterThan(131072, \strlen($large));
        self::assertSame('too_large', self::receipt(self::ask($a, $na, $x, $sx, null, '', $large))['error']['code']);
        self::assertSame([$sb->id], \array_column($a->db->all('SELECT id FROM {known_state}'), 'id'), 'Vom Abgelehnten bleibt nichts.');

        self::padded($w, $x, $sx, ['unbekannt' => 'x']);
        self::assertSame(['link' => 'pending'], self::receipt(self::ask($a, $na, $x, $sx))['result'], 'Unbekannte Angaben stören nicht.');
        $a->discovery()->find($w->state('', 'Besucht', $w->node('besucht.example'))->address);
        self::assertSame(3, (int)$a->db->value('SELECT COUNT(*) FROM {known_state}'));
        $w->clock->advance(4 * 86400);
        $a->run();
        self::assertSame(2, (int)$a->db->value('SELECT COUNT(*) FROM {known_state}'), 'Ein Profil ohne jeden Bezug bleibt nur wenige Tage.');
        $w->clock->advance(30 * 86400);
        $a->run();
        self::assertSame([$sb->id], \array_column($a->db->all('SELECT id FROM {known_state}'), 'id'), 'Eine Anfrage ohne Antwort verfällt.');
        self::assertSame([$sb->id], \array_column($a->db->all('SELECT peer_id FROM {peer}'), 'peer_id'));
    }

    /** N13: Es warten höchstens 300 Anfragen. Wer schon wartet oder verbunden ist, merkt davon nichts. */
    public function testOnlySoManyRequestsWait(): void
    {
        [$w, $a, $na] = $this->two();
        $x = $w->node('fremd.example');
        $sx = $w->state('', 'Fremd', $x);
        self::ask($a, $na, $x, $sx);
        for ($i = 1; $i < 300; $i++) {
            $a->db->insert('peer', ['state_id' => $na->id, 'peer_id' => "mn_{$i}", 'status' => 'invited', 'failures' => 0, 'updated_at' => $w->clock->now(), 'recognition' => 'none', 'their_recognition' => 'none']);
        }
        $y = $w->node('spaet.example');
        $sy = $w->state('', 'Spaet', $y);
        self::assertSame('rate_limited', self::receipt(self::ask($a, $na, $y, $sy))['error']['code']);
        self::assertNull($a->discovery()->known($sy->id));
        self::assertSame(['link' => 'pending'], self::receipt(self::ask($a, $na, $x, $sx))['result']);
    }

    /** Nimmt ein Staat alle Anfragen an, bestimmen Fremde, wie viele Flaggen in seiner Partnerliste stehen. */
    public function testManyFlagsDoNotFillThePage(): void
    {
        [$w, $a, $na, , $sb] = $this->two();
        $x = $w->node('fremd.example');
        $sx = $w->state('', 'Fremd', $x);
        $a->settings->set($na->id, 'auto_accept', true);
        $flag = 'data:image/png;base64,' . \str_repeat('A', 60000);
        self::padded($w, $x, $sx, ['flag' => $flag]);
        self::ask($a, $na, $x, $sx);
        $a->discovery()->refresh($sx->id);
        $page = self::visitor($a, $na, 'admin', true)->get('diplomatie');
        self::assertStringContainsString($flag, $page, 'Ein Partner mit Flagge zeigt sie.');
        $known = $a->db->one('SELECT * FROM {known_state} WHERE id = ?', [$sx->id]);
        $peer = $a->db->one('SELECT * FROM {peer} WHERE peer_id = ?', [$sx->id]);
        for ($i = 1; $i < 200; $i++) {
            $a->db->insert('known_state', ['id' => "mn_{$i}", 'address' => "fremd{$i}.example"] + $known);
            $a->db->insert('peer', ['peer_id' => "mn_{$i}"] + $peer);
        }
        $page = self::visitor($a, $na, 'admin', true)->get('diplomatie');
        self::assertStringContainsString('fremd199.example', $page);
        self::assertLessThan(3000000, \strlen($page), '200 Flaggen wären 12 MB.');
        self::assertStringContainsString($sb->address, $page);
    }

    /** N15: Ein Fremder mit vielen Anfragen sperrt weder andere Fremde noch einen Partner aus. */
    public function testEachOriginHasItsOwnLimit(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $x = $w->node('fremd.example');
        $codes = [];
        for ($i = 0; $i < 15; $i++) {
            $sx = $w->state('', "Fremd{$i}", $x);
            $codes[] = self::receipt(self::ask($a, $na, $x, $sx, 'gibt-es-nicht.example', '2001:db8:1:1::' . $i))['error']['code'] ?? 'angenommen';
        }
        self::assertSame(5, \array_count_values($codes)['rate_limited'] ?? 0, 'Ein ganzes Netz mit IPv6 zählt als ein Absender. ' . \implode(' ', $codes));
        $c = $w->node('ehrlich.example');
        $dc = $w->state('', 'Ehrlich', $c);
        self::assertSame(['link' => 'pending'], self::receipt(self::ask($a, $na, $c, $dc, null, '192.0.2.77'))['result']);
        self::assertSame('accepted', self::receipt($a->messenger()->accept($na, self::message($b, $sb, $na->id, 'state.updated', ['profile' => $b->states()->profileJws($sb)]), '2001:db8:1:1::1'))['status']);

        self::assertSame(Limiter::origin('192.0.2.1'), Limiter::origin('::ffff:192.0.2.1'));
        self::assertNotSame(Limiter::origin('192.0.2.1'), Limiter::origin('::ffff:192.0.2.2'));
        self::assertNotSame(Limiter::origin('2001:db8:1:1::1'), Limiter::origin('2001:db8:1:2::1'));
    }

    /** N12 und N23: Fremde erfahren nicht, was unter einer Adresse zu finden ist. Betreiber sehen den Grund. */
    public function testAnswersToStrangersAreAllTheSame(): void
    {
        [$w, $a, $na] = $this->two();
        $a->settings->set('', 'directory_enabled', true);
        $reasons = [
            'aus.example' => static fn (): Response => throw new ProtocolError('unavailable', 'aus.example ist nicht erreichbar.', [], new \RuntimeException('Connection refused')),
            'intern.example' => static fn (): Response => throw new ProtocolError('unavailable', 'intern.example ist nicht erreichbar.', [], new \RuntimeException('Die Adresse liegt in einem internen Netz und ist nicht erlaubt.')),
            'gross.example' => static fn (): Response => throw new ProtocolError('too_large', 'Die Antwort von gross.example ist zu groß.'),
            'seite.example' => static fn (): Response => new Response(200, '<h1>Router</h1>'),
            'leer.example' => static fn (): Response => new Response(404, ''),
            'liste.example' => static fn (): Response => Response::json(['states' => []]),
        ];
        $answers = [];
        $x = $w->node('fremd.example');
        $payload = Jws::parse($x->states()->profileJws($sx = $w->state('', 'Fremd', $x)), Jws::PROFILE)->payload;
        foreach ($reasons as $host => $service) {
            $w->network->services["https://{$host}/.well-known/mulink.json"] = $service;
            $claimed = $x->states()->sign($sx, Jws::PROFILE, ['address' => $host, 'endpoints' => \str_replace('fremd.example', $host, $payload['endpoints'])] + $payload);
            $error = self::receipt(self::ask($a, $na, $x, $sx, $host, '', $claimed))['error'];
            $answers['Anfrage'][] = $error['code'] . $error['message'];
            $r = $a->endpoint()->handle($na, 'directory', new Request('POST', '/', [], [], \json_encode(['address' => $host]), [], '192.0.2.9'));
            $answers['Verzeichnis'][] = $r->status . $r->body;
            $guest = self::visitor($a, $na, null);
            $guest->get('gast');
            $guest->submit('Weiter zum Heimatstaat', ['address' => $host]);
            $answers['Gast'][] = \preg_match('#class="flash">([^<]+)<#', $guest->html, $m) === 1 ? $m[1] : $guest->html;
        }
        self::assertSame([1, 1, 1], \array_values(\array_map(static fn (array $list): int => \count(\array_unique($list)), $answers)), \json_encode($answers, \JSON_UNESCAPED_UNICODE));
        self::assertStringStartsWith('unavailable', $answers['Anfrage'][0]);

        $operator = self::visitor($a, $na, 'betreiber', true);
        $operator->get('verwaltung/partner');
        $operator->submit('Verbindung anfragen', ['address' => 'aus.example']);
        self::assertStringContainsString('Connection refused', $operator->html);
    }

    /** N19: Ein Abo, das der Betreiber beendet hat, nimmt der Partner auch mit einem anderen Muster nicht wieder auf. */
    public function testAnEndedSubscriptionStaysEnded(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $a->events()->revoke($na, $sb->id, 'news.*');
        $w->run();
        $denied = self::receipt($a->messenger()->accept($na, self::message($b, $sb, $na->id, 'event.subscribe', ['topics' => ['news.*', 'news.article', '*', 'diplomacy.*']])))['result']['denied'];
        self::assertSame(['news.*', 'news.article', '*'], $denied);
        self::assertSame([], $a->db->all("SELECT topic FROM {subscription} WHERE state_id = ? AND direction = 'in' AND status = 'active' AND (topic = '*' OR topic LIKE 'news%')", [$na->id]));
    }

    /** N21: Eine freigegebene Adresse gilt für den Staat, der freigegeben wurde. */
    public function testTheDirectoryListsTheApprovedState(): void
    {
        [$w, $a] = $this->two();
        $a->settings->set('', 'directory_enabled', true);
        $a->settings->set('', 'directory_open', false);
        $a->directory()->add('sorben.example', true);
        $x = $w->node('sorben.example');
        $sx = $w->state('', 'Betrug', $x);
        $w->clock->advance(8 * 86400);
        $a->directory()->refresh();
        self::assertNotContains($sx->id, \array_column($a->directory()->list('listed'), 'id'));
        self::assertSame('waiting', $a->directory()->add('sorben.example'));
        $a->directory()->setStatus($sx->id, 'hidden');
        $w->clock->advance(8 * 86400);
        $a->directory()->refresh();
        self::assertSame('waiting', $a->directory()->add('sorben.example'));
        self::assertNotContains($sx->id, \array_column($a->directory()->list('listed'), 'id'), 'Wer verborgen ist, bleibt es.');
    }
}
