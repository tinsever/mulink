<?php

declare(strict_types=1);

namespace MuLink\Identity;

/**
 * Wer handelt: eine Figur, eine angeschlossene Anwendung oder das System selbst.
 */
final class Actor
{
    /** @param list<string>|null $scopes Einschränkung bei Anwendungen */
    private function __construct(
        public readonly ?Entity $entity,
        public readonly string $kind,
        public readonly string $label,
        public readonly ?array $scopes = null,
        public readonly ?string $accountId = null,
    ) {
    }

    public static function figure(Entity $entity, ?string $accountId = null): self
    {
        return new self($entity, 'figure', $entity->name, null, $accountId);
    }

    /** @param list<string> $scopes @param string|null $accountId Konto, dem die Anwendung gehört */
    public static function app(Entity $entity, string $name, array $scopes, ?string $accountId = null): self
    {
        return new self($entity, 'app', $name, $scopes, $accountId);
    }

    /**
     * Angabe `actor` für Schritte, Post und Ereignisse: Wer hat gehandelt, ein Mensch oder ein Programm?
     *
     * @param array<string, string> $authority Amt und Vollmacht
     * @return array<string, mixed>
     */
    public function signature(array $authority = []): array
    {
        $by = $this->kind === 'figure' && $this->entity !== null
            ? ['id' => $this->entity->id, 'address' => $this->entity->address, 'name' => $this->entity->name]
            : ['name' => $this->label, 'automated' => true];

        return $by + $authority;
    }

    public static function system(string $label = 'Automatische Bearbeitung'): self
    {
        return new self(null, 'system', $label);
    }
}
