<?php

declare(strict_types=1);

namespace MuLink\Mcp;

use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Federation\State;
use MuLink\Identity\Authority;
use MuLink\Node;

/**
 * Macht aus den beschriebenen Pfaden jedes Moduls zwei Werkzeuge: `<modul>_read` und `<modul>_write`. Ein Modul muss dafür
 * nichts tun.
 */
final class ModuleTools
{
    public function __construct(private readonly Node $node)
    {
    }

    /** @param array<string, mixed> $app @return list<Tool> */
    public function all(State $state, array $app): array
    {
        $calls = [];
        foreach ($this->node->api()->routes($state) as $route) {
            $module = $this->node->api()->moduleOf($route);
            if ($module !== null && !$route->isPrefix && $route->output !== null && ($route->scope === '' || Authority::covers($app['scopes'], $route->scope))) {
                $calls[$module->id()][$route->isRead() ? 'read' : 'write'][$route->path] = $route;
            }
        }
        $tools = [];
        foreach ($calls as $id => $kinds) {
            foreach ($kinds as $kind => $routes) {
                $tools[] = $this->tool((string)$id, (string)$this->node->modules()->find((string)$id)?->manifest['title'], $kind === 'read', $routes);
            }
        }

        return $tools;
    }

    /** @param array<string, Route> $routes */
    private function tool(string $module, string $title, bool $isRead, array $routes): Tool
    {
        $lines = [];
        foreach ($routes as $path => $route) {
            $fields = [];
            foreach ($route->placeholders() as $name) {
                $fields[] = "  - {$name} (nötig): " . ($route->params[$name] ?? $name);
            }
            $shape = $route->shape();
            foreach ($shape['properties'] ?? [] as $name => $field) {
                $fields[] = "  - {$name}" . (\in_array($name, $shape['required'] ?? [], true) ? ' (nötig)' : '') . ': ' . self::explain($field);
            }
            $lines[] = "- {$path}: {$route->title}. {$route->text}" . ($route->final ? ' Lässt sich nicht zurücknehmen.' : '') . ($fields === [] ? '' : "\n" . \implode("\n", $fields));
        }
        $text = ($isRead ? "Liest Daten aus „{$title}“." : "Handelt in „{$title}“. Frage deinen Nutzer, bevor du Geld oder Waren bewegst.") . " Wähle mit call einen Aufruf und gib seine Angaben in fields an.\n\n" . \implode("\n", $lines);

        return new Tool(
            $module . ($isRead ? '_read' : '_write'),
            $isRead ? "{$title}: lesen" : "{$title}: handeln",
            $text,
            ['call!' => Shape::choice(\array_keys($routes), 'Der Aufruf'), 'fields' => Shape::object([], 'Seine Angaben, Name → Wert')] + ($isRead ? ['textStart' => Shape::integer('Ist ein Text gekürzt, geht es mit dieser Zahl von Zeichen weiter', 0)] : []),
            static function (array $args, \Closure $api) use ($routes): mixed {
                $route = \is_string($args['call']) ? $routes[$args['call']] ?? null : null;
                $fields = $args['fields'] ?? [];
                if ($route === null) {
                    throw Tools::wrong('Diesen Aufruf gibt es nicht. Möglich sind: ' . \implode(', ', \array_keys($routes)) . '.', 'call');
                }
                if (!\is_array($fields)) {
                    throw Tools::wrong('fields muss ein Objekt sein.', 'fields');
                }
                $path = (string)\preg_replace_callback('/\{([a-zA-Z]+)\}/', static fn (array $m): string => Tools::part($fields[$m[1]] ?? null, $m[1]), $route->path);
                $fields = \array_diff_key($fields, \array_flip($route->placeholders()));
                $unknown = \array_diff(\array_keys($fields), \array_keys($route->shape()['properties'] ?? []));
                if ($unknown !== []) {
                    throw Tools::wrong('Die Angabe ' . \reset($unknown) . ' gibt es bei diesem Aufruf nicht.', (string)\reset($unknown));
                }

                return $api($route->method, $path, $fields + ($route->isRead() && isset($route->input['limit']) ? ['limit' => 50] : []));
            },
            isRead: $isRead,
            isFinal: \array_filter($routes, static fn (Route $r): bool => $r->final) !== [],
        );
    }

    /** @param array<string, mixed> $field */
    private static function explain(array $field): string
    {
        $text = (string)($field['description'] ?? '');
        $inner = $field['properties'] ?? [];
        if ($inner !== []) {
            $text .= ' {' . \implode(', ', \array_map(static fn (string $name): string => $name . (\in_array($name, $field['required'] ?? [], true) ? '' : '?'), \array_keys($inner))) . '}';
        }

        return isset($field['enum']) && !\str_contains($text, ' = ') ? $text . ' (' . \implode(', ', $field['enum']) . ')' : $text;
    }
}
