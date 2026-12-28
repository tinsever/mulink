<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Storage\Connection;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\CountingConnection;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Viele Vorgänge auf einmal: Regeln für wartende Vorgänge, Fristen, gemeinsame Bearbeitung und ehrliche Zähler. */
final class ManyCasesTest extends TestCase
{
    private const TYPE = 'application.general';

    private const BULK = 'vorgaenge/gemeinsam';

    private World $w;

    private Node $a;

    private State $na;

    private Entity $clara;

    private Entity $milan;

    private Entity $office;

    private Browser $officer;

    private Browser $applicant;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->a = $this->w->node('navaria.example');
        $this->na = $this->w->state('', 'Navaria', $this->a);
        $this->clara = World::figure($this->a, $this->na, 'Clara');
        $this->milan = World::figure($this->a, $this->na, 'Milan');
        $this->office = World::office($this->a, $this->na, 'Bürgeramt', 'Leitung', $this->milan, ['application.*']);
        $this->officer = new Browser($this->a, $this->na, new TestSession('konto-milan'));
        $this->applicant = new Browser($this->a, $this->na, new TestSession('konto-clara'));
    }

    protected function tearDown(): void
    {
        World::$wrap = null;
    }

    /** @return list<string> Kennungen */
    private function apply(int $count, string $subject = 'Antrag', ?Entity $by = null, ?Entity $to = null): array
    {
        $by ??= $this->clara;
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = $this->a->cases()->open($this->na, Actor::figure($by), self::TYPE, $by->id, ['authority' => [($to ?? $this->office)->id]], ['subject' => "{$subject} {$i}", 'text' => 'Bitte.'])->id;
        }

        return $ids;
    }

    private function standing(string $id): string
    {
        return $this->a->cases()->get($this->na, $id)->status;
    }

    /** @param list<string> $ids @return array<string, int> */
    private function statuses(array $ids): array
    {
        $counts = \array_count_values(\array_map($this->standing(...), $ids));
        \ksort($counts);

        return $counts;
    }

    /** Legt über die Oberfläche die Regel „Eingereicht → Antrag ablehnen“ an. @param array<string, mixed> $values */
    private function rule(array $values = []): string
    {
        $this->officer->get('automatik/neu/' . self::TYPE, ['schritt' => 'submitted|refuse']);
        $this->officer->submit('Speichern', $values + ['title' => 'Ablehnen', 'party' => $this->office->id, 'reason' => 'Amt geschlossen']);

        return $this->a->automations()->list($this->na)[0]['id'] ?? '';
    }

    /** @return array<string, mixed> */
    private function pass(string $rule): array
    {
        return $this->a->automations()->get($this->na, $rule)['backlog'] ?? [];
    }

    // Regeln für wartende Vorgänge

    public function testRuleCanAlsoTakeTheCasesThatAlreadyWait(): void
    {
        $ids = $this->apply(45);
        $this->w->run(1);
        $rule = $this->rule();
        self::assertStringContainsString('Die Regel ist gespeichert', $this->officer->page?->flash['text'] ?? '');
        self::assertSame("automatik/{$rule}/wartende", $this->officer->path);
        self::assertStringContainsString('Die ersten 10, die ältesten zuerst', $this->officer->html);
        self::assertSame(10, \substr_count($this->officer->html, 'mu-row-link'));
        self::assertSame(['submitted' => 45], $this->statuses($ids), 'Erst fragen, dann handeln.');

        $this->officer->submit('Auch auf 45 wartende Vorgänge anwenden');
        self::assertSame(['submitted' => 45], $this->statuses($ids), 'Die Arbeit läuft im Hintergrund.');
        $this->officer->get('automatik');
        self::assertStringContainsString('Bearbeitet wartende Vorgänge', $this->officer->html);
        $this->a->jobs()->runDue(1);
        self::assertSame(['refused' => 20, 'submitted' => 25], $this->statuses($ids), 'Ein Häppchen sind 20 Vorgänge.');
        $this->officer->get("automatik/{$rule}/wartende");
        self::assertStringContainsString('Bisher sind es 20 von 45.', $this->officer->html);
        self::assertStringNotContainsString('anwenden</button>', $this->officer->html);

        $this->w->run(3);
        self::assertSame(['refused' => 45], $this->statuses($ids));
        $entry = $this->a->cases()->entries($this->na, $ids[44])[1];
        self::assertSame(['refuse', 'Regel „Ablehnen“', $this->office->id, 'Amt geschlossen'], [$entry['action'], $entry['actor']['name'], $entry['party_id'], $entry['data']['reason']]);
        self::assertSame([45, 0, true], [$this->pass($rule)['done'], $this->pass($rule)['skipped'], $this->pass($rule)['finished'] !== null]);
        $this->officer->get("automatik/{$rule}/wartende");
        self::assertStringContainsString('Die Regel hat alle wartenden Vorgänge durchgesehen.', $this->officer->html);
        self::assertStringContainsString('Gerade wartet kein weiterer Vorgang', $this->officer->html);
    }

    public function testWaitingCasesStayUntouchedUnlessAsked(): void
    {
        // Auch Vorgänge, die der Hintergrundlauf noch nicht gesehen hat, warten schon.
        $ids = $this->apply(3);
        $this->w->clock->advance(5);
        $this->rule();
        $this->officer->submit('Nur auf neue anwenden');
        self::assertSame('automatik', $this->officer->path);
        $new = $this->apply(1, 'Neu');
        $this->w->run(2);
        self::assertSame(['submitted' => 3], $this->statuses($ids));
        self::assertSame('refused', $this->standing($new[0]));
    }

    public function testOnlyMatchingCasesAreCountedAndHandled(): void
    {
        $other = World::office($this->a, $this->na, 'Ordnungsamt', 'Leitung', $this->milan, ['application.*']);
        $foreign = $this->apply(2, 'Anderes Amt', to: $other);
        $asked = $this->apply(1, 'Rückfrage');
        $this->a->cases()->act($this->na, $asked[0], Actor::figure($this->milan), $this->office->id, 'ask', ['question' => 'Warum?']);
        $mine = $this->apply(2);
        $this->w->run(1);
        $this->rule();
        $this->officer->submit('Auch auf 2 wartende Vorgänge anwenden');
        $this->w->run(2);
        self::assertSame([['submitted' => 2], ['question' => 1], ['refused' => 2]], [$this->statuses($foreign), $this->statuses($asked), $this->statuses($mine)]);
    }

    public function testSecondClickStartsNoSecondPass(): void
    {
        $this->apply(3);
        $this->w->run(1);
        $rule = $this->rule();
        $this->officer->submit('Auch auf 3 wartende Vorgänge anwenden');
        $run = $this->pass($rule)['run'];
        $this->officer->post("automatik/{$rule}/wartende", []);
        self::assertStringContainsString('schon ab', $this->officer->page?->flash['text'] ?? '');
        self::assertSame($run, $this->pass($rule)['run']);
        $this->w->run(2);
        self::assertSame(3, $this->pass($rule)['done']);
        $this->officer->post("automatik/{$rule}/wartende", []);
        self::assertSame(422, $this->officer->page?->status, 'Ohne wartende Vorgänge beginnt nichts.');
    }

    public function testStrangersNeitherSeeNorStartTheWaitingCases(): void
    {
        $ids = $this->apply(2, 'Geheimsache');
        $this->w->run(1);
        $rule = $this->rule();
        World::office($this->a, $this->na, 'Archiv', 'Leitung', World::figure($this->a, $this->na, 'Zoe'), ['application.*']);
        foreach (['konto-clara', 'konto-zoe'] as $account) {
            $stranger = new Browser($this->a, $this->na, new TestSession($account));
            $stranger->get("automatik/{$rule}/wartende");
            self::assertSame(403, $stranger->page?->status);
            self::assertStringNotContainsString('Geheimsache', $stranger->html);
            $stranger->post("automatik/{$rule}/wartende", []);
            self::assertSame(403, $stranger->page?->status);
        }
        $this->officer->get('automatik/' . Codec::uuid() . '/wartende');
        self::assertSame(404, $this->officer->page?->status);
        $this->w->run(2);
        self::assertSame(['submitted' => 2], $this->statuses($ids));
    }

    public function testOneFailingCaseDoesNotStopTheOthers(): void
    {
        $ids = $this->apply(4);
        $this->w->run(1);
        $rule = $this->rule();
        $this->a->cases()->guard(self::TYPE, static function (State $state, ?object $case) use ($ids): void {
            if ($case?->id === $ids[1]) {
                throw new ProtocolError('conflict', 'Diese Akte liegt beim Gericht.');
            }
        });
        $this->officer->submit('Auch auf 4 wartende Vorgänge anwenden');
        $this->w->run(2);
        self::assertSame(['refused' => 3, 'submitted' => 1], $this->statuses($ids));
        self::assertSame([3, 1], [$this->pass($rule)['done'], $this->pass($rule)['skipped']]);
        $this->officer->get("automatik/{$rule}/wartende");
        self::assertStringContainsString('Diese Akte liegt beim Gericht.', $this->officer->html);
        self::assertStringContainsString('vorgaenge/' . $ids[1], $this->officer->html);
    }

    public function testChangingOrRemovingTheRuleEndsThePass(): void
    {
        $ids = $this->apply(30);
        $this->w->run(1);
        $rule = $this->rule();
        $this->officer->submit('Auch auf 30 wartende Vorgänge anwenden');
        $this->a->jobs()->runDue(1);
        $this->officer->get("automatik/{$rule}");
        $this->officer->submit('Speichern', ['active' => '']);
        $this->w->run(2);
        self::assertSame(['refused' => 20, 'submitted' => 10], $this->statuses($ids));
        self::assertTrue($this->pass($rule)['stopped']);
        $this->officer->get("automatik/{$rule}/wartende");
        self::assertStringContainsString('weil die Regel geändert wurde', $this->officer->html);
        self::assertStringContainsString('Die Regel ist ausgeschaltet.', $this->officer->html);
        $this->officer->post("automatik/{$rule}/wartende", []);
        self::assertSame(422, $this->officer->page?->status);

        $this->officer->get("automatik/{$rule}");
        $this->officer->submit('Speichern', ['active' => '1']);
        $this->officer->submit('Auch auf 10 wartende Vorgänge anwenden');
        $this->a->automations()->remove($this->na, $rule);
        $this->w->run(2);
        self::assertSame(['refused' => 20, 'submitted' => 10], $this->statuses($ids));
    }

    // Frist

    public function testRuleWaitsForDaysWithoutActivity(): void
    {
        $this->rule(['idleDays' => '7']);
        self::assertStringContainsString('Nach 7 Tagen ohne Bearbeitung', $this->officer->html);
        [$quiet, $busy] = $this->apply(2);
        $this->w->run(2);
        $this->w->clock->advance(5 * 86400);
        $this->a->cases()->act($this->na, $busy, Actor::figure($this->milan), $this->office->id, 'ask', ['question' => 'Warum?']);
        $this->a->cases()->act($this->na, $busy, Actor::figure($this->clara), $this->clara->id, 'answer', ['answer' => 'Darum.']);
        $this->w->run(1);
        self::assertSame(['submitted' => 2], $this->statuses([$quiet, $busy]));
        $this->w->clock->advance(2 * 86400 + 60);
        $this->w->run(1);
        self::assertSame(['refused', 'submitted'], [$this->standing($quiet), $this->standing($busy)], 'Eine Antwort beginnt die Frist von vorn.');
        $this->w->clock->advance(5 * 86400);
        $this->w->run(1);
        self::assertSame('refused', $this->standing($busy));
    }

    public function testDelayedRuleAlsoTakesWaitingCasesOnceTheyAreDue(): void
    {
        $old = $this->apply(1, 'Alt');
        $this->w->run(1, 10 * 86400);
        $young = $this->apply(1, 'Jung');
        $this->w->run(1);
        $rule = $this->rule(['idleDays' => '7']);
        self::assertStringContainsString('Bei 1 davon ist die Frist noch nicht um.', $this->officer->html);
        $this->officer->submit('Auch auf 2 wartende Vorgänge anwenden');
        $this->w->run(2);
        self::assertSame(['refused', 'submitted'], [$this->standing($old[0]), $this->standing($young[0])]);
        self::assertSame([1, 1], [$this->pass($rule)['done'], $this->pass($rule)['later']]);
        $this->w->run(1, 7 * 86400);
        self::assertSame('refused', $this->standing($young[0]));
    }

    public function testDelayedRuleIsForgottenWhenSwitchedOffOrRemoved(): void
    {
        $rule = $this->rule(['idleDays' => '3']);
        $ids = $this->apply(2);
        $this->w->run(1);
        $this->officer->get("automatik/{$rule}");
        self::assertStringContainsString('value="3"', $this->officer->html);
        $this->officer->submit('Speichern', ['active' => '']);
        $this->w->run(2, 4 * 86400);
        self::assertSame(['submitted' => 2], $this->statuses($ids));
    }

    public function testDaysMustBeSensible(): void
    {
        foreach (['0', '366', '-1', '1.5', 'viele', '99999999999999999999'] as $days) {
            $this->rule(['idleDays' => $days]);
            self::assertSame(422, $this->officer->page?->status, $days);
        }
        self::assertSame([], $this->a->automations()->list($this->na));
    }

    /** Eine Regel, die den Stand nicht ändert, darf sich nicht selbst auslösen. */
    public function testRuleDoesNotAnswerItself(): void
    {
        $document = $this->a->cases()->open($this->na, Actor::figure($this->clara), 'document', $this->clara->id, ['participant' => [$this->office->id]], ['name' => 'Satzung', 'text' => 'Paragraf 1']);
        $comment = fn (string $title): string => $this->a->automations()->save($this->na, null, $title, 'document', 'draft', $this->office->id, 'comment', ['comment' => $title], []);
        $comment('Eins');
        $this->a->automations()->save($this->na, null, 'Zwei', 'document', 'draft', $this->clara->id, 'comment', ['comment' => 'Zwei'], []);
        $this->w->run(6);
        $actions = fn (): array => \array_count_values(\array_column($this->a->cases()->entries($this->na, $document->id), 'action'));
        self::assertSame(['open' => 1, 'comment' => 2], $actions(), 'Jede Regel handelt einmal.');
        $this->a->cases()->act($this->na, $document->id, Actor::figure($this->clara), $this->clara->id, 'comment', ['comment' => 'Noch etwas']);
        $this->w->run(6);
        self::assertSame(['open' => 1, 'comment' => 5], $actions(), 'Nach dem Schritt eines Menschen handelt sie wieder.');
    }

    // Gemeinsam bearbeiten

    public function testSeveralCasesAreHandledTogetherButOneByOne(): void
    {
        $ids = $this->apply(4);
        $this->officer->get('vorgaenge', ['ansicht' => 'wartend']);
        self::assertSame(4, \substr_count($this->officer->html, 'name="pick[]"'));
        $this->officer->submit('Gemeinsam bearbeiten', ['pick' => \array_slice($ids, 0, 3)]);
        self::assertSame(200, $this->officer->page?->status);
        self::assertStringContainsString('3 Vorgänge in dieser Auswahl', $this->officer->html);
        self::assertStringNotContainsString('Antrag bewilligen', $this->officer->html, 'Der Bescheid braucht in jedem Vorgang eigene Worte.');

        $this->officer->submit('Antrag ablehnen (3 Vorgänge)');
        self::assertSame(422, $this->officer->page?->status);
        self::assertStringContainsString('Bitte gib eine Begründung an.', $this->officer->html);
        self::assertSame(['submitted' => 4], $this->statuses($ids));
        $this->officer->submit('Antrag ablehnen (3 Vorgänge)', ['reason' => 'Frist versäumt']);
        self::assertStringContainsString('Erledigt: 3 Vorgänge.', $this->officer->html);
        self::assertStringNotContainsString('Übersprungen', $this->officer->html);
        self::assertSame(['refused' => 3, 'submitted' => 1], $this->statuses($ids));
        foreach (\array_slice($ids, 0, 3) as $id) {
            $entry = $this->a->cases()->entries($this->na, $id)[1];
            self::assertSame(['Milan', 'Leitung', 'Frist versäumt'], [$entry['actor']['name'], $entry['actor']['office'], $entry['data']['reason']]);
        }
        $this->officer->follow('/ansicht=wartend/');
        self::assertSame(1, \substr_count($this->officer->html, 'name="pick[]"'));
    }

    public function testActionsWithoutFieldsNeedNoInput(): void
    {
        $ids = $this->apply(2);
        $this->applicant->get('vorgaenge');
        $this->applicant->submit('Gemeinsam bearbeiten', ['pick' => $ids]);
        $this->applicant->submit('Antrag zurückziehen (2 Vorgänge)');
        self::assertSame(['withdrawn' => 2], $this->statuses($ids));
    }

    public function testDoubleClickCountsOnce(): void
    {
        $ids = $this->apply(2);
        $post = ['_form' => 'refuse|authority|' . self::TYPE . '|submitted', '_step' => Codec::uuid(), 'vorgaenge' => "{$ids[0]}:1,{$ids[1]}:1", 'auswahl' => \implode(',', $ids), 'reason' => 'Nein'];
        for ($i = 0; $i < 2; $i++) {
            $this->officer->post(self::BULK, $post);
            self::assertStringContainsString('Erledigt: 2 Vorgänge.', $this->officer->html);
            self::assertStringNotContainsString('Übersprungen', $this->officer->html);
        }
        self::assertCount(2, $this->a->cases()->entries($this->na, $ids[0]));
    }

    public function testChangedAndForeignCasesAreSkippedWithAReason(): void
    {
        $ids = $this->apply(3);
        $zoe = World::figure($this->a, $this->na, 'Zoe');
        $secret = $this->apply(1, 'Geheimsache', $zoe, World::office($this->a, $this->na, 'Archiv', 'Leitung', $zoe, ['application.*']))[0];
        $unknown = Codec::uuid();
        $this->officer->get('vorgaenge');
        $this->officer->submit('Gemeinsam bearbeiten', ['pick' => [...$ids, $secret, $unknown, 'kein Vorgang', "' OR 1=1"]]);
        self::assertStringContainsString('2 Vorgänge sind für dich nicht zugänglich', $this->officer->html);
        self::assertStringNotContainsString('Geheimsache', $this->officer->html);

        // Während das Formular offen ist, ändern sich zwei Vorgänge.
        $this->a->cases()->act($this->na, $ids[0], Actor::figure($this->clara), $this->clara->id, 'withdraw');
        $this->a->cases()->act($this->na, $ids[1], Actor::figure($this->milan), $this->office->id, 'ask', ['question' => 'Warum?']);
        $form = ['_form' => 'refuse|authority|' . self::TYPE . '|submitted', '_step' => Codec::uuid(), 'auswahl' => '', 'reason' => 'Nein'];
        $this->officer->post(self::BULK, $form + ['vorgaenge' => \implode(',', \array_map(static fn (string $id): string => "{$id}:1", [...$ids, $secret, $unknown]))]);
        self::assertSame(['withdrawn', 'question', 'refused', 'submitted'], \array_map($this->standing(...), [...$ids, $secret]));
        self::assertStringContainsString('Erledigt: 1 Vorgang.', $this->officer->html);
        self::assertStringContainsString('Übersprungen: 4 Vorgänge.', $this->officer->html);
        self::assertStringContainsString('Zurückgezogen', $this->officer->html);
        self::assertStringContainsString('Der Vorgang hat sich inzwischen geändert.', $this->officer->html);
        self::assertStringNotContainsString('Geheimsache', $this->officer->html);
        self::assertSame(2, \substr_count($this->officer->html, 'Unbekannter Vorgang'));
    }

    public function testBulkActionsNeedTheSameRightsAsSingleOnes(): void
    {
        $ids = $this->apply(2);
        $form = static fn (string $action, string $role): array => ['_form' => "{$action}|{$role}|" . self::TYPE . '|submitted', '_step' => Codec::uuid(), 'vorgaenge' => "{$ids[0]}:1,{$ids[1]}:1", 'auswahl' => '', 'reason' => 'x'];
        // Die Antragstellerin entscheidet nicht über ihren eigenen Antrag.
        $this->applicant->post(self::BULK, $form('refuse', 'authority'));
        self::assertStringContainsString('Übersprungen: 2 Vorgänge.', $this->applicant->html);
        $this->applicant->post(self::BULK, $form('refuse', 'applicant'));
        self::assertStringContainsString('Übersprungen: 2 Vorgänge.', $this->applicant->html);
        // Aktionen mit eigenen Angaben gehen auch von Hand gebaut nicht.
        $this->officer->post(self::BULK, $form('grant', 'authority'));
        self::assertStringContainsString('Diese Aktion braucht eigene Angaben.', $this->officer->html);
        // Wer nur lesen und nachfragen darf, lehnt nichts ab.
        $aide = World::figure($this->a, $this->na, 'Nora');
        $this->a->authority()->appoint($this->na, $this->a->authority()->createPosition($this->na, $this->office, 'Hilfe', ['application.general.ask']), $aide, Actor::system());
        $browser = new Browser($this->a, $this->na, new TestSession('konto-nora'));
        $browser->get('vorgaenge');
        self::assertStringContainsString('Antrag 1', $browser->html);
        self::assertStringNotContainsString('name="pick[]"', $browser->html);
        $browser->post(self::BULK, $form('refuse', 'authority'));
        self::assertStringContainsString('Übersprungen: 2 Vorgänge.', $browser->html);
        foreach (['', 'open|applicant|x|y', 'gibtesnicht|authority|x|y', '|||'] as $id) {
            $this->officer->post(self::BULK, ['_form' => $id] + $form('refuse', 'authority'));
            self::assertContains($this->officer->page?->status, [200, 404, 422], $id);
        }
        $guest = new Browser($this->a, $this->na, new TestSession(null));
        $guest->post(self::BULK, $form('refuse', 'authority'));
        self::assertSame(['submitted' => 2], $this->statuses($ids));
    }

    public function testEmptyAndHugeSelectionsAreRefused(): void
    {
        $this->apply(1);
        $this->officer->get('vorgaenge');
        $this->officer->submit('Gemeinsam bearbeiten');
        self::assertStringContainsString('mindestens einen Vorgang', $this->officer->html);
        $many = \array_map(static fn (): string => Codec::uuid(), \range(1, 101));
        $this->officer->post(self::BULK, ['_form' => 'auswahl', 'pick' => $many]);
        self::assertStringContainsString('höchstens 100', $this->officer->html);
        $this->officer->post(self::BULK, ['_form' => 'refuse|authority|x|y', 'vorgaenge' => \implode(',', \array_map(static fn (string $id): string => "{$id}:1", $many)), 'reason' => 'x']);
        self::assertSame(422, $this->officer->page?->status);
        $this->officer->post(self::BULK, ['_form' => 'auswahl', 'pick' => 'text']);
        self::assertStringContainsString('mindestens einen Vorgang', $this->officer->html);
        $this->officer->get(self::BULK);
        self::assertStringContainsString('Kreuze in der Liste', $this->officer->html);
    }

    public function testMixedSelectionIsSplitIntoGroups(): void
    {
        $ids = $this->apply(3);
        $this->a->cases()->act($this->na, $ids[2], Actor::figure($this->milan), $this->office->id, 'ask', ['question' => 'Warum?']);
        $this->officer->get('vorgaenge');
        $this->officer->submit('Gemeinsam bearbeiten', ['pick' => $ids]);
        self::assertStringContainsString('Deine Auswahl enthält verschiedene Arten oder Stände.', (string)$this->officer->page?->intro);
        $this->officer->submit('Antrag ablehnen (2 Vorgänge)', ['reason' => 'Nein']);
        self::assertSame(['refused', 'refused', 'question'], \array_map($this->standing(...), $ids));
    }

    /** Reicht die Zeit einer Anfrage nicht für alle, sagt die Seite das und bietet den Rest noch einmal an. */
    public function testUnfinishedCasesCanBeContinued(): void
    {
        $ids = $this->apply(3);
        $results = \array_map(static fn (string $id, string $result): array => ['id' => $id, 'title' => 'Antrag', 'result' => $result, 'reason' => ''], $ids, ['done', 'left', 'left']);
        $this->officer->session->set('gemeinsam:' . $this->na->id, ['at' => $this->w->clock->now(), 'action' => 'Antrag ablehnen', 'results' => $results, 'origin' => ['ansicht' => 'wartend']]);
        $this->officer->get(self::BULK);
        self::assertStringContainsString('Nicht mehr geschafft: 2 Vorgänge. Sie sind unverändert.', $this->officer->html);
        $this->officer->submit('Mit den übrigen weitermachen', ['pick' => \array_slice($ids, 1)]);
        $this->officer->submit('Antrag ablehnen (2 Vorgänge)', ['reason' => 'Nein']);
        self::assertSame(['submitted', 'refused', 'refused'], \array_map($this->standing(...), $ids));
        $this->w->clock->advance(3700);
        $this->officer->get(self::BULK);
        self::assertStringNotContainsString('Erledigt:', $this->officer->html, 'Alte Ergebnisse verschwinden.');
    }

    public function testStepsAtAPartnerAreReportedAsSent(): void
    {
        $b = $this->w->node('sorben.example');
        $sb = $this->w->state('', 'Sorben', $b);
        $this->w->connect($this->a, $this->na, $b, $sb);
        $office = World::office($b, $sb, 'Visastelle', 'Leitung', World::figure($b, $sb, 'Olga'), ['visa.application.*']);
        $target = $this->a->entities()->resolve($office->address)->id;
        $ids = [];
        foreach (['Urlaub', 'Arbeit'] as $purpose) {
            $ids[] = $this->a->cases()->open($this->na, Actor::figure($this->clara), 'visa.application', $this->clara->id, ['authority' => [$target]], ['purpose' => $purpose, 'arrival' => '2027-01-10'])->id;
        }
        $this->w->run();
        $this->w->network->down['sorben.example'] = true;
        $this->applicant->get('vorgaenge');
        $this->applicant->submit('Gemeinsam bearbeiten', ['pick' => $ids]);
        $this->applicant->submit('Antrag zurückziehen (2 Vorgänge)');
        self::assertStringContainsString('Wird übermittelt: 2 Vorgänge.', $this->applicant->html);
        self::assertStringNotContainsString('Erledigt:', $this->applicant->html);
        $this->w->network->down = [];
        $this->w->run(3, 600);
        self::assertSame(['withdrawn' => 2], $this->statuses($ids));
    }

    // Zähler und lange Listen

    /** Vervielfältigt einen Vorgang in der Datenbank. Tausend echte wären für einen Test zu langsam. */
    private function multiply(string $id, int $times): void
    {
        $db = $this->a->db;
        $case = $db->one('SELECT * FROM {case} WHERE id = ?', [$id]);
        $parties = $db->all('SELECT * FROM {case_party} WHERE case_id = ?', [$id]);
        $db->transaction(static function () use ($db, $case, $parties, $times): void {
            for ($i = 0; $i < $times; $i++) {
                $copy = Codec::uuid();
                $db->insert('case', ['id' => $copy, 'title' => "Kopie {$i}"] + $case);
                foreach ($parties as $party) {
                    $db->insert('case_party', ['case_id' => $copy] + \array_diff_key($party, ['id' => 1]));
                }
            }
        });
    }

    public function testMoreThanFiveHundredCasesAreCountedRight(): void
    {
        $this->multiply($this->apply(1)[0], 611);
        $this->officer->get('vorgaenge', ['ansicht' => 'wartend']);
        $menu = \array_column(\array_merge(...\array_column($this->a->ui()->menu($this->officer->page->context), 'items')), 'count', 'key');
        self::assertSame(612, $menu['vorgaenge']);
        self::assertStringContainsString('<span class="mu-count">612</span>', $this->officer->html);
        self::assertStringContainsString('1 bis 30 von 612 Vorgängen', $this->officer->html);
        self::assertStringContainsString('Seite 1 von 21', $this->officer->html);
        $this->officer->get('vorgaenge', ['seite' => '21']);
        self::assertStringContainsString('601 bis 612 von 612 Vorgängen', $this->officer->html);
        $this->officer->get('vorgaenge', ['seite' => '9999']);
        self::assertStringContainsString('Seite 21 von 21', $this->officer->html);

        $group = self::TYPE . '|submitted';
        $this->officer->get('vorgaenge', ['art' => $group]);
        self::assertSame(100, \substr_count($this->officer->html, 'name="pick[]"'), 'Eine Gruppe zeigt so viele, wie gemeinsam gehen.');
        $this->officer->get('vorgaenge', ['art' => $group, 'suche' => 'kopie 60']);
        self::assertSame(11, \substr_count($this->officer->html, 'name="pick[]"'));
        $this->officer->get('vorgaenge', ['art' => 'gibt|es nicht']);
        self::assertStringContainsString('von 612 Vorgängen', $this->officer->html);

        $rule = $this->rule();
        self::assertStringContainsString('Auch auf 612 wartende Vorgänge anwenden', $this->officer->html);
        self::assertNotSame('', $rule);
    }

    /** Bei gemeinsamen Schritten wartet ein Vorgang nur auf die, die noch nicht zugestimmt haben. */
    public function testJointStepsWaitOnlyForThoseWhoAreMissing(): void
    {
        $id = $this->a->cases()->open($this->na, Actor::figure($this->clara), 'document', $this->clara->id, ['participant' => [$this->milan->id]], ['name' => 'Satzung', 'text' => 'Paragraf 1'])->id;
        $this->a->cases()->act($this->na, $id, Actor::figure($this->clara), $this->clara->id, 'submit');
        $waiting = function (Browser $browser): int {
            $browser->get('vorgaenge', ['ansicht' => 'wartend']);

            return \substr_count($browser->html, 'mu-row-link');
        };
        self::assertSame(1, $waiting($this->officer));
        $this->a->cases()->act($this->na, $id, Actor::figure($this->milan), $this->milan->id, 'sign');
        self::assertSame(0, $waiting($this->officer));
        self::assertSame(1, $waiting($this->applicant));
    }

    public function testListsShowOnlyWhatOneMayRead(): void
    {
        $zoe = World::figure($this->a, $this->na, 'Zoe');
        $this->apply(1, 'Geheimsache', $zoe, World::office($this->a, $this->na, 'Archiv', 'Leitung', $zoe, ['application.*']));
        $this->apply(1);
        // Ein Amt ohne Befugnis für Anträge sieht die Akten seiner Behörde nicht.
        $this->a->authority()->appoint($this->na, $this->a->authority()->createPosition($this->na, $this->office, 'Poststelle', ['mail.send']), World::figure($this->a, $this->na, 'Nora'), Actor::system());
        foreach (['konto-milan' => ['Antrag 1'], 'konto-zoe' => ['Geheimsache 1'], 'konto-nora' => []] as $account => $expected) {
            foreach (['offen', 'wartend', 'staat', 'angehalten', 'quatsch'] as $view) {
                $browser = new Browser($this->a, $this->na, new TestSession($account));
                $browser->get('vorgaenge', ['ansicht' => $view]);
                self::assertSame(200, $browser->page?->status);
                foreach (['Antrag 1', 'Geheimsache 1'] as $title) {
                    self::assertSame($view !== 'angehalten' && \in_array($title, $expected, true), \str_contains($browser->html, $title), "{$account} {$view} {$title}");
                }
            }
        }
    }

    public function testLongListsAskTheDatabaseOnlyAFewTimes(): void
    {
        World::$wrap = static fn (Connection $db): Connection => new CountingConnection($db);
        $this->setUp();
        $master = new Browser($this->a, $this->na, new TestSession('konto-milan', gameMaster: true, operator: true));
        $measure = static function () use ($master): array {
            $counts = [];
            foreach (['offen', 'wartend', 'erledigt', 'staat'] as $view) {
                $master->get('vorgaenge', ['ansicht' => $view]);
                CountingConnection::$count = 0;
                $master->get('vorgaenge', ['ansicht' => $view]);
                $counts[$view] = CountingConnection::$count;
            }

            return $counts;
        };
        $this->apply(3);
        $few = $measure();
        for ($i = 0; $i < 25; $i++) {
            $this->apply(1, "Antrag {$i}", World::figure($this->a, $this->na, "Person {$i}"));
        }
        foreach ($measure() as $view => $many) {
            self::assertLessThanOrEqual($few[$view] + 3, $many, $view);
            self::assertLessThan(40, $many, $view);
        }
    }
}
