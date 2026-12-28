<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Apps\Apps;
use MuLink\Apps\OpenApi;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Federation\Address;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Schnittstelle zum Nachschlagen. Alles hier stammt aus den Beschreibungen der angemeldeten Pfade. */
final class ApiScreen extends Screen
{
    private const START = 'anwendungen/schnittstelle';

    /** Tiefer geschachtelte Angaben fasst die Tabelle zusammen. */
    private const DEPTH = 3;

    public function register(Ui $ui): void
    {
        $ui->route(self::START, $this->start(...), ['nav' => 'anwendungen']);
        $ui->route(self::START . '/{teil}', $this->part(...), ['nav' => 'anwendungen']);
    }

    private function start(Context $c): Page
    {
        $open = new OpenApi($this->node, $this->node->api());
        $me = \array_values(\array_filter($this->node->api()->routes($c->state), static fn (Route $r): bool => $r->name() === 'get_me'))[0];

        return $this->page($c, '', [
            Block::section('Der erste Aufruf', [
                Block::text("Schließe zuerst unter „Anwendungen“ eine Anwendung an. Du bekommst dabei einen Zugangsschlüssel. Er steht in den Beispielen als \$SCHLUESSEL.\n\nDieser Aufruf zeigt, für wen die Anwendung handelt und was sie darf:"),
                Block::copy('Beispiel für die Befehlszeile', $open->curl($c->state, $me)),
            ]),
            Block::section('Was überall gilt', [Block::facts([
                'Adresse' => Inline::code(OpenApi::base($this->node, $c->state)),
                'Pfad' => 'Er steht im Parameter path. Weitere Parameter folgen mit &.',
                'Anmeldung' => 'Der Zugangsschlüssel steht im Kopf: Authorization: Bearer mulink_…',
                'Lesen und handeln' => 'GET liest und ändert nie etwas. POST handelt und schickt die Angaben als JSON.',
                'Befugnisse' => 'Eine Anwendung darf nur, was ihre Befugnisse erlauben. Ist sie auf „Darf nur lesen“ gestellt, weist der Server jedes POST ab.',
                'Blättern' => 'Listen kennen limit und offset. Steht in der Antwort nextOffset, gibt es mehr. Mit diesem Wert als offset geht es weiter.',
                'Wiederholen' => 'Schick beim Handeln eine eigene Kennung (UUID) mit. Kommt eine Anfrage doppelt an, wirkt sie nur einmal.',
                'Grenze' => 'Ohne eigene Angabe sind ' . Apps::RATE . ' Anfragen je Minute erlaubt. Darüber antwortet der Server mit 429 und nennt im Kopf Retry-After die Wartezeit in Sekunden.',
            ])]),
            Block::section('Fehler', [
                Block::text('Bei einem Fehler steht in der Antwort immer dieselbe Form. Der Text in message ist für Menschen. Programme richten sich nach code. Bei temporary: true hilft es, die Anfrage später zu wiederholen.'),
                Block::copy('Beispiel', "{\"error\":{\"code\":\"invalid_data\",\"message\":\"Bitte gib einen Zweck an.\",\n  \"temporary\":false,\"details\":{\"field\":\"purpose\"}}}"),
            ]),
            Block::section('Für Entwicklungswerkzeuge', [Block::copy('Beschreibung nach OpenAPI 3.1', OpenApi::base($this->node, $c->state) . 'openapi', 'Viele Werkzeuge erzeugen daraus fertige Aufrufe. Die Adresse braucht keinen Schlüssel.')]),
        ]);
    }

    private function part(Context $c): Page
    {
        $parts = $this->parts($c);
        $slug = $c->param('teil');
        if (!isset($parts[$slug])) {
            throw UserError::notFound('Diesen Teil der Schnittstelle');
        }
        $open = new OpenApi($this->node, $this->node->api());

        return $this->page($c, $slug, \array_map(fn (Route $route): Block => Block::details("{$route->title} · {$route->method} {$route->path}", $this->describe($c, $open, $route)), $parts[$slug][1]));
    }

    /** @param list<Block> $blocks */
    private function page(Context $c, string $slug, array $blocks): Page
    {
        $tabs = [['title' => 'Erste Schritte', 'route' => self::START, 'active' => $slug === '']];
        foreach ($this->parts($c) as $key => [$title]) {
            $tabs[] = ['title' => $title, 'route' => self::START . '/' . $key, 'active' => $slug === (string)$key];
        }

        return new Page('Schnittstelle', [Block::tabs($tabs), ...$blocks], 'Damit lesen und handeln eigene Programme. Hier steht jeder Aufruf mit Angaben, Antwort und Beispiel.', [], ['anwendungen' => 'Anwendungen']);
    }

    /** Pfade nach Abschnitten. @return array<string, array{string, list<Route>}> */
    private function parts(Context $c): array
    {
        $open = new OpenApi($this->node, $this->node->api());
        $parts = [];
        foreach ($this->node->api()->routes($c->state) as $route) {
            if (!$route->isPrefix) {
                $title = $open->tag($route);
                $slug = \strtr(Address::slug($title), '.', '-');
                $parts[$slug] ??= [$title, []];
                $parts[$slug][1][] = $route;
            }
        }

        return $parts;
    }

    /** @return list<Block> */
    private function describe(Context $c, OpenApi $open, Route $route): array
    {
        $shape = $route->shape();
        $inputs = [];
        foreach ($route->placeholders() as $name) {
            $inputs[] = ['name' => Inline::code('{' . $name . '}'), 'kind' => 'Teil des Pfads', 'text' => $route->params[$name] ?? ''];
        }
        \array_push($inputs, ...$this->rows($shape, false));
        $scope = OpenApi::scope($route);
        $columns = ['name' => 'Name', 'kind' => 'Art', 'text' => 'Bedeutung'];

        return [
            Block::text($route->text . ($scope === '' ? '' : "\n\n{$scope}") . ($route->final ? "\n\nDas lässt sich nicht rückgängig machen." : '') . ($route->public ? "\n\nDieser Aufruf braucht keinen Zugangsschlüssel." : '')),
            ...($inputs === [] ? [] : [Block::table($columns, $inputs, '', 'Angaben')]),
            Block::copy('Beispiel', $open->curl($c->state, $route)),
            $route->output === null ? Block::text('Die Antwort ist die Datei selbst.') : Block::table($columns, $this->rows($route->output, true), 'Die Antwort ist ein Objekt.', 'Antwort'),
        ];
    }

    /**
     * Felder einer Form als Zeilen. Verschachteltes steht mit Punkt dahinter, etwa `cases[].status`.
     *
     * @param array<string, mixed> $shape
     * @return list<array<string, string|Inline>>
     */
    private function rows(array $shape, bool $isAnswer, string $prefix = '', int $depth = 0): array
    {
        $shape = $this->resolve($shape);
        $rows = [];
        foreach ($shape['properties'] ?? [] as $name => $field) {
            $inner = $this->resolve($field);
            $isRequired = \in_array($name, $shape['required'] ?? [], true);
            $values = isset($inner['enum']) && !\str_contains($inner['description'] ?? '', ' = ') ? 'Eines von: ' . \implode(', ', $inner['enum']) . '. ' : '';
            $rows[] = ['name' => Inline::code($prefix . $name), 'kind' => self::kind($inner) . match (true) {
                $isAnswer => $isRequired ? '' : ', nicht immer da',
                default => $isRequired ? ', nötig' : '',
            }, 'text' => \trim($values . ($field['description'] ?? $inner['description'] ?? ''))];
            if ($depth + 1 < self::DEPTH) {
                $isList = isset($inner['items']);
                \array_push($rows, ...$this->rows($isList ? (array)$inner['items'] : $inner, $isAnswer, "{$prefix}{$name}" . ($isList ? '[]' : '') . '.', $depth + 1));
            }
        }

        return $rows;
    }

    /** @param array<string, mixed> $shape @return array<string, mixed> */
    private function resolve(array $shape): array
    {
        $shape = isset($shape['anyOf']) ? (array)$shape['anyOf'][0] + $shape : $shape;
        if (!isset($shape['$ref'])) {
            return $shape;
        }

        return \array_diff_key($shape, ['$ref' => 1]) + ($this->node->api()->schemas()[\substr($shape['$ref'], \strlen(Shape::REF))] ?? []);
    }

    /** @param array<string, mixed> $shape */
    private static function kind(array $shape): string
    {
        $types = (array)($shape['type'] ?? []);
        $kind = match ($types[0] ?? '') {
            'integer', 'number' => 'Zahl',
            'boolean' => 'true oder false',
            'array' => 'Liste',
            'object' => 'Objekt',
            'string' => match ($shape['format'] ?? '') {
                'uuid' => 'UUID',
                'date-time' => 'Zeitpunkt',
                'date' => 'Tag',
                default => (isset($shape['pattern']) ? 'Zahl als Text' : 'Text') . (\in_array('array', $types, true) ? ' oder Liste' : ''),
            },
            default => 'Beliebig',
        };

        return $kind . (\in_array('null', $types, true) || isset($shape['anyOf']) ? ' oder null' : '');
    }
}
