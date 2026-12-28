<?php

declare(strict_types=1);

namespace MuLink\Apps;

use MuLink\Federation\State;
use MuLink\Http\Url;
use MuLink\Node;
use MuLink\Version;

/**
 * Beschreibung der Schnittstelle nach OpenAPI 3.1, erzeugt aus den angemeldeten Pfaden.
 */
final class OpenApi
{
    private const ERRORS = [
        401 => 'Der Zugangsschlüssel fehlt oder ist ungültig.',
        403 => 'Dafür reichen die Befugnisse nicht, oder der Schlüssel darf nur lesen.',
        404 => 'Das gibt es nicht, oder die Anwendung darf es nicht sehen.',
        409 => 'Der Stand hat sich inzwischen geändert.',
        422 => 'Eine Angabe fehlt oder ist falsch. details.field nennt das Feld.',
        429 => 'Zu viele Anfragen. Der Kopf Retry-After nennt die Wartezeit in Sekunden.',
    ];

    public function __construct(private readonly Node $node, private readonly Api $api)
    {
    }

    /** Adresse der Schnittstelle, an die sich der Pfad einfach anhängen lässt. */
    public static function base(Node $node, State $state): string
    {
        $url = $node->config->urls->endpoint('api', $state);

        return $url . (\str_contains($url, '?') ? '&' : '?') . 'path=';
    }

    /** @return array<string, mixed> */
    public function document(State $state): array
    {
        $paths = $tags = [];
        foreach ($this->api->routes($state) as $route) {
            if ($route->isPrefix) {
                continue;
            }
            $tag = $this->tag($route);
            $tags[$tag] ??= ['name' => $tag];
            $paths['/' . $route->path][\strtolower($route->method)] = $this->operation($route, $tag);
        }

        return [
            'openapi' => '3.1.1',
            'info' => [
                'title' => 'µLink: ' . $state->name,
                'version' => Version::NUMBER,
                'description' => "Schnittstelle für eigene Anwendungen von {$state->name}. Der Pfad steht im Parameter path der Adresse, deshalb endet die Adresse des Servers mit path= und der Pfad wird einfach angehängt. Weitere Parameter dürfen mit & oder mit einem zweiten Fragezeichen folgen.",
            ],
            'servers' => [['url' => self::base($this->node, $state), 'description' => $state->name]],
            'security' => [['key' => []]],
            'tags' => \array_values($tags),
            'paths' => $paths,
            'components' => [
                'schemas' => $this->api->schemas(),
                'securitySchemes' => ['key' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Zugangsschlüssel der Anwendung, beginnt mit mulink_']],
                'responses' => \array_combine(
                    \array_map(static fn (int $status): string => "Error{$status}", \array_keys(self::ERRORS)),
                    \array_map(static fn (int $status, string $text): array => [
                        'description' => $text, 'content' => ['application/json' => ['schema' => Shape::ref('Error')]],
                    ] + ($status === 429 ? ['headers' => ['Retry-After' => ['description' => 'Sekunden bis zum nächsten Versuch', 'schema' => Shape::integer()]]] : []), \array_keys(self::ERRORS), self::ERRORS)
                ),
            ],
        ];
    }

    public function tag(Route $route): string
    {
        return $route->group !== '' ? $route->group : (string)($this->api->moduleOf($route)->manifest['title'] ?? 'Sonstiges');
    }

    /** @return array<string, mixed> */
    private function operation(Route $route, string $tag): array
    {
        $operation = ['operationId' => $route->name(), 'summary' => $route->title, 'description' => $route->text . ($route->scope === '' && $route->scopeNote === '' ? '' : ' ' . self::scope($route)), 'tags' => [$tag]];
        if ($route->public) {
            $operation['security'] = [];
        }
        $parameters = \array_map(static fn (string $name): array => ['name' => $name, 'in' => 'path', 'required' => true, 'description' => $route->params[$name] ?? $name, 'schema' => Shape::text()], $route->placeholders());
        $shape = $route->shape();
        if ($route->isRead()) {
            foreach ($shape['properties'] ?? [] as $name => $input) {
                $parameters[] = ['name' => $name, 'in' => 'query', 'required' => \in_array($name, $shape['required'] ?? [], true), 'description' => $input['description'] ?? $name, 'schema' => \array_diff_key($input, ['description' => 1])] + (isset($route->example[$name]) ? ['example' => $route->example[$name]] : []);
            }
        } else {
            $operation['requestBody'] = ['required' => $route->input !== [], 'content' => ['application/json' => ['schema' => $shape] + ($route->example === [] ? [] : ['example' => $route->example])]];
        }
        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }
        $operation['responses'] = [
            $route->isRead() ? '200' : '201' => [
                'description' => $route->isRead() ? 'Antwort' : 'Erledigt',
                'content' => $route->output === null ? ['application/octet-stream' => ['schema' => new \stdClass()]] : ['application/json' => ['schema' => $route->output]],
            ],
        ];
        foreach (\array_keys(self::ERRORS) as $status) {
            if (!($route->public && \in_array($status, [401, 403], true)) && !($route->isRead() && $status === 409)) {
                $operation['responses'][(string)$status] = ['$ref' => "#/components/responses/Error{$status}"];
            }
        }
        if ($route->scope !== '') {
            $operation['x-mulink-scope'] = $route->scope;
        }

        return $operation;
    }

    /** Nötige Befugnis in einem Satz. */
    public static function scope(Route $route): string
    {
        $note = $route->scopeNote;
        if ($route->scope === '') {
            return $note;
        }

        return "Nötig ist die Befugnis {$route->scope}" . ($note === '' ? '.' : (\preg_match('/^\p{Lu}.*\.$/u', $note) === 1 ? ". {$note}" : " {$note}."));
    }

    /** Vollständige Adresse eines Aufrufs mit den Beispielwerten. */
    public function url(State $state, Route $route): string
    {
        // Heißt ein Feld des Inhalts wie der Platzhalter, gehört das Beispiel dem Feld, etwa bei `mail/{id}/reply`.
        $isField = static fn (string $name): bool => !$route->isRead() && (isset($route->input[$name]) || isset($route->input[$name . '!']));
        $path = (string)\preg_replace_callback('/\{([a-zA-Z]+)\}/', static fn (array $m): string => (string)($isField($m[1]) ? \mb_strtoupper($m[1]) : $route->example[$m[1]] ?? \mb_strtoupper($m[1])), $route->path);
        $query = $route->isRead() ? \array_diff_key($route->example, \array_flip($route->placeholders())) : [];

        return Url::with(self::base($this->node, $state) . $path, \array_map(\strval(...), $query));
    }

    /** Beispiel für die Befehlszeile. */
    public function curl(State $state, Route $route): string
    {
        $url = $this->url($state, $route);
        if ($route->public) {
            return "curl \"{$url}\"";
        }
        $lines = ['curl -H "Authorization: Bearer $SCHLUESSEL"'];
        if (!$route->isRead()) {
            $lines[] = '-H "Content-Type: application/json"';
            $lines[] = "-d '" . \str_replace("'", "'\\''", (string)\json_encode($route->example === [] ? new \stdClass() : $route->example, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)) . "'";
        } elseif ($route->output === null) {
            $lines[] = '-o datei';
        }
        $lines[] = "\"{$url}\"";

        return \implode(" \\\n  ", $lines);
    }
}
