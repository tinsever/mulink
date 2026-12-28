<?php

declare(strict_types=1);

namespace MuLink\Http;

/**
 * Ausgehende Anfragen an Partner.
 */
interface Client
{
    /**
     * @param array<string, string> $headers
     * @throws \MuLink\Support\ProtocolError mit `unavailable`, wenn die Gegenstelle nicht antwortet
     */
    public function send(string $method, string $url, string $body = '', array $headers = [], int $maxBytes = 1048576): Response;
}
