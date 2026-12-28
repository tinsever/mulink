<?php

declare(strict_types=1);

namespace MuLink\Standalone;

use MuLink\Node;

/**
 * Einstellungen der Anwendung in der Datenbank. Sie wandern mit jeder Sicherung mit.
 */
final class Options
{
    private const DEFAULTS = [
        'registration' => 'closed', // open, closed
        'approval' => true,
        'figures' => true,
        'maintenance' => false,
        'maintenance_text' => '',
        'mail' => ['transport' => 'none', 'from' => '', 'host' => '', 'port' => 587, 'encryption' => 'tls', 'user' => '', 'password' => ''],
        'imprint' => '',
        'privacy' => '',
        'backup_interval' => 'daily', // daily, weekly, off
        'backup_keep' => 7,
        'backup_last' => 0,
        'backup_error' => '',
        'run' => ['at' => 0, 'source' => '', 'seconds' => 0.0, 'error' => ''],
        'cron_seen' => 0,
        'well_known_at' => 0,
        'schema' => '',
        'version' => '',
        'version_history' => [],
        'self_test' => null,
    ];

    public function __construct(private readonly Node $node)
    {
    }

    public function get(string $name): mixed
    {
        $value = $this->node->settings->get('', 'app.' . $name);

        return $value === null ? self::DEFAULTS[$name] : (\is_array(self::DEFAULTS[$name]) && self::DEFAULTS[$name] !== [] && \is_array($value) ? $value + self::DEFAULTS[$name] : $value);
    }

    public function text(string $name): string
    {
        return (string)$this->get($name);
    }

    public function set(string $name, mixed $value): void
    {
        if (!\array_key_exists($name, self::DEFAULTS)) {
            throw new \LogicException("Unbekannte Einstellung {$name}.");
        }
        $this->node->settings->set('', 'app.' . $name, $value);
    }
}
