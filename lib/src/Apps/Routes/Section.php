<?php

declare(strict_types=1);

namespace MuLink\Apps\Routes;

use MuLink\Apps\Api;
use MuLink\Apps\Shape;
use MuLink\Http\Request;
use MuLink\Node;

/**
 * Zusammengehörige Pfade der Schnittstelle.
 */
abstract class Section
{
    /** Teilnehmer, für die eine Anwendung handelt, dürfen in Listen stehen, ohne dass jemand sie einzeln nennt. */
    protected const PARTY = 'Kennung eines eigenen Teilnehmers. Ohne Angabe handelt der Teilnehmer der Anwendung.';

    final public function __construct(protected readonly Node $node)
    {
    }

    abstract public function add(Api $api): void;

    /** Inhalt der Anfrage ohne leere Angaben. Die Form der bekannten Felder ist schon geprüft. @return array<string, mixed> */
    protected static function body(Request $request): array
    {
        return \array_filter($request->json(), static fn (mixed $value): bool => $value !== null);
    }

    /** Eine Angabe oder eine Liste davon. @return array<string, mixed> */
    protected static function texts(string $text): array
    {
        return ['type' => ['string', 'array'], 'items' => Shape::text(), 'description' => $text];
    }

    protected function time(mixed $at): ?string
    {
        return $at === null ? null : $this->node->clock->iso((int)$at);
    }
}
