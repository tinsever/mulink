<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Http\Client;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Support\ProtocolError;

/**
 * Netz im Speicher. Anfragen laufen durch dieselben Endpunkte wie im Betrieb, Störungen lassen sich einstellen.
 */
final class Network implements Client
{
    /** @var array<string, Node> */
    public array $hosts = [];

    /** @var array<string, bool> Server ist aus */
    public array $down = [];

    /** @var array<string, int> So viele Antworten gehen verloren, nachdem der Server die Anfrage verarbeitet hat */
    public array $loseResponses = [];

    /** @var array<string, Response> Feste Antworten für fremde Dienste */
    public array $static = [];

    /** @var array<string, callable(string, array<string, string>): Response> Fremde Dienste mit eigenem Verhalten */
    public array $services = [];

    /** @var list<array{string, string, string}> */
    public array $log = [];

    /** @var list<array{string, string, string}> Mitschnitt für Wiederholungen */
    public array $recorded = [];

    public function send(string $method, string $url, string $body = '', array $headers = [], int $maxBytes = 1048576): Response
    {
        $parts = \parse_url($url);
        $host = $parts['host'];
        $this->log[] = [$method, $url, $body];
        if (isset($this->static[$url])) {
            return $this->static[$url];
        }
        if (isset($this->services[$url])) {
            return $this->services[$url]($body, $headers);
        }
        if (!isset($this->hosts[$host]) || ($this->down[$host] ?? false)) {
            throw new ProtocolError('unavailable', "{$host} ist nicht erreichbar.");
        }
        if ($method === 'POST') {
            $this->recorded[] = [$url, $body, $host];
        }
        $response = $this->route($host, $method, $url, $body, $headers);
        $response = $response->file === null ? $response : new Response($response->status, (string)\stream_get_contents($response->file, null, 0), $response->headers);
        if (($this->loseResponses[$host] ?? 0) > 0) {
            $this->loseResponses[$host]--;
            throw new ProtocolError('unavailable', "Verbindung zu {$host} abgebrochen.");
        }

        return $response;
    }

    /** @param array<string, string> $headers */
    public function route(string $host, string $method, string $url, string $body, array $headers): Response
    {
        $node = $this->hosts[$host];
        $parts = \parse_url($url);
        \parse_str($parts['query'] ?? '', $query);
        $path = \trim($parts['path'] ?? '', '/');
        $post = [];
        $headers = \array_change_key_case($headers);
        if (\str_contains($headers['content-type'] ?? '', 'form-urlencoded')) {
            \parse_str($body, $post);
        }
        $request = new Request($method, '/' . $path, $query, $post, $body, $headers, '192.0.2.1');
        if ($path === '.well-known/mulink.json') {
            return $node->endpoint()->wellKnown();
        }
        [$handle, , $endpoint] = \explode('/', $path) + ['', '', ''];
        $state = $node->states()->byHandle($handle);

        return $state === null ? new Response(404, 'nicht gefunden') : $node->endpoint()->handle($state, $endpoint, $request);
    }
}
