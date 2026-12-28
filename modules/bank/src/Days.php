<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Node;

/** Tage in der Zeitzone der Instanz. */
final class Days
{
    public function __construct(private readonly Node $node)
    {
    }

    public function today(): string
    {
        return $this->day($this->node->clock->now());
    }

    /** Tag eines Zeitpunkts. */
    public function day(int $time): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone($this->zone())->format('Y-m-d');
    }

    /** Erste Sekunde eines Tages. */
    public function dayStart(string $day): int
    {
        return (new \DateTimeImmutable($day . ' 00:00:00', $this->zone()))->getTimestamp();
    }

    public static function addDays(string $day, int $days): string
    {
        return (new \DateTimeImmutable($day . ' 12:00:00', new \DateTimeZone('UTC')))->modify(($days < 0 ? '' : '+') . $days . ' days')->format('Y-m-d');
    }

    private function zone(): \DateTimeZone
    {
        return new \DateTimeZone((string)$this->node->settings->get('', 'timezone', 'Europe/Berlin'));
    }
}
