<?php

declare(strict_types=1);

namespace MuLink\Ui;

/** Verweis im Aussehen eines Knopfes. */
final class Button
{
    /** @param array<string, string|int> $params */
    public function __construct(
        public readonly string $text,
        public readonly string $route,
        public readonly array $params = [],
        public readonly string $icon = '',
        public readonly bool $primary = false,
    ) {
    }
}
