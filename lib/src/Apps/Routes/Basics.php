<?php

declare(strict_types=1);

namespace MuLink\Apps\Routes;

use MuLink\Apps\Api;
use MuLink\Apps\OpenApi;
use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Cases\Definition;
use MuLink\Cases\Todo;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Services\Alert;
use MuLink\Support\ProtocolError;

/**
 * Zugang, Lage, Meldungen und Vorgangsarten.
 */
final class Basics extends Section
{
    public function add(Api $api): void
    {
        $group = 'Zugang und Lage';
        $api->schema('State', Shape::object(['id!' => Shape::text('Staatskennung'), 'name!' => Shape::text(), 'address!' => Shape::text('Adresse, etwa sorben.example')]));
        $api->schema('Error', Shape::object(['error!' => Shape::object([
            'code!' => Shape::text('Kürzel, etwa invalid_data'), 'message!' => Shape::text('Erklärung für Menschen'), 'temporary!' => Shape::flag('Hilft es, später erneut zu fragen?'), 'details' => Shape::object(['field' => Shape::text('Betroffenes Feld'), 'retryAfter' => Shape::integer('Sekunden bis zum nächsten Versuch')]),
        ])]));
        $api->route('GET', 'openapi', fn (State $state): Response => Response::json((new OpenApi($this->node, $api))->document($state), 200, ['Access-Control-Allow-Origin' => '*']), new Route(
            'Beschreibung der Schnittstelle',
            'Diese Beschreibung nach OpenAPI 3.1, passend zu den eingeschalteten Modulen. Programme können daraus Aufrufe erzeugen.',
            group: $group,
            public: true,
        ));
        $api->route('GET', 'me', $this->me(...), new Route(
            'Eigener Zugang',
            'Für wen die Anwendung handelt und was sie darf. Ein guter erster Aufruf, um den Schlüssel zu prüfen.',
            output: Shape::object([
                'state!' => Shape::ref('State'),
                'app!' => Shape::object(['id!' => Shape::uuid(), 'name!' => Shape::text(), 'scopes!' => Shape::list(Shape::text(), 'Befugnisse'), 'topics!' => Shape::list(Shape::text(), 'Themen für Meldungen'), 'readOnly!' => Shape::flag('Darf der Schlüssel nur lesen?'), 'requestsPerMinute!' => Shape::integer()]),
                'actsFor!' => Shape::list(Shape::ref('Entity'), 'Teilnehmer, für die sie handelt'),
            ]),
            group: $group,
        ));
        $api->route('GET', 'state', $this->state(...), new Route(
            'Eigener Staat',
            'Name, Adresse, öffentliches Profil, eingeschaltete Module und Feeds des Staates.',
            output: Shape::object([
                'id!' => Shape::text(), 'name!' => Shape::text(), 'address!' => Shape::text(), 'profile!' => Shape::object([], 'Öffentliches Profil'), 'modules!' => Shape::list(Shape::object(['id!' => Shape::text(), 'title!' => Shape::text(), 'description!' => Shape::text()])),
                'feeds!' => Shape::nullable(Shape::object(['rss!' => Shape::text(), 'atom!' => Shape::text()], 'Öffentliche Feeds, null: ausgeschaltet')),
            ]),
            group: $group,
        ));
        $api->route('GET', 'overview', $this->overview(...), new Route(
            'Lage',
            'Was gerade Aufmerksamkeit braucht: Punkte des Lageberichts, wartende Vorgänge, ungelesene Post und Entwürfe. Ist ein Bereich aus, steht dort 0. Es erscheint nur, wofür die Befugnisse der Anwendung reichen.',
            output: Shape::object([
                'time!' => Shape::time(), 'counts!' => Shape::object([
                    'waitingCases!' => Shape::integer('Vorgänge, in denen die Anwendung etwas tun kann'), 'openCases!' => Shape::integer('Alle laufenden Vorgänge, die sie lesen darf'), 'unreadMail!' => Shape::integer(), 'drafts!' => Shape::integer('Entwürfe für Nachrichten'),
                ]),
                'alerts!' => Shape::list(Shape::object([
                    'id!' => Shape::text(), 'level!' => Shape::choice(\array_keys(Alert::TONES), 'danger = dringend, warning = bitte ansehen, info = Hinweis'), 'title!' => Shape::text(), 'text!' => Shape::text(), 'since!' => Shape::time(), 'page!' => Shape::text('Seite in der Oberfläche, auf der sich der Punkt erledigen lässt'),
                ])),
            ]),
            group: $group,
        ));
        $api->route('GET', 'stream', $this->stream(...), new Route(
            'Meldungen abholen',
            'Alle Meldungen nach einer Nummer, die älteste zuerst. Merk dir die letzte Nummer und frag damit weiter. Es kommen nur Themen, die der Betreiber erlaubt hat.',
            ['after' => Shape::integer('Nur Meldungen nach dieser Nummer, sonst 0', 0), 'limit' => Shape::integer('Höchstens so viele, ohne Angabe 100', 1, 500)],
            Shape::object([
                'events!' => Shape::list(Shape::object(['id!' => Shape::integer(), 'topic!' => Shape::text(), 'time!' => Shape::time(), 'entities!' => Shape::list(Shape::text()), 'data!' => Shape::object([])]), 'Die Meldungen'),
                'head!' => Shape::integer('Höchste Nummer im Strom'),
            ]),
            example: ['after' => 812],
            group: $group,
        ));
        $group = 'Vorgänge';
        $api->schema('Definition', Shape::object(['type!' => Shape::text('Name der Vorgangsart, etwa visa.application'), 'version!' => Shape::integer(), 'title!' => Shape::text(), 'description' => Shape::text(), 'roles!' => Shape::object([]), 'states!' => Shape::object([]), 'actions!' => Shape::object([])], 'Beschreibung nach Kapitel 05'));
        $api->route('GET', 'definitions', fn (State $state, Actor $actor, Request $request): array => Paging::from($request, null, 200)->cut('definitions', \array_map(static fn (Definition $d): array => $d->data, \array_values($this->node->definitions()->active($state)))), new Route(
            'Vorgangsarten',
            'Alle Vorgangsarten, die in diesem Staat gelten, mit Rollen, Zuständen, Aktionen und Feldern.',
            Paging::input(null, 200),
            Shape::page('definitions', Shape::ref('Definition')),
            group: $group,
        ));
        $api->route('GET', 'definitions/{type}', $this->definition(...), new Route(
            'Eine Vorgangsart',
            'Beschreibung einer Vorgangsart und für jede Aktion die Angaben als JSON Schema. Damit lässt sich ein Formular bauen oder data vor dem Absenden prüfen.',
            output: Shape::object(['definition!' => Shape::ref('Definition'), 'inputs!' => Shape::object([], 'Aktion → JSON Schema für data')]),
            params: ['type' => 'Name der Vorgangsart, etwa visa.application'],
            example: ['type' => 'visa.application'],
            group: $group,
        ));
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function me(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        return [
            'state' => ['id' => $state->id, 'name' => $state->name, 'address' => $state->address],
            'app' => ['id' => $auth['app']['id'], 'name' => $auth['app']['name'], 'scopes' => $auth['app']['scopes'], 'topics' => $auth['app']['topics'], 'readOnly' => $auth['app']['read_only'], 'requestsPerMinute' => $auth['app']['rate_limit']],
            'actsFor' => \array_map(fn (string $id): array => $this->node->entities()->local($id)->reference(), $auth['entities']),
        ];
    }

    /** @return array<string, mixed> */
    private function state(State $state): array
    {
        $modules = [];
        foreach ($this->node->modules()->all() as $id => $module) {
            if ($this->node->modules()->isActive($state, $id)) {
                $modules[] = ['id' => $id, 'title' => $module->manifest['title'], 'description' => (string)($module->manifest['description'] ?? '')];
            }
        }
        $feeds = $this->node->outgoingFeeds();

        return [
            'id' => $state->id, 'name' => $state->name, 'address' => $state->address, 'profile' => $state->profile ?: new \stdClass(), 'modules' => $modules,
            'feeds' => $feeds->isEnabled($state) ? ['rss' => $feeds->url($state), 'atom' => $feeds->url($state, 'atom')] : null,
        ];
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function overview(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $cases = $this->node->cases();
        $waiting = (new Todo($this->node, $state, $actor))->waiting($auth['entities']);
        $holders = fn (string $scope): array => \array_values(\array_filter($auth['entities'], fn (string $id): bool => $this->node->authority()->may($actor, $id, $scope)));

        return [
            'time' => $this->node->clock->iso(),
            'counts' => [
                'waitingCases' => $waiting === ['steps' => [], 'ids' => []] ? 0 : $cases->count($state, ['waiting' => $waiting]),
                'openCases' => $cases->count($state, ['open' => true, 'readable' => $cases->readable($state, $actor, $auth['entities'], fn (Definition $d): bool => $this->node->apps()->hasTopic($auth, $d))]),
                'unreadMail' => $this->node->areas()->isOff($state, 'mail') ? 0 : $this->node->mailbox()->unread($holders('mail.send')),
                'drafts' => $this->node->areas()->isOff($state, 'news') ? 0 : $this->node->bulletin()->countDrafts($state, $holders('events.publish')),
            ],
            'alerts' => \array_map(fn (Alert $a): array => [
                'id' => $a->id, 'level' => $a->tone, 'title' => $a->title, 'text' => $a->text, 'since' => $this->time($a->since), 'page' => $this->node->config->urls->page($a->route, $state),
            ], $this->node->alerts()->visible($state, [$actor], false, false)),
        ];
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function stream(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        return [
            'events' => $this->node->stream()->read($state, (int)$request->query('after', '0'), $auth['app']['topics'], $auth['entities'], \max(1, \min(500, (int)$request->query('limit', '100')))),
            'head' => $this->node->stream()->head($state),
        ];
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function definition(State $state, Actor $actor, Request $request, array $rest): array
    {
        $definition = $this->node->definitions()->active($state)[$rest[0]] ?? throw new ProtocolError('not_found', 'Diese Vorgangsart gibt es hier nicht.');

        return ['definition' => $definition->data, 'inputs' => \array_map(static fn (array $action): array => Shape::fields($action['fields'] ?? []), \array_filter($definition->actions(), static fn (array $action): bool => ($action['internal'] ?? false) !== true))];
    }
}
