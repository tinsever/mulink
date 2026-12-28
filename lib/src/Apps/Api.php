<?php

declare(strict_types=1);

namespace MuLink\Apps;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Modules\Module;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;

/**
 * Schnittstelle für eigene Anwendungen. Der Pfad steht im Parameter `path`, etwa `cases/<id>/actions`. Was es gibt,
 * steht in den Klassen unter `Routes`. Module ergänzen eigene Pfade mit `route()` oder `extend()`.
 */
final class Api
{
    /** @var array<string, Route> */
    private array $routes = [];

    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @var list<callable(self): void> */
    private array $later = [];

    public function __construct(private readonly Node $node)
    {
        foreach ([Routes\Basics::class, Routes\People::class, Routes\CaseRoutes::class, Routes\MailRoutes::class, Routes\News::class, Routes\Records::class, Routes\PortalRoutes::class] as $class) {
            $this->extend(fn (self $api) => (new $class($this->node))->add($api));
        }
    }

    /**
     * Meldet einen Pfad an: `fn(State, Actor, Request, list<string> $rest, array $auth): array|Response`. `$rest` sind die
     * Teile des Pfads nach dem ersten.
     *
     * Mit Beschreibung gilt genau dieser Pfad, etwa `bank/accounts/{number}`. Ohne Beschreibung gilt alles, was mit
     * `$path` beginnt. Solche Pfade fehlen auf der Seite zum Nachschlagen.
     */
    public function route(string $method, string $path, callable $handler, ?Route $about = null): void
    {
        $this->routes["{$method} {$path}" . ($about === null ? '/…' : '')] = ($about ?? Route::prefix($path))->at($method, $path, $handler);
    }

    /** Eine Form, auf die Beschreibungen mit `Shape::ref()` verweisen. @param array<string, mixed> $shape */
    public function schema(string $name, array $shape): void
    {
        $this->schemas[$name] = $shape;
    }

    /** Meldet Pfade erst an, wenn jemand die Schnittstelle benutzt. @param callable(self): void $add */
    public function extend(callable $add): void
    {
        $this->later[] = $add;
    }

    /** Alle Pfade, für einen Staat nur die seiner Bereiche und eingeschalteten Module. @return list<Route> */
    public function routes(?State $state = null): array
    {
        $this->load();

        if ($state === null) {
            return \array_values($this->routes);
        }
        $isActive = fn (string $module): bool => $this->node->modules()->isActive($state, $module);
        $routes = \array_filter($this->routes, function (Route $r) use ($state, $isActive): bool {
            $module = $this->moduleOf($r);

            return $module === null ? $this->node->areas()->hasPath($state, $r->path) : $isActive($module->id());
        });

        return \array_map(static fn (Route $r): Route => $r->with($isActive), \array_values($routes));
    }

    /** Pfade eines Moduls beginnen mit seinem Namen. */
    public function moduleOf(Route $route): ?Module
    {
        return $this->node->modules()->find($route->first());
    }

    /** @return array<string, array<string, mixed>> */
    public function schemas(): array
    {
        $this->load();

        return $this->schemas;
    }

    private function load(): void
    {
        while (($add = \array_shift($this->later)) !== null) {
            $add($this);
        }
    }

    public function handle(State $state, Request $request): Response
    {
        $request = self::untangle($request);
        $path = self::parts($request->query('path'));
        $open = $this->find($request->method, $path);
        if ($open?->public === true) {
            // Ohne Schlüssel zählt die Adresse, von der die Anfrage kommt.
            if ($request->clientIp !== '' && !$this->node->limiter()->allow('http:' . Limiter::origin($request->clientIp), 300, 60)) {
                throw new ProtocolError('rate_limited', 'Zu viele Anfragen. Bitte versuche es später noch einmal.');
            }

            return self::respond(($open->handler)($state, null, $request, \array_slice($path, 1), []), $request);
        }

        return $this->call($state, $this->node->apps()->authenticate($state, $request->header('authorization')), $request);
    }

    /**
     * Führt eine Anfrage aus, deren Schlüssel schon geprüft ist. Auch der Server für Programme mit KI geht hier durch und
     * kann deshalb nie mehr als die Schnittstelle.
     *
     * @param array<string, mixed> $auth siehe `Apps::authenticate()`
     */
    public function call(State $state, array $auth, Request $request): Response
    {
        $path = self::parts($request->query('path'));
        $route = $this->find($request->method, $path) ?? throw $this->missing($request->method, $path);
        $this->node->areas()->requirePath($state, $route->path);
        if (!$route->isRead() && ($auth['app']['read_only'] ?? false)) {
            throw new ProtocolError('not_allowed', 'Dieser Zugangsschlüssel darf nur lesen.');
        }
        $run = static fn (): mixed => ($route->handler)($state, $auth['actor'], $request, \array_slice($path, 1), $auth);
        if ($route->isRead()) {
            return self::respond($this->node->authority()->reading($run), $request);
        }
        if ($route->isChecked && $route->input !== []) {
            foreach ($request->json() as $name => $value) {
                $shape = $route->shape()['properties'][$name] ?? null;
                if ($value !== null && $shape !== null) {
                    $this->check($shape, $value, (string)$name);
                }
            }
        }

        return self::respond($run(), $request);
    }

    /** @param list<string> $path */
    private function find(string $method, array $path): ?Route
    {
        $this->load();
        $path = $path === [] ? ['me'] : $path;
        $found = \array_filter($this->routes, static fn (Route $r): bool => $r->method === $method && $r->fits($path));
        \usort($found, static fn (Route $a, Route $b): int => $a->rank() <=> $b->rank());

        return $found[0] ?? null;
    }

    /** @param list<string> $path */
    private function missing(string $method, array $path): ProtocolError
    {
        $other = $this->find($method === 'POST' ? 'GET' : 'POST', $path)?->method;

        return new ProtocolError('not_found', $other === null ? 'Diesen Pfad gibt es nicht.' : "Diesen Pfad gibt es nur mit {$other}.");
    }

    /** @return list<string> */
    private static function parts(string $path): array
    {
        return \array_values(\array_filter(\explode('/', $path), static fn (string $p): bool => $p !== ''));
    }

    /** Programme, die Adressen aus der OpenAPI-Beschreibung bauen, hängen Parameter mit einem zweiten Fragezeichen an. */
    private static function untangle(Request $request): Request
    {
        [$path, $more] = \explode('?', $request->query('path'), 2) + ['', ''];
        if ($more === '') {
            return $request;
        }
        \parse_str($more, $query);

        return new Request($request->method, $request->path, ['path' => $path] + $query + $request->query, $request->post, $request->body, $request->headers, $request->clientIp, $request->files);
    }

    private static function respond(mixed $result, Request $request): Response
    {
        return $result instanceof Response ? $result : Response::json($result, $request->isPost() ? 201 : 200);
    }

    /** Prüft nur die Form. Was die Werte bedeuten, prüft, wer sie benutzt. @param array<string, mixed> $shape */
    private function check(array $shape, mixed $value, string $field): void
    {
        if (isset($shape['$ref'])) {
            $shape = $this->schemas[\substr($shape['$ref'], \strlen(Shape::REF))] ?? [];
        }
        $types = (array)($shape['type'] ?? []);
        $fits = $types === [] || \array_filter($types, static fn (string $type): bool => match ($type) {
            'string' => \is_string($value),
            'integer' => \is_int($value),
            'number' => \is_int($value) || \is_float($value),
            'boolean' => \is_bool($value),
            'array' => \is_array($value) && \array_is_list($value),
            'object' => \is_array($value) && ($value === [] || !\array_is_list($value)),
            'null' => $value === null,
            default => true,
        }) !== [];
        if (!$fits) {
            throw self::wrong($field);
        }
        if (($shape['format'] ?? '') === 'uuid' && !Codec::isUuid($value)) {
            throw new ProtocolError('invalid_data', "{$field} muss eine UUID sein.", ['field' => $field]);
        }
        if (\is_array($value) && \is_array($shape['items'] ?? null)) {
            foreach ($value as $item) {
                $this->check($shape['items'], $item, $field);
            }
        }
    }

    public static function wrong(string $field): ProtocolError
    {
        return new ProtocolError('invalid_data', "Das Feld {$field} hat die falsche Form.", ['field' => $field]);
    }
}
