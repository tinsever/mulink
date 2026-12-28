<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/** Aufgaben eines Moduls, die gleich nach der laufenden Transaktion an die Reihe kommen. Sie ruhen, solange es ausgeschaltet ist. */
final class Tasks
{
    /** @var array<string, callable> */
    private array $handlers = [];

    public function __construct(private readonly Node $node, private readonly string $module)
    {
        $node->jobs()->on($module, function (State $state, array $payload): void {
            $this->run($state, $payload);
        });
    }

    /** Meldet eine Aufgabe an: `fn(State, array $payload)`. Sie muss mehrfach laufen dürfen. Mit `false` kommt sie später noch einmal. */
    public function on(string $name, callable $handler): void
    {
        $this->handlers[$name] = $handler;
    }

    /**
     * Erledigt eine Aufgabe gleich nach der laufenden Transaktion. Gelingt das nicht, wiederholt sie der
     * Hintergrundlauf.
     *
     * @param array<string, mixed> $payload
     * @param int $delay Sekunden bis zur Ausführung, 0: sofort
     */
    public function soon(State $state, string $name, array $payload = [], int $delay = 0): void
    {
        $payload = ['task' => $name] + $payload;
        $key = $this->module . ':' . \substr(Codec::digest($state->id . Codec::json($payload)), 0, 48);
        $this->node->jobs()->add($state->id, $this->module, $payload, $delay, $key);
        if ($delay === 0) {
            $this->node->defer(function () use ($state, $payload, $key): void {
                if ($this->node->db->value('SELECT 1 FROM {job} WHERE unique_key = ?', [$key]) === null) {
                    return;
                }
                try {
                    $this->run($state, $payload);
                    $this->node->db->delete('job', ['unique_key' => $key]);
                } catch (UserError | ProtocolError) {
                    // Die Aufgabe bleibt stehen. Der Hintergrundlauf versucht es erneut oder hält den Fehler fest.
                }
            });
        }
    }

    /** @param array<string, mixed> $payload */
    private function run(State $state, array $payload): void
    {
        $handler = $this->handlers[$payload['task'] ?? ''] ?? null;
        if ($handler !== null && $this->node->modules()->isActive($state, $this->module) && $handler($state, $payload) === false) {
            // Etwa weil im Vorgang noch ein Schritt unterwegs ist.
            $try = (int)($payload['try'] ?? 0) + 1;
            if ($try <= 40) {
                $this->soon($state, $payload['task'], ['try' => $try] + $payload, (int)\min(60 * 2 ** ($try - 1), 3600));
            }
        }
    }

    /** Immer dieselbe Kennung für dieselbe Absicht. Damit löst auch ein zweiter Versuch nur einen Schritt aus. */
    public static function stepId(string $seed): string
    {
        $hex = \substr(Codec::digest($seed), 0, 32);
        $hex[12] = '8';
        $hex[16] = '89ab'[\hexdec($hex[16]) % 4];

        return \vsprintf('%s%s-%s-%s-%s-%s%s%s', \str_split($hex, 4));
    }
}
