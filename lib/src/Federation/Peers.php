<?php

declare(strict_types=1);

namespace MuLink\Federation;

use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Verbindungen zu anderen Staaten: Anfrage, Zustimmung, Ende, Sperre und örtliche Regeln.
 *
 * Status: requested (wir haben gefragt), invited (wir wurden gefragt), connected, declined, ended, blocked.
 */
final class Peers
{
    /** So lange wartet die Anfrage eines Fremden auf eine Entscheidung, in Sekunden */
    private const UNDECIDED = 30 * 86400;

    /** So viele unentschiedene Anfragen hält ein Staat höchstens vor. Jede bringt ein Profil mit. */
    private const MAX_STRANGERS = 300;

    public function __construct(private readonly Node $node)
    {
        $node->messenger()->on('link.request', $this->onRequest(...), false);
        $node->messenger()->on('link.accept', $this->onAccept(...), false);
        $node->messenger()->on('link.decline', $this->onDecline(...), false);
        $node->messenger()->on('link.end', $this->onEnd(...), false);
        $node->messenger()->on('state.updated', $this->onUpdated(...), false);
    }

    /** @return list<array<string, mixed>> */
    public function list(State $state, ?string $status = null): array
    {
        $rows = $this->node->db->all(
            'SELECT p.*, k.name, k.address, k.fetched_at, k.error FROM {peer} p LEFT JOIN {known_state} k ON k.id = p.peer_id WHERE p.state_id = ?'
            . ($status === null ? '' : ' AND p.status = ?') . ' ORDER BY k.name',
            $status === null ? [$state->id] : [$state->id, $status]
        );
        foreach ($rows as &$row) {
            $local = $this->node->states()->find($row['peer_id']);
            if ($local !== null) {
                $row['name'] = $local->name;
                $row['address'] = $local->address;
            }
            $row['policy'] = Codec::stored($row['policy']);
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function connected(State $state): array
    {
        return $this->list($state, 'connected');
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $peerId): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {peer} WHERE state_id = ? AND peer_id = ?', [$state->id, $peerId]);
        if ($row !== null) {
            $row['policy'] = Codec::stored($row['policy']);
        }

        return $row;
    }

    public function isConnected(State $state, string $peerId): bool
    {
        return $peerId === $state->id || ($this->find($state, $peerId)['status'] ?? '') === 'connected';
    }

    public function requireConnected(State $state, string $peerId): void
    {
        if (!$this->isConnected($state, $peerId)) {
            throw new UserError($this->node->discovery()->name($peerId) . ' ist nicht mit diesem Staat verbunden.');
        }
        if ($peerId !== $state->id && $this->node->discovery()->known($peerId)?->status === 'closed') {
            throw new UserError($this->node->discovery()->name($peerId) . ' hat den Betrieb eingestellt und nimmt nichts Neues mehr an.');
        }
        if ($state->status === 'closed') {
            throw new UserError($state->name . ' ist geschlossen. Neues lässt sich erst nach dem Öffnen beginnen.');
        }
        $this->node->states()->requireHere($state);
    }

    /** Ob ein Partner diese Fähigkeit in seinem Profil nennt. */
    public function offers(string $peerId, string $capability): bool
    {
        return $this->node->discovery()->known($peerId)?->supports($capability) ?? false;
    }

    /** Fragt eine Verbindung an oder nimmt eine offene Anfrage an. */
    public function request(State $state, string $address, string $note = ''): string
    {
        $profile = $this->node->discovery()->locate($address);
        if ($profile->id === $state->id) {
            throw new UserError('Das ist die Adresse des eigenen Staates.', 'address');
        }
        if ($profile->status === 'closed') {
            throw new UserError("{$profile->name} ist geschlossen.", 'address');
        }
        $current = $this->find($state, $profile->id)['status'] ?? '';
        if ($current === 'connected') {
            throw new UserError("{$profile->name} ist schon mit diesem Staat verbunden.", 'address');
        }
        if ($current === 'blocked') {
            throw new UserError("{$profile->name} ist gesperrt. Hebe zuerst die Sperre auf.", 'address');
        }
        if ($current === 'invited') {
            $this->accept($state, $profile->id);

            return $profile->id;
        }
        $this->node->db->transaction(function () use ($state, $profile, $note): void {
            $this->save($state->id, $profile->id, 'requested', \mb_substr($note, 0, 1000));
            $this->node->messenger()->send($state, $profile->id, 'link.request', $this->introduction($state, $note));
        });
        $this->node->flush();

        return $profile->id;
    }

    /** @return array<string, mixed> */
    private function introduction(State $state, string $note = ''): array
    {
        $body = ['address' => $state->address, 'profile' => $this->node->states()->profileJws($state)];
        if (\trim($note) !== '') {
            $body['note'] = \mb_substr(\trim($note), 0, 1000);
        }

        return $body;
    }

    public function accept(State $state, string $peerId): void
    {
        $this->expect($state, $peerId, ['invited']);
        $this->node->db->transaction(function () use ($state, $peerId): void {
            $this->save($state->id, $peerId, 'connected');
            $this->node->messenger()->send($state, $peerId, 'link.accept', $this->introduction($state));
        });
        $this->node->fire('peer.connected', ['state' => $state->id, 'peer' => $peerId]);
        $this->node->flush();
    }

    public function decline(State $state, string $peerId, string $note = ''): void
    {
        $this->expect($state, $peerId, ['invited']);
        $this->save($state->id, $peerId, 'declined');
        $this->node->messenger()->send($state, $peerId, 'link.decline', $note === '' ? [] : ['note' => \mb_substr($note, 0, 1000)]);
        $this->node->flush();
    }

    /** Beendet die Verbindung. Vorgänge und Belege bleiben erhalten. */
    public function end(State $state, string $peerId, string $note = ''): void
    {
        $this->expect($state, $peerId, ['connected', 'requested']);
        $this->save($state->id, $peerId, 'ended');
        $this->node->messenger()->send($state, $peerId, 'link.end', $note === '' ? [] : ['note' => \mb_substr($note, 0, 1000)]);
        $this->node->flush();
    }

    /** Sperrt einen Staat. Die Gegenseite erfährt davon nur durch abgelehnte Nachrichten. */
    public function block(State $state, string $peerId): void
    {
        $this->save($state->id, $peerId, 'blocked');
    }

    public function unblock(State $state, string $peerId): void
    {
        $this->expect($state, $peerId, ['blocked']);
        $this->save($state->id, $peerId, 'ended');
    }

    /** @param list<string> $allowed */
    private function expect(State $state, string $peerId, array $allowed): void
    {
        if (!\in_array($this->find($state, $peerId)['status'] ?? '', $allowed, true)) {
            throw new UserError('Das ist beim aktuellen Stand der Verbindung nicht möglich.');
        }
    }

    private function save(string $stateId, string $peerId, string $status, ?string $note = null): void
    {
        $now = $this->node->clock->now();
        $this->node->db->insertIfMissing('peer', [
            'state_id' => $stateId, 'peer_id' => $peerId, 'status' => $status, 'policy' => '{}', 'failures' => 0, 'updated_at' => $now,
            'recognition' => 'none', 'their_recognition' => 'none',
        ]);
        $set = ['status' => $status, 'updated_at' => $now];
        if ($note !== null) {
            $set['note'] = $note;
        }
        if ($status === 'connected') {
            $set += ['connected_at' => $now, 'failures' => 0, 'last_contact_at' => $now];
        }
        $this->node->db->update('peer', $set, ['state_id' => $stateId, 'peer_id' => $peerId]);
    }

    /** @param array<string, mixed> $policy */
    public function setPolicy(State $state, string $peerId, array $policy): void
    {
        $this->node->db->update('peer', ['policy' => $policy], ['state_id' => $state->id, 'peer_id' => $peerId]);
    }

    public function policy(State $state, string $peerId, string $key, mixed $default = null): mixed
    {
        return $this->find($state, $peerId)['policy'][$key] ?? $default;
    }

    /** Öffentliche Liste der verbundenen Partner. @return list<array{id: string, address: string, name: string}> */
    public function publicList(State $state): array
    {
        $list = [];
        foreach ($this->connected($state) as $peer) {
            if (($peer['policy']['hidden'] ?? false) !== true && $peer['address'] !== null) {
                $list[] = ['id' => $peer['peer_id'], 'address' => $peer['address'], 'name' => $peer['name']];
            }
        }

        return \array_slice($list, 0, 200);
    }

    /**
     * Staaten, die Partner in ihrem Profil nennen und die noch nicht verbunden sind.
     *
     * @return list<array{id: string, address: string, name: string, via: list<string>}>
     */
    public function suggestions(State $state): array
    {
        $found = [];
        $known = \array_column($this->list($state), 'status', 'peer_id');
        foreach ($this->connected($state) as $peer) {
            $profile = $this->node->discovery()->known($peer['peer_id']);
            foreach ($profile?->peers() ?? [] as $item) {
                if ($item['id'] !== $state->id && !isset($known[$item['id']]) && (isset($found[$item['id']]) || \count($found) < 500)) {
                    $found[$item['id']] ??= $item + ['via' => []];
                    $found[$item['id']]['via'][] = $profile->name;
                }
            }
        }

        return \array_values($found);
    }

    /** Schickt das eigene Profil an Partner und an Staaten, bei denen eine Anfrage läuft. Wer nur bei uns angefragt hat, bekommt es mit der Antwort. */
    public function announceProfile(State $state): void
    {
        $peers = $this->node->db->all("SELECT peer_id FROM {peer} WHERE state_id = ? AND status IN ('connected', 'requested') ORDER BY peer_id", [$state->id]);
        $body = $peers === [] ? [] : $this->introduction($state);
        foreach ($peers as $peer) {
            $this->node->messenger()->send($state, $peer['peer_id'], 'state.updated', $body);
        }
    }

    /**
     * Anfragen, über die niemand entschieden hat, und abgelehnte Fremde verschwinden nach einiger Zeit. Sie können
     * wieder fragen. Gesperrte und frühere Partner bleiben.
     */
    public function cleanup(): void
    {
        $rows = $this->node->db->all(
            "SELECT state_id, peer_id FROM {peer} WHERE connected_at IS NULL AND status IN ('invited', 'declined', 'ended') AND updated_at < ? AND recognition = 'none' AND their_recognition = 'none' AND alert IS NULL",
            [$this->node->clock->now() - self::UNDECIDED]
        );
        foreach ($rows as $row) {
            $this->node->db->transaction(function () use ($row): void {
                $this->node->db->run("DELETE FROM {message} WHERE state_id = ? AND peer_id = ? AND status <> 'queued' AND type IN ('link.request', 'link.accept', 'link.decline', 'link.end', 'state.updated')", [$row['state_id'], $row['peer_id']]);
                $this->node->db->delete('peer', $row);
            });
        }
    }

    public function alert(string $peerId, string $text): void
    {
        $this->node->db->update('peer', ['alert' => $text], ['peer_id' => $peerId]);
        foreach ($this->node->db->all('SELECT state_id FROM {peer} WHERE peer_id = ?', [$peerId]) as $row) {
            $this->node->notifications()->operators($row['state_id'], 'Warnung: ' . $this->node->discovery()->name($peerId), $text, 'verwaltung/partner/' . $peerId);
        }
    }

    public function clearAlert(State $state, string $peerId): void
    {
        $this->node->db->update('peer', ['alert' => null], ['state_id' => $state->id, 'peer_id' => $peerId]);
    }

    public function contact(string $stateId, string $peerId, bool $success): void
    {
        if ($success) {
            $this->node->db->update('peer', ['failures' => 0, 'last_contact_at' => $this->node->clock->now()], ['state_id' => $stateId, 'peer_id' => $peerId]);
        } else {
            $this->node->db->run('UPDATE {peer} SET failures = failures + 1 WHERE state_id = ? AND peer_id = ?', [$stateId, $peerId]);
        }
    }

    public function profileChanged(Profile $profile, ?Profile $before): void
    {
        if ($before === null) {
            return;
        }
        $news = [];
        if ($before->status !== $profile->status) {
            $news[] = match ($profile->status) {
                'closing' => "{$profile->name} kündigt an, den Betrieb einzustellen. Sichere wichtige Belege.",
                'closed' => "{$profile->name} hat den Betrieb eingestellt. Deine Belege bleiben prüfbar.",
                'moved' => "{$profile->name} ist umgezogen" . ($profile->text('successor') === '' ? '.' : ' nach ' . $profile->text('successor') . '.'),
                default => "{$profile->name} ist wieder in Betrieb.",
            };
        }
        if ($before->address !== $profile->address) {
            $news[] = "{$profile->name} ist jetzt unter {$profile->address} erreichbar. Die Kennung ist unverändert.";
        }
        foreach ($this->node->db->all("SELECT state_id FROM {peer} WHERE peer_id = ? AND status = 'connected'", [$profile->id]) as $row) {
            foreach ($news as $text) {
                $this->node->notifications()->operators($row['state_id'], "{$profile->name}: Neues zum Staat", $text, 'verwaltung/partner/' . $profile->id);
            }
        }
    }

    // Eingehende Nachrichten

    /** Die Nachricht an den Betreiber. @param array<string, mixed> $message */
    private static function note(array $message): string
    {
        $note = $message['body']['note'] ?? '';
        if (!\is_string($note) || \mb_strlen($note) > 1000) {
            throw new ProtocolError('invalid_data', 'Die Mitteilung darf höchstens 1.000 Zeichen lang sein.', ['field' => 'note']);
        }

        return $note;
    }

    /** @param array<string, mixed> $message */
    private function onRequest(State $state, Profile $peer, array $message): array
    {
        $note = self::note($message);
        $status = $this->find($state, $peer->id)['status'] ?? '';
        if ($status === 'connected') {
            return ['link' => 'connected'];
        }
        // Beide Seiten haben gefragt, oder der Betreiber nimmt alle Anfragen an.
        if ($status === 'requested' || $this->node->settings->get($state->id, 'auto_accept', false) === true) {
            $this->save($state->id, $peer->id, 'connected', $note);
            $this->node->messenger()->send($state, $peer->id, 'link.accept', $this->introduction($state));
            $this->node->notifications()->operators($state->id, "{$peer->name} ist verbunden", 'Die Verbindung steht. Jetzt könnt ihr gemeinsam spielen.', 'verwaltung/partner/' . $peer->id, 'request');
            $this->node->fire('peer.connected', ['state' => $state->id, 'peer' => $peer->id]);

            return ['link' => 'connected'];
        }
        if ($status === '' && (int)$this->node->db->value("SELECT COUNT(*) FROM {peer} WHERE state_id = ? AND connected_at IS NULL AND status IN ('invited', 'ended')", [$state->id]) >= self::MAX_STRANGERS) {
            throw new ProtocolError('rate_limited', 'Hier warten schon zu viele Anfragen auf eine Antwort. Bitte versuche es später noch einmal.');
        }
        $this->save($state->id, $peer->id, 'invited', $note);
        $this->node->notifications()->operators($state->id, "{$peer->name} möchte sich verbinden", $note ?: 'Prüfe die Anfrage und entscheide.', 'verwaltung/partner/' . $peer->id, 'request');

        return ['link' => 'pending'];
    }

    /** @param array<string, mixed> $message */
    private function onAccept(State $state, Profile $peer, array $message): array
    {
        $status = $this->find($state, $peer->id)['status'] ?? '';
        if ($status === 'connected') {
            return ['link' => 'connected'];
        }
        if ($status !== 'requested') {
            throw new ProtocolError('invalid_transition', 'Es gibt keine offene Anfrage an diesen Staat.');
        }
        $this->save($state->id, $peer->id, 'connected');
        $this->node->notifications()->operators($state->id, "{$peer->name} hat zugestimmt", 'Die Verbindung steht. Jetzt könnt ihr gemeinsam spielen.', 'verwaltung/partner/' . $peer->id);
        $this->node->fire('peer.connected', ['state' => $state->id, 'peer' => $peer->id]);

        return ['link' => 'connected'];
    }

    /** @param array<string, mixed> $message */
    private function onDecline(State $state, Profile $peer, array $message): array
    {
        $note = self::note($message);
        if (($this->find($state, $peer->id)['status'] ?? '') === 'requested') {
            $this->save($state->id, $peer->id, 'declined');
            $this->node->notifications()->operators($state->id, "{$peer->name} hat abgelehnt", $note ?: 'Die Verbindung kommt nicht zustande.', 'verwaltung/partner/' . $peer->id);
        }

        return [];
    }

    /** @param array<string, mixed> $message */
    private function onEnd(State $state, Profile $peer, array $message): array
    {
        $note = self::note($message);
        $status = $this->find($state, $peer->id)['status'] ?? '';
        if (\in_array($status, ['connected', 'requested', 'invited'], true)) {
            $this->save($state->id, $peer->id, 'ended');
            $this->node->notifications()->operators($state->id, "{$peer->name} hat die Verbindung beendet", $note ?: 'Deine Vorgänge und Belege bleiben erhalten.', 'verwaltung/partner/' . $peer->id);
        }

        return [];
    }

    /** @param array<string, mixed> $message */
    private function onUpdated(State $state, Profile $peer, array $message): array
    {
        return ['revision' => $peer->revision];
    }
}
