<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Aufgaben, die nach der laufenden Anfrage erledigt werden.
 */
final class Jobs
{
    /** @var array<string, callable> */
    private array $handlers = [];

    public function __construct(private readonly Node $node)
    {
    }

    public function on(string $kind, callable $handler): void
    {
        $this->handlers[$kind] = $handler;
    }

    /** @param array<string, mixed> $payload */
    public function add(string $stateId, string $kind, array $payload, int $delay = 0, ?string $uniqueKey = null): void
    {
        $this->node->db->insertIfMissing('job', [
            'state_id' => $stateId, 'kind' => $kind, 'unique_key' => $uniqueKey ?? Codec::uuid(), 'payload' => $payload === [] ? '{}' : $payload,
            'run_at' => $this->node->clock->now() + $delay, 'attempts' => 0,
        ]);
    }

    public function runDue(int $limit = 50, int $seconds = 20): int
    {
        $start = \microtime(true);
        for ($done = 0; $done < $limit && \microtime(true) - $start < $seconds; $done++) {
            $now = $this->node->clock->now();
            $job = $this->node->db->one('SELECT * FROM {job} WHERE run_at <= ? ORDER BY run_at, id LIMIT 1', [$now]);
            if ($job === null) {
                break;
            }
            // Erst verschieben, dann ausführen: Ein zweiter Prozess fasst die Aufgabe nicht an.
            $delay = 60 * 2 ** \min((int)$job['attempts'], 10);
            if ($this->node->db->run('UPDATE {job} SET attempts = attempts + 1, run_at = ? WHERE id = ? AND attempts = ?', [$now + $delay, $job['id'], $job['attempts']]) === 0) {
                continue;
            }
            try {
                $handler = $this->handlers[$job['kind']] ?? null;
                $state = $this->node->states()->find($job['state_id']);
                if ($handler !== null && $state !== null) {
                    $handler($state, Codec::stored($job['payload']));
                }
                $this->node->db->delete('job', ['id' => $job['id']]);
            } catch (\Throwable $e) {
                $permanent = $e instanceof UserError || ($e instanceof ProtocolError && !$e->isTemporary());
                if ($permanent || (int)$job['attempts'] >= 11) {
                    $this->node->db->delete('job', ['id' => $job['id']]);
                    $this->node->audit()->add($job['state_id'], 'system', 'job.failed', ['kind' => $job['kind'], 'payload' => Codec::stored($job['payload']), 'error' => $e->getMessage()]);
                } else {
                    $this->node->db->update('job', ['error' => \mb_substr($e->getMessage(), 0, 1000)], ['id' => $job['id']]);
                }
                // Ein Partner, der gerade nicht antwortet, ist kein Fehler dieser Instanz.
                if (!$e instanceof UserError && !$e instanceof ProtocolError) {
                    $this->node->log($e);
                }
            }
        }

        return $done;
    }
}
