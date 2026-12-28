<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Apps\Route;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;

/** Angeschlossene Programme schicken jeden Unsinn. Kein Pfad und kein Werkzeug darf dabei abstürzen. */
final class InterfaceTest extends AttackCase
{
    private const VALUES = [null, true, 7, 'x', '', [], ['a'], [['a' => 1]], ['x' => ['y' => 'z']]];

    /** @return array{Node, State, array<string, mixed>, array<string, \Closure(): string>, array<string, array<string, mixed>>} dazu die Anmeldung, Werte für die Platzhalter in Pfaden und gute Angaben, wo die aus der Beschreibung nicht genügen */
    private function setting(): array
    {
        $w = new World([\dirname(__DIR__, 3) . '/modules']);
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        foreach (\array_keys($b->modules()->all()) as $id) {
            $b->modules()->enable($sb, $id);
        }
        $own = $b->entities()->local($sb->entityId());
        $token = $b->apps()->create($sb, $own, 'Portal', ['*'], ['*'], '', false, 6000, true)['token'];
        $auth = $b->apps()->authenticate($sb, 'Bearer ' . $token);
        $register = $b->registers()->create($sb, 'gesetze', 'Gesetze');
        $case = $b->cases()->open($sb, Actor::system(), 'document', $own->id, ['participant' => [$na->entityId()]], ['name' => 'Entwurf', 'text' => 'x'])->id;
        $b->mailbox()->send($sb, Actor::system(), $own, [$own], 'Frage', 'Guten Tag');
        $mail = $b->mailbox()->list([$own->id], 'inbox')[0];
        $event = $b->events()->publish($sb, Actor::system(), $own, 'news.article', 'Neues');
        $item = $b->registers()->put($sb, $register, ['title' => 'Verfassung']);
        $credential = $b->credentials()->issue($sb, Actor::system(), $own, $own, 'license', 'Erlaubnis', []);
        $service = $b->offers()->save($sb, null, $own, 'visa.application', 'Visum', '', true);
        $draft = 0;

        return [$b, $sb, $auth, [
            'cases/{id}' => static fn (): string => $case, 'mail/{id}' => static fn (): string => (string)$mail['id'], 'events/{id}' => static fn (): string => $event, 'partners/{id}' => static fn (): string => $na->id,
            'entities/{id}' => static fn (): string => $own->id, '{slug}' => static fn (): string => 'gesetze', '/items/{id}' => static fn (): string => $item, '{type}' => static fn (): string => 'document',
            '{code}' => static fn (): string => $credential, 'services/{id}' => static fn (): string => $service,
            // Ein Entwurf lässt sich nur einmal veröffentlichen.
            'drafts/{id}' => static function () use ($b, $sb, $own, &$draft): string {
                $b->bulletin()->discardAll($sb);
                $b->bulletin()->submit($sb, $own, '1', 'beitrag' . $draft++, $b->clock->now(), ['title' => 'Beitrag', 'summary' => 'Kurz', 'body' => 'Lang'], [], 0);

                return $b->bulletin()->drafts($sb)[0]['id'];
            },
        ], [
            'POST cases' => ['type' => 'document', 'parties' => ['participant' => [$na->entityId()]], 'data' => ['name' => 'Entwurf', 'text' => 'x'], 'party' => $own->id, 'title' => 'Titel'],
            'POST cases/{id}/actions' => ['action' => 'comment', 'data' => ['comment' => 'x'], 'party' => $own->id],
            'POST cases/actions' => ['action' => 'comment', 'cases' => [['id' => $case]], 'reason' => 'x', 'role' => 'owner'],
            'POST mail' => ['to' => [$own->id], 'subject' => 'Frage', 'text' => 'x', 'from' => $own->id, 'attachments' => [['name' => 'a.txt', 'mediaType' => 'text/plain', 'size' => 1, 'digest' => Codec::digest('x'), 'content' => \base64_encode('x')]], 'replyTo' => $mail['mail_id']],
            'POST mail/{id}/reply' => ['text' => 'x', 'subject' => 'Antwort', 'attachments' => []],
            'POST events' => ['topic' => 'news.event', 'title' => 'Fest', 'summary' => 'x', 'body' => 'x', 'source' => $own->id, 'data' => ['startsAt' => '2027-01-31T00:00:00Z'], 'visibility' => 'selected', 'audience' => [$na->id], 'expires' => '2028-01-31T00:00:00Z'],
            'POST services/{id}' => ['type' => 'visa.application', 'institution' => $own->id, 'title' => 'Visum', 'active' => true],
            'POST portal/services' => ['institution' => $own->id, 'services' => [['type' => 'visa.application', 'title' => 'Visum', 'description' => 'x']]],
            'POST services' => ['type' => 'visa.application', 'institution' => $own->id, 'title' => 'Visum', 'description' => 'x', 'active' => true],
        ]];
    }

    /** @param array<string, \Closure(): string> $places */
    private static function path(Route $route, array $places): string
    {
        $path = $route->path;
        foreach ($places as $from => $to) {
            if (\str_contains($path, $from)) {
                $path = \str_replace($from, (string)\preg_replace('/\{[a-z]+\}/', $to(), $from), $path);
            }
        }

        return (string)\preg_replace('/\{[a-zA-Z]+\}/', 'x', $path);
    }

    /** Ein Wert, wie ihn die Beschreibung verlangt. @param array<string, mixed> $shape */
    private static function sample(array $shape): mixed
    {
        $type = ((array)($shape['type'] ?? 'string'))[0];

        return match (true) {
            isset($shape['enum']) => $shape['enum'][0],
            $type === 'integer', $type === 'number' => 1,
            $type === 'boolean' => true,
            $type === 'array' => [self::sample($shape['items'] ?? [])],
            $type === 'object' => \array_map(self::sample(...), $shape['properties'] ?? []),
            ($shape['format'] ?? '') === 'uuid' => Codec::uuid(),
            ($shape['format'] ?? '') === 'date-time' => '2027-01-31T00:00:00Z',
            ($shape['format'] ?? '') === 'date' => '2027-01-31',
            default => 'x',
        };
    }

    public function testNoPathStumblesOverWrongValues(): void
    {
        [$node, $state, $auth, $places, $good] = $this->setting();
        $errors = $refused = [];
        foreach ($node->api()->routes($state) as $route) {
            $key = "{$route->method} {$route->path}";
            $fields = $route->shape()['properties'] ?? [];
            $variants = [];
            if ($route->isRead()) {
                foreach (\array_keys($fields) as $field) {
                    foreach (['', 'x', '-1', '99999999999999999999', "\u{0000}", '%', '2027-13-45T99:00:00Z'] as $value) {
                        $variants[] = ["{$field}={$value}", [$field => $value]];
                    }
                }
            } else {
                $good[$key] ??= $route->example + \array_map(self::sample(...), $fields);
                $variants = self::wrongly($good[$key], '', self::VALUES);
            }
            foreach ([...$variants, ['', $good[$key] ?? []]] as [$name, $input]) {
                $path = self::path($route, $places);
                $request = $route->isRead() ? new Request('GET', '/', ['path' => $path] + $input) : new Request('POST', '/', ['path' => $path], [], Codec::json($input ?: new \stdClass()));
                self::tolerates($errors, "{$key}: {$name}", static function () use ($node, $state, $auth, $request, $name, $key, &$refused): void {
                    try {
                        $node->api()->call($state, $auth, $request);
                    } catch (UserError | ProtocolError $e) {
                        if ($name === '') {
                            $refused[$key] = $e->getMessage();
                        }
                    }
                });
            }
        }
        self::assertSame([], $errors);
        // Sonst prüft dieser Test nur, dass schlechte Angaben früh auffallen.
        $core = \array_filter($refused, static fn (string $key): bool => \preg_match('#(bank/|boerse|wisim)|files/|/withdraw$|registers$#', $key) !== 1, \ARRAY_FILTER_USE_KEY);
        self::assertSame([], $core, 'Voraussetzung: Mit guten Angaben gelingt jeder Aufruf.');
    }

    public function testNoToolStumblesOverWrongValues(): void
    {
        [$node, $state, $auth] = $this->setting();
        $tools = new \MuLink\Mcp\Tools($node);
        $errors = [];
        foreach ($tools->visible($state, $auth) as $tool) {
            $good = \array_map(self::sample(...), $tool->schema()['properties'] ?? []);
            foreach ([['wie beschrieben', $good], ...self::wrongly($good, '', self::VALUES)] as [$name, $input]) {
                self::tolerates($errors, "{$tool->name}: {$name}", static fn () => $tools->run($state, $auth, $tool, $input));
            }
        }
        self::assertSame([], $errors);
    }
}
