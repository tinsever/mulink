<?php

declare(strict_types=1);

namespace MuLink\Http;

use MuLink\Support\ProtocolError;

/**
 * HTTP-Client für fremde Adressen. Er spricht nur mit öffentlichen Servern über HTTPS, damit niemand die Instanz
 * auf das eigene interne Netz ansetzen kann. Für lokale Tests lässt sich das gezielt lockern.
 */
final class SafeClient implements Client
{
    /** Anfragen, die das letzte `send()` verschickt hat, Umleitungen mitgezählt */
    public int $sent = 0;

    /** Bis dahin muss das laufende `send()` fertig sein, nach `microtime(true)` */
    private float $deadline = 0.0;

    private float $allowedSeconds;

    private int $allowedRequests = 4;

    /** @param int $timeout Sekunden für einen Abruf mit Namensauflösung und allen Umleitungen */
    public function __construct(
        private readonly bool $allowInsecure = false,
        private readonly int $timeout = 12,
        private readonly string $userAgent = 'MuLink/1.0',
    ) {
        $this->allowedSeconds = $timeout;
        // Die Auflösung eines Namens lässt sich nicht abbrechen. Ohne diese Angabe wartet das System oft 20 Sekunden und länger.
        if (\getenv('RES_OPTIONS') === false && \function_exists('putenv')) {
            @\putenv('RES_OPTIONS=timeout:2 attempts:2');
        }
    }

    /** Engere Grenzen für die nächsten Abrufe, siehe `Outbound`. */
    public function allow(float $seconds, int $requests): void
    {
        $this->allowedSeconds = \min($this->timeout, $seconds);
        $this->allowedRequests = $requests;
    }

    public function send(string $method, string $url, string $body = '', array $headers = [], int $maxBytes = 1048576): Response
    {
        $this->deadline = \microtime(true) + $this->allowedSeconds;
        $this->sent = 0;
        for ($hop = 0; ; $hop++) {
            if ($hop > 0 && $this->sent >= $this->allowedRequests) {
                throw self::unreachable((string)\parse_url($url, \PHP_URL_HOST), 'Zu viele Umleitungen.');
            }
            $response = $this->request($method, $url, $body, $headers, $maxBytes);
            // Umleitungen nur beim Lesen. Nachrichten gehen genau an die Adresse aus dem Profil.
            if ($method !== 'GET' || !\in_array($response->status, [301, 302, 307, 308], true) || $hop >= 3) {
                return $hop === 0 ? $response : new Response($response->status, $response->body, $response->headers, true);
            }
            $url = self::resolve($url, $response->headers['location'] ?? '');
        }
    }

    /** @param array<string, string> $headers */
    private function request(string $method, string $url, string $body, array $headers, int $maxBytes): Response
    {
        $this->sent++;
        [$host, $port, $address] = $this->target($url);
        if ($this->left() < 0.05) {
            throw self::unreachable($host, 'Zeitüberschreitung');
        }
        $headers += ['Accept' => 'application/json', 'User-Agent' => $this->userAgent];

        return \function_exists('curl_init')
            ? $this->curl($method, $url, $body, $headers, $maxBytes, $host, $port, $address)
            : $this->stream($method, $url, $body, $headers, $maxBytes, $host, $port, $address);
    }

    /** Sekunden, die dem laufenden Abruf noch bleiben */
    private function left(): float
    {
        return $this->deadline - \microtime(true);
    }

    /** @return array{string, int, ?string} */
    private function target(string $url): array
    {
        $parts = \parse_url($url);
        $scheme = \strtolower((string)($parts['scheme'] ?? ''));
        $host = \strtolower(\trim((string)($parts['host'] ?? ''), '[]'));
        // Ein Punkt am Ende meint denselben Server, umgeht aber die Bindung an die geprüfte IP-Adresse. Dasselbe gilt für
        // Schreibweisen, die cURL erst umrechnet, etwa mit Prozentzeichen oder Umlauten.
        // Auch `127.1` und `0x7f000001` sind solche Schreibweisen. Echte Namen enden nie auf eine Zahl.
        $plain = \preg_match('/^(?:[a-z0-9_-]+\.)*(?!\d+$|0x[0-9a-f]*$)[a-z0-9_-]+$/D', $host) === 1 || \filter_var($host, \FILTER_VALIDATE_IP) !== false;
        if (!$plain || isset($parts['user']) || isset($parts['pass']) || !\in_array($scheme, ['https', 'http'], true)) {
            throw new ProtocolError('invalid_request', 'Die Adresse ist ungültig.');
        }
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($this->allowInsecure) {
            return [$host, $port, null];
        }
        if ($scheme !== 'https') {
            throw new ProtocolError('invalid_request', 'Verbindungen sind nur über HTTPS erlaubt.');
        }
        $addresses = \filter_var($host, \FILTER_VALIDATE_IP) ? [$host] : $this->lookup($host);
        if ($addresses === []) {
            throw self::unreachable($host, 'Der Name ist unbekannt.');
        }
        foreach ($addresses as $ip) {
            if (!\filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) || self::isSpecial($ip)) {
                throw self::unreachable($host, 'Die Adresse liegt in einem internen Netz und ist nicht erlaubt.');
            }
        }

        return [$host, $port, $addresses[0]];
    }

    /** Für alle Gründe dieselbe Meldung. Sonst ließe sich über diesen Server ein fremdes oder das eigene Netz erkunden. */
    private static function unreachable(string $host, string $reason = ''): ProtocolError
    {
        return new ProtocolError('unavailable', "{$host} ist nicht erreichbar.", [], $reason === '' ? null : new \RuntimeException($reason));
    }

    /** @return list<string> */
    private function lookup(string $host): array
    {
        $found = \gethostbynamel($host) ?: [];
        if ($found === [] && \function_exists('dns_get_record')) {
            $found = \array_column(@\dns_get_record($host, \DNS_AAAA) ?: [], 'ipv6');
        }

        return $found;
    }

    private static function isSpecial(string $ip): bool
    {
        $bytes = (string)\inet_pton($ip);
        if (\strlen($bytes) === 4) {
            $n = \unpack('N', $bytes)[1];

            // 100.64.0.0/10 (Anbieternetze) und 192.0.0.0/24, 198.18.0.0/15, Multicast
            return ($n >> 22) === (0x64400000 >> 22) || ($n >> 8) === 0xC00000 || ($n >> 17) === (0xC6120000 >> 17) || ($n >> 28) >= 14;
        }

        // In IPv6 verpackte IPv4-Adressen, NAT64, 6to4 und Teredo könnten interne Ziele verstecken.
        return \str_starts_with($bytes, \str_repeat("\0", 10)) || \str_starts_with($bytes, "\x00\x64\xff\x9b") || \str_starts_with($bytes, "\x20\x02")
            || (\str_starts_with($bytes, "\x20\x01") && \ord($bytes[2]) < 2)
            || (\ord($bytes[0]) & 0xfe) === 0xfc || (\ord($bytes[0]) === 0xfe) || \ord($bytes[0]) === 0xff;
    }

    /** @param array<string, string> $headers */
    private function curl(string $method, string $url, string $body, array $headers, int $maxBytes, string $host, int $port, ?string $ip): Response
    {
        $received = '';
        $responseHeaders = [];
        $tooLarge = false;
        $curl = \curl_init($url);
        $options = [
            \CURLOPT_CUSTOMREQUEST => $method,
            \CURLOPT_HTTPHEADER => \array_map(static fn (string $k, string $v): string => "{$k}: {$v}", \array_keys($headers), $headers),
            \CURLOPT_CONNECTTIMEOUT_MS => (int)\ceil(\min(6, $this->left()) * 1000),
            \CURLOPT_TIMEOUT_MS => (int)\ceil($this->left() * 1000),
            // Ohne diese Angabe gälten `https_proxy` und Ähnliches aus der Umgebung. Der Vermittler löste den Namen dann selbst auf und umginge die Prüfung der Adresse.
            \CURLOPT_PROXY => '',
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_PROTOCOLS => $this->allowInsecure ? \CURLPROTO_HTTP | \CURLPROTO_HTTPS : \CURLPROTO_HTTPS,
            \CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$responseHeaders): int {
                if (\str_contains($line, ':')) {
                    [$name, $value] = \explode(':', $line, 2);
                    $responseHeaders[\strtolower(\trim($name))] = \trim($value);
                }

                return \strlen($line);
            },
            \CURLOPT_WRITEFUNCTION => static function ($_, string $chunk) use (&$received, &$tooLarge, $maxBytes): int {
                $received .= $chunk;
                if (\strlen($received) > $maxBytes) {
                    $tooLarge = true;

                    return 0;
                }

                return \strlen($chunk);
            },
        ];
        if ($ip !== null) {
            // Genau die geprüfte Adresse verwenden, damit ein zweiter DNS-Abruf nichts anderes liefert.
            $options[\CURLOPT_RESOLVE] = ["{$host}:{$port}:" . (\str_contains($ip, ':') ? "[{$ip}]" : $ip)];
        }
        if ($body !== '') {
            $options[\CURLOPT_POSTFIELDS] = $body;
        }
        \curl_setopt_array($curl, $options);
        $ok = \curl_exec($curl);
        $error = \curl_error($curl);
        $status = (int)\curl_getinfo($curl, \CURLINFO_RESPONSE_CODE);
        if ($tooLarge) {
            throw new ProtocolError('too_large', "Die Antwort von {$host} ist zu groß.");
        }
        if ($ok === false) {
            throw self::unreachable($host, $error);
        }

        return new Response($status, $received, $responseHeaders);
    }

    /** @param array<string, string> $headers */
    private function stream(string $method, string $url, string $body, array $headers, int $maxBytes, string $host, int $port, ?string $ip): Response
    {
        if ($ip !== null) {
            // Wie bei cURL genau die geprüfte Adresse ansprechen. Zertifikat und Host-Kopf gelten weiter für den Namen.
            $parts = \parse_url($url);
            $url = 'https://' . (\str_contains($ip, ':') ? "[{$ip}]" : $ip) . ":{$port}" . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $headers['Host'] = $parts['host'] . ($port === 443 ? '' : ":{$port}");
        }
        $context = \stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true], 'http' => [
            'method' => $method,
            'header' => \array_map(static fn (string $k, string $v): string => "{$k}: {$v}", \array_keys($headers), $headers),
            'content' => $body,
            'timeout' => $this->left(),
            'follow_location' => 0,
            'ignore_errors' => true,
        ]]);
        $handle = @\fopen($url, 'rb', false, $context);
        if ($handle === false) {
            throw self::unreachable($host);
        }
        $received = '';
        // Die Zeitgrenze der Verbindung gilt je Lesevorgang. Wer tröpfchenweise antwortet, hielte sie sonst ewig offen.
        while (\strlen($received) <= $maxBytes && !\feof($handle)) {
            if ($this->left() <= 0) {
                \fclose($handle);
                throw self::unreachable($host, 'Zeitüberschreitung');
            }
            \stream_set_timeout($handle, (int)\ceil($this->left()));
            $received .= (string)\fread($handle, 65536);
        }
        $lines = (array)(\stream_get_meta_data($handle)['wrapper_data'] ?? []);
        \fclose($handle);
        if (\strlen($received) > $maxBytes) {
            throw new ProtocolError('too_large', 'Die Antwort ist zu groß.');
        }
        $status = 0;
        $responseHeaders = [];
        foreach ($lines as $line) {
            if (\preg_match('#^HTTP/\S+ (\d{3})#', (string)$line, $m) === 1) {
                $status = (int)$m[1];
                $responseHeaders = [];
            } elseif (\str_contains((string)$line, ':')) {
                [$name, $value] = \explode(':', (string)$line, 2);
                $responseHeaders[\strtolower(\trim($name))] = \trim($value);
            }
        }

        return new Response($status, $received, $responseHeaders);
    }

    /** Löst eine relative Adresse gegen eine Basisadresse auf. */
    public static function resolve(string $base, string $target): string
    {
        if ($target === '') {
            throw new ProtocolError('invalid_request', 'Die Umleitung nennt kein Ziel.');
        }
        if (\preg_match('#^https?://#i', $target) === 1) {
            return $target;
        }
        $parts = \parse_url($base);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (\str_starts_with($target, '//')) {
            return $parts['scheme'] . ':' . $target;
        }
        if (\str_starts_with($target, '/')) {
            return $origin . $target;
        }

        return $origin . \rtrim(\dirname(($parts['path'] ?? '/') . 'x'), '/') . '/' . $target;
    }
}
