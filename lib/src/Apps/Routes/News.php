<?php

declare(strict_types=1);

namespace MuLink\Apps\Routes;

use MuLink\Apps\Api;
use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Crypto\Jws;
use MuLink\Events\Events;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Services\Diplomacy;
use MuLink\Support\Clock;
use MuLink\Support\ProtocolError;

/**
 * Bekanntmachungen und Entwürfe.
 */
final class News extends Section
{
    private const SCOPE = 'events.publish';

    public function add(Api $api): void
    {
        $group = 'Bekanntmachungen';
        $visibility = Shape::choice(\array_keys(Events::VISIBILITY), 'public = öffentlich, ohne Angabe; partners = verbundene Staaten; selected = die in audience; internal = nur im eigenen Staat');
        $api->schema('Event', Shape::object([
            'id!' => Shape::uuid(), 'origin!' => Shape::text('Staat, aus dem es stammt'), 'topic!' => Shape::text('Thema, etwa news.article'), 'title!' => Shape::text(), 'summary!' => Shape::text(), 'body!' => Shape::text(), 'source!' => Shape::object(['id!' => Shape::text(), 'name!' => Shape::text()], 'Herausgeber'),
            'data!' => Shape::object([], 'Angaben für Programme'), 'time!' => Shape::time(), 'visibility!' => $visibility, 'own!' => Shape::flag('Aus dem eigenen Staat?'), 'withdrawn!' => Shape::flag('Zurückgezogen oder ersetzt?'),
        ]));
        $api->schema('Draft', Shape::object([
            'id!' => Shape::text(), 'source!' => Shape::text('Kennung des Herausgebers'), 'occasion!' => Shape::text('Anlass'), 'title!' => Shape::text(), 'summary!' => Shape::text(), 'body!' => Shape::text(), 'visibility!' => $visibility, 'time!' => Shape::time(), 'link!' => Shape::nullable(Shape::text('Original, wenn der Entwurf aus einem Feed stammt')),
        ]));
        $api->route('GET', 'events', $this->list(...), new Route(
            'Bekanntmachungen lesen',
            'Eigene und empfangene Nachrichten, Bekanntmachungen und andere Ereignisse, die neuesten zuerst. Laufende Zahlen wie Kurse und Preislisten stehen mit in der Liste. Wer sie nicht braucht, wählt ein Thema.',
            [
                'topic' => Shape::text('Thema oder Muster, etwa news.article oder news.*'), 'since' => Shape::time('Nur ab diesem Zeitpunkt veröffentlichte'), 'own' => Shape::choice(['1', '0'], '1 = nur aus dem eigenen Staat, 0 = nur aus anderen'),
                'origin' => Shape::text('Nur aus diesem Staat, als Kennung'), 'source' => Shape::text('Nur dieser Herausgeber, als Kennung'), 'q' => Shape::text('Suche in Überschrift und Zusammenfassung'),
            ] + Paging::input(100, 200),
            Shape::page('events', Shape::ref('Event')),
            example: ['topic' => 'news.*', 'since' => '2027-01-01T00:00:00Z'],
            group: $group,
        ));
        $api->route('GET', 'events/{id}', $this->show(...), new Route(
            'Eine Bekanntmachung lesen',
            'Kennungen vergibt jeder Staat selbst. Ohne origin sucht der Server zuerst bei den eigenen.',
            ['origin' => Shape::text('Staat, aus dem sie stammt, als Kennung')],
            Shape::ref('Event'),
            params: ['id' => 'Kennung der Bekanntmachung'],
            group: $group,
        ));
        $api->route('POST', 'events', $this->publish(...), new Route(
            'Bekanntmachung veröffentlichen',
            'Veröffentlicht eine Nachricht, eine amtliche Bekanntmachung, einen Termin oder ein eigenes Thema. Partner mit einem Abo bekommen sie zugeschickt. Themen, die für den ganzen Staat sprechen, verlangen Rechte am Staat selbst. Amtliches geben nur der Staat und seine Behörden heraus. Der Staat kann verlangen, dass er Beiträge von Figuren und Firmen erst freigibt.',
            [
                'topic!' => Shape::text('Thema: news.article = Nachricht, news.announcement = amtliche Bekanntmachung (nur Staat und Behörden), news.event = Termin, oder ein eigenes', 100), 'title!' => Shape::text('Überschrift', 200), 'summary' => Shape::text('Zusammenfassung', 2000), 'body' => Shape::text('Ganzer Text', 200000),
                'source' => Shape::text('Herausgeber: ' . self::PARTY), 'data' => Shape::object([], 'Angaben für Programme, bei Terminen startsAt, endsAt und place'), 'visibility' => $visibility, 'audience' => self::texts('Staatskennungen bei selected'),
                'expires' => Shape::time('Danach gilt sie nicht mehr'), 'replaces' => Shape::uuid('Eigene Bekanntmachung, die diese ersetzt'), 'id' => Shape::uuid('Eigene Kennung, damit eine Wiederholung nichts doppelt veröffentlicht'),
            ],
            Shape::object(['id!' => Shape::uuid(), 'status!' => self::status()]),
            self::SCOPE,
            example: ['topic' => 'news.article', 'title' => 'Tausendstes Visum erteilt', 'summary' => 'Das Einwanderungsamt feiert.', 'id' => 'b1c8c5b6-7a43-4a51-8a65-6f0a9f1f0d11'],
            group: $group,
        ));
        $api->route('POST', 'events/{id}/withdraw', $this->withdraw(...), new Route(
            'Bekanntmachung zurückziehen',
            'Zieht eine eigene Bekanntmachung zurück. Partner bekommen einen Hinweis. Gelesen haben sie sie vielleicht schon.',
            output: Shape::ref('Event'),
            scope: self::SCOPE,
            scopeNote: 'beim Herausgeber',
            params: ['id' => 'Kennung der eigenen Bekanntmachung'],
            group: $group,
            final: true,
        ));
        $api->route('GET', 'drafts', $this->drafts(...), new Route(
            'Entwürfe lesen',
            'Nachrichten, die von selbst entstanden sind und auf eine Entscheidung warten, etwa aus dem Feed einer Zeitung.',
            Paging::input(50, 200),
            Shape::page('drafts', Shape::ref('Draft')),
            self::SCOPE,
            group: $group,
        ));
        $id = ['id' => 'Kennung des Entwurfs'];
        $api->route('POST', 'drafts/{id}/publish', $this->publishDraft(...), new Route(
            'Entwurf veröffentlichen',
            'Veröffentlicht einen Entwurf. Was nicht genannt ist, bleibt wie im Entwurf.',
            ['title' => Shape::text('Überschrift', 200), 'summary' => Shape::text('Zusammenfassung', 2000), 'body' => Shape::text('Ganzer Text', 200000), 'visibility' => Shape::choice(['public', 'partners', 'internal'], 'public = öffentlich, partners = verbundene Staaten, internal = nur im eigenen Staat')],
            Shape::object(['id!' => Shape::text('Kennung der Bekanntmachung'), 'status!' => self::status()]),
            self::SCOPE,
            'beim Herausgeber',
            $id,
            group: $group,
        ));
        $api->route('POST', 'drafts/{id}/discard', $this->discard(...), new Route('Entwurf verwerfen', 'Verwirft einen Entwurf. Veröffentlicht wird davon nichts.', output: Shape::object(['id!' => Shape::text()]), scope: self::SCOPE, scopeNote: 'beim Herausgeber', params: $id, group: $group, final: true));
    }

    /** @return array<string, mixed> */
    private static function status(): array
    {
        return Shape::choice(['published', 'review', 'discarded', 'expired'], 'published = veröffentlicht, review = wartet auf die Freigabe durch den Staat, discarded = abgelehnt, expired = verfallen');
    }

    /** @return array<string, mixed> */
    private function list(State $state, Actor $actor, Request $request): array
    {
        $filter = ['topic' => $request->query('topic', '*') ?: '*', 'search' => \mb_substr($request->query('q'), 0, 100)];
        foreach (['origin', 'source'] as $key) {
            if ($request->query($key) !== '') {
                $filter[$key] = $request->query($key);
            }
        }
        if (\in_array($request->query('own'), ['1', '0'], true)) {
            $filter['own'] = $request->query('own') === '1';
        }
        if ($request->query('since') !== '') {
            $filter['since'] = Clock::parse($request->query('since'));
        }
        $page = Paging::from($request, 100, 200);

        return $page->answer('events', $this->node->events()->each($state, $filter, $page->fetch(), $page->offset), $this->view(...));
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function show(State $state, Actor $actor, Request $request, array $rest): array
    {
        $origin = $request->query('origin');
        $find = fn (array $filter): ?array => $this->node->events()->find($state, $filter + ['id' => $rest[0], 'withdrawn' => true]);
        $event = $origin !== '' ? $find(['origin' => $origin]) : ($find(['own' => true]) ?? $find([]));

        return $this->view($event ?? throw new ProtocolError('not_found', 'Diese Bekanntmachung gibt es hier nicht.'));
    }

    /** @param array<string, mixed> $e @return array<string, mixed> */
    private function view(array $e): array
    {
        return [
            'id' => $e['event_id'], 'origin' => $e['origin'], 'topic' => $e['topic'], 'title' => $e['title'], 'summary' => $e['summary'], 'body' => $e['body'], 'source' => $e['source'], 'data' => Jws::parse($e['jws'], Jws::EVENT)->original('data'), 'time' => $this->time($e['at']),
            'visibility' => $e['visibility'], 'own' => (bool)$e['own'], 'withdrawn' => $e['withdrawn_at'] !== null,
        ];
    }

    /** @return array<string, mixed> */
    private function publish(State $state, Actor $actor, Request $request): array
    {
        $body = self::body($request);
        $source = isset($body['source']) ? $this->node->entities()->local($body['source']) : $actor->entity;
        $options = \array_intersect_key($body, ['visibility' => 1, 'body' => 1, 'id' => 1, 'replaces' => 1]) + (isset($body['audience']) ? ['audience' => \array_values((array)$body['audience'])] : []);
        if (isset($body['expires'])) {
            Clock::parse($body['expires']);
            $options['expires'] = $body['expires'];
        }
        // Leere Objekte im Inneren sollen Objekte bleiben.
        $data = \json_decode($request->body, false, 64, \JSON_BIGINT_AS_STRING)->data ?? new \stdClass();
        if (!$data instanceof \stdClass) {
            throw new ProtocolError('invalid_data', 'Das Feld data muss ein JSON-Objekt sein.', ['field' => 'data']);
        }
        $topic = $body['topic'] ?? '';
        if ($topic === Diplomacy::TOPIC) {
            foreach (['state', 'status'] as $field) {
                if (!\is_string($data->{$field} ?? null)) {
                    throw Api::wrong('data.' . $field);
                }
            }

            return ['id' => $this->node->diplomacy()->declare($state, $actor, $data->state, $data->status, $body['summary'] ?? '', $body['title'] ?? '', $options['id'] ?? null), 'status' => 'published'];
        }
        if (\in_array($topic, Events::OFFICIAL, true)) {
            $this->node->authority()->require($actor, $state->entityId(), self::SCOPE);
        }

        return $this->published($state, $this->node->bulletin()->present($state, $actor, $source, $topic, $body['title'] ?? '', $body['summary'] ?? '', (array)$data, $options));
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function withdraw(State $state, Actor $actor, Request $request, array $rest): array
    {
        $find = fn (): ?array => $this->node->events()->find($state, ['id' => $rest[0], 'own' => true, 'withdrawn' => true]);
        $event = $find() ?? throw new ProtocolError('not_found', 'Diese eigene Bekanntmachung gibt es nicht.');
        $this->node->authority()->require($actor, $event['source']['id'], self::SCOPE);
        if ($event['withdrawn_at'] === null) {
            $this->node->events()->withdraw($state, $actor, $rest[0]);
        }

        return $this->view($find());
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function drafts(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $sources = \array_values(\array_filter($auth['entities'], fn (string $id): bool => $this->node->authority()->may($actor, $id, self::SCOPE)));

        $page = Paging::from($request, 50, 200);

        return $page->answer('drafts', $this->node->bulletin()->eachDraft($state, $sources, $page->fetch(), $page->offset), fn (array $d): array => [
            'id' => $d['id'], 'source' => $d['source'] ?? $state->entityId(), 'occasion' => $this->node->bulletin()->occasionTitle($d['occasion']), 'title' => $d['title'], 'summary' => $d['summary'], 'body' => $d['body'], 'visibility' => $d['visibility'], 'time' => $this->time($d['at']),
            'link' => \is_string($d['data']['link'] ?? null) ? $d['data']['link'] : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function draft(State $state, Actor $actor, string $id): array
    {
        $draft = $this->node->bulletin()->draft($state, $id);
        $this->node->authority()->require($actor, $draft['source'] ?? $state->entityId(), self::SCOPE);

        return $draft;
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function publishDraft(State $state, Actor $actor, Request $request, array $rest): array
    {
        $body = self::body($request);
        $draft = $this->draft($state, $actor, $rest[0]);
        $text = \array_intersect_key($body + $draft, ['title' => 1, 'summary' => 1, 'body' => 1]);

        return $this->published($state, $this->node->bulletin()->publish($state, $actor, $draft['id'], ['title' => $text['title'], 'summary' => $text['summary'], 'body' => $text['body']], $body['visibility'] ?? $draft['visibility']));
    }

    /** @return array{id: string, status: string} */
    private function published(State $state, string $id): array
    {
        return ['id' => $id, 'status' => $this->node->bulletin()->statusOf($state, $id)];
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function discard(State $state, Actor $actor, Request $request, array $rest): array
    {
        $draft = $this->draft($state, $actor, $rest[0]);
        $this->node->bulletin()->discard($state, $draft['id']);

        return ['id' => $draft['id']];
    }
}
