<?php

declare(strict_types=1);

namespace MuLink;

use MuLink\Federation\State;

/**
 * Baut die Adressen der Umgebung.
 */
interface Urls
{
    /**
     * Vollständige Adresse eines Protokoll-Endpunkts: inbox, entities, events, status, services, registers,
     * definitions, authorize, token, jwks, directory, api, feed.
     */
    public function endpoint(string $name, State $state): string;

    /**
     * Vollständige Adresse einer Seite der Oberfläche.
     *
     * @param array<string, string|int> $params
     */
    public function page(string $route, State $state, array $params = []): string;
}
