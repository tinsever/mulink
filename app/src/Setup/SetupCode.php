<?php

declare(strict_types=1);

namespace MuLink\Standalone\Setup;

use MuLink\Standalone\Configuration;
use MuLink\Standalone\Paths;
use MuLink\Support\UserError;

/**
 * Nachweis, dass die Einrichtung jemand beginnt, dem der Webspace gehört. Der Code steht im Namen einer Datei im
 * Datenordner. Dort sieht ihn, wer Zugang per FTP hat. Von außen führt kein Weg zu ihm, denn abrufen lässt sich die
 * Datei nur mit ihrem Namen.
 */
final class SetupCode
{
    private const FILE = 'einrichtungscode-';

    public function __construct(private readonly Paths $paths)
    {
    }

    /** @return list<string> */
    private function files(): array
    {
        return \glob($this->paths->data(self::FILE . '*.txt')) ?: [];
    }

    /** Legt die Datei an, falls es noch keine gibt. */
    public function prepare(): void
    {
        if ($this->files() !== []) {
            return;
        }
        $this->paths->prepareData();
        $name = self::FILE . \substr(Configuration::readablePassword(), 0, 14) . '.txt';
        if (@\file_put_contents($this->paths->data($name), "Der Einrichtungscode steht im Namen dieser Datei.\nNach der Einrichtung verschwindet sie von selbst.\n") === false) {
            throw new UserError('Die Datei mit dem Einrichtungscode lässt sich nicht anlegen. Prüfe die Schreibrechte des Ordners ' . \basename($this->paths->data) . '.');
        }
    }

    public function assert(string $input): void
    {
        $input = \strtolower(\trim($input));
        // Wer den ganzen Dateinamen kopiert, liegt auch richtig.
        $input = (string)\preg_replace('/^' . self::FILE . '|\.txt$|\s+/', '', $input);
        foreach ($this->files() as $file) {
            if (\hash_equals(\substr(\basename($file, '.txt'), \strlen(self::FILE)), $input)) {
                return;
            }
        }
        throw new UserError('Der Einrichtungscode stimmt nicht mit dem Namen der Datei überein.', 'code');
    }

    public function remove(): void
    {
        \array_map(static fn (string $file): bool => @\unlink($file), $this->files());
    }
}
