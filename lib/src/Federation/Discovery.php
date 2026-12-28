<?php

declare(strict_types=1);

namespace MuLink\Federation;

use MuLink\Crypto\KeyLog;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Findet Staaten über ihre Adresse und merkt sich ihre geprüften Profile.
 */
final class Discovery
{
    /** So lange gilt eine geprüfte Adresse beim Versand als sicher, in Sekunden. */
    private const ASSURED = 3600;

    /** So viele Profile bleiben im Arbeitsspeicher. Jedes braucht bis zu einem halben Megabyte. */
    private const CACHED = 40;

    /** Danach verschwinden Profile, mit denen dieser Server nichts zu tun hat, in Sekunden. */
    private const UNUSED = 3 * 86400;

    /** So viele Abrufe löst die Suche nach einer eingetippten Adresse höchstens aus, Umleitungen mitgezählt. */
    private const PLACES = 4;

    /** @var array<string, Profile|null> */
    private array $cache = [];

    /** @var array<string, string> Namen brauchen fast alle Seiten, das ganze Profil kaum eine. */
    private array $names = [];

    public function __construct(private readonly Node $node)
    {
    }

    /** Ruft das Profil zu einer Adresse frisch ab und speichert es. */
    public function find(string $input): Profile
    {
        $address = Address::state($input);
        $local = $this->node->states()->byAddress($address);
        if ($local !== null) {
            return $this->known($local->id) ?? throw new ProtocolError('not_found', 'Der Staat hat noch kein Profil.');
        }

        return $this->search($this->candidates($address), [$address]);
    }

    /**
     * Sucht an mehreren Orten nach einer von mehreren Adressen.
     *
     * @param list<string> $urls Orte eines Dokuments
     * @param list<string> $addresses gesuchte Staatsadressen, die genaueste zuerst
     */
    private function search(array $urls, array $addresses): Profile
    {
        $error = null;
        $silent = [];
        foreach ($urls as $url) {
            if ($error !== null && !$this->node->http->mayAsk()) {
                break;
            }
            if (isset($silent[self::server($url)])) {
                continue; // Wer an einem Ort nicht antwortet, tut es an den übrigen auch nicht.
            }
            try {
                $document = $this->document($url, $silent);
            } catch (ProtocolError $e) {
                $error ??= $e;
                if ($e->errorCode === 'rate_limited') {
                    throw $e;
                }
                continue;
            }
            foreach ($addresses as $address) {
                try {
                    $profile = $this->pick($document, $url, $address);
                    if ($profile === null) {
                        continue;
                    }
                    if ($profile->address !== $address) {
                        $profile = $this->confirm($profile, $profile->address);
                    } elseif ($profile->status === 'moved') {
                        $profile = $this->follow($profile);
                    }
                    $this->remember($profile, true);

                    return $profile;
                } catch (ProtocolError $e) {
                    // Eine falsche Unterschrift ist wichtiger als ein fehlendes Dokument.
                    if ($error === null || \in_array($e->errorCode, ['invalid_signature', 'conflict'], true)) {
                        $error = $e;
                    }
                    if ($e->errorCode === 'conflict') {
                        throw $e;
                    }
                }
            }
        }
        throw $error ?? new ProtocolError('not_found', "Unter {$addresses[0]} wurde kein µLink-Staat gefunden.");
    }

    /** Sucht den Staat zu einer Eingabe von Hand. Sie darf auch ein Link auf eine Seite des Staates sein. */
    public function locate(string $input): Profile
    {
        $guesses = Address::guesses($input);
        foreach ($guesses as $address) {
            if ($this->node->states()->byAddress($address) !== null) {
                return $this->find($address);
            }
        }
        if (\count($guesses) === 1) {
            return $this->node->http->atMost(self::PLACES, fn (): Profile => $this->find($guesses[0]));
        }
        // Eine Tilde verrät, wo der Staat liegt. Sonst liegt er eher weit oben, und was danach kommt, gehört zur Seite.
        $urls = \array_merge(...\array_map($this->candidates(...), $guesses));
        if (!\str_contains($input, '~')) {
            \usort($urls, static fn (string $a, string $b): int => \substr_count($a, '/') <=> \substr_count($b, '/'));
        }

        return $this->node->http->atMost(self::PLACES, fn (): Profile => $this->search(\array_values(\array_unique($urls)), $guesses));
    }

    /** Prüft von außen, ob andere Staaten das eigene Profil finden. Bei Problemen beschreibt die Ausnahme den Grund. */
    public function checkOwn(State $state): void
    {
        $error = null;
        foreach ($this->candidates($state->address) as $url) {
            try {
                $profile = $this->load($url, $state->address);
                if ($profile !== null && $profile->id === $state->id) {
                    return;
                }
                $error ??= new ProtocolError('conflict', "Unter {$state->address} meldet sich ein anderer Staat.");
            } catch (ProtocolError $e) {
                $error ??= $e;
            }
        }
        throw $error ?? new ProtocolError('not_found', "Unter {$state->address} ist kein Profil zu finden.");
    }

    /** @return list<string> */
    private function candidates(string $address): array
    {
        [$host, $path] = \array_pad(\explode('/', $address, 2), 2, '');
        $file = '/.well-known/mulink.json';
        $urls = [];
        foreach ($this->schemes($host) as $scheme) {
            $urls[] = "{$scheme}://{$host}{$file}";
            if ($path !== '') {
                $urls[] = "{$scheme}://{$host}/{$path}{$file}";
                if (\str_contains($path, '/')) {
                    $urls[] = "{$scheme}://{$host}/" . \dirname($path) . $file;
                }
            }
        }

        return $urls;
    }

    /** Außerhalb lokaler Tests immer nur HTTPS. @return list<string> */
    private function schemes(string $host): array
    {
        if (!$this->node->config->allowInsecure || \preg_match('/^(localhost|[^\/]*\.(test|localhost|internal)|[a-z0-9-]+|\[[0-9a-f:]+\]|\d+(\.\d+){3})(:\d+)?$/', $host) !== 1) {
            return ['https'];
        }

        return \preg_match('/:\d+$/', $host) === 1 ? ['http'] : ['https', 'http'];
    }

    private function load(string $url, string $address): ?Profile
    {
        return $this->pick($this->document($url), $url, $address);
    }

    private static function server(string $url): string
    {
        return (string)\preg_replace('#^(https?://[^/]+).*$#', '$1', $url);
    }

    /**
     * @param array<string, bool> $silent bekommt den Server dazu, wenn er gar nicht antwortet
     * @return array<string, mixed>
     */
    private function document(string $url, array &$silent = []): array
    {
        try {
            $response = $this->node->http->send('GET', $url, '', [], 2097152);
        } catch (ProtocolError $e) {
            if ($e->errorCode === 'unavailable') {
                $silent[self::server($url)] = true;
            }
            throw $e;
        }
        if (\in_array($response->status, [301, 302, 307, 308], true)) {
            throw new ProtocolError('unavailable', \parse_url($url, \PHP_URL_HOST) . ' leitet zu oft weiter.');
        }
        if ($response->status !== 200) {
            throw new ProtocolError(
                $response->status >= 500 ? 'unavailable' : 'not_found',
                \parse_url($url, \PHP_URL_HOST) . " bietet kein µLink-Profil an (HTTP {$response->status})."
            );
        }
        try {
            $document = $response->decode();
        } catch (ProtocolError) {
            throw new ProtocolError('not_found', \parse_url($url, \PHP_URL_HOST) . ' bietet kein lesbares µLink-Profil an.');
        }
        if (!Version::supports($document['mulink'] ?? null) || !\is_array($document['states'] ?? null)) {
            throw new ProtocolError('unsupported', 'Der Server verwendet eine nicht unterstützte Protokollversion.');
        }

        return $document;
    }

    /** @param array<string, mixed> $document */
    private function pick(array $document, string $url, string $address): ?Profile
    {
        $default = null;
        foreach ($document['states'] as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            if (($entry['address'] ?? null) === $address) {
                return Profile::verify($entry['profile'] ?? null);
            }
            if (($entry['default'] ?? false) === true || \count($document['states']) === 1) {
                $default = $entry;
            }
        }
        // Ohne genaue Übereinstimmung gilt der Standardstaat, wenn die Adresse auf den Ablageort des Dokuments zeigt.
        $base = (string)\preg_replace(['#^https?://#', '#/\.well-known/mulink\.json$#'], '', $url);

        return $default !== null && $base === $address ? Profile::verify($default['profile'] ?? null) : null;
    }

    /**
     * Ein Profil darf eine andere Adresse nennen, etwa nach einem Umzug. Sie gilt nur, wenn sich dort derselbe Staat
     * meldet. Sonst könnte sich jeder Staat mit der Adresse eines anderen schmücken.
     */
    private function confirm(Profile $profile, string $claimed): Profile
    {
        try {
            $address = Address::state($claimed);
        } catch (UserError) {
            $address = '';
        }
        $own = $this->node->states()->byAddress($address);
        $offline = null;
        foreach ($address !== $claimed || $own !== null ? [] : $this->candidates($address) as $url) {
            try {
                $found = $this->load($url, $address);
            } catch (ProtocolError $e) {
                $offline = $e->isTemporary() ? $e : $offline;
                continue;
            }
            if ($found !== null && $found->id === $profile->id && $found->address === $address) {
                return $found;
            }
        }
        throw $offline ?? new ProtocolError('conflict', "Das Profil nennt die Adresse {$claimed}. Dort meldet sich dieser Staat aber nicht.");
    }

    /** Der alte Server nennt die neue Adresse. Meldet sich dort derselbe Staat, gilt dessen Profil. */
    private function follow(Profile $profile): Profile
    {
        try {
            return $profile->text('successor') === '' ? $profile : $this->confirm($profile, $profile->text('successor'));
        } catch (ProtocolError) {
            return $profile; // Ein anderer Staat als Nachfolger oder ein noch nicht erreichbarer Server.
        }
    }

    /**
     * Übernimmt ein geprüftes Profil, wenn es das bekannte fortsetzt.
     *
     * @param bool $fetched Kam das Profil von seiner Adresse? Nur dann ist belegt, dass sie diesem Staat gehört.
     */
    public function remember(Profile $profile, bool $fetched = false): void
    {
        if ($this->node->states()->find($profile->id) !== null) {
            return;
        }
        $known = $this->known($profile->id);
        if ($known !== null) {
            if (!$profile->keys->continues($known->keys)) {
                if ($known->keys->continues($profile->keys)) {
                    return; // Ein älterer Stand, etwa aus einem Zwischenspeicher.
                }
                $this->node->peers()->alert($profile->id, 'Die Schlüsselakte dieses Staates widerspricht der bekannten Akte. Kläre mit dem Betreiber, was passiert ist, bevor du weiterspielst.');
                throw new ProtocolError('conflict', 'Die Schlüsselakte widerspricht der bekannten Akte dieses Staates.');
            }
            if ($profile->revision < $known->revision && \count($profile->keys->entries) <= \count($known->keys->entries)) {
                return;
            }
        }
        $row = [
            'address' => $profile->address, 'name' => $profile->name, 'profile_jws' => $profile->jws, 'revision' => $profile->revision,
        ] + ($fetched ? ['fetched_at' => $this->node->clock->now(), 'error' => null, 'strange_since' => null] : []);
        if (!$this->node->db->insertIfMissing('known_state', ['id' => $profile->id] + $row + ['fetched_at' => 0])) {
            $this->node->db->update('known_state', $row, ['id' => $profile->id]);
        }
        $this->keep($profile->id, $profile);
        if ($known !== null && $known->address !== $profile->address) {
            $this->node->fire('peer.moved', ['peer' => $profile->id, 'from' => $known->address, 'to' => $profile->address]);
        }
        $this->node->peers()->profileChanged($profile, $known);
    }

    /** Gespeichertes Profil eines Staates. */
    public function known(string $id): ?Profile
    {
        if (!\array_key_exists($id, $this->cache)) {
            $local = $this->node->states()->find($id);
            $jws = $local !== null
                ? $this->node->states()->profileJws($local)
                : $this->node->db->value('SELECT profile_jws FROM {known_state} WHERE id = ?', [$id]);
            $this->keep($id, \is_string($jws) && $jws !== '' ? Profile::stored($jws) : null);
        }

        return $this->cache[$id];
    }

    private function keep(string $id, ?Profile $profile): void
    {
        unset($this->cache[$id], $this->names[$id]);
        if (\count($this->cache) >= self::CACHED) {
            unset($this->cache[\array_key_first($this->cache)]);
        }
        $this->cache[$id] = $profile;
    }

    public function get(string $id): Profile
    {
        return $this->known($id) ?? throw new ProtocolError('not_found', 'Dieser Staat ist hier nicht bekannt.');
    }

    /** Holt das Profil eines bekannten Staates neu. Fehler lassen den alten Stand bestehen. */
    public function refresh(string $id): Profile
    {
        $known = $this->get($id);
        if ($this->node->states()->find($id) !== null) {
            return $known;
        }
        try {
            $fresh = $this->find($known->address);
            if ($fresh->id !== $id) {
                $this->strange($id, $known);
                throw new ProtocolError('conflict', "Unter {$known->address} meldet sich jetzt ein anderer Staat.");
            }
        } catch (ProtocolError $e) {
            $this->node->db->update('known_state', ['error' => $e->detail()], ['id' => $id]);
            throw $e;
        }

        return $this->get($id);
    }

    /** Die Adresse eines Partners gehört jetzt jemand anderem, etwa weil die Domain abgelaufen ist. */
    private function strange(string $id, Profile $known): void
    {
        $new = $this->node->db->run('UPDATE {known_state} SET strange_since = ? WHERE id = ? AND strange_since IS NULL', [$this->node->clock->now(), $id]);
        if ($new > 0) {
            $this->node->peers()->alert($id, "Unter {$known->address} meldet sich ein anderer Staat, vielleicht hat die Domain den Besitzer gewechselt. Es wird nichts mehr dorthin geschickt, bis sich {$known->name} wieder meldet.");
        }
    }

    /**
     * Profil für den Versand. Eine Nachricht geht erst hinaus, wenn die Adresse nachweislich noch dem Empfänger gehört.
     * Sonst läse der neue Besitzer einer Domain die Post mit.
     */
    public function assured(string $id): Profile
    {
        $row = $this->node->db->one('SELECT fetched_at, strange_since FROM {known_state} WHERE id = ?', [$id]);
        if ($row !== null && $row['strange_since'] === null && (int)$row['fetched_at'] > $this->node->clock->now() - self::ASSURED) {
            return $this->get($id);
        }
        try {
            return $this->refresh($id);
        } catch (ProtocolError $e) {
            throw $e->errorCode === 'unavailable' ? $e : new ProtocolError('unavailable', 'Die Zustellung ruht. ' . $e->getMessage());
        }
    }

    public function name(string $stateId): string
    {
        if (isset($this->cache[$stateId])) {
            return $this->cache[$stateId]->name;
        }

        return $this->names[$stateId] ??= $this->node->states()->find($stateId)->name ?? $this->node->db->value('SELECT name FROM {known_state} WHERE id = ?', [$stateId]) ?? 'Unbekannter Staat';
    }

    public function forget(?string $id = null): void
    {
        if ($id === null) {
            $this->cache = $this->names = [];
        } else {
            unset($this->cache[$id], $this->names[$id]);
        }
    }

    /**
     * Löscht Profile ohne jeden Bezug: Fremde, die nur angefragt haben, Gäste und Verschreiber. Wo noch eine
     * Unterschrift dieses Staates liegt, bleibt sein Profil, denn nur damit lässt sie sich prüfen.
     */
    public function cleanup(): void
    {
        $unused = \array_column($this->node->db->all(
            'SELECT k.id FROM {known_state} k LEFT JOIN {peer} p ON p.peer_id = k.id LEFT JOIN {directory_item} d ON d.id = k.id WHERE p.peer_id IS NULL AND d.id IS NULL AND k.fetched_at < ?',
            [$this->node->clock->now() - self::UNUSED]
        ), 'id', 'id');
        foreach (['known_entity' => 'state_id', 'case' => 'host_id', 'case_party' => 'party_state', 'message' => 'peer_id', 'mail' => 'origin', 'event' => 'origin', 'credential' => 'issuer_id'] as $table => $column) {
            $unused = $unused === [] ? [] : \array_diff_key($unused, \array_column($this->node->db->all("SELECT DISTINCT {$column} FROM {{$table}}"), $column, $column));
        }
        \array_map($this->drop(...), $unused);
    }

    /** Löscht das Profil eines Staates, der hier nie angefragt hat oder dessen Anfrage gescheitert ist. */
    public function drop(string $id): void
    {
        $this->node->db->run('DELETE FROM {known_state} WHERE id = ? AND NOT EXISTS (SELECT 1 FROM {peer} WHERE peer_id = ?)', [$id, $id]);
        $this->forget($id);
    }

    /**
     * Fragt einen Leseendpunkt eines Partners ab.
     *
     * @param array<string, string|int|null> $params
     */
    public function query(string $stateId, string $endpoint, array $params, int $maxBytes = 1048576): Response
    {
        $local = $this->node->states()->find($stateId);
        if ($local !== null) {
            return $this->node->endpoint()->handle($local, $endpoint, new Request('GET', '/', \array_filter($params, static fn ($v): bool => $v !== null)));
        }
        $url = $this->get($stateId)->endpoint($endpoint)
            ?? throw new ProtocolError('unsupported', $this->name($stateId) . ' bietet diese Funktion nicht an.');

        return $this->node->http->send('GET', Url::with($url, $params), '', [], $maxBytes);
    }

    /**
     * Fragt eine der Verzeichnisadressen ab, die der Betreiber eingetragen hat.
     *
     * @return list<array{id: string, address: string, name: string, description: string}>
     */
    public function directory(string $url): array
    {
        $response = $this->node->http->send('GET', $url, '', [], 2097152);
        if ($response->status !== 200) {
            throw new ProtocolError('unavailable', 'Das Verzeichnis antwortet nicht.');
        }
        $found = [];
        $states = $response->decode()['states'] ?? null;
        foreach (\is_array($states) ? \array_slice($states, 0, 2000) : [] as $item) {
            if (\is_array($item) && \is_string($item['address'] ?? null) && KeyLog::isStateId($item['id'] ?? null)) {
                $found[] = [
                    'id' => $item['id'],
                    'address' => \mb_substr($item['address'], 0, 200),
                    'name' => Codec::text($item['name'] ?? null, 120, $item['address']),
                    'description' => Codec::text($item['description'] ?? null, 500),
                ];
            }
        }

        return $found;
    }
}
