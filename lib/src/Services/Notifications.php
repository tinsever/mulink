<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Node;
use MuLink\Support\Readable;

/**
 * Benachrichtigungen für Konten. Die Umgebung kann sie zusätzlich auf eigenem Weg zustellen, etwa im Forum.
 */
final class Notifications
{
    /** So viele ungelesene Mitteilungen einer Art bekommt ein Konto je Stunde einzeln, die übrigen fasst eine zusammen. */
    private const SINGLE = 20;

    private const MANY = [
        'mail' => ['Viel neue Post', 'post'], 'case' => ['Viele Vorgänge haben sich geändert', 'vorgaenge'], 'credential' => ['Viele Nachweise haben sich geändert', 'nachweise'],
        'request' => ['Viele Verbindungsanfragen', 'verwaltung/partner'],
    ];

    /** @var callable|null */
    private $transport = null;

    /** @var callable|null */
    private $operatorAccounts = null;

    /** @var callable|null */
    private $gameMasterAccounts = null;

    public function __construct(private readonly Node $node)
    {
    }

    /** @param callable(array<string, mixed>): void $transport bekommt jede neue Benachrichtigung */
    public function setTransport(callable $transport): void
    {
        $this->transport = $transport;
    }

    /** @param callable(string): list<string> $accounts liefert die Konten der Betreiber eines Staates */
    public function setOperatorAccounts(callable $accounts): void
    {
        $this->operatorAccounts = $accounts;
    }

    /** @param callable(string): list<string> $accounts liefert die Konten der Spielleitung eines Staates */
    public function setGameMasterAccounts(callable $accounts): void
    {
        $this->gameMasterAccounts = $accounts;
    }

    /** @return list<string> */
    public function operatorAccounts(string $stateId): array
    {
        return $this->operatorAccounts === null ? [] : ($this->operatorAccounts)($stateId);
    }

    /** Konten der Spielleitung. Betreiber gehören immer dazu. @return list<string> */
    public function gameMasterAccounts(string $stateId): array
    {
        return \array_values(\array_unique([...$this->operatorAccounts($stateId), ...($this->gameMasterAccounts === null ? [] : ($this->gameMasterAccounts)($stateId))]));
    }

    /** Benachrichtigt alle Konten, die einen Teilnehmer führen. */
    public function entity(string $entityId, string $kind, string $title, string $body, string $route, ?string $exceptActor = null): void
    {
        $skip = $exceptActor === null ? [] : $this->node->entities()->accountsOf($exceptActor);
        foreach ($this->node->entities()->accountsOf($entityId) as $accountId) {
            if (!\in_array($accountId, $skip, true)) {
                $this->account($accountId, \MuLink\Identity\Entity::stateOf($entityId), $kind, $title, $body, $route, $entityId);
            }
        }
    }

    /** Anfragen Fremder bekommen die Art `request`, damit ihre Menge keine Warnung verdrängt. */
    public function operators(string $stateId, string $title, string $body, string $route, string $kind = 'operator'): void
    {
        foreach ($this->operatorAccounts($stateId) as $accountId) {
            $this->account($accountId, $stateId, $kind, $title, $body, $route);
        }
    }

    public function account(string $accountId, string $stateId, string $kind, string $title, string $body, string $route, ?string $entityId = null): void
    {
        // Der Betreff einer E-Mail nimmt keinen Umweg über den Renderer.
        [$title, $body] = [\strtr(Readable::text($title), "\r\n", '  '), Readable::text($body)];
        $row = [
            'account_id' => $accountId, 'state_id' => $stateId, 'entity_id' => $entityId, 'kind' => $kind, 'title' => \mb_substr($title, 0, 250), 'body' => \mb_substr($body, 0, 2000),
            'route' => $route, 'created_at' => $this->node->clock->now(),
        ];
        // Was hier eingeht, bestimmt oft ein anderer Staat. Tausend Briefe dürfen nicht tausend E-Mails auslösen.
        $recent = $this->node->db->value('SELECT COUNT(*) FROM {notification} WHERE account_id = ? AND state_id = ? AND kind = ? AND read_at IS NULL AND created_at > ?', [$accountId, $stateId, $kind, $row['created_at'] - 3600]);
        if ((int)$recent >= self::SINGLE) {
            [$row['title'], $route] = self::MANY[$kind] ?? ['Viele neue Mitteilungen', 'mitteilungen'];
            $row = ['route' => $route, 'body' => 'Es kommt gerade sehr viel an. Einzelne Mitteilungen dazu gibt es wieder, wenn du die bisherigen gelesen hast.'] + $row;
        }
        // Dieselbe Meldung nicht mehrfach, solange sie ungelesen ist.
        $known = $this->node->db->value('SELECT id FROM {notification} WHERE account_id = ? AND route = ? AND title = ? AND read_at IS NULL', [$accountId, $route, $row['title']]);
        if ($known !== null) {
            $this->node->db->update('notification', ['created_at' => $row['created_at'], 'body' => $row['body']], ['id' => $known]);

            return;
        }
        $row['id'] = $this->node->db->insert('notification', $row);
        if ($this->transport !== null) {
            $this->node->defer(fn () => ($this->transport)($row));
        }
    }

    /** @return list<array<string, mixed>> */
    public function list(string $accountId, int $limit = 50, bool $onlyUnread = false): array
    {
        return $this->node->db->all('SELECT * FROM {notification} WHERE account_id = ?' . ($onlyUnread ? ' AND read_at IS NULL' : '') . ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit, [$accountId]);
    }

    public function unread(string $accountId): int
    {
        return (int)$this->node->db->value('SELECT COUNT(*) FROM {notification} WHERE account_id = ? AND read_at IS NULL', [$accountId]);
    }

    public function markRead(string $accountId, ?int $id = null): void
    {
        $this->node->db->run('UPDATE {notification} SET read_at = ? WHERE account_id = ? AND read_at IS NULL' . ($id === null ? '' : ' AND id = ?'), $id === null ? [$this->node->clock->now(), $accountId] : [$this->node->clock->now(), $accountId, $id]);
    }

    public function markRouteRead(string $accountId, string $route): void
    {
        $this->node->db->run('UPDATE {notification} SET read_at = ? WHERE account_id = ? AND route = ? AND read_at IS NULL', [$this->node->clock->now(), $accountId, $route]);
    }

    public function cleanup(): void
    {
        $now = $this->node->clock->now();
        $this->node->db->run('DELETE FROM {notification} WHERE read_at < ? OR created_at < ?', [$now - 90 * 86400, $now - 365 * 86400]);
    }
}
