<?php

declare(strict_types=1);

namespace MuLink\Cases;

use MuLink\Crypto\Jws;
use MuLink\Crypto\KeyLog;
use MuLink\Federation\Address;
use MuLink\Federation\Profile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Services\Quotas;
use MuLink\Storage\Like;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Vorgangsmaschine. Jeder Vorgang ist eine Kette unterschriebener Einträge. Ein Staat führt das Protokoll und legt
 * die Reihenfolge fest. Alle Beteiligten halten eine vollständige Kopie.
 *
 * Folgen eines Eintrags (Buchungen, Nachweise, Benachrichtigungen) laufen in derselben Datenbanktransaktion wie der
 * Eintrag selbst und deshalb genau einmal.
 */
final class Cases
{
    /** So lange wartet ein Staat nach einer Wiederherstellung höchstens auf den Abgleich mit einem Partner. */
    private const RECONCILE_LIMIT = 86400;

    /** Ab dieser Länge lädt eine Liste den Inhalt einer Akte erst, wenn ihn jemand braucht. */
    private const LONG = 4096;

    /** Größte Akte in Byte: alle aktuellen Felder zusammen, ohne die Inhalte von Dateien. */
    private const MAX_RECORD = 4194304;

    private const SLACK = 1.5;

    /** So viele Arten und Stände passen in eine Abfrage. Mitgebrachte Vorgangsarten kommen zuletzt. */
    private const MAX_KINDS = 5000;

    private const GUEST = "CASE WHEN c.type LIKE '%:%' THEN 1 ELSE 0 END";

    private const ENTRY = 'state_id, case_id, seq, digest, step_id, action, author_id, role, party_id, actor, status, at, recorded_at';

    /** So viele unbekannte Verfasser schlägt eine Nachricht höchstens nach. */
    private const MAX_AUTHORS = 10;

    /** Abgleich mit einem Partner: Vorgänge je Antwort, Antworten am Tag und offene Nachfragen */
    private const LIST_SIZE = 500;
    private const LIST_PAGES = 200;
    private const MAX_QUESTIONS = 1000;

    /** @var array<string, list<callable>> */
    private array $guards = [];

    /** @var array<string, list<callable>> */
    private array $effects = [];

    /** @var array<string, list<callable>> */
    private array $preparers = [];

    /** @var array<string, list<callable>> */
    private array $rejections = [];

    /** @var array<string, list<callable>> */
    private array $entrusted = [];

    /** @var array<string, callable|null> */
    private array $entrustHints = [];

    /** @var array<string, UserError|null> Schritte dieses Aufrufs, die die Gegenseite sofort abgelehnt hat */
    private array $refusals = [];

    /** @var array<string, array<string, mixed>> zuletzt nachgeladene lange Akten */
    private array $contents = [];

    public function __construct(private readonly Node $node)
    {
        $node->messenger()->on('case.step', $this->onStep(...));
        $node->messenger()->on('case.entry', $this->onEntryMessage(...));
        $node->messenger()->on('case.sync', $this->onSync(...));
        $node->messenger()->on('case.list', $this->onList(...));
        $node->messenger()->beforeReceive('case.entry', fn (State $state, array $message) => $this->loadAuthors($state, [$message['body']['entry'] ?? null]));
        foreach (['case.step', 'case.sync'] as $type) {
            $node->messenger()->beforeOutcome($type, fn (State $state, array $receipt) => $this->loadAuthors($state, [
                $receipt['result']['entry'] ?? null, ...(\is_array($receipt['result']['entries'] ?? null) ? $receipt['result']['entries'] : []),
            ]));
        }
        $node->messenger()->onOutcome('case.step', $this->onStepOutcome(...));
        $node->messenger()->onOutcome('case.sync', $this->onSyncOutcome(...));
        $node->messenger()->onOutcome('case.list', $this->onListOutcome(...));
        $node->messenger()->onOutcome('case.entry', $this->onEntryOutcome(...));
    }

    // Erweiterungspunkte für Module. `$type` ist eine Vorgangsart oder `*`.

    /** Prüfung durch den protokollführenden Staat vor der Aufnahme: `fn(State, ?CaseFile, array $step)`. Ablehnen mit ProtocolError. */
    public function guard(string $type, callable $guard): void
    {
        $this->guards[$type][] = $guard;
    }

    /** Folgen eines aufgenommenen Eintrags: `fn(State, CaseFile $after, array $entry)`. */
    public function effect(string $type, callable $effect): void
    {
        $this->effects[$type][] = $effect;
    }

    /** Vor dem Unterschreiben eines eigenen Schritts: `fn(State, ?CaseFile, array $step): array $data`. */
    public function prepare(string $type, callable $prepare): void
    {
        $this->preparers[$type][] = $prepare;
    }

    /** Der protokollführende Staat hat einen eigenen Schritt abgelehnt: `fn(State, CaseFile, array $step, array $error)`. */
    public function rejected(string $type, callable $handler): void
    {
        $this->rejections[$type][] = $handler;
    }

    /**
     * Schritte, die nur eine angeschlossene Anwendung des eigenen Staates macht, niemand in µLink und auch nicht die Software:
     * `fn(State, string $action, string $role, string $partyId, array $parties): ?string`. Das Ergebnis ist der eigene
     * Teilnehmer, bei dem die Anwendung die Befugnis braucht. null: Es gelten die üblichen Regeln.
     *
     * @param (callable(State, string): string)|null $hint sagt allen anderen, wo es stattdessen geht. Bekommt den Titel der Aktion.
     */
    public function entrust(string $type, callable $rule, ?callable $hint = null): void
    {
        $this->entrusted[$type][] = $rule;
        $this->entrustHints[$type] = $hint ?? $this->entrustHints[$type] ?? null;
    }

    /**
     * Macht diesen Schritt nur eine Anwendung? Dann der Teilnehmer, bei dem sie die Befugnis braucht.
     *
     * @param array<string, list<array<string, mixed>>> $parties Rolle → Beteiligte
     */
    public function entrustedTo(State $state, Definition $definition, string $action, string $role, string $partyId, array $parties): ?string
    {
        foreach ($definition->own ? $this->entrusted[$definition->type()] ?? [] : [] as $rule) {
            $keeper = $rule($state, $action, $role, $partyId, $parties);
            if ($keeper !== null) {
                return $keeper;
            }
        }

        return null;
    }

    /** Darf jemand diesen Schritt für einen Teilnehmer machen? @param array<string, list<array<string, mixed>>> $parties */
    public function permits(State $state, Actor $actor, Definition $definition, string $action, string $role, string $partyId, array $parties): bool
    {
        $keeper = $this->entrustedTo($state, $definition, $action, $role, $partyId, $parties);

        return ($keeper === null || $actor->kind === 'app') && $this->node->authority()->may($actor, $keeper ?? $partyId, $definition->scope($action));
    }

    /** Darf jemand den Schritt zurückziehen, der gerade übermittelt wird? */
    public function permitsPending(State $state, Actor $actor, CaseFile $case): bool
    {
        $action = (string)($case->pending['action'] ?? '');
        $party = (string)($case->pending['party'] ?? '');

        return $case->pending !== null && $this->permits($state, $actor, $case->definition, $action, self::roleFor($case, $action, $party), $party, $case->parties);
    }

    private static function roleFor(CaseFile $case, string $action, string $partyId): string
    {
        return $case->roleOf($partyId, (array)($case->definition->action($action)['by'] ?? [])) ?? $case->definition->opener();
    }

    /** @param array<string, list<callable>> $hooks @return list<callable> */
    private static function hooks(array $hooks, string $type): array
    {
        return [...($hooks['*'] ?? []), ...($hooks[$type] ?? [])];
    }

    // Lesen

    public function find(State $state, string $id): ?CaseFile
    {
        $row = $this->node->db->one('SELECT * FROM {case} WHERE state_id = ? AND id = ?', [$state->id, $id]);

        return $row === null ? null : CaseFile::fromRow($row, $this->node->definitions()->byDigest($row['definition']));
    }

    public function get(State $state, string $id): CaseFile
    {
        return $this->find($state, $id) ?? throw UserError::notFound('Der Vorgang');
    }

    /**
     * Darf jemand die Akte lesen? Beteiligte selbst und alle, die für einen Beteiligten mindestens eine Aktion dieser
     * Vorgangsart ausführen dürfen.
     */
    public function visibleTo(Actor $actor, CaseFile $case): bool
    {
        if ($actor->entity === null) {
            return $actor->kind === 'system';
        }
        foreach ($case->ownParties() as $party) {
            if ($this->mayRead($actor, $party['id'], $case->definition)) {
                return true;
            }
        }

        return false;
    }

    private function mayRead(Actor $actor, string $partyId, Definition $definition): bool
    {
        foreach (\array_keys($definition->actions()) as $action) {
            if ($this->node->authority()->knows($actor, $partyId, $definition->scope($action))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Welche Vorgangsarten jemand für welchen Teilnehmer lesen darf, als Filter für `list()`.
     *
     * @param list<string> $entityIds
     * @param callable(Definition): bool $also weitere Erlaubnis, etwa durch ein Thema
     * @return array<string, list<string>> Teilnehmer → Prüfsummen der Beschreibungen
     */
    public function readable(State $state, Actor $actor, array $entityIds, callable $also): array
    {
        $found = [];
        $rows = $entityIds === [] ? [] : $this->node->db->all(
            'SELECT DISTINCT c.definition, p.entity_id, ' . self::GUEST . ' AS guest FROM {case_party} p JOIN {case} c ON c.state_id = p.state_id AND c.id = p.case_id WHERE p.state_id = ? AND p.entity_id IN (' . \implode(',', \array_fill(0, \count($entityIds), '?')) . ') ORDER BY guest, c.definition LIMIT ' . self::MAX_KINDS,
            [$state->id, ...$entityIds]
        );
        foreach ($rows as $row) {
            $definition = $this->node->definitions()->byDigest($row['definition']);
            if ($also($definition) || $this->mayRead($actor, $row['entity_id'], $definition)) {
                $found[$row['entity_id']][] = $row['definition'];
            }
        }

        return $found;
    }

    /**
     * @param array{type?: string|list<string>, category?: string, open?: bool, entities?: list<string>, role?: string, status?: string|list<string>, related?: string, updatedAfter?: int, search?: string, frozen?: bool, readable?: array<string, list<string>>, ids?: list<string>, waiting?: array{steps: list<array{string, string, string, string}>, ids: list<string>}} $filter
     *        role: Rolle, in der einer der `entities` beteiligt ist; waiting: Vorgänge in einem der Stände aus `standing()` oder mit einer der Kennungen
     * @return list<CaseFile>
     */
    public function list(State $state, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = $this->filter($state, $filter);

        return $this->select("{$where} ORDER BY c.updated_at DESC, c.id LIMIT {$limit} OFFSET {$offset}", $params);
    }

    /** Vorgänge ohne lange Angaben. Die lädt erst, wer sie liest. @param list<mixed> $params @return list<CaseFile> */
    private function select(string $where, array $params): array
    {
        $rows = $this->node->db->all(
            'SELECT c.state_id, c.id, c.definition, c.title, c.status, c.final, c.host_id, c.is_host, LENGTH(c.record) AS size, c.head_seq, c.head_digest, c.pending, c.frozen, c.related, c.opened_at, c.updated_at, '
            . \implode(', ', \array_map(static fn (string $column): string => "CASE WHEN LENGTH(c.{$column}) <= " . self::LONG . " THEN c.{$column} END AS {$column}", ['parties', 'record', 'progress'])) . " FROM {case} c WHERE {$where}",
            $params
        );

        return \array_map(fn (array $row): CaseFile => CaseFile::fromRow(
            $row,
            fn (): Definition => $this->node->definitions()->byDigest($row['definition']),
            fn (string $column): array => $this->contents($row['state_id'], $row['id'], (int)$row['head_seq'], $column)
        ), $rows);
    }

    /** Eine lange Spalte eines Vorgangs. Nur wenige bleiben im Speicher. @param 'parties'|'record'|'progress' $column @return array<string, mixed> */
    private function contents(string $stateId, string $caseId, int $seq, string $column): array
    {
        $key = "{$column}/{$stateId}/{$caseId}/{$seq}";
        if (!isset($this->contents[$key])) {
            $value = Codec::stored($this->node->db->value("SELECT {$column} FROM {case} WHERE state_id = ? AND id = ?", [$stateId, $caseId]));
            $this->contents = \array_slice($this->contents, -3, null, true) + [$key => $value];
        }

        return $this->contents[$key];
    }

    /**
     * Wie `list()`, die ältesten zuerst und ab einer Stelle. So lassen sich viele Vorgänge in Häppchen durchgehen, auch
     * wenn sich dabei ihr Stand ändert.
     *
     * @param array<string, mixed> $filter siehe `list()`
     * @param array{int, string} $after Zeitpunkt der Eröffnung und Kennung des letzten Vorgangs
     * @return list<CaseFile>
     */
    public function queue(State $state, array $filter, array $after, int $limit): array
    {
        [$where, $params] = $this->filter($state, $filter);

        return $this->select("{$where} AND (c.opened_at > ? OR (c.opened_at = ? AND c.id > ?)) ORDER BY c.opened_at, c.id LIMIT {$limit}", [...$params, $after[0], $after[0], $after[1]]);
    }

    /**
     * Geht alle passenden Vorgänge durch, die ältesten zuerst. Anders als eine Liste mit Obergrenze übersieht das keinen,
     * nur weil ein anderer Staat viele angelegt hat.
     *
     * @param array<string, mixed> $filter siehe `list()`
     * @return \Generator<int, CaseFile>
     */
    public function each(State $state, array $filter): \Generator
    {
        $after = [0, ''];
        do {
            $cases = $this->queue($state, $filter, $after, 200);
            foreach ($cases as $case) {
                $after = [$case->openedAt, $case->id];
                yield $case;
            }
        } while (\count($cases) === 200);
    }

    /**
     * Vorgangsarten und Stände mit der Zahl der Vorgänge, die häufigsten zuerst, höchstens 200.
     *
     * @param array<string, mixed> $filter siehe `list()`
     * @return list<array{type: string, status: string, title: string, count: int}>
     */
    public function groups(State $state, array $filter): array
    {
        [$where, $params] = $this->filter($state, $filter);
        $rows = $this->node->db->all("SELECT c.type, c.status, MIN(c.definition) AS definition, COUNT(*) AS n FROM {case} c WHERE {$where} GROUP BY c.type, c.status ORDER BY n DESC, c.type, c.status LIMIT 200", $params);

        return \array_map(function (array $row): array {
            $definition = $this->node->definitions()->byDigest($row['definition']);

            return ['type' => $row['type'], 'status' => $row['status'], 'title' => $definition->title() . ': ' . $definition->state($row['status'])['title'], 'count' => (int)$row['n']];
        }, $rows);
    }

    /**
     * In welchen Ständen und Rollen Teilnehmer offene Vorgänge haben. Angehaltene und gerade übermittelte zählen nicht.
     *
     * @param list<string> $entityIds
     * @return list<array{string, string, string, string}> Prüfsumme der Beschreibung, Stand, Rolle, Teilnehmer
     */
    public function standing(State $state, array $entityIds): array
    {
        return $entityIds === [] ? [] : \array_map(static fn (array $r): array => [$r['definition'], $r['status'], $r['role'], $r['entity_id']], $this->node->db->all(
            'SELECT DISTINCT c.definition, c.status, p.role, p.entity_id, ' . self::GUEST . ' AS guest FROM {case_party} p JOIN {case} c ON c.state_id = p.state_id AND c.id = p.case_id'
            . ' WHERE p.state_id = ? AND c.final = 0 AND c.frozen IS NULL AND c.pending IS NULL AND p.entity_id IN (' . \implode(',', \array_fill(0, \count($entityIds), '?')) . ') ORDER BY guest LIMIT ' . self::MAX_KINDS,
            [$state->id, ...$entityIds]
        ));
    }

    /** @param array<string, mixed> $filter siehe `list()` */
    public function count(State $state, array $filter = []): int
    {
        [$where, $params] = $this->filter($state, $filter);

        return (int)$this->node->db->value("SELECT COUNT(*) FROM {case} c WHERE {$where}", $params);
    }

    /**
     * @param array<string, mixed> $filter
     * @return array{string, list<mixed>}
     */
    private function filter(State $state, array $filter): array
    {
        $where = ['c.state_id = ?'];
        $params = [$state->id];
        if (isset($filter['type'])) {
            $types = (array)$filter['type'];
            if ($types === []) {
                return ['1 = 0', []];
            }
            $where[] = 'c.type IN (' . \implode(',', \array_fill(0, \count($types), '?')) . ')';
            \array_push($params, ...$types);
        }
        if (isset($filter['open'])) {
            $where[] = 'c.final = ' . ($filter['open'] ? '0' : '1');
        }
        foreach (['status', 'related'] as $column) {
            if (isset($filter[$column])) {
                $values = (array)$filter[$column];
                $where[] = "c.{$column} IN (" . \implode(',', \array_fill(0, \count($values), '?')) . ')';
                \array_push($params, ...$values);
            }
        }
        if (isset($filter['frozen'])) {
            $where[] = 'c.frozen IS ' . ($filter['frozen'] ? 'NOT NULL' : 'NULL');
        }
        if (isset($filter['updatedAfter'])) {
            $where[] = 'c.updated_at > ?';
            $params[] = $filter['updatedAfter'];
        }
        if (($filter['search'] ?? '') !== '') {
            $where[] = "LOWER(c.title) LIKE ? ESCAPE '!'";
            $params[] = Like::contains($filter['search']);
        }
        if (isset($filter['entities'])) {
            if ($filter['entities'] === []) {
                return ['1 = 0', []];
            }
            $marks = \implode(',', \array_fill(0, \count($filter['entities']), '?'));
            // Einmal suchen statt für jeden Vorgang einzeln: Das macht bei Tausenden Vorgängen den Unterschied.
            $where[] = "c.id IN (SELECT p.case_id FROM {case_party} p WHERE p.state_id = ? AND p.entity_id IN ({$marks})" . (isset($filter['role']) ? ' AND p.role = ?' : '') . ')';
            \array_push($params, $state->id, ...$filter['entities'], ...(isset($filter['role']) ? [$filter['role']] : []));
        }
        if (isset($filter['ids'])) {
            if ($filter['ids'] === []) {
                return ['1 = 0', []];
            }
            $where[] = 'c.id IN (' . \implode(',', \array_fill(0, \count($filter['ids']), '?')) . ')';
            \array_push($params, ...$filter['ids']);
        }
        if (isset($filter['waiting'])) {
            $any = ['1 = 0'];
            $groups = [];
            foreach ($filter['waiting']['steps'] as [$digest, $status, $role, $entityId]) {
                $groups["{$entityId} {$role}"][$digest][] = $status;
            }
            foreach ($groups as $key => $digests) {
                $stands = [];
                \array_push($params, ...\explode(' ', $key, 2));
                foreach ($digests as $digest => $statuses) {
                    $stands[] = '(c.definition = ? AND c.status IN (' . \implode(',', \array_fill(0, \count($statuses), '?')) . '))';
                    \array_push($params, $digest, ...$statuses);
                }
                $any[] = '(p.entity_id = ? AND p.role = ? AND ' . self::either($stands) . ')';
            }
            $marks = \implode(',', \array_fill(0, \count($filter['waiting']['ids']), '?')) ?: 'NULL';
            \array_push($params, ...$filter['waiting']['ids']);
            $where[] = 'c.final = 0 AND c.frozen IS NULL AND c.pending IS NULL';
            $where[] = '(EXISTS (SELECT 1 FROM {case_party} p WHERE p.state_id = c.state_id AND p.case_id = c.id AND ' . self::either($any) . ") OR c.id IN ({$marks}))";
        }
        if (isset($filter['readable'])) {
            $any = ['1 = 0'];
            $groups = [];
            foreach ($filter['readable'] as $entityId => $digests) {
                $groups[\implode(' ', $digests)][] = $entityId;
            }
            foreach ($groups as $digests => $entityIds) {
                $digests = \explode(' ', $digests);
                $any[] = '(c.definition IN (' . \implode(',', \array_fill(0, \count($digests), '?')) . ') AND c.id IN (SELECT p.case_id FROM {case_party} p WHERE p.state_id = ? AND p.entity_id IN ('
                    . \implode(',', \array_fill(0, \count($entityIds), '?')) . ')))';
                \array_push($params, ...$digests, ...[$state->id], ...$entityIds);
            }
            $where[] = self::either($any);
        }

        return [\implode(' AND ', $where), $params];
    }

    /** Verknüpft Bedingungen mit OR. SQLite verträgt höchstens 1000 in einer Reihe, deshalb in Gruppen. @param non-empty-list<string> $conditions */
    private static function either(array $conditions): string
    {
        return '(' . \implode(' OR ', \array_map(static fn (array $part): string => '(' . \implode(' OR ', $part) . ')', \array_chunk($conditions, 100))) . ')';
    }

    /**
     * Einträge in ihrer Reihenfolge.
     *
     * @param int $after nur spätere Einträge
     * @param int|null $bytes Obergrenze für den Umfang, mindestens ein und höchstens 1000 Einträge kommen
     * @return list<array<string, mixed>>
     */
    public function entries(State $state, string $caseId, int $after = 0, ?int $bytes = null): array
    {
        $until = null;
        foreach ($bytes === null ? [] : $this->node->db->all('SELECT seq, LENGTH(data) AS size FROM {case_entry} WHERE state_id = ? AND case_id = ? AND seq > ? ORDER BY seq LIMIT 1000', [$state->id, $caseId, $after]) as $row) {
            $bytes -= (int)$row['size'];
            if ($until !== null && $bytes < 0) {
                break;
            }
            $until = (int)$row['seq'];
        }

        return \array_map(self::entryRow(...), $this->node->db->all(
            'SELECT ' . self::ENTRY . ', data FROM {case_entry} WHERE state_id = ? AND case_id = ? AND seq > ?' . ($until === null ? '' : ' AND seq <= ' . $until) . ' ORDER BY seq',
            [$state->id, $caseId, $after]
        ));
    }

    /**
     * Geht die Einträge eines oder mehrerer Vorgänge in ihrer Reihenfolge durch, Vorgang für Vorgang. Im Speicher steht
     * immer nur ein kleiner Teil.
     *
     * @param string|list<string> $caseIds höchstens 500
     * @param list<string>|null $actions nur diese Aktionen
     * @return \Generator<int, array<string, mixed>>
     */
    public function eachEntry(State $state, string|array $caseIds, ?array $actions = null): \Generator
    {
        $caseIds = (array)$caseIds;
        if ($caseIds === [] || $actions === []) {
            return;
        }
        $marks = static fn (array $values): string => \implode(',', \array_fill(0, \count($values), '?'));
        $where = "state_id = ? AND case_id IN ({$marks($caseIds)})" . ($actions === null ? '' : " AND action IN ({$marks($actions)})") . ' AND (case_id > ? OR (case_id = ? AND seq > ?))';
        $params = [$state->id, ...$caseIds, ...($actions ?? [])];
        $after = ['', 0];
        do {
            $sizes = $this->node->db->all("SELECT case_id, seq, LENGTH(data) AS size FROM {case_entry} WHERE {$where} ORDER BY case_id, seq LIMIT 200", [...$params, $after[0], ...$after]);
            $bytes = $count = 0;
            foreach ($sizes as $row) {
                $bytes += (int)$row['size'];
                if ($count > 0 && $bytes > 2097152) {
                    break;
                }
                $count++;
            }
            foreach ($count === 0 ? [] : $this->node->db->all('SELECT ' . self::ENTRY . ", data FROM {case_entry} WHERE {$where} ORDER BY case_id, seq LIMIT {$count}", [...$params, $after[0], ...$after]) as $row) {
                yield self::entryRow($row);
            }
            $last = $count === 0 ? null : $sizes[$count - 1];
            $after = $last === null ? $after : [$last['case_id'], (int)$last['seq']];
        } while ($count === 200 || $count < \count($sizes));
    }

    /**
     * Ein Stück des Verlaufs, die neuesten Einträge zuerst. Bei sehr langen Einträgen ist `data` null, `entry()` lädt sie
     * einzeln.
     *
     * @return list<array<string, mixed>>
     */
    public function history(State $state, string $caseId, int $limit, int $offset = 0): array
    {
        $weight = 0;
        $entries = [];
        foreach ($this->node->db->all('SELECT ' . self::ENTRY . ", CASE WHEN LENGTH(data) <= 65536 THEN data END AS data FROM {case_entry} WHERE state_id = ? AND case_id = ? ORDER BY seq DESC LIMIT {$limit} OFFSET {$offset}", [$state->id, $caseId]) as $row) {
            $weight += $row['data'] === null ? 0 : Codec::weight($row['data']);
            $entries[] = self::entryRow($weight > self::MAX_RECORD ? ['data' => null] + $row : $row);
        }

        return $entries;
    }

    /** @return array<string, mixed>|null */
    public function entry(State $state, string $caseId, int $seq): ?array
    {
        $entry = $this->entries($state, $caseId, $seq - 1, 0)[0] ?? null;

        return $entry !== null && (int)$entry['seq'] === $seq ? $entry : null;
    }

    /**
     * Einträge, die ein bestimmtes Textfeld setzen, ohne ihre Angaben.
     *
     * @return list<array{seq: int, at: int, name: string}> name: wer gehandelt hat
     */
    public function entriesWith(CaseFile $case, string $field): array
    {
        $actions = \array_keys(\array_filter($case->definition->actions(), static fn (array $a): bool => \in_array($field, \array_column($a['fields'] ?? [], 'name'), true)));

        // In Texten sind Anführungszeichen maskiert. Dieses Muster trifft deshalb nur echte Felder.
        return $actions === [] ? [] : \array_map(static fn (array $row): array => ['seq' => (int)$row['seq'], 'at' => (int)$row['at'], 'name' => Codec::text(Codec::stored($row['actor'])['name'] ?? null, 255)], $this->node->db->all(
            'SELECT seq, at, actor FROM {case_entry} WHERE state_id = ? AND case_id = ? AND action IN (' . \implode(',', \array_fill(0, \count($actions), '?')) . ') AND data LIKE ? ORDER BY seq',
            [$case->stateId, $case->id, ...$actions, '%"' . $field . '":"%']
        ));
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function entryRow(array $row): array
    {
        return ['actor' => Codec::stored($row['actor']), 'data' => $row['data'] === null ? null : Codec::stored($row['data'])] + $row;
    }

    // Eigene Schritte

    /**
     * Eröffnet einen Vorgang.
     *
     * @param array<string, list<string>> $parties Rolle → Kennungen, der Eröffnende eingeschlossen
     * @param array<string, mixed> $data
     * @param array{title?: string, related?: string, step?: string, case?: string, language?: string} $options
     */
    public function open(State $state, Actor $actor, string $type, string $partyId, array $parties, array $data, array $options = []): CaseFile
    {
        $definition = $this->node->definitions()->get($type);
        if (isset($options['step'])) {
            $done = $this->node->db->value('SELECT case_id FROM {case_entry} WHERE state_id = ? AND step_id = ?', [$state->id, $options['step']])
                ?? $this->node->db->value('SELECT id FROM {case} WHERE state_id = ? AND pending LIKE ?', [$state->id, '%"step":"' . $options['step'] . '"%']);
            if ($done !== null) {
                $case = $this->get($state, $done);

                return $this->visibleTo($actor, $case) ? $case : throw new UserError('Diese Schrittkennung ist schon vergeben.', 'step');
            }
        }
        if (!$this->node->definitions()->isActive($state, $type)) {
            throw $this->node->areas()->unsupported($state, $definition->title());
        }
        $resolved = [];
        foreach ($definition->roles() as $role => $spec) {
            $ids = \array_values(\array_unique($parties[$role] ?? []));
            if ($role === $definition->opener() && !\in_array($partyId, $ids, true)) {
                \array_unshift($ids, $partyId);
            }
            if ($ids === [] && !($spec['optional'] ?? false)) {
                throw new UserError("Bitte wähle: {$spec['title']}.", 'party_' . $role);
            }
            if (\count($ids) > 1 && !($spec['many'] ?? false)) {
                throw new UserError("Für „{$spec['title']}“ ist nur ein Teilnehmer möglich.", 'party_' . $role);
            }
            foreach ($ids as $id) {
                $entity = $this->node->entities()->find($id) ?? $this->node->entities()->resolve($id);
                if (isset($spec['kinds']) && !\in_array($entity->kind, $spec['kinds'], true)) {
                    throw new UserError("{$entity->name} kommt als „{$spec['title']}“ nicht infrage.", 'party_' . $role);
                }
                $resolved[$role][] = ['state' => $entity->stateId, 'id' => $entity->id, 'name' => $entity->name, 'address' => $entity->address, 'kind' => $entity->kind];
            }
        }
        $title = \trim($options['title'] ?? '') ?: $this->defaultTitle($definition, $data);
        $step = $this->draft($state, $actor, $definition, $options['case'] ?? Codec::uuid(), $options['step'] ?? null, 'open', $definition->opener(), $partyId, $data, $resolved) + [
            'title' => \mb_substr($title, 0, 200),
            'parties' => $resolved,
        ];
        if (isset($options['related'])) {
            $step['related'] = $options['related'];
        }
        if ($definition->isExtension()) {
            $step['definition'] = $definition->data;
        }
        $hostId = $this->hostOf($definition, $step);
        foreach (\array_unique(\array_merge(...\array_map(static fn (array $m): array => \array_column($m, 'state'), \array_values($resolved)))) as $stateId) {
            if ($stateId !== $state->id) {
                $this->node->peers()->requireConnected($state, $stateId);
                $profile = $this->node->discovery()->get($stateId);
                if (!$profile->supports($type, $definition->version()) && !($definition->isExtension() && $profile->supports('cases.generic'))) {
                    throw new UserError("{$profile->name} bietet „{$definition->title()}“ nicht an.");
                }
            }
        }

        return $this->submit($state, $actor, $definition, null, $step, $hostId);
    }

    /** @param array<string, mixed> $data */
    private function defaultTitle(Definition $definition, array $data): string
    {
        $field = $definition->data['subject'] ?? null;
        $subject = \is_string($field) && \is_string($data[$field] ?? null) ? \trim($data[$field]) : '';

        return $subject === '' ? $definition->title() : "{$definition->title()}: {$subject}";
    }

    /**
     * Führt eine Aktion in einem Vorgang aus.
     *
     * @param array<string, mixed> $data
     * @param int|null $expectedSeq Stand, den der Handelnde gesehen hat
     */
    public function act(State $state, string $caseId, Actor $actor, string $partyId, string $action, array $data = [], ?string $stepId = null, ?int $expectedSeq = null): CaseFile
    {
        $case = $this->get($state, $caseId);
        if ($stepId !== null && $this->recorded($state, $caseId, $stepId)) {
            return $case;
        }
        if ($case->frozen !== null) {
            throw new UserError('Dieser Vorgang ist angehalten, weil die Protokolle beider Seiten voneinander abweichen.');
        }
        if ($case->pending !== null) {
            throw new UserError('Ein Schritt wird noch übermittelt. Bitte warte auf die Bestätigung der Gegenseite.');
        }
        $spec = $case->definition->action($action) ?? throw UserError::notFound('Diese Aktion');
        if ($actor->kind === 'system' && !$case->definition->own) {
            throw UserError::denied('Bei einer mitgebrachten Vorgangsart handelt die Software nie von selbst. Hier muss jemand entscheiden.');
        }
        $role = $case->roleOf($partyId, (array)($spec['by'] ?? [])) ?? throw UserError::denied('Dieser Teilnehmer ist an dem Vorgang nicht beteiligt.');
        if ($expectedSeq !== null && $expectedSeq !== $case->headSeq && !($spec['concurrent'] ?? false)) {
            throw new UserError('Der Vorgang hat sich inzwischen geändert. Bitte prüfe den neuen Stand und wiederhole die Aktion.');
        }
        $step = $this->draft($state, $actor, $case->definition, $caseId, $stepId, $action, $role, $partyId, $data, $case->parties);
        $step['base'] = ['seq' => $case->headSeq, 'digest' => $case->headDigest];
        if (isset($spec['pins'])) {
            $step['pins'] = [];
            foreach ($spec['pins'] as $field) {
                $step['pins'][$field] = Codec::digest((string)$case->value($field, ''));
            }
        }

        $this->refusals[$step['step']] = null;
        try {
            $after = $this->submit($state, $actor, $case->definition, $case, $step, $case->hostId);
        } finally {
            $refusal = $this->takeRefusal($step['step']);
        }
        // Antwortet die Gegenseite sofort mit Nein, muss das erfahren, wer gerade davorsitzt. Regeln und Automatik lesen den Stand selbst.
        if ($refusal !== null && $actor->kind !== 'system') {
            throw $refusal;
        }

        return $after;
    }

    /** Steht ein Schritt schon im Protokoll? */
    public function recorded(State $state, string $caseId, string $stepId): bool
    {
        return $this->node->db->value('SELECT 1 FROM {case_entry} WHERE state_id = ? AND case_id = ? AND step_id = ?', [$state->id, $caseId, $stepId]) !== null;
    }

    private function takeRefusal(string $stepId): ?UserError
    {
        $refusal = $this->refusals[$stepId] ?? null;
        unset($this->refusals[$stepId]);

        return $refusal;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, list<array<string, mixed>>> $parties
     * @return array<string, mixed>
     */
    private function draft(State $state, Actor $actor, Definition $definition, string $caseId, ?string $stepId, string $action, string $role, string $partyId, array $data, array $parties): array
    {
        $party = $this->node->entities()->local($partyId);
        if ($party->stateId !== $state->id) {
            throw UserError::denied('Dieser Teilnehmer gehört zu einem anderen Staat.');
        }
        $keeper = $this->entrustedTo($state, $definition, $action, $role, $partyId, $parties);
        $signature = [];
        if ($keeper !== null) {
            $title = (string)$definition->action($action)['title'];
            $hint = $this->entrustHints[$definition->type()] ?? null;
            $hint = $hint === null ? "„{$title}“ übernimmt hier eine eigene Anwendung des Staates. In µLink geht das deshalb nicht." : $hint($state, $title);
            if ($actor->kind !== 'app') {
                throw UserError::denied($hint);
            }
            if ($keeper !== $partyId) {
                if (!$this->node->authority()->may($actor, $keeper, $definition->scope($action))) {
                    throw UserError::denied($hint . ' ' . $this->node->authority()->missing($actor, $keeper, $definition->scope($action)));
                }
                if ($party->status === 'retired') {
                    throw UserError::denied("„{$party->name}“ ist geschlossen und handelt nicht mehr.");
                }
                // Das Protokoll nennt als Beteiligten den Vertretenen. Wer wirklich gehandelt hat, steht deshalb im Namen.
                $signature = ['name' => \mb_substr($this->node->entities()->name($keeper) . " ({$actor->label})", 0, 120)];
            }
        }
        $authority = $this->node->authority()->require($actor, $keeper ?? $partyId, $definition->scope($action));

        return [
            'mulink' => Version::PROTOCOL,
            'case' => $caseId,
            'step' => $stepId ?? Codec::uuid(),
            'type' => $definition->type(),
            'version' => $definition->version(),
            'action' => $action,
            'author' => $state->id,
            'role' => $role,
            'party' => $partyId,
            'actor' => $signature + $actor->signature($authority),
            'time' => $this->node->clock->iso(),
            'base' => null,
            'data' => $data,
        ];
    }

    /** @param array<string, mixed> $step */
    private function submit(State $state, Actor $actor, Definition $definition, ?CaseFile $case, array $step, string $hostId): CaseFile
    {
        $this->node->states()->requireHere($state);
        $spec = $definition->action($step['action']);
        $payer = $this->node->quotas()->payer($actor, $this->node->entities()->local($step['party']));
        $result = $this->node->db->transaction(function () use ($state, $definition, $case, $step, $hostId, $spec, $payer): CaseFile {
            $this->node->db->lock("case:{$state->id}:{$step['case']}");
            foreach (self::hooks($this->preparers, $definition->type()) as $prepare) {
                $step['data'] = $prepare($state, $case, $step) ?? $step['data'];
            }
            try {
                $step['data'] = Fields::check($spec['fields'] ?? [], $step['data']) + self::reserved($spec, $step['data']);
                self::requireContents($spec['fields'] ?? [], $step['data'], $this->filesOf($state, $case));
            } catch (ProtocolError $e) {
                throw UserError::from($e);
            }
            $this->node->quotas()->spend($payer, [
                'steps' => 1, 'files' => \count(\array_filter(Fields::attached($spec['fields'] ?? [], $step['data']), static fn (array $a): bool => isset($a[1]['content']))), 'data' => $payer === null ? 0 : Quotas::size($step['data']),
            ], $definition->category() === 'economy' ? Quotas::TRADE : 1);
            $payload = $step;
            $payload['data'] = $step['data'] === [] ? new \stdClass() : $step['data'];
            $jws = $this->node->states()->sign($state, Jws::STEP, $payload);
            if ($hostId === $state->id) {
                try {
                    $this->append($state, Jws::parse($jws, Jws::STEP));
                } catch (ProtocolError $e) {
                    if ($e->isTemporary()) {
                        throw $e; // Aufgaben im Hintergrund versuchen es später noch einmal.
                    }
                    throw UserError::from($e);
                }

                return $this->get($state, $step['case']);
            }
            // Der eigene Stand muss den Schritt erlauben, sonst lohnt die Übertragung nicht.
            try {
                $this->evaluate($definition, $case, $step, $this->filesOf($state, $case));
            } catch (ProtocolError $e) {
                throw UserError::from($e);
            }
            $now = $this->node->clock->now();
            $pending = ['step' => $step['step'], 'action' => $step['action'], 'party' => $step['party'], 'actor' => $step['actor']['id'] ?? null, 'at' => $now];
            if ($case === null) {
                $this->node->definitions()->store($definition, $state->id);
                $this->createRow($state, $definition, $step, $hostId, '_sending', $pending);
            } else {
                $changed = $this->node->db->run(
                    'UPDATE {case} SET pending = ?, updated_at = ? WHERE state_id = ? AND id = ? AND pending IS NULL AND head_seq = ?',
                    [$pending, $now, $state->id, $case->id, $case->headSeq]
                );
                if ($changed === 0) {
                    throw new UserError('Der Vorgang hat sich inzwischen geändert. Bitte lade die Seite neu.');
                }
            }
            $this->node->messenger()->send($state, $hostId, 'case.step', ['step' => $jws], 'case:' . $step['case']);
            $this->node->fire('case.submitted', ['state' => $state->id, 'case' => $step['case'], 'action' => $step['action']]);

            return $this->get($state, $step['case']);
        });
        $this->node->flush();

        return $this->find($state, $step['case']) ?? $result;
    }

    /**
     * Felder, die der Standard selbst belegt.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function reserved(array $spec, array $data): array
    {
        return isset($spec['issues']) && \is_string($data['credential'] ?? null) ? ['credential' => $data['credential']] : [];
    }

    /** Prüft, ob eine Datei schon mit Inhalt in diesem Vorgang steht. @return callable(string): bool */
    private function filesOf(State $state, ?CaseFile $case): callable
    {
        return fn (string $digest): bool => $case !== null && $this->fileName($state, $case->id, $digest) !== null;
    }

    /** Name einer Datei, die in diesem Vorgang steht, sonst null. Wer den Vorgang lesen darf, darf auch sie lesen. */
    public function fileName(State $state, string $caseId, string $digest): ?string
    {
        if (\preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1) {
            return null;
        }
        $like = '%"digest":"' . $digest . '"%';
        // Solange die Gegenseite die Eröffnung nicht bestätigt hat, gibt es keinen Eintrag. Dann steht alles nur in der Akte.
        $data = $this->node->db->value('SELECT data FROM {case_entry} WHERE state_id = ? AND case_id = ? AND data LIKE ? ORDER BY seq LIMIT 1', [$state->id, $caseId, $like])
            ?? $this->node->db->value('SELECT record FROM {case} WHERE state_id = ? AND id = ? AND head_seq = 0 AND record LIKE ?', [$state->id, $caseId, $like]);
        $found = null;
        $search = static function (array $values) use (&$search, &$found, $digest): void {
            foreach ($values as $value) {
                if (\is_array($value) && ($value['digest'] ?? null) === $digest && \is_string($value['name'] ?? null)) {
                    $found ??= $value['name'];
                } elseif (\is_array($value)) {
                    $search($value);
                }
            }
        };
        $search(Codec::stored($data));

        return $found;
    }

    /**
     * Ohne Inhalt darf ein Schritt nur Dateien nennen, die schon in diesem Vorgang stehen. Sonst käme man allein mit
     * einer Prüfsumme an Dateien aus fremden Vorgängen.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $data
     * @param callable(string): bool $known
     */
    private static function requireContents(array $fields, array $data, callable $known): void
    {
        foreach (Fields::attached($fields, $data) as [$field, $file]) {
            if (!isset($file['content']) && !$known($file['digest'])) {
                throw new ProtocolError('invalid_data', "Der Inhalt von „{$file['name']}“ fehlt.", ['field' => $field]);
            }
        }
    }

    // Protokollführung

    /** Nimmt einen Schritt in das Protokoll auf. Muss in einer Transaktion laufen. @return array{jws: string, new: bool} */
    private function append(State $host, Jws $jws): array
    {
        $step = $this->readStep($jws);
        $this->node->db->lock("case:{$host->id}:{$step['case']}");
        $case = $this->find($host, $step['case']);
        // Wer nicht beteiligt ist, erfährt nichts über den Vorgang, auch nicht durch eine Fehlermeldung.
        if ($case !== null && $step['action'] !== 'open' && !\in_array($step['author'], $case->states(), true)) {
            throw new ProtocolError('not_found', 'Dieser Vorgang ist hier nicht bekannt.');
        }
        $known = $this->node->db->one('SELECT jws FROM {case_entry} WHERE state_id = ? AND case_id = ? AND step_id = ?', [$host->id, $step['case'], $step['step']]);
        if ($known !== null) {
            // Nach einem Schlüsselwechsel trägt derselbe Schritt eine neue Unterschrift und einen neuen Zeitpunkt.
            $before = Jws::parse(Jws::parse($known['jws'], Jws::ENTRY)->payload['step'], Jws::STEP)->payload;
            if (!Codec::same(['time' => null] + $before, ['time' => null] + $jws->payload)) {
                throw new ProtocolError('conflict', 'Diese Schrittkennung wurde schon für einen anderen Inhalt verwendet.');
            }

            return ['jws' => $known['jws'], 'new' => false];
        }
        if ($this->node->db->value('SELECT 1 FROM {withdrawn_step} WHERE state_id = ? AND peer_id = ? AND step_id = ?', [$host->id, $step['author'], $step['step']]) !== null) {
            throw new ProtocolError('withdrawn', 'Dieser Schritt wurde zurückgezogen.');
        }
        if (Clock::parse($step['time']) > $this->node->clock->now() + 600) {
            throw new ProtocolError('invalid_request', 'Der Schritt trägt einen Zeitpunkt in der Zukunft. Prüfe die Uhr des Servers.');
        }
        $this->requireReconciled($host, $case?->states() ?? ($step['action'] === 'open' ? [] : [$step['author']]));
        if ($case === null && $step['action'] !== 'open') {
            throw new ProtocolError('not_found', 'Dieser Vorgang ist hier nicht bekannt.');
        }
        $definition = $this->definitionFor($host, $case, $step);
        if ($case === null) {
            $this->checkWelcome($host, $step['author'], $definition);
            if ($this->hostOf($definition, $step) !== $host->id) {
                throw new ProtocolError('invalid_request', 'Dieser Staat führt das Protokoll dieses Vorgangs nicht.');
            }
            foreach ($step['parties'] as $role => $members) {
                foreach ($members as $member) {
                    if ($member['state'] !== $step['author'] && !$this->node->peers()->isConnected($host, $member['state'])) {
                        throw new ProtocolError('not_connected', "{$host->name} ist mit einem der beteiligten Staaten nicht verbunden.");
                    }
                }
            }
            $this->checkOwnMembers($host, $step['parties']);
            self::checkAddresses($step, $host->id);
        } elseif ($step['action'] === 'open') {
            throw new ProtocolError('conflict', 'Diese Vorgangskennung ist schon vergeben.');
        } elseif (!$case->isHost) {
            throw new ProtocolError('invalid_request', 'Dieser Staat führt das Protokoll dieses Vorgangs nicht.');
        }
        $spec = $definition->action($step['action']) ?? throw new ProtocolError('invalid_transition', 'Diese Aktion gibt es bei dieser Vorgangsart nicht.');
        if ($case !== null) {
            if ($case->frozen !== null) {
                throw new ProtocolError('conflict', 'Der Vorgang ist angehalten.');
            }
            $base = $step['base'] ?? null;
            $current = \is_array($base) && ($base['seq'] ?? null) === $case->headSeq && ($base['digest'] ?? null) === $case->headDigest;
            if (!$current && !($spec['concurrent'] ?? false)) {
                $since = \is_array($base) && \is_int($base['seq'] ?? null) ? \max(0, $base['seq']) : 0;
                if ($since > 0 && ($base['digest'] ?? null) !== $this->node->db->value('SELECT digest FROM {case_entry} WHERE state_id = ? AND case_id = ? AND seq = ?', [$host->id, $case->id, \min($since, $case->headSeq)])) {
                    $since = \min($since, $case->headSeq) - 1; // Der Absender hat hier eine andere Fassung. Er soll beide sehen.
                }
                throw new ProtocolError('conflict', 'Der Vorgang hat sich inzwischen geändert.', ['result' => $this->export($host, $case->id, $since)]);
            }
        }
        [$status, $progress, $record] = $this->evaluate($definition, $case, $step, $this->filesOf($host, $case));
        foreach (self::hooks($this->guards, $definition->type()) as $guard) {
            $guard($host, $case, $step);
        }
        $this->node->definitions()->store($definition, $step['author']);
        $seq = $case === null ? 1 : $case->headSeq + 1;
        $entry = $this->node->states()->sign($host, Jws::ENTRY, [
            'mulink' => Version::PROTOCOL,
            'case' => $step['case'],
            'type' => $definition->type(),
            'version' => $definition->version(),
            'host' => $host->id,
            'seq' => $seq,
            'prev' => $case === null ? null : $case->headDigest,
            'time' => $this->node->clock->iso(),
            'status' => $status,
            'step' => $jws->compact,
        ]);
        $this->record($host, $definition, $case, $step, $entry, $seq, $status, $progress, $record, $host->id);
        $after = $this->get($host, $step['case']);
        foreach ($after->states() as $stateId) {
            if ($stateId !== $host->id && $stateId !== $step['author']) {
                $this->node->messenger()->send($host, $stateId, 'case.entry', ['entry' => $entry], 'case:' . $after->id);
            }
        }

        return ['jws' => $entry, 'new' => true];
    }

    /**
     * Nach einer Wiederherstellung fehlen Einträge, die nur noch die Partner haben. Ein neuer Schritt bekäme eine
     * Nummer, die es dort schon gibt. Höchstens einen Tag lang wartet der Vorgang deshalb auf den Abgleich.
     *
     * @param list<string> $stateIds
     */
    private function requireReconciled(State $host, array $stateIds): void
    {
        $restored = (int)$this->node->settings->get('', 'restored_at', 0);
        if ($restored + self::RECONCILE_LIMIT < $this->node->clock->now()) {
            return;
        }
        foreach (\array_diff($stateIds, [$host->id]) as $stateId) {
            $open = $this->node->db->value(
                "SELECT 1 FROM {message} WHERE state_id = ? AND peer_id = ? AND direction = 'out' AND status = 'queued' AND type IN ('case.list', 'case.sync') LIMIT 1",
                [$host->id, $stateId]
            ) ?? $this->node->db->value('SELECT 1 FROM {job} WHERE unique_key = ?', ["case-list:{$host->id}:{$stateId}"]);
            if ($open !== null) {
                throw new ProtocolError('unavailable', "{$host->name} wurde aus einer Sicherung wiederhergestellt. Der Abgleich mit {$this->node->discovery()->name($stateId)} läuft noch. Bitte versuche es in einigen Minuten noch einmal.");
            }
        }
    }

    /** Liest einen Schritt und prüft seinen Aufbau. Die Unterschrift prüft der Aufrufer. @return array<string, mixed> */
    public function readStep(Jws $jws): array
    {
        $s = $jws->payload;
        if (
            !Version::supports($s['mulink'] ?? null) || !Codec::isUuid($s['case'] ?? null) || !Codec::isUuid($s['step'] ?? null)
            || !\is_string($s['type'] ?? null) || !\is_int($s['version'] ?? null) || !\is_string($s['action'] ?? null)
            || !\is_string($s['role'] ?? null) || !Entity::isId($s['party'] ?? null) || !\is_array($s['data'] ?? null)
            || ($s['author'] ?? null) !== $jws->signer() || !\is_array($s['actor'] ?? null) || !\is_string($s['actor']['name'] ?? null)
        ) {
            throw new ProtocolError('invalid_data', 'Der Schritt ist unvollständig.');
        }
        self::checkActor($s['actor'], $s['author']);
        if (isset($s['base']) && (!\is_array($s['base']) || !\is_int($s['base']['seq'] ?? null) || !\is_string($s['base']['digest'] ?? null))) {
            throw new ProtocolError('invalid_data', 'Der Schritt nennt keinen gültigen Bezug.');
        }
        if (isset($s['pins']) && (!\is_array($s['pins']) || \array_filter($s['pins'], static fn (mixed $v): bool => !\is_string($v)) !== [])) {
            throw new ProtocolError('invalid_data', 'Die bestätigten Fassungen sind ungültig.');
        }
        Clock::parse($s['time'] ?? null);
        if ($s['action'] === 'open') {
            if (!\is_string($s['title'] ?? null) || \mb_strlen($s['title']) > 200 || !\is_array($s['parties'] ?? null)) {
                throw new ProtocolError('invalid_data', 'Dem ersten Schritt fehlen Titel oder Beteiligte.');
            }
            if (isset($s['related']) && !Codec::isUuid($s['related'])) {
                throw new ProtocolError('invalid_data', 'Der Bezug auf einen anderen Vorgang ist ungültig.');
            }
            $total = 0;
            foreach ($s['parties'] as $role => $members) {
                if (!\is_string($role) || !\is_array($members) || !\array_is_list($members) || \count($members) > 50 || ($total += \count($members)) > 100) {
                    throw new ProtocolError('invalid_data', 'Die Liste der Beteiligten ist ungültig.');
                }
                foreach ($members as $member) {
                    if (!\is_array($member) || !Entity::isId($member['id'] ?? null) || ($member['state'] ?? null) !== Entity::stateOf($member['id'])
                        || !\is_string($member['name'] ?? null) || !\is_string($member['address'] ?? '') || !\is_string($member['kind'] ?? '')
                        || \mb_strlen($member['name']) > 255 || \mb_strlen($member['address'] ?? '') > 255 || \strlen($member['kind'] ?? '') > 60) {
                        throw new ProtocolError('invalid_data', 'Die Liste der Beteiligten ist ungültig.');
                    }
                }
            }
        }

        return $s;
    }

    /**
     * Angaben zum Handelnden. Ein Staat nennt nur eigene Figuren.
     */
    public static function checkActor(mixed $actor, string $stateId): void
    {
        if (!\is_array($actor) || !\is_string($actor['name'] ?? null)) {
            throw new ProtocolError('invalid_data', 'Die Angaben zum Handelnden sind ungültig.');
        }
        foreach (['name', 'address', 'office', 'mandate'] as $key) {
            if (!\is_string($actor[$key] ?? '') || \mb_strlen($actor[$key] ?? '') > 255) {
                throw new ProtocolError('invalid_data', 'Die Angaben zum Handelnden sind ungültig.');
            }
        }
        if (isset($actor['id']) && (!Entity::isId($actor['id']) || Entity::stateOf($actor['id']) !== $stateId)) {
            throw new ProtocolError('invalid_data', 'Der Handelnde gehört nicht zum unterzeichnenden Staat.');
        }
    }

    /** @param array<string, mixed> $step */
    private function definitionFor(State $state, ?CaseFile $case, array $step): Definition
    {
        if ($case !== null) {
            if ($case->type() !== $step['type'] || $case->definition->version() !== $step['version']) {
                throw new ProtocolError('conflict', 'Der Schritt nennt eine andere Vorgangsart.');
            }

            return $case->definition;
        }
        $definition = $this->node->definitions()->forStep($step);
        $own = $this->node->definitions()->find($step['type']);
        if ($definition === null || ($own !== null && $own->version() !== $definition->version())) {
            throw new ProtocolError('unsupported', "Die Vorgangsart {$step['type']} in Version {$step['version']} wird hier nicht unterstützt.");
        }
        // An dem Namen hängen hier Prüfungen und Folgen. Sie gelten nur für die eigene Fassung.
        if ($own !== null && !$own->matches($definition)) {
            throw new ProtocolError('conflict', "Die mitgeschickte Beschreibung von „{$own->title()}“ weicht von der hiesigen ab.");
        }
        if ($own === null && $step['author'] !== $state->id) {
            $this->node->definitions()->requireRoom($definition, $step['author']);
        }

        return $own ?? $definition;
    }

    /** @param array<string, mixed> $step */
    public function hostOf(Definition $definition, array $step): string
    {
        if ($definition->host() === 'opener') {
            return $step['author'];
        }

        return $step['parties'][$definition->host()][0]['state'] ?? throw new ProtocolError('invalid_data', 'Der protokollführende Teilnehmer fehlt.');
    }

    /**
     * Berechnet die Folge eines Schritts allein aus der Beschreibung. Beide Seiten kommen zum selben Ergebnis.
     *
     * @param array<string, mixed> $step
     * @param callable(string): bool $hasFile Steht die Datei mit dieser Prüfsumme schon in einem früheren Eintrag?
     * @return array{string, array<string, list<string>>, array<string, mixed>}
     */
    public function evaluate(Definition $definition, ?CaseFile $case, array $step, callable $hasFile): array
    {
        $spec = $definition->action($step['action']) ?? throw new ProtocolError('invalid_transition', 'Diese Aktion gibt es bei dieser Vorgangsart nicht.');
        $parties = $case === null ? $step['parties'] : $case->parties;
        if ($step['action'] === 'open') {
            $this->checkParties($definition, $parties);
            if ($step['role'] !== $definition->opener()) {
                throw new ProtocolError('not_allowed', 'Diese Rolle darf den Vorgang nicht eröffnen.');
            }
        } elseif (!\in_array($step['role'], (array)$spec['by'], true)) {
            throw new ProtocolError('not_allowed', "„{$spec['title']}“ steht dieser Seite nicht zu.");
        }
        $member = null;
        foreach ($parties[$step['role']] ?? [] as $candidate) {
            if ($candidate['id'] === $step['party'] && $candidate['state'] === $step['author']) {
                $member = $candidate;
            }
        }
        if ($member === null) {
            throw new ProtocolError('not_allowed', 'Der Handelnde ist an dem Vorgang nicht beteiligt.');
        }
        // Der Verfasser hat unterschrieben, auf welchen Stand er sich bezieht. Niemand darf den Schritt umsetzen.
        if ($case !== null && !($spec['concurrent'] ?? false) && (($step['base']['seq'] ?? null) !== $case->headSeq || ($step['base']['digest'] ?? null) !== $case->headDigest)) {
            throw new ProtocolError('conflict', 'Der Schritt bezieht sich auf einen anderen Stand des Vorgangs.');
        }
        if ($case !== null && !\in_array($case->status, (array)$spec['from'], true)) {
            throw new ProtocolError('invalid_transition', "„{$spec['title']}“ ist beim Stand „{$case->statusTitle()}“ nicht möglich.");
        }
        $data = Fields::check($spec['fields'] ?? [], $step['data']) + self::reserved($spec, $step['data']);
        self::requireContents($spec['fields'] ?? [], $data, $hasFile);
        foreach ($spec['pins'] ?? [] as $field) {
            if (($step['pins'][$field] ?? null) !== Codec::digest((string)$case?->value($field, ''))) {
                throw new ProtocolError('conflict', 'Die Unterschrift bezieht sich auf eine andere Fassung.');
            }
        }
        $status = $case === null ? '' : $case->status;
        $progress = $case === null ? [] : $case->progress;
        foreach ((array)($spec['resets'] ?? []) as $reset) {
            unset($progress[$reset]);
        }
        if (($spec['when'] ?? '') === 'all') {
            $done = $progress[$step['action']] ?? [];
            if (\in_array($step['party'], $done, true)) {
                throw new ProtocolError('invalid_transition', "„{$spec['title']}“ ist von dieser Seite schon erfolgt.");
            }
            $done[] = $step['party'];
            $progress[$step['action']] = $done;
            $needed = [];
            foreach ((array)$spec['by'] as $role) {
                \array_push($needed, ...\array_column($parties[$role] ?? [], 'id'));
            }
            if (\array_diff($needed, $done) === []) {
                $status = $spec['to'] ?? $status;
            }
        } else {
            $status = $spec['to'] ?? $status;
        }
        $record = $case === null ? [] : \array_diff_key($case->record, \array_flip((array)($spec['clears'] ?? [])));
        foreach ($data as $field => $value) {
            $record[$field] = $value;
        }

        return [$status, $progress, $record];
    }

    /**
     * Beteiligte aus einem dritten Staat brauchen eine Adresse. Nur so finden die übrigen einen Staat, den sie noch nicht
     * kennen. Darauf achtet der Protokollführer. Andere Beteiligte nehmen den Eintrag trotzdem an.
     *
     * @param array<string, mixed> $step
     */
    private static function checkAddresses(array $step, string $hostId): void
    {
        foreach ($step['parties'] as $members) {
            foreach ($members as $member) {
                if ($member['state'] === $step['author'] || $member['state'] === $hostId) {
                    continue;
                }
                try {
                    Address::split($member['address'] ?? '');
                } catch (UserError) {
                    throw new ProtocolError('invalid_data', "Zu {$member['name']} fehlt eine gültige Adresse.");
                }
            }
        }
    }

    /** @param array<string, mixed> $parties */
    private function checkParties(Definition $definition, array $parties): void
    {
        foreach ($parties as $role => $members) {
            if (!isset($definition->roles()[$role])) {
                throw new ProtocolError('invalid_data', "Die Rolle {$role} gibt es bei dieser Vorgangsart nicht.");
            }
        }
        foreach ($definition->roles() as $role => $spec) {
            $count = \count($parties[$role] ?? []);
            if (($count === 0 && !($spec['optional'] ?? false)) || ($count > 1 && !($spec['many'] ?? false)) || $count < (int)($spec['min'] ?? 0)) {
                throw new ProtocolError('invalid_data', "Die Angaben zu „{$spec['title']}“ passen nicht zur Vorgangsart.");
            }
            foreach (isset($spec['kinds']) ? $parties[$role] ?? [] : [] as $member) {
                if (!\in_array($member['kind'] ?? null, $spec['kinds'], true)) {
                    throw new ProtocolError('invalid_data', "{$member['name']} kommt als „{$spec['title']}“ nicht infrage.");
                }
            }
            if (\count(\array_unique(\array_column($parties[$role] ?? [], 'id'))) !== $count) {
                throw new ProtocolError('invalid_data', "Unter „{$spec['title']}“ steht jemand doppelt.");
            }
        }
    }

    /**
     * Speichert einen Eintrag und löst die Folgen aus.
     *
     * @param array<string, mixed> $step
     * @param array<string, list<string>> $progress
     * @param array<string, mixed> $record
     */
    private function record(State $state, Definition $definition, ?CaseFile $case, array $step, string $entry, int $seq, string $status, array $progress, array $record, string $hostId): void
    {
        $now = $this->node->clock->now();
        $digest = Codec::digest($entry);
        if ($case === null) {
            $this->createRow($state, $definition, $step, $hostId, $status, null);
        }
        $spec = $definition->action($step['action']);
        $data = $this->node->blobs()->extract(Fields::check($spec['fields'] ?? [], $step['data']) + self::reserved($spec, $step['data']), $spec['fields'] ?? []);
        $this->node->db->insert('case_entry', [
            'state_id' => $state->id, 'case_id' => $step['case'], 'seq' => $seq, 'digest' => $digest, 'step_id' => $step['step'], 'jws' => $entry, 'action' => $step['action'],
            'author_id' => $step['author'], 'role' => $step['role'], 'party_id' => $step['party'], 'actor' => $step['actor'], 'data' => $data, 'status' => $status,
            'at' => Clock::parse($step['time']), 'recorded_at' => $now,
        ]);
        foreach ($data as $field => $value) {
            $record[$field] = $value;
        }
        $contents = $record === [] ? '{}' : Codec::json($record);
        // Wer nur mitschreibt, ist großzügiger. Jede Software zählt ein wenig anders, und der Eintrag ist schon Protokoll.
        $slack = $hostId === $state->id ? 1 : self::SLACK;
        if (\strlen($contents) > self::MAX_RECORD * $slack || !Codec::isLight($contents, $slack)) {
            throw new ProtocolError('too_large', 'Die Akte dieses Vorgangs wird damit zu groß.');
        }
        $pending = $case?->pending;
        if ($pending !== null && $pending['step'] === $step['step']) {
            $pending = null;
        }
        $spec = $definition->state($status);
        $deadline = null;
        if ($hostId === $state->id && isset($spec['deadline']['field'], $spec['deadline']['action'])) {
            $value = $record[$spec['deadline']['field']] ?? null;
            $deadline = \is_string($value) ? Clock::endOf($value) : null;
        }
        $this->node->db->update('case', [
            'status' => $status, 'final' => $definition->isFinal($status), 'record' => $contents, 'progress' => $progress === [] ? '{}' : $progress,
            'head_seq' => $seq, 'head_digest' => $digest, 'pending' => $pending, 'deadline_at' => $deadline, 'updated_at' => $now,
        ], ['state_id' => $state->id, 'id' => $step['case']]);
        $after = $this->get($state, $step['case']);
        $info = $step + ['seq' => $seq, 'digest' => $digest, 'status' => $status, 'previousStatus' => $case->status ?? ''];
        foreach (self::hooks($this->effects, $definition->type()) as $effect) {
            $effect($state, $after, $info);
        }
        $this->announce($state, $after, $info);
        $this->node->jobs()->add($state->id, 'automation', ['case' => $after->id, 'seq' => $seq]);
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed>|null $pending
     */
    private function createRow(State $state, Definition $definition, array $step, string $hostId, string $status, ?array $pending): void
    {
        $now = $this->node->clock->now();
        $this->node->db->insert('case', [
            'state_id' => $state->id, 'id' => $step['case'], 'type' => $definition->type(), 'version' => $definition->version(), 'definition' => $definition->digest, 'title' => $step['title'],
            'status' => $status, 'final' => false, 'host_id' => $hostId, 'is_host' => $hostId === $state->id,
            // Unbekannte Angaben bleiben im unterschriebenen Schritt stehen. In der Akte zählt nur, was der Standard kennt.
            'parties' => \array_map(static fn (array $members): array => \array_map(static fn (array $m): array => \array_intersect_key($m, ['state' => 1, 'id' => 1, 'name' => 1, 'address' => 1, 'kind' => 1]), $members), $step['parties']),
            'record' => $pending === null ? '{}' : ($this->node->blobs()->extract($step['data'], $definition->action('open')['fields'] ?? []) ?: '{}'), 'progress' => '{}', 'head_seq' => 0, 'head_digest' => '', 'pending' => $pending,
            'related' => $step['related'] ?? null, 'opened_at' => $now, 'updated_at' => $now,
        ]);
        foreach ($step['parties'] as $role => $members) {
            foreach ($members as $member) {
                $this->node->db->insert('case_party', [
                    'state_id' => $state->id, 'case_id' => $step['case'], 'role' => $role, 'party_state' => $member['state'], 'entity_id' => $member['id'],
                    'name' => \mb_substr($member['name'], 0, 120), 'address' => \mb_substr((string)($member['address'] ?? ''), 0, 255),
                ]);
                // Über Teilnehmer dritter Staaten sagt dieser Staat nichts Verlässliches. Sie kommen beim Nachschlagen von dort.
                if ($member['state'] === $step['author']) {
                    $this->node->entities()->mention($member['id'], $member['name'], $member['address'] ?? '', $member['kind'] ?? 'person');
                }
            }
        }
    }

    /** @param array<string, mixed> $step */
    private function announce(State $state, CaseFile $case, array $step): void
    {
        $title = (string)$case->definition->action($step['action'])['title'];
        $actorId = $step['actor']['id'] ?? null;
        $who = $step['actor']['name'];
        $told = [];
        $news = $this->node->extent()->news($state, $case, $step);
        foreach ($news ?? [] as [$entityId, $headline, $text, $route]) {
            $this->node->notifications()->entity($entityId, 'case', $headline, $text, $route, $actorId);
        }
        foreach ($news === null ? $case->ownParties() : [] as $party) {
            $recipients = [$party['id'], ...$this->node->authority()->holdersOf($party['id'], $case->type() . '.' . $step['action'])];
            foreach ($case->actionsFor($party['role'], $party['id']) as $name => $_) {
                \array_push($recipients, ...$this->node->authority()->holdersOf($party['id'], $case->definition->scope($name)));
            }
            foreach (\array_unique($recipients) as $entityId) {
                if ($entityId !== $actorId && !isset($told[$entityId])) {
                    $told[$entityId] = true;
                    $this->node->notifications()->entity($entityId, 'case', "{$case->title}: {$case->statusTitle()}", "{$title} ({$who})", 'vorgaenge/' . $case->id, $actorId);
                }
            }
        }
        $this->node->stream()->add($state, 'case.' . $case->type(), \array_column($case->ownParties(), 'id'), [
            'case' => $case->id, 'type' => $case->type(), 'action' => $step['action'], 'status' => $case->status, 'seq' => $step['seq'], 'title' => $case->title,
            'party' => $step['party'], 'actor' => $step['actor'], 'data' => $this->entryData($state, $case->id, (int)$step['seq']) ?: new \stdClass(),
        ]);
    }

    /** @return array<string, mixed> */
    private function entryData(State $state, string $caseId, int $seq): array
    {
        return Codec::stored($this->node->db->value('SELECT data FROM {case_entry} WHERE state_id = ? AND case_id = ? AND seq = ?', [$state->id, $caseId, $seq]));
    }

    // Kopien der Beteiligten

    /**
     * Übernimmt einen Eintrag des protokollführenden Staates.
     *
     * @return bool ob der Eintrag neu war
     */
    public function ingest(State $state, string $compact): bool
    {
        $entry = Jws::parse($compact, Jws::ENTRY);
        $e = $entry->payload;
        if (
            !Codec::isUuid($e['case'] ?? null) || !\is_int($e['seq'] ?? null) || $e['seq'] < 1 || ($e['host'] ?? null) !== $entry->signer()
            || !\is_string($e['status'] ?? null) || !Version::supports($e['mulink'] ?? null)
        ) {
            throw new ProtocolError('invalid_data', 'Der Protokolleintrag ist unvollständig.');
        }
        $at = Clock::parse($e['time'] ?? null);
        if ($at > $this->node->clock->now() + 600) {
            throw new ProtocolError('invalid_request', 'Der Eintrag trägt einen Zeitpunkt in der Zukunft. Prüfe die Uhr des Servers.');
        }
        $this->node->discovery()->get($entry->signer())->keys->check($entry, $at);
        $stepJws = Jws::parse($e['step'] ?? null, Jws::STEP);
        $step = $this->readStep($stepJws);
        if ($step['case'] !== $e['case'] || $step['type'] !== ($e['type'] ?? null) || $step['version'] !== ($e['version'] ?? null)) {
            throw new ProtocolError('invalid_data', 'Eintrag und Schritt gehören nicht zusammen.');
        }
        $keys = $this->node->discovery()->known($stepJws->signer())?->keys;
        if ($keys === null || !isset($keys->keys[$stepJws->keyName()])) {
            // Ohne geprüfte Unterschrift hat der Eintrag keine Wirkung, sonst könnte der Protokollführer Schritte erfinden.
            throw new ProtocolError('unavailable', 'Der Schlüssel des Verfassers ist hier noch nicht bekannt. Sein Staat ist gerade nicht erreichbar oder nennt ihn nicht.');
        }
        $keys->check($stepJws, Clock::parse($step['time']));

        return $this->node->db->transaction(function () use ($state, $entry, $e, $at, $step, $stepJws, $keys): bool {
            $this->node->db->lock("case:{$state->id}:{$e['case']}");
            $case = $this->find($state, $e['case']);
            if ($case !== null && $case->hostId !== $entry->signer()) {
                // Unbeteiligte erfahren nicht, dass es den Vorgang gibt, und richten nichts an.
                if ($e['seq'] > 1 && !\in_array($entry->signer(), $case->states(), true)) {
                    throw new ProtocolError('gap', 'Es fehlen frühere Einträge.', ['have' => 0]);
                }
                throw new ProtocolError('conflict', 'Ein anderer Staat führt das Protokoll dieses Vorgangs.');
            }
            if ($case !== null && $e['seq'] <= $case->headSeq) {
                $own = $this->node->db->value('SELECT digest FROM {case_entry} WHERE state_id = ? AND case_id = ? AND seq = ?', [$state->id, $e['case'], $e['seq']]);
                if ($own !== $entry->digest()) {
                    $this->freezeLater($state, $case, "Der protokollführende Staat hat für Eintrag {$e['seq']} zwei verschiedene Fassungen unterschrieben.", $entry->compact);
                    throw new ProtocolError('conflict', "Zu Eintrag {$e['seq']} liegt schon eine andere Fassung vor.");
                }

                return false;
            }
            if ($case?->frozen !== null) {
                throw new ProtocolError('conflict', 'Der Vorgang ist hier angehalten.');
            }
            $expected = $case === null || $case->headSeq === 0 ? null : $case->headDigest;
            if ($e['seq'] !== ($case->headSeq ?? 0) + 1) {
                throw new ProtocolError('gap', 'Es fehlen frühere Einträge.', ['have' => $case->headSeq ?? 0]);
            }
            $this->checkRecorded($state, $case, $keys, $stepJws, $at);
            if (($e['prev'] ?? null) !== $expected) {
                if ($expected !== null) {
                    $this->freezeLater($state, $case, "Eintrag {$e['seq']} des protokollführenden Staates schließt nicht an unser Protokoll an.", $entry->compact);
                }
                throw new ProtocolError('conflict', 'Der Eintrag schließt nicht an das vorhandene Protokoll an.');
            }
            $before = $case !== null && $case->headSeq === 0 ? null : $case;
            $definition = $this->definitionFor($state, $before, $step);
            if ($before === null) {
                if ($step['action'] !== 'open' || $this->hostOf($definition, $step) !== $entry->signer()) {
                    throw new ProtocolError('invalid_data', 'Der erste Eintrag ist ungültig.');
                }
                if (!\in_array($state->id, \array_merge(...\array_map(static fn (array $m): array => \array_column($m, 'state'), \array_values($step['parties']))), true)) {
                    throw new ProtocolError('not_allowed', 'Dieser Staat ist an dem Vorgang nicht beteiligt.');
                }
                // Ein fremder Vorgang braucht dieselbe Zulassung wie beim eigenen Protokoll. Eigene kommen nach einer Wiederherstellung zurück.
                if ($case === null && $step['author'] !== $state->id) {
                    $this->checkWelcome($state, $step['author'], $definition);
                    $this->checkOwnMembers($state, $step['parties']);
                }
            }
            try {
                [$status, $progress, $record] = $this->evaluate($definition, $before, $step, $this->filesOf($state, $before));
                if ($status !== $e['status']) {
                    throw new ProtocolError('conflict', 'Der gemeldete Zustand folgt nicht aus der Vorgangsart.');
                }
                if ($this->node->db->value('SELECT 1 FROM {case_entry} WHERE state_id = ? AND case_id = ? AND step_id = ?', [$state->id, $e['case'], $step['step']]) !== null) {
                    throw new ProtocolError('conflict', 'Dieser Schritt steht schon in einem früheren Eintrag.');
                }
            } catch (ProtocolError $error) {
                if ($before !== null) {
                    $this->freezeLater($state, $before, "Eintrag {$e['seq']} des protokollführenden Staates ist nach der Vorgangsart nicht zulässig. {$error->getMessage()}", $entry->compact);
                }
                throw $error;
            }
            $this->node->definitions()->store($definition, $step['author']);
            try {
                // Beim ersten Eintrag wird aus der vorläufigen Akte des Antragstellers die bestätigte.
                $this->record($state, $definition, $case, $step, $entry->compact, $e['seq'], $status, $progress, $record, $entry->signer());
            } catch (ProtocolError $error) {
                if ($before !== null && $error->errorCode === 'too_large') {
                    // Der Eintrag ist erlaubt, nur dieser Staat kann nicht mehr folgen. Anhalten würde den Vorgang für alle beenden.
                    $this->node->defer(function () use ($before, $e): void {
                        foreach ($before->ownParties() as $party) {
                            $this->node->notifications()->entity($party['id'], 'case', "Vorgang zu groß: {$before->title}", "Eintrag {$e['seq']} passt hier nicht mehr in die Akte. Du siehst ab jetzt nicht, wie es weitergeht. Eröffnet am besten einen neuen Vorgang und nennt darin diesen.", 'vorgaenge/' . $before->id);
                        }
                    });
                } elseif ($before !== null && !$error->isTemporary()) {
                    $this->freezeLater($state, $before, "Eintrag {$e['seq']} des protokollführenden Staates ließ sich hier nicht ausführen. {$error->getMessage()}", $entry->compact);
                }
                throw $error;
            }

            return true;
        });
    }

    /**
     * Mit einem inzwischen widerrufenen Schlüssel gelten nur Schritte, die schon vor dem Widerruf im Protokoll standen.
     * Der Zeitpunkt des Eintrags darf dafür nicht hinter den vorigen zurückfallen.
     */
    private function checkRecorded(State $state, ?CaseFile $case, KeyLog $keys, Jws $step, int $at): void
    {
        if (!$keys->isRevoked($step->keyName())) {
            return;
        }
        $keys->checkRecorded($step, $at);
        $previous = $case === null ? null : $this->node->db->value('SELECT jws FROM {case_entry} WHERE state_id = ? AND case_id = ? ORDER BY seq DESC LIMIT 1', [$state->id, $case->id]);
        if ($previous !== null && $at < Clock::parse(Jws::parse($previous, Jws::ENTRY)->payload['time'] ?? null) - 600) {
            throw new ProtocolError('invalid_signature', 'Der Eintrag liegt vor dem vorigen, und der Schlüssel des Verfassers ist widerrufen.');
        }
    }

    /**
     * Lädt fehlende Schlüssel der Verfasser, bevor die Einträge in einer Transaktion geprüft werden. Fehler bleiben hier
     * ohne Folgen: Kennt dieser Staat den Schlüssel danach nicht, lehnt `ingest()` den Eintrag vorläufig ab.
     *
     * Nachgeschlagen wird nur, was der Protokollführer unterschrieben hat, und nur wenige Verfasser je Nachricht. Sonst
     * ließe sich dieser Server als Werkzeug gegen Dritte benutzen.
     *
     * @param list<mixed> $entries
     */
    private function loadAuthors(State $state, array $entries): void
    {
        $asked = [];
        foreach ($entries as $compact) {
            try {
                $entry = Jws::parse($compact, Jws::ENTRY);
                $step = Jws::parse($entry->payload['step'] ?? null, Jws::STEP);
                $id = $step->signer();
                $known = $this->node->discovery()->known($id);
                if (isset($asked[$id]) || isset($known?->keys->keys[$step->keyName()])) {
                    continue;
                }
                $this->node->discovery()->get($entry->signer())->keys->check($entry, Clock::parse($entry->payload['time'] ?? null));
                $asked[$id] = true;
                if (\count($asked) > self::MAX_AUTHORS || !$this->node->limiter()->allow('authors:' . $entry->signer(), self::MAX_AUTHORS * 3, 600)) {
                    break;
                }
                if (!$this->node->limiter()->allow('refresh:' . $id, 5, 600)) {
                    continue;
                }
                if ($known !== null) {
                    $this->node->discovery()->refresh($id);
                    continue;
                }
                $parties = $step->payload['parties'] ?? (\is_string($step->payload['case'] ?? null) ? $this->find($state, $step->payload['case'])?->parties : null);
                foreach (\is_array($parties) ? \array_merge(...\array_values(\array_filter($parties, \is_array(...)))) : [] as $member) {
                    if (\is_array($member) && ($member['state'] ?? null) === $id && \is_string($member['address'] ?? null) && \str_contains($member['address'], '@')) {
                        $this->node->discovery()->find(\explode('@', $member['address'], 2)[1]);
                        break;
                    }
                }
            } catch (ProtocolError | UserError) {
            }
        }
    }

    /** Hält einen Vorgang an. Läuft nach der laufenden Transaktion, weil diese verworfen wird. */
    private function freezeLater(State $state, CaseFile $case, string $why, ?string $evidence = null): void
    {
        if ($case->frozen !== null) {
            return;
        }
        $this->node->defer(function () use ($state, $case, $why, $evidence): void {
            $this->node->db->update('case', ['frozen' => $why, 'updated_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $case->id]);
            if ($evidence !== null) {
                $this->node->audit()->add($state->id, 'system', 'case.conflict', ['case' => $case->id, 'entry' => $evidence]);
            }
            $this->node->notifications()->operators($state->id, 'Widersprüchlicher Vorgang', "{$case->title}: {$why}", 'vorgaenge/' . $case->id);
        });
    }

    /** Hebt eine Sperre auf, nachdem die Betreiber sich geeinigt haben. */
    public function unfreeze(State $state, string $caseId): void
    {
        $this->node->db->update('case', ['frozen' => null], ['state_id' => $state->id, 'id' => $caseId]);
        $this->requestSync($state, $this->get($state, $caseId));
    }

    // Nachrichten

    /** @param array<string, mixed> $message */
    private function onStep(State $state, Profile $peer, array $message): array
    {
        $jws = Jws::parse($message['body']['step'] ?? null, Jws::STEP);
        if ($jws->signer() !== $peer->id) {
            throw new ProtocolError('invalid_signature', 'Der Schritt stammt nicht vom Absender.');
        }
        // Ein Schritt ist vor der Aufnahme ein frisches Objekt. Mit einem widerrufenen Schlüssel gilt er nicht mehr.
        $peer->keys->check($jws, Clock::parse($jws->payload['time'] ?? null), true);

        return ['entry' => $this->append($state, $jws)['jws']];
    }

    /** Nimmt dieser Staat neue Vorgänge dieser Art von diesem Partner an? Laufende Vorgänge betrifft das nicht. */
    private function checkWelcome(State $state, string $peerId, Definition $definition): void
    {
        $type = $definition->type();
        // Mitgebrachte Vorgangsarten, die hier niemand kennt, bearbeitet der Staat von Hand, wenn er diesen Bereich nutzt.
        if ($this->node->definitions()->find($type) === null ? $this->node->areas()->isOff($state, 'foreign') : !$this->node->definitions()->isActive($state, $type)) {
            throw new ProtocolError('unsupported', "{$state->name} bietet „{$definition->title()}“ nicht an.");
        }
        $blocked = $peerId === $state->id ? [] : (array)$this->node->peers()->policy($state, $peerId, 'blockedTypes', []);
        if (\in_array($type, $blocked, true) || \in_array(\explode('.', $type)[0] . '.*', $blocked, true)) {
            throw new ProtocolError('rejected_by_policy', "{$state->name} nimmt diese Vorgangsart von deinem Staat derzeit nicht an.");
        }
    }

    /** @param array<string, list<array<string, mixed>>> $parties */
    private function checkOwnMembers(State $state, array $parties): void
    {
        foreach (\array_merge(...\array_values($parties)) as $member) {
            if ($member['state'] === $state->id) {
                $local = $this->node->entities()->findLocal($member['id']);
                if ($local === null || $local->stateId !== $state->id || $local->status !== 'active') {
                    throw new ProtocolError('unknown_recipient', 'Der angegebene Teilnehmer ist hier nicht bekannt.');
                }
            }
        }
    }

    /** @param array<string, mixed> $message */
    private function onEntryMessage(State $state, Profile $peer, array $message): array
    {
        $entry = Jws::parse($message['body']['entry'] ?? null, Jws::ENTRY);
        if ($entry->signer() !== $peer->id) {
            throw new ProtocolError('invalid_signature', 'Der Eintrag stammt nicht vom Absender.');
        }
        try {
            $this->ingest($state, $entry->compact);
        } catch (ProtocolError $e) {
            if ($e->errorCode === 'gap') {
                $this->node->defer(fn () => $this->node->messenger()->send($state, $peer->id, 'case.sync', ['case' => $entry->payload['case'], 'after' => $e->details['have']], 'sync:' . $entry->payload['case']));
            }
            throw $e;
        }

        return ['seq' => $entry->payload['seq']];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $receipt
     * @param array<string, mixed>|null $error
     */
    private function onStepOutcome(State $state, array $row, ?array $receipt, ?array $error): void
    {
        $step = Jws::parse(Jws::parse($row['jws'], Jws::MESSAGE)->payload['body']['step'], Jws::STEP)->payload;
        if ($error === null) {
            try {
                $entry = $receipt['result']['entry'] ?? null;
                $this->ingest($state, \is_string($entry) ? $entry : throw new ProtocolError('invalid_data', 'Die Antwort enthält keinen Protokolleintrag.'));
            } catch (ProtocolError $e) {
                if ($e->errorCode !== 'gap') {
                    throw $e;
                }
                $this->requestSync($state, $this->get($state, $step['case']));
            }

            return;
        }
        $case = $this->find($state, $step['case']);
        if ($case === null || ($case->pending['step'] ?? null) !== $step['step']) {
            return;
        }
        if ($receipt === null) {
            // Ohne unterschriebene Ablehnung ist offen, ob der Schritt angekommen ist.
            $this->node->db->update('case', ['pending' => $case->pending + ['stalled' => $error['message'] ?? 'Keine Antwort.']], ['state_id' => $state->id, 'id' => $case->id]);

            return;
        }
        $this->reject($state, $case, $step, $error);
        foreach ((array)($receipt['result']['entries'] ?? []) as $entry) {
            if (\is_string($entry)) {
                $this->ingest($state, $entry);
            }
        }
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $error
     */
    private function reject(State $state, CaseFile $case, array $step, array $error): void
    {
        $text = $error['message'] ?? 'Die Gegenseite hat den Schritt abgelehnt.';
        $field = $error['details']['field'] ?? null;
        if (\array_key_exists($step['step'], $this->refusals)) {
            $this->refusals[$step['step']] = new UserError($text, \is_string($field) ? $field : null, 422, ProtocolError::isKnown($error['code'] ?? null) ? $error['code'] : null);
        }
        $set = ['pending' => null, 'updated_at' => $this->node->clock->now()];
        if ($case->headSeq === 0) {
            $set += ['status' => '_rejected', 'final' => true, 'frozen' => null];
            $set['record'] = $case->record + ['_error' => $text];
        }
        $this->node->db->update('case', $set, ['state_id' => $state->id, 'id' => $case->id]);
        foreach (self::hooks($this->rejections, $case->type()) as $handler) {
            $handler($state, $this->get($state, $case->id), $step, $error);
        }
        $this->node->db->insert('audit', ['state_id' => $state->id, 'account_id' => 'system', 'action' => 'case.rejected', 'detail' => ['case' => $case->id, 'action' => $step['action'], 'error' => $error], 'at' => $this->node->clock->now()]);
        foreach ($this->node->extent()->news($state, $this->get($state, $case->id), ['action' => '_rejected'] + $step) ?? [[$step['actor']['id'] ?? $step['party'], "Nicht angenommen: {$case->title}", $text, 'vorgaenge/' . $case->id]] as [$entityId, $headline, $body, $route]) {
            $this->node->notifications()->entity($entityId, 'case', $headline, $body, $route);
        }
        // Hat eine Anwendung für jemanden gehandelt, muss auch sie es erfahren.
        $keeper = $this->entrustedTo($state, $case->definition, $step['action'], self::roleFor($case, $step['action'], $step['party']), $step['party'], $case->parties);
        $this->node->stream()->add($state, 'case.rejected', \array_values(\array_unique(\array_filter([$step['party'], $keeper]))), ['case' => $case->id, 'type' => $case->type(), 'action' => $step['action'], 'error' => $error]);
    }

    /** @param array<string, mixed> $message */
    private function onSync(State $state, Profile $peer, array $message): array
    {
        ['case' => $caseId, 'after' => $after, 'withdraw' => $withdraw] = $message['body'] + ['case' => null, 'after' => null, 'withdraw' => null];
        if (!Codec::isUuid($caseId) || !\is_int($after) || $after < 0 || ($withdraw !== null && !Codec::isUuid($withdraw))) {
            throw new ProtocolError('invalid_data', 'Die Frage nach dem Vorgang ist unvollständig.');
        }
        $case = $this->find($state, $caseId);
        if ($withdraw !== null && $case !== null && $case->hostId !== $state->id && \in_array($peer->id, $case->states(), true)) {
            throw new ProtocolError('invalid_request', 'Einen Schritt nimmt nur zurück, wer das Protokoll führt.');
        }
        $answer = $withdraw === null ? [] : ['withdrawn' => $this->bar($state, $peer->id, $withdraw)];
        if ($case === null || !\in_array($peer->id, $case->states(), true)) {
            return $answer + ['known' => false, 'entries' => []];
        }

        return $answer + ['known' => $case->headSeq > 0] + $this->export($state, $case->id, $after);
    }

    /** Sperrt eine Schrittkennung, falls der Schritt noch nicht im Protokoll steht. */
    private function bar(State $state, string $peerId, string $stepId): bool
    {
        if ($this->node->db->value('SELECT 1 FROM {case_entry} WHERE state_id = ? AND step_id = ? AND author_id = ?', [$state->id, $stepId, $peerId]) !== null) {
            return false;
        }
        $this->node->db->insertIfMissing('withdrawn_step', ['state_id' => $state->id, 'peer_id' => $peerId, 'step_id' => $stepId, 'at' => $this->node->clock->now()]);

        return true;
    }

    /** @return array{entries: list<string>, head: array{seq: int, digest: string}} */
    private function export(State $state, string $caseId, int $after): array
    {
        $entries = [];
        $size = 0;
        foreach ($this->node->db->all('SELECT jws FROM {case_entry} WHERE state_id = ? AND case_id = ? AND seq > ? ORDER BY seq LIMIT 100', [$state->id, $caseId, $after]) as $row) {
            $size += \strlen($row['jws']);
            if ($entries !== [] && $size > 700000) {
                break;
            }
            $entries[] = $row['jws'];
        }
        $case = $this->get($state, $caseId);

        return ['entries' => $entries, 'head' => ['seq' => $case->headSeq, 'digest' => $case->headDigest]];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $receipt
     */
    private function onSyncOutcome(State $state, array $row, ?array $receipt, ?array $error): void
    {
        if ($receipt === null || $error !== null) {
            return;
        }
        $body = Jws::parse($row['jws'], Jws::MESSAGE)->payload['body'];
        $case = $this->find($state, $body['case']);
        if ($case !== null && !\in_array($row['peer_id'], $case->states(), true)) {
            return; // Ein Unbeteiligter hat zu diesem Vorgang nichts zu sagen.
        }
        $entries = \array_filter((array)($receipt['result']['entries'] ?? []), \is_string(...));
        foreach ($entries as $entry) {
            $this->ingest($state, $entry);
        }
        $head = \is_array($receipt['result']['head'] ?? null) ? $receipt['result']['head']['seq'] ?? 0 : 0;
        $now = $this->find($state, $body['case']);
        // Nur wenn die Antwort weitergeholfen hat. Sonst ließe eine falsche Angabe diesen Server endlos fragen.
        if ($entries !== [] && $now !== null && \is_int($head) && $head > $now->headSeq && $now->headSeq > $body['after']) {
            $this->requestSync($state, $now, $row['peer_id']);
        }
        // Die Gegenseite hat den Schritt nicht und nimmt ihn auch nicht mehr an.
        if ($case?->pending !== null && ($body['withdraw'] ?? null) === $case->pending['step'] && ($receipt['result']['withdrawn'] ?? false) === true) {
            if ($now !== null && $now->pending !== null) {
                $this->node->messenger()->cancel($state, 'case:' . $case->id);
                $this->reject($state, $now, ['step' => $case->pending['step'], 'action' => $case->pending['action'], 'party' => $case->pending['party'], 'actor' => ['id' => $case->pending['actor']]], [
                    'code' => 'withdrawn', 'message' => 'Der Schritt wurde zurückgezogen, bevor er wirksam wurde.',
                ]);
            }
        }
    }

    public function requestSync(State $state, CaseFile $case, ?string $from = null): void
    {
        $from ??= $case->isHost ? null : $case->hostId;
        foreach ($from === null ? \array_diff($case->states(), [$state->id]) : [$from] as $stateId) {
            $this->node->messenger()->send($state, $stateId, 'case.sync', ['case' => $case->id, 'after' => $case->headSeq], 'sync:' . $case->id);
        }
    }

    /**
     * Zieht einen hängenden Schritt zurück. Er gilt erst als nicht geschehen, wenn die Gegenseite bestätigt, dass sie
     * ihn nicht hat und auch nicht mehr annimmt.
     */
    public function withdraw(State $state, CaseFile $case): void
    {
        if ($case->pending === null) {
            throw new UserError('Es gibt keinen offenen Schritt.');
        }
        $this->node->db->transaction(function () use ($state, $case): void {
            // Der Schritt darf ab jetzt nicht mehr ankommen, sonst könnte er die Auskunft überholen.
            $this->node->messenger()->cancel($state, 'case:' . $case->id);
            $this->node->messenger()->send($state, $case->hostId, 'case.sync', ['case' => $case->id, 'after' => $case->headSeq, 'withdraw' => $case->pending['step']], 'sync:' . $case->id);
        });
        $this->node->flush();
    }

    /** @param array<string, mixed> $message */
    private function onList(State $state, Profile $peer, array $message): array
    {
        $after = \is_string($message['body']['after'] ?? null) ? $message['body']['after'] : '';
        $rows = $this->node->db->all(
            'SELECT DISTINCT c.id, c.head_seq, c.head_digest, c.host_id FROM {case} c JOIN {case_party} p ON p.state_id = c.state_id AND p.case_id = c.id'
            . ' WHERE c.state_id = ? AND p.party_state = ? AND c.id > ? AND c.head_seq > 0 ORDER BY c.id LIMIT 501',
            [$state->id, $peer->id, $after]
        );
        $more = \count($rows) > 500;
        $rows = \array_slice($rows, 0, 500);

        return [
            'cases' => \array_map(static fn (array $r): array => ['case' => $r['id'], 'seq' => (int)$r['head_seq'], 'digest' => $r['head_digest'], 'host' => $r['host_id']], $rows),
        ] + ($more ? ['next' => \end($rows)['id']] : []);
    }

    /** @param array<string, mixed>|null $receipt */
    private function onListOutcome(State $state, array $row, ?array $receipt, ?array $error): void
    {
        if ($receipt === null || $error !== null) {
            return;
        }
        $cases = \is_array($receipt['result']['cases'] ?? null) ? $receipt['result']['cases'] : [];
        if (\count($cases) > self::LIST_SIZE) {
            throw new ProtocolError('invalid_data', 'Die Antwort nennt mehr als ' . self::LIST_SIZE . ' Vorgänge.');
        }
        $questions = (int)$this->node->db->value("SELECT COUNT(*) FROM {message} WHERE state_id = ? AND peer_id = ? AND direction = 'out' AND status = 'queued' AND type IN ('case.sync', 'case.entry')", [$state->id, $row['peer_id']]);
        $last = Jws::parse($row['jws'], Jws::MESSAGE)->payload['body']['after'] ?? '';
        $done = $last;
        foreach ($cases as $item) {
            if (!\is_array($item) || !Codec::isUuid($item['case'] ?? null) || !\is_int($item['seq'] ?? null) || $item['seq'] < 1) {
                continue;
            }
            if ($questions >= self::MAX_QUESTIONS) {
                // Erst müssen die offenen Fragen hinaus. Danach geht es an dieser Stelle weiter.
                $this->node->jobs()->add($state->id, 'case-list', ['peer' => $row['peer_id'], 'after' => $done], 600, "case-list:{$state->id}:{$row['peer_id']}");

                return;
            }
            $done = $item['case'];
            $case = $this->find($state, $item['case']);
            if ($case !== null && !\in_array($row['peer_id'], $case->states(), true)) {
                // Schweigen würde einem Fremden verraten, dass es den Vorgang gibt. Seine Antwort zählt nicht.
                $this->node->messenger()->send($state, $row['peer_id'], 'case.sync', ['case' => $item['case'], 'after' => 0]);
                $questions++;
                continue;
            }
            $have = $case->headSeq ?? 0;
            if ($item['seq'] > $have) {
                $this->node->messenger()->send($state, $row['peer_id'], 'case.sync', ['case' => $item['case'], 'after' => $have], 'sync:' . $item['case']);
                $questions++;
            } elseif ($case !== null && $case->frozen === null) {
                $own = $this->node->db->value('SELECT digest FROM {case_entry} WHERE state_id = ? AND case_id = ? AND seq = ?', [$state->id, $item['case'], $item['seq']]);
                if ($own !== null && $own !== ($item['digest'] ?? null)) {
                    // Eine Behauptung genügt nicht. Erst die zweite unterschriebene Fassung hält den Vorgang an.
                    $this->node->messenger()->send($state, $row['peer_id'], 'case.sync', ['case' => $case->id, 'after' => $item['seq'] - 1], 'sync:' . $case->id);
                    $questions++;
                } elseif ($case->isHost && $case->headSeq > $item['seq']) {
                    $questions += $this->resend($state, $case, $row['peer_id'], $item['seq']);
                }
            }
        }
        // Die Kennungen steigen von Antwort zu Antwort. Sonst käme der Abgleich nie ans Ende.
        $next = $receipt['result']['next'] ?? null;
        if (Codec::isUuid($next) && \strcmp($next, $last) > 0) {
            $this->askForList($state, $row['peer_id'], $next);
        }
    }

    /** Fragt einen Partner nach seinen Vorgängen hinter einer Kennung. */
    public function askForList(State $state, string $peerId, string $after): void
    {
        if ($this->node->limiter()->allow("case-list:{$state->id}:{$peerId}", self::LIST_PAGES, 86400)) {
            $this->node->messenger()->send($state, $peerId, 'case.list', $after === '' ? [] : ['after' => $after]);
        }
    }

    /** @return int Zahl der Nachrichten */
    private function resend(State $state, CaseFile $case, string $peerId, int $after): int
    {
        $sent = 0;
        $waiting = $this->node->db->value("SELECT COUNT(*) FROM {message} WHERE state_id = ? AND peer_id = ? AND ref = ? AND direction = 'out' AND status = 'queued'", [$state->id, $peerId, 'case:' . $case->id]);
        if ((int)$waiting === 0) {
            foreach ($this->export($state, $case->id, $after)['entries'] as $entry) {
                $this->node->messenger()->send($state, $peerId, 'case.entry', ['entry' => $entry], 'case:' . $case->id);
                $sent++;
            }
        }

        return $sent;
    }

    /** Gleicht alle gemeinsamen Vorgänge mit einem Partner ab, etwa nach einer Wiederherstellung. */
    public function reconcile(State $state, string $peerId): void
    {
        $peer = $this->node->discovery()->known($peerId);
        $common = \array_filter([...\array_keys($this->node->definitions()->active($state)), 'cases.generic'], static fn (string $type): bool => $peer?->capability($type) !== null);
        if ($common === []) {
            return; // Dieser Partner bearbeitet keine Vorgänge.
        }
        if ($this->node->db->value("SELECT 1 FROM {message} WHERE state_id = ? AND direction = 'out' AND peer_id = ? AND type = 'case.list' AND status = 'queued'", [$state->id, $peerId]) !== null) {
            return; // Die Nachfrage von gestern ist noch unterwegs.
        }
        $this->node->messenger()->send($state, $peerId, 'case.list', []);
    }

    /** @param array<string, mixed>|null $error */
    private function onEntryOutcome(State $state, array $row, ?array $receipt, ?array $error): void
    {
        if ($receipt !== null && $error !== null && \in_array($error['code'] ?? '', ['conflict', 'invalid_transition', 'invalid_data', 'invalid_request', 'invalid_signature', 'unknown_key', 'not_allowed'], true)) {
            $entry = Jws::parse(Jws::parse($row['jws'], Jws::MESSAGE)->payload['body']['entry'], Jws::ENTRY)->payload;
            $case = $this->find($state, $entry['case']);
            if ($case !== null) {
                $this->freezeLater($state, $case, $this->node->discovery()->name($row['peer_id']) . " lehnt Eintrag {$entry['seq']} ab: " . ($error['message'] ?? ''));
            }
        } elseif ($receipt !== null && $error !== null) {
            // Der Partner nimmt an diesem Vorgang nicht teil. Der Vorgang bleibt bestehen, aber jemand muss es wissen.
            $entry = Jws::parse(Jws::parse($row['jws'], Jws::MESSAGE)->payload['body']['entry'], Jws::ENTRY)->payload;
            // Eine zu große Akte trifft auch spätere Einträge. Der Partner kann dem Vorgang danach nicht mehr folgen.
            $large = ($error['code'] ?? '') === 'too_large' && $entry['seq'] > 1;
            $case = $entry['seq'] === 1 || $large ? $this->find($state, $entry['case']) : null;
            $text = $this->node->discovery()->name($row['peer_id']) . ': ' . ($error['message'] ?? '') . ($large ? " Eintrag {$entry['seq']} fehlt dort. Eröffnet am besten einen neuen Vorgang und nennt darin diesen." : '');
            foreach ($case?->ownParties() ?? [] as $party) {
                $this->node->notifications()->entity($party['id'], 'case', "Nicht angenommen: {$case->title}", $text, 'vorgaenge/' . $case->id);
            }
        }
    }

    // Fristen

    /** Führt Aktionen aus, deren Frist abgelaufen ist. */
    public function runDeadlines(int $limit = 50): int
    {
        $rows = $this->node->db->all(
            "SELECT state_id, id FROM {case} WHERE deadline_at IS NOT NULL AND deadline_at < ? AND is_host = 1 AND final = 0 AND frozen IS NULL"
            . " AND state_id NOT IN (SELECT id FROM {state} WHERE status = 'moved') ORDER BY deadline_at LIMIT " . $limit,
            [$this->node->clock->now()]
        );
        foreach ($rows as $row) {
            $state = $this->node->states()->get($row['state_id']);
            $case = $this->get($state, $row['id']);
            if (!$case->definition->own) {
                // Eine fremde Beschreibung darf hier niemanden handeln lassen. Die Beteiligten entscheiden selbst.
                $this->node->db->update('case', ['deadline_at' => null], ['state_id' => $state->id, 'id' => $case->id]);
                foreach ($case->ownParties() as $party) {
                    $this->node->notifications()->entity($party['id'], 'case', "Frist abgelaufen: {$case->title}", 'Bei dieser Vorgangsart entscheidest du selbst, wie es weitergeht.', 'vorgaenge/' . $case->id);
                }
                continue;
            }
            try {
                $action = $case->definition->state($case->status)['deadline']['action'];
                foreach ($case->ownParties() as $party) {
                    if (\in_array($party['role'], (array)$case->definition->action($action)['by'], true)) {
                        $this->act($state, $case->id, Actor::system('Fristablauf'), $party['id'], $action);
                        continue 2;
                    }
                }
            } catch (UserError | ProtocolError $e) {
                if ($e instanceof ProtocolError && $e->isTemporary()) {
                    $this->node->db->update('case', ['deadline_at' => $this->node->clock->now() + 600], ['state_id' => $state->id, 'id' => $case->id]);
                    continue;
                }
                $this->node->log($e);
            }
            // Eine Frist, die niemand auslösen kann, darf die übrigen nicht aufhalten.
            $this->node->db->update('case', ['deadline_at' => null], ['state_id' => $state->id, 'id' => $case->id]);
        }

        return \count($rows);
    }

    // Belege

    /**
     * Beleg für einen Vorgang, ganz im Arbeitsspeicher. Er lässt sich ohne die beteiligten Server prüfen.
     *
     * @return array<string, mixed>
     */
    public function evidence(State $state, string $caseId): array
    {
        return Codec::object((string)\stream_get_contents($this->evidenceFile($state, $caseId), null, 0));
    }

    /** Beleg als Datei, für Vorgänge jeder Länge. @return resource */
    public function evidenceFile(State $state, string $caseId): mixed
    {
        $case = $this->get($state, $caseId);
        $entries = function () use ($state, $caseId): \Generator {
            for ($seq = 1; ($jws = $this->node->db->value('SELECT jws FROM {case_entry} WHERE state_id = ? AND case_id = ? AND seq = ?', [$state->id, $caseId, $seq])) !== null; $seq++) {
                yield $jws;
            }
        };
        $head = ['case' => $case->id, 'type' => $case->type(), 'title' => $case->title, 'exportedBy' => $state->id] + ($case->definition->isExtension() ? [] : ['definition' => $case->definition->data]);

        return $this->node->evidence()->write($head, $entries(), $this->node->messenger()->receipts($state, ['ref' => 'case:' . $caseId]));
    }
}
