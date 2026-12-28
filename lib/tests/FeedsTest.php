<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Eigene Feeds zeigen nur Öffentliches, fremde Feeds werden zu Nachrichten, jeder Beitrag nur einmal. */
final class FeedsTest extends TestCase
{
    private const URL = 'https://bote.example/feed';

    private World $w;

    private Node $node;

    private State $state;

    private Entity $paper;

    private Entity $clara;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->node = $this->w->node('navaria.example');
        $this->state = $this->w->state('', 'Navaria', $this->node);
        $this->paper = $this->node->entities()->create($this->state, 'organization', 'Der Bote');
        $this->clara = World::figure($this->node, $this->state, 'Clara');
        $position = $this->node->authority()->createPosition($this->state, $this->paper, 'Redaktion', ['events.publish']);
        $this->node->authority()->appoint($this->state, $position, $this->clara, Actor::system());
    }

    private function browser(?string $account, bool $gameMaster = false): Browser
    {
        return new Browser($this->node, $this->state, new TestSession($account, false, $gameMaster));
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $data */
    private function publish(string $title, array $options = [], string $topic = 'news.article', ?Entity $source = null, array $data = [], string $summary = 'Kurz'): string
    {
        return $this->node->events()->publish($this->state, Actor::system(), $source ?? $this->node->entities()->local($this->state->entityId()), $topic, $title, $summary, $data, $options);
    }

    /** @param array<string, string> $query @param array<string, string> $headers */
    private function feed(array $query = [], array $headers = []): Response
    {
        return $this->node->endpoint()->handle($this->state, 'feed', new Request('GET', '/', $query, headers: $headers, clientIp: '192.0.2.9'));
    }

    /** Liest beide Formate mit einem echten XML-Parser. @param array<string, string> $query @return list<array<string, string>> */
    private function entries(array $query = []): array
    {
        $rss = $this->feed($query + ['format' => 'rss']);
        self::assertSame(200, $rss->status, $rss->body);
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($rss->body));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('content', 'http://purl.org/rss/1.0/modules/content/');
        $found = [];
        foreach ($xpath->query('/rss/channel/item') as $item) {
            $found[] = ['title' => $xpath->evaluate('string(title)', $item), 'link' => $xpath->evaluate('string(link)', $item), 'id' => $xpath->evaluate('string(guid)', $item), 'at' => (string)\strtotime($xpath->evaluate('string(pubDate)', $item)), 'text' => $xpath->evaluate('string(content:encoded)', $item)];
        }
        $atom = $this->feed($query + ['format' => 'atom']);
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($atom->body));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('a', 'http://www.w3.org/2005/Atom');
        $same = [];
        foreach ($xpath->query('/a:feed/a:entry') as $item) {
            $same[] = ['title' => $xpath->evaluate('string(a:title)', $item), 'link' => $xpath->evaluate('string(a:link/@href)', $item), 'id' => $xpath->evaluate('string(a:id)', $item), 'at' => (string)\strtotime($xpath->evaluate('string(a:published)', $item)), 'text' => $xpath->evaluate('string(a:content)', $item)];
        }
        self::assertSame($found, $same);

        return $found;
    }

    /** @param array<string, string> $query @return list<string> */
    private function titles(array $query = []): array
    {
        return \array_column($this->entries($query), 'title');
    }

    public function testTheFeedShowsPublicNewsOnly(): void
    {
        $before = $this->w->clock->now();
        $id = $this->publish('Ernte <b>gut</b> & "reich" ]]>' . "\u{0001}", ['body' => "Absatz mit **Druck**.\n\n- Rüben & Kohl\n- <script>alert(1)</script>"]);
        $this->publish('Nur Partner', ['visibility' => 'partners']);
        $this->publish('Nur intern', ['visibility' => 'internal']);
        $this->publish('Kurs', topic: 'exchange.prices');
        $gone = $this->publish('Irrtum');
        $this->node->events()->withdraw($this->state, Actor::system(), $gone);

        $entries = $this->entries();
        self::assertSame(['Zurückgezogen: Irrtum', 'Ernte <b>gut</b> & "reich" ]]>'], \array_column($entries, 'title'));
        self::assertSame('https://navaria.example/navaria/seite/nachrichten/' . $id, $entries[1]['link']);
        self::assertGreaterThanOrEqual($before, (int)$entries[1]['at']);
        self::assertLessThanOrEqual($this->w->clock->now(), (int)$entries[1]['at']);
        self::assertStringContainsString('<strong>Druck</strong>', $entries[1]['text']);
        self::assertStringNotContainsString('<script', $entries[1]['text']);
        self::assertStringStartsWith('urn:uuid:', $entries[1]['id']);
        // Wer nach laufenden Zahlen fragt, bekommt sie.
        self::assertSame(['Kurs'], $this->titles(['topic' => 'exchange.prices']));
        self::assertSame([], $this->titles(['topic' => 'news.event']));
    }

    public function testFeedsByPublisherTopicAndPartner(): void
    {
        $other = $this->w->node('sorben.example');
        $partner = $this->w->state('', 'Sorben', $other);
        $this->w->connect($this->node, $this->state, $other, $partner);
        $this->publish('Vom Staat');
        $this->publish('Von der Zeitung', source: $this->paper);
        $other->events()->publish($partner, Actor::system(), $other->entities()->local($partner->entityId()), 'news.article', 'Aus Sorben', '', ['link' => 'https://sorbenblatt.example/1']);
        $other->events()->publish($partner, Actor::system(), $other->entities()->local($partner->entityId()), 'news.article', 'Vertraulich', '', [], ['visibility' => 'partners']);
        $this->w->run();

        self::assertSame(['Von der Zeitung'], $this->titles(['source' => $this->paper->id]));
        self::assertEqualsCanonicalizing(['Vom Staat', 'Von der Zeitung'], $this->titles());
        $all = $this->entries(['partners' => '1']);
        self::assertEqualsCanonicalizing(['Vom Staat', 'Von der Zeitung', 'Aus Sorben'], \array_column($all, 'title'));
        $foreign = \array_column($all, null, 'title')['Aus Sorben'];
        self::assertSame('https://sorbenblatt.example/1', $foreign['link']);
        // Derselbe Beitrag trägt in beiden Staaten dieselbe Kennung.
        $there = $other->endpoint()->handle($partner, 'feed', new Request('GET', '/'))->body;
        self::assertStringContainsString($foreign['id'], $there);
        self::assertSame(404, $this->feed(['source' => $partner->entityId()])->status);
        self::assertSame(400, $this->feed(['format' => 'pdf'])->status);
        self::assertSame(400, $this->feed(['topic' => "news' OR 1=1"])->status);
    }

    public function testRegistersHaveTheirOwnFeed(): void
    {
        $registers = $this->node->registers();
        $laws = $registers->create($this->state, 'gesetze', 'Gesetze', 'Was gilt');
        $registers->create($this->state, 'akten', 'Akten', '', false);
        $old = $registers->put($this->state, $laws, ['title' => 'Altes Gesetz', 'number' => '1', 'body' => 'Alt']);
        $this->w->clock->advance(100);
        $new = $registers->put($this->state, $laws, ['title' => 'Neues Gesetz', 'number' => '2', 'status' => 'planned']);
        self::assertSame(['Geplant: Neues Gesetz', 'Altes Gesetz'], $this->titles(['register' => 'gesetze']));
        self::assertSame(404, $this->feed(['register' => 'akten'])->status);
        self::assertSame(404, $this->feed(['register' => 'fehlt'])->status);

        $this->w->clock->advance(100);
        $before = $this->feed(['register' => 'gesetze'])->headers['Last-Modified'];
        $registers->remove($this->state, $new);
        $this->w->clock->advance(100);
        $after = $this->feed(['register' => 'gesetze'], ['if-modified-since' => $before]);
        self::assertSame(200, $after->status);
        self::assertStringNotContainsString('Neues Gesetz', $after->body);
        self::assertStringContainsString($old, $after->body);
    }

    public function testUnchangedFeedsAnswerWith304(): void
    {
        $this->publish('Eins');
        self::assertArrayNotHasKey('Last-Modified', $this->feed()->headers);
        $this->w->clock->advance(60);
        $first = $this->feed();
        self::assertSame(304, $this->feed([], ['if-none-match' => $first->headers['ETag']])->status);
        self::assertSame(304, $this->feed([], ['if-none-match' => '"x", W/' . $first->headers['ETag']])->status);
        self::assertSame(304, $this->feed([], ['if-modified-since' => $first->headers['Last-Modified']])->status);
        self::assertSame('', $this->feed([], ['if-none-match' => $first->headers['ETag']])->body);
        self::assertSame(200, $this->feed([], ['if-none-match' => '"alt"', 'if-modified-since' => $first->headers['Last-Modified']])->status);
        $this->publish('Zwei');
        $this->w->clock->advance(60);
        self::assertSame(200, $this->feed([], ['if-none-match' => $first->headers['ETag']])->status);
        self::assertSame(200, $this->feed([], ['if-modified-since' => $first->headers['Last-Modified']])->status);
        self::assertSame(200, $this->feed([], ['if-modified-since' => 'Unsinn'])->status);
    }

    public function testFeedsStayWithinLimits(): void
    {
        for ($i = 0; $i < 55; $i++) {
            $this->publish("Beitrag {$i}", ['body' => \str_repeat('Sehr langer Text. ', 5000)]);
        }
        self::assertLessThanOrEqual(30, \count($this->entries(['limit' => '-3'])));
        self::assertCount(3, $this->entries(['limit' => '3']));
        $feed = $this->feed(['limit' => '9999']);
        self::assertLessThan(1100000, \strlen($feed->body));
        self::assertStringContainsString('Weiterlesen', $feed->body);
        self::assertLessThanOrEqual(50, \substr_count($feed->body, '<item>'));
        self::assertTrue((new \DOMDocument())->loadXML($feed->body));
        for ($i = 0; $i < 55; $i++) {
            $this->publish("Kurz {$i}", topic: 'news.announcement');
        }
        self::assertCount(30, $this->entries(['topic' => 'news.announcement']));
        self::assertCount(50, $this->entries(['topic' => 'news.announcement', 'limit' => '9999']));
    }

    public function testPagesNameTheFeedAndOperatorsCanTurnItOff(): void
    {
        $this->publish('Hallo', source: $this->paper);
        $guest = $this->browser(null);
        $guest->get('nachrichten');
        self::assertStringContainsString('https://navaria.example/navaria/x/feed?format=rss', $guest->html);
        self::assertSame(['application/rss+xml', 'application/atom+xml'], \array_column($guest->page->feeds, 'type'));
        $guest->get('nachrichten/feeds');
        self::assertStringContainsString('Herausgeber Der Bote', $guest->html);
        self::assertStringNotContainsString('Fremde Feeds', $guest->html);

        $master = $this->browser('leitung', true);
        $master->get('nachrichten/feeds');
        $master->submit('Abschalten');
        self::assertSame(404, $this->feed()->status);
        $guest->get('nachrichten');
        self::assertSame([], $guest->page->feeds);
        self::assertStringNotContainsString('x/feed', $guest->html);
    }

    // Einlesen

    /** @param list<array{0: string, 1: string, 2?: string}> $items Kennung, Titel, HTML; das neueste zuerst */
    private function offer(array $items, int $status = 200, array $headers = []): void
    {
        $xml = '<?xml version="1.0"?><rss version="2.0"><channel><title>Bote online</title><link>https://bote.example</link><description/>';
        foreach ($items as $i => $item) {
            $xml .= '<item><title>' . \htmlspecialchars($item[1], \ENT_XML1) . "</title><link>https://bote.example/{$item[0]}</link><guid>{$item[0]}</guid><pubDate>" . \gmdate('r', $this->w->clock->now() - $i * 60) . '</pubDate><description><![CDATA[' . ($item[2] ?? '<p>Text</p>') . ']]></description></item>';
        }
        $this->w->network->static[self::URL] = new Response($status, $xml . '</channel></rss>', $headers + ['content-type' => 'application/rss+xml']);
    }

    private function add(string $mode = 'now', int $take = 0): int
    {
        return $this->node->incomingFeeds()->add($this->state, $this->paper, self::URL, $mode, $take, 'konto-clara');
    }

    /** @return list<string> */
    private function news(): array
    {
        return \array_column($this->node->events()->list($this->state, ['source' => $this->paper->id]), 'title');
    }

    private function wait(int $seconds = 1900): void
    {
        $this->w->run(1, $seconds);
    }

    public function testNewArticlesAppearOnceAndOldOnesDoNotFlood(): void
    {
        $this->offer([['c', 'Drei'], ['b', 'Zwei'], ['a', 'Eins']]);
        $id = $this->add(take: 1);
        self::assertSame(['Drei'], $this->news());
        $this->wait();
        self::assertSame(['Drei'], $this->news());

        $this->offer([['e', 'Fünf & mehr', '<p>Erster <b>Absatz</b></p><ul><li>Punkt</li></ul><script>alert(1)</script>'], ['d', 'Vier'], ['c', 'Drei'], ['b', 'Zwei']]);
        $this->wait();
        $this->wait();
        self::assertEqualsCanonicalizing(['Drei', 'Vier', 'Fünf & mehr'], $this->news());
        $event = \array_column(\iterator_to_array($this->node->events()->each($this->state, ['source' => $this->paper->id])), null, 'title')['Fünf & mehr'];
        self::assertSame("Erster Absatz\n\n- Punkt", $event['summary']);
        self::assertSame('Original: https://bote.example/e', $event['body']);
        self::assertSame('https://bote.example/e', $event['data']['link']);
        self::assertSame('Eingelesener Feed', $event['source']['actor']['name']);
        self::assertTrue($event['source']['actor']['automated']);
        self::assertSame('https://bote.example/e', \array_column($this->entries(), null, 'title')['Fünf & mehr']['link']);

        // Zurückgezogen bleibt zurückgezogen, auch wenn der Beitrag weiter im Feed steht.
        $this->node->events()->withdraw($this->state, Actor::system(), $event['event_id']);
        $this->wait();
        self::assertNotContains('Fünf & mehr', $this->news());
        $this->node->incomingFeeds()->remove($this->state, $id);
        self::assertContains('Vier', $this->news());
    }

    public function testManyNewArticlesArriveInPortions(): void
    {
        $this->offer([]);
        $this->add();
        $this->offer(\array_map(static fn (int $i): array => ["n{$i}", "Nummer {$i}"], \range(12, 1)));
        $this->wait();
        self::assertCount(5, $this->news());
        self::assertContains('Nummer 1', $this->news());
        $this->wait();
        $this->wait();
        self::assertCount(12, $this->news());
        // Mehr als zwanzig am Tag erscheinen nicht von selbst, der Rest wartet auf einen Menschen.
        $this->offer(\array_map(static fn (int $i): array => ["m{$i}", "Mehr {$i}"], \range(15, 1)));
        for ($i = 0; $i < 4; $i++) {
            $this->wait();
        }
        self::assertCount(20, $this->news());
        self::assertSame(7, $this->node->bulletin()->countDrafts($this->state, [$this->paper->id]));
    }

    public function testSameLinkWithANewIdentifierIsTheSameArticle(): void
    {
        $this->offer([['a', 'Eins']]);
        $this->add(take: 1);
        $this->w->network->static[self::URL] = new Response(200, \str_replace('<guid>a</guid>', '<guid>anders</guid>', $this->w->network->static[self::URL]->body));
        $this->wait();
        self::assertSame(['Eins'], $this->news());
    }

    public function testEverNewIdentifiersDoNotFillTheDatabase(): void
    {
        $this->offer([['fest', 'Eins']]);
        $id = $this->add(take: 1);
        for ($round = 0; $round < 9; $round++) {
            // 290 alte Beiträge, die bei jedem Abruf anders heißen, und einer, der bleibt.
            $items = '';
            for ($i = 0; $i < 290; $i++) {
                $items .= "<item><title>Alt</title><guid>alt-{$round}-{$i}</guid><link>https://bote.example/alt-{$round}-{$i}</link><pubDate>Mon, 05 Jan 2015 10:00:00 +0000</pubDate></item>";
            }
            $this->offer([['fest', 'Eins']]);
            $this->w->network->static[self::URL] = new Response(200, \str_replace('</channel>', $items . '</channel>', $this->w->network->static[self::URL]->body));
            $this->wait();
        }
        self::assertLessThanOrEqual(3000 + 600, (int)$this->node->db->value('SELECT COUNT(*) FROM {feed_item} WHERE feed_id = ?', [$id]));
        self::assertSame(['Eins'], $this->news(), 'Ein Beitrag, der noch im Feed steht, bleibt bekannt.');
    }

    public function testDraftsWaitForSomeoneFromThePublisher(): void
    {
        $this->offer([]);
        $this->add('draft');
        $this->offer([['a', 'Zu prüfen']]);
        $this->wait();
        self::assertSame([], $this->news());

        $stranger = World::figure($this->node, $this->state, 'Otto');
        self::assertSame('Otto', $stranger->name);
        $otto = $this->browser('konto-otto');
        $otto->get('nachrichten/entwuerfe');
        self::assertSame(403, $otto->page->status);

        $clara = $this->browser('konto-clara');
        $clara->get('nachrichten/entwuerfe');
        self::assertStringContainsString('Zu prüfen', $clara->html);
        self::assertStringContainsString('Der Bote', $clara->html);
        $clara->follow('#entwuerfe/[0-9a-f-]{36}#');
        self::assertStringContainsString('https://bote.example/a', $clara->html);
        $draft = $clara->path;
        $clara->submit('Veröffentlichen', ['title' => 'Geprüft']);
        self::assertSame(['Geprüft'], $this->news());
        self::assertSame($this->clara->id, $this->node->events()->list($this->state, ['source' => $this->paper->id])[0]['source']['actor']['id']);
        $otto->get($draft);
        self::assertSame(403, $otto->page->status);
        $this->wait();
        self::assertSame(['Geprüft'], $this->news());
    }

    public function testStatePublisherDoesNotSeeDraftsOfThePaper(): void
    {
        $minister = World::figure($this->node, $this->state, 'Mina');
        $position = $this->node->authority()->createPosition($this->state, $this->node->entities()->local($this->state->entityId()), 'Presse', ['events.publish']);
        $this->node->authority()->appoint($this->state, $position, $minister, Actor::system());
        $this->offer([]);
        $this->add('draft');
        $this->offer([['a', 'Zu prüfen']]);
        $this->wait();
        $mina = $this->browser('konto-mina');
        $mina->get('nachrichten/entwuerfe');
        self::assertSame(200, $mina->page->status);
        self::assertStringNotContainsString('Zu prüfen', $mina->html);
        $id = $this->node->bulletin()->drafts($this->state)[0]['id'];
        $mina->get('nachrichten/entwuerfe/' . $id);
        self::assertSame(403, $mina->page->status);
        $mina->post('nachrichten/entwuerfe', []);
        self::assertSame(1, $this->node->bulletin()->countDrafts($this->state));
    }

    public function testFailuresArePatientAndReported(): void
    {
        $this->offer([['a', 'Eins']]);
        $id = $this->add();
        $this->w->network->static[self::URL] = new Response(500, 'kaputt');
        for ($i = 0; $i < 3; $i++) {
            $this->wait(8000);
        }
        $feed = $this->node->incomingFeeds()->get($this->state, $id);
        self::assertSame(3, (int)$feed['failures']);
        self::assertStringContainsString('Störung', $feed['error']);
        self::assertSame($this->w->clock->now() + 7200, (int)$feed['next_at']);
        self::assertNotContains("feed.broken:{$id}", \array_column($this->node->alerts()->all($this->state), 'id'));
        $this->wait(80000);
        self::assertContains("feed.broken:{$id}", \array_column($this->node->alerts()->all($this->state), 'id'));

        $calls = \count($this->w->network->log);
        $this->wait(60);
        self::assertCount($calls, $this->w->network->log);

        $clara = $this->browser('konto-clara');
        $clara->get('nachrichten/feeds/' . $id);
        self::assertStringContainsString('gerade eine Störung', $clara->html);
        $this->offer([['b', 'Zwei'], ['a', 'Eins']]);
        $clara->submit('Jetzt abrufen');
        self::assertSame(['Zwei'], $this->news());
        self::assertNull($this->node->incomingFeeds()->get($this->state, $id)['error']);
    }

    public function testServersMayAskForPatience(): void
    {
        $this->offer([]);
        $id = $this->add();
        $this->offer([], 429, ['retry-after' => '40000']);
        $this->wait();
        self::assertSame($this->w->clock->now() + 40000, (int)$this->node->incomingFeeds()->get($this->state, $id)['next_at']);
    }

    public function testUnchangedFeedsAreNotDownloadedAgain(): void
    {
        $seen = [];
        $this->offer([['a', 'Eins']], 200, ['etag' => '"v1"', 'last-modified' => 'Mon, 28 Dec 2026 10:00:00 GMT']);
        $answer = $this->w->network->static[self::URL];
        unset($this->w->network->static[self::URL]);
        $this->w->network->services[self::URL] = static function (string $body, array $headers) use (&$seen, $answer): Response {
            $seen[] = $headers;

            return isset($headers['If-None-Match']) ? new Response(304) : $answer;
        };
        $id = $this->add();
        $this->wait();
        self::assertSame(['"v1"', 'Mon, 28 Dec 2026 10:00:00 GMT'], [$seen[1]['If-None-Match'], $seen[1]['If-Modified-Since']]);
        self::assertSame(0, (int)$this->node->incomingFeeds()->get($this->state, $id)['failures']);
    }

    public function testPauseSkipsWhatHappenedMeanwhile(): void
    {
        $this->offer([['a', 'Eins']]);
        $id = $this->add();
        $clara = $this->browser('konto-clara');
        $clara->get('nachrichten/feeds/' . $id);
        $clara->submit('Anhalten');
        $this->offer([['b', 'In der Pause'], ['a', 'Eins']]);
        $this->wait();
        self::assertSame([], $this->news());
        $clara->submit('Fortsetzen');
        $this->wait();
        self::assertSame([], $this->news());
        $this->offer([['c', 'Danach'], ['b', 'In der Pause'], ['a', 'Eins']]);
        $this->wait();
        self::assertSame(['Danach'], $this->news());
    }

    public function testSetUpThroughThePageFindsTheFeedOfAWebsite(): void
    {
        $this->offer([['a', 'Eins']]);
        $this->w->network->static['https://bote.example'] = new Response(200, '<!DOCTYPE html><html><head><link rel="stylesheet" href="x.css"><link href="/feed" type="application/rss+xml" rel="alternate"></head><body>');
        $clara = $this->browser('konto-clara');
        $clara->get('nachrichten/feeds');
        $clara->follow('#feeds/neu#');
        self::assertStringNotContainsString('>Navaria (Staat)<', $clara->html);
        $clara->submit('Einrichten', ['url' => 'bote.example', 'publisher' => $this->paper->id]);
        self::assertStringContainsString('Bote online', $clara->html);
        self::assertSame(self::URL, $this->node->incomingFeeds()->list($this->state)[0]['url']);

        // Zweimal denselben Feed nimmt der Staat nicht.
        $clara->get('nachrichten/feeds/neu');
        $clara->submit('Einrichten', ['url' => self::URL, 'publisher' => $this->paper->id]);
        self::assertSame(422, $clara->page->status);
        self::assertStringContainsString('schon ein', $clara->html);

        $otto = $this->browser('konto-otto');
        World::figure($this->node, $this->state, 'Otto');
        $otto->get('nachrichten/feeds/neu');
        self::assertSame(403, $otto->page->status);
        $id = $this->node->incomingFeeds()->list($this->state)[0]['id'];
        $otto->get("nachrichten/feeds/{$id}");
        self::assertSame(403, $otto->page->status);
        $otto->post("nachrichten/feeds/{$id}", ['tun' => 'entfernen']);
        self::assertCount(1, $this->node->incomingFeeds()->list($this->state));
    }

    public function testUnusableAddressesExplainThemselves(): void
    {
        $answers = [
            'https://a.example/' => [new Response(200, '<html><body>Hallo</body></html>'), 'gewöhnliche Webseite'],
            'https://b.example/' => [new Response(404, ''), 'keinen Feed mehr'],
            'https://c.example/' => [new Response(200, '{"kein": "xml"}'), 'kein lesbarer Feed'],
            'https://d.example/' => [new Response(200, '<svg xmlns="http://www.w3.org/2000/svg"/>'), 'kein lesbarer Feed'],
            'https://e.example/' => [new Response(403, ''), 'verweigert'],
            'https://fehlt.example/' => [null, 'nicht erreichbar'],
            'javascript:alert(1)' => [null, 'gültige Webadresse'],
        ];
        foreach ($answers as $url => [$response, $expected]) {
            if ($response !== null) {
                $this->w->network->static[$url] = $response;
            }
            try {
                $this->node->incomingFeeds()->add($this->state, $this->paper, $url, 'now', 0, 'konto-clara');
                self::fail($url);
            } catch (UserError $e) {
                self::assertStringContainsString($expected, $e->getMessage());
                self::assertSame('url', $e->field);
            }
        }
        self::assertSame([], $this->node->incomingFeeds()->list($this->state));
    }

    public function testFeedStopsWhenItsPublisherIsGone(): void
    {
        $this->offer([]);
        $id = $this->add();
        $this->node->db->update('entity', ['status' => 'inactive'], ['id' => $this->paper->id]);
        $this->node->entities()->forget();
        $this->wait();
        self::assertFalse((bool)$this->node->incomingFeeds()->get($this->state, $id)['active']);
    }

    public function testStatesReadingEachOtherDoNotLoop(): void
    {
        $other = $this->w->node('sorben.example');
        $partner = $this->w->state('', 'Sorben', $other);
        $echo = $other->entities()->create($partner, 'organization', 'Echo');
        $here = 'https://navaria.example/navaria/x/feed?format=rss';
        $there = 'https://sorben.example/sorben/x/feed?format=rss';
        $other->incomingFeeds()->add($partner, $echo, $here, 'now', 0, 'x');
        $this->node->incomingFeeds()->add($this->state, $this->paper, $there, 'now', 0, 'x');
        $this->publish('Nur einmal');
        for ($i = 0; $i < 4; $i++) {
            $this->wait();
        }
        self::assertCount(1, $this->node->events()->list($this->state));
        self::assertCount(1, $other->events()->list($partner));
    }
}
