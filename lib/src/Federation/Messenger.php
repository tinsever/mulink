<?php

declare(strict_types=1);

namespace MuLink\Federation;

use MuLink\Crypto\Jws;
use MuLink\Crypto\KeyLog;
use MuLink\Http\Outbound;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Storage\Portions;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Versand und Empfang signierter Nachrichten. Jede Nachricht wird wiederholt, bis eine unterschriebene Quittung
 * vorliegt. Der Empfänger verarbeitet jede Nachricht genau einmal.
 */
final class Messenger
{
    /** Wartezeiten zwischen den Versuchen in Sekunden */
    private const BACKOFF = [30, 120, 600, 1800, 3600, 10800, 21600, 43200];

    /** So viele Sekunden merkt sich der Postausgang höchstens, die ein Partner gebraucht hat. */
    private const PATIENCE = 60;

    private const LIFETIME = 30 * 86400;

    /** Längste erlaubte Laufzeit. Sonst könnte ein alter, gestohlener Schlüssel für immer rückdatierte Nachrichten unterschreiben. */
    private const LONGEST = 60 * 86400;

    /** @var array<string, array{callable, bool}> */
    private array $handlers = [];

    /** @var array<string, list<callable>> */
    private array $outcomes = [];

    /** @var array<string, list<callable>> */
    private array $beforeReceive = [];

    /** @var array<string, list<callable>> */
    private array $beforeOutcome = [];

    public function __construct(private readonly Node $node)
    {
    }

    /** @param callable(State, Profile, array<string, mixed>): array<string, mixed> $handler */
    public function on(string $type, callable $handler, bool $needsConnection = true): void
    {
        $this->handlers[$type] = [$handler, $needsConnection];
    }

    /**
     * Meldet das Ergebnis eines Versands: `$handler(State $state, array $row, ?array $receipt, ?array $error)`.
     */
    public function onOutcome(string $type, callable $handler): void
    {
        $this->outcomes[$type][] = $handler;
    }

    /**
     * Vorbereitung vor der Datenbanktransaktion, etwa um Profile zu laden: `fn(State $state, array $message)`. Läuft nur
     * für Nachrichten verbundener Partner.
     */
    public function beforeReceive(string $type, callable $handler): void
    {
        $this->beforeReceive[$type][] = $handler;
    }

    /** Dasselbe für eine angenommene eigene Nachricht: `fn(State $state, array $receipt)`. */
    public function beforeOutcome(string $type, callable $handler): void
    {
        $this->beforeOutcome[$type][] = $handler;
    }

    /** @return list<string> */
    public function types(): array
    {
        return \array_keys($this->handlers);
    }

    /**
     * Stellt eine Nachricht in den Postausgang. Den Versand erledigt `flush()` oder der nächste Hintergrundlauf.
     *
     * @param array<string, mixed> $body
     * @return string Kennung der Nachricht
     */
    public function send(State $state, string $peerId, string $type, array $body, ?string $ref = null, ?int $expiresAt = null): string
    {
        $id = Codec::uuid();
        $now = $this->node->clock->now();
        $expiresAt ??= $now + self::LIFETIME;
        $jws = $this->node->states()->sign($state, Jws::MESSAGE, [
            'mulink' => Version::PROTOCOL,
            'id' => $id,
            'type' => $type,
            'from' => $state->id,
            'to' => $peerId,
            'time' => $this->node->clock->iso($now),
            'expires' => $this->node->clock->iso($expiresAt),
            'body' => $body === [] ? new \stdClass() : $body,
        ]);
        $limit = $this->node->discovery()->known($peerId)?->maxMessageBytes() ?? 1048576;
        if (\strlen($jws) + 100 > $limit) {
            throw new ProtocolError('too_large', 'Die Nachricht ist zu groß für den Empfänger. Erlaubt sind ' . \round($limit / 1048576 * 0.7, 1) . ' MB einschließlich Anhängen.');
        }
        $this->node->db->insert('message', [
            'state_id' => $state->id, 'direction' => 'out', 'message_id' => $id, 'peer_id' => $peerId, 'type' => $type, 'digest' => Codec::digest($jws), 'jws' => $jws,
            'status' => 'queued', 'attempts' => 0, 'next_at' => $now, 'expires_at' => $expiresAt, 'ref' => $ref, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $id;
    }

    /**
     * Versendet fällige Nachrichten.
     *
     * @param bool $patient auch an Partner, die zuletzt lange brauchten. Sie warten sonst auf den Hintergrundlauf.
     */
    public function deliverDue(int $limit = 20, int $seconds = 20, bool $patient = true): int
    {
        $sent = 0;
        $start = \microtime(true);
        $spent = $slow = $this->slowPeers();
        $unreachable = $patient ? [] : \array_keys($slow);
        // Ohne genug Zeit oder freien Platz bleibt die Post liegen. Ein Versuch, der hier scheitert, wäre nicht die Schuld des Partners.
        while ($sent < $limit && \microtime(true) - $start < $seconds && $this->node->http->isFree()) {
            // Reihum, wer bisher am wenigsten Zeit gebraucht hat. Sonst hielte ein langsamer Partner die Post aller anderen auf.
            $peerId = $this->nextPeer($spent, $unreachable);
            if ($peerId === null) {
                break;
            }
            $now = $this->node->clock->now();
            $row = $this->node->db->one(
                "SELECT m.* FROM {message} m WHERE m.status = 'queued' AND m.next_at <= ? AND m.peer_id = ?"
                // Nach einem Umzug handelt nur noch der neue Server. Der alte sagt bloß, wohin es ging.
                . " AND (m.type = 'state.updated' OR m.state_id NOT IN (SELECT id FROM {state} WHERE status = 'moved'))"
                // Eine Nachricht darf die Zusage der Verbindung nicht überholen, sonst wäre sie endgültig abgelehnt.
                . " AND (m.type LIKE 'link.%' OR NOT EXISTS (SELECT 1 FROM {message} l WHERE l.state_id = m.state_id AND l.direction = 'out' AND l.peer_id = m.peer_id AND l.status = 'queued' AND l.type LIKE 'link.%'))"
                . ' ORDER BY m.next_at, m.id LIMIT 1',
                [$now, $peerId]
            );
            if ($row === null) {
                $unreachable[] = $peerId;
                continue;
            }
            // Nur ein Prozess übernimmt die Nachricht.
            $claimed = $this->node->db->run(
                "UPDATE {message} SET attempts = attempts + 1, next_at = ?, updated_at = ? WHERE id = ? AND attempts = ? AND status = 'queued'",
                [$now + self::BACKOFF[\min((int)$row['attempts'], \count(self::BACKOFF) - 1)], $now, $row['id'], $row['attempts']]
            );
            if ($claimed === 0) {
                continue;
            }
            $row['attempts']++;
            $began = \microtime(true);
            try {
                $reached = $this->deliver($row);
            } catch (\Throwable $e) {
                // Ein Fehler betrifft nur diese Nachricht. Sie wird nach Plan noch einmal versucht.
                $this->node->log($e);
                $reached = true;
                if ($this->node->clock->now() >= (int)$row['expires_at']) {
                    $this->node->db->update('message', ['status' => 'failed', 'next_at' => null, 'error' => ['code' => 'internal', 'message' => 'Die Antwort ließ sich hier nicht verarbeiten.', 'temporary' => false]], ['id' => $row['id'], 'status' => 'queued']);
                }
            }
            if (!$reached) {
                $unreachable[] = $peerId;
            }
            $took = \microtime(true) - $began;
            $spent[$peerId] = ($spent[$peerId] ?? 0.0) + $took;
            if ($took >= 1) {
                $slow[$peerId] = \min(self::PATIENCE, $spent[$peerId]);
                $this->node->settings->set('', 'slow_peers', ['at' => $this->node->clock->now(), 'seconds' => $slow]);
            }
            $sent++;
        }

        return $sent;
    }

    /**
     * Wer lange braucht, kommt auch in den nächsten Läufen erst nach den anderen dran. Sonst hielten wenige langsame
     * Partner mit vielen wartenden Nachrichten jeden Lauf auf. Je Minute verfällt eine Sekunde.
     *
     * @return array<string, float> Sekunden je Partner
     */
    private function slowPeers(): array
    {
        $known = $this->node->settings->get('', 'slow_peers', ['at' => 0, 'seconds' => []]);
        $past = ($this->node->clock->now() - $known['at']) / 60;

        return \array_filter(\array_map(static fn (int|float $seconds): float => $seconds - $past, $known['seconds']), static fn (float $seconds): bool => $seconds > 0);
    }

    /**
     * @param array<string, float> $spent Sekunden je Partner in diesem Lauf
     * @param list<string> $skip
     */
    private function nextPeer(array $spent, array $skip): ?string
    {
        $peers = \array_column($this->node->db->all(
            "SELECT peer_id, MIN(next_at) AS since FROM {message} WHERE status = 'queued' AND next_at <= ? GROUP BY peer_id ORDER BY since, peer_id",
            [$this->node->clock->now()]
        ), 'peer_id');
        $peers = \array_values(\array_diff($peers, $skip));
        \usort($peers, static fn (string $a, string $b): int => ($spent[$a] ?? 0) <=> ($spent[$b] ?? 0));

        return $peers[0] ?? null;
    }

    /**
     * @param array<string, mixed> $row
     * @return bool ob die Gegenstelle erreichbar war
     */
    private function deliver(array $row): bool
    {
        $state = $this->node->states()->find($row['state_id']);
        if ($state === null) {
            $this->node->db->update('message', ['status' => 'failed', 'next_at' => null], ['id' => $row['id']]);

            return true;
        }
        $response = null;
        try {
            $response = $this->transmit($row['peer_id'], $row['jws']);
            $data = $response->data();
            if (!\is_string($data['receipt'] ?? null)) {
                $error = \is_array($data['error'] ?? null) ? $data['error'] : [];
                // Ohne Fehlerbeschreibung antwortet nicht µLink, sondern etwa eine Wartungsseite. Das geht vorbei.
                $code = \is_string($error['code'] ?? null) ? $error['code'] : ($response->status === 413 ? 'too_large' : 'unavailable');
                $code = self::passes($error) ? 'unavailable' : $code;
                throw new ProtocolError($code, \is_string($error['message'] ?? null) ? \mb_substr($error['message'], 0, 500) : "Der Server antwortet mit HTTP {$response->status}.");
            }
            $receipt = $this->verifyReceipt($row, $data['receipt']);
        } catch (ProtocolError $e) {
            $reached = $e->errorCode !== 'unavailable';
            $this->node->peers()->contact($row['state_id'], $row['peer_id'], $reached);
            // Ein unbekannter Schlüssel klärt sich, wenn die Gegenseite unser Profil neu lädt.
            $final = !$e->isTemporary() && !($e->errorCode === 'unknown_key' && $row['attempts'] < 5) || $this->node->clock->now() >= (int)$row['expires_at'];
            $wait = $response->headers['retry-after'] ?? $response->headers['Retry-After'] ?? '';
            // Den technischen Grund zeigt nur die Verwaltung.
            $this->fail($state, $row, $e->toArray() + ($e->getPrevious() === null ? [] : ['reason' => $e->getPrevious()->getMessage()]), $final, wait: \ctype_digit($wait) ? \min((int)$wait, 86400) : 0);
            // Vielleicht ist der Staat umgezogen. Antwortet der alte Server noch, lohnt die Nachfrage sofort.
            if (!$reached && !$final && ($response !== null || $row['attempts'] % 3 === 0)) {
                $this->lookForMove($row['peer_id']);
            }

            return $reached;
        }
        $this->node->peers()->contact($row['state_id'], $row['peer_id'], true);
        if ($receipt['status'] === 'accepted') {
            foreach ($this->beforeOutcome[$row['type']] ?? [] as $handler) {
                $handler($state, $receipt);
            }
            try {
                $this->node->db->transaction(function () use ($state, $row, $data, $receipt): void {
                    $this->node->db->lock('out:' . $row['id']);
                    // Auch nach einem Rückzug zählt eine nachweisliche Annahme.
                    if ($this->node->db->value('SELECT status FROM {message} WHERE id = ?', [$row['id']]) === 'delivered') {
                        return;
                    }
                    $this->node->db->update('message', [
                        'status' => 'delivered', 'receipt' => $data['receipt'], 'next_at' => null, 'error' => null, 'updated_at' => $this->node->clock->now(),
                    ], ['id' => $row['id']]);
                    foreach ($this->outcomes[$row['type']] ?? [] as $handler) {
                        $handler($state, $row, $receipt, null);
                    }
                });
            } catch (ProtocolError $e) {
                if ($e->errorCode === 'unavailable' && $this->node->clock->now() < (int)$row['expires_at']) {
                    // Die Antwort lässt sich gerade nicht prüfen. Der Empfänger schickt auf Nachfrage dieselbe noch einmal.
                    $this->fail($state, $row, $e->toArray(), false);

                    return true;
                }
                // Angenommen, aber mit unbrauchbarer Antwort. Wiederholen hilft nicht, der Betreiber muss es sehen.
                $this->node->db->update('message', ['status' => 'failed', 'receipt' => $data['receipt'], 'next_at' => null, 'error' => $e->toArray()], ['id' => $row['id']]);
                $this->node->notifications()->operators($state->id, $this->node->discovery()->name($row['peer_id']) . ': unklare Antwort', $e->getMessage(), 'verwaltung/nachrichten');
            }
        } else {
            $error = $receipt['error'];
            $temporary = ProtocolError::isTemporaryCode($error['code']) || self::passes($error);
            $this->fail($state, $row, $error, !$temporary || $this->node->clock->now() >= (int)$row['expires_at'], $data['receipt'], $receipt);
        }

        return true;
    }

    /** Holt das Profil eines stummen Partners neu und versucht es an einer neuen Adresse gleich noch einmal. */
    private function lookForMove(string $peerId): void
    {
        if (!$this->node->limiter()->allow('refresh:' . $peerId, 5, 600)) {
            return;
        }
        $before = $this->node->discovery()->known($peerId)?->endpoint('inbox');
        try {
            if ($this->node->discovery()->refresh($peerId)->endpoint('inbox') !== $before) {
                $this->wake($peerId);
            }
        } catch (ProtocolError | UserError) {
            // Weiter nicht erreichbar. Der nächste Versuch folgt nach Plan.
        }
    }

    /** Neuere Versionen dürfen weitere Kürzel verwenden. Dann entscheidet die Angabe der Gegenseite. @param array<string, mixed> $error */
    private static function passes(array $error): bool
    {
        return !ProtocolError::isKnown($error['code'] ?? null) && ($error['temporary'] ?? false) === true;
    }

    private function transmit(string $peerId, string $jws): Response
    {
        $local = $this->node->states()->find($peerId);
        if ($local !== null) {
            return $this->accept($local, $jws);
        }
        $profile = $this->node->discovery()->assured($peerId);

        return $this->node->http->send(
            'POST',
            (string)$profile->endpoint('inbox'),
            Codec::json(['message' => $jws]),
            ['Content-Type' => 'application/json'],
            $this->node->config->maxMessageBytes * 2
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function verifyReceipt(array $row, string $compact): array
    {
        $jws = Jws::parse($compact, Jws::RECEIPT);
        $p = $jws->payload;
        if (($p['message'] ?? null) !== $row['message_id'] || ($p['digest'] ?? null) !== $row['digest'] || ($p['from'] ?? null) !== $row['peer_id'] || ($p['to'] ?? null) !== $row['state_id']) {
            throw new ProtocolError('invalid_signature', 'Die Quittung gehört nicht zu dieser Nachricht.');
        }
        $this->checkSignature($row['peer_id'], $jws, Clock::parse($p['time'] ?? null));
        if (!\in_array($p['status'] ?? null, ['accepted', 'rejected'], true)) {
            throw new ProtocolError('unavailable', 'Die Quittung nennt kein Ergebnis.');
        }
        $p['result'] = \is_array($p['result'] ?? null) ? $p['result'] : [];
        if ($p['status'] === 'rejected') {
            // Ab hier dürfen sich alle auf die Form verlassen, auch wenn die Gegenseite Unsinn schickt.
            $error = \is_array($p['error'] ?? null) ? $p['error'] : [];
            $p['error'] = [
                'code' => \is_string($error['code'] ?? null) ? \mb_substr($error['code'], 0, 100) : 'invalid_request',
                'message' => \is_string($error['message'] ?? null) ? \mb_substr($error['message'], 0, 1000) : 'Die Gegenseite hat abgelehnt.',
                'temporary' => ($error['temporary'] ?? false) === true,
            ] + (\is_array($error['details'] ?? null) && \is_string($error['details']['field'] ?? null) ? ['details' => ['field' => \mb_substr($error['details']['field'], 0, 200)]] : []);
        }

        return $p;
    }

    /** Prüft eine frische Unterschrift und lädt bei unbekanntem Schlüssel einmal das Profil neu. */
    public function checkSignature(string $stateId, Jws $jws, int $at): void
    {
        $profile = $this->node->discovery()->get($stateId);
        try {
            $profile->keys->check($jws, $at, true);
        } catch (ProtocolError $e) {
            if ($e->errorCode !== 'unknown_key' || $this->node->db->inTransaction() || !$this->node->limiter()->allow('refresh:' . $stateId, 5, 600)) {
                throw $e;
            }
            $this->node->discovery()->refresh($stateId)->keys->check($jws, $at, true);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $error
     * @param array<string, mixed>|null $payload
     */
    private function fail(State $state, array $row, array $error, bool $final, ?string $receipt = null, ?array $payload = null, int $wait = 0): void
    {
        $this->node->db->transaction(function () use ($state, $row, $error, $final, $receipt, $payload, $wait): void {
            $now = $this->node->clock->now();
            $set = ['error' => $error, 'updated_at' => $now];
            if ($wait > 0) {
                $set['next_at'] = \max($now + $wait, (int)$this->node->db->value('SELECT next_at FROM {message} WHERE id = ?', [$row['id']]));
            }
            if ($final) {
                $set = ['status' => $receipt === null ? 'failed' : 'rejected', 'receipt' => $receipt, 'next_at' => null] + $set;
            }
            $changed = $this->node->db->update('message', $set, ['id' => $row['id'], 'status' => 'queued']);
            if ($final && $changed > 0) {
                foreach ($this->outcomes[$row['type']] ?? [] as $handler) {
                    $handler($state, $row, $payload, $error);
                }
            }
        });
    }

    /** Stellt eine gescheiterte Nachricht mit neuem Umschlag erneut in den Postausgang. */
    public function retry(State $state, int $id): void
    {
        $row = $this->node->db->one("SELECT * FROM {message} WHERE id = ? AND state_id = ? AND direction = 'out' AND status IN ('queued', 'failed')", [$id, $state->id]);
        if ($row !== null) {
            $this->renew($state, $row);
        }
    }

    /** Verwirft wartende Nachrichten zu einem Bezug, die der Empfänger nachweislich nicht kennt. */
    public function cancel(State $state, string $ref): void
    {
        $this->node->db->run(
            "UPDATE {message} SET status = 'cancelled', next_at = NULL, updated_at = ? WHERE state_id = ? AND direction = 'out' AND ref = ? AND status IN ('queued', 'failed')",
            [$this->node->clock->now(), $state->id, $ref]
        );
    }

    /**
     * Wartende Zustellungen an einen Partner sofort versuchen, etwa wenn er sich gerade gemeldet hat. Hat er um
     * Zurückhaltung gebeten, warten sie weiter, außer der Betreiber möchte es so ($all).
     */
    public function wake(string $peerId, bool $all = false): void
    {
        $slow = $all ? $this->slowPeers() : [];
        if (isset($slow[$peerId])) {
            unset($slow[$peerId]);
            $this->node->settings->set('', 'slow_peers', ['at' => $this->node->clock->now(), 'seconds' => $slow]);
        }
        // In einer Transaktion, damit die Verbindung eine Verklemmung mit einer laufenden Zustellung selbst wiederholt.
        $this->node->db->transaction(fn () => $this->node->db->run(
            "UPDATE {message} SET next_at = ? WHERE peer_id = ? AND direction = 'out' AND status = 'queued' AND attempts > 0 AND next_at > ?"
            . ($all ? '' : " AND (error IS NULL OR error NOT LIKE '%rate_limited%')"),
            [$this->node->clock->now(), $peerId, $this->node->clock->now()]
        ));
    }

    /**
     * Unterschreibt wartende Nachrichten neu, nachdem ein Schlüssel widerrufen wurde. Auch enthaltene Schritte
     * bekommen eine neue Unterschrift, ihre Kennungen bleiben gleich.
     */
    public function resign(State $state): void
    {
        // Einzeln, denn zusammen passen wartende Nachrichten vielleicht nicht in den Arbeitsspeicher.
        foreach ($this->node->db->all("SELECT id FROM {message} WHERE state_id = ? AND direction = 'out' AND status = 'queued'", [$state->id]) as $row) {
            $this->retry($state, (int)$row['id']);
        }
    }

    /**
     * Neuer Umschlag um denselben Inhalt. Doppelte Inhalte erkennt der Empfänger an ihren eigenen Kennungen.
     *
     * @param array<string, mixed> $row
     */
    private function renew(State $state, array $row): void
    {
        $now = $this->node->clock->now();
        // Als Objekte lesen, damit leere Objekte nicht zu Listen werden.
        $content = static fn (string $jws): \stdClass => \json_decode(Codec::unb64(\explode('.', $jws)[1]), false, 64, \JSON_THROW_ON_ERROR);
        $payload = $content($row['jws']);
        $keys = $this->node->discovery()->get($state->id)->keys;
        if (\is_string($payload->body->step ?? null) && $keys->isRevoked(Jws::parse($payload->body->step, Jws::STEP)->keyName())) {
            // Der neue Schlüssel gilt erst ab jetzt, also auch der Zeitpunkt des Schritts.
            $step = $content($payload->body->step);
            $step->time = $this->node->clock->iso($now);
            $payload->body->step = $this->node->states()->sign($state, Jws::STEP, (array)$step);
        }
        if (\is_string($payload->body->profile ?? null)) {
            $payload->body->profile = $this->node->states()->profileJws($state);
            $payload->body->address = $state->address;
        }
        if (\is_string($payload->body->status ?? null)) {
            $payload->body->status = $this->node->credentials()->statusJws($state, $content($payload->body->status)->credential);
        }
        $payload->id = Codec::uuid();
        $payload->time = $this->node->clock->iso($now);
        $payload->expires = $this->node->clock->iso($now + self::LIFETIME);
        $jws = $this->node->states()->sign($state, Jws::MESSAGE, (array)$payload);
        $this->node->db->update('message', [
            'message_id' => $payload->id, 'jws' => $jws, 'digest' => Codec::digest($jws), 'status' => 'queued', 'attempts' => 0,
            'next_at' => $now, 'expires_at' => $now + self::LIFETIME, 'updated_at' => $now,
        ], ['id' => $row['id']]);
    }

    /** Verarbeitet eine eingehende Nachricht und antwortet mit einer Quittung. */
    public function accept(State $state, mixed $compact, string $clientIp = ''): Response
    {
        $stranger = null;
        try {
            $jws = Jws::parse($compact, Jws::MESSAGE);
            $message = $this->validateEnvelope($state, $jws);
            $stranger = $this->node->discovery()->known($message['from']) === null ? $message['from'] : null;
            if ($this->node->peers()->isConnected($state, $message['from'])) {
                // Abrufe wegen eines Partners teilen sich keinen Platz mit denen Fremder.
                $this->node->http->identify(Outbound::TRUSTED, $message['from']);
            }
            $peer = $this->identify($state, $message, $clientIp);
            $this->checkSignature($peer->id, $jws, Clock::parse($message['time']));
            $peer = $this->node->discovery()->get($peer->id);
        } catch (ProtocolError $e) {
            if ($stranger !== null) {
                $this->node->discovery()->drop($stranger);
            }

            return Response::error($e);
        }
        try {
            $receipt = $this->process($state, $peer, $jws, $message);
        } catch (ProtocolError $e) {
            // Ohne angenommene Anfrage bleibt auch das Profil eines Fremden nicht hier.
            if ($stranger !== null) {
                $this->node->discovery()->drop($stranger);
            }
            // Vom Abgelehnten bleibt nur ein Vermerk ohne Inhalt, und auch der nur bei Partnern. Sonst könnten Fremde die Datenbank füllen.
            if ($e->errorCode !== 'rate_limited' && $this->node->peers()->isConnected($state, $peer->id)) {
                $this->node->db->insertIfMissing('message', [
                    'state_id' => $state->id, 'direction' => 'in', 'message_id' => $message['id'], 'peer_id' => $peer->id, 'type' => $message['type'], 'digest' => $jws->digest(),
                    'jws' => '', 'status' => 'rejected', 'attempts' => 1, 'error' => $e->toArray(), 'created_at' => $this->node->clock->now(), 'updated_at' => $this->node->clock->now(),
                ]);
            }

            return Response::json(['receipt' => $this->receipt($state, $peer->id, $jws, $message['id'], 'rejected', $e->details['result'] ?? [], $e->toArray())], $e->status());
        }
        $this->node->peers()->contact($state->id, $peer->id, true);
        $this->wake($peer->id);

        return Response::json(['receipt' => $receipt]);
    }

    /** @return array<string, mixed> */
    private function validateEnvelope(State $state, Jws $jws): array
    {
        $m = $jws->payload;
        if (!Version::supports($m['mulink'] ?? null)) {
            throw new ProtocolError('unsupported', 'Diese Protokollversion wird nicht unterstützt.');
        }
        if (
            !Codec::isUuid($m['id'] ?? null) || !KeyLog::isStateId($m['from'] ?? null)
            || !\is_string($m['type'] ?? null) || \preg_match('/^(?=.{2,100}$)(?:[a-z0-9-]+(?:\.[a-z0-9-]+)+:)?[a-z][a-z0-9_.-]*$/D', $m['type']) !== 1
            || !Clock::isTime($m['time'] ?? null) || !Clock::isTime($m['expires'] ?? null) || !$jws->original('body') instanceof \stdClass
            || Clock::parse($m['expires']) > Clock::parse($m['time']) + self::LONGEST
        ) {
            throw new ProtocolError('invalid_request', 'Der Umschlag der Nachricht ist unvollständig.');
        }
        if (($m['to'] ?? null) !== $state->id) {
            throw new ProtocolError('unknown_recipient', 'Die Nachricht ist an einen anderen Staat gerichtet.');
        }
        if ($state->status === 'closed') {
            throw new ProtocolError('not_connected', 'Dieser Staat hat den Betrieb eingestellt.');
        }
        if ($state->status === 'moved') {
            // Hier angenommene Nachrichten kämen am neuen Ort nie an. Der Absender soll es dort versuchen.
            throw new ProtocolError('unavailable', 'Dieser Staat ist umgezogen. Sein Profil nennt die neue Adresse.');
        }
        $now = $this->node->clock->now();
        if (Clock::parse($m['time']) > $now + 600) {
            throw new ProtocolError('invalid_request', 'Die Nachricht trägt einen Zeitpunkt in der Zukunft. Prüfe die Uhr des Servers.');
        }
        if (Clock::parse($m['expires']) < $now) {
            throw new ProtocolError('expired', 'Die Nachricht ist abgelaufen.');
        }

        return $m;
    }

    /** @param array<string, mixed> $message */
    private function identify(State $state, array $message, string $clientIp): Profile
    {
        $discovery = $this->node->discovery();
        $known = $discovery->known($message['from']);
        $offered = $message['body']['profile'] ?? null;
        if (\in_array($message['type'], ['link.request', 'link.accept', 'state.updated'], true) && $this->node->states()->find($message['from']) === null) {
            if (!\is_string($offered)) {
                throw new ProtocolError('invalid_request', 'Der Nachricht fehlt das Profil des Absenders.');
            }
            $profile = Profile::verify($offered);
            if ($profile->id !== $message['from']) {
                throw new ProtocolError('invalid_signature', 'Das Profil gehört nicht zum Absender.');
            }
            if ($known !== null && $known->keys->continues($profile->keys) && $profile->revision < $known->revision) {
                return $known; // Ein überholtes Profil aus einer alten Nachricht. Seine Adresse gibt es vielleicht nicht mehr.
            }
            if ($known === null && $message['type'] !== 'link.request') {
                throw new ProtocolError('not_connected', 'Dieser Staat ist hier nicht verbunden.');
            }
            // Die Adresse gilt erst, wenn sich dort derselbe Staat meldet.
            if ($known === null || $known->address !== $profile->address) {
                $this->limitDiscovery($state, $profile, $clientIp);
                try {
                    $found = $discovery->find($profile->address);
                } catch (ProtocolError $e) {
                    // Ein Server ohne lesbares Dokument ist vielleicht nur gerade gestört. Der Absender soll es wieder versuchen.
                    throw $e->forStrangers();
                }
                if ($found->id !== $message['from']) {
                    throw new ProtocolError('invalid_signature', 'Unter der angegebenen Adresse meldet sich ein anderer Staat.');
                }
            } else {
                $discovery->remember($profile);
            }

            return $discovery->get($message['from']);
        }

        return $known ?? throw new ProtocolError('not_connected', 'Dieser Staat ist hier nicht verbunden.');
    }

    /**
     * Jede solche Nachricht löst einen Abruf bei der genannten Adresse aus. Gezählt wird getrennt, damit ein einzelner
     * Fremder nicht die Anfragen aller anderen verstopft. Verbundene Partner haben ihren eigenen Topf.
     */
    private function limitDiscovery(State $state, Profile $profile, string $clientIp): void
    {
        // Der Ort des Absenders zählt zuerst. Sonst könnte er mit der Adresse eines anderen dessen Topf leeren.
        $limits = $this->node->peers()->isConnected($state, $profile->id)
            ? ["discover:{$profile->id}" => [10, 600]]
            : self::strangerLimits($clientIp) + ['discover-host:' . \explode('/', $profile->address)[0] => [30, 600], 'discover' => [300, 600], 'discover-day' => [1000, 86400]];
        foreach ($limits as $bucket => [$limit, $seconds]) {
            if (!$this->node->limiter()->allow($bucket, $limit, $seconds)) {
                throw new ProtocolError('rate_limited', 'Zu viele Anfragen. Bitte versuche es später noch einmal.');
            }
        }
    }

    /** Auch wer sehr viele Netze hat, füllt den gemeinsamen Topf nicht allein. @return array<string, array{int, int}> */
    private static function strangerLimits(string $clientIp): array
    {
        $limits = [];
        foreach ($clientIp === '' ? [] : Limiter::nets($clientIp) as $length => $net) {
            $limits["discover-ip:{$net}"] = [64 => [10, 600], 48 => [20, 600], 32 => [60, 600]][$length];
            $limits["discover-ip-day:{$net}"] = [64 => [50, 86400], 48 => [100, 86400], 32 => [250, 86400]][$length];
        }

        return $limits;
    }

    /** @param array<string, mixed> $message */
    private function process(State $state, Profile $peer, Jws $jws, array $message): string
    {
        $status = $this->node->peers()->find($state, $peer->id)['status'] ?? '';
        $allowed = $status === 'connected'
            ? $this->node->limiter()->allow("in:{$state->id}:{$peer->id}", 600, 60)
            : $this->node->limiter()->allow("in:{$state->id}:{$peer->id}:fremd", 30, 600);
        if (!$allowed) {
            throw new ProtocolError('rate_limited', 'Zu viele Nachrichten. Bitte versuche es später noch einmal.');
        }
        if ($status === 'blocked') {
            throw new ProtocolError('blocked', 'Dieser Staat nimmt keine Nachrichten von dir an.');
        }
        $handler = $this->handlers[$message['type']] ?? throw new ProtocolError('unsupported', "Der Nachrichtentyp {$message['type']} wird nicht unterstützt.");
        if ($handler[1] && $status !== 'connected') {
            throw new ProtocolError('not_connected', 'Zwischen den Staaten besteht keine Verbindung.');
        }

        foreach ($status === 'connected' ? $this->beforeReceive[$message['type']] ?? [] : [] as $prepare) {
            $prepare($state, $message);
        }

        return $this->node->db->transaction(function () use ($state, $peer, $jws, $message, $handler, $status): string {
            $this->node->db->lock("in:{$state->id}:{$peer->id}");
            $known = $this->node->db->one(
                "SELECT id, digest, status, receipt FROM {message} WHERE state_id = ? AND direction = 'in' AND peer_id = ? AND message_id = ?",
                [$state->id, $peer->id, $message['id']]
            );
            if ($known !== null && $known['status'] === 'received') {
                if ($known['digest'] !== $jws->digest()) {
                    throw new ProtocolError('conflict', 'Diese Nachrichtenkennung wurde schon für einen anderen Inhalt verwendet.');
                }

                return $known['receipt'];
            }
            $result = $handler[0]($state, $peer, $message);
            $receipt = $this->receipt($state, $peer->id, $jws, $message['id'], 'accepted', $result);
            $now = $this->node->clock->now();
            $row = ['type' => $message['type'], 'digest' => $jws->digest(), 'jws' => $status === 'connected' ? $jws->compact : '', 'receipt' => $receipt, 'status' => 'received', 'error' => null, 'updated_at' => $now];
            if ($known !== null) {
                $this->node->db->update('message', $row, ['id' => $known['id']]);
            } else {
                $this->node->db->insert('message', [
                    'state_id' => $state->id, 'direction' => 'in', 'message_id' => $message['id'], 'peer_id' => $peer->id, 'attempts' => 1, 'created_at' => $now,
                ] + $row);
            }

            return $receipt;
        });
    }

    /**
     * Nachrichten mit ihren Quittungen, nach und nach geladen.
     *
     * @param array<string, string> $filter Spalte → Wert
     * @return \Generator<int, array{message: string, receipt: string}>
     */
    public function receipts(State $state, array $filter): \Generator
    {
        $where = \implode('', \array_map(static fn (string $column): string => " AND {$column} = ?", \array_keys($filter)));
        $index = $this->node->db->all("SELECT id, LENGTH(jws) AS size FROM {message} WHERE state_id = ? AND receipt IS NOT NULL AND jws <> ''{$where} ORDER BY id", [$state->id, ...\array_values($filter)]);
        foreach (Portions::read($this->node->db, 'message', $index) as $row) {
            yield ['message' => $row['jws'], 'receipt' => $row['receipt']];
        }
    }

    /** Löscht alte Vermerke, die niemand mehr braucht. Post, Vorgänge und ihre Quittungen bleiben als Belege stehen. */
    public function cleanup(): void
    {
        $this->node->db->run(
            "DELETE FROM {message} WHERE created_at < ? AND ((direction = 'in' AND status = 'rejected')"
            . " OR (status IN ('received', 'delivered', 'cancelled') AND type IN ('case.list', 'case.sync', 'state.updated', 'event.subscribe', 'event.unsubscribe', 'link.request', 'link.accept', 'link.decline', 'link.end')))",
            [$this->node->clock->now() - 60 * 86400]
        );
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed>|null $error
     */
    private function receipt(State $state, string $peerId, Jws $jws, string $messageId, string $status, array $result, ?array $error = null): string
    {
        $payload = [
            'mulink' => Version::PROTOCOL,
            'message' => $messageId,
            'digest' => $jws->digest(),
            'from' => $state->id,
            'to' => $peerId,
            'time' => $this->node->clock->iso(),
            'status' => $status,
            'result' => $result === [] ? new \stdClass() : $result,
        ];
        if ($error !== null) {
            unset($error['details']['result']);
            $payload['error'] = \array_filter($error, static fn (mixed $value): bool => $value !== []);
        }

        return $this->node->states()->sign($state, Jws::RECEIPT, $payload);
    }
}
