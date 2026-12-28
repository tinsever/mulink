<?php

declare(strict_types=1);

namespace MuLink\Events;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Storage\Portions;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Ui\Button;
use MuLink\Ui\Context;

/**
 * Landesnachrichten: macht aus dem, was im Staat geschieht, Meldungen oder Entwürfe. Den Text liefern feste Satzbausteine.
 *
 * Jede Meldung hat eine Kennung, die aus Staat, Anlass und Schlüssel folgt. Derselbe Anlass kann deshalb nie zweimal erscheinen,
 * weder bei gleichzeitigen Läufen noch nach dem Einspielen einer Sicherung.
 */
final class Bulletin
{
    public const MODES = ['now' => 'Sofort veröffentlichen', 'draft' => 'Als Entwurf vorlegen', 'off' => 'Aus'];

    /** Meldungen des Staates gehen an alle, an Partner oder an niemanden außerhalb */
    public const VISIBILITY = ['public', 'partners', 'internal'];

    public const LIMIT = 5;

    /** Nach so vielen Tagen verfällt ein Entwurf */
    public const EXPIRES = 14;

    private const DAY = 86400;

    /** Abstand der Läufe */
    private const EVERY = 600;

    /** So weit schaut ein Lauf zurück. Was länger her ist, ist keine Nachricht mehr. */
    private const WINDOW = 3 * self::DAY;

    /** Erledigtes bleibt so lange als Nachweis stehen */
    private const KEEP = 180 * self::DAY;

    /** Mehr Entwürfe sammeln sich nicht an, je Herausgeber gezählt */
    private const DRAFTS = 50;

    /** Anlass der Beiträge aus fremden Feeds. Er steht nicht in den Einstellungen, denn das bestimmt jeder Feed für sich. */
    private const FEED = 'feed';

    /** Beiträge von Figuren und Firmen, die der Staat erst freigibt */
    private const SUBMITTED = 'submitted';

    /** So viele Beiträge einer Figur warten höchstens zugleich */
    private const WAITING = 10;

    private const SHORT = 'id, occasion, topic, title, summary, ref, visibility, status, auto, at, created_at, updated_at, source';

    /** @var array<string, Occasion> */
    private array $occasions = [];

    private readonly CoreOccasions $core;

    public function __construct(private readonly Node $node)
    {
        $this->core = new CoreOccasions($node);
        foreach ($this->core->all() as $occasion) {
            $this->occasion($occasion);
        }
    }

    public function occasion(Occasion $occasion): void
    {
        $this->occasions[$occasion->id] = $occasion;
    }

    /** Anlässe, die es in diesem Staat gibt. @return array<string, Occasion> */
    public function occasions(State $state): array
    {
        return \array_filter($this->occasions, fn (Occasion $o): bool => ($o->module === '' || $this->node->modules()->isActive($state, $o->module)) && $this->node->areas()->hasTopic($state, $o->topic));
    }

    public function occasionTitle(string $id): string
    {
        return ['' => '', self::FEED => 'Fremder Feed', self::SUBMITTED => 'Eingereichter Beitrag'][$id] ?? (isset($this->occasions[$id]) ? $this->occasions[$id]->title : 'Nachricht');
    }

    // Einstellungen

    /** @return array{modes: array<string, string>, limit: int, visibility: string, review: bool} */
    public function settings(State $state): array
    {
        $saved = $this->saved($state);
        $modes = [];
        foreach ($this->occasions($state) as $id => $occasion) {
            $modes[$id] = isset(self::MODES[$saved['modes'][$id] ?? '']) ? $saved['modes'][$id] : 'draft';
        }

        return ['modes' => $modes, 'limit' => (int)($saved['limit'] ?? self::LIMIT), 'visibility' => $saved['visibility'] ?? 'public', 'review' => ($saved['review'] ?? false) === true];
    }

    /** @return array<string, mixed> */
    private function saved(State $state): array
    {
        return (array)$this->node->settings->get($state->id, 'bulletin', []);
    }

    /** @param array<string, string> $modes Anlass → now, draft oder off @param bool|null $review Beiträge von Figuren und Firmen erst freigeben, null: unverändert */
    public function save(State $state, array $modes, int $limit, string $visibility, ?bool $review = null): void
    {
        if ($limit < 0 || $limit > 50) {
            throw new UserError('Möglich sind 0 bis 50 Meldungen am Tag.', 'limit');
        }
        if (!\in_array($visibility, self::VISIBILITY, true)) {
            throw new UserError('Bitte wähle die Sichtbarkeit.', 'visibility');
        }
        $before = $this->settings($state)['modes'];
        $saved = $this->saved($state);
        foreach ($modes as $id => $mode) {
            if (!isset($before[$id], self::MODES[$mode])) {
                throw new UserError('Bitte wähle zu jedem Anlass, was geschehen soll.', 'mode_' . $id);
            }
            $saved['modes'][$id] = $mode;
            if ($before[$id] === 'off' && $mode !== 'off') {
                // Was geschah, während der Anlass aus war, bleibt ungemeldet.
                $saved['from'][$id] = $this->node->clock->now();
            }
        }
        $this->node->settings->set($state->id, 'bulletin', ['limit' => $limit, 'visibility' => $visibility] + ($review === null ? [] : ['review' => $review]) + $saved);
    }

    // Hintergrundlauf

    public function run(State $state): void
    {
        $now = $this->node->clock->now();
        if ($state->status === 'moved' || !$this->node->areas()->isBuiltin($state, 'news') || (int)$this->node->settings->get($state->id, 'bulletin_at', 0) > $now - self::EVERY) {
            return;
        }
        $this->node->settings->set($state->id, 'bulletin_at', $now);
        if ($this->node->settings->get($state->id, 'bulletin_since') === null) {
            // Was vor dem ersten Lauf geschah, etwa der Aufbau eines alten Staates, ist keine Nachricht mehr.
            $this->node->settings->set($state->id, 'bulletin_since', $now);
        }
        $this->expire($state);
        $settings = $this->settings($state);
        foreach ($this->fresh($state, $settings['modes']) as $id => [$occasion, $story]) {
            try {
                $this->enter($state, (string)$id, $occasion, $story, $settings);
            } catch (\Throwable $e) {
                // Eine misslungene Meldung hält die übrigen nicht auf. Der nächste Lauf versucht sie wieder.
                $this->node->log($e);
            }
        }
    }

    /** Verfallene und überholte Entwürfe schließen, alte Nachweise löschen. */
    private function expire(State $state): void
    {
        $now = $this->node->clock->now();
        $this->node->db->run("UPDATE {story} SET status = 'expired', updated_at = ? WHERE state_id = ? AND status IN ('draft', 'review') AND created_at < ?", [$now, $state->id, $now - self::EXPIRES * self::DAY]);
        $this->node->db->run("DELETE FROM {story} WHERE state_id = ? AND status NOT IN ('draft', 'review') AND updated_at < ?", [$state->id, $now - self::KEEP]);
        foreach ($this->drafts($state) as $draft) {
            if (!$this->isValid($state, $draft)) {
                $this->close($state, $draft['id'], 'expired');
            }
        }
    }

    /**
     * Was neu ist und noch keine Meldung hat, das älteste zuerst.
     *
     * @param array<string, string> $modes
     * @return array<string, array{Occasion, Story}>
     */
    private function fresh(State $state, array $modes): array
    {
        $now = $this->node->clock->now();
        $since = \max((int)$this->node->settings->get($state->id, 'bulletin_since', $now), $now - self::WINDOW);
        $from = $this->saved($state)['from'] ?? [];
        $found = [];
        foreach ($this->occasions($state) as $occasion) {
            if ($modes[$occasion->id] === 'off') {
                continue;
            }
            $start = \max($since, (int)($from[$occasion->id] ?? 0));
            try {
                foreach (($occasion->collect)($state, $start) as $story) {
                    if ($story->at >= $start) {
                        $found[self::id($state, $occasion->id, $story->key)] = [$occasion, $story];
                    }
                }
            } catch (\Throwable $e) {
                $this->node->log($e);
            }
        }
        if ($found === []) {
            return [];
        }
        $marks = \implode(',', \array_fill(0, \count($found), '?'));
        $known = \array_column($this->node->db->all("SELECT id FROM {story} WHERE state_id = ? AND id IN ({$marks})", [$state->id, ...\array_keys($found)]), 'id');
        $found = \array_diff_key($found, \array_flip($known));
        \uasort($found, static fn (array $a, array $b): int => [$a[1]->at, $a[1]->key] <=> [$b[1]->at, $b[1]->key]);

        return $found;
    }

    /** @param array{modes: array<string, string>, limit: int, visibility: string} $settings */
    private function enter(State $state, string $id, Occasion $occasion, Story $story, array $settings): void
    {
        $row = $story->text() + ['occasion' => $occasion->id, 'topic' => $occasion->topic, 'ref' => $story->ref, 'data' => $story->data, 'visibility' => $settings['visibility'], 'at' => $story->at, 'source' => null];
        $this->record($state, $id, $row, 'Landesnachrichten', $settings['modes'][$occasion->id] === 'now' ? $settings['limit'] : 0);
    }

    /**
     * Nimmt einen Beitrag aus einem fremden Feed auf, je nach dessen Einstellung als Meldung oder als Entwurf.
     *
     * @param Entity $source wer den Beitrag herausgibt, etwa eine Zeitung
     * @param string $feed Kennung des Feeds
     * @param string $key Kennung des Beitrags in diesem Feed
     * @param array{title: string, summary: string, body: string} $text
     * @param array<string, mixed> $data
     * @param int $limit so viele Meldungen am Tag erscheinen sofort, der Rest wird ein Entwurf
     * @return bool ohne: Es liegen schon zu viele Entwürfe, der Beitrag muss später noch einmal kommen
     */
    public function submit(State $state, Entity $source, string $feed, string $key, int $at, array $text, array $data, int $limit): bool
    {
        $row = $text + ['occasion' => self::FEED, 'topic' => 'news.article', 'ref' => $feed, 'data' => $data, 'visibility' => 'public', 'at' => $at, 'source' => $source->id];

        return $this->record($state, self::id($state, self::FEED, "{$feed}:{$key}"), $row, 'Eingelesener Feed', $limit);
    }

    /** @param array<string, mixed> $row */
    private function record(State $state, string $id, array $row, string $by, int $limit): bool
    {
        $done = $this->node->db->transaction(function () use ($state, $id, $row, $by, $limit): bool {
            $this->node->db->lock('bulletin:' . $state->id);
            $now = $this->node->clock->now();
            if ($this->row($state, $id) !== null) {
                return true;
            }
            // Jeder Feed hat seine eigene Grenze, die übrigen Anlässe teilen sich eine.
            $feed = $row['occasion'] === self::FEED;
            $review = $row['source'] !== null && $limit > 0 && $this->reviews($state, $this->publisher($state, $row));
            $publish = !$review && $limit > 0 && $limit > (int)$this->node->db->value(
                "SELECT COUNT(*) FROM {story} WHERE state_id = ? AND status = 'published' AND auto = 1 AND updated_at > ? AND " . ($feed ? 'occasion = ? AND ref = ?' : 'occasion <> ?'),
                [$state->id, $now - self::DAY, self::FEED, ...($feed ? [$row['ref']] : [])]
            );
            if (!$publish && $this->count($state, [$row['source'] ?? $state->entityId()], $review ? 'review' : 'draft') >= self::DRAFTS) {
                return false;
            }
            $this->node->db->insert('story', ['data' => $row['data'] === [] ? '{}' : $row['data'], 'state_id' => $state->id, 'id' => $id, 'status' => $publish ? 'published' : ($review ? 'review' : 'draft'), 'auto' => $publish, 'created_at' => $now, 'updated_at' => $now] + $row);
            if ($publish) {
                $this->send($state, Actor::system($by), $id, $row, $row, $row['visibility']);
            }

            return true;
        });
        $this->node->flush();

        return $done;
    }

    // Entwürfe

    /**
     * Offene Entwürfe ohne `body` und `data`, neueste zuerst. Beiträge aus fremden Feeds können lang sein.
     *
     * @param list<string>|null $sources nur Entwürfe dieser Herausgeber
     * @return list<array<string, mixed>>
     */
    public function drafts(State $state, ?array $sources = null): array
    {
        [$where, $params] = self::from($state, $sources);

        return $this->node->db->all('SELECT ' . self::SHORT . " FROM {story} WHERE {$where} AND status = 'draft' ORDER BY at DESC, id", $params);
    }

    /** Dasselbe mit allen Angaben, nach und nach geladen. @param list<string>|null $sources @return \Generator<int, array<string, mixed>> */
    public function eachDraft(State $state, ?array $sources, int $limit, int $offset = 0): \Generator
    {
        [$where, $params] = self::from($state, $sources);
        $index = $this->node->db->all("SELECT id, LENGTH(body) + LENGTH(data) AS size FROM {story} WHERE {$where} AND status = 'draft' ORDER BY at DESC, id LIMIT {$limit} OFFSET {$offset}", $params);
        foreach (Portions::read($this->node->db, 'story', $index) as $row) {
            yield self::decode($row);
        }
    }

    /** @param list<string>|null $sources */
    public function countDrafts(State $state, ?array $sources = null): int
    {
        return $this->count($state, $sources, 'draft');
    }

    /** @param list<string>|null $sources */
    private function count(State $state, ?array $sources, string $status): int
    {
        [$where, $params] = self::from($state, $sources);

        return (int)$this->node->db->value("SELECT COUNT(*) FROM {story} WHERE {$where} AND status = ?", [...$params, $status]);
    }

    /** Herausgeber eines Entwurfs. @param array<string, mixed> $draft */
    public function publisher(State $state, array $draft): Entity
    {
        return $this->node->entities()->local($draft['source'] ?? $state->entityId());
    }

    /** @param list<string>|null $sources @return array{string, list<string>} Bedingung und Werte */
    private static function from(State $state, ?array $sources): array
    {
        $where = 'state_id = ?';
        if ($sources !== null) {
            // Spricht der Staat selbst, steht kein Herausgeber dabei.
            $parts = \in_array($state->entityId(), $sources, true) ? ['source IS NULL'] : [];
            if ($sources !== []) {
                $parts[] = 'source IN (' . \implode(',', \array_fill(0, \count($sources), '?')) . ')';
            }
            $where .= ' AND (' . (\implode(' OR ', $parts) ?: '1 = 0') . ')';
        }

        return [$where, [$state->id, ...($sources ?? [])]];
    }

    /** @return array<string, mixed> */
    public function draft(State $state, string $id): array
    {
        $row = $this->row($state, $id);
        if ($row === null || $row['status'] !== 'draft') {
            throw new UserError('Diesen Entwurf gibt es nicht mehr. Er wurde veröffentlicht oder verworfen, oder er ist verfallen.', null, 404);
        }

        return $row;
    }

    /** Trifft noch zu, was im Entwurf steht? @param array<string, mixed> $draft */
    public function isValid(State $state, array $draft): bool
    {
        $valid = isset($this->occasions[$draft['occasion']]) ? $this->occasions[$draft['occasion']]->valid : null;
        try {
            return $valid === null || $valid($state, $draft['ref']);
        } catch (\Throwable $e) {
            $this->node->log($e);

            return true;
        }
    }

    /** @param array{title: string, summary: string, body: string} $text */
    public function edit(State $state, string $id, array $text, string $visibility): void
    {
        $this->draft($state, $id);
        $this->node->db->update('story', self::checked($text, $visibility) + ['visibility' => $visibility], ['state_id' => $state->id, 'id' => $id, 'status' => 'draft']);
    }

    /** @param array{title: string, summary: string, body: string} $text @param bool $trusted wie bei `present()` @return string Kennung des Ereignisses */
    public function publish(State $state, Actor $actor, string $id, array $text, string $visibility, bool $trusted = false): string
    {
        $text = self::checked($text, $visibility);
        $this->node->db->transaction(function () use ($state, $actor, $id, $text, $visibility, $trusted): void {
            $this->node->db->lock('bulletin:' . $state->id);
            $draft = $this->draft($state, $id);
            if (!$this->isValid($state, $draft)) {
                throw new UserError('Dieser Entwurf trifft nicht mehr zu. Er lässt sich nicht mehr veröffentlichen.');
            }
            $source = $this->publisher($state, $draft);
            $wait = !$trusted && $this->needsReview($state, $actor, $source);
            $this->node->db->update('story', $text + ['visibility' => $visibility, 'status' => $wait ? 'review' : 'published', 'updated_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id]);
            if ($wait) {
                $this->node->authority()->require($actor, $source->id, 'events.publish');
                $this->node->db->update('story', ['submission' => self::author($actor)], ['state_id' => $state->id, 'id' => $id]);
            } else {
                $this->send($state, $actor, $id, $draft, $text, $visibility);
            }
        });
        $this->node->flush();

        return $id;
    }

    // Freigabe

    /** Gibt der Staat frei, was dieser Herausgeber schreibt? Für Behörden gilt das nie. */
    public function reviews(State $state, Entity $source): bool
    {
        return !$source->isAuthority() && ($this->saved($state)['review'] ?? false) === true;
    }

    private function needsReview(State $state, Actor $actor, Entity $source): bool
    {
        return $actor->entity !== null && $this->reviews($state, $source) && !$this->node->authority()->may($actor, $state->entityId(), 'events.publish');
    }

    /**
     * Veröffentlicht, was ein Mensch oder eine Anwendung schreibt. Verlangt der Staat eine Freigabe, wartet der Beitrag. `statusOf()` sagt, was daraus wurde.
     *
     * @param array<string, mixed> $data
     * @param array{visibility?: string, audience?: list<string>, body?: string, id?: string, replaces?: string, expires?: string} $options
     * @param bool $trusted Die Spielleitung schreibt selbst.
     * @return string Kennung
     */
    public function present(State $state, Actor $actor, Entity $source, string $topic, string $title, string $summary, array $data, array $options, bool $trusted = false): string
    {
        $id = self::id($state, self::SUBMITTED, $source->id . ':' . ($options['id'] ?? Codec::uuid()));
        if (isset($options['id']) && $this->row($state, $id) !== null) {
            return $id;
        }
        if ($trusted || !$this->needsReview($state, $actor, $source)) {
            return $this->node->events()->publish($state, $actor, $source, $topic, $title, $summary, $data, $options);
        }
        $this->node->events()->publish($state, $actor, $source, $topic, $title, $summary, $data, ['id' => $id, 'dry' => true] + $options);
        $this->node->db->transaction(function () use ($state, $actor, $source, $topic, $title, $summary, $data, $options, $id): void {
            $this->node->db->lock('bulletin:' . $state->id);
            $by = (string)$actor->entity?->id;
            if ((int)$this->node->db->value("SELECT COUNT(*) FROM {story} WHERE state_id = ? AND occasion = ? AND ref = ? AND status = 'review'", [$state->id, self::SUBMITTED, $by]) >= self::WAITING) {
                throw new UserError(self::WAITING . ' deiner Beiträge warten schon auf die Freigabe. Warte, bis jemand darüber entschieden hat.');
            }
            $now = $this->node->clock->now();
            $this->node->db->insertIfMissing('story', [
                'state_id' => $state->id, 'id' => $id, 'occasion' => self::SUBMITTED, 'topic' => $topic, 'title' => \trim($title), 'summary' => $summary, 'body' => $options['body'] ?? '', 'ref' => $by, 'data' => $data === [] ? '{}' : $data,
                'visibility' => $options['visibility'] ?? 'public', 'status' => 'review', 'auto' => false, 'at' => $now, 'created_at' => $now, 'updated_at' => $now, 'source' => $source->id,
                'submission' => self::author($actor) + \array_intersect_key($options, ['audience' => 1, 'replaces' => 1, 'expires' => 1]),
            ]);
        });

        return $id;
    }

    /** @return array<string, string> */
    private static function author(Actor $actor): array
    {
        return ['by' => (string)$actor->entity?->id] + ($actor->kind === 'app' ? ['app' => $actor->label] : []);
    }

    /** published, review (wartet), discarded (abgelehnt) oder expired */
    public function statusOf(State $state, string $id): string
    {
        return $this->row($state, $id)['status'] ?? 'published';
    }

    /** Beiträge, die auf die Freigabe warten, älteste zuerst, wie bei `drafts()`. @return list<array<string, mixed>> */
    public function waiting(State $state): array
    {
        return $this->node->db->all('SELECT ' . self::SHORT . " FROM {story} WHERE state_id = ? AND status = 'review' ORDER BY created_at, id", [$state->id]);
    }

    public function countWaiting(State $state): int
    {
        return $this->count($state, null, 'review');
    }

    /** @return array<string, mixed> */
    public function submission(State $state, string $id): array
    {
        $row = $this->row($state, $id);
        if ($row === null || $row['status'] !== 'review') {
            throw new UserError('Dieser Beitrag wartet nicht mehr. Jemand hat schon entschieden, oder er ist verfallen.', null, 404);
        }

        return ['submission' => Codec::stored($row['submission'])] + $row;
    }

    /** Gibt einen Beitrag frei, wie er eingereicht ist. Es spricht weiter, wer ihn geschrieben hat. */
    public function release(State $state, string $id): void
    {
        $this->node->db->transaction(function () use ($state, $id): void {
            $this->node->db->lock('bulletin:' . $state->id);
            $row = $this->submission($state, $id);
            ['submission' => $more] = $row;
            $author = $this->writer($more);
            // Leere Objekte im Inneren sollen Objekte bleiben.
            $data = (array)\json_decode((string)$this->node->db->value('SELECT data FROM {story} WHERE state_id = ? AND id = ?', [$state->id, $id]), false, 64, \JSON_BIGINT_AS_STRING);
            $this->node->db->update('story', ['status' => 'published', 'updated_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id]);
            $this->node->events()->publish($state, $author ?? Actor::system('Eingelesener Feed'), $this->publisher($state, $row), $row['topic'], $row['title'], $row['summary'], $data, ['visibility' => $row['visibility'], 'body' => $row['body'], 'id' => $id] + \array_intersect_key($more, ['audience' => 1, 'replaces' => 1, 'expires' => 1]));
            $this->tell($more, 'Dein Beitrag ist erschienen', "„{$row['title']}“ ist freigegeben.", 'nachrichten/' . $id);
        });
        $this->node->flush();
    }

    public function reject(State $state, string $id, string $reason): void
    {
        $row = $this->submission($state, $id);
        if (\mb_strlen($reason) > 1000) {
            throw new UserError('Die Begründung darf höchstens 1.000 Zeichen lang sein.', 'reason');
        }
        if ($this->node->db->update('story', ['status' => 'discarded', 'updated_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id, 'status' => 'review']) === 1) {
            $this->tell($row['submission'], 'Dein Beitrag ist abgelehnt', "„{$row['title']}“ erscheint nicht." . ($reason === '' ? '' : " Begründung: {$reason}"), 'nachrichten');
        }
    }

    /** @param array<string, mixed> $submission */
    private function tell(array $submission, string $title, string $text, string $route): void
    {
        if (($submission['by'] ?? '') !== '') {
            $this->node->notifications()->entity($submission['by'], 'news', $title, $text, $route);
        }
    }

    /** Wer den Beitrag geschrieben hat, null: niemand, er kam aus einem Feed. @param array<string, mixed> $submission */
    private function writer(array $submission): ?Actor
    {
        if (($submission['by'] ?? '') === '') {
            return null;
        }
        $entity = $this->node->entities()->local($submission['by']);

        return isset($submission['app']) ? Actor::app($entity, $submission['app'], ['events.publish']) : Actor::figure($entity);
    }

    public function discard(State $state, string $id): void
    {
        $this->draft($state, $id);
        $this->close($state, $id, 'discarded');
    }

    /** @param list<string>|null $sources */
    public function discardAll(State $state, ?array $sources = null): int
    {
        [$where, $params] = self::from($state, $sources);

        return $this->node->db->run("UPDATE {story} SET status = 'discarded', updated_at = ? WHERE {$where} AND status = 'draft'", [$this->node->clock->now(), ...$params]);
    }

    /** Was aus den Beiträgen eines Feeds wurde, neueste zuerst, wie bei `drafts()`. @return list<array<string, mixed>> */
    public function fromFeed(State $state, string $feed, int $limit): array
    {
        return $this->node->db->all('SELECT ' . self::SHORT . " FROM {story} WHERE state_id = ? AND occasion = ? AND ref = ? ORDER BY created_at DESC, at DESC, id LIMIT {$limit}", [$state->id, self::FEED, $feed]);
    }

    /** Entwürfe eines Feeds, den es nicht mehr gibt, verschwinden mit ihm. */
    public function dropFeed(State $state, string $feed): void
    {
        $this->node->db->run("UPDATE {story} SET status = 'discarded', updated_at = ? WHERE state_id = ? AND occasion = ? AND ref = ? AND status IN ('draft', 'review')", [$this->node->clock->now(), $state->id, self::FEED, $feed]);
    }

    /**
     * Gibt einen Vertrag von Hand bekannt. Die Meldung hat dieselbe Kennung wie die automatische, es bleibt also bei einer.
     *
     * @param array{title: string, summary: string, body: string} $text
     * @return string Kennung des Ereignisses
     */
    public function announceTreaty(State $state, Actor $actor, CaseFile $case, array $text, string $visibility): string
    {
        $text = self::checked($text, $visibility);
        $id = $this->treatyId($state, $case);
        $this->node->db->transaction(function () use ($state, $actor, $case, $text, $visibility, $id): void {
            $this->node->db->lock('bulletin:' . $state->id);
            if ($this->core->isAnnounced($state, $case)) {
                throw new UserError('Der Vertrag ist schon bekannt gegeben.');
            }
            $now = $this->node->clock->now();
            $data = ['case' => $case->id, 'status' => $case->status];
            $row = $text + ['occasion' => 'treaties', 'topic' => CoreOccasions::TREATY, 'ref' => "{$case->id}:{$case->status}", 'data' => $data, 'visibility' => $visibility, 'status' => 'published', 'auto' => false, 'at' => $now, 'created_at' => $now, 'updated_at' => $now];
            if (!$this->node->db->insertIfMissing('story', ['state_id' => $state->id, 'id' => $id] + $row)) {
                $this->node->db->update('story', $row, ['state_id' => $state->id, 'id' => $id]);
            }
            $this->send($state, $actor, $id, $row, $text, $visibility);
        });
        $this->node->flush();

        return $id;
    }

    public function core(): CoreOccasions
    {
        return $this->core;
    }

    /** Verweis unter einer Nachricht oder einem Entwurf, sofern der Leser das Ziel sehen darf. @param array<string, mixed> $event Zeile aus `event` */
    public function link(Context $c, array $event): ?Button
    {
        $row = (bool)$event['own'] ? $this->row($c->state, $event['event_id']) : null;

        return $row !== null ? $this->draftLink($c, $row) : $this->core->caseLink($c, $event['data']['case'] ?? null);
    }

    /** @param array<string, mixed> $row Zeile aus `story` */
    public function draftLink(Context $c, array $row): ?Button
    {
        $link = isset($this->occasions($c->state)[$row['occasion']]) ? $this->occasions[$row['occasion']]->link : null;

        return $link === null ? null : $link($c, $row['ref']);
    }

    /** Ein Tag, wie er in Meldungen steht. */
    public function date(int $time): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone((string)$this->node->settings->get('', 'timezone', 'Europe/Berlin')))->format('d.m.Y');
    }

    /** Aufzählung: „Brot, Milch und Fisch“. @param list<string> $names @param string $more etwa „weitere Waren“, dann endet eine lange Aufzählung mit ihrer Anzahl */
    public static function listing(array $names, string $more = ''): string
    {
        if ($more !== '' && \count($names) > 4) {
            $names = [...\array_slice($names, 0, 3), (\count($names) - 3) . ' ' . $more];
        }
        $last = (string)\array_pop($names);

        return $names === [] ? $last : \implode(', ', $names) . ' und ' . $last;
    }

    // Hilfen

    /** @param array<string, mixed> $row Zeile aus `story` @param array{title: string, summary: string, body: string} $text */
    private function send(State $state, Actor $actor, string $id, array $row, array $text, string $visibility): void
    {
        $this->node->events()->publish($state, $actor, $this->publisher($state, $row), $row['topic'], $text['title'], $text['summary'], $row['data'], ['visibility' => $visibility, 'body' => $text['body'], 'id' => $id]);
    }

    /** @param array{title: string, summary: string, body: string} $text @return array{title: string, summary: string, body: string} */
    private static function checked(array $text, string $visibility): array
    {
        $text = \array_map(\trim(...), $text);
        if ($text['title'] === '' || \mb_strlen($text['title']) > 200) {
            throw new UserError('Bitte gib eine Überschrift mit höchstens 200 Zeichen an.', 'title');
        }
        if (\mb_strlen($text['summary']) > 2000) {
            throw new UserError('Die Kurzfassung darf höchstens 2.000 Zeichen lang sein.', 'summary');
        }
        if (!\in_array($visibility, self::VISIBILITY, true)) {
            throw new UserError('Bitte wähle die Sichtbarkeit.', 'visibility');
        }

        return ['title' => $text['title'], 'summary' => $text['summary'], 'body' => \mb_substr($text['body'], 0, 200000)];
    }

    private function close(State $state, string $id, string $status): void
    {
        $this->node->db->update('story', ['status' => $status, 'updated_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id, 'status' => 'draft']);
    }

    /** @return array<string, mixed>|null */
    private function row(State $state, string $id): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {story} WHERE state_id = ? AND id = ?', [$state->id, $id]);

        return $row === null ? null : self::decode($row);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function decode(array $row): array
    {
        return ['data' => Codec::stored($row['data'])] + $row;
    }

    private function treatyId(State $state, CaseFile $case): string
    {
        return self::id($state, 'treaties', "{$case->id}:{$case->status}");
    }

    /** Immer dieselbe Kennung für denselben Anlass, in der Form einer UUID. */
    private static function id(State $state, string $occasion, string $key): string
    {
        $hex = \substr(\hash('sha256', "bulletin:{$state->id}:{$occasion}:{$key}"), 0, 32);
        $hex[12] = '8';
        $hex[16] = '89ab'[\hexdec($hex[16]) % 4];

        return \vsprintf('%s%s-%s-%s-%s-%s%s%s', \str_split($hex, 4));
    }
}
