<?php

declare(strict_types=1);

namespace MuLink\Cases;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Dieselbe Aktion in vielen Vorgängen. Jeder läuft trotzdem einzeln durch `Cases::act()`, mit eigener Prüfung, eigenem
 * Protokolleintrag und eigenen Folgen.
 */
final class Bulk
{
    /** So viele Vorgänge gehen auf einmal. */
    public const MAX = 100;

    /** Danach beginnt eine Anfrage keinen weiteren Vorgang, damit der Webserver sie nicht abbricht. */
    private const SECONDS = 15;

    public function __construct(private readonly Node $node)
    {
    }

    /** Eine Aktion eignet sich, wenn sie nichts oder nur eine Begründung verlangt. @param array<string, mixed> $spec */
    public static function isShared(array $spec): bool
    {
        $required = self::required($spec);

        return $required === [] || (\count($required) === 1 && $required[0]['name'] === 'reason' && \in_array($required[0]['type'], ['text', 'longtext'], true));
    }

    /** @param array<string, mixed> $spec @return list<array<string, mixed>> */
    public static function required(array $spec): array
    {
        return \array_values(\array_filter($spec['fields'] ?? [], static fn (array $f): bool => ($f['required'] ?? false) === true));
    }

    /**
     * @param array<string, int|null> $picked Vorgang → Nummer des Eintrags, den der Handelnde gesehen hat
     * @param array<string, CaseFile> $cases sichtbare Vorgänge davon
     * @param string $role Rolle, in der gehandelt wird. Leer: die erste, die passt
     * @param callable(string): string $step Kennung des Schritts je Vorgang. Dieselbe bei einer Wiederholung zählt nur einmal.
     * @return list<array{id: string, title: string, result: string, reason: string}> done, sent, skipped oder left
     */
    public function run(State $state, Actor $actor, array $picked, array $cases, string $action, string $role, string $reason, callable $step): array
    {
        // Fehlt die Begründung, beginnt gar nichts.
        foreach ($cases as $case) {
            $spec = $case->definition->action($action);
            if ($spec !== null && $reason === '' && self::isShared($spec) && self::required($spec) !== []) {
                throw new UserError('Bitte gib eine Begründung an.', 'reason');
            }
        }
        $start = \microtime(true);
        $results = [];
        foreach ($picked as $id => $seq) {
            $case = $cases[$id] ?? null;
            [$result, $why] = match (true) {
                $case === null => ['skipped', 'Der Vorgang ist für dich nicht zugänglich.'],
                \microtime(true) - $start > self::SECONDS => ['left', ''],
                default => $this->act($state, $actor, $case, $action, $role, $reason, $seq, $step($id)),
            };
            $results[] = ['id' => $id, 'title' => $case->title ?? '', 'result' => $result, 'reason' => $why];
        }

        return $results;
    }

    /** @return array{string, string} Ergebnis und Grund */
    private function act(State $state, Actor $actor, CaseFile $case, string $name, string $role, string $reason, ?int $seq, string $step): array
    {
        // Dieselbe Kennung bei einem zweiten Klick: Der Schritt zählt nur einmal und gilt auch dann als erledigt.
        if ($this->node->cases()->recorded($state, $case->id, $step)) {
            return ['done', ''];
        }
        if (($case->pending['step'] ?? '') === $step) {
            return ['sent', ''];
        }
        $spec = $case->definition->action($name);
        if ($spec === null || !self::isShared($spec)) {
            return ['skipped', 'Diese Aktion braucht eigene Angaben. Bitte öffne den Vorgang.'];
        }
        $authority = $this->node->authority();
        $scope = $case->definition->scope($name);
        $partyId = $blocked = null;
        foreach ($case->ownParties() as $party) {
            if (($role === '' || $party['role'] === $role) && isset($case->actionsFor($party['role'], $party['id'])[$name])) {
                if ($actor->kind !== 'app' && $this->node->areas()->handler($state, $case, $party['id']) !== null) {
                    return ['skipped', 'Diesen Vorgang bearbeitet ein eigenes Portal des Staates.'];
                }
                if ($actor->kind !== 'app' && $this->node->cases()->entrustedTo($state, $case->definition, $name, $party['role'], $party['id'], $case->parties) !== null) {
                    return ['skipped', 'Diesen Schritt macht eine eigene Anwendung des Staates.'];
                }
                $blocked = $party['id'];
                $partyId ??= $this->node->cases()->permits($state, $actor, $case->definition, $name, $party['role'], $party['id'], $case->parties) ? $party['id'] : null;
            }
        }
        if ($partyId === null) {
            return ['skipped', match (true) {
                $blocked !== null => $authority->missing($actor, $blocked, $scope),
                $case->pending !== null => 'Ein früherer Schritt wird noch übermittelt.',
                $case->frozen !== null => 'Der Vorgang ist angehalten.',
                default => "Der Vorgang hat sich inzwischen geändert. Sein Stand ist jetzt „{$case->statusTitle()}“.",
            }];
        }
        try {
            $after = $this->node->cases()->act($state, $case->id, $actor, $partyId, $name, self::required($spec) === [] ? [] : ['reason' => $reason], $step, $seq);
        } catch (UserError | ProtocolError $e) {
            return ['skipped', $e->getMessage()];
        } catch (\Throwable $e) {
            $this->node->log($e);

            return ['skipped', 'Ein unerwarteter Fehler ist aufgetreten. Bitte öffne den Vorgang und versuche es dort.'];
        }

        return [$after->pending === null ? 'done' : 'sent', ''];
    }
}
