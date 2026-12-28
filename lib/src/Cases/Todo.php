<?php

declare(strict_types=1);

namespace MuLink\Cases;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;

/**
 * Was jemand gerade tun kann und worauf Vorgänge warten. Oberfläche und Schnittstelle rechnen hiermit gleich.
 */
final class Todo
{
    /** Bis zu so vielen Vorgängen mit gemeinsamen Schritten wird jeder einzeln geprüft. */
    private const JOINT = 1000;

    public function __construct(private readonly Node $node, private readonly State $state, private readonly Actor $actor)
    {
    }

    /**
     * Aktionen, die jemand in einem Vorgang ausführen darf. Was ein eigenes Portal des Staates bearbeitet, steht nur Anwendungen offen.
     *
     * @param bool $expected Nur Schritte, auf die der Vorgang wartet, also keine Anmerkungen und Kündigungen
     * @return list<array{party: array{role: string, id: string, name: string}, name: string, spec: array<string, mixed>}>
     */
    public function actions(CaseFile $case, bool $expected = false): array
    {
        $found = [];
        foreach ($case->ownParties() as $party) {
            if ($this->actor->kind !== 'app' && $this->node->areas()->handler($this->state, $case, $party['id']) !== null) {
                continue;
            }
            foreach ($case->actionsFor($party['role'], $party['id']) as $name => $spec) {
                if ($expected && !self::isExpected($case->definition, $case->status, $spec)) {
                    continue;
                }
                if ($this->node->cases()->permits($this->state, $this->actor, $case->definition, $name, $party['role'], $party['id'], $case->parties)) {
                    $found[] = ['party' => $party, 'name' => $name, 'spec' => $spec];
                }
            }
        }

        return $found;
    }

    /**
     * Worauf die Vorgänge warten, bei denen jemand etwas tun kann, als Filter für `Cases::list()`. Rechte hängen nur von
     * Art, Stand, Rolle und Teilnehmer ab. So muss niemand jeden Vorgang einzeln prüfen.
     *
     * @param list<string> $entityIds Teilnehmer, für die jemand handelt
     * @return array{steps: list<array{string, string, string, string}>, ids: list<string>}
     */
    public function waiting(array $entityIds): array
    {
        $cases = $this->node->cases();
        $steps = $joint = $ids = [];
        foreach ($cases->standing($this->state, $entityIds) as $standing) {
            [$digest, $status, $role, $entityId] = $standing;
            $definition = $this->node->definitions()->byDigest($digest);
            // Was ein Portal bearbeitet, wartet auf niemanden hier. Ältere Vorgänge derselben Art schon, das zeigt erst der einzelne.
            $portal = $this->actor->kind !== 'app' && $this->node->areas()->portalFor($this->state, $definition->type()) !== null && $this->node->apps()->handling($this->state, $entityId, $definition->type() . '.') !== null;
            $together = false;
            foreach ($definition->actionsIn($status, $role) as $name => $spec) {
                if (!self::isExpected($definition, $status, $spec) || !$cases->permits($this->state, $this->actor, $definition, $name, $role, $entityId, [$role => [['id' => $entityId, 'state' => $this->state->id]]])) {
                    continue;
                }
                if (($spec['when'] ?? '') !== 'all' && !$portal) {
                    $steps[\implode(' ', $standing)] = $standing;
                    continue 2;
                }
                $together = true;
            }
            if ($together) {
                $joint[] = $standing;
            }
        }
        // Bei gemeinsamen Schritten kommt es auf den einzelnen Vorgang an: Wer schon zugestimmt hat, ist fertig.
        $after = [0, ''];
        $seen = 0;
        do {
            $chunk = $joint === [] ? [] : $cases->queue($this->state, ['waiting' => ['steps' => $joint, 'ids' => []]], $after, 500);
            foreach ($chunk as $case) {
                $after = [$case->openedAt, $case->id];
                foreach ($case->ownParties() as $party) {
                    if (isset($steps["{$case->definition->digest} {$case->status} {$party['role']} {$party['id']}"])) {
                        continue 2;
                    }
                }
                if ($this->actions($case, true) !== []) {
                    $ids[] = $case->id;
                }
            }
            $seen += \count($chunk);
            if ($seen >= self::JOINT) {
                // Diese Zahl steht in jedem Menü. Bei sehr vielen Vorgängen zählen deshalb alle in diesem Stand.
                foreach ($joint as $standing) {
                    $steps[\implode(' ', $standing)] = $standing;
                }
                $ids = [];
                break;
            }
        } while (\count($chunk) === 500);

        return ['steps' => \array_values($steps), 'ids' => $ids];
    }

    /** Ein Schritt, auf den der Vorgang wartet, also keine Anmerkung und keine Kündigung. @param array<string, mixed> $spec */
    public static function isExpected(Definition $definition, string $status, array $spec): bool
    {
        return ($spec['style'] ?? '') !== 'danger' && !($spec['concurrent'] ?? false) && $definition->tone($status) !== 'success';
    }
}
