<?php

declare(strict_types=1);

namespace wcf\system\event\listener;

use wcf\system\mulink\MulinkApiRoute;
use wcf\system\mulink\MulinkPageRoute;
use wcf\system\request\RouteHandler;

/**
 * Meldet die Adressen von µLink an. Läuft bei jeder Anfrage und lädt deshalb nichts weiter.
 */
final class MulinkRouteListener implements IParameterizedEventListener
{
    /**
     * @param RouteHandler $eventObj
     */
    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        $eventObj->addRoute(new MulinkPageRoute());
        $eventObj->addRoute(new MulinkApiRoute());
    }
}
