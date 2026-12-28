<?php

declare(strict_types=1);

namespace MuLink\Feeds;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Services\Alert;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Fremde Feeds, etwa einer Zeitung mit eigener Webseite. Neue Beiträge erscheinen als Nachricht ihres Herausgebers oder
 * warten als Entwurf, siehe `Events\Bulletin`.
 */
final class Incoming
{
    public const MODES = ['now' => 'Sofort veröffentlichen', 'draft' => 'Als Entwurf vorlegen'];

    /** So viele vorhandene Beiträge lassen sich beim Anlegen übernehmen */
    public const TAKE = [0, 1, 3, 5];

    /** Abstand der Abrufe */
    private const EVERY = 1800;

    private const DAY = 86400;

    /** Neue Beiträge je Abruf. Der Rest folgt beim nächsten Mal. */
    private const PER_FETCH = 5;

    /** So viele erscheinen je Feed am Tag sofort, weitere werden Entwürfe */
    private const PER_DAY = 20;

    /** Älteres ist keine Nachricht mehr */
    private const MAX_AGE = 14 * self::DAY;

    /** So lange merkt sich der Server Beiträge, die nicht mehr im Feed stehen */
    private const KEEP = 120 * self::DAY;

    /** So viele Merkmale von Beiträgen je Feed. Manche Systeme vergeben bei jedem Abruf neue Kennungen. */
    private const MARKS = 3000;

    /** Feeds je Staat und je Herausgeber */
    private const PER_STATE = 50;

    private const PER_PUBLISHER = 10;

    /** Nach so langer Störung meldet sich der Lagebericht */
    private const ALERT = self::DAY;

    public function __construct(private readonly Node $node)
    {
        $node->alerts()->source($this->alerts(...));
    }

    /** @param list<string>|null $publishers nur Feeds dieser Herausgeber @return list<array<string, mixed>> */
    public function list(State $state, ?array $publishers = null): array
    {
        if ($publishers === []) {
            return [];
        }
        $where = $publishers === null ? '' : ' AND entity_id IN (' . \implode(',', \array_fill(0, \count($publishers), '?')) . ')';

        return $this->node->db->all("SELECT * FROM {feed} WHERE state_id = ?{$where} ORDER BY title, id", [$state->id, ...($publishers ?? [])]);
    }

    public function exists(State $state): bool
    {
        return $this->node->db->value('SELECT 1 FROM {feed} WHERE state_id = ? LIMIT 1', [$state->id]) !== null;
    }

    /** @return array<string, mixed> */
    public function get(State $state, int $id): array
    {
        return $this->node->db->one('SELECT * FROM {feed} WHERE state_id = ? AND id = ?', [$state->id, $id]) ?? throw UserError::notFound('Dieser Feed');
    }

    /**
     * Legt einen Feed an und ruft ihn gleich ab. Was schon darin steht, gilt als bekannt, bis auf die neuesten `$take`.
     *
     * @param string $url Adresse des Feeds oder der Webseite, die ihn nennt
     */
    public function add(State $state, Entity $publisher, string $url, string $mode, int $take, string $accountId): int
    {
        $this->check($state, $publisher, $mode);
        if (!\in_array($take, self::TAKE, true)) {
            throw new UserError('Bitte wähle, was mit den vorhandenen Beiträgen geschieht.', 'take');
        }
        if (\count($this->list($state)) >= self::PER_STATE || \count($this->list($state, [$publisher->id])) >= self::PER_PUBLISHER) {
            throw new UserError('Mehr Feeds sind nicht möglich: ' . self::PER_PUBLISHER . ' je Herausgeber und ' . self::PER_STATE . ' im ganzen Staat.', 'url');
        }
        [$url, $response, $feed] = $this->probe($state, self::address($url));
        foreach ($this->list($state) as $known) {
            if ($known['url'] === $url) {
                throw new UserError('Diesen Feed liest der Staat schon ein: ' . $known['title'] . '.', 'url');
            }
        }
        $now = $this->node->clock->now();
        $id = $this->node->db->insert('feed', [
            'state_id' => $state->id, 'entity_id' => $publisher->id, 'url' => $url, 'title' => self::title($feed['title'], $url), 'mode' => $mode, 'active' => true, 'mark_only' => true,
            'next_at' => $now + self::EVERY, 'created_by' => $accountId, 'created_at' => $now,
        ]);
        $this->accept($state, $this->get($state, $id), $response, $feed['items'], $take);

        return $id;
    }

    public function update(State $state, int $id, Entity $publisher, string $url, string $mode): void
    {
        $this->check($state, $publisher, $mode);
        $feed = $this->get($state, $id);
        $set = ['entity_id' => $publisher->id, 'mode' => $mode];
        $url = self::address($url);
        if ($url !== $feed['url']) {
            [$url, , $found] = $this->probe($state, $url);
            // Unter der neuen Adresse tragen dieselben Beiträge oft andere Kennungen.
            $set += ['url' => $url, 'title' => self::title($found['title'], $url), 'mark_only' => true, 'etag' => '', 'modified' => '', 'failures' => 0, 'error' => null, 'next_at' => $this->node->clock->now()];
        }
        $this->node->db->update('feed', $set, ['id' => $id, 'state_id' => $state->id]);
    }

    /** Hält einen Feed an oder setzt ihn fort. Was in der Pause erschien, holt er nicht nach. */
    public function setActive(State $state, int $id, bool $active): void
    {
        $feed = $this->get($state, $id);
        if ($active !== (bool)$feed['active']) {
            $this->node->db->update('feed', ['active' => $active] + ($active ? ['mark_only' => true, 'etag' => '', 'modified' => '', 'failures' => 0, 'error' => null, 'next_at' => $this->node->clock->now()] : []), ['id' => $id, 'state_id' => $state->id]);
        }
    }

    /** Vergisst den Feed. Veröffentlichte Beiträge bleiben stehen. */
    public function remove(State $state, int $id): void
    {
        $this->get($state, $id);
        $this->node->db->transaction(function () use ($state, $id): void {
            $this->node->db->delete('feed_item', ['feed_id' => $id]);
            $this->node->db->delete('feed', ['id' => $id, 'state_id' => $state->id]);
            $this->node->bulletin()->dropFeed($state, (string)$id);
        });
    }

    /** Teil des Hintergrundlaufs: fällige Feeds abrufen, solange Zeit ist. */
    public function run(int $seconds): void
    {
        $end = \microtime(true) + $seconds;
        $now = $this->node->clock->now();
        foreach ($this->node->db->all('SELECT id, state_id, next_at FROM {feed} WHERE active = 1 AND next_at <= ? ORDER BY next_at, id LIMIT 20', [$now]) as $row) {
            if (\microtime(true) >= $end) {
                return;
            }
            $state = $this->node->states()->find($row['state_id']);
            // Wer die Zeile weiterstellt, ruft ab. Ein gleichzeitiger Lauf geht leer aus.
            if ($state === null || $this->node->db->run('UPDATE {feed} SET next_at = ? WHERE id = ? AND next_at = ? AND active = 1', [$now + self::EVERY, $row['id'], $row['next_at']]) === 0) {
                continue;
            }
            if ($this->node->areas()->isOff($state, 'news')) {
                // Wie bei einem angehaltenen Feed: Was jetzt erscheint, holt er später nicht nach.
                $this->node->db->update('feed', ['mark_only' => true, 'etag' => '', 'modified' => ''], ['id' => $row['id']]);
            } elseif (!\in_array($state->status, ['moved', 'closed'], true)) {
                $this->fetch($state, $this->get($state, (int)$row['id']));
            }
        }
    }

    /** Ruft sofort ab, auf Knopfdruck. */
    public function fetchNow(State $state, int $id): void
    {
        $feed = $this->get($state, $id);
        if (!(bool)$feed['active']) {
            throw new UserError('Der Feed ist angehalten. Setze ihn zuerst fort.');
        }
        if (!$this->node->limiter()->allow('feed:' . $id, 1, 30)) {
            throw new UserError('Der Feed wurde gerade erst abgerufen. Bitte warte eine halbe Minute.');
        }
        $this->node->db->update('feed', ['next_at' => $this->node->clock->now() + self::EVERY], ['id' => $id]);
        $this->fetch($state, $feed);
    }

    /** @param array<string, mixed> $feed */
    private function fetch(State $state, array $feed): void
    {
        try {
            $publisher = $this->node->entities()->findLocal($feed['entity_id']);
            if ($publisher === null || $publisher->status !== 'active') {
                $this->node->db->update('feed', ['active' => false, 'error' => 'Der Herausgeber ist nicht mehr aktiv. Der Feed ist deshalb angehalten.'], ['id' => $feed['id']]);

                return;
            }
            $response = $this->request($feed['url'], \array_filter(['If-None-Match' => $feed['etag'], 'If-Modified-Since' => $feed['modified']], static fn (string $v): bool => $v !== ''));
            if ($response->status === 304) {
                $this->done($feed, []);

                return;
            }
            $this->accept($state, $feed, $response, Parser::parse($response->body, $response->headers['content-type'] ?? '', $feed['url'])['items'], 0);
        } catch (ProtocolError | UserError $e) {
            $this->failed($feed, $e);
        } catch (\Throwable $e) {
            // Woran auch immer ein Feed scheitert, die übrigen kommen trotzdem dran.
            $this->node->log($e);
            $this->failed($feed, new UserError('Der Feed ließ sich nicht verarbeiten. Einzelheiten stehen im Protokoll des Servers.'));
        }
    }

    /**
     * Nimmt auf, was neu ist, das älteste zuerst.
     *
     * @param array<string, mixed> $feed
     * @param list<array{key: string, title: string, link: string, summary: string, body: string, at: int|null}> $items
     * @param int $take beim ersten Abruf: so viele der neuesten trotzdem übernehmen
     */
    private function accept(State $state, array $feed, Response $response, array $items, int $take): void
    {
        $now = $this->node->clock->now();
        $links = \array_count_values(\array_column($items, 'link'));
        $new = $keys = [];
        foreach ($items as $position => $item) {
            // Manche Systeme vergeben bei jeder Änderung eine neue Kennung. Dann verrät der Link, dass es derselbe Beitrag ist.
            $marks = [self::mark('id', $item['key']), ...($item['link'] !== '' && $links[$item['link']] === 1 ? [self::mark('link', $item['link'])] : [])];
            $keys[$position] = $marks;
        }
        $known = $this->known((int)$feed['id'], \array_merge([], ...$keys));
        // Was von uns stammt und über einen anderen Staat zurückkommt, ist keine Neuigkeit.
        $own = \substr($this->node->config->urls->page('nachrichten/x', $state), 0, -1);
        foreach ($items as $position => $item) {
            if (\array_intersect($keys[$position], $known) === [] && ($item['at'] === null || ($item['at'] > $now - self::MAX_AGE)) && !($item['link'] !== '' && \str_starts_with($item['link'], $own))) {
                $new[$position] = $item;
            }
        }
        // Neueste zuerst. Ohne Datum gilt die Reihenfolge im Feed.
        \uksort($new, static fn (int $a, int $b): int => [\min($new[$b]['at'] ?? $now, $now), $a] <=> [\min($new[$a]['at'] ?? $now, $now), $b]);
        $first = (bool)$feed['mark_only'];
        // Beim ersten Mal nur, was gewünscht ist. Später die ältesten zuerst, der Rest kommt beim nächsten Abruf.
        $chosen = $first ? \array_slice($new, 0, $take, true) : \array_slice(\array_reverse($new, true), 0, self::PER_FETCH, true);
        $waiting = $first ? [] : \array_diff_key($new, $chosen);
        $publisher = $this->node->entities()->local($feed['entity_id']);
        $latest = null;
        foreach ($first ? \array_reverse($chosen, true) : $chosen as $position => $item) {
            $at = \min($item['at'] ?? $now, $now);
            $data = \array_filter(['link' => $item['link'], 'publishedAt' => $item['at'] === null ? '' : $this->node->clock->iso($at)], static fn (string $v): bool => $v !== '');
            $text = ['title' => $item['title'], 'summary' => $item['summary'], 'body' => \trim(($item['body'] === $item['summary'] ? '' : $item['body']) . ($item['link'] === '' ? '' : "\n\nOriginal: {$item['link']}"))];
            if ($this->node->bulletin()->submit($state, $publisher, (string)$feed['id'], $item['key'], $at, $text, $data, $feed['mode'] === 'now' ? self::PER_DAY : 0)) {
                $latest = \max($latest ?? 0, $at);
            } else {
                $waiting[$position] = $item;
            }
        }
        $this->remember((int)$feed['id'], \array_merge([], ...\array_diff_key($keys, $waiting)));
        // Solange noch etwas wartet, darf der nächste Abruf nicht mit „unverändert“ enden.
        $this->done($feed, ($waiting === [] ? ['etag' => self::header($response, 'etag'), 'modified' => self::header($response, 'last-modified')] : ['etag' => '', 'modified' => '']) + ['mark_only' => false] + ($latest === null ? [] : ['item_at' => $now]));
    }

    /** @param array<string, mixed> $feed @param array<string, mixed> $set */
    private function done(array $feed, array $set): void
    {
        $now = $this->node->clock->now();
        $this->node->db->update('feed', $set + ['failures' => 0, 'error' => null, 'checked_at' => $now, 'ok_at' => $now], ['id' => $feed['id']]);
    }

    /** @param array<string, mixed> $feed */
    private function failed(array $feed, ProtocolError|UserError $e): void
    {
        $now = $this->node->clock->now();
        $failures = (int)$feed['failures'] + 1;
        $pause = \min(self::DAY, self::EVERY * 2 ** \min(6, $failures - 1));
        $wish = $e instanceof ProtocolError ? (int)($e->details['retryAfter'] ?? 0) : 0;
        $this->node->db->update('feed', ['failures' => $failures, 'error' => $e->getMessage(), 'checked_at' => $now, 'next_at' => $now + \max($pause, \min($wish, 7 * self::DAY))], ['id' => $feed['id']]);
    }

    /** Prüft eine neue Adresse. Nennt sie eine Webseite, führt deren Kopf zum Feed. @return array{string, Response, array{title: string, items: list<array{key: string, title: string, link: string, summary: string, body: string, at: int|null}>}} */
    private function probe(State $state, string $url): array
    {
        try {
            if (!$this->node->limiter()->allow('feed-probe:' . $state->id, 20, 600)) {
                throw new UserError('Das waren viele Versuche hintereinander. Bitte warte zehn Minuten.');
            }
            $response = $this->request($url);
            if (Parser::isHtml($response->body)) {
                $url = Parser::discover($response->body, $url) ?? throw new UserError('Unter dieser Adresse steht eine gewöhnliche Webseite, und sie nennt keinen Feed. Suche dort nach „RSS“, „Feed“ oder „Atom“.');
                $response = $this->request(self::address($url));
            }

            return [$url, $response, Parser::parse($response->body, $response->headers['content-type'] ?? '', $url)];
        } catch (ProtocolError | UserError $e) {
            throw new UserError($e->getMessage(), 'url');
        }
    }

    /** @param array<string, string> $headers */
    private function request(string $url, array $headers = []): Response
    {
        $response = $this->node->http->send('GET', $url, '', $headers + ['Accept' => 'application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8, */*;q=0.1'], Parser::MAX_BYTES);
        if ($response->status === 200 || ($response->status === 304 && $headers !== [])) {
            return $response;
        }
        $after = $response->headers['retry-after'] ?? '';
        $wait = \ctype_digit($after) ? (int)$after : \max(0, (int)\strtotime($after) - \time());
        throw new ProtocolError(\in_array($response->status, [429, 503], true) ? 'rate_limited' : 'unavailable', match (true) {
            \in_array($response->status, [401, 403], true) => 'Der Server verweigert den Abruf. Vielleicht verlangt der Feed eine Anmeldung.',
            \in_array($response->status, [404, 410], true) => 'Unter dieser Adresse gibt es keinen Feed mehr.',
            $response->status === 429 => 'Der Server bittet um weniger Anfragen. Der nächste Abruf wartet länger.',
            $response->status >= 500 => 'Der Server des Feeds hat gerade eine Störung.',
            default => "Der Server antwortet mit dem Fehler {$response->status}.",
        }, $wait > 0 ? ['retryAfter' => $wait] : []);
    }

    /** @param list<string> $marks @return list<string> */
    private function known(int $feedId, array $marks): array
    {
        $known = [];
        foreach (\array_chunk($marks, 500) as $chunk) {
            \array_push($known, ...\array_column($this->node->db->all('SELECT item FROM {feed_item} WHERE feed_id = ? AND item IN (' . \implode(',', \array_fill(0, \count($chunk), '?')) . ')', [$feedId, ...$chunk]), 'item'));
        }

        return $known;
    }

    /** @param list<string> $marks */
    private function remember(int $feedId, array $marks): void
    {
        $now = $this->node->clock->now();
        $this->node->db->transaction(function () use ($feedId, $marks, $now): void {
            $known = \array_flip($this->known($feedId, $marks));
            foreach (\array_unique($marks) as $mark) {
                if (!isset($known[$mark])) {
                    $this->node->db->insertIfMissing('feed_item', ['feed_id' => $feedId, 'item' => $mark, 'seen_at' => $now]);
                }
            }
            foreach (\array_chunk(\array_values(\array_intersect($marks, \array_keys($known))), 500) as $chunk) {
                $this->node->db->run('UPDATE {feed_item} SET seen_at = ? WHERE feed_id = ? AND item IN (' . \implode(',', \array_fill(0, \count($chunk), '?')) . ')', [$now, $feedId, ...$chunk]);
            }
            // Was gerade im Feed steht, wurde eben gesehen und bleibt deshalb immer.
            $oldest = (int)$this->node->db->value('SELECT seen_at FROM {feed_item} WHERE feed_id = ? ORDER BY seen_at DESC LIMIT 1 OFFSET ' . self::MARKS, [$feedId]);
            $this->node->db->run('DELETE FROM {feed_item} WHERE feed_id = ? AND seen_at < ?', [$feedId, \min($now, \max($now - self::KEEP, $oldest + 1))]);
        });
    }

    /** Ein gestörter Feed gehört in den Lagebericht. @return list<Alert> */
    private function alerts(State $state): array
    {
        if ($this->node->areas()->isOff($state, 'news')) {
            return [];
        }
        $alerts = [];
        foreach ($this->node->db->all('SELECT id, entity_id, title, ok_at, created_at FROM {feed} WHERE state_id = ? AND active = 1 AND failures > 2', [$state->id]) as $feed) {
            $since = (int)($feed['ok_at'] ?? $feed['created_at']);
            if ($since > $this->node->clock->now() - self::ALERT) {
                continue;
            }
            $alerts[] = new Alert(
                "feed.broken:{$feed['id']}",
                'warning',
                'Der Feed „' . $feed['title'] . '“ lässt sich nicht abrufen',
                'Neue Beiträge erscheinen deshalb nicht. Den Grund nennt die Seite des Feeds.',
                "nachrichten/feeds/{$feed['id']}",
                'Feed ansehen',
                $since,
                [[$feed['entity_id'], 'events.publish']]
            );
        }

        return $alerts;
    }

    private function check(State $state, Entity $publisher, string $mode): void
    {
        $this->node->states()->requireHere($state);
        if ($publisher->stateId !== $state->id || $publisher->status !== 'active') {
            throw new UserError('Bitte wähle einen Herausgeber aus diesem Staat.', 'publisher');
        }
        if (!isset(self::MODES[$mode])) {
            throw new UserError('Bitte wähle, was mit neuen Beiträgen geschieht.', 'mode');
        }
    }

    private static function address(string $url): string
    {
        $url = \trim($url);
        $url = \preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1 ? $url : 'https://' . $url;
        $url = (string)\preg_replace('/#.*$/', '', $url);
        if (!Url::isWeb($url, true)) {
            throw new UserError('Das ist keine gültige Webadresse.', 'url');
        }

        return $url;
    }

    private static function title(string $title, string $url): string
    {
        return $title !== '' ? $title : (string)\parse_url($url, \PHP_URL_HOST);
    }

    private static function mark(string $kind, string $value): string
    {
        return \hash('sha256', "{$kind}:{$value}");
    }

    private static function header(Response $response, string $name): string
    {
        $value = $response->headers[$name] ?? '';

        return \strlen($value) <= 200 && \preg_match('/^[\x20-\x7E]*$/D', $value) === 1 ? $value : '';
    }
}
