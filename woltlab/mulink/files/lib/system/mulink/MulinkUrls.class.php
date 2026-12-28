<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Federation\State;
use MuLink\Urls;

/**
 * Adressen der Endpunkte und Seiten.
 */
final class MulinkUrls implements Urls
{
    /**
     * Endpunkte stehen im signierten Profil und sind bei Partnern gespeichert. Sie laufen deshalb immer über
     * `index.php`, damit sie gültig bleiben, wenn jemand freundliche Adressen ein- oder ausschaltet.
     */
    #[\Override]
    public function endpoint(string $name, State $state): string
    {
        return $name === 'authorize'
            ? MulinkAddress::build(MulinkAddress::PAGE . $this->state($state) . '/anmeldung/freigabe/', alwaysIndex: true)
            : MulinkAddress::build(MulinkAddress::API . '/' . $state->handle . '/' . $name, alwaysIndex: true);
    }

    #[\Override]
    public function page(string $route, State $state, array $params = []): string
    {
        [$route, $anchor] = \array_pad(\explode('#', $route, 2), 2, '');
        [$route, $query] = \array_pad(\explode('?', $route, 2), 2, '');
        \parse_str($query, $given);
        $params += \array_filter($given, \is_string(...));
        // Manche Seiten geben ihre Wege schon kodiert an, manche nicht.
        $route = \rawurldecode(\trim($route, '/'));

        return MulinkAddress::build(
            MulinkAddress::pageName() . $this->state($state) . '/' . ($route === '' ? '' : $route . '/'),
            $params
        ) . ($anchor === '' ? '' : '#' . \rawurlencode($anchor));
    }

    private function state(State $state): string
    {
        return $state->isDefault ? '' : '/~' . $state->handle;
    }
}
