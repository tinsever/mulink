<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Einfache Regeln: Erreicht ein Vorgang einen Zustand, führt der Server selbst die nächste Aktion aus.
 */
final class Automations
{
    /** So viele Beispiele zeigt die Vorschau. */
    public const PREVIEW = 10;

    /** Längste Frist einer Regel in Tagen. */
    public const MAX_DAYS = 365;

    /** So viele wartende Vorgänge sieht sich die Vorschau höchstens an. */
    private const LIMIT = 5000;

    /** So viele Vorgänge bearbeitet ein Durchgang am Stück. Danach kommen auch andere Aufgaben an die Reihe. */
    private const CHUNK = 20;

    /** So viele übersprungene Vorgänge nennt ein Durchgang mit Grund. */
    private const REASONS = 50;

    private const LABEL = 'Regel „';

    public function __construct(private readonly Node $node)
    {
        $node->jobs()->on('automation', $this->run(...));
        $node->jobs()->on('automation.backlog', $this->backlog(...));
    }

    /**
     * @param array{states?: list<string>, maxField?: string, maxValue?: string, maxUnit?: string, idleDays?: int} $conditions
     *        idleDays: erst, wenn der Vorgang so viele Tage unverändert blieb
     * @param array<string, mixed> $data
     */
    public function save(State $state, ?string $id, string $title, string $type, string $onStatus, string $partyId, string $action, array $data, array $conditions, bool $active = true): string
    {
        $definition = $this->node->definitions()->get($type);
        $spec = $definition->action($action);
        if ($spec === null || $action === 'open' || !\in_array($onStatus, (array)($spec['from'] ?? []), true)) {
            throw new UserError('Diese Aktion ist in dem gewählten Zustand nicht möglich.', 'action');
        }
        if (isset($conditions['idleDays']) && ($conditions['idleDays'] < 1 || $conditions['idleDays'] > self::MAX_DAYS)) {
            throw new UserError('Möglich sind 1 bis ' . self::MAX_DAYS . ' Tage.', 'idleDays');
        }
        $party = $this->node->entities()->local($partyId);
        $row = [
            'title' => \mb_substr(\trim($title) ?: $definition->title() . ': ' . $spec['title'], 0, 200), 'type' => $type, 'on_status' => $onStatus, 'party_id' => $party->id,
            'conditions' => $conditions === [] ? '{}' : $conditions, 'action' => $action, 'data' => $data === [] ? '{}' : $data, 'active' => $active, 'since' => $this->node->clock->now(),
        ];
        if ($id !== null) {
            $this->node->db->transaction(function () use ($state, $id, $row): void {
                $this->node->db->lock("automation:{$id}");
                // Ein laufender Durchgang gehört zur alten Fassung der Regel und endet hier.
                $pass = $this->get($state, $id)['backlog'] ?? null;
                $stopped = $pass !== null && $pass['finished'] === null ? ['backlog' => ['finished' => $this->node->clock->now(), 'stopped' => true] + $pass] : [];
                $this->node->db->update('automation', $row + $stopped, ['id' => $id, 'state_id' => $state->id]);
            });

            return $id;
        }
        $id = Codec::uuid();
        $this->node->db->insert('automation', ['id' => $id, 'state_id' => $state->id, 'created_at' => $this->node->clock->now()] + $row);

        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function list(State $state): array
    {
        return \array_map(self::row(...), $this->node->db->all('SELECT * FROM {automation} WHERE state_id = ? ORDER BY title', [$state->id]));
    }

    /** @return array<string, mixed>|null */
    public function get(State $state, string $id): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {automation} WHERE state_id = ? AND id = ?', [$state->id, $id]);

        return $row === null ? null : self::row($row);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function row(array $row): array
    {
        $row['conditions'] = Codec::stored($row['conditions']);
        $row['data'] = Codec::stored($row['data']);
        $row['backlog'] = $row['backlog'] === null ? null : Codec::stored($row['backlog']);

        return $row;
    }

    public function remove(State $state, string $id): void
    {
        $this->node->db->delete('automation', ['id' => $id, 'state_id' => $state->id]);
    }

    // Wartende Vorgänge

    /**
     * Vorgänge, die schon vor der Regel in ihrem Stand warteten und auf die sie passt, die ältesten zuerst.
     *
     * @param array<string, mixed> $rule
     * @return array{count: int, later: int, more: bool, cases: list<CaseFile>} later: davon ist die Frist noch nicht um, more: es können mehr sein
     */
    public function waiting(State $state, array $rule): array
    {
        $count = $later = 0;
        $cases = [];
        $after = [0, ''];
        for ($seen = 0; $seen < self::LIMIT; $seen += 500) {
            $chunk = $this->node->cases()->queue($state, self::queued($rule), $after, 500);
            $acted = $this->acted($state, $rule, $chunk);
            foreach ($chunk as $case) {
                $after = [$case->openedAt, $case->id];
                // Bei mitgebrachten Vorgangsarten handelt die Software nie von selbst.
                if (isset($acted[$case->id]) || !$case->definition->own || !$this->fits($state, $rule, $case)) {
                    continue;
                }
                $count++;
                $later += $this->dueAt($rule, $case) > $this->node->clock->now() ? 1 : 0;
                if ($count <= self::PREVIEW) {
                    $cases[] = $case;
                }
            }
            if (\count($chunk) < 500) {
                return ['count' => $count, 'later' => $later, 'more' => false, 'cases' => $cases];
            }
        }

        return ['count' => $count, 'later' => $later, 'more' => true, 'cases' => $cases];
    }

    /** Läuft gerade ein Durchgang? Was einen Tag lang nicht vorankam, gilt als abgebrochen. @param array<string, mixed> $rule */
    public function isRunning(array $rule): bool
    {
        return isset($rule['backlog']) && $rule['backlog']['finished'] === null && $rule['backlog']['at'] > $this->node->clock->now() - 86400;
    }

    /**
     * Wendet eine Regel im Hintergrund auch auf die Vorgänge an, die schon warten.
     *
     * @return bool ob ein neuer Durchgang begonnen hat, sonst läuft schon einer
     */
    public function applyToWaiting(State $state, string $id): bool
    {
        return $this->node->db->transaction(function () use ($state, $id): bool {
            $this->node->db->lock("automation:{$id}");
            $rule = $this->get($state, $id) ?? throw UserError::notFound('Diese Regel');
            if (!(bool)$rule['active']) {
                throw new UserError('Die Regel ist ausgeschaltet. Schalte sie zuerst ein.');
            }
            if ($this->isRunning($rule)) {
                return false;
            }
            $waiting = $this->waiting($state, $rule);
            if ($waiting['count'] === 0) {
                throw new UserError('Gerade wartet kein Vorgang, auf den die Regel passt.');
            }
            $now = $this->node->clock->now();
            $run = Codec::uuid();
            $this->node->db->update('automation', ['backlog' => [
                'run' => $run, 'total' => $waiting['count'], 'more' => $waiting['more'], 'done' => 0, 'sent' => 0, 'later' => 0, 'skipped' => 0, 'reasons' => [],
                'after' => [0, ''], 'started' => $now, 'at' => $now, 'finished' => null, 'stopped' => false,
            ]], ['id' => $id]);
            $this->node->jobs()->add($state->id, 'automation.backlog', ['rule' => $id, 'run' => $run], 0, "automation.backlog:{$run}");

            return true;
        });
    }

    /**
     * Ein Häppchen eines Durchgangs. Der Stand wird nach jedem Vorgang gespeichert. Bricht der Server ab, geht es dort weiter.
     *
     * @param array<string, mixed> $payload
     */
    private function backlog(State $state, array $payload): void
    {
        $id = (string)($payload['rule'] ?? '');
        $run = (string)($payload['run'] ?? '');
        $rule = $this->get($state, $id);
        if ($rule === null || !(bool)$rule['active'] || ($rule['backlog']['run'] ?? '') !== $run || $rule['backlog']['finished'] !== null) {
            return;
        }
        $start = \microtime(true);
        $cases = $this->node->cases()->queue($state, self::queued($rule), $rule['backlog']['after'], self::CHUNK);
        $acted = $this->acted($state, $rule, $cases);
        $handled = 0;
        foreach ($cases as $case) {
            $due = $this->dueAt($rule, $case);
            if ($case->pending !== null) {
                $outcome = ['skipped', 'Ein früherer Schritt wird noch übermittelt.'];
            } elseif (isset($acted[$case->id]) || !$case->definition->own || !$this->fits($state, $rule, $case)) {
                $outcome = null;
            } elseif ($due > $this->node->clock->now()) {
                $this->schedule($state, $rule, $case, $due);
                $outcome = ['later', ''];
            } else {
                $outcome = $this->apply($state, $rule, $case, Codec::uuidFrom("{$run}:{$case->id}"));
            }
            if (!$this->advance($state, $id, $run, $case, $outcome)) {
                return;
            }
            $handled++;
            if (\microtime(true) - $start > 10) {
                break;
            }
        }
        if ($handled < self::CHUNK && $handled === \count($cases)) {
            $this->advance($state, $id, $run, null, null);

            return;
        }
        $this->node->jobs()->add($state->id, 'automation.backlog', ['rule' => $id, 'run' => $run], 0, "automation.backlog:{$run}:{$cases[$handled - 1]->id}");
    }

    /**
     * Hält den Stand eines Durchgangs fest.
     *
     * @param CaseFile|null $case ohne Vorgang ist der Durchgang fertig
     * @param array{string, string}|null $outcome Ergebnis und Grund, null für Vorgänge, auf die die Regel nicht passt
     * @return bool ob der Durchgang weitergeht
     */
    private function advance(State $state, string $id, string $run, ?CaseFile $case, ?array $outcome): bool
    {
        return $this->node->db->transaction(function () use ($state, $id, $run, $case, $outcome): bool {
            $this->node->db->lock("automation:{$id}");
            $pass = $this->get($state, $id)['backlog'] ?? null;
            if ($pass === null || $pass['run'] !== $run || $pass['finished'] !== null) {
                return false;
            }
            $pass['at'] = $this->node->clock->now();
            if ($case === null) {
                $pass['finished'] = $pass['at'];
            } else {
                $pass['after'] = [$case->openedAt, $case->id];
            }
            if ($case !== null && $outcome !== null) {
                $pass[$outcome[0]]++;
                if ($outcome[0] === 'skipped' && \count($pass['reasons']) < self::REASONS) {
                    $pass['reasons'][] = ['case' => $case->id, 'title' => $case->title, 'reason' => \mb_substr($outcome[1], 0, 300)];
                }
            }
            $this->node->db->update('automation', ['backlog' => $pass], ['id' => $id]);

            return $case !== null;
        });
    }

    /** @param array<string, mixed> $rule @return array<string, mixed> Filter für `Cases::queue()` */
    private static function queued(array $rule): array
    {
        return ['type' => $rule['type'], 'status' => $rule['on_status'], 'open' => true, 'frozen' => false, 'entities' => [$rule['party_id']]];
    }

    // Ausführung

    /** @param array<string, mixed> $payload `rule` nennt die eine Regel, deren Frist jetzt um ist */
    private function run(State $state, array $payload): void
    {
        $case = $this->node->cases()->find($state, (string)($payload['case'] ?? ''));
        if ($case === null || $case->final || $case->headSeq !== (int)$payload['seq']) {
            return;
        }
        $only = isset($payload['rule']) ? $this->get($state, (string)$payload['rule']) : null;
        if (isset($payload['rule']) && ($only === null || !(bool)$only['active'] || $only['type'] !== $case->type() || $only['on_status'] !== $case->status)) {
            return;
        }
        if ($case->frozen !== null || $case->pending !== null) {
            if ($only !== null) {
                $this->schedule($state, $only, $case, $this->node->clock->now() + ($case->frozen === null ? 3600 : 86400));
            }

            return;
        }
        $rules = $only !== null ? [$only] : \array_map(self::row(...), $this->node->db->all('SELECT * FROM {automation} WHERE state_id = ? AND type = ? AND on_status = ? AND active = 1 ORDER BY created_at', [$state->id, $case->type(), $case->status]));
        foreach ($rules as $rule) {
            // Was schon vor der Regel so stand, bleibt liegen, bis jemand sie auch darauf anwendet.
            if ($only === null && $case->updatedAt < (int)$rule['since']) {
                continue;
            }
            if (!$this->fits($state, $rule, $case) || isset($this->acted($state, $rule, [$case])[$case->id])) {
                continue;
            }
            $due = $this->dueAt($rule, $case);
            if ($due > $this->node->clock->now()) {
                $this->schedule($state, $rule, $case, $due);
                continue;
            }
            [$result, $error] = $this->apply($state, $rule, $case);
            $this->node->db->update('automation', ['last_run_at' => $this->node->clock->now(), 'last_error' => $result === 'skipped' ? $error : null], ['id' => $rule['id']]);
            if ($result !== 'skipped') {
                return;
            }
        }
    }

    /** Sieht zu einem späteren Zeitpunkt noch einmal nach. @param array<string, mixed> $rule */
    private function schedule(State $state, array $rule, CaseFile $case, int $at): void
    {
        $this->node->jobs()->add(
            $state->id,
            'automation',
            ['case' => $case->id, 'seq' => $case->headSeq, 'rule' => $rule['id']],
            $at - $this->node->clock->now(),
            "automation:{$rule['id']}:{$case->id}:{$case->headSeq}:{$at}"
        );
    }

    /**
     * Führt die Aktion einer Regel in einem Vorgang aus.
     *
     * @param array<string, mixed> $rule
     * @return array{string, string} done, sent oder skipped, dazu der Grund
     */
    private function apply(State $state, array $rule, CaseFile $case, ?string $step = null): array
    {
        try {
            $after = $this->node->cases()->act($state, $case->id, Actor::system(self::LABEL . $rule['title'] . '“'), $rule['party_id'], $rule['action'], $this->fill($rule['data']), $step, $step === null ? null : $case->headSeq);
        } catch (UserError | ProtocolError $e) {
            return ['skipped', $e->getMessage()];
        } catch (\Throwable $e) {
            if ($step === null) {
                throw $e;
            }
            // Ein einzelner Vorgang hält die übrigen nicht auf.
            $this->node->log($e);

            return ['skipped', 'Ein unerwarteter Fehler ist aufgetreten. Einzelheiten stehen im Fehlerprotokoll des Servers.'];
        }
        if ($after->pending !== null) {
            return ['sent', ''];
        }

        return $after->headSeq === $case->headSeq ? ['skipped', 'Die Gegenseite hat den Schritt abgelehnt.'] : ['done', ''];
    }

    /**
     * Vorgänge, in denen seit dem letzten Schritt eines Menschen nur Regeln gehandelt haben und diese Regel schon dabei
     * war. Sonst riefe eine Regel, die den Stand nicht ändert, sich selbst immer wieder auf.
     *
     * @param array<string, mixed> $rule
     * @param list<CaseFile> $cases
     * @return array<string, true>
     */
    private function acted(State $state, array $rule, array $cases): array
    {
        if ($cases === []) {
            return [];
        }
        $found = $closed = [];
        $rows = $this->node->db->all(
            'SELECT case_id, action, party_id, actor FROM {case_entry} WHERE state_id = ? AND case_id IN (' . \implode(',', \array_fill(0, \count($cases), '?')) . ') ORDER BY case_id, seq DESC',
            [$state->id, ...\array_map(static fn (CaseFile $case): string => $case->id, $cases)]
        );
        foreach ($rows as $row) {
            if (isset($closed[$row['case_id']])) {
                continue;
            }
            $actor = Codec::stored($row['actor']);
            if (($actor['automated'] ?? false) !== true || !\str_starts_with((string)$actor['name'], self::LABEL)) {
                $closed[$row['case_id']] = true;
            } elseif ($row['action'] === $rule['action'] && $row['party_id'] === $rule['party_id']) {
                $found[$row['case_id']] = $closed[$row['case_id']] = true;
            }
        }

        return $found;
    }

    /** Ab wann eine Regel in einem Vorgang handeln darf. @param array<string, mixed> $rule */
    private function dueAt(array $rule, CaseFile $case): int
    {
        return isset($rule['conditions']['idleDays']) ? $case->updatedAt + (int)$rule['conditions']['idleDays'] * 86400 : 0;
    }

    /** Ist die Aktion jetzt möglich und treffen die Bedingungen zu? Die Frist zählt hier nicht. @param array<string, mixed> $rule */
    private function fits(State $state, array $rule, CaseFile $case): bool
    {
        // Abgeschaltete Arten zeigt die Automatik nicht an, also handelt sie dort auch nicht. Bei einem Portal entscheidet das Portal.
        if (!$this->node->definitions()->isActive($state, $case->type()) || $this->node->areas()->handler($state, $case, $rule['party_id']) !== null) {
            return false;
        }
        $role = $case->roleOf($rule['party_id'], (array)($case->definition->action($rule['action'])['by'] ?? []));

        return $role !== null && $this->node->cases()->entrustedTo($state, $case->definition, $rule['action'], $role, $rule['party_id'], $case->parties) === null && isset($case->actionsFor($role, $rule['party_id'])[$rule['action']]) && $this->applies($state, $case, $rule['conditions']);
    }

    /**
     * Platzhalter in Datumsfeldern: `+90d` steht für heute in 90 Tagen.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function fill(array $data): array
    {
        foreach ($data as &$value) {
            if (\is_string($value) && \preg_match('/^\+(\d{1,4})d$/', $value, $m) === 1) {
                $value = \gmdate('Y-m-d', $this->node->clock->now() + (int)$m[1] * 86400);
            }
        }

        return $data;
    }

    /** @param array<string, mixed> $conditions */
    private function applies(State $state, CaseFile $case, array $conditions): bool
    {
        if (($conditions['states'] ?? []) !== []) {
            foreach ($case->states() as $stateId) {
                if ($stateId !== $state->id && !\in_array($stateId, $conditions['states'], true)) {
                    return false;
                }
            }
        }
        if (($conditions['maxField'] ?? '') !== '') {
            $value = $case->value($conditions['maxField']);
            if (\is_array($value)) {
                // Eine Grenze in Talern sagt nichts über Goldmünzen. Ohne Angabe zählt nur eigenes Geld.
                $unit = $conditions['maxUnit'] ?? '';
                if ($unit !== '' ? $unit !== ($value['currency'] ?? '') . '@' . ($value['issuer'] ?? '') : ($value['issuer'] ?? '') !== $state->id) {
                    return false;
                }
                $value = $value['amount'] ?? null;
            }
            if (!\is_numeric($value) || (float)$value > (float)($conditions['maxValue'] ?? 0)) {
                return false;
            }
        }

        return true;
    }
}
