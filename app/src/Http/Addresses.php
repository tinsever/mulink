<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

use MuLink\Federation\State;
use MuLink\Http\Url;
use MuLink\Urls;

/**
 * Baut die Adressen der Anwendung. Endpunkte laufen immer über index.php, damit sie auch ohne Umschreiben gelten und
 * sich im signierten Profil nicht ändern.
 */
final class Addresses implements Urls
{
    /** Erste Wegstücke eigener Seiten. Heißt ein weiterer Staat ebenso, steht vor seinem Kürzel eine Tilde. */
    public const RESERVED = [
        'abmelden', 'abstimmungen', 'adressbuch', 'aemter', 'anmelden', 'anmeldung', 'anwendungen', 'api', 'assets', 'auftraege', 'ausweise', 'automatik', 'automatisierung', 'bank', 'banken', 'behoerden', 'belege', 'bestaetigen', 'bestellungen', 'bin', 'boerse',
        'cron.php', 'darstellung', 'daten', 'datei', 'dateien', 'datenschutz', 'depot', 'dienste', 'diplomatie', 'dokumente', 'einladung', 'einrichten', 'einrichtung', 'einstellungen', 'entwicklung', 'ereignisse', 'figur-wechseln', 'figuren', 'firmen', 'flughafen', 'fluege', 'gast', 'geld', 'gesetze',
        'gesetzblatt', 'handel', 'hilfe', 'impressum', 'index.php', 'institutionen', 'kennwort', 'konten', 'konto', 'laender', 'lager', 'lagebericht', 'leistungen', 'lib', 'markt', 'meldungen', 'mitteilungen', 'module', 'module-daten', 'nachrichten', 'nachweise', 'neu', 'notzugang', 'partner',
        'post', 'profil', 'pruefen', 'rechnungen', 'register', 'registrieren', 'seiten', 'sicherung', 'sicherungen', 'src', 'staat', 'staaten', 'staatenwahl', 'statistik', 'suche', 'technik', 'unternehmen', 'vendor', 'verbindungen', 'vertraege', 'verwaltung', 'verzeichnis', 'visa', 'vollmachten', 'vorgaenge', 'waren', 'wartung', 'wirtschaft', 'wisim', 'zoll',
    ];

    public function __construct(private readonly string $base, private readonly bool $rewrite)
    {
    }

    public function base(): string
    {
        return $this->base;
    }

    public function endpoint(string $name, State $state): string
    {
        return $name === 'authorize' ? $this->page('anmeldung/freigabe', $state) : $this->base . '/index.php?x=' . \rawurlencode($name) . '&s=' . \rawurlencode($state->handle);
    }

    public function page(string $route, State $state, array $params = []): string
    {
        [$route, $fragment] = \array_pad(\explode('#', $route, 2), 2, null);
        [$route, $query] = \array_pad(\explode('?', $route, 2), 2, null);
        if ($query !== null) {
            \parse_str($query, $given);
            $params += \array_filter($given, \is_string(...));
        }
        $prefix = $state->isDefault ? '' : (\in_array($state->handle, self::RESERVED, true) ? '~' : '') . $state->handle;
        // Manche Seiten geben ihre Wege schon kodiert an, manche nicht.
        $path = \implode('/', \array_map(static fn (string $p): string => \rawurlencode(\rawurldecode($p)), \array_filter([$prefix, ...\explode('/', $route)], static fn (string $p): bool => $p !== '')));
        $path = \str_replace(['%7E', '%40', '%3A'], ['~', '@', ':'], $path);
        $url = $path === '' ? $this->base . '/' : ($this->rewrite ? $this->base . '/' . $path : $this->base . '/index.php?r=' . $path);

        return Url::with($url, $params) . ($fragment === null ? '' : '#' . $fragment);
    }

    public function asset(string $file, string $version): string
    {
        return $this->base . '/assets/' . $file . '?v=' . $version;
    }

    /**
     * Zerlegt einen Weg in Staat und Seite.
     *
     * @param array<string, State> $states
     * @return array{?State, string}
     */
    public static function resolve(string $path, array $states): array
    {
        $default = null;
        foreach ($states as $state) {
            if ($state->isDefault) {
                $default = $state;
            }
        }
        $default ??= \array_values($states)[0] ?? null;
        [$first, $rest] = \array_pad(\explode('/', $path, 2), 2, '');
        $explicit = \str_starts_with($first, '~');
        $handle = $explicit ? \substr($first, 1) : $first;
        foreach ($states as $state) {
            if ($state->handle === $handle && ($explicit || (!$state->isDefault && !\in_array($handle, self::RESERVED, true)))) {
                return [$state, $rest];
            }
        }

        return [$default, $path];
    }
}
