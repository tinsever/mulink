<?php

declare(strict_types=1);

namespace MuLink\Apps\Routes;

use MuLink\Apps\Api;
use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Services\Diplomacy;
use MuLink\Support\ProtocolError;

/**
 * Partner, Anerkennungen, Adressbuch und Ämter.
 */
final class People extends Section
{
    public function add(Api $api): void
    {
        $status = Shape::choice(\array_keys(Diplomacy::STATUS), 'none = nicht anerkannt, recognized = anerkannt, suspended = ausgesetzt');
        $partner = ['id!' => Shape::text('Staatskennung'), 'name!' => Shape::text(), 'address!' => Shape::text(), 'recognition!' => ['description' => 'Unsere Haltung: none, recognized oder suspended'] + $status, 'theirRecognition!' => ['description' => 'Ihre Haltung zu uns'] + $status];
        $api->schema('Entity', Shape::object(['id!' => Shape::text('Kennung'), 'name!' => Shape::text(), 'address!' => Shape::text('Adresse, etwa mira@navaria.example'), 'kind!' => Shape::text('person, institution, company …'), 'state' => Shape::text('Staatskennung')], 'Ein Teilnehmer: Figur, Behörde, Unternehmen oder Staat'));
        $api->schema('Partner', Shape::object($partner));
        $group = 'Partner';
        $api->route('GET', 'partners', fn (State $state, Actor $actor, Request $request): array => Paging::from($request, null, 200)->cut('partners', $this->node->peers()->connected($state), self::partner(...)), new Route(
            'Verbundene Staaten',
            'Alle Staaten, mit denen eine Verbindung besteht, und die gegenseitige Anerkennung.',
            Paging::input(null, 200),
            Shape::page('partners', Shape::ref('Partner')),
            group: $group,
        ));
        $api->route('GET', 'partners/{id}', $this->show(...), new Route(
            'Ein Partner',
            'Anerkennung mit Begründung und das öffentliche Profil des Staates.',
            output: Shape::object($partner + ['recognitionNote!' => Shape::nullable(Shape::text()), 'theirRecognitionNote!' => Shape::nullable(Shape::text()), 'profile!' => Shape::object([], 'Öffentliches Profil, soweit bekannt')]),
            params: ['id' => 'Staatskennung'],
            group: $group,
        ));
        $api->route('POST', 'partners/{id}/recognition', $this->recognize(...), new Route(
            'Anerkennung erklären',
            'Erklärt öffentlich, wie der eigene Staat zu einem anderen steht. Der andere Staat und alle Abonnenten erfahren davon.',
            ['status!' => $status, 'note' => Shape::text('Begründung', 2000), 'title' => Shape::text('Überschrift, sonst eine passende', 200), 'id' => Shape::uuid('Eigene Kennung, damit eine Wiederholung nichts doppelt tut')],
            Shape::object(['id!' => Shape::uuid('Kennung des Ereignisses')]),
            'diplomacy.recognize',
            'am Staat selbst',
            ['id' => 'Staatskennung'],
            ['status' => 'recognized', 'note' => 'Nach dem Besuch der Präsidentin'],
            $group,
        ));
        $group = 'Adressbuch und Ämter';
        $api->route('GET', 'entities', $this->entities(...), new Route(
            'Adressbuch durchsuchen',
            'Figuren, Behörden, Unternehmen und Staaten, eigene und die der Partner. Mit address kommt genau ein Teilnehmer mit seinem Profil, ein fremder wird bei Bedarf beim Heimatstaat geholt.',
            ['q' => Shape::text('Teil des Namens oder der Adresse'), 'kind' => Shape::text('Nur diese Art: person, institution, company, bank, organization, state'), 'state' => Shape::text('Nur dieser Staat, als Kennung'), 'address' => Shape::text('Genau diese Adresse, etwa mira@navaria.example')] + Paging::input(100, 200),
            Shape::page('entities', Shape::ref('Entity')),
            example: ['q' => 'visum', 'kind' => 'institution'],
            group: $group,
        ));
        $api->route('GET', 'entities/{id}', fn (State $state, Actor $actor, Request $request, array $rest): array => $this->entity($this->node->entities()->resolve($rest[0])), new Route(
            'Ein Teilnehmer',
            'Name, Adresse, Staat und Profil. Fremde werden bei Bedarf beim Heimatstaat geholt.',
            output: Shape::object(['id!' => Shape::text(), 'name!' => Shape::text(), 'address!' => Shape::text(), 'kind!' => Shape::text(), 'state!' => Shape::text(), 'profile!' => Shape::object([])]),
            params: ['id' => 'Kennung oder Adresse'],
            group: $group,
        ));
        $api->route('GET', 'offices', $this->offices(...), new Route(
            'Behörden und Ämter',
            'Alle Behörden des eigenen Staates mit ihren Ämtern und wer sie innehat. Besetzt werden Ämter nur in der Oberfläche.',
            Paging::input(100, 200),
            Shape::page('offices', Shape::object(['institution!' => Shape::ref('Entity'), 'positions!' => Shape::list(Shape::object(['id!' => Shape::uuid(), 'title!' => Shape::text(), 'holders!' => Shape::list(Shape::object(['id!' => Shape::text(), 'name!' => Shape::text(), 'since!' => Shape::time(), 'until!' => Shape::nullable(Shape::time())]))]))])),
            group: $group,
        ));
    }

    /** @param array<string, mixed> $peer @return array<string, mixed> */
    private static function partner(array $peer): array
    {
        return ['id' => $peer['peer_id'], 'name' => $peer['name'], 'address' => $peer['address'], 'recognition' => $peer['recognition'], 'theirRecognition' => $peer['their_recognition']];
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function show(State $state, Actor $actor, Request $request, array $rest): array
    {
        foreach ($this->node->peers()->connected($state) as $peer) {
            if ($peer['peer_id'] === $rest[0]) {
                $known = $this->node->discovery()->known($peer['peer_id']);
                $profile = $known === null ? [] : ['id' => $known->id, 'address' => $known->address, 'name' => $known->name, 'status' => $known->status, 'revision' => $known->revision] + \array_diff_key($known->data, ['endpoints' => 1]);

                return self::partner($peer) + ['recognitionNote' => $peer['recognition_note'], 'theirRecognitionNote' => $peer['their_recognition_note'], 'profile' => $profile ?: new \stdClass()];
            }
        }
        throw new ProtocolError('not_found', 'Mit diesem Staat besteht keine Verbindung.');
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function recognize(State $state, Actor $actor, Request $request, array $rest): array
    {
        $body = self::body($request);

        return ['id' => $this->node->diplomacy()->declare($state, $actor, $rest[0], $body['status'] ?? '', $body['note'] ?? '', $body['title'] ?? '', $body['id'] ?? null)];
    }

    /** @return array<string, mixed> */
    private function entities(State $state, Actor $actor, Request $request): array
    {
        if ($request->query('address') !== '') {
            return $this->entity($this->node->entities()->resolve($request->query('address')));
        }
        $kinds = $request->query('kind') === '' ? null : [$request->query('kind')];
        $page = Paging::from($request, 100, 200);

        return $page->cut('entities', $this->node->entities()->search($state, $request->query('q'), $kinds, $request->query('state') ?: null, \min($page->offset, 10000) + $page->fetch()), static fn (Entity $e): array => $e->reference() + ['state' => $e->stateId]);
    }

    /** @return array<string, mixed> */
    private function entity(Entity $entity): array
    {
        return $entity->reference() + ['state' => $entity->stateId, 'profile' => $entity->profile ?: new \stdClass()];
    }

    /** @return array<string, mixed> */
    private function offices(State $state, Actor $actor, Request $request): array
    {
        $positions = $this->node->authority()->positionsByEntity($state);
        $institutions = \array_values(\array_filter($this->node->entities()->listLocal($state, ['state', 'institution', 'organization']), static fn (Entity $e): bool => $e->status === 'active' && ($e->listed || isset($positions[$e->id]))));

        return Paging::from($request, 100, 200)->cut('offices', $institutions, fn (Entity $e): array => ['institution' => $e->reference(), 'positions' => \array_map(fn (array $p): array => [
            'id' => $p['id'], 'title' => $p['title'], 'holders' => \array_map(fn (array $h): array => ['id' => $h['holder_id'], 'name' => $h['name'], 'since' => $this->time($h['since']), 'until' => $this->time($h['until'])], $p['holders']),
        ], $positions[$e->id] ?? [])]);
    }
}
