<?php

declare(strict_types=1);

namespace MuLink\Modules;

use MuLink\Federation\State;
use MuLink\Node;

/**
 * Grundlage für Fachmodule. Ein Modul ist ein Ordner mit `module.json`. Eine PHP-Klasse braucht es nur, wenn das
 * Modul mehr tun soll, als Vorgangsarten und Themen zu beschreiben.
 */
abstract class Module
{
    /** @param array<string, mixed> $manifest */
    public function __construct(protected readonly Node $node, public readonly array $manifest, public readonly string $path)
    {
    }

    /** Wird einmal je Anfrage aufgerufen. Hier meldet das Modul Prüfungen, Folgen und Seiten an. */
    public function boot(): void
    {
    }

    /** Tabellen im Format von `Storage\Schema`. @return array<string, array<string, mixed>> */
    public function tables(): array
    {
        return [];
    }

    /** Wird aufgerufen, wenn ein Staat das Modul einschaltet. */
    public function activate(State $state): void
    {
    }

    /** Regelmäßige Arbeit im Hintergrund, etwa einmal je Minute. */
    public function tick(State $state): void
    {
    }

    /** Zusätzliche Befugnisse mit Bezeichnung. @return array<string, string> */
    public function scopes(): array
    {
        return (array)($this->manifest['scopes'] ?? []);
    }

    /**
     * Vorlagen für Ämter. Sie belegen die Befugnisse vor, danach lässt sich alles ändern. Unbekannte Befugnisse entfallen.
     *
     * @return array<string, array{title?: string, text?: string, office?: string, scopes?: list<string>, kinds?: list<string>, state?: bool, body?: array{name: string, text?: string, aliases?: list<string>, services?: list<string>}}>
     *         Schlüssel → title: Name der Vorlage, text: wozu sie dient, office: vorgeschlagene Amtsbezeichnung,
     *         kinds: Arten von Teilnehmern, für die sie passt, state: braucht eine Behörde, die für den Staat handeln darf,
     *         body: Behörde, die „Verwaltung aufbauen“ dafür vorschlägt. Eine Vorlage aus einem Modul, auf dem dieses
     *         aufbaut, ergänzt man mit demselben Schlüssel. Dann genügt, was dazukommt oder sich ändert.
     */
    public function offices(): array
    {
        return (array)($this->manifest['offices'] ?? []);
    }

    /** Fähigkeiten, die das Modul im öffentlichen Profil nennt. Ändern sie sich, muss das Modul das Profil neu veröffentlichen. @return list<string> */
    public function capabilities(State $state): array
    {
        return \array_values((array)($this->manifest['capabilities'] ?? []));
    }

    public function id(): string
    {
        return $this->manifest['id'];
    }

    /** @return array<string, mixed> */
    protected function settings(State $state): array
    {
        return $this->node->modules()->settings($state, $this->id());
    }

    protected function isActive(State $state): bool
    {
        return $this->node->modules()->isActive($state, $this->id());
    }
}
