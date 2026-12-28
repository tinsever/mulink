<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;

/**
 * Lagebericht: sammelt, was gerade Aufmerksamkeit braucht. Der Kern und die Module melden ihre Punkte hier an.
 *
 * Die Übersicht rechnet immer frisch, damit ein erledigter Punkt sofort verschwindet. Der Hintergrundlauf merkt sich
 * die Kennungen und sagt Bescheid, wenn eine neue dazukommt.
 */
final class Alerts
{
    /** Abstand der Prüfungen im Hintergrund */
    private const EVERY = 3600;

    /** So oft bekommt ein Konto höchstens eine Mitteilung */
    private const PAUSE = 86400;

    /** Verschwindet ein Punkt nur kurz, gilt er danach nicht als neu */
    private const GRACE = 2 * 86400;

    /** Einstellung je Konto: keine Mitteilungen */
    private const MUTED = 'alerts-muted';

    /** @var list<array{callable, string}> */
    private array $sources = [];

    public function __construct(private readonly Node $node)
    {
        $this->source((new CoreAlerts($node))->all(...));
    }

    /**
     * Meldet eine Quelle an: `fn(State): iterable<Alert>`. Sie wird bei jedem Aufruf der Übersicht gefragt und muss schnell sein.
     *
     * @param string $module nur fragen, solange der Staat dieses Modul nutzt
     */
    public function source(callable $source, string $module = ''): void
    {
        $this->sources[] = [$source, $module];
    }

    /** Alle Punkte eines Staates, wichtigste zuerst, bei gleicher Schwere die ältesten. @return list<Alert> `since` ist immer gesetzt */
    public function all(State $state): array
    {
        $found = [];
        foreach ($this->sources as [$source, $module]) {
            if ($module !== '' && !$this->node->modules()->isActive($state, $module)) {
                continue;
            }
            try {
                foreach ($source($state) as $alert) {
                    $found[$alert->id] ??= $alert;
                }
            } catch (\Throwable $e) {
                // Eine gestörte Quelle darf die Übersicht nicht lahmlegen.
                $this->node->log($e);
            }
        }
        if (\array_filter($found, static fn (Alert $a): bool => $a->since === null) !== []) {
            $seen = \array_column($this->node->db->all('SELECT id, since FROM {alert} WHERE state_id = ?', [$state->id]), 'since', 'id');
            $found = \array_map(fn (Alert $a): Alert => $a->since === null ? $a->since((int)($seen[$a->id] ?? $this->node->clock->now())) : $a, $found);
        }
        $rank = \array_flip(\array_keys(Alert::TONES));
        \usort($found, static fn (Alert $a, Alert $b): int => [$rank[$a->tone], $a->since, $a->id] <=> [$rank[$b->tone], $b->since, $b->id]);

        return $found;
    }

    /**
     * Punkte, die jemand sehen darf.
     *
     * @param list<Actor> $actors Figuren der Person oder eine Anwendung
     * @return list<Alert>
     */
    public function visible(State $state, array $actors, bool $gameMaster, bool $operator): array
    {
        $authority = $this->node->authority();
        // Wer kein Amt und keine Vollmacht hat, ist für nichts zuständig. Das spart allen anderen die Rechnung. Eine
        // Anwendung handelt oft selbst als Behörde oder Staat und braucht dafür kein Amt.
        $actors = \array_filter($actors, static fn (Actor $a): bool => $a->entity !== null && ($a->kind === 'app' || $authority->mandates($a->entity->id) !== []));
        if (!$gameMaster && !$operator && $actors === []) {
            return [];
        }
        $concerns = static function (Alert $alert) use ($actors, $authority): bool {
            foreach ($alert->for as [$entityId, $scope]) {
                foreach ($actors as $actor) {
                    if ($authority->may($actor, $entityId, $scope)) {
                        return true;
                    }
                }
            }

            return false;
        };

        return \array_values(\array_filter($this->all($state), static fn (Alert $a): bool => ($a->technical ? $operator : $gameMaster || $operator) || $concerns($a)));
    }

    public function isMuted(string $accountId, State $state): bool
    {
        return $this->node->preferences()->get($accountId, $state->id, self::MUTED, false) === true;
    }

    public function mute(string $accountId, State $state, bool $muted): void
    {
        $this->node->preferences()->set($accountId, $state->id, self::MUTED, $muted);
        if (!$muted) {
            // Was bis jetzt ansteht, zeigt die Seite schon. Gemeldet wird nur, was danach kommt.
            $this->node->preferences()->set($accountId, $state->id, 'alerts-told', $this->node->clock->now());
        }
    }

    /** Teil des Hintergrundlaufs: hält fest, was ansteht, und meldet Neues gesammelt. */
    public function run(State $state): void
    {
        $now = $this->node->clock->now();
        if ($state->status === 'moved' || (int)$this->node->settings->get($state->id, 'alerts_at', 0) > $now - self::EVERY) {
            return;
        }
        $this->node->settings->set($state->id, 'alerts_at', $now);
        $alerts = $this->all($state);
        $this->node->db->transaction(function () use ($state, $alerts, $now): void {
            $this->node->db->lock('alerts:' . $state->id);
            $known = \array_column($this->node->db->all('SELECT id, since FROM {alert} WHERE state_id = ?', [$state->id]), 'since', 'id');
            foreach ($alerts as $alert) {
                if (isset($known[$alert->id])) {
                    $this->node->db->update('alert', ['seen_at' => $now], ['state_id' => $state->id, 'id' => $alert->id]);
                } else {
                    $known[$alert->id] = $now;
                    $this->node->db->insert('alert', ['state_id' => $state->id, 'id' => $alert->id, 'since' => $now, 'seen_at' => $now]);
                }
            }
            $this->node->db->run('DELETE FROM {alert} WHERE state_id = ? AND seen_at < ?', [$state->id, $now - self::GRACE]);
            foreach ($this->recipients($state, $alerts) as $accountId => $own) {
                $told = (int)$this->node->preferences()->get((string)$accountId, $state->id, 'alerts-told', 0);
                $new = \array_values(\array_filter($own, static fn (Alert $a): bool => $a->notify && (int)$known[$a->id] > $told));
                if ($new === [] || $told > $now - self::PAUSE || $this->isMuted((string)$accountId, $state)) {
                    continue;
                }
                $this->node->preferences()->set((string)$accountId, $state->id, 'alerts-told', $now);
                $this->node->notifications()->account(
                    (string)$accountId,
                    $state->id,
                    'alert',
                    \count($new) === 1 ? $new[0]->title : \count($new) . ' neue Punkte brauchen Aufmerksamkeit',
                    \count($new) === 1 ? $new[0]->text : \implode('. ', \array_map(static fn (Alert $a): string => $a->title, \array_slice($new, 0, 5))) . '.' . (\count($new) > 5 ? ' Dazu ' . (\count($new) - 5) . ' weitere.' : ''),
                    'lagebericht'
                );
            }
        });
    }

    /**
     * Wer welchen Punkt gemeldet bekommt.
     *
     * @param list<Alert> $alerts
     * @return array<int|string, list<Alert>> Konto → Punkte
     */
    private function recipients(State $state, array $alerts): array
    {
        $notifications = $this->node->notifications();
        $operators = $notifications->operatorAccounts($state->id);
        $masters = $notifications->gameMasterAccounts($state->id);
        $found = $accounts = [];
        foreach ($alerts as $alert) {
            $told = $alert->technical ? $operators : $masters;
            foreach ($alert->for as [$entityId, $scope]) {
                $accounts["{$entityId} {$scope}"] ??= \array_merge([], ...\array_map($this->node->entities()->accountsOf(...), [$entityId, ...$this->node->authority()->holdersOf($entityId, $scope)]));
                \array_push($told, ...$accounts["{$entityId} {$scope}"]);
            }
            foreach (\array_unique($told) as $accountId) {
                $found[$accountId][] = $alert;
            }
        }

        return $found;
    }
}
