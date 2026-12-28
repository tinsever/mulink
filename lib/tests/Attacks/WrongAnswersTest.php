<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Tests\Support\World;

/** Falsche Typen in allem, was ein Partner außer Post und Vorgängen schickt: Quittungen, Profil, Ereignisse, Nachweise, Teilnehmer, Belege. */
final class WrongAnswersTest extends AttackCase
{
    private const FEW = [null, 7, 'x', [], ['a'], [['a' => 1]], ['x' => ['y' => 'z']]];

    /** N7: Eine einzige Quittung mit falschen Typen darf den Hintergrundlauf nicht abbrechen. */
    public function testReceipts(): void
    {
        $errors = [];
        $n = 0;
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $authority = $a->entities()->resolve(World::office($b, $sb, 'Amt', 'Leitung', $milan, ['*'])->address)->id;
        $target = $a->entities()->resolve($milan->address);
        $office = World::office($a, $na, 'Kanzlei', 'Leitung', $clara, ['*']);
        $b->events()->subscribe($sb, $na->id, 'news.*');
        $w->run();
        $actor = Actor::figure($clara);
        $send = [
            'case.list' => [['cases' => [['case' => Codec::uuid(), 'seq' => 2, 'digest' => 'x', 'host' => $sb->id]], 'next' => 'x'], static fn () => $a->cases()->reconcile($na, $sb->id)],
            'case.sync' => [['entries' => ['x'], 'definition' => ['type' => 'x']], static fn () => $a->messenger()->send($na, $sb->id, 'case.sync', ['case' => Codec::uuid(), 'after' => 0])],
            'case.step' => [['entry' => 'x', 'seq' => 1], static fn () => $a->cases()->open($na, $actor, 'application.general', $clara->id, ['authority' => [$authority]], ['subject' => 'x', 'text' => 'x'])],
            'case.entry' => [['seq' => 1], static fn () => $a->cases()->open($na, $actor, 'document.delivery', $clara->id, ['recipient' => [$target->id]], ['kind' => 'note', 'name' => 'x', 'text' => 'x'])],
            'mail.send' => [['delivered' => [$milan->id], 'unknown' => [$milan->id]], static fn () => $a->mailbox()->send($na, $actor, $clara, [$target], 'x', 'x')],
            'event.publish' => [['x' => 1], static fn () => $a->events()->publish($na, $actor, $office, 'news.article', 'x')],
            'event.subscribe' => [['denied' => ['news.*']], static fn () => $a->events()->subscribe($na, $sb->id, 'news.*')],
            'credential.issue' => [['x' => 1], static fn () => $a->credentials()->issue($na, $actor, $office, $target, 'certificate', 'x', [])],
            'state.updated' => [['x' => 1], static fn () => $a->peers()->announceProfile($na)],
        ];
        $error = ['code' => 'invalid_data', 'message' => 'x', 'temporary' => false, 'details' => ['field' => 'x']];
        $url = $b->config->urls->endpoint('inbox', $sb);
        foreach ($send as $type => [$result, $prepare]) {
            $lists = ['accepted' => self::wrongly(['result' => $result], '', self::FEW), 'rejected' => self::wrongly(['error' => $error], '', self::FEW), '' => self::wrongly(['error' => $error], '', self::FEW)];
            foreach ($lists as $status => $variants) {
                foreach ($variants as [$name, $v]) {
                    $n++;
                    $a->db->run("UPDATE {message} SET status = 'cancelled', next_at = NULL WHERE status = 'queued'");
                    $w->network->services[$url] = static fn (): Response => throw new ProtocolError('unavailable', 'aus');
                    $prepare();
                    if ($status === '') {
                        $w->network->services[$url] = static fn (): Response => Response::json($v); // eine Antwort ganz ohne Quittung
                    } else {
                        self::answers($w, $b, $sb, static fn (string $t): array => $t === $type ? [$status, $v['result'] ?? null, $v['error'] ?? null] : ['accepted', []]);
                    }
                    $w->clock->advance(7200);
                    self::tolerates($errors, "{$type}, {$status} {$name}", static fn () => $a->messenger()->deliverDue(5));
                }
            }
        }
        \ksort($errors);
        self::assertSame([], $errors + $w->errors, "{$n} Varianten");
    }

    /** N14: Ein Profil mit falschen Typen nimmt dem Betreiber nicht die Seiten, auf denen er den Partner sperren kann. */
    public function testProfile(): void
    {
        $errors = [];
        $n = $accepted = 0;
        [$w, $a, $na, $b, $sb] = $this->two();
        World::figure($a, $na, 'Clara');
        $p = Jws::parse($b->states()->profileJws($sb), Jws::PROFILE)->payload;
        $fields = [
            'capabilities' => [['id' => 'mail', 'title' => 'Post', 'versions' => [1]]], 'peers' => [['id' => 'mn_' . \str_repeat('a', 32), 'address' => 'x.example', 'name' => 'X']], 'limits' => ['maxMessageBytes' => 100000], 'endpoints' => ['inbox' => $p['endpoints']['inbox'], 'events' => $p['endpoints']['events']],
            'description' => 'x', 'website' => 'https://x.example', 'contact' => 'x', 'status' => 'moved', 'successor' => 'x.example', 'flag' => 'x', 'color' => 'x', 'language' => 'de', 'software' => ['name' => 'x', 'version' => '1'],
        ];
        $revision = $p['revision'];
        $operator = self::visitor($a, $na, 'konto-clara', true);
        foreach (self::wrongly($fields, '', self::FEW) as [$name, $v]) {
            $n++;
            $w->clock->advance(90);
            $profile = $b->states()->sign($sb, Jws::PROFILE, ['revision' => ++$revision, 'time' => $b->clock->iso()] + $v + $p);
            self::tolerates($errors, "Annahme {$name}", static function () use ($a, $na, $b, $sb, $profile, &$accepted): void {
                $accepted += (self::receipt($a->messenger()->accept($na, self::message($b, $sb, $na->id, 'state.updated', ['profile' => $profile])))['status'] ?? '') === 'accepted' ? 1 : 0;
            });
            self::tolerates($errors, "Folgen {$name}", static fn () => $a->runDeferred());
            $a->discovery()->forget();
            foreach (['', 'verwaltung/partner', 'verwaltung/partner/' . $sb->id, 'diplomatie/' . $sb->id, 'leistungen?staat=' . $sb->id] as $page) {
                self::tolerates($errors, "{$page} nach {$name}", static fn () => $operator->open($page));
            }
            self::tolerates($errors, "Abgleich nach {$name}", static function () use ($a, $na, $sb): void {
                $a->cases()->reconcile($na, $sb->id);
                $a->peers()->announceProfile($na);
            });
        }
        \ksort($errors);
        self::assertSame([], $errors + $w->errors, "{$n} Varianten");
        self::assertGreaterThan($n / 2, $accepted, 'Voraussetzung: Falsche Einzelangaben fallen weg, das Profil gilt trotzdem.');
    }

    /** N22 */
    public function testEvents(): void
    {
        $errors = [];
        $n = $shown = 0;
        [$w, $a, $na, $b, $sb] = $this->two();
        World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Amt', 'Leitung', $milan, ['*']);
        $a->events()->subscribe($na, $sb->id, '*');
        $w->run();
        $browser = self::visitor($a, $na, 'konto-clara', true);
        $data = [
            'news.event' => ['start' => '2031-01-01T00:00:00Z', 'end' => '2031-01-01T00:00:00Z', 'place' => 'x'], 'diplomacy.recognition' => ['state' => $na->id, 'status' => 'recognized', 'note' => 'x'],
            'news.announcement' => ['register' => 'x', 'number' => '1', 'case' => Codec::uuid(), 'status' => 'in_force'], 'state.office' => ['person' => $milan->reference(), 'office' => 'x', 'institution' => $office->reference()],
        ];
        foreach ($data as $topic => $content) {
            $event = ['data' => $content] + ($topic !== 'news.event' ? [] : ['source' => $office->reference() + ['actor' => ['name' => 'M', 'office' => 'L', 'id' => $milan->id]], 'title' => 'x', 'summary' => 'x', 'body' => 'x', 'visibility' => 'public', 'replaces' => Codec::uuid()]);
            foreach (self::wrongly($event, '', self::FEW) as [$name, $e]) {
                $n++;
                $w->clock->advance(2);
                $jws = $b->states()->sign($sb, Jws::EVENT, $e + ['mulink' => '1.0', 'id' => Codec::uuid(), 'topic' => $topic, 'origin' => $sb->id, 'time' => $b->clock->iso(), 'title' => 'x', 'visibility' => 'public', 'source' => $b->entities()->local($sb->entityId())->reference()]);
                $a->db->run('DELETE FROM {event} WHERE 1 = 1');
                self::tolerates($errors, "Annahme {$topic} {$name}", static fn () => $a->messenger()->accept($na, self::message($b, $sb, $na->id, 'event.publish', ['event' => $jws])));
                self::tolerates($errors, "Folgen {$topic} {$name}", static fn () => $a->runDeferred());
                $id = $a->db->value('SELECT MAX(id) FROM {event}');
                $shown += $id === null ? 0 : 1;
                foreach ($id === null ? [] : ['nachrichten', 'nachrichten/' . $id, '', 'diplomatie/' . $sb->id] as $page) {
                    self::tolerates($errors, "{$page} nach {$topic} {$name}", static fn () => $browser->open($page));
                }
            }
        }
        \ksort($errors);
        self::assertSame([], $errors + $w->errors, "{$n} Varianten");
        self::assertGreaterThan(80, $shown, 'Voraussetzung: Viele Varianten werden angenommen und angezeigt.');
    }

    /** N22 */
    public function testCredentialsAndEntities(): void
    {
        $errors = [];
        $n = $shown = 0;
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Amt', 'Leitung', $milan, ['*']);
        $browser = self::visitor($a, $na, 'konto-clara', true);
        $id = $b->credentials()->issue($sb, Actor::system(), $office, $b->entities()->resolve($clara->address), 'visa', 'Visum', ['fullName' => 'Clara', 'number' => '7'], '2032-01-01');
        $credential = Jws::parse((string)$b->db->value('SELECT jws FROM {credential} WHERE id = ?', [$id]), Jws::CREDENTIAL)->payload;
        foreach (self::wrongly($credential, '', self::FEW) as [$name, $v]) {
            $n++;
            $w->clock->advance(2);
            $jws = $b->states()->sign($sb, Jws::CREDENTIAL, $v);
            $a->db->run('DELETE FROM {credential} WHERE 1 = 1');
            self::tolerates($errors, "Nachweis {$name}", static fn () => $a->messenger()->accept($na, self::message($b, $sb, $na->id, 'credential.issue', ['credential' => $jws])));
            self::tolerates($errors, "Folgen Nachweis {$name}", static fn () => $a->runDeferred());
            $stored = $a->db->value('SELECT id FROM {credential}');
            $shown += $stored === null ? 0 : 1;
            foreach ([...($stored === null ? [] : ['nachweise', "nachweise/{$stored}?von={$sb->id}", '']), 'nachweise/pruefen?code=' . $jws] as $page) {
                self::tolerates($errors, \mb_substr($page, 0, 20) . " nach Nachweis {$name}", static fn () => $browser->open($page));
            }
        }
        self::assertGreaterThan(40, $shown, 'Voraussetzung: Viele Varianten werden angenommen und angezeigt.');
        $a->entities()->resolve($milan->address);
        $w->network->log = [];
        $a->entities()->refresh($a->entities()->find($milan->id));
        $url = $w->network->log[0][1];
        $base = Jws::parse(\json_decode($w->network->route('sorben.example', 'GET', $url, '', [])->body, true)['entity'], Jws::ENTITY)->payload;
        $fields = [
            'kind' => 'person', 'name' => 'Milan', 'address' => $milan->address, 'description' => 'x', 'website' => 'https://x.example', 'image' => 'x', 'status' => 'moved', 'movedTo' => $sb->id . '.' . \str_repeat('b', 16), 'movedFrom' => $sb->id . '.' . \str_repeat('b', 16),
            'offices' => [['title' => 'x', 'institution' => $office->reference()]],
        ];
        foreach (self::wrongly($fields, '', self::FEW) as [$name, $v]) {
            $n++;
            $w->network->static[$url] = Response::json(['entity' => $b->states()->sign($sb, Jws::ENTITY, $v + ['time' => $b->clock->iso()] + $base)]);
            self::tolerates($errors, "Teilnehmer {$name}", static fn () => $a->entities()->refresh($a->entities()->find($milan->id)));
            $a->entities()->forget();
            foreach (['adressbuch/' . $milan->id, 'adressbuch', 'diplomatie/' . $sb->id] as $page) {
                self::tolerates($errors, "{$page} nach Teilnehmer {$name}", static fn () => $browser->open($page));
            }
        }
        \ksort($errors);
        self::assertSame([], $errors + $w->errors, "{$n} Varianten");
    }

    /** N22: Eine verfälschte Belegdatei ergibt ein Urteil oder eine Meldung, nie einen Absturz und nie ein falsches „gültig“. */
    public function testEvidence(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $id = $a->cases()->open($na, Actor::figure($clara), 'document', $clara->id, ['participant' => [$a->entities()->resolve($milan->address)->id]], ['name' => 'x', 'text' => 'y'])->id;
        $w->run();
        $b->cases()->act($sb, $id, Actor::figure($milan), $milan->id, 'comment', ['comment' => 'gelesen']);
        $w->run();
        $file = $a->cases()->evidence($na, $id);
        self::assertTrue($a->evidence()->verify($file)['valid']);
        $errors = $wrong = [];
        foreach (self::wrongly($file) as [$name, $variant]) {
            self::tolerates($errors, $name, static function () use ($a, $variant, $name, &$wrong): void {
                if ($a->evidence()->verify($variant)['valid'] && \preg_match('/^(entries|keyLogs)/', $name) === 1) {
                    $wrong[] = $name;
                }
            });
        }
        // Ein kürzerer Beleg ist richtig, soweit er reicht. Er nennt die Zahl seiner Einträge.
        self::assertSame([[], ['entries=[]', 'entries.1 fehlt']], [$errors, $wrong]);
        $wrong = [];
        foreach (['', '{', '[]', '{"entries":[}', '{"entries":["a",]}', "\xff", \str_repeat('[', 5000)] as $text) {
            $handle = \fopen('php://temp', 'w+');
            \fwrite($handle, $text);
            self::tolerates($errors, "Datei {$text}", static function () use ($a, $handle, &$wrong): void {
                \rewind($handle);
                $wrong = $a->evidence()->verifyFile($handle)['valid'] ? ['Datei'] : $wrong;
            });
        }
        self::assertSame([[], []], [$errors, $wrong]);
    }

    /** N23: Falsche Felder an der Schnittstelle ergeben eine Meldung mit 4xx. */
    public function testInterface(): void
    {
        $errors = [];
        $n = 0;
        [$w, $a, $na, , $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $office = World::office($a, $na, 'Amt', 'Leitung', $clara, ['*']);
        $token = $a->apps()->create($na, $office, 'Bot', ['*'], ['*'])['token'];
        $case = $a->cases()->open($na, Actor::figure($clara), 'application.general', $clara->id, ['authority' => [$office->id]], ['subject' => 'x', 'text' => 'x']);
        $file = ['name' => 'a.txt', 'mediaType' => 'text/plain', 'content' => \base64_encode('a')];
        $calls = [
            'cases' => ['type' => 'document.delivery', 'party' => $office->id, 'parties' => ['recipient' => [$clara->id]], 'data' => ['kind' => 'note', 'name' => 'x', 'text' => 'x', 'annexes' => [$file]], 'title' => 'x', 'related' => $case->id],
            "cases/{$case->id}/actions" => ['action' => 'ask', 'party' => $office->id, 'data' => ['question' => 'x'], 'seq' => 1],
            'mail' => ['from' => $office->id, 'to' => [$clara->id], 'subject' => 'x', 'text' => 'x', 'attachments' => [$file], 'replyTo' => Codec::uuid()],
            'events' => ['topic' => 'news.article', 'source' => $office->id, 'title' => 'x', 'summary' => 'x', 'body' => 'x', 'data' => ['a' => 1], 'visibility' => 'selected', 'audience' => [$sb->id]],
        ];
        foreach ($calls as $path => $body) {
            foreach (self::wrongly($body, '', self::FEW) as [$name, $v]) {
                $n++;
                $w->clock->advance(1);
                self::tolerates($errors, "{$path} {$name}", static function () use ($a, $na, $token, $path, $v): void {
                    [$status, $data] = self::call($a, $na, $token, $path, $v);
                    if ($status >= 500 && $status !== 503) {
                        throw new \RuntimeException("HTTP {$status}: " . Codec::json($data));
                    }
                });
            }
        }
        foreach ([['cases', ['type' => 'document', 'party' => 7]], ['mail', ['from' => $office->id, 'to' => 7, 'subject' => 'x', 'text' => 'x']], ['events', ['topic' => ['x'], 'source' => $office->id, 'title' => 'x']]] as [$path, $body]) {
            self::assertSame([422, 'invalid_data'], [($r = self::call($a, $na, $token, $path, $body))[0], $r[1]['error']['code']], $path);
        }
        \ksort($errors);
        self::assertSame([], $errors + $w->errors, "{$n} Varianten");
    }
}
