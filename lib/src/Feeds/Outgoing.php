<?php

declare(strict_types=1);

namespace MuLink\Feeds;

use MuLink\Events\Events;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Ui\Text;

/**
 * Öffentliche Feeds eines Staates: Nachrichten nach Thema oder Herausgeber und öffentliche Register, als RSS oder Atom.
 */
final class Outgoing
{
    public const FORMATS = ['rss' => 'application/rss+xml', 'atom' => 'application/atom+xml'];

    private const LIMIT = 30;

    private const MAX_LIMIT = 50;

    /** Längere Beiträge enden mit einem Verweis auf die Seite */
    private const MAX_TEXT = 40000;

    private const REGISTER_STATUS = ['planned' => 'Geplant: ', 'ended' => 'Aufgehoben: '];

    public function __construct(private readonly Node $node)
    {
    }

    public function isEnabled(State $state): bool
    {
        return $this->node->settings->get($state->id, 'feeds', true) === true && !$this->node->areas()->isOff($state, 'news');
    }

    public function enable(State $state, bool $enabled): void
    {
        $this->node->settings->set($state->id, 'feeds', $enabled);
    }

    /** @param array{topic?: string, source?: string, partners?: string, register?: string} $what */
    public function url(State $state, string $format = 'rss', array $what = []): string
    {
        return Url::with($this->node->config->urls->endpoint('feed', $state), ['format' => $format] + $what);
    }

    /**
     * Verweise für den Kopf einer Seite.
     *
     * @param array{topic?: string, source?: string, partners?: string, register?: string} $what
     * @return list<array{title: string, type: string, url: string}>
     */
    public function links(State $state, string $title = 'Nachrichten', array $what = []): array
    {
        if (!$this->isEnabled($state)) {
            return [];
        }

        return \array_map(fn (string $format, string $type): array => ['title' => "{$state->name}: {$title} (" . ($format === 'rss' ? 'RSS' : 'Atom') . ')', 'type' => $type, 'url' => $this->url($state, $format, $what)], \array_keys(self::FORMATS), self::FORMATS);
    }

    public function handle(State $state, Request $request): Response
    {
        if (!$this->isEnabled($state)) {
            throw new ProtocolError('not_found', "{$state->name} bietet keine Feeds an.");
        }
        $format = $request->query('format', 'rss');
        if (!isset(self::FORMATS[$format])) {
            throw new ProtocolError('invalid_request', 'Das Format heißt rss oder atom.');
        }
        $limit = $request->query('limit');
        $limit = \ctype_digit($limit) ? \max(1, \min(self::MAX_LIMIT, (int)$limit)) : self::LIMIT;
        $what = \array_filter(['topic' => $request->query('topic'), 'source' => $request->query('source'), 'partners' => $request->query('partners') === '1' ? '1' : '', 'register' => $request->query('register')], static fn (string $v): bool => $v !== '');
        [$document, $changed] = isset($what['register']) ? $this->register($state, $what['register'], $limit) : $this->news($state, $what, $limit);
        $self = $this->url($state, $format, $what + ($limit === self::LIMIT ? [] : ['limit' => (string)$limit]));

        return $this->answer($request, $format === 'atom' ? $document->atom($self) : $document->rss($self), self::FORMATS[$format], $changed);
    }

    private function answer(Request $request, string $xml, string $type, int $changed): Response
    {
        $tag = '"' . \substr(\hash('sha256', $xml), 0, 32) . '"';
        $headers = [
            'Content-Type' => $type . '; charset=utf-8', 'ETag' => $tag, 'Cache-Control' => 'public, max-age=300', 'Access-Control-Allow-Origin' => '*', 'X-Content-Type-Options' => 'nosniff',
        ];
        // In derselben Sekunde kann noch etwas dazukommen. Der Zeitpunkt taugt erst danach zum Vergleich.
        if ($changed > 0 && $changed < $this->node->clock->now() - 1) {
            $headers['Last-Modified'] = \gmdate('D, d M Y H:i:s', $changed) . ' GMT';
        }
        $known = $request->header('if-none-match');
        $since = \strtotime($request->header('if-modified-since'));
        $same = $known !== ''
            ? \trim($known) === '*' || \in_array($tag, \array_map(static fn (string $t): string => (string)\preg_replace('#^\s*W/|\s+#', '', $t), \explode(',', $known)), true)
            : $since !== false && isset($headers['Last-Modified']) && $changed <= $since;
        if ($same) {
            unset($headers['Content-Type']);

            return new Response(304, '', $headers);
        }

        return new Response(200, $xml, $headers);
    }

    /** @param array{topic?: string, source?: string, partners?: string} $what @return array{Document, int} */
    private function news(State $state, array $what, int $limit): array
    {
        $topic = $what['topic'] ?? '';
        if ($topic !== '' && \preg_match('/^(\*|[a-z0-9:._-]{1,95}(\.\*)?)$/D', $topic) !== 1) {
            throw new ProtocolError('invalid_request', 'Das Thema ist ungültig.');
        }
        $filter = ['visibility' => ['public']];
        $title = $state->name;
        if ($topic !== '') {
            $filter['topic'] = $topic;
            $title .= ': ' . ($this->node->modules()->topics($state)[$topic] ?? $topic);
        }
        // Preise und Kurse kommen täglich. Im allgemeinen Feed verdrängten sie die Nachrichten.
        if (!\in_array($topic, Events::FIGURES, true)) {
            $filter['figures'] = false;
        }
        if (isset($what['source'])) {
            $source = Entity::isId($what['source']) ? $this->node->entities()->findLocal($what['source']) : null;
            if ($source === null || $source->stateId !== $state->id) {
                throw new ProtocolError('not_found', 'Diesen Herausgeber gibt es hier nicht.');
            }
            $filter['source'] = $source->id;
            $title = $source->name . ($source->id === $state->entityId() ? '' : ", {$state->name}") . ($topic === '' ? '' : \substr($title, \strlen($state->name)));
        }
        if (isset($what['partners'])) {
            $title .= ' und Partner';
        } else {
            $filter['own'] = true;
        }
        $entries = [];
        $bytes = 0;
        foreach ($this->node->events()->each($state, $filter, $limit) as $event) {
            if ($bytes > Document::MAX_BYTES) {
                break;
            }
            $shown = Events::shownTopic($event);
            if ($topic === 'news.announcement' && $shown !== $topic) {
                continue;
            }
            $link = $event['data']['link'] ?? null;
            $page = $this->page($state, 'news', 'nachrichten/' . ($event['own'] ? $event['event_id'] : $event['id']));
            $entries[] = [
                'id' => self::id("event:{$event['origin']}:{$event['event_id']}"), 'title' => (string)$event['title'],
                // Eingelesene Beiträge führen gleich zum Original.
                'link' => Url::isWeb($link) ? $link : $page,
                'summary' => (string)$event['summary'], 'html' => self::html((string)$event['body'], $page), 'author' => (string)($event['source']['name'] ?? '') ?: $this->node->discovery()->name($event['origin']),
                'category' => $shown, 'published' => (int)$event['at'], 'updated' => (int)$event['at'],
            ];
            $bytes += \strlen(\end($entries)['html']);
        }

        return [$this->document($state, 'news:' . \implode(':', [$topic, $what['source'] ?? '', $what['partners'] ?? '']), $title, $state->text('description'), $this->page($state, 'news', 'nachrichten'), $entries), $this->node->events()->changedAt($state)];
    }

    /** @return array{Document, int} */
    private function register(State $state, string $slug, int $limit): array
    {
        $register = $this->node->registers()->bySlug($state, $slug);
        if ($register === null || !$register['public'] || $this->node->areas()->isOff($state, 'registers')) {
            throw new ProtocolError('not_found', 'Dieses Register gibt es hier nicht.');
        }
        $entries = [];
        $bytes = 0;
        foreach ($this->node->registers()->recent($register['id'], $limit) as $item) {
            if ($bytes > Document::MAX_BYTES) {
                break;
            }
            $page = $this->page($state, 'registers', "register/{$register['id']}/eintrag/{$item['id']}");
            $entries[] = [
                'id' => self::id("register:{$state->id}:{$item['id']}"), 'title' => (self::REGISTER_STATUS[$item['status']] ?? '') . $item['title'], 'link' => $page,
                'summary' => $item['number'] === '' ? '' : 'Nummer ' . $item['number'], 'html' => self::html((string)$item['body'], $page), 'author' => $state->name,
                'category' => (string)$register['title'], 'published' => (int)$item['created_at'], 'updated' => (int)$item['updated_at'],
            ];
            $bytes += \strlen(\end($entries)['html']);
        }

        return [$this->document($state, 'register:' . $register['id'], "{$state->name}: {$register['title']}", (string)$register['description'], $this->page($state, 'registers', 'register/' . $register['id']), $entries), \max((int)$register['created_at'], (int)$register['changed_at'])];
    }

    /** Seite zu einem Beitrag. Führt ein eigenes Portal den Bereich, gibt es sie nur dort. */
    private function page(State $state, string $area, string $route): string
    {
        return $this->node->areas()->portal($state, $area)['url'] ?? $this->node->config->urls->page($route, $state);
    }

    /** @param list<array{id: string, title: string, link: string, summary: string, html: string, author: string, category: string, published: int, updated: int}> $entries */
    private function document(State $state, string $kind, string $title, string $description, string $page, array $entries): Document
    {
        return new Document(self::id("feed:{$state->id}:{$kind}"), $title, $description, $page, $state->name, $state->text('language') ?: 'de', $entries);
    }

    /**
     * Kennung, die überall gleich ausfällt. Die Kennung eines Ereignisses allein genügt nicht: Jeder Staat vergibt seine selbst
     * und könnte so den Beitrag eines anderen verdrängen.
     */
    private static function id(string $seed): string
    {
        return 'urn:uuid:' . Codec::uuidFrom($seed);
    }

    private static function html(string $text, string $page): string
    {
        if (\mb_strlen($text) <= self::MAX_TEXT) {
            return \trim($text) === '' ? '' : Text::html($text);
        }

        return Text::html(\mb_substr($text, 0, self::MAX_TEXT) . '…') . '<p><a href="' . \htmlspecialchars($page, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '">Weiterlesen</a></p>';
    }
}
