<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use wcf\system\application\ApplicationHandler;
use wcf\system\request\ControllerMap;
use wcf\system\request\RouteHandler;

/**
 * Adressen des Forums, unabhängig davon, ob freundliche Adressen eingeschaltet sind.
 */
final class MulinkAddress
{
    public const PAGE = 'mulink';

    public const API = 'mulink-api';

    /** Beschreibung der Anmeldung für Standardbibliotheken, vor ihr steht bei weiteren Staaten das Kürzel. */
    public const OPENID = '.well-known/openid-configuration';

    /** Adresse des Hauptordners mit Schrägstrich am Ende. */
    public static function base(): string
    {
        $application = ApplicationHandler::getInstance()->getApplicationByID(1);
        $host = $application->domainName;
        $local = $host === 'localhost' || $host === '127.0.0.1' || \str_ends_with($host, '.localhost');
        // Hintergrundläufe haben keine Anfrage, aus der sich HTTPS ablesen ließe. Das Forum verlangt es ohnehin.
        $scheme = $local && isset($_SERVER['SERVER_PORT']) && !RouteHandler::secureConnection() ? 'http' : 'https';

        return $scheme . '://' . $host . $application->domainPath;
    }

    /** Adresse in der Schreibweise des Protokolls, etwa `navaria.example` oder `host.example/forum`. */
    public static function protocol(): string
    {
        MulinkHandler::loadLibrary();

        return \MuLink\Federation\Address::state(self::base());
    }

    /** Erster Teil der Seitenadresse. Betreiber können ihn in der Seitenverwaltung ändern. */
    public static function pageName(): string
    {
        return ControllerMap::getInstance()->lookup('wcf', 'Mulink', true);
    }

    /**
     * Vollständige Adresse zu einem Pfad im Forum.
     *
     * @param array<string, string|int> $params
     */
    public static function build(string $path, array $params = [], bool $alwaysIndex = false): string
    {
        $path = \implode('/', \array_map(
            static fn (string $part): string => \strtr(\rawurlencode($part), ['%40' => '@', '%7E' => '~']),
            \explode('/', $path)
        ));
        $rewrite = !$alwaysIndex && \defined('URL_OMIT_INDEX_PHP') && URL_OMIT_INDEX_PHP;
        $query = \http_build_query($params);

        return self::base() . ($rewrite ? '' : 'index.php?') . $path . ($query === '' ? '' : ($rewrite ? '?' : '&') . $query);
    }

    /**
     * Zerlegt die Anfrage in Pfad und Parameter. `$_GET` ist dafür ungeeignet: PHP ersetzt darin Punkte durch
     * Unterstriche, und das Forum ergänzt eigene Einträge.
     *
     * @return array{string, array<string, mixed>}
     */
    public static function parseQuery(): array
    {
        $raw = (string)($_SERVER['QUERY_STRING'] ?? '');
        // Manche Programme hängen Parameter mit einem zweiten Fragezeichen an.
        if (\str_starts_with($raw, self::API . '/') && \str_contains($raw, '?')) {
            $raw = (string)\preg_replace('/\?/', '&', $raw, 1);
        }
        $path = null;
        $rest = [];
        foreach (\explode('&', $raw) as $part) {
            $position = \strpos($part, '=');
            if ($path === null && $part !== '' && ($position === false || $position === \strlen($part) - 1)) {
                $path = \trim(\urldecode(\rtrim($part, '=')), '/');
            } elseif ($part !== '') {
                $rest[] = $part;
            }
        }
        \parse_str(\implode('&', $rest), $query);

        return [$path ?? '', $query];
    }
}
