<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use wcf\action\MulinkApiAction;
use wcf\system\request\route\IRequestRoute;

/**
 * Maschinelle Endpunkte: `mulink-api/<Kürzel>/<Endpunkt>` und bei freundlichen Adressen `.well-known/mulink.json`
 * sowie `.well-known/openid-configuration`.
 */
final class MulinkApiRoute implements IRequestRoute
{
    #[\Override]
    public function matches($requestURL): bool
    {
        [$path] = MulinkAddress::parseQuery();
        if ($path !== MulinkWellKnown::PATH && !\str_ends_with($path, MulinkAddress::OPENID) && !\str_starts_with($path, MulinkAddress::API . '/')) {
            return false;
        }

        // Das Forum beantwortet fehlerhaftes JSON sonst selbst, und zwar als Text. Partner erwarten eine Antwort nach
        // Protokoll. Der Knoten liest den Körper der Anfrage ohnehin selbst.
        if (\str_starts_with(\strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
            $_SERVER['CONTENT_TYPE'] = $_SERVER['HTTP_CONTENT_TYPE'] = 'application/octet-stream';
        }

        return true;
    }

    #[\Override]
    public function getRouteData(): array
    {
        return ['controller' => MulinkAddress::API, 'className' => MulinkApiAction::class, 'isDefaultController' => false];
    }

    #[\Override]
    public function isACP(): bool
    {
        return false;
    }

    #[\Override]
    public function canHandle(array $components): bool
    {
        return false;
    }

    #[\Override]
    public function buildLink(array $components): string
    {
        throw new \BadMethodCallException('Adressen baut MulinkAddress.');
    }
}
