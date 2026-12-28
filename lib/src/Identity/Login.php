<?php

declare(strict_types=1);

namespace MuLink\Identity;

use MuLink\Crypto\Jws;
use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Anmeldung bei fremden Diensten nach OAuth 2.0 mit PKCE und OpenID-Connect-Ausweis. Dienste brauchen keine
 * Registrierung, ihre Kennung ist die Adresse ihrer Beschreibung.
 */
final class Login
{
    public const SCOPES = [
        'openid' => 'Name und Adresse der gewählten Identität',
        'profile' => 'Bild und Beschreibung aus dem öffentlichen Profil',
        'offices' => 'Aktuelle Ämter',
        'credentials' => 'Nachweise, die du einzeln auswählst',
    ];

    /** So viele Nachweise gehen bei einer Anmeldung höchstens mit. */
    private const MAX_CREDENTIALS = 20;

    public function __construct(private readonly Node $node)
    {
    }

    public function issuer(State $state): string
    {
        // Ohne HTTPS läuft nur eine Testinstanz auf dem eigenen Rechner.
        $plain = $this->node->config->allowInsecure && \str_starts_with($this->node->config->urls->endpoint('token', $state), 'http://');

        return ($plain ? 'http://' : 'https://') . $state->address;
    }

    // Als Heimat

    /**
     * Prüft die Anfrage eines Dienstes.
     *
     * @param array<string, mixed> $query
     * @return array{client_id: string, name: string, host: string, uri: ?string, redirect_uri: string, scopes: list<string>, state: ?string, nonce: ?string, challenge: string}
     */
    public function request(array $query): array
    {
        $text = static fn (string $key): string => \is_string($query[$key] ?? null) ? $query[$key] : '';
        $clientId = $text('client_id');
        $redirect = $text('redirect_uri');
        $insecure = $this->node->config->allowInsecure;
        if (!self::isClientId($clientId, $insecure) || !Url::isWeb($redirect, $insecure) || \str_contains($redirect, '#')) {
            throw new UserError('Der Dienst hat eine ungültige Anmeldeanfrage geschickt.');
        }
        if ($text('response_type') !== 'code' || $text('code_challenge_method') !== 'S256' || \preg_match('/^[A-Za-z0-9_-]{43}$/D', $text('code_challenge')) !== 1) {
            throw new UserError('Der Dienst verwendet ein nicht unterstütztes Anmeldeverfahren.');
        }
        try {
            $response = $this->node->http->send('GET', $clientId, '', [], 65536);
            // Eine offene Umleitung auf einer fremden Seite darf keine Dienstbeschreibung unterschieben.
            $client = $response->status === 200 && !$response->redirected ? $response->decode() : [];
        } catch (ProtocolError) {
            throw new UserError('Die Beschreibung des Dienstes ist nicht abrufbar.');
        }
        if (($client['client_id'] ?? null) !== $clientId || !\in_array($redirect, (array)($client['redirect_uris'] ?? []), true)) {
            throw new UserError('Die Beschreibung des Dienstes passt nicht zu seiner Anfrage. Die Anmeldung wurde abgebrochen.');
        }
        $methods = $client['token_endpoint_auth_methods_supported'] ?? $client['token_endpoint_auth_method'] ?? 'none';
        if (!\in_array('none', (array)$methods, true) || !\in_array('authorization_code', (array)($client['grant_types'] ?? 'authorization_code'), true) || !\in_array('code', (array)($client['response_types'] ?? 'code'), true)) {
            throw new UserError('Der Dienst verwendet ein nicht unterstütztes Anmeldeverfahren.');
        }
        $scopes = \array_values(\array_intersect(\array_keys(self::SCOPES), [...\explode(' ', $text('scope')), 'openid']));

        return [
            'client_id' => $clientId,
            'name' => \mb_substr(\is_string($client['client_name'] ?? null) ? $client['client_name'] : (string)\parse_url($clientId, \PHP_URL_HOST), 0, 100),
            'host' => (string)\parse_url($clientId, \PHP_URL_HOST),
            'uri' => Url::isWeb($client['client_uri'] ?? null, $insecure) ? $client['client_uri'] : null,
            'redirect_uri' => $redirect,
            'scopes' => $scopes,
            'state' => $text('state') === '' ? null : \substr($text('state'), 0, 1000),
            'nonce' => $text('nonce') === '' ? null : \substr($text('nonce'), 0, 250),
            'challenge' => $text('code_challenge'),
        ];
    }

    /** Kennung eines Dienstes nach dem OAuth-Entwurf „Client ID Metadata Document“, Abschnitt 3. */
    private static function isClientId(string $url, bool $insecure): bool
    {
        if (!Url::isWeb($url, $insecure) || \str_contains($url, '#')) {
            return false;
        }
        $parts = \parse_url($url);
        $path = (string)($parts['path'] ?? '');

        return !isset($parts['user']) && !isset($parts['pass']) && $path !== '' && $path !== '/' && \array_intersect(\explode('/', \str_ireplace('%2e', '.', $path)), ['.', '..']) === [];
    }

    /**
     * Erteilt die Freigabe und liefert die Rücksprungadresse.
     *
     * @param array<string, mixed> $request Ergebnis von `request()`
     * @param list<string> $scopes freigegebene Daten
     * @param list<string> $credentials Kennungen freigegebener Nachweise
     */
    public function approve(State $state, Entity $entity, array $request, array $scopes, array $credentials = []): string
    {
        $scopes = \array_values(\array_unique(['openid', ...\array_intersect($scopes, $request['scopes'])]));
        $code = Codec::token();
        $now = $this->node->clock->now();
        $this->node->db->insert('login_code', [
            'code_hash' => \hash('sha256', $code), 'state_id' => $state->id, 'entity_id' => $entity->id, 'client_id' => $request['client_id'], 'redirect_uri' => $request['redirect_uri'],
            'challenge' => $request['challenge'], 'nonce' => $request['nonce'], 'scopes' => ['scopes' => $scopes, 'credentials' => \in_array('credentials', $scopes, true) ? \array_slice(\array_values(\array_unique($credentials)), 0, self::MAX_CREDENTIALS) : []], 'expires_at' => $now + 120,
        ]);
        $consent = ['client_id' => $request['client_id'], 'client_name' => $request['name'], 'scopes' => $scopes, 'last_used_at' => $now];
        $key = ['entity_id' => $entity->id, 'client_hash' => \hash('sha256', $request['client_id'])];
        if (!$this->node->db->insertIfMissing('consent', $key + $consent + ['created_at' => $now])) {
            $this->node->db->update('consent', $consent, $key);
        }

        return Url::with($request['redirect_uri'], ['code' => $code, 'state' => $request['state'], 'iss' => $this->issuer($state)]);
    }

    /** @param array<string, mixed> $request */
    public function deny(State $state, array $request): string
    {
        return Url::with($request['redirect_uri'], ['error' => 'access_denied', 'state' => $request['state'], 'iss' => $this->issuer($state)]);
    }

    /** Dienste, denen eine Identität schon Daten freigegeben hat. @return list<array<string, mixed>> */
    public function consents(string $entityId): array
    {
        return \array_map(static function (array $row): array {
            $row['scopes'] = Codec::stored($row['scopes']);

            return $row;
        }, $this->node->db->all('SELECT * FROM {consent} WHERE entity_id = ? ORDER BY last_used_at DESC', [$entityId]));
    }

    public function forgetConsent(string $entityId, string $clientHash): void
    {
        $this->node->db->delete('consent', ['entity_id' => $entityId, 'client_hash' => $clientHash]);
    }

    /** Tauscht den Code gegen den Ausweis. @param array<string, mixed> $form */
    public function token(State $state, array $form): Response
    {
        $fail = static fn (string $error, string $text): Response => Response::json(['error' => $error, 'error_description' => $text], 400);
        $text = static fn (string $key): string => \is_string($form[$key] ?? null) ? $form[$key] : '';
        if ($text('grant_type') !== 'authorization_code') {
            return $fail('unsupported_grant_type', 'Nur authorization_code wird unterstützt.');
        }
        $hash = \hash('sha256', $text('code'));
        $now = $this->node->clock->now();
        // Ein Code gilt genau einmal, auch bei gleichzeitigen Anfragen.
        if ($this->node->db->run('UPDATE {login_code} SET used_at = ? WHERE code_hash = ? AND used_at IS NULL AND expires_at >= ? AND state_id = ?', [$now, $hash, $now, $state->id]) === 0) {
            return $fail('invalid_grant', 'Der Code ist ungültig oder abgelaufen.');
        }
        $row = $this->node->db->one('SELECT * FROM {login_code} WHERE code_hash = ?', [$hash]);
        if (
            $row['client_id'] !== $text('client_id') || $row['redirect_uri'] !== $text('redirect_uri')
            || !\hash_equals($row['challenge'], Codec::b64(\hash('sha256', $text('code_verifier'), true)))
        ) {
            return $fail('invalid_grant', 'Die Angaben passen nicht zum Code.');
        }
        $entity = $this->node->entities()->local($row['entity_id']);
        if ($entity->status !== 'active') {
            return $fail('invalid_grant', 'Die Identität ist nicht mehr aktiv.');
        }
        $grant = Codec::stored($row['scopes']);

        return Response::json([
            'access_token' => Codec::token(), 'token_type' => 'Bearer', 'expires_in' => 300, 'scope' => \implode(' ', $grant['scopes']),
            'id_token' => $this->idToken($state, $entity, $row, $grant),
        ], 200, ['Pragma' => 'no-cache']);
    }

    /**
     * @param array<string, mixed> $row
     * @param array{scopes: list<string>, credentials: list<string>} $grant
     */
    private function idToken(State $state, Entity $entity, array $row, array $grant): string
    {
        $now = $this->node->clock->now();
        $claims = [
            'iss' => $this->issuer($state), 'sub' => $entity->id, 'aud' => $row['client_id'], 'iat' => $now, 'exp' => $now + 300,
            'name' => $entity->name, 'preferred_username' => $entity->address, 'mulink_state' => $state->id, 'mulink_state_name' => $state->name, 'mulink_kind' => $entity->kind,
        ];
        if ($row['nonce'] !== null) {
            $claims['nonce'] = $row['nonce'];
        }
        if (\in_array('profile', $grant['scopes'], true)) {
            $claims += \array_filter(['description' => $entity->text('description'), 'picture' => \str_starts_with($entity->text('image'), 'http') ? $entity->text('image') : ''], static fn (string $v): bool => $v !== '');
        }
        if (\in_array('offices', $grant['scopes'], true)) {
            $claims['mulink_offices'] = \array_map(static fn (array $o): array => ['institution' => $o['principal_id'], 'institution_name' => $o['principal_name'], 'title' => $o['title']], $this->node->authority()->officesOf($entity->id));
        }
        if ($grant['credentials'] !== []) {
            $claims['mulink_credentials'] = [];
            foreach ($grant['credentials'] as $id) {
                $jws = $this->node->db->value("SELECT jws FROM {credential} WHERE state_id = ? AND id = ? AND side = 'held' AND subject_id = ? ORDER BY issued_at DESC, issuer_id LIMIT 1", [$state->id, $id, $entity->id]);
                if ($jws !== null) {
                    $claims['mulink_credentials'][] = $jws;
                }
            }
        }

        return $this->node->states()->sign($state, 'JWT', $claims);
    }

    /** @return array<string, mixed> */
    public function jwks(State $state): array
    {
        $keys = [];
        foreach ($this->node->discovery()->get($state->id)->keys->keys as $kid => $key) {
            if ($key['status'] !== 'revoked') {
                $keys[] = ['kty' => 'OKP', 'crv' => 'Ed25519', 'alg' => 'EdDSA', 'use' => 'sig', 'kid' => $state->id . '#' . $kid, 'x' => Codec::b64($key['public'])];
            }
        }

        return ['keys' => $keys];
    }

    /** OpenID-Connect-Beschreibung für Standardbibliotheken. @return array<string, mixed> */
    public function metadata(State $state): array
    {
        $urls = $this->node->config->urls;

        return [
            'issuer' => $this->issuer($state), 'authorization_endpoint' => $urls->endpoint('authorize', $state), 'token_endpoint' => $urls->endpoint('token', $state), 'jwks_uri' => $urls->endpoint('jwks', $state),
            'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code'], 'subject_types_supported' => ['public'], 'id_token_signing_alg_values_supported' => ['EdDSA'],
            'scopes_supported' => \array_keys(self::SCOPES), 'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true, 'client_id_metadata_document_supported' => true,
        ];
    }

    // Als Dienst

    /** Beschreibung dieser Instanz als Dienst. @return array<string, mixed> */
    public function clientDocument(State $state): array
    {
        return [
            'client_id' => $this->node->config->urls->endpoint('client', $state), 'client_name' => $state->name, 'client_uri' => $this->node->config->urls->page('', $state),
            'redirect_uris' => [$this->node->config->urls->page('gast/zurueck', $state)], 'grant_types' => ['authorization_code'], 'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none', 'token_endpoint_auth_methods_supported' => ['none'],
        ];
    }

    /**
     * Beginnt die Anmeldung eines Gastes bei seinem Heimatstaat.
     *
     * @return array{url: string, session: array<string, string>}
     */
    public function begin(State $state, string $address, string $returnTo): array
    {
        $address = \trim($address);
        $home = \str_contains($address, '@') ? \MuLink\Federation\Address::split($address)[1] : $address;
        $profile = $this->node->discovery()->locate($home);
        $authorize = $profile->endpoint('authorize') ?? throw new UserError("{$profile->name} bietet keine Anmeldung bei fremden Diensten an.", 'address');
        if (($this->node->peers()->find($state, $profile->id)['status'] ?? '') === 'blocked') {
            throw new UserError('Die Anmeldung aus diesem Staat ist hier gesperrt.', 'address');
        }
        $session = ['state' => Codec::token(24), 'nonce' => Codec::token(24), 'verifier' => Codec::token(48), 'peer' => $profile->id, 'return' => $returnTo];
        $client = $this->clientDocument($state);

        return ['session' => $session, 'url' => Url::with($authorize, [
            'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => $client['redirect_uris'][0], 'scope' => 'openid profile offices', 'state' => $session['state'], 'nonce' => $session['nonce'],
            'code_challenge' => Codec::b64(\hash('sha256', $session['verifier'], true)), 'code_challenge_method' => 'S256',
        ])];
    }

    /**
     * Schließt die Anmeldung ab und liefert die geprüften Angaben.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $session
     * @return array{id: string, name: string, address: string, state: string, stateName: string, kind: string, offices: list<array<string, string>>}
     */
    public function finish(State $state, array $query, array $session): array
    {
        if ($session === [] || !\is_string($query['state'] ?? null) || !\hash_equals($session['state'], $query['state'])) {
            throw new UserError('Diese Anmeldung ist abgelaufen. Bitte beginne von vorn.');
        }
        $profile = $this->node->discovery()->get($session['peer']);
        $issuers = $this->node->config->allowInsecure ? ['https://' . $profile->address, 'http://' . $profile->address] : ['https://' . $profile->address];
        // Nach RFC 9207 muss die Antwort vom angefragten Heimatstaat stammen.
        if (!\in_array($query['iss'] ?? null, $issuers, true)) {
            throw new UserError('Die Antwort kam nicht von dem Heimatstaat, der angefragt wurde. Bitte beginne von vorn.');
        }
        if (isset($query['error'])) {
            throw new UserError($query['error'] === 'access_denied' ? 'Du hast die Anmeldung abgebrochen.' : 'Der Heimatstaat hat die Anmeldung abgelehnt.');
        }
        $client = $this->clientDocument($state);
        $form = \http_build_query([
            'grant_type' => 'authorization_code', 'code' => Codec::text($query['code'] ?? null, 2000), 'client_id' => $client['client_id'], 'redirect_uri' => $client['redirect_uris'][0], 'code_verifier' => $session['verifier'],
        ]);
        $local = $this->node->states()->find($profile->id);
        if ($local !== null) {
            \parse_str($form, $fields);
            $response = $this->token($local, $fields);
        } else {
            $response = $this->node->http->send('POST', (string)$profile->endpoint('token'), $form, ['Content-Type' => 'application/x-www-form-urlencoded']);
        }
        $data = $response->data();
        if ($response->status !== 200 || !\is_string($data['id_token'] ?? null)) {
            throw new UserError('Der Heimatstaat hat die Anmeldung nicht bestätigt. Bitte versuche es noch einmal.');
        }
        $jws = Jws::parse($data['id_token'], 'JWT');
        $c = $jws->payload;
        $profile->keys->check($jws, \is_int($c['iat'] ?? null) ? $c['iat'] : 0, true);
        $now = $this->node->clock->now();
        if (
            ($c['iss'] ?? null) !== $query['iss']
            || ($c['aud'] ?? null) !== $client['client_id'] || ($c['nonce'] ?? null) !== $session['nonce'] || !\is_int($c['exp'] ?? null) || $c['exp'] < $now - 600 || $c['iat'] > $now + 600
            || !Entity::isId($c['sub'] ?? null) || Entity::stateOf($c['sub']) !== $profile->id
        ) {
            throw new UserError('Die Bestätigung des Heimatstaats ist ungültig.');
        }

        return [
            'id' => $c['sub'], 'name' => Codec::text($c['name'] ?? null, 120), 'address' => Codec::text($c['preferred_username'] ?? null, 255), 'state' => $profile->id, 'stateName' => $profile->name,
            'kind' => Codec::text($c['mulink_kind'] ?? null, 40, 'person'),
            'offices' => \array_map(static fn ($o): array => ['title' => Codec::text($o['title'] ?? null, 120), 'institution' => Codec::text($o['institution_name'] ?? null, 120)], \array_slice(\array_values(\array_filter(\is_array($c['mulink_offices'] ?? null) ? $c['mulink_offices'] : [], \is_array(...))), 0, 50)),
        ];
    }
}
