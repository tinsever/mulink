<?php

declare(strict_types=1);

namespace MuLink\Http;

/**
 * Hochgeladene Datei. Wer `$upload['content']` liest, holt den ganzen Inhalt in den Arbeitsspeicher. Große Dateien liest
 * `Request::open()` in Abschnitten.
 *
 * @implements \ArrayAccess<string, string>
 */
final class Upload implements \ArrayAccess
{
    public function __construct(public readonly string $name, public readonly string $type, public readonly string $path)
    {
    }

    public function offsetExists(mixed $offset): bool
    {
        return \in_array($offset, ['name', 'type', 'content'], true);
    }

    public function offsetGet(mixed $offset): string
    {
        return match ($offset) {
            'name' => $this->name, 'type' => $this->type, 'content' => (string)\file_get_contents($this->path), default => throw new \OutOfBoundsException("Eine Datei hat kein Feld {$offset}."),
        };
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('Hochgeladene Dateien sind unveränderlich.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('Hochgeladene Dateien sind unveränderlich.');
    }
}
