<?php

declare(strict_types=1);

namespace MuLink\Federation;

use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Freiwilliges Verzeichnis. Jede Instanz kann eines betreiben, niemand muss eingetragen sein.
 */
final class Directory
{
    public function __construct(private readonly Node $node)
    {
    }

    public function isEnabled(): bool
    {
        return $this->node->settings->get('', 'directory_enabled', false) === true;
    }

    public function handle(Request $request): Response
    {
        if (!$this->isEnabled()) {
            return Response::error(new ProtocolError('not_found', 'Dieser Server betreibt kein Verzeichnis.'));
        }
        if (!$request->isPost()) {
            return Response::json([
                'mulink' => '1.0', 'kind' => 'directory', 'title' => $this->node->settings->get('', 'directory_title', 'µLink-Verzeichnis'),
                'states' => \array_map(static fn (array $r): array => ['id' => $r['id'], 'address' => $r['address'], 'name' => $r['name'], 'description' => $r['description'], 'checkedAt' => \gmdate('Y-m-d\TH:i:s\Z', (int)$r['checked_at'])], $this->list('listed')),
            ], 200, ['Cache-Control' => 'public, max-age=300']);
        }
        // Jede Eintragung löst einen Abruf aus und bleibt hier liegen.
        if (!$this->node->limiter()->allowFrom('directory', $request->clientIp, 10, 3600) || !$this->node->limiter()->allow('directory-day', 500, 86400)) {
            return Response::error(new ProtocolError('rate_limited', 'Zu viele Eintragungen. Bitte versuche es später noch einmal.'));
        }
        try {
            $address = $request->json()['address'] ?? null;
            $status = $this->add(\is_string($address) ? $address : '');

            return Response::json(['status' => $status], $status === 'listed' ? 200 : 202);
        } catch (ProtocolError $e) {
            return Response::error($e->forStrangers());
        } catch (UserError $e) {
            return Response::error(new ProtocolError('invalid_data', $e->getMessage()));
        }
    }

    /** Trägt einen Staat ein. Das Verzeichnis liest das Profil selbst und glaubt keinen fremden Angaben. */
    public function add(string $address, bool $byOperator = false): string
    {
        $profile = $this->node->discovery()->find($address);
        $status = $byOperator || $this->node->settings->get('', 'directory_open', true) === true ? 'listed' : 'waiting';
        $row = self::item($profile) + ['checked_at' => $this->node->clock->now()];
        if (!$this->node->db->insertIfMissing('directory_item', ['id' => $profile->id, 'status' => $status, 'added_at' => $this->node->clock->now()] + $row)) {
            $current = $this->node->db->value('SELECT status FROM {directory_item} WHERE id = ?', [$profile->id]);
            $status = $byOperator ? 'listed' : $current;
            $this->node->db->update('directory_item', $row + ['status' => $status], ['id' => $profile->id]);
        }

        return $status === 'hidden' ? 'waiting' : $status;
    }

    /** @return array<string, string> */
    private static function item(Profile $profile): array
    {
        return ['address' => $profile->address, 'name' => $profile->name, 'description' => \mb_substr($profile->text('description'), 0, 500)];
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $status = null): array
    {
        return $this->node->db->all('SELECT * FROM {directory_item}' . ($status === null ? '' : ' WHERE status = ?') . ' ORDER BY name', $status === null ? [] : [$status]);
    }

    public function setStatus(string $id, string $status): void
    {
        $this->node->db->update('directory_item', ['status' => $status], ['id' => $id]);
    }

    public function remove(string $id): void
    {
        $this->node->db->delete('directory_item', ['id' => $id]);
    }

    /** Prüft jeden Eintrag einmal in der Woche und entfernt Staaten, die seit 60 Tagen fehlen. Jeder Hintergrundlauf schafft einige. */
    public function refresh(int $limit = 20, int $seconds = 5): void
    {
        $start = \microtime(true);
        $now = $this->node->clock->now();
        foreach ($this->node->db->all("SELECT * FROM {directory_item} WHERE checked_at < ? AND status = 'listed' AND (tried_at IS NULL OR tried_at < ?) ORDER BY checked_at LIMIT {$limit}", [$now - 7 * 86400, $now - 86400]) as $row) {
            if (\microtime(true) - $start > $seconds) {
                break;
            }
            // Wer nicht antwortet, soll die Prüfung der übrigen nicht aufhalten.
            $this->node->db->update('directory_item', ['tried_at' => $now], ['id' => $row['id']]);
            try {
                $profile = $this->node->discovery()->find($row['address']);
                // Antwortet unter der Adresse inzwischen ein anderer Staat, ist der alte nicht mehr da. Der neue trägt sich selbst ein.
                if ($profile->id === $row['id']) {
                    $this->node->db->update('directory_item', self::item($profile) + ['checked_at' => $now], ['id' => $row['id']]);

                    continue;
                }
            } catch (ProtocolError | UserError) {
                // Nicht erreichbar, vielleicht nur vorübergehend.
            }
            if ((int)$row['checked_at'] < $now - 60 * 86400) {
                $this->remove($row['id']);
            }
        }
    }

    /** Trägt den eigenen Staat in ein fremdes Verzeichnis ein. */
    public function announce(State $state, string $url): string
    {
        $response = $this->node->http->send('POST', $url, Codec::json(['address' => $state->address]), ['Content-Type' => 'application/json']);
        $data = $response->data();
        if ($response->status >= 300) {
            throw new UserError('Das Verzeichnis hat die Eintragung abgelehnt: ' . Codec::text(\is_array($data['error'] ?? null) ? $data['error']['message'] ?? null : null, 300, "HTTP {$response->status}"));
        }

        return ($data['status'] ?? null) === 'listed' ? 'listed' : 'waiting';
    }
}
