<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Federation\State;
use MuLink\Urls;

final class TestUrls implements Urls
{
    public function __construct(private readonly string $host)
    {
    }

    public function endpoint(string $name, State $state): string
    {
        return "https://{$this->host}/{$state->handle}/x/{$name}";
    }

    public function page(string $route, State $state, array $params = []): string
    {
        return "https://{$this->host}/{$state->handle}/seite/{$route}" . ($params === [] ? '' : '?' . \http_build_query($params));
    }
}
