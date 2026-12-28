<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Identity\Actor;
use MuLink\Modules\Areas;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;

/** Ein abgeschalteter Bereich nimmt nichts an und zeigt nichts, auch wenn ein Partner sich nicht an das Profil hält. */
final class SwitchedOffTest extends AttackCase
{
    private const OFF = ['mode' => Areas::OFF];

    /** Ereignis von `$from`, von Hand unterschrieben. @param array<string, mixed> $more */
    private static function event(Node $node, State $from, string $topic, string $title, array $more = []): string
    {
        return $node->states()->sign($from, Jws::EVENT, $more + [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'topic' => $topic, 'origin' => $from->id, 'source' => $node->entities()->local($from->entityId())->reference(),
            'time' => $node->clock->iso(), 'title' => $title, 'summary' => '', 'visibility' => 'public', 'data' => new \stdClass(),
        ]);
    }

    public function testPartnersCannotPushEventsOfAreasThatAreOff(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $a->areas()->save($na, ['news' => self::OFF, 'diplomacy' => self::OFF, 'registers' => self::OFF]);
        $a->db->insert('subscription', ['state_id' => $na->id, 'peer_id' => $sb->id, 'direction' => 'out', 'topic' => 'news.article', 'status' => 'paused', 'updated_at' => $w->clock->now()]);
        $push = static fn (string $event): array => self::receipt($a->messenger()->accept($na, self::message($b, $sb, $na->id, 'event.publish', ['event' => $event])));
        $recognition = ['data' => ['state' => $na->id, 'status' => 'recognized']];
        $events = [self::event($b, $sb, 'news.article', 'Werbung', ['visibility' => 'selected']), self::event($b, $sb, 'state.office', 'Amtswechsel', ['visibility' => 'selected']), self::event($b, $sb, 'diplomacy.recognition', 'Anerkennung', $recognition)];
        foreach ($events as $event) {
            $receipt = $push($event);
            self::assertSame(['rejected', 'unsupported'], [$receipt['status'] ?? null, $receipt['error']['code'] ?? null], Jws::parse($event, Jws::EVENT)->payload['title'] . ': ' . \json_encode($receipt));
        }
        self::assertSame(0, (int)$a->db->value('SELECT COUNT(*) FROM {event}'));

        // Mit nur einem der beiden Bereiche geht genau dessen Post durch.
        $a->areas()->save($na, ['diplomacy' => ['mode' => Areas::BUILTIN]]);
        self::assertSame('accepted', $push($events[2])['status']);
        self::assertSame('unsupported', $push(self::event($b, $sb, 'news.article', 'Werbung', ['visibility' => 'selected']))['error']['code']);
        self::assertSame(['Anerkennung'], \array_column($a->db->all('SELECT title FROM {event}'), 'title'));
    }

    /** Wer alles abonniert hat, bekommt vom Partner weiter alles. Das Abgeschaltete fällt still weg. */
    public function testAWideSubscriptionBringsNothingIntoAnAreaThatIsOff(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $a->events()->subscribe($na, $sb->id, '*');
        $w->run();
        $a->areas()->save($na, ['news' => self::OFF]);
        $w->run();
        $state = $b->entities()->local($sb->entityId());
        $b->events()->publish($sb, Actor::system(), $state, 'news.article', 'Neues');
        $b->events()->publish($sb, Actor::system(), $state, 'diplomacy.treaty', 'Vertrag');
        $w->run();
        self::assertSame(['Vertrag'], \array_column($a->db->all('SELECT title FROM {event}'), 'title'));
        self::assertSame([], $b->db->all("SELECT type, error FROM {message} WHERE direction = 'out' AND status = 'failed'"), 'Der Partner hat nichts falsch gemacht.');
    }

    /** Beim Nachholen antwortet der Partner, was er will. */
    public function testCatchingUpStoresOnlyWhatWasAskedFor(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $a->areas()->save($na, ['news' => self::OFF]);
        $w->run();
        $answer = Response::json(['events' => [
            self::event($b, $sb, 'news.article', 'Werbung'), self::event($b, $sb, 'diplomacy.treaty', 'Vertrag'), self::event($b, $sb, 'diplomacy.recognition', 'Nicht gefragt'),
        ]]);
        foreach (['diplomacy.treaty', '*'] as $topic) {
            $w->network->static[Url::with($b->config->urls->endpoint('events', $sb), ['topic' => $topic, 'limit' => 50])] = $answer;
        }
        $a->events()->fetchPast($na, $sb->id, ['diplomacy.treaty']);
        self::assertSame(['Vertrag'], \array_column($a->db->all('SELECT title FROM {event}'), 'title'));
        $a->events()->fetchPast($na, $sb->id, ['*']);
        self::assertEqualsCanonicalizing(['Vertrag', 'Nicht gefragt'], \array_column($a->db->all('SELECT title FROM {event}'), 'title'));
    }

    public function testForeignCaseTypesNeedTheirArea(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $office = World::office($a, $na, 'Passamt', 'Leitung', World::figure($a, $na, 'Clara'), ['*']);
        $mallory = World::figure($b, $sb, 'Mallory');
        $type = [
            'type' => 'boese.example:anfrage', 'version' => 1, 'title' => 'Anfrage', 'category' => 'administration', 'roles' => ['a' => ['title' => 'Antragsteller'], 'b' => ['title' => 'Behörde']], 'opener' => 'a', 'host' => 'b',
            'states' => ['offen' => ['title' => 'Offen'], 'fertig' => ['title' => 'Fertig', 'final' => true]],
            'actions' => ['open' => ['title' => 'Anfragen', 'to' => 'offen'], 'mehr' => ['title' => 'Ergänzen', 'by' => ['a'], 'from' => ['offen'], 'to' => 'offen']],
        ];
        $open = function () use ($a, $na, $b, $sb, $office, $mallory, $type): array {
            $step = self::step($b, $sb, [
                'type' => $type['type'], 'action' => 'open', 'role' => 'a', 'party' => $mallory->id, 'title' => 'Anfrage', 'definition' => $type,
                'parties' => ['a' => [['state' => $sb->id] + $mallory->reference()], 'b' => [['state' => $na->id] + $office->reference()]],
            ]);

            return [$step['case'], self::receipt($a->messenger()->accept($na, self::message($b, $sb, $na->id, 'case.step', ['step' => $b->states()->sign($sb, Jws::STEP, $step)])))];
        };
        [$case, $receipt] = $open();
        self::assertSame('accepted', $receipt['status'] ?? null, \json_encode($receipt));
        $a->areas()->save($na, ['foreign' => self::OFF]);
        [, $receipt] = $open();
        self::assertSame(['rejected', 'unsupported'], [$receipt['status'] ?? null, $receipt['error']['code'] ?? null]);
        // Was schon läuft, geht zu Ende.
        $before = $a->cases()->get($na, $case);
        $more = self::step($b, $sb, ['case' => $case, 'type' => $type['type'], 'action' => 'mehr', 'role' => 'a', 'party' => $mallory->id, 'base' => ['seq' => $before->headSeq, 'digest' => $before->headDigest]]);
        $receipt = self::receipt($a->messenger()->accept($na, self::message($b, $sb, $na->id, 'case.step', ['step' => $b->states()->sign($sb, Jws::STEP, $more)])));
        self::assertSame('accepted', $receipt['status'] ?? null, \json_encode($receipt));
        self::assertSame([], $w->errors);
    }

    /** Der Strom hält Meldungen 60 Tage. Nach dem Abschalten las eine Anwendung dort weiter alte Post. */
    public function testApplicationsReadNothingOldFromAnAreaThatIsOff(): void
    {
        [, $a, $na] = $this->two();
        $own = $a->entities()->local($na->entityId());
        $token = $a->apps()->create($na, $own, 'Alles', ['*'], ['*'])['token'];
        $a->mailbox()->send($na, Actor::system(), $own, [$own], 'Vertraulich', 'Text', [['name' => 'a.txt', 'mediaType' => 'text/plain', 'size' => 6, 'digest' => Codec::digest('geheim'), 'content' => \base64_encode('geheim')]]);
        $a->events()->publish($na, Actor::system(), $own, 'news.article', 'Neues');
        $a->events()->publish($na, Actor::system(), $own, 'diplomacy.treaty', 'Vertrag');
        $topics = static fn (): array => \array_column(self::call($a, $na, $token, 'stream')[1]['events'], 'topic');
        self::assertSame(['mail.received', 'news.article', 'diplomacy.treaty'], $topics());
        $mail = $a->mailbox()->find((int)$a->mailbox()->list([$own->id], 'inbox')[0]['id']);
        $file = static fn (): int => $a->endpoint()->handle($na, 'api', new Request('GET', '/', ['path' => 'files/' . $mail['attachments'][0]['digest'], 'mail' => (string)$mail['id']], [], '', ['authorization' => 'Bearer ' . $token], '192.0.2.7'))->status;
        self::assertSame(200, $file());

        $a->areas()->save($na, ['mail' => self::OFF, 'news' => self::OFF]);
        self::assertSame(['diplomacy.treaty'], $topics());
        self::assertSame(422, $file());
        $a->areas()->save($na, ['mail' => ['mode' => Areas::BUILTIN], 'news' => ['mode' => Areas::BUILTIN]]);
        self::assertSame(['mail.received', 'news.article', 'diplomacy.treaty'], $topics(), 'Verloren geht nichts.');
        self::assertSame(200, $file());
    }
}
