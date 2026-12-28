<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Page;
use MuLink\Ui\Renderer;
use PHPUnit\Framework\Assert;

/** Bedient die Oberfläche ohne Webserver: ruft Seiten auf und schickt Formulare ab. */
final class Browser
{
    public ?Page $page = null;

    public string $html = '';

    public string $path = '';

    /** @var array<string, string> Text jeder Seite aus `crawl()`, dazu `Menü` */
    public array $visited = [];

    /** Letzte fertige Antwort, etwa eine Datei. */
    public ?Response $response = null;

    public function __construct(private readonly Node $node, private readonly State $state, public readonly TestSession $session)
    {
    }

    /** @param array<string, string> $query */
    public function get(string $path, array $query = []): string
    {
        return $this->handle(new Request('GET', '/' . \ltrim($path, '/'), $query), $path);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, array{name: string, type: string, content: string}> $files
     */
    public function post(string $path, array $post, array $files = []): string
    {
        return $this->handle(new Request('POST', '/' . \ltrim($path, '/'), [], $post + ['t' => 'csrf'], files: $files), $path);
    }

    /** Adressen aller Verweise auf Seiten der eigenen Oberfläche. @return list<string> */
    public function links(): array
    {
        $found = [];
        foreach ($this->dom()->query('//a[@href]') as $a) {
            $parts = \explode('/seite/', $a->getAttribute('href'), 2);
            if (isset($parts[1])) {
                $found[] = \explode('#', $parts[1])[0];
            }
        }

        return \array_values(\array_unique($found));
    }

    /** Folgt dem ersten Verweis, dessen Adresse zum Muster passt. */
    public function follow(string $pattern): string
    {
        foreach ($this->links() as $link) {
            if (\preg_match($pattern, $link) === 1) {
                return $this->open($link);
            }
        }
        throw new \RuntimeException("Kein Verweis {$pattern} auf {$this->path}. Vorhanden: " . \implode(', ', $this->links()));
    }

    /** Folgt einer Adresse samt Parametern. */
    public function open(string $link): string
    {
        \parse_str((string)\parse_url('/' . $link, \PHP_URL_QUERY), $query);

        return $this->get(\rawurldecode(\explode('?', $link)[0]), $query);
    }

    /**
     * Füllt ein Formular der Seite aus und schickt es ab, mit allen vorbelegten Feldern wie im echten Browser.
     *
     * @param string $form Text auf dem Knopf, bei gleichen Texten `Text#2` für das zweite
     * @param array<string, mixed> $values
     * @param array<string, array{name: string, type: string, content: string}> $files
     */
    public function submit(string $form, array $values = [], array $files = []): string
    {
        [$text, $number] = \explode('#', $form, 2) + ['', '1'];
        $dom = $this->dom();
        $button = $dom->query('//form//button[normalize-space(.)=' . self::quote($text) . ']')->item((int)$number - 1)
            ?? throw new \RuntimeException("Kein Knopf „{$text}“ auf {$this->path}: " . \strip_tags($this->html));
        $element = $button;
        while ($element->nodeName !== 'form') {
            $element = $element->parentNode;
        }
        $pairs = [];
        $names = [];
        foreach ($dom->query('.//input|.//textarea|.//select', $element) as $input) {
            $name = $input->getAttribute('name');
            $names[\preg_replace('/\[.*$/', '', $name)] = true;
            $type = $input->getAttribute('type');
            if ($name === '' || $type === 'file' || (\in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
                continue;
            }
            if ($input->nodeName === 'select') {
                $option = $dom->query('.//option[@selected]', $input)->item(0) ?? $dom->query('.//option', $input)->item(0);
                $pairs[] = [$name, $option?->getAttribute('value') ?? ''];
            } else {
                $pairs[] = [$name, $input->nodeName === 'textarea' ? $input->textContent : $input->getAttribute('value')];
            }
        }
        if ($button->getAttribute('name') !== '') {
            $pairs[] = [$button->getAttribute('name'), $button->getAttribute('value')];
        }
        foreach (\array_keys($values + $files) as $name) {
            if (!isset($names[$name])) {
                throw new \RuntimeException("Kein Feld „{$name}“ im Formular „{$text}“ auf {$this->path}. Vorhanden: " . \implode(', ', \array_keys($names)));
            }
        }
        \parse_str(\implode('&', \array_map(static fn (array $p): string => \rawurlencode($p[0]) . '=' . \rawurlencode($p[1]), $pairs)), $data);
        $data = $values + $data;
        $target = \explode('/seite/', $element->getAttribute('action'), 2)[1] ?? throw new \RuntimeException('Das Formular zeigt nach außen.');
        if ($element->getAttribute('method') === 'get') {
            return $this->get(\rawurldecode(\explode('?', $target)[0]), $data);
        }
        \parse_str((string)\parse_url('/' . $target, \PHP_URL_QUERY), $query);
        $path = \rawurldecode(\explode('?', $target)[0]);

        return $this->handle(new Request('POST', '/' . $path, $query, $data, files: $files), $path);
    }

    /** Folgt allen Verweisen ab dem Menü und verlangt überall eine Seite ohne Fehler. @return int besuchte Seiten */
    public function crawl(string $who, string $within = ''): int
    {
        $this->get('');
        $menu = $this->page->context->node->ui()->menu($this->page->context);
        // Eigene Portale stehen im Menü mit ihrer ganzen Adresse.
        $queue = \array_filter(\array_merge([''], ...\array_map(static fn (array $g): array => \array_column($g['items'], 'route'), $menu)), static fn (string $r): bool => !\str_starts_with($r, 'https://'));
        $seen = [];
        $from = [];
        $this->visited = ['Menü' => \implode("\n", \array_merge(...\array_map(static fn (array $g): array => [$g['title'], ...\array_merge(...\array_map(static fn (array $i): array => [$i['title'], ...\array_column($i['sub'], 'title')], $g['items']))], $menu)))];
        while (($link = \array_shift($queue)) !== null) {
            $key = \preg_replace('/(seite=\d+|_step=[^&]+)/', '', $link);
            if (isset($seen[$key]) || \count($seen) > 1500 || ($within !== '' && $link !== '' && !\str_starts_with($link, $within))) {
                continue;
            }
            $seen[$key] = true;
            $this->open($link);
            if ($this->page !== null) {
                // Alte Mitteilungen führen auch zu Vorgängen, für die jemand nicht mehr zuständig ist.
                $this->visited[$link] = \html_entity_decode(\strip_tags(\str_replace('<', ' <', $this->html)));
                $allowed = ($from[$link] ?? '') === 'mitteilungen' ? [200, 403] : [200];
                Assert::assertContains($this->page->status, $allowed, "{$who}: {$link} von " . ($from[$link] ?? 'Menü') . ': ' . \strip_tags($this->html));
                foreach ($this->links() as $next) {
                    $from[$next] ??= $this->path;
                    $queue[] = $next;
                }
            }
        }

        return \count($seen);
    }

    private function dom(): \DOMXPath
    {
        $document = new \DOMDocument();
        \libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><html><body>' . $this->html . '</body></html>');
        // Doppelte Kennungen und falsch geschachtelte Elemente sind Fehler der Oberfläche.
        foreach (\libxml_get_errors() as $error) {
            if (!\str_contains($error->message, 'invalid')) {
                throw new \RuntimeException("Fehlerhaftes HTML auf {$this->path}: " . \trim($error->message));
            }
        }
        \libxml_clear_errors();

        return new \DOMXPath($document);
    }

    private static function quote(string $text): string
    {
        return \str_contains($text, '"') ? "'{$text}'" : '"' . $text . '"';
    }

    private function handle(Request $request, string $path, int $depth = 0): string
    {
        $this->path = \trim($path, '/');
        $state = $this->node->states()->get($this->state->id);
        $result = $this->node->ui()->handle($state, $request, $this->session);
        $this->node->runDeferred();
        if ($result instanceof Response) {
            $location = $result->headers['Location'] ?? '';
            if ($depth > 3 || !\str_starts_with($location, $this->node->config->urls->page('', $state))) {
                $this->page = null;
                $this->response = $result = $result->file === null ? $result : new Response($result->status, (string)\stream_get_contents($result->file, null, 0), $result->headers);

                return $this->html = $result->body;
            }
            \parse_str((string)\parse_url($location, \PHP_URL_QUERY), $query);
            $next = \explode('/seite/', (string)\parse_url($location, \PHP_URL_PATH), 2)[1] ?? '';

            return $this->handle(new Request('GET', '/' . $next, $query), $next, $depth + 1);
        }
        $this->page = $result;

        $crumbs = [];
        foreach ($result->breadcrumbs as $route => $title) {
            $crumbs[] = new Button($title, (string)$route);
        }
        $whole = new Page($result->title, [Block::buttons([...$crumbs, ...$result->actions]), ...$result->blocks]);
        $whole->context = $result->context;
        $html = (new Renderer())->content($whole);

        return $this->html = '<h1>' . \htmlspecialchars($result->title) . '</h1>' . ($result->flash === null ? '' : '<p class="flash">' . \htmlspecialchars($result->flash['text']) . '</p>') . $html;
    }
}
