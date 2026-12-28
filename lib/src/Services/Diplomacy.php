<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Clock;
use MuLink\Support\UserError;

/**
 * Anerkennung anderer Staaten. Sie ist eine einseitige, öffentliche Erklärung und unabhängig von der technischen
 * Verbindung: Auch nicht anerkannte Staaten können verbunden sein.
 */
final class Diplomacy
{
    public const TOPIC = 'diplomacy.recognition';

    public const STATUS = ['none' => 'Nicht anerkannt', 'recognized' => 'Anerkannt', 'suspended' => 'Anerkennung ausgesetzt'];

    public function __construct(private readonly Node $node)
    {
        $node->listen('event.stored', $this->onEvent(...));
    }

    /**
     * Erklärt die Haltung zu einem anderen Staat und schickt sie auch ihm.
     *
     * @param string|null $id Kennung des Ereignisses. Eine Wiederholung mit derselben Kennung ändert nichts.
     * @return string Kennung des Ereignisses
     */
    public function declare(State $state, Actor $actor, string $peerId, string $status, string $note = '', string $title = '', ?string $id = null): string
    {
        if ($id !== null && $this->node->db->value('SELECT 1 FROM {event} WHERE state_id = ? AND origin = ? AND event_id = ?', [$state->id, $state->id, $id]) !== null) {
            return $id;
        }
        if (!isset(self::STATUS[$status])) {
            throw new UserError('Bitte wähle eine Erklärung aus.', 'status');
        }
        $this->node->authority()->require($actor, $state->entityId(), 'diplomacy.recognize');
        $current = $this->node->peers()->find($state, $peerId) ?? throw UserError::notFound('Dieser Staat');
        if ($current['recognition'] === $status) {
            throw new UserError('Das ist schon der aktuelle Stand.', 'status');
        }
        $name = $this->node->discovery()->name($peerId);
        $title = $title !== '' ? $title : match ($status) {
            'recognized' => "{$state->name} erkennt {$name} an",
            'suspended' => "{$state->name} setzt eine Anerkennung aus: {$name}",
            default => "{$state->name} nimmt eine Anerkennung zurück: {$name}",
        };
        $id = $this->node->db->transaction(function () use ($state, $actor, $peerId, $status, $note, $title, $id): string {
            $this->node->db->update('peer', ['recognition' => $status, 'recognition_note' => $note === '' ? null : \mb_substr($note, 0, 2000)], ['state_id' => $state->id, 'peer_id' => $peerId]);

            return $this->node->events()->publish($state, $actor, $this->node->entities()->local($state->entityId()), self::TOPIC, $title, \mb_substr($note, 0, 2000), ['state' => $peerId, 'status' => $status], [
                'scope' => 'diplomacy.recognize', 'notify' => [$peerId],
            ] + \array_filter(['id' => $id]));
        });
        $this->node->flush();

        return $id;
    }

    /** @param array<string, mixed> $e */
    private function onEvent(array $e): void
    {
        $event = $e['event'];
        // Für den Staat spricht nur der Staat selbst, keine Zeitung und keine Firma.
        if ($e['own'] || $event['topic'] !== self::TOPIC || $event['source']['id'] !== $event['origin'] . '.state' || ($event['data']['state'] ?? null) !== $e['state'] || !\is_string($event['data']['status'] ?? null) || !isset(self::STATUS[$event['data']['status']])) {
            return;
        }
        // Nachgeladene ältere Erklärungen dürfen eine neuere nicht überschreiben.
        $at = Clock::parse($event['time']);
        if ($this->node->db->value('SELECT 1 FROM {event} WHERE state_id = ? AND origin = ? AND topic = ? AND at > ? AND data LIKE ? LIMIT 1', [$e['state'], $event['origin'], self::TOPIC, $at, '%"state":"' . $e['state'] . '"%']) !== null) {
            return;
        }
        $state = $this->node->states()->get($e['state']);
        $this->node->db->update('peer', ['their_recognition' => $event['data']['status'], 'their_recognition_note' => $event['summary'] ?? null], ['state_id' => $e['state'], 'peer_id' => $event['origin']]);
        foreach ($this->node->areas()->isBuiltin($state, 'diplomacy') ? $this->node->authority()->holdersOf($state->entityId(), 'diplomacy.recognize') : [] as $holder) {
            $this->node->notifications()->entity($holder, 'diplomacy', $event['title'], (string)($event['summary'] ?? ''), 'diplomatie/' . $event['origin']);
        }
    }
}
