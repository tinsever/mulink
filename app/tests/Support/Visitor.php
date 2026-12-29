<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests\Support;

/** Browser im Kleinen: hält Cookies, folgt Weiterleitungen und füllt Formulare mit ihren Vorgaben aus. */
final class Visitor
{
    public int $status = 0;

    public string $html = '';

    public string $url = '';

    /** @var array<string, string> letzter Wert je Kopf */
    public array $headers = [];

    /** @var array<string, string> */
    public array $cookies = [];

    /** @var list<string> */
    public array $cookieHeaders = [];

    /** @param Server|null $server läuft so lange wie der Besucher */
    public function __construct(private readonly string $base, public readonly ?Server $server = null)
    {
    }

    /** @param array<string, string> $headers */
    public function get(string $path, bool $follow = true, array $headers = []): string
    {
        return $this->send('GET', $this->absolute($path), '', $headers, $follow);
    }

    /** @param array<string, mixed>|string $body @param array<string, string> $headers */
    public function post(string $path, array|string $body, bool $follow = true, array $headers = []): string
    {
        return $this->send('POST', $this->absolute($path), \is_array($body) ? \http_build_query($body) : $body, $headers + (\is_array($body) ? ['Content-Type' => 'application/x-www-form-urlencoded'] : []), $follow);
    }

    /**
     * Schickt das Formular ab, auf dessen Knopf `$button` steht.
     *
     * @param array<string, mixed> $values
     * @param array<string, array{string, string}> $files Feld → Name und Inhalt
     */
    public function submit(string $button, array $values = [], array $files = [], bool $follow = true): string
    {
        $dom = $this->dom();
        $node = $dom->query('//form//button[normalize-space(.)="' . $button . '"]')->item(0) ?? throw new \RuntimeException("Kein Knopf „{$button}“ auf {$this->url}: " . $this->text());
        for ($form = $node; $form->nodeName !== 'form';) {
            $form = $form->parentNode;
        }
        $pairs = [];
        $names = [];
        foreach ($dom->query('.//input|.//textarea|.//select', $form) as $input) {
            $name = $input->getAttribute('name');
            $names[(string)\preg_replace('/\[.*$/', '', $name)] = true;
            $type = $input->getAttribute('type');
            if ($name === '' || $type === 'file' || (\in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
                continue;
            }
            $selected = $input->nodeName === 'select' ? ($dom->query('.//option[@selected]', $input)->item(0) ?? $dom->query('.//option', $input)->item(0)) : null;
            $pairs[] = \rawurlencode($name) . '=' . \rawurlencode($input->nodeName === 'select' ? (string)$selected?->getAttribute('value') : ($input->nodeName === 'textarea' ? $input->textContent : $input->getAttribute('value')));
        }
        foreach (\array_keys($values + $files) as $name) {
            if (!isset($names[(string)\preg_replace('/\[.*$/', '', $name)])) {
                throw new \RuntimeException("Kein Feld „{$name}“ im Formular „{$button}“ auf {$this->url}. Vorhanden: " . \implode(', ', \array_keys($names)));
            }
        }
        if ($node->getAttribute('name') !== '') {
            $pairs[] = \rawurlencode($node->getAttribute('name')) . '=' . \rawurlencode($node->getAttribute('value'));
        }
        \parse_str(\implode('&', $pairs), $data);
        $data = $values + $data;
        $action = $form->getAttribute('action');
        $target = $this->absolute($action === '' ? $this->url : $action);
        if ($files === []) {
            return $this->post($target, $data, $follow);
        }
        $boundary = 'grenze' . \bin2hex(\random_bytes(8));
        $body = '';
        foreach (\explode('&', \http_build_query($data)) as $pair) {
            [$name, $value] = \array_map(\urldecode(...), \explode('=', $pair, 2) + ['', '']);
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($files as $name => [$file, $content]) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"{$file}\"\r\nContent-Type: application/octet-stream\r\n\r\n{$content}\r\n";
        }

        return $this->post($target, $body . "--{$boundary}--\r\n", $follow, ['Content-Type' => 'multipart/form-data; boundary=' . $boundary]);
    }

    public function login(string $name, string $password = Instance::PASSWORD): string
    {
        $this->get('/anmelden');

        return $this->submit('Anmelden', ['login' => $name, 'password' => $password]);
    }

    /** Sichtbarer Text der Seite. */
    public function text(): string
    {
        return \trim((string)\preg_replace('/\s+/u', ' ', \html_entity_decode(\strip_tags((string)\preg_replace('#<(script|style|svg)\b.*?</\1>#s', ' ', \str_replace('<', ' <', $this->html))))));
    }

    public function dom(): \DOMXPath
    {
        $document = new \DOMDocument();
        $before = \libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $this->html);
        \libxml_clear_errors();
        \libxml_use_internal_errors($before);

        return new \DOMXPath($document);
    }

    private function absolute(string $path): string
    {
        return \str_starts_with($path, 'http') ? $path : $this->base . '/' . \ltrim($path, '/');
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $url, string $body, array $headers, bool $follow, int $depth = 0): string
    {
        $lines = [];
        foreach ($headers + ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'] as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if ($this->cookies !== []) {
            $lines[] = 'Cookie: ' . \implode('; ', \array_map(static fn (string $n, string $v): string => $n . '=' . $v, \array_keys($this->cookies), $this->cookies));
        }
        $curl = \curl_init(\explode('#', $url)[0]);
        $this->headers = $this->cookieHeaders = [];
        \curl_setopt_array($curl, [\CURLOPT_RETURNTRANSFER => true, \CURLOPT_TIMEOUT => 60, \CURLOPT_CUSTOMREQUEST => $method, \CURLOPT_HTTPHEADER => $lines, \CURLOPT_HEADERFUNCTION => function ($_, string $line): int {
            [$name, $value] = \array_map(\trim(...), \explode(':', $line, 2) + ['', '']);
            $this->headers[\strtolower($name)] = $value;
            if (\strtolower($name) === 'set-cookie') {
                $this->cookieHeaders[] = $value;
                [$cookie, $content] = \explode('=', \explode(';', $value)[0], 2);
                $this->cookies[$cookie] = $content;
                if ($content === '' || $content === 'deleted') {
                    unset($this->cookies[$cookie]);
                }
            }

            return \strlen($line);
        }]);
        if ($method === 'POST') {
            \curl_setopt($curl, \CURLOPT_POSTFIELDS, $body);
        }
        $content = \curl_exec($curl);
        if (!\is_string($content)) {
            throw new \RuntimeException("Keine Antwort von {$url}: " . \curl_error($curl));
        }
        $this->status = (int)\curl_getinfo($curl, \CURLINFO_RESPONSE_CODE);
        $this->html = $content;
        $this->url = $url;
        $location = $this->headers['location'] ?? '';
        if ($follow && $location !== '' && $this->status < 400 && $depth < 6) {
            return $this->send('GET', \str_starts_with($location, '/') ? (string)\preg_replace('#^(https?://[^/]+).*#', '$1', $url) . $location : $location, '', [], true, $depth + 1);
        }

        return $this->html;
    }
}
