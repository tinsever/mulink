<?php

declare(strict_types=1);

namespace MuLink\Cases;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * Bekannte Vorgangsarten: die des Standards, die der Module und die von Partnern mitgeschickten.
 */
final class Definitions
{
    /** So viel Arbeitsspeicher dürfen fremde Beschreibungen zusammen belegen, nach `Codec::weight()` */
    private const KEEP = 16777216;

    /** So viele verschiedene Beschreibungen nimmt dieser Server von einem Staat an. */
    public const MAX_FOREIGN = 100;

    /** @var array<string, Definition> */
    private array $builtin = [];

    /** @var array<string, string> Vorgangsart → Modul */
    private array $modules = [];

    /** @var array<string, Definition> eigene */
    private array $byDigest = [];

    /** @var array<string, array{Definition, int}> fremde und veraltete mit ihrem Gewicht, die zuletzt gebrauchten am Ende */
    private array $recent = [];

    private int $weight = 0;

    public function __construct(private readonly Node $node)
    {
        foreach (\glob(\dirname(__DIR__, 2) . '/resources/types/*.json') ?: [] as $file) {
            $this->register(Codec::object((string)\file_get_contents($file)), 'core');
        }
    }

    /** @param array<string, mixed> $data */
    public function register(array $data, string $module): void
    {
        $definition = Definition::from($data, true);
        $this->builtin[$definition->type()] = $definition;
        $this->modules[$definition->type()] = $module;
        $this->byDigest[$definition->digest] = $definition;
    }

    /** Vorgangsarten, die für den Staat eingeschaltet sind. @return array<string, Definition> */
    public function active(State $state): array
    {
        return \array_filter(
            $this->builtin,
            fn (Definition $d): bool => $this->modules[$d->type()] === 'core' ? $this->node->areas()->hasType($state, $d->type()) : $this->node->modules()->isActive($state, $this->modules[$d->type()])
        );
    }

    public function find(string $type): ?Definition
    {
        return $this->builtin[$type] ?? null;
    }

    public function get(string $type): Definition
    {
        return $this->find($type) ?? throw new ProtocolError('unsupported', "Die Vorgangsart {$type} ist hier nicht bekannt.");
    }

    /**
     * Beschreibung, die für einen neuen Vorgang gilt. Beim Standard ist es die eigene, mit Namensraum die
     * unterschriebene aus dem ersten Schritt.
     *
     * @param array<string, mixed> $step
     */
    public function forStep(array $step): ?Definition
    {
        if (!\str_contains($step['type'], ':')) {
            $definition = $this->find($step['type']);
        } else {
            $definition = \is_array($step['definition'] ?? null) ? Definition::from($step['definition']) : null;
        }

        return $definition !== null && $definition->type() === $step['type'] && $definition->version() === $step['version'] ? $definition : null;
    }

    public function isActive(State $state, string $type): bool
    {
        return isset($this->active($state)[$type]);
    }

    public function module(string $type): string
    {
        return $this->modules[$type] ?? '';
    }

    public function byDigest(string $digest): Definition
    {
        if (isset($this->byDigest[$digest])) {
            return $this->byDigest[$digest];
        }
        if (isset($this->recent[$digest])) {
            $known = $this->recent[$digest];
            unset($this->recent[$digest]);

            return ($this->recent[$digest] = $known)[0];
        }
        $row = $this->node->db->one('SELECT type, version, definition, origin FROM {definition} WHERE digest = ?', [$digest])
            ?? throw new \RuntimeException('Die Beschreibung einer Vorgangsart fehlt.');
        $small = Codec::weight($row['definition']) <= self::KEEP / 2;

        return $this->keep(
            $small ? Definition::stored(Codec::stored($row['definition']), $digest, $row['origin'] === null) : Definition::placeholder($row['type'], (int)$row['version'], $digest),
            $small ? $row['definition'] : ''
        );
    }

    private function keep(Definition $definition, string $json): Definition
    {
        $weight = Codec::weight($json);
        $this->recent[$definition->digest] = [$definition, $weight];
        $this->weight += $weight;
        while ($this->weight > self::KEEP && \count($this->recent) > 1) {
            $oldest = \array_key_first($this->recent);
            $this->weight -= $this->recent[$oldest][1];
            unset($this->recent[$oldest]);
        }

        return $definition;
    }

    /** Lehnt eine weitere Beschreibung ab, wenn von diesem Staat schon sehr viele verschiedene hier liegen. */
    public function requireRoom(Definition $definition, string $origin): void
    {
        if (
            $this->node->db->value('SELECT 1 FROM {definition} WHERE digest = ?', [$definition->digest]) === null
            && (int)$this->node->db->value('SELECT COUNT(*) FROM {definition} WHERE origin = ?', [$origin]) >= self::MAX_FOREIGN
        ) {
            throw new ProtocolError('unsupported', 'Von deinem Staat liegen hier schon ' . self::MAX_FOREIGN . ' verschiedene eigene Vorgangsarten. Mehr nimmt dieser Server nicht an.');
        }
    }

    /**
     * Hebt die Beschreibung auf, damit alte Vorgänge lesbar bleiben. Eigene stehen ohne Herkunft da. So bleiben sie auch
     * nach einer Aktualisierung des Moduls als eigene erkennbar.
     */
    public function store(Definition $definition, string $origin): void
    {
        $json = Codec::json($definition->data);
        $new = $this->node->db->insertIfMissing('definition', [
            'digest' => $definition->digest, 'type' => $definition->type(), 'version' => $definition->version(), 'origin' => $definition->own ? null : $origin,
            'definition' => $json, 'added_at' => $this->node->clock->now(),
        ]);
        if (!$new && $definition->own) {
            $this->node->db->run('UPDATE {definition} SET origin = NULL WHERE digest = ? AND origin IS NOT NULL', [$definition->digest]);
        }
        if (!isset($this->byDigest[$definition->digest]) && !isset($this->recent[$definition->digest])) {
            $this->keep($definition, $json);
        }
    }
}
