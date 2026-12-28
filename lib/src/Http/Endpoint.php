<?php

declare(strict_types=1);

namespace MuLink\Http;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Alle maschinellen Endpunkte eines Staates. Die Umgebung muss nur die Anfrage durchreichen.
 */
final class Endpoint
{
    /** Umfang einer Seite mit Bekanntmachungen oder Registereinträgen, in Byte. Der Rest folgt auf der nächsten Seite. */
    private const MAX_BYTES = 2097152;

    /** Hier weist ein Zugangsschlüssel den Aufrufer aus. Jeder Schlüssel hat seine eigene Grenze. */
    private const KEYED = ['api', 'mcp'];

    public function __construct(private readonly Node $node)
    {
    }

    public function handle(State $state, string $name, Request $request): Response
    {
        if ($request->clientIp === '') {
            // So fragt ein Staat auf demselben Server. Dann läuft die Seite weiter, die danach gefragt hat.
            return $this->answer($state, $name, $request);
        }
        $this->node->http->page(Outbound::GUEST, '', $request->clientIp);
        try {
            return $this->answer($state, $name, $request);
        } finally {
            $this->node->http->leave();
        }
    }

    private function answer(State $state, string $name, Request $request): Response
    {
        try {
            if ($request->clientIp !== '' && !\in_array($name, ['inbox', ...self::KEYED], true) && !$this->node->limiter()->allow('http:' . Limiter::origin($request->clientIp), 300, 60)) {
                throw new ProtocolError('rate_limited', 'Zu viele Anfragen. Bitte versuche es später noch einmal.');
            }
            if (!$this->node->areas()->hasEndpoint($state, $name)) {
                throw new ProtocolError('unsupported', "{$state->name} bietet diese Funktion nicht an.");
            }

            return match ($name) {
                'inbox' => $this->inbox($state, $request),
                'entities' => $this->entities($state, $request),
                'events' => $this->events($state, $request),
                'status' => Response::json(['status' => $this->node->credentials()->statusJws($state, $request->query('id'))]),
                'services' => $this->services($state),
                'registers' => $this->registers($state, $request),
                'definitions' => $this->definitions($state, $request),
                'token' => $this->token($state, $request),
                'jwks' => Response::json($this->node->login()->jwks($state)),
                'client' => Response::json($this->node->login()->clientDocument($state)),
                'openid' => Response::json($this->node->login()->metadata($state)),
                'directory' => $this->node->directory()->handle($request),
                'feed' => $this->node->outgoingFeeds()->handle($state, $request),
                'api' => $this->node->api()->handle($state, $request),
                'mcp' => $this->node->mcp()->handle($state, $request),
                default => throw new ProtocolError('not_found', 'Diesen Endpunkt gibt es nicht.'),
            };
        } catch (ProtocolError $e) {
            return Response::error($e, \in_array($name, self::KEYED, true) && $e->status() === 401 ? ['WWW-Authenticate' => 'Bearer'] : []);
        } catch (UserError $e) {
            return Response::error(ProtocolError::fromUser($e));
        } catch (\Throwable $e) {
            $this->node->log($e);

            return Response::error(new ProtocolError('internal', 'Interner Fehler. Bitte versuche es später noch einmal.'));
        }
    }

    private function inbox(State $state, Request $request): Response
    {
        if (!$request->isPost()) {
            throw new ProtocolError('invalid_request', 'Nachrichten kommen als POST.');
        }
        if (\strlen($request->body) > $this->node->config->maxMessageBytes) {
            throw new ProtocolError('too_large', 'Die Nachricht ist zu groß.');
        }
        if (!$this->node->limiter()->allow('inbox:' . Limiter::origin($request->clientIp), 1200, 60)) {
            throw new ProtocolError('rate_limited', 'Zu viele Anfragen. Bitte versuche es später noch einmal.');
        }

        return $this->node->messenger()->accept($state, $request->json()['message'] ?? null, $request->clientIp);
    }

    private function entities(State $state, Request $request): Response
    {
        $entities = $this->node->entities();
        if ($request->query('id') !== '' || $request->query('name') !== '') {
            $entity = $request->query('id') !== '' ? $entities->findLocal($request->query('id')) : $entities->byName($state, \strtolower($request->query('name')));
            if ($entity === null || $entity->stateId !== $state->id) {
                throw new ProtocolError('not_found', 'Diesen Teilnehmer gibt es hier nicht.');
            }

            return Response::json(['entity' => $entities->signedProfile($state, $entity)]);
        }
        $all = $entities->listLocal($state, null, true, \mb_substr($request->query('q'), 0, 100));
        $after = $request->query('after');
        if ($after !== '') {
            $position = \array_search($after, \array_map(static fn ($e): string => $e->id, $all), true);
            $all = $position === false ? [] : \array_slice($all, $position + 1);
        }
        $result = ['entities' => []];
        $bytes = 0;
        foreach (\array_slice($all, 0, 50) as $i => $entity) {
            $result['entities'][] = $signed = $entities->signedProfile($state, $entities->local($entity->id));
            $bytes += \strlen($signed);
            if ($bytes > self::MAX_BYTES || $i === 49) {
                return Response::json($result + (isset($all[$i + 1]) ? ['next' => $entity->id] : []));
            }
        }

        return Response::json($result);
    }

    private function events(State $state, Request $request): Response
    {
        $filter = ['own' => true, 'visibility' => ['public'], 'topic' => $request->query('topic', '*')];
        if (\ctype_digit($request->query('before'))) {
            $filter['before'] = (int)$request->query('before');
        }
        $result = ['events' => []];
        $bytes = 0;
        foreach ($this->node->events()->each($state, $filter, \max(1, \min(100, (int)$request->query('limit', '30')))) as $row) {
            $bytes += \strlen($row['jws']);
            if ($result['events'] !== [] && $bytes > self::MAX_BYTES) {
                break;
            }
            $result['events'][] = $row['jws'];
            $result['next'] = (string)$row['id'];
        }

        return Response::json($result);
    }

    private function services(State $state): Response
    {
        return Response::json(['services' => \array_map(fn (array $s): array => [
            'type' => $s['type'], 'title' => $s['title'], 'description' => $s['description'], 'institution' => $this->node->entities()->local($s['institution_id'])->reference(),
        ], $this->node->offers()->list($state))]);
    }

    private function registers(State $state, Request $request): Response
    {
        $registers = $this->node->registers();
        if ($request->query('register') === '') {
            return Response::json(['registers' => \array_map(static fn (array $r): array => ['id' => $r['slug'], 'title' => $r['title'], 'description' => $r['description'], 'items' => (int)$r['items']], $registers->list($state, true))]);
        }
        $register = $registers->bySlug($state, $request->query('register'));
        if ($register === null || !$register['public']) {
            throw new ProtocolError('not_found', 'Dieses Register gibt es hier nicht.');
        }
        $offset = \max(0, (int)$request->query('offset', '0'));
        $result = ['register' => $register['slug'], 'title' => $register['title'], 'items' => []];
        $bytes = 0;
        foreach ($registers->each($register['id'], \mb_substr($request->query('q'), 0, 100), 101, $offset) as $i) {
            $bytes += \strlen($i['body']);
            $count = \count($result['items']);
            if ($count === 100 || ($count > 0 && $bytes > self::MAX_BYTES)) {
                $result['nextOffset'] = $offset + $count;
                break;
            }
            $result['items'][] = [
                'id' => $i['id'], 'number' => $i['number'], 'title' => $i['title'], 'status' => $i['status'], 'text' => $i['body'], 'data' => $i['data'] ?: new \stdClass(),
                'effectiveAt' => $i['effective_at'] === null ? null : $this->node->clock->iso((int)$i['effective_at']), 'updatedAt' => $this->node->clock->iso((int)$i['updated_at']),
            ];
        }

        return Response::json($result);
    }

    private function definitions(State $state, Request $request): Response
    {
        $active = $this->node->definitions()->active($state);
        if ($request->query('type') === '') {
            return Response::json(['definitions' => \array_map(static fn ($d): array => $d->data, \array_values($active))]);
        }

        return Response::json(($active[$request->query('type')] ?? throw new ProtocolError('not_found', 'Diese Vorgangsart gibt es hier nicht.'))->data);
    }

    private function token(State $state, Request $request): Response
    {
        if (!$request->isPost()) {
            throw new ProtocolError('invalid_request', 'Erwartet wird POST.');
        }
        $form = $request->post;
        if ($form === []) {
            \parse_str($request->body, $form);
        }

        return $this->node->login()->token($state, $form);
    }

    /** Antwort auf `/.well-known/mulink.json`. */
    public function wellKnown(): Response
    {
        return Response::json($this->node->states()->hostDocument(), 200, ['Cache-Control' => 'public, max-age=60', 'Access-Control-Allow-Origin' => '*']);
    }
}
