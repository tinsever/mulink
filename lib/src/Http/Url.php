<?php

declare(strict_types=1);

namespace MuLink\Http;

final class Url
{
    /**
     * Hängt Parameter an. Endpunkte dürfen schon Parameter enthalten.
     *
     * @param array<string, string|int|null> $params
     */
    public static function with(string $url, array $params): string
    {
        $query = \http_build_query(\array_filter($params, static fn ($v): bool => $v !== null), '', '&', \PHP_QUERY_RFC3986);
        if ($query === '') {
            return $url;
        }
        [$url, $fragment] = \array_pad(\explode('#', $url, 2), 2, null);

        return $url . (\str_contains($url, '?') ? '&' : '?') . $query . ($fragment === null ? '' : '#' . $fragment);
    }

    public static function isWeb(mixed $url, bool $allowInsecure = false): bool
    {
        return \is_string($url) && \strlen($url) <= 2000 && \filter_var($url, \FILTER_VALIDATE_URL) !== false
            && \preg_match($allowInsecure ? '#^https?://#i' : '#^https://#i', $url) === 1;
    }
}
