<?php

declare(strict_types=1);

namespace MuLink\Apps\Routes;

use MuLink\Apps\Api;
use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Cases\Bulk;
use MuLink\Cases\CaseFile;
use MuLink\Cases\Definition;
use MuLink\Cases\Todo;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Vorgänge lesen, eröffnen und bearbeiten.
 */
final class CaseRoutes extends Section
{
    /** Umfang des Verlaufs in einer Antwort, in Byte. Der Rest folgt mit `after`. */
    private const MAX_ENTRIES = 4194304;

    /** Längere Inhalte stehen nicht in Listen, sondern nur in der Antwort zu dem einen Vorgang. */
    private const MAX_LISTED = 65536;

    private const SCOPE = '<Vorgangsart>.<Aktion>';

    public function add(Api $api): void
    {
        $group = 'Vorgänge';
        $reference = Shape::object(['id!' => Shape::text(), 'name!' => Shape::text(), 'address' => Shape::text(), 'kind' => Shape::text()]);
        $case = [
            'id!' => Shape::uuid(), 'type!' => Shape::text('Vorgangsart'), 'title!' => Shape::text(), 'status!' => Shape::text('Stand, wie in der Vorgangsart genannt'), 'statusTitle!' => Shape::text('Stand in Worten'), 'final!' => Shape::flag('Abgeschlossen?'),
            'seq!' => Shape::integer('Nummer des letzten Eintrags'), 'host!' => Shape::text('Staat, der das Protokoll führt'), 'parties!' => ['type' => 'object', 'description' => 'Rolle → Beteiligte', 'additionalProperties' => Shape::list($reference)],
            'data!' => Shape::nullable(Shape::object([], 'Inhalt der Akte. In Listen null, wenn er sehr lang ist.')), 'pending!' => Shape::nullable(Shape::object([], 'Schritt, den die Gegenseite noch bestätigen muss')),
            'frozen!' => Shape::nullable(Shape::text('Grund, wenn der Vorgang angehalten ist')), 'related!' => Shape::nullable(Shape::uuid('Vorgang, auf den er sich bezieht')), 'openedAt!' => Shape::time(), 'updatedAt!' => Shape::time(),
            'actions!' => Shape::list(Shape::object([
                'action!' => Shape::text(), 'title!' => Shape::text(), 'party!' => Shape::text('Eigener Beteiligter, der sie ausführt'), 'allowed!' => Shape::flag('Reichen die Befugnisse der Anwendung?'), 'fields!' => Shape::list(Shape::object([]), 'Felder wie in der Vorgangsart'),
            ]), 'Was eigene Beteiligte jetzt tun können'),
        ];
        $api->schema('Case', Shape::object($case));
        $entry = Shape::object(['seq!' => Shape::integer(), 'action!' => Shape::text(), 'party!' => Shape::text(), 'actor!' => Shape::nullable(Shape::object([])), 'data!' => Shape::object([]), 'status!' => Shape::text(), 'time!' => Shape::time()]);
        $id = ['id' => 'Kennung des Vorgangs'];
        $step = Shape::uuid('Eigene Kennung des Schritts. Mit derselben Kennung wirkt eine Wiederholung nicht noch einmal.');

        $api->route('GET', 'cases', $this->list(...), new Route(
            'Vorgänge finden',
            'Vorgänge der eigenen Teilnehmer, die zuletzt geänderten zuerst. Zu sehen ist nur, wofür die Befugnisse oder Themen der Anwendung reichen.',
            [
                'type' => Shape::text('Nur diese Vorgangsart, etwa visa.application'), 'status' => Shape::text('Nur dieser Stand'), 'open' => Shape::choice(['1', '0'], '1 = laufend, 0 = abgeschlossen'), 'waiting' => Shape::choice(['1'], '1 = nur Vorgänge, in denen die Anwendung jetzt etwas tun kann'),
                'q' => Shape::text('Teil des Titels'), 'related' => Shape::uuid('Bezieht sich auf diesen Vorgang'), 'updatedAfter' => Shape::time('Nur nach diesem Zeitpunkt geänderte'),
            ] + Paging::input(50, 200),
            Shape::page('cases', Shape::ref('Case')),
            example: ['open' => '1', 'type' => 'visa.application'],
            group: $group,
        ));
        $api->route('GET', 'cases/{id}', $this->show(...), new Route(
            'Einen Vorgang lesen',
            'Die ganze Akte mit Verlauf und den Aktionen, die jetzt möglich sind.',
            ['after' => Shape::integer('Verlauf erst nach diesem Eintrag', 0)],
            Shape::object($case + ['entries!' => Shape::list($entry, 'Verlauf'), 'next' => Shape::integer('Steht nur da, wenn der Verlauf weitergeht. Mit diesem Wert als after kommt der Rest.')]),
            params: $id,
            group: $group,
        ));
        $api->route('GET', 'cases/{id}/evidence', fn (State $state, Actor $actor, Request $request, array $rest, array $auth): Response => Response::file($this->node->cases()->evidenceFile($state, $this->visible($state, $auth, $rest[0])->id)), new Route(
            'Beleg eines Vorgangs',
            'Beweisdatei nach Kapitel 09 mit allen Unterschriften. Jeder kann sie ohne Zugang prüfen.',
            params: $id,
            group: $group,
        ));
        $api->route('POST', 'cases', $this->open(...), new Route(
            'Vorgang eröffnen',
            'Stellt einen Antrag oder beginnt einen anderen Vorgang. Welche Angaben data braucht, zeigt definitions/{type} unter open.',
            [
                'type!' => Shape::text('Vorgangsart, etwa visa.application'), 'parties!' => ['type' => 'object', 'description' => 'Rolle → Kennungen oder Adressen der übrigen Beteiligten', 'additionalProperties' => self::texts('')],
                'data' => Shape::object([], 'Felder der Aktion open'), 'party' => Shape::text(self::PARTY), 'title' => Shape::text('Eigener Titel', 200), 'related' => Shape::uuid('Vorgang, auf den sich dieser bezieht'), 'step' => $step,
            ],
            Shape::ref('Case'),
            '<Vorgangsart>.open',
            example: ['type' => 'visa.application', 'parties' => ['authority' => ['einwanderungsamt@sorben.example']], 'data' => ['purpose' => 'Staatsbesuch', 'arrival' => '2027-02-10'], 'step' => 'd056bbde-e299-47a9-a8ac-b15f0f2e361f'],
            group: $group,
        ));
        $api->route('POST', 'cases/{id}/actions', $this->act(...), new Route(
            'Aktion ausführen',
            'Führt eine Aktion in einem Vorgang aus, etwa erteilen, ablehnen oder nachfragen. Führt ein anderer Staat das Protokoll, ist der Schritt danach meist noch unterwegs und steht in pending.',
            [
                'action!' => Shape::text('Name der Aktion aus actions'), 'data' => Shape::object([], 'Felder der Aktion'), 'seq' => Shape::integer('Nummer des Eintrags, den die Anwendung zuletzt gesehen hat. Ist der Vorgang inzwischen weiter, geschieht nichts.', 0),
                'party' => Shape::text('Eigener Beteiligter, wenn es mehrere gibt'), 'step' => $step,
            ],
            Shape::ref('Case'),
            self::SCOPE,
            'Stellt die Aktion einer eigenen Vorgangsart eine andere Befugnis voran, gilt diese.',
            $id,
            ['action' => 'grant', 'data' => ['validFrom' => '2027-02-10', 'validUntil' => '2027-02-14'], 'seq' => 3, 'step' => '7f1b2c1e-5a0a-4c39-8f0e-3f6a5f0a9d11'],
            $group,
        ));
        $api->route('POST', 'cases/{id}/withdraw', $this->withdraw(...), new Route(
            'Offenen Schritt zurückziehen',
            'Zieht einen Schritt zurück, den die Gegenseite noch nicht bestätigt hat. Er gilt erst als nicht geschehen, wenn sie das bestätigt.',
            output: Shape::ref('Case'),
            scope: self::SCOPE,
            scopeNote: 'Es gilt die Befugnis für den Schritt, der zurückgezogen wird.',
            params: $id,
            group: $group,
        ));
        $api->route('POST', 'cases/actions', $this->bulk(...), new Route(
            'Viele Vorgänge gemeinsam bearbeiten',
            'Führt dieselbe Aktion in bis zu ' . Bulk::MAX . ' Vorgängen aus. Das geht nur mit Aktionen, die nichts oder nur eine Begründung verlangen. Jeder Vorgang wird einzeln geprüft. Was nicht geht, wird übersprungen und nennt den Grund.',
            [
                'action!' => Shape::text('Name der Aktion'), 'cases!' => Shape::list(Shape::object(['id!' => Shape::uuid('Kennung des Vorgangs'), 'seq' => Shape::integer('Nummer des Eintrags, den die Anwendung zuletzt gesehen hat', 0)]), 'Die Vorgänge', Bulk::MAX),
                'reason' => Shape::text('Begründung, wenn die Aktion eine verlangt'), 'role' => Shape::text('Rolle, in der gehandelt wird, wenn es mehrere gibt'), 'step' => Shape::uuid('Eigene Kennung des Durchgangs. Eine Wiederholung mit derselben Kennung wirkt nicht noch einmal.'),
            ],
            Shape::object(['results!' => Shape::list(Shape::object([
                'id!' => Shape::uuid(), 'title!' => Shape::text(), 'result!' => Shape::choice(['done', 'sent', 'skipped', 'left'], 'done = erledigt, sent = wird übermittelt, skipped = übersprungen, left = nicht mehr geschafft, schick es noch einmal'), 'reason!' => Shape::text('Grund, wenn übersprungen'),
            ]))]),
            self::SCOPE,
            example: ['action' => 'accept', 'cases' => [['id' => 'fcd278e2-195b-42ab-a0a7-4e2cc00d73f5', 'seq' => 1]], 'step' => '0c8f1b0e-1f5b-4c0f-9d53-0f2f6c1f7a20'],
            group: $group,
        ));
        $api->route('GET', 'files/{digest}', $this->file(...), new Route(
            'Anhang herunterladen',
            'Inhalt einer Datei aus einem Vorgang oder einer Post. Genau eine der beiden Angaben ist nötig.',
            ['case' => Shape::uuid('Vorgang, in dem die Datei steht'), 'mail' => Shape::integer('Örtliche Nummer der Post, an der sie hängt')],
            null,
            scopeNote: 'Der Vorgang oder die Post muss für die Anwendung sichtbar sein.',
            params: ['digest' => 'Prüfsumme der Datei (SHA-256) aus dem Feld digest'],
            example: ['case' => 'fcd278e2-195b-42ab-a0a7-4e2cc00d73f5'],
            group: $group,
        ));
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function list(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $filter = ['readable' => $this->node->cases()->readable($state, $actor, $auth['entities'], fn (Definition $d): bool => $this->node->apps()->hasTopic($auth, $d)), 'search' => \mb_substr($request->query('q'), 0, 100)];
        foreach (['type', 'status', 'related'] as $key) {
            if ($request->query($key) !== '') {
                $filter[$key] = $request->query($key);
            }
        }
        if (\in_array($request->query('open'), ['1', '0'], true)) {
            $filter['open'] = $request->query('open') === '1';
        }
        if ($request->query('waiting') === '1') {
            $filter['waiting'] = (new Todo($this->node, $state, $actor))->waiting($auth['entities']);
        }
        if ($request->query('updatedAfter') !== '') {
            $filter['updatedAfter'] = Clock::parse($request->query('updatedAfter'));
        }
        $page = Paging::from($request, 50, 200);

        return $page->answer('cases', $this->node->cases()->list($state, $filter, $page->fetch(), $page->offset), fn (CaseFile $case): array => $this->view($state, $case, $actor));
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function show(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $case = $this->visible($state, $auth, $rest[0]);
        $entries = $this->node->cases()->entries($state, $case->id, \max(0, (int)$request->query('after', '0')), self::MAX_ENTRIES);
        $last = $entries === [] ? $case->headSeq : (int)\end($entries)['seq'];

        return $this->view($state, $case, $actor) + ['entries' => \array_map(fn (array $e): array => [
            'seq' => (int)$e['seq'], 'action' => $e['action'], 'party' => $e['party_id'], 'actor' => $e['actor'], 'data' => $e['data'] ?: new \stdClass(), 'status' => $e['status'], 'time' => $this->time($e['at']),
        ], $entries)] + ($last < $case->headSeq ? ['next' => $last] : []);
    }

    /** @param array<string, mixed> $auth */
    private function visible(State $state, array $auth, string $id): CaseFile
    {
        $case = $this->node->cases()->find($state, $id);
        if (
            $case === null || \array_intersect(\array_column($case->ownParties(), 'id'), $auth['entities']) === []
            || (!$this->node->apps()->hasTopic($auth, $case->definition) && !$this->node->cases()->visibleTo($auth['actor'], $case))
        ) {
            throw new ProtocolError('not_found', 'Dieser Vorgang ist für die Anwendung nicht sichtbar.');
        }

        return $case;
    }

    /** @return array<string, mixed> */
    private function view(State $state, CaseFile $case, Actor $actor): array
    {
        $actions = [];
        foreach ($case->ownParties() as $party) {
            foreach ($case->actionsFor($party['role'], $party['id']) as $name => $spec) {
                $actions[] = ['action' => $name, 'title' => $spec['title'], 'party' => $party['id'], 'allowed' => $this->node->cases()->permits($state, $actor, $case->definition, $name, $party['role'], $party['id'], $case->parties), 'fields' => $spec['fields'] ?? []];
            }
        }

        return [
            'id' => $case->id, 'type' => $case->type(), 'title' => $case->title, 'status' => $case->status, 'statusTitle' => $case->statusTitle(), 'final' => $case->final, 'seq' => $case->headSeq, 'host' => $case->hostId, 'parties' => $case->parties,
            'data' => $case->size > self::MAX_LISTED ? null : ($case->record ?: new \stdClass()), 'pending' => $case->pending, 'frozen' => $case->frozen, 'related' => $case->related,
            'openedAt' => $this->time($case->openedAt), 'updatedAt' => $this->time($case->updatedAt), 'actions' => $actions,
        ];
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function open(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $body = self::body($request);
        $parties = [];
        foreach ($body['parties'] ?? [] as $role => $ids) {
            $ids = \is_string($ids) ? [$ids] : $ids;
            foreach (\is_array($ids) ? $ids : throw Api::wrong('parties') as $id) {
                $parties[(string)$role][] = $this->node->entities()->resolve(\is_string($id) ? $id : throw Api::wrong('parties'))->id;
            }
        }
        $type = $body['type'] ?? '';
        $data = $this->complete($state, $this->node->definitions()->active($state)[$type] ?? null, 'open', $body['data'] ?? []);
        $options = \array_intersect_key($body, ['title' => 1, 'related' => 1, 'step' => 1]);

        return $this->view($state, $this->node->cases()->open($state, $actor, $type, $body['party'] ?? $auth['app']['entity_id'], $parties, $data, $options), $actor);
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function act(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $body = self::body($request);
        $party = $body['party'] ?? $auth['app']['entity_id'];
        $case = $this->visible($state, $auth, $rest[0]);
        if (!isset($body['party'])) {
            $own = \array_intersect(\array_column($case->ownParties(), 'id'), $auth['entities']);
            $party = \in_array($party, $own, true) ? $party : (string)\reset($own);
        }
        $action = $body['action'] ?? '';
        $data = $this->complete($state, $case->definition, $action, $body['data'] ?? []);

        return $this->view($state, $this->node->cases()->act($state, $case->id, $actor, $party, $action, $data, $body['step'] ?? null, $body['seq'] ?? null), $actor);
    }

    /**
     * Zwischen Staaten werden unbekannte Felder übergangen. Eine Anwendung erfährt besser gleich von ihrem Tippfehler.
     * Teilnehmer darf sie als Kennung oder Adresse nennen, und bei Geld gilt ohne Angabe die eigene Währung.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function complete(State $state, ?Definition $definition, string $action, array $data): array
    {
        $spec = $definition?->actions()[$action] ?? null;
        if ($spec === null) {
            return $data;
        }
        $fields = \array_column($spec['fields'] ?? [], null, 'name');
        $unknown = \array_diff(\array_map(\strval(...), \array_keys($data)), \array_keys($fields));
        if ($unknown !== []) {
            throw new ProtocolError('invalid_data', "„{$spec['title']}“ kennt das Feld „" . \reset($unknown) . '“ nicht.', ['field' => \reset($unknown)]);
        }

        return $this->values($state, $fields, $data);
    }

    /** @param array<string, array<string, mixed>> $fields @param array<string, mixed> $data @return array<string, mixed> */
    private function values(State $state, array $fields, array $data): array
    {
        foreach ($data as $name => $value) {
            $field = $fields[$name] ?? ['type' => ''];
            $data[$name] = match (true) {
                $field['type'] === 'entity' && \is_string($value) && $value !== '' => \array_intersect_key($this->node->entities()->resolve($value)->reference(), ['id' => 1, 'name' => 1, 'address' => 1]),
                $field['type'] === 'money' && \is_array($value) && !isset($value['issuer']) => $value + ['issuer' => $state->id],
                $field['type'] === 'list' && \is_array($value) => \array_map(fn (mixed $row): mixed => \is_array($row) ? $this->values($state, \array_column($field['fields'], null, 'name'), $row) : $row, $value),
                default => $value,
            };
        }

        return $data;
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function withdraw(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $case = $this->visible($state, $auth, $rest[0]);
        $pending = $case->pending ?? throw new ProtocolError('invalid_transition', 'Es gibt keinen offenen Schritt.');
        if (!$this->node->cases()->permitsPending($state, $actor, $case)) {
            throw UserError::denied('Zurückziehen darf den Schritt nur, wer ihn auch ausführen darf.');
        }
        $this->node->cases()->withdraw($state, $case);

        return $this->view($state, $this->node->cases()->get($state, $case->id), $actor);
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function bulk(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $body = self::body($request);
        $picked = $cases = [];
        foreach ($body['cases'] ?? [] as $item) {
            $id = $item['id'] ?? null;
            if (!Codec::isUuid($id) || !\is_int($item['seq'] ?? 0)) {
                throw Api::wrong('cases');
            }
            $picked[$id] = $item['seq'] ?? null;
        }
        if ($picked === [] || \count($picked) > Bulk::MAX) {
            throw new ProtocolError('invalid_data', $picked === [] ? 'cases nennt keinen Vorgang.' : 'Auf einmal gehen höchstens ' . Bulk::MAX . ' Vorgänge.', ['field' => 'cases']);
        }
        $action = $body['action'] ?? '';
        foreach ($this->node->cases()->list($state, ['ids' => \array_keys($picked)], Bulk::MAX) as $case) {
            if (\array_intersect(\array_column($case->ownParties(), 'id'), $auth['entities']) !== [] && $this->node->cases()->visibleTo($actor, $case)) {
                $cases[$case->id] = $case;
            }
        }
        $step = $body['step'] ?? Codec::uuid();

        return ['results' => (new Bulk($this->node))->run($state, $actor, $picked, $cases, $action, $body['role'] ?? '', $body['reason'] ?? '', static fn (string $id): string => Codec::uuidFrom("{$step}:{$id}"))];
    }

    /** @param list<string> $rest @param array<string, mixed> $auth */
    private function file(State $state, Actor $actor, Request $request, array $rest, array $auth): Response
    {
        $digest = $rest[0];
        if ($request->query('mail') !== '') {
            $this->node->areas()->require($state, 'mail');
            $mail = $this->node->mailbox()->find((int)$request->query('mail'));
            $found = $mail !== null && \in_array($mail['entity_id'], $auth['entities'], true) && $this->node->authority()->may($actor, $mail['entity_id'], 'mail.send') && \in_array($digest, \array_column($mail['attachments'], 'digest'), true);
        } else {
            $found = $this->node->cases()->fileName($state, $this->visible($state, $auth, $request->query('case'))->id, $digest) !== null;
        }
        if (!$found) {
            throw new ProtocolError('not_found', 'Diese Datei gehört nicht zu dem Vorgang oder der Post.');
        }

        return $this->node->blobs()->response($digest, $digest);
    }
}
