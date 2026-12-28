<?php

declare(strict_types=1);

namespace MuLink\Events;

use MuLink\Cases\Cases;
use MuLink\Crypto\Jws;
use MuLink\Federation\Profile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Areas;
use MuLink\Node;
use MuLink\Services\Diplomacy;
use MuLink\Services\Stream;
use MuLink\Storage\Like;
use MuLink\Storage\Portions;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Bekanntmachungen und strukturierte Ereignisse. Partner abonnieren Themen, der Herausgeber bestimmt die Sichtbarkeit.
 */
final class Events
{
    /** So lang darf der Text eines Beitrags sein, in Zeichen */
    private const MAX_BODY = 200000;

    /** So groß darf ein Ereignis als JWS sein. */
    private const MAX_BYTES = 1048576;

    public const TOPIC = '/^(?:[a-z0-9-]+(?:\.[a-z0-9-]+)+:)?[a-z][a-z0-9-]*(?:\.[a-z0-9-]+)+$/D';
    public const VISIBILITY = ['public' => 'Öffentlich', 'partners' => 'Verbundene Staaten', 'selected' => 'Ausgewählte Staaten', 'internal' => 'Nur im eigenen Staat'];

    /** Themen des Standards. Module und Anwendungen verwenden eigene. */
    public const TOPICS = [
        'news.article' => 'Nachricht',
        'news.announcement' => 'Amtliche Bekanntmachung',
        'news.event' => 'Termin',
        'diplomacy.recognition' => 'Anerkennung',
        'diplomacy.treaty' => 'Vertrag',
        'state.office' => 'Amtswechsel',
    ];

    /** Hier spricht der Staat als Ganzes, und Partner richten sich danach. Eine Anwendung braucht dafür Rechte am Staat, nicht nur an ihrer Firma. */
    public const OFFICIAL = ['diplomacy.recognition', 'diplomacy.treaty', 'state.office', 'trade.sanction', 'economy.rate', 'economy.statistics', 'exchange.listing', 'exchange.prices'];

    /** Laufende Zahlen, die Programme veröffentlichen. In den Nachrichten stehen sie in einer eigenen Ansicht, sonst verdrängen sie alles andere. */
    public const FIGURES = ['trade.offer', 'economy.rate', 'economy.statistics', 'exchange.prices'];

    /** Themen, die neue Partner von selbst abonnieren, solange der Betreiber das nicht abschaltet. */
    public const DEFAULT_SUBSCRIPTIONS = ['news.*', 'diplomacy.*', 'state.*'];

    /** @var array<string, callable(State, Entity, array<string, mixed>): ?string> */
    private array $rules = [];

    public function __construct(private readonly Node $node)
    {
        $node->messenger()->on('event.publish', $this->onPublish(...));
        $node->messenger()->on('event.subscribe', $this->onSubscribe(...));
        $node->messenger()->on('event.unsubscribe', $this->onUnsubscribe(...));
        $node->messenger()->onOutcome('event.subscribe', $this->onSubscribeOutcome(...));
    }

    /**
     * Regel eines Moduls, wer ein Thema herausgeben darf. Sie gilt, solange das Modul an ist, und liefert, was nicht stimmt.
     *
     * @param callable(State, Entity, array<string, mixed>): ?string $rule
     */
    public function rule(string $topic, callable $rule): void
    {
        $this->rules[$topic] = $rule;
    }

    /**
     * Veröffentlicht ein Ereignis.
     *
     * @param array<string, mixed> $data strukturierte Angaben für Programme
     * @param array{visibility?: string, audience?: list<string>, body?: string, id?: string, replaces?: string, expires?: string, scope?: string, notify?: list<string>, dry?: bool} $options
     *        dry: nur prüfen, scope: andere Befugnis statt `events.publish`, notify: Staaten, die das Ereignis auch ohne Abo bekommen
     */
    public function publish(State $state, Actor $actor, Entity $source, string $topic, string $title, string $summary = '', array $data = [], array $options = []): string
    {
        $this->node->states()->requireHere($state);
        $this->requireTopic($state, $topic);
        $authority = $this->node->authority()->require($actor, $source->id, $options['scope'] ?? 'events.publish');
        $visibility = $options['visibility'] ?? 'public';
        $title = \trim($title);
        if (\preg_match(self::TOPIC, $topic) !== 1 || \strlen($topic) > 100) {
            throw new UserError('Das Thema braucht die Form bereich.name, etwa news.article.', 'topic');
        }
        if ($title === '' || \mb_strlen($title) > 200) {
            throw new UserError('Bitte gib eine Überschrift mit höchstens 200 Zeichen an.', 'title');
        }
        if (\mb_strlen($summary) > 2000) {
            throw new UserError('Die Zusammenfassung darf höchstens 2.000 Zeichen lang sein.', 'summary');
        }
        if (!isset(self::VISIBILITY[$visibility])) {
            throw new UserError('Bitte wähle die Sichtbarkeit.', 'visibility');
        }
        $audience = $visibility === 'selected' ? \array_values(\array_unique($options['audience'] ?? [])) : [];
        if ($visibility === 'selected' && $audience === []) {
            throw new UserError('Bitte wähle mindestens einen Staat aus.', 'audience');
        }
        $id = $options['id'] ?? Codec::uuid();
        if ($this->node->db->value('SELECT 1 FROM {event} WHERE state_id = ? AND origin = ? AND event_id = ?', [$state->id, $state->id, $id]) !== null) {
            return $id;
        }
        // Objekte aus der Schnittstelle bleiben Objekte, prüfen lassen sie sich nur als Liste.
        $plain = (array)\json_decode(Codec::json($data), true);
        $problem = Issuer::problem($topic, $state->id, $source->reference(), $plain, true) ?? (isset($this->rules[$topic]) ? ($this->rules[$topic])($state, $source, $plain) : null);
        if ($problem !== null) {
            throw new UserError($problem, 'topic');
        }
        // Sonst zöge jeder fremde Bekanntmachungen zurück, auch solche, die es noch gar nicht gibt.
        if (isset($options['replaces']) && ($this->find($state, ['id' => $options['replaces'], 'own' => true, 'withdrawn' => true])['source']['id'] ?? null) !== $source->id) {
            throw new UserError('Ersetzen lässt sich nur eine Bekanntmachung desselben Herausgebers.', 'replaces');
        }
        $now = $this->node->clock->now();
        $payload = [
            'mulink' => Version::PROTOCOL, 'id' => $id, 'topic' => $topic, 'origin' => $state->id,
            'source' => $source->reference() + ($actor->kind !== 'figure' || $actor->entity?->id !== $source->id ? ['actor' => $actor->signature($authority)] : []),
            'time' => $this->node->clock->iso($now), 'title' => $title, 'summary' => $summary, 'visibility' => $visibility, 'data' => $data === [] ? new \stdClass() : $data,
        ];
        foreach (['body', 'replaces', 'expires'] as $field) {
            if (($options[$field] ?? '') !== '') {
                $payload[$field] = $options[$field];
            }
        }
        if (\mb_strlen($payload['body'] ?? '') > self::MAX_BODY) {
            throw new UserError('Der Text darf höchstens 200.000 Zeichen lang sein.', 'body');
        }
        $jws = $this->node->states()->sign($state, Jws::EVENT, $payload);
        if (\strlen($jws) > self::MAX_BYTES) {
            throw new UserError('Der Beitrag ist zu groß. Kürze bitte den Text oder die Angaben.', 'body');
        }
        if ($options['dry'] ?? false) {
            return $id;
        }
        $payload = Jws::parse($jws, Jws::EVENT)->payload;
        $notify = $options['notify'] ?? [];
        $payer = $this->node->quotas()->payer($actor, $source);
        $this->node->db->transaction(function () use ($state, $payload, $jws, $audience, $visibility, $topic, $notify, $payer): void {
            $this->node->quotas()->spend($payer, ['posts' => 1, 'data' => \strlen($jws)]);
            $this->store($state, $payload, $jws, true, $audience);
            foreach ($visibility === 'internal' ? [] : $this->receivers($state, $topic, $visibility, $audience, $notify) as $peerId) {
                $this->node->messenger()->send($state, $peerId, 'event.publish', ['event' => $jws], 'event:' . $payload['id']);
            }
        });
        $this->node->flush();

        return $id;
    }

    /** Thema für Leser. Was sich in alten Zeilen fälschlich amtlich nennt, ist eine gewöhnliche Nachricht. @param array<string, mixed> $event */
    public static function shownTopic(array $event): string
    {
        return $event['topic'] === 'news.announcement' && !Issuer::isAuthority((array)$event['source']) ? 'news.article' : $event['topic'];
    }

    /** @param array<string, mixed> $event @param array<string, string> $topics */
    public static function topicTitle(array $event, array $topics): string
    {
        return $topics[self::shownTopic($event)] ?? $event['topic'];
    }

    /** Verwendet der Staat das Thema? Abgeschaltete Bereiche und Module tun es nicht. */
    private function uses(State $state, string $topic): bool
    {
        return $this->node->areas()->hasTopic($state, $topic) && ($topic === '' || !$this->node->modules()->sleeps($state, $topic));
    }

    /** Gibt es das Thema in diesem Staat und überhaupt noch einen Weg für Ereignisse? */
    private function requireTopic(State $state, string $topic): void
    {
        if (!$this->uses($state, $topic) || !$this->node->areas()->hasEvents($state)) {
            throw $this->node->areas()->unsupported($state, self::TOPICS[$topic] ?? 'Ereignisse');
        }
    }

    /**
     * @param list<string> $audience
     * @param list<string> $notify
     * @return list<string>
     */
    private function receivers(State $state, string $topic, string $visibility, array $audience, array $notify): array
    {
        $receivers = $ended = [];
        foreach ($this->node->db->all("SELECT s.peer_id, s.topic, s.status FROM {subscription} s JOIN {peer} p ON p.state_id = s.state_id AND p.peer_id = s.peer_id WHERE s.state_id = ? AND s.direction = 'in' AND s.status IN ('active', 'revoked') AND p.status = 'connected'", [$state->id]) as $row) {
            if (!Stream::matches([$row['topic']], $topic) || ($visibility === 'selected' && !\in_array($row['peer_id'], $audience, true))) {
                continue;
            }
            if ($row['status'] === 'revoked') {
                $ended[$row['peer_id']] = true;
            } else {
                $receivers[$row['peer_id']] = true;
            }
        }
        // Was der Betreiber beendet hat, bleibt beendet, auch wenn ein weiter gefasstes Abo weiterläuft.
        $receivers = \array_diff_key($receivers, $ended);
        // Ausgewählte Empfänger bekommen das Ereignis auch ohne Abo.
        foreach ($visibility === 'selected' ? $audience : $notify as $peerId) {
            if ($this->node->peers()->isConnected($state, $peerId) && $this->node->peers()->offers($peerId, 'events')) {
                $receivers[$peerId] = true;
            }
        }

        return \array_keys($receivers);
    }

    /**
     * @param array<string, mixed> $event
     * @param list<string> $audience
     */
    private function store(State $state, array $event, string $jws, bool $own, array $audience = []): void
    {
        $this->node->db->insert('event', [
            'state_id' => $state->id, 'event_id' => $event['id'], 'origin' => $event['origin'], 'topic' => $event['topic'], 'title' => $event['title'], 'summary' => $event['summary'] ?? '',
            'body' => (string)($event['body'] ?? ''), 'source' => $event['source'], 'data' => $event['data'], 'visibility' => $event['visibility'], 'audience' => $audience === [] ? '[]' : $audience, 'jws' => $jws,
            'at' => Clock::parse($event['time']), 'own' => $own, 'ref' => $event['replaces'] ?? null, 'source_id' => $event['source']['id'],
        ]);
        if (isset($event['replaces'])) {
            $this->node->db->run('UPDATE {event} SET withdrawn_at = ? WHERE state_id = ? AND event_id = ? AND origin = ?', [$this->node->clock->now(), $state->id, $event['replaces'], $event['origin']]);
        }
        // Der Ersatz kann vor dem ursprünglichen Ereignis eintreffen.
        if ($this->node->db->value('SELECT 1 FROM {event} WHERE state_id = ? AND origin = ? AND ref = ?', [$state->id, $event['origin'], $event['id']]) !== null) {
            $this->node->db->run('UPDATE {event} SET withdrawn_at = ? WHERE state_id = ? AND origin = ? AND event_id = ?', [$this->node->clock->now(), $state->id, $event['origin'], $event['id']]);
        }
        $this->node->stream()->add($state, $event['topic'], [], ['event' => $event['id'], 'origin' => $event['origin'], 'source' => $event['source'], 'title' => $event['title'], 'summary' => $event['summary'] ?? '', 'data' => Jws::parse($jws, Jws::EVENT)->original('data'), 'time' => $event['time']]);
        $this->node->fire('event.stored', ['state' => $state->id, 'event' => $event, 'own' => $own]);
    }

    /** Abonniert ein Thema bei einem Partner. */
    public function subscribe(State $state, string $peerId, string $topic): void
    {
        if (\preg_match('/^(\*|[a-z0-9:._-]{1,95}(\.\*)?)$/D', $topic) !== 1) {
            throw new UserError('Das Thema ist ungültig.', 'topic');
        }
        $this->requireTopic($state, $topic);
        $this->node->peers()->requireConnected($state, $peerId);
        if (!$this->node->peers()->offers($peerId, 'events')) {
            throw new UserError($this->node->discovery()->name($peerId) . ' bietet keine Ereignisse an.', 'topic');
        }
        $this->saveSubscription($state, $peerId, 'out', $topic, 'requested');
        $this->node->messenger()->send($state, $peerId, 'event.subscribe', ['topics' => [$topic]]);
        $this->node->flush();
    }

    public function unsubscribe(State $state, string $peerId, string $topic): void
    {
        $this->node->db->delete('subscription', ['state_id' => $state->id, 'peer_id' => $peerId, 'direction' => 'out', 'topic' => $topic]);
        $this->node->messenger()->send($state, $peerId, 'event.unsubscribe', ['topics' => [$topic]]);
        $this->node->flush();
    }

    /** Abonniert ein Thema, sobald es seinen Bereich wieder gibt. */
    public function subscribeLater(State $state, string $peerId, string $topic): void
    {
        $this->saveSubscription($state, $peerId, 'out', $topic, 'paused');
    }

    /** Setzt die Abos eines Bereichs bei allen Partnern aus oder holt sie zurück. */
    public function pause(State $state, string $area, bool $pause): void
    {
        foreach ($this->subscriptions($state, 'out') as $row) {
            if (Areas::ofTopic($row['topic']) !== $area || $pause === ($row['status'] === 'paused') || !$this->node->peers()->isConnected($state, $row['peer_id'])) {
                continue;
            }
            $this->saveSubscription($state, $row['peer_id'], 'out', $row['topic'], $pause ? 'paused' : 'requested');
            $this->node->messenger()->send($state, $row['peer_id'], $pause ? 'event.unsubscribe' : 'event.subscribe', ['topics' => [$row['topic']]]);
        }
    }

    /** Setzt nach dem Umschalten eines Moduls die Abos seiner Themen aus oder holt sie zurück. */
    public function pauseModule(State $state): void
    {
        foreach ($this->subscriptions($state, 'out') as $row) {
            $pause = !$this->uses($state, $row['topic']);
            if ($row['status'] === 'denied' || $pause === ($row['status'] === 'paused') || !$this->node->areas()->hasEvents($state) || !$this->node->peers()->isConnected($state, $row['peer_id'])) {
                continue;
            }
            $this->saveSubscription($state, $row['peer_id'], 'out', $row['topic'], $pause ? 'paused' : 'requested');
            $this->node->messenger()->send($state, $row['peer_id'], $pause ? 'event.unsubscribe' : 'event.subscribe', ['topics' => [$row['topic']]]);
        }
    }

    private function saveSubscription(State $state, string $peerId, string $direction, string $topic, string $status): void
    {
        $key = ['state_id' => $state->id, 'peer_id' => $peerId, 'direction' => $direction, 'topic' => $topic];
        $set = ['status' => $status, 'updated_at' => $this->node->clock->now()];
        if (!$this->node->db->insertIfMissing('subscription', $key + $set)) {
            $this->node->db->update('subscription', $set, $key);
        }
    }

    /** @return list<array<string, mixed>> */
    public function subscriptions(State $state, string $direction): array
    {
        return $this->node->db->all('SELECT * FROM {subscription} WHERE state_id = ? AND direction = ? ORDER BY peer_id, topic', [$state->id, $direction]);
    }

    /** Beendet das Abo eines Partners von unserer Seite. */
    public function revoke(State $state, string $peerId, string $topic): void
    {
        $this->saveSubscription($state, $peerId, 'in', $topic, 'revoked');
    }

    /** Nimmt das zurück. Der Partner muss danach selbst neu abonnieren. */
    public function allow(State $state, string $peerId, string $topic): void
    {
        $this->node->db->delete('subscription', ['state_id' => $state->id, 'peer_id' => $peerId, 'direction' => 'in', 'topic' => $topic, 'status' => 'revoked']);
    }

    /** @param array<string, mixed> $message */
    private function onSubscribe(State $state, Profile $peer, array $message): array
    {
        $this->requireTopic($state, '');
        $topics = $message['body']['topics'] ?? null;
        if (!\is_array($topics) || $topics === [] || \count($topics) > 50) {
            throw new ProtocolError('invalid_data', 'Das Abo nennt keine Themen.');
        }
        $denied = [];
        $ended = \array_column($this->node->db->all("SELECT topic FROM {subscription} WHERE state_id = ? AND peer_id = ? AND direction = 'in' AND status = 'revoked'", [$state->id, $peer->id]), 'topic');
        foreach ($topics as $topic) {
            if (!\is_string($topic) || \preg_match('/^(\*|[a-z0-9:._-]{1,95}(\.\*)?)$/D', $topic) !== 1) {
                throw new ProtocolError('invalid_data', 'Ein Thema ist ungültig.');
            }
            // Auch ein engeres oder weiteres Muster käme an die beendeten Themen heran.
            if (\array_filter($ended, static fn (string $e): bool => Stream::matches([$e], $topic) || Stream::matches([$topic], $e)) !== []) {
                $denied[] = $topic;
            } else {
                $this->saveSubscription($state, $peer->id, 'in', $topic, 'active');
            }
        }

        return ['denied' => $denied];
    }

    /** @param array<string, mixed> $message */
    private function onUnsubscribe(State $state, Profile $peer, array $message): array
    {
        foreach ((array)($message['body']['topics'] ?? []) as $topic) {
            if (\is_string($topic)) {
                $this->node->db->run("DELETE FROM {subscription} WHERE state_id = ? AND peer_id = ? AND direction = 'in' AND topic = ? AND status = 'active'", [$state->id, $peer->id, $topic]);
            }
        }

        return [];
    }

    /** @param array<string, mixed>|null $receipt */
    private function onSubscribeOutcome(State $state, array $row, ?array $receipt, ?array $error): void
    {
        $topics = Jws::parse($row['jws'], Jws::MESSAGE)->payload['body']['topics'];
        $denied = $error !== null ? $topics : \array_intersect($topics, \array_filter((array)($receipt['result']['denied'] ?? []), \is_string(...)));
        foreach ($topics as $topic) {
            // Nur offene Anfragen: Der Bereich kann inzwischen abgeschaltet sein.
            $this->node->db->update('subscription', ['status' => \in_array($topic, $denied, true) ? 'denied' : 'active', 'updated_at' => $this->node->clock->now()], ['state_id' => $state->id, 'peer_id' => $row['peer_id'], 'direction' => 'out', 'topic' => $topic, 'status' => 'requested']);
        }
        $allowed = \array_values(\array_diff($topics, $denied));
        if ($allowed !== []) {
            $this->node->jobs()->add($state->id, 'fetch-events', ['peer' => $row['peer_id'], 'topics' => $allowed]);
        }
    }

    /** @param array<string, mixed> $message */
    private function onPublish(State $state, Profile $peer, array $message): array
    {
        $jws = Jws::parse($message['body']['event'] ?? null, Jws::EVENT);
        $event = $this->verify($peer, $jws);
        $this->checkIssuer($state, $event);
        $this->requireTopic($state, '');
        $wanted = \array_column($this->node->db->all("SELECT topic FROM {subscription} WHERE state_id = ? AND peer_id = ? AND direction = 'out' AND status NOT IN ('denied', 'paused')", [$state->id, $peer->id]), 'topic');
        // Eine Anerkennung betrifft uns auch dann, wenn wir das Thema nicht abonniert haben. Aussprechen kann sie nur der Staat selbst.
        $aboutUs = $event['topic'] === Diplomacy::TOPIC && ($event['data']['state'] ?? null) === $state->id && $event['source']['id'] === $peer->id . '.state';
        if (!$aboutUs && $event['visibility'] !== 'selected' && !Stream::matches($wanted, $event['topic'])) {
            throw new ProtocolError('rejected_by_policy', 'Dieses Thema ist nicht abonniert.');
        }
        if (!$this->uses($state, $event['topic'])) {
            // Ein weit gefasstes Abo wie `*` haben wir selbst bestellt. Dafür kann der Partner nichts.
            return Stream::matches($wanted, $event['topic']) ? [] : throw $this->node->areas()->unsupported($state, self::TOPICS[$event['topic']] ?? 'Ereignisse');
        }
        $known = $this->node->db->value('SELECT jws FROM {event} WHERE state_id = ? AND origin = ? AND event_id = ?', [$state->id, $event['origin'], $event['id']]);
        if ($known === null) {
            $this->store($state, $event, $jws->compact, false);
        } elseif ($known !== $jws->compact) {
            throw new ProtocolError('conflict', 'Diese Kennung trägt hier schon ein anderes Ereignis.');
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function verify(Profile $peer, Jws $jws): array
    {
        $e = $jws->payload;
        if (\strlen($jws->compact) > self::MAX_BYTES) {
            throw new ProtocolError('too_large', 'Das Ereignis ist zu groß.');
        }
        if (
            !Codec::isUuid($e['id'] ?? null) || ($e['origin'] ?? null) !== $jws->signer() || $jws->signer() !== $peer->id
            || !\is_string($e['topic'] ?? null) || \strlen($e['topic']) > 100 || \preg_match(self::TOPIC, $e['topic']) !== 1 || !\is_string($e['title'] ?? null) || \mb_strlen($e['title']) > 200
            || !Entity::isReference($e['source'] ?? null) || Entity::stateOf($e['source']['id']) !== $peer->id || !$jws->original('data') instanceof \stdClass
            || !\in_array($e['visibility'] ?? null, ['public', 'partners', 'selected'], true)
            || (isset($e['summary']) && (!\is_string($e['summary']) || \mb_strlen($e['summary']) > 2000)) || (isset($e['body']) && (!\is_string($e['body']) || \mb_strlen($e['body']) > self::MAX_BODY))
        ) {
            throw new ProtocolError('invalid_data', 'Das Ereignis ist unvollständig.');
        }
        if (isset($e['source']['actor'])) {
            Cases::checkActor($e['source']['actor'], $peer->id);
        }
        $peer->keys->check($jws, Clock::parse($e['time'] ?? null));
        $e['source'] = \array_intersect_key($e['source'], ['id' => 1, 'name' => 1, 'address' => 1, 'kind' => 1, 'actor' => 1]);
        $e['source']['address'] = $this->node->entities()->trustedAddress($peer->id, (string)($e['source']['address'] ?? ''));
        if (isset($e['replaces']) && !Codec::isUuid($e['replaces'])) {
            unset($e['replaces']);
        }

        return $e;
    }

    /** Amtliches geben nur der Staat und seine Behörden heraus. Was wir vor dieser Regel angenommen haben, darf derselbe Herausgeber zurückziehen. @param array<string, mixed> $event */
    private function checkIssuer(State $state, array $event): void
    {
        if (!\in_array($event['topic'], Issuer::AUTHORITY, true) || Issuer::isAuthority($event['source'])) {
            return;
        }
        $known = isset($event['replaces']) ? $this->find($state, ['id' => $event['replaces'], 'origin' => $event['origin'], 'source' => $event['source']['id'], 'topic' => $event['topic'], 'withdrawn' => true]) : null;
        if ($known === null) {
            throw new ProtocolError('invalid_data', 'Dieses Thema geben nur der Staat und seine Behörden heraus.', ['field' => 'source.kind']);
        }
    }

    /** Holt frühere öffentliche Ereignisse eines abonnierten Partners nach. @param list<string> $topics */
    public function fetchPast(State $state, string $peerId, array $topics): int
    {
        $new = 0;
        foreach ($topics as $topic) {
            $data = $this->node->discovery()->query($peerId, 'events', ['topic' => $topic, 'limit' => 50], 4194304)->decode();
            foreach (\array_reverse(\is_array($data['events'] ?? null) ? \array_slice($data['events'], 0, 50) : []) as $compact) {
                try {
                    $jws = Jws::parse($compact, Jws::EVENT);
                    $event = $this->verify($this->node->discovery()->get($peerId), $jws);
                    $this->checkIssuer($state, $event);
                } catch (ProtocolError) {
                    continue; // Ein unbrauchbares Ereignis hält die übrigen nicht auf.
                }
                if (!Stream::matches([$topic], $event['topic']) || !$this->uses($state, $event['topic'])) {
                    continue;
                }
                $this->node->db->transaction(function () use ($state, $event, $jws, &$new): void {
                    if ($this->node->db->value('SELECT 1 FROM {event} WHERE state_id = ? AND origin = ? AND event_id = ?', [$state->id, $event['origin'], $event['id']]) === null) {
                        $this->store($state, $event, $jws->compact, false);
                        $new++;
                    }
                });
            }
        }

        return $new;
    }

    /**
     * Ereignisse ohne `body`, `data` und `jws`. Die können lang sein und kommen von anderen Staaten.
     *
     * @param array{topic?: string, origin?: string, own?: bool, visibility?: list<string>, before?: int, id?: string, row?: int, withdrawn?: bool, figures?: bool, source?: string, since?: int, search?: string} $filter
     *        source: Kennung des Herausgebers, since: veröffentlicht ab diesem Zeitpunkt
     * @return list<array<string, mixed>>
     */
    public function list(State $state, array $filter = [], int $limit = 30, int $offset = 0): array
    {
        return \array_map(self::row(...), $this->select('id, event_id, origin, topic, title, summary, source, visibility, audience, at, own, withdrawn_at, ref', $state, $filter, $limit, $offset));
    }

    /**
     * Dasselbe mit allen Angaben, nach und nach geladen.
     *
     * @param array<string, mixed> $filter wie bei `list()`
     * @param int|null $share höchstens so viele Byte je Herkunft, damit ein einzelner Staat eine Seite nicht aufhält
     * @return \Generator<int, array<string, mixed>>
     */
    public function each(State $state, array $filter = [], int $limit = 30, int $offset = 0, ?int $share = null): \Generator
    {
        $index = $this->select('id, origin, LENGTH(body) + LENGTH(data) + LENGTH(jws) AS size', $state, $filter, $limit, $offset);
        if ($share !== null) {
            $used = [];
            $index = \array_filter($index, static function (array $row) use (&$used, $share): bool {
                $used[$row['origin']] = ($used[$row['origin']] ?? 0) + (int)$row['size'];

                return $used[$row['origin']] <= $share;
            });
        }
        foreach (Portions::read($this->node->db, 'event', $index) as $row) {
            yield self::row($row);
        }
    }

    /** Ein Ereignis mit allen Angaben. @param array<string, mixed> $filter wie bei `list()` @return array<string, mixed>|null */
    public function find(State $state, array $filter): ?array
    {
        foreach ($this->each($state, $filter, 1) as $event) {
            return $event;
        }

        return null;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function row(array $row): array
    {
        foreach (['source', 'data', 'audience'] as $column) {
            if (isset($row[$column])) {
                $row[$column] = Codec::stored($row[$column]);
            }
        }

        return $row;
    }

    /** @param array<string, mixed> $filter @return list<array<string, mixed>> */
    private function select(string $columns, State $state, array $filter, int $limit, int $offset = 0): array
    {
        $where = ($filter['withdrawn'] ?? false) ? ['state_id = ?'] : ['state_id = ?', 'withdrawn_at IS NULL'];
        $params = [$state->id];
        if (isset($filter['source'])) {
            $this->fillSources($state);
        }
        foreach (['origin' => 'origin', 'id' => 'event_id', 'row' => 'id', 'source' => 'source_id'] as $key => $column) {
            if (isset($filter[$key])) {
                $where[] = "{$column} = ?";
                $params[] = $filter[$key];
            }
        }
        if (isset($filter['own'])) {
            $where[] = 'own = ' . ($filter['own'] ? 1 : 0);
        }
        if (isset($filter['visibility'])) {
            $where[] = 'visibility IN (' . \implode(',', \array_fill(0, \count($filter['visibility']), '?')) . ')';
            \array_push($params, ...$filter['visibility']);
        }
        if (isset($filter['before'])) {
            $where[] = 'id < ?';
            $params[] = $filter['before'];
        }
        if (isset($filter['since'])) {
            $where[] = 'at >= ?';
            $params[] = $filter['since'];
        }
        if (($filter['search'] ?? '') !== '') {
            $where[] = "(LOWER(title) LIKE ? ESCAPE '!' OR LOWER(summary) LIKE ? ESCAPE '!')";
            $like = Like::contains($filter['search']);
            \array_push($params, $like, $like);
        }
        $topic = $filter['topic'] ?? '*';
        if ($topic !== '*') {
            if (\str_ends_with($topic, '.*')) {
                $where[] = "topic LIKE ? ESCAPE '!'";
                $params[] = Like::startsWith(\substr($topic, 0, -1));
            } else {
                $where[] = 'topic = ?';
                $params[] = $topic;
            }
        }
        foreach ($this->node->modules()->sleepingTopics($state) as $sleeping) {
            $group = \str_ends_with($sleeping, '.*');
            $where[] = $group ? "topic NOT LIKE ? ESCAPE '!'" : 'topic <> ?';
            $params[] = $group ? Like::startsWith(\substr($sleeping, 0, -1)) : $sleeping;
        }
        if (isset($filter['figures'])) {
            $where[] = 'topic ' . ($filter['figures'] ? '' : 'NOT ') . 'IN (' . \implode(',', \array_fill(0, \count(self::FIGURES), '?')) . ')';
            \array_push($params, ...self::FIGURES);
        }

        return $this->node->db->all("SELECT {$columns} FROM {event} WHERE " . \implode(' AND ', $where) . " ORDER BY at DESC, id DESC LIMIT {$limit} OFFSET {$offset}", $params);
    }

    /** Wer in diesem Staat zuletzt öffentlich etwas herausgegeben hat, der Staat selbst nicht mitgezählt. @return array<string, string> Kennung → Name */
    public function publishers(State $state, int $limit): array
    {
        $this->fillSources($state);
        $names = [];
        foreach ($this->node->db->all(
            "SELECT source_id, MAX(at) AS last FROM {event} WHERE state_id = ? AND own = 1 AND visibility = 'public' AND withdrawn_at IS NULL AND source_id <> ? AND topic NOT IN ('" . \implode("', '", self::FIGURES) . "') GROUP BY source_id ORDER BY last DESC, source_id LIMIT {$limit}",
            [$state->id, $state->entityId()]
        ) as $row) {
            $entity = $this->node->entities()->findLocal((string)$row['source_id']);
            if ($entity !== null && $entity->status === 'active') {
                $names[$entity->id] = $entity->name;
            }
        }

        return $names;
    }

    /** Zeilen aus älteren Fassungen und Sicherungen nennen den Herausgeber nur in `source`. */
    private function fillSources(State $state): void
    {
        do {
            $rows = $this->node->db->all('SELECT id, source FROM {event} WHERE state_id = ? AND source_id IS NULL LIMIT 500', [$state->id]);
            foreach ($rows as $row) {
                $id = Codec::stored($row['source'])['id'] ?? '';
                $this->node->db->update('event', ['source_id' => \is_string($id) ? $id : ''], ['id' => $row['id']]);
            }
        } while (\count($rows) === 500);
    }

    /** Wann sich an dem, was Außenstehende lesen, zuletzt etwas geändert hat. */
    public function changedAt(State $state): int
    {
        return (int)$this->node->db->value(
            'SELECT MAX(t) FROM (SELECT MAX(at) AS t FROM {event} WHERE state_id = ? UNION ALL SELECT MAX(withdrawn_at) FROM {event} WHERE state_id = ? UNION ALL SELECT MAX(at) FROM {stream} WHERE state_id = ?) AS times',
            [$state->id, $state->id, $state->id]
        );
    }

    /** Zieht eine eigene Bekanntmachung zurück. Abonnenten bekommen einen Hinweis. */
    public function withdraw(State $state, Actor $actor, string $eventId): void
    {
        $event = $this->list($state, ['id' => $eventId, 'own' => true])[0] ?? throw UserError::notFound('Die Bekanntmachung');
        $source = $this->node->entities()->local($event['source']['id']);
        // Was heute nicht mehr amtlich heißen darf, muss sich trotzdem zurückziehen lassen.
        $topic = Issuer::problem($event['topic'], $state->id, $source->reference(), []) === null ? $event['topic'] : 'news.article';
        $this->publish($state, $actor, $source, $topic, 'Zurückgezogen: ' . \mb_substr($event['title'], 0, 180), 'Der Herausgeber hat diese Bekanntmachung zurückgezogen.', [], [
            'visibility' => $event['visibility'], 'audience' => $event['audience'], 'replaces' => $eventId,
        ]);
    }
}
