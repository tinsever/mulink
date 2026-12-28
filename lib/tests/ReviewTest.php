<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Tests\Attacks\AttackCase;
use MuLink\Tests\Support\World;

/** Beiträge von Figuren und Firmen warten auf die Freigabe, wenn der Staat das möchte. */
final class ReviewTest extends AttackCase
{
    private World $w;
    private Node $node;
    private State $state;
    private Entity $mallory;
    private string $token;

    protected function setUp(): void
    {
        [$this->w, $this->node, $this->state] = $this->two();
        $this->mallory = World::figure($this->node, $this->state, 'Mallory');
        $this->token = $this->node->apps()->create($this->state, $this->mallory, 'Bot', ['*'], ['*'])['token'];
    }

    private function require(bool $on): void
    {
        $operator = self::visitor($this->node, $this->state, 'konto-chef', true);
        $operator->get('nachrichten/einstellungen');
        $operator->submit('Speichern', ['review' => $on ? '1' : '']);
        self::assertSame($on, $this->node->bulletin()->settings($this->state)['review']);
    }

    /** @param array<string, mixed> $more @return array{int, array<string, mixed>} */
    private function post(string $title, array $more = []): array
    {
        return self::call($this->node, $this->state, $this->token, 'events', $more + ['topic' => 'news.article', 'title' => $title]);
    }

    /** @return list<string> */
    private function news(): array
    {
        return \array_column($this->node->events()->list($this->state, ['own' => true]), 'title');
    }

    public function testNothingWaitsUnlessTheStateWantsIt(): void
    {
        self::assertSame('published', $this->post('Frei')[1]['status']);
        $this->require(true);
        self::assertSame('review', $this->post('Wartet')[1]['status']);
        $office = $this->node->entities()->create($this->state, 'institution', 'Presseamt');
        $this->node->authority()->appoint($this->state, $this->node->authority()->createPosition($this->state, $office, 'Sprecherin', ['events.publish']), $this->mallory, Actor::system());
        self::assertSame('published', $this->post('Vom Amt', ['source' => $office->id])[1]['status']);
        self::assertSame('review', $this->post('Privat')[1]['status'], 'Ein Amt bei einer Behörde befreit die eigenen Beiträge nicht.');
        $this->require(false);
        self::assertSame('published', $this->post('Wieder frei')[1]['status']);
        self::assertEqualsCanonicalizing(['Frei', 'Vom Amt', 'Wieder frei'], $this->news());
    }

    public function testAnOperatorReleasesAndRejects(): void
    {
        $this->require(true);
        $player = self::visitor($this->node, $this->state, 'konto-mallory');
        $player->get('nachrichten/neu');
        $page = $player->submit('Veröffentlichen', ['topic' => 'news.article', 'title' => 'Mein Reisebericht', 'summary' => 'Es war schön.', 'visibility' => 'public']);
        self::assertStringContainsString('eingereicht', $page);
        $id = Codec::uuid();
        $first = $this->post('Werbung', ['id' => $id, 'data' => ['leer' => new \stdClass()]]);
        self::assertSame($first[1], $this->post('Werbung', ['id' => $id])[1], 'Eine Wiederholung reicht nichts doppelt ein.');
        self::assertSame([], $this->news());
        self::assertStringNotContainsString('Reisebericht', self::visitor($this->node, $this->state, null)->get('nachrichten'));

        $operator = self::visitor($this->node, $this->state, 'konto-chef', true);
        $list = $operator->get('nachrichten/entwuerfe');
        self::assertStringContainsString('Mein Reisebericht', $list);
        $waiting = \array_column($this->node->bulletin()->waiting($this->state), 'id', 'title');
        $operator->get('nachrichten/freigabe/' . $waiting['Mein Reisebericht']);
        $operator->submit('Freigeben');
        $operator->get('nachrichten/freigabe/' . $waiting['Werbung']);
        $operator->submit('Ablehnen', ['reason' => 'Keine Werbung']);
        self::assertSame(['Mein Reisebericht'], $this->news());
        $event = $this->node->events()->find($this->state, ['own' => true]);
        self::assertSame($this->mallory->id, $event['source']['id'], 'Es spricht der Verfasser, nicht der Betreiber.');
        self::assertArrayNotHasKey('actor', $event['source']);
        self::assertSame('discarded', $this->post('Werbung', ['id' => $id])[1]['status']);
        $told = \implode(' ', \array_column($this->node->notifications()->list('konto-mallory'), 'body'));
        self::assertStringContainsString('Keine Werbung', $told);
        self::assertStringContainsString('Mein Reisebericht', $told);
    }

    public function testPlayersCannotReleaseThemselvesOrFloodTheOperator(): void
    {
        $this->require(true);
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(201, $this->post("Beitrag {$i}")[0]);
        }
        $company = $this->node->entities()->create($this->state, 'company', 'Briefkasten');
        $this->node->authority()->appoint($this->state, $this->node->authority()->createPosition($this->state, $company, 'Inhaberin', ['*']), $this->mallory, Actor::system());
        self::assertGreaterThanOrEqual(400, $this->post('Noch einer', ['source' => $company->id])[0]);
        $id = $this->node->bulletin()->waiting($this->state)[0]['id'];
        self::assertGreaterThanOrEqual(400, self::call($this->node, $this->state, $this->token, "drafts/{$id}/publish", [])[0]);
        self::assertStringNotContainsString('Beitrag 0', (string)\json_encode(self::call($this->node, $this->state, $this->token, 'drafts')[1]));
        $player = self::visitor($this->node, $this->state, 'konto-mallory');
        try {
            self::assertStringNotContainsString('Freigeben', $player->get('nachrichten/freigabe/' . $id));
        } catch (\RuntimeException) {
        }
        self::assertSame([], $this->news());
        $this->w->clock->advance(15 * 86400);
        $this->w->run();
        self::assertSame(0, $this->node->bulletin()->countWaiting($this->state), 'Was niemand ansieht, verfällt.');
    }

    /** Wer sein Amt bei der Firma verloren hat, spricht auch später nicht mehr für sie. */
    public function testReleaseChecksTheAuthorAgain(): void
    {
        $this->require(true);
        $company = $this->node->entities()->create($this->state, 'company', 'Zeitung');
        $mandate = $this->node->authority()->appoint($this->state, $this->node->authority()->createPosition($this->state, $company, 'Redaktion', ['events.publish']), $this->mallory, Actor::system());
        $id = $this->post('Rache', ['source' => $company->id])[1]['id'];
        $this->node->authority()->end($this->state, $mandate, Actor::system());
        try {
            $this->node->bulletin()->release($this->state, $id);
            self::fail('Die Zeitung hat Mallory entlassen.');
        } catch (\MuLink\Support\UserError) {
        }
        self::assertSame([], $this->news());
        self::assertSame('review', $this->node->bulletin()->statusOf($this->state, $id));
    }

    public function testFeedsOfPlayersWaitToo(): void
    {
        $this->require(true);
        $paper = $this->node->entities()->create($this->state, 'company', 'Morgenpost');
        $text = ['title' => 'Aus dem Feed', 'summary' => '', 'body' => ''];
        self::assertTrue($this->node->bulletin()->submit($this->state, $paper, '1', 'a', $this->w->clock->now(), $text, [], 5));
        self::assertSame([], $this->news());
        $this->node->bulletin()->release($this->state, $this->node->bulletin()->waiting($this->state)[0]['id']);
        self::assertSame(['Aus dem Feed'], $this->news());
    }
}
