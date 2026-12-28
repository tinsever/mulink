<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Cases\CaseFile;
use MuLink\Events\Bulletin;
use MuLink\Events\Story;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Storage\Backup;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Landesnachrichten entstehen von selbst, aber nie zweimal, nie an den Befugten vorbei und nie aus vertraulichen Vorgängen. */
final class BulletinTest extends TestCase
{
    private const DAY = 86400;

    private World $w;

    private Node $node;

    private State $state;

    private Node $other;

    private State $partner;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->node = $this->w->node('navaria.example');
        $this->state = $this->w->state('', 'Navaria', $this->node);
        $this->other = $this->w->node('sorben.example');
        $this->partner = $this->w->state('', 'Sorben', $this->other);
        $this->w->connect($this->node, $this->state, $this->other, $this->partner);
    }

    private function browser(?string $account, bool $gameMaster = false, ?Node $node = null): Browser
    {
        return $node === $this->other ? new Browser($this->other, $this->partner, new TestSession($account, false, $gameMaster)) : new Browser($this->node, $this->state, new TestSession($account, false, $gameMaster));
    }

    private function wait(int $seconds = 900): void
    {
        $this->w->run(1, $seconds);
        $this->w->run(1);
    }

    private function mode(string $occasion, string $mode, int $limit = Bulletin::LIMIT, string $visibility = 'public', ?Node $node = null): void
    {
        ($node ?? $this->node)->bulletin()->save($node === $this->other ? $this->partner : $this->state, [$occasion => $mode], $limit, $visibility);
    }

    /** @return list<string> */
    private function drafts(): array
    {
        return \array_column($this->node->bulletin()->drafts($this->state), 'title');
    }

    /** @return list<array<string, mixed>> */
    private function news(string $topic = '*', ?Node $node = null): array
    {
        $events = $node === $this->other ? $this->other->events()->each($this->partner, ['topic' => $topic]) : $this->node->events()->each($this->state, ['topic' => $topic]);

        return \iterator_to_array($events, false);
    }

    private static function text(string $html): string
    {
        return \html_entity_decode(\trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $html)))));
    }

    /** Vertrag zwischen beiden Staaten, auf beiden Seiten in Kraft. @return array{CaseFile, Entity, Entity} */
    private function treaty(string $name = 'Geheimer Seevertrag'): array
    {
        $clara = World::figure($this->node, $this->state, 'Clara');
        $milan = World::figure($this->other, $this->partner, 'Milan');
        foreach ([[$this->node, $this->state, $clara], [$this->other, $this->partner, $milan]] as [$node, $state, $figure]) {
            $position = $node->authority()->createPosition($state, $node->entities()->local($state->entityId()), 'Außenministerium', ['*']);
            $node->authority()->appoint($state, $position, $figure, Actor::system());
        }
        $this->mode('offices', 'off');
        $case = $this->node->cases()->open($this->state, Actor::figure($clara), 'treaty', $this->state->entityId(), ['party' => [$this->partner->entityId()]], ['name' => $name, 'text' => 'Beide Seiten fischen friedlich.']);
        foreach (['agree', 'sign', 'ratify'] as $action) {
            $this->node->cases()->act($this->state, $case->id, Actor::figure($clara), $this->state->entityId(), $action);
            $this->w->run();
            $this->other->cases()->act($this->partner, $case->id, Actor::figure($milan), $this->partner->entityId(), $action);
            $this->w->run();
        }
        $case = $this->node->cases()->get($this->state, $case->id);
        self::assertSame('in_force', $case->status);

        return [$case, $clara, $milan];
    }

    /** @param array<string, mixed> $data */
    private function partnerSays(string $title, array $data, string $visibility = 'public', string $topic = 'news.announcement'): string
    {
        $id = $this->other->events()->publish($this->partner, Actor::system(), $this->other->entities()->local($this->partner->entityId()), $topic, $title, '', $data, ['visibility' => $visibility]);
        $this->w->run();

        return $id;
    }

    public function testAnAppointmentWaitsAsADraftUntilSomeoneDecides(): void
    {
        $clara = World::figure($this->node, $this->state, 'Clara');
        $port = World::office($this->node, $this->state, 'Hafenamt', 'Leitung', $clara, ['visa.application.*']);
        $this->wait();
        self::assertCount(1, $this->drafts());
        self::assertSame([], $this->news(), 'Voreinstellung: Nichts erscheint von selbst.');

        $master = $this->browser('konto-spielleitung', true);
        self::assertStringContainsString('Entwürfe (1)', self::text($master->get('nachrichten')));
        $master->follow('#^nachrichten/entwuerfe$#');
        self::assertStringContainsString('Ernennungen', self::text($master->html));
        $master->follow('#^nachrichten/entwuerfe/.#');
        self::assertContains('adressbuch/' . $port->id, $master->links());
        $master->submit('Speichern', ['title' => 'Clara leitet den Hafen', 'visibility' => 'partners']);
        self::assertSame(['Clara leitet den Hafen'], $this->drafts());
        self::assertSame([], $this->news());
        $master->submit('Veröffentlichen', ['summary' => 'Sie tritt das Amt heute an.', 'visibility' => 'public']);
        self::assertStringContainsString('Clara leitet den Hafen', self::text($master->html));
        self::assertContains('adressbuch/' . $port->id, $master->links());
        self::assertSame([], $this->drafts());

        $this->wait();
        $event = $this->news('state.office')[0];
        self::assertSame(['Clara leitet den Hafen', 'Sie tritt das Amt heute an.', 'public'], [$event['title'], $event['summary'], $event['visibility']]);
        self::assertSame($clara->id, $event['data']['holder']['id']);
        self::assertSame(['Clara leitet den Hafen'], \array_column($this->news('*', $this->other), 'title'));
        self::assertCount(1, $this->news());

        // Ein verworfener Entwurf kommt nicht wieder.
        World::office($this->node, $this->state, 'Passamt', 'Leitung', $clara, ['passport.application.*']);
        $this->wait();
        $master->get('nachrichten/entwuerfe');
        $master->follow('#^nachrichten/entwuerfe/.#');
        $master->submit('Verwerfen');
        $this->wait();
        self::assertSame([], $this->drafts());
        self::assertCount(1, $this->news());
    }

    public function testOnlyThoseWhoSpeakForTheStateSeeDrafts(): void
    {
        $clara = World::figure($this->node, $this->state, 'Clara');
        World::figure($this->node, $this->state, 'Nora');
        $press = World::office($this->node, $this->state, 'Pressestelle', 'Leitung', $clara, ['events.publish']);
        $this->wait();
        $id = $this->node->bulletin()->drafts($this->state)[0]['id'];
        $title = $this->drafts()[0];
        $list = 'nachrichten/entwuerfe';
        // Clara spricht nur für die Pressestelle, nicht für den Staat. Gäste und Unbeteiligte sehen erst recht nichts.
        foreach (['konto-clara', 'konto-nora'] as $account) {
            $browser = $this->browser($account);
            foreach ([$list, "{$list}/{$id}", 'nachrichten/einstellungen'] as $route) {
                $browser->get($route);
                self::assertSame(403, $browser->page?->status, "{$account}: {$route}");
                self::assertStringNotContainsString($title, self::text($browser->html));
            }
            $browser->post("{$list}/{$id}", ['tun' => 'veroeffentlichen', 'title' => 'x', 'summary' => '', 'body' => '', 'visibility' => 'public']);
            $browser->post($list, []);
            $browser->post('nachrichten/einstellungen', ['mode_offices' => 'now', 'limit' => '5', 'visibility' => 'public']);
            foreach (['nachrichten', "nachrichten/{$id}", ''] as $route) {
                self::assertStringNotContainsString($title, self::text($browser->get($route)));
                self::assertStringNotContainsString('Entwürfe', self::text($browser->html));
            }
        }
        $guest = $this->browser(null);
        $guest->get("{$list}/{$id}");
        self::assertStringNotContainsString($title, self::text($guest->html));
        self::assertSame([$title], $this->drafts());
        self::assertSame([], $this->news());
        self::assertSame('draft', $this->node->bulletin()->settings($this->state)['modes']['offices']);

        // Darf die Pressestelle für den Staat handeln, gehören die Entwürfe zu ihren Aufgaben.
        $this->node->db->update('entity', ['acts_for_state' => true], ['id' => $press->id]);
        $this->node->entities()->forget();
        $browser = $this->browser('konto-clara');
        $browser->get("{$list}/{$id}");
        $browser->submit('Veröffentlichen');
        self::assertSame('Clara', $this->news()[0]['source']['actor']['name']);
    }

    public function testModesLimitAndExpiry(): void
    {
        $clara = World::figure($this->node, $this->state, 'Clara');
        $master = $this->browser('konto-spielleitung', true);
        $master->get('nachrichten/einstellungen');
        $master->submit('Speichern', ['mode_offices' => 'now', 'limit' => '2', 'visibility' => 'partners']);
        self::assertStringContainsString('Gespeichert', self::text($master->html));
        foreach (['Hafenamt', 'Passamt', 'Zollamt'] as $name) {
            World::office($this->node, $this->state, $name, 'Leitung', $clara, ['mail.send']);
        }
        $this->wait();
        self::assertCount(2, $this->news(), 'Mehr als zwei am Tag erscheinen nicht von selbst.');
        self::assertSame(['partners'], \array_values(\array_unique(\array_column($this->news(), 'visibility'))));
        self::assertTrue($this->news()[0]['source']['actor']['automated']);
        self::assertCount(1, $this->drafts());
        $this->wait(self::DAY + 1);
        self::assertCount(2, $this->news(), 'Was einmal Entwurf ist, bleibt es.');

        // Was geschieht, während der Anlass aus ist, wird auch später nicht gemeldet.
        $this->mode('offices', 'off');
        World::office($this->node, $this->state, 'Forstamt', 'Leitung', $clara, ['mail.send']);
        $this->wait();
        $this->mode('offices', 'now', 2);
        $this->wait();
        self::assertCount(2, $this->news());
        self::assertCount(1, $this->drafts());

        // Der Lagebericht erinnert an den Entwurf, nach zwei Wochen verfällt er.
        self::assertContains('news.drafts', \array_map(static fn ($a): string => $a->id, $this->node->alerts()->all($this->state)));
        $id = $this->node->bulletin()->drafts($this->state)[0]['id'];
        $this->wait(Bulletin::EXPIRES * self::DAY);
        self::assertSame([], $this->drafts());
        $master->get('nachrichten/entwuerfe/' . $id);
        self::assertSame(404, $master->page?->status);
        self::assertCount(2, $this->news());

        $master->get('nachrichten/einstellungen');
        $master->submit('Speichern', ['limit' => '51']);
        self::assertStringContainsString('Möglich sind 0 bis 50', self::text($master->html));
    }

    public function testNothingAppearsTwiceNotEvenAfterRestoringABackup(): void
    {
        $this->mode('offices', 'now');
        $clara = World::figure($this->node, $this->state, 'Clara');
        World::office($this->node, $this->state, 'Hafenamt', 'Leitung', $clara, ['mail.send']);
        $backup = $this->node->backup()->export('Ein langes Kennwort 123');
        $this->wait();
        $first = $this->news();
        self::assertCount(1, $first);

        // Ein zweiter Lauf zur selben Zeit findet die Meldung schon vor.
        $this->node->settings->set($this->state->id, 'bulletin_at', 0);
        $this->node->run();
        self::assertCount(1, $this->news());

        // Die Sicherung kennt die Meldung nicht. Der nächste Lauf gibt ihr dieselbe Kennung, beim Partner bleibt es bei einer.
        $this->node->backup()->restore(Backup::read($backup, 'Ein langes Kennwort 123'));
        self::assertSame([], $this->news());
        $this->wait();
        self::assertSame([$first[0]['event_id'], $first[0]['title']], [$this->news()[0]['event_id'], $this->news()[0]['title']]);
        self::assertCount(1, $this->news('*', $this->other));
    }

    public function testHiddenFiguresAndRenewedTermsAreNoNews(): void
    {
        $clara = World::figure($this->node, $this->state, 'Clara');
        $spy = $this->node->entities()->create($this->state, 'person', 'Schatten', null, [], false, 'konto-schatten');
        World::office($this->node, $this->state, 'Hafenamt', 'Leitung', $spy, ['mail.send']);
        $company = $this->node->entities()->create($this->state, 'company', 'Werft');
        $this->node->authority()->appoint($this->state, $this->node->authority()->createPosition($this->state, $company, 'Geschäftsführung', ['*']), $clara, Actor::system());
        $office = $this->node->entities()->create($this->state, 'institution', 'Passamt');
        $position = $this->node->authority()->createPosition($this->state, $office, 'Leitung', ['mail.send']);
        $this->node->authority()->appoint($this->state, $position, $clara, Actor::system());
        $this->wait();
        self::assertCount(1, $this->drafts());
        self::assertStringNotContainsString('Schatten', \implode(' ', $this->drafts()));

        $this->wait(5 * self::DAY);
        $mandate = $this->node->authority()->appoint($this->state, $position, $clara, Actor::system(), $this->w->clock->now() + 30 * self::DAY);
        $this->wait();
        self::assertSame([], $this->drafts(), 'Das verlängerte Amt ist keine Nachricht, und der alte Entwurf trifft nicht mehr zu.');
        $this->node->authority()->end($this->state, $mandate, Actor::system());
        $this->wait();
        self::assertSame([], $this->drafts());
    }

    public function testATreatyStaysConfidentialUntilAPartySpeaks(): void
    {
        $this->mode('treaties', 'now');
        [$case] = $this->treaty();
        $this->wait();
        self::assertSame([[], []], [$this->drafts(), $this->news()], 'Ein Vertrag in Kraft ist noch kein öffentlicher Vertrag.');

        // Nichts davon genügt: nur für Partner, von einer Zeitung, zu einem anderen Stand, ohne den Vorgang zu nennen.
        $this->partnerSays('Ein Vertrag mit Navaria', ['case' => $case->id], 'partners');
        $paper = $this->other->entities()->create($this->partner, 'company', 'Sorbenblatt');
        $this->other->events()->publish($this->partner, Actor::system(), $paper, 'news.article', 'Geheimer Seevertrag enthüllt', '', ['case' => $case->id]);
        $this->partnerSays('Ein Vertrag endet', ['case' => $case->id, 'status' => 'terminated']);
        $this->partnerSays('Geheimer Seevertrag', []);
        $this->wait();
        self::assertSame([], $this->drafts());
        self::assertCount(0, \array_filter($this->news(), static fn (array $e): bool => (bool)$e['own']));

        // Sorben nennt den Vertrag, aber nicht seinen Namen. Dann nennt ihn die Meldung auch nicht.
        $this->mode('treaties', 'draft');
        $id = $this->partnerSays('Neue Zusammenarbeit auf See', ['case' => $case->id]);
        $this->wait();
        $draft = $this->node->bulletin()->draft($this->state, $this->node->bulletin()->drafts($this->state)[0]['id']);
        self::assertStringContainsString('Sorben', $draft['title'] . $draft['summary']);
        self::assertStringNotContainsString('Seevertrag', $draft['title'] . $draft['summary'] . $draft['body'] . \MuLink\Support\Codec::json($draft['data']));

        // Zieht Sorben die Bekanntmachung zurück, ist auch der Entwurf hinfällig.
        $this->other->events()->withdraw($this->partner, Actor::system(), $id);
        $this->w->run();
        $master = $this->browser('konto-spielleitung', true);
        $master->get('nachrichten/entwuerfe/' . $draft['id']);
        $master->submit('Veröffentlichen');
        self::assertStringContainsString('trifft nicht mehr zu', self::text($master->html));
        $this->wait();
        self::assertSame([], $this->drafts());
        self::assertCount(0, \array_filter($this->news(), static fn (array $e): bool => (bool)$e['own']));
    }

    public function testAPersonAnnouncesATreatyAndTheOtherSideFollows(): void
    {
        [$case, , $milan] = $this->treaty('Seevertrag');
        World::figure($this->node, $this->state, 'Nora');
        $browser = $this->browser('konto-nora');
        $browser->get('nachrichten/vertrag/' . $case->id);
        self::assertSame(404, $browser->page?->status);
        self::assertStringNotContainsString('Seevertrag', self::text($browser->html));

        $clara = $this->browser('konto-clara');
        $clara->get('vorgaenge/' . $case->id);
        $clara->follow('#^nachrichten/vertrag/#');
        self::assertStringContainsString('Seevertrag', $clara->html);
        $clara->submit('Veröffentlichen', ['title' => 'Seevertrag mit Sorben gilt']);
        self::assertContains('vorgaenge/' . $case->id, $clara->links());
        self::assertNotContains('nachrichten/vertrag/' . $case->id, [$clara->get('vorgaenge/' . $case->id), ...$clara->links()]);

        // Wer den Vertrag nicht lesen darf, bekommt keinen Verweis darauf.
        $event = $this->news('diplomacy.treaty')[0];
        self::assertStringContainsString('Seevertrag mit Sorben gilt', self::text($browser->get('nachrichten/' . $event['id'])));
        self::assertNotContains('vorgaenge/' . $case->id, $browser->links());
        $guest = $this->browser(null);
        $guest->get('nachrichten/' . $event['id']);
        self::assertNotContains('vorgaenge/' . $case->id, $guest->links());

        // Jetzt ist der Vertrag öffentlich, also darf auch Sorben ihn melden.
        $this->mode('treaties', 'now', node: $this->other);
        $this->wait();
        $theirs = \array_values(\array_filter($this->news('diplomacy.treaty', $this->other), static fn (array $e): bool => (bool)$e['own']));
        self::assertCount(1, $theirs);
        self::assertStringContainsString('Navaria', $theirs[0]['title'] . $theirs[0]['summary']);
        self::assertStringContainsString('Seevertrag', $theirs[0]['title'] . $theirs[0]['summary']);
        $this->wait();
        self::assertCount(2, $this->news('diplomacy.treaty'));
        self::assertSame([], $this->drafts());

        // Das Ende ist eine eigene Nachricht, die Begründung bleibt in der Akte.
        $this->other->cases()->act($this->partner, $case->id, Actor::figure($milan), $this->partner->entityId(), 'terminate', ['reason' => 'Streit um Fisch']);
        $this->w->run();
        $this->wait();
        self::assertCount(2, $this->news('diplomacy.treaty'));
        $clara->get('nachrichten/vertrag/' . $case->id);
        $clara->submit('Veröffentlichen');
        $this->wait();
        $ends = \array_filter($this->news('diplomacy.treaty'), static fn (array $e): bool => $e['data']['status'] === 'terminated');
        self::assertCount(2, $ends);
        self::assertStringNotContainsString('Fisch', \implode(' ', \array_merge(\array_column($ends, 'title'), \array_column($ends, 'summary'), \array_column($ends, 'body'))));
    }

    public function testTextsAreStableAndNamesStayText(): void
    {
        $variants = [['{name} eins', '{name}'], ['{name} zwei', '{name}'], ['{name} drei', '{name}', '{datum}']];
        $story = new Story('a', 0, $variants, ['name' => '{datum}', 'datum' => '1. Mai']);
        self::assertSame('{datum}', $story->text()['summary'], 'Ein Platzhalter in einem Namen wird nicht ersetzt.');
        self::assertSame($story->text(), (new Story('a', 5, $variants, ['name' => '{datum}', 'datum' => '1. Mai']))->text());
        $titles = \array_map(static fn (int $i): string => (new Story("k{$i}", 0, $variants))->text()['title'], \range(1, 40));
        self::assertCount(3, \array_unique($titles));
        self::assertSame(['Brot', 'Brot und Milch', 'Brot, Milch und Fisch', 'Brot, Milch, Fisch und 2 weitere Waren'], \array_map(static fn (int $n): string => Bulletin::listing(\array_slice(['Brot', 'Milch', 'Fisch', 'Holz', 'Salz'], 0, $n), 'weitere Waren'), [1, 2, 3, 5]));
    }
}
