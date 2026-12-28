<?php

declare(strict_types=1);

namespace MuLink\Events;

use MuLink\Identity\Entity;

/**
 * Darf der Herausgeber eines Ereignisses so sprechen? Die Regeln stehen im Standard und gelten ohne die Module, die ein Thema
 * auswerten: beim Veröffentlichen, beim Empfang und beim Lesen von Zeilen aus älteren Fassungen.
 */
final class Issuer
{
    /** Hier sprechen nur der Staat und seine Behörden. Eine Firma oder Figur gründet jeder. */
    public const AUTHORITY = ['news.announcement', 'diplomacy.treaty', 'state.office', 'economy.statistics', 'trade.sanction'];

    /** Themen, deren Angaben den Herausgeber noch einmal nennen. @var array<string, string> Thema → Feld */
    private const NAMED = ['trade.offer' => 'seller', 'exchange.prices' => 'exchange', 'exchange.listing' => 'exchange'];

    /** @param array<string, mixed> $source Kurzform. Die Art fehlt manchmal, dann urteilt der andere Staat selbst. */
    public static function isAuthority(array $source): bool
    {
        return !isset($source['kind']) || \in_array($source['kind'], Entity::AUTHORITIES, true);
    }

    /**
     * @param array<string, mixed> $source Herausgeber in Kurzform
     * @param array<string, mixed> $data
     * @param bool $own Eigenes prüfen wir auch auf den Namen. Leser nehmen ohnehin den des Herausgebers.
     * @return string|null was nicht stimmt, für Menschen
     */
    public static function problem(string $topic, string $origin, array $source, array $data, bool $own = false): ?string
    {
        if (\in_array($topic, self::AUTHORITY, true) && !self::isAuthority($source)) {
            return 'Amtliches geben nur der Staat und seine Behörden heraus.';
        }
        $field = self::NAMED[$topic] ?? null;
        if ($field !== null && isset($data[$field])) {
            $named = $data[$field];
            if (!\is_array($named) || ($named['id'] ?? null) !== ($source['id'] ?? null) || ($own && isset($named['name']) && $named['name'] !== $source['name'])) {
                return "Die Angabe {$field} muss den Herausgeber selbst nennen.";
            }
        }
        if ($topic === 'economy.rate' && !self::isAuthority($source) && $source['kind'] !== 'bank') {
            return 'Kurse geben nur Banken und Behörden heraus.';
        }
        if ($topic === 'economy.rate' && isset($data['currency']['issuer']) && $data['currency']['issuer'] !== $origin) {
            return 'Kurse gibt ein Staat nur für seine eigene Währung heraus.';
        }

        return null;
    }

    /** Gelten die Angaben eines gespeicherten Ereignisses? Wer für einen anderen spricht, wird nicht ausgewertet. @param array<string, mixed> $event */
    public static function isValid(array $event): bool
    {
        return self::problem((string)$event['topic'], (string)$event['origin'], (array)$event['source'], (array)($event['data'] ?? [])) === null;
    }
}
