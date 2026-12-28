<?php

declare(strict_types=1);

namespace wcf\event\mulink;

use wcf\event\IPsr14Event;

/**
 * Sammelt Ordner mit Modulen für µLink. Pakete melden ihren Ordner in ihrer Startdatei unter `lib/bootstrap/` an.
 * Jeder Unterordner mit einer `module.json` ist ein Modul.
 */
final class ModuleCollecting implements IPsr14Event
{
    /** @var list<string> */
    private array $directories = [];

    /** @param string $directory vollständiger Pfad, etwa `WCF_DIR . 'lib/mulink-modules/com.example.paket'` */
    public function register(string $directory): void
    {
        $directory = \rtrim($directory, '/');
        if (!\in_array($directory, $this->directories, true)) {
            $this->directories[] = $directory;
        }
    }

    /** @return list<string> */
    public function getDirectories(): array
    {
        return $this->directories;
    }
}
