<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use wcf\page\MulinkPage;
use wcf\system\request\route\IRequestRoute;

/**
 * Leitet `mulink/…` mit beliebig vielen Teilen auf eine einzige Seite. Das Forum selbst kennt nur Name und Nummer.
 */
final class MulinkPageRoute implements IRequestRoute
{
    #[\Override]
    public function matches($requestURL): bool
    {
        [$path] = MulinkAddress::parseQuery();

        return self::strip($path) !== null;
    }

    /** Pfad ohne den Seitennamen, sonst null. */
    public static function strip(string $path): ?string
    {
        foreach (\array_unique([MulinkAddress::pageName(), MulinkAddress::PAGE]) as $name) {
            if ($path === $name) {
                return '';
            }
            if (\str_starts_with($path, $name . '/')) {
                return \substr($path, \strlen($name) + 1);
            }
        }

        return null;
    }

    #[\Override]
    public function getRouteData(): array
    {
        return ['controller' => MulinkAddress::PAGE, 'className' => MulinkPage::class, 'isDefaultController' => false];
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
