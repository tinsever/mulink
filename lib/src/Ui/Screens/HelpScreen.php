<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/**
 * Eingebaute Anleitungen aus `resources/help`. Kapitel zu Seiten, die es in diesem Staat nicht gibt, fehlen. Einzelne Stellen hängen
 * mit `[[mail:Text]]` an Bereichen und Modulen, siehe `Areas::text()`.
 */
final class HelpScreen extends Screen
{
    public const GUIDES = ['spieler' => 'Für Spieler', 'betreiber' => 'Für Betreiber', 'ki' => 'Programme mit KI'];

    public function register(Ui $ui): void
    {
        $ui->route('hilfe', $this->guide(...), ['nav' => 'hilfe']);
        $ui->route('hilfe/{name}', $this->guide(...), ['nav' => 'hilfe']);
        $ui->nav('start', 'hilfe', 'Hilfe', 'hilfe', ['icon' => 'circle-question', 'sort' => 90]);
    }

    /** Text einer Anleitung ohne alles, was es in diesem Staat nicht gibt. null: Die Anleitung gibt es nicht. */
    public static function text(Node $node, State $state, string $name): ?string
    {
        $text = isset(self::GUIDES[$name]) ? @\file_get_contents(\dirname(__DIR__, 3) . "/resources/help/{$name}.md") : false;
        if ($text === false) {
            return null;
        }
        // <!-- nur mail --> macht das ganze Kapitel von einer Bedingung abhängig, siehe `Areas::applies()`. Auch ohne die Seite, um die es zuerst geht, entfällt es.
        $chapters = \array_filter(\explode("\n## ", \str_replace("\r", '', $text)), static fn (string $chapter): bool => (\preg_match('/^<!-- nur (\S+) -->$/m', $chapter, $m) !== 1 || $node->areas()->applies($state, $m[1]))
            && (\preg_match('/\A[^\n]*\n<!-- (\S*) \|/', $chapter, $m) !== 1 || $node->ui()->reaches($state, $m[1])));

        return $node->areas()->text($state, (string)\preg_replace('/^<!-- nur .*\n/m', '', \implode("\n## ", $chapters)));
    }

    private function guide(Context $c): Page
    {
        $name = $c->param('name') ?: 'spieler';
        $chapters = \explode("\n## ", self::text($this->node, $c->state, $name) ?? throw UserError::notFound('Diese Anleitung'));
        [$title, $intro] = \explode("\n", (string)\array_shift($chapters), 2);
        $blocks = $c->session->isOperator() || $name !== 'spieler' ? [Block::tabs(\array_map(static fn (string $key): array => ['title' => self::GUIDES[$key], 'route' => "hilfe/{$key}", 'active' => $key === $name], \array_keys(self::GUIDES)))] : [];
        $routes = $this->reachable($c);
        foreach ($chapters as $chapter) {
            [$heading, $body] = \explode("\n", $chapter, 2);
            $actions = [];
            // <!-- Pfad | Beschriftung --> nennt die Seite, um die es geht.
            $body = (string)\preg_replace_callback('/^<!-- (\S*) \| (.+?) -->$/m', static function (array $m) use (&$actions, $routes): string {
                if (isset($routes[$m[1]]) || isset($routes[\dirname($m[1])])) {
                    $actions[] = new Button($m[2], $m[1]);
                }

                return '';
            }, $body);
            $blocks[] = Block::section($heading, [Block::text(\trim($body))], '', $actions);
        }

        return new Page(\ltrim($title, '# '), [...$blocks, ...($name === 'spieler' ? $this->portals($c) : [])], \trim($intro));
    }

    /** @return list<Block> */
    private function portals(Context $c): array
    {
        $areas = $this->node->areas();
        $items = [];
        foreach ($areas->all() as $key => $area) {
            $portal = $areas->portal($c->state, $key);
            if ($portal !== null) {
                $items[] = ['title' => $area['title'], 'text' => $area['text'], 'actions' => [Inline::link($portal['title'], $portal['url'])]];
            }
        }

        return $items === [] ? [] : [Block::section('Eigene Portale', [Block::items($items)], "{$c->state->name} führt diese Bereiche an anderer Stelle. Eine Anleitung dazu steht dort.")];
    }

    /** Seiten, die über das Menü erreichbar sind. Auf andere verweist die Hilfe nicht. @return array<string, true> */
    private function reachable(Context $c): array
    {
        $routes = [];
        foreach ($this->node->ui()->menu($c) as $group) {
            foreach ($group['items'] as $item) {
                foreach ([$item, ...$item['sub']] as $page) {
                    $routes[$page['route']] = true;
                }
            }
        }

        return $routes;
    }
}
