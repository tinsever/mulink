<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

/**
 * Sperre über eine Datei. Das Betriebssystem löst sie auch dann, wenn PHP mittendrin abbricht.
 */
final class Lock
{
    /** @param resource $handle */
    private function __construct(private $handle)
    {
    }

    public static function acquire(string $file): ?self
    {
        $handle = @\fopen($file, 'c');
        if ($handle === false) {
            throw new \RuntimeException('Der Datenordner ist nicht beschreibbar.');
        }
        if (!\flock($handle, \LOCK_EX | \LOCK_NB)) {
            \fclose($handle);

            return null;
        }

        return new self($handle);
    }

    public function release(): void
    {
        if (\is_resource($this->handle)) {
            \flock($this->handle, \LOCK_UN);
            \fclose($this->handle);
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
