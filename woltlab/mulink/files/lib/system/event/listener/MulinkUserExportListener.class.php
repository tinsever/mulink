<?php

declare(strict_types=1);

namespace wcf\system\event\listener;

use wcf\acp\action\UserExportGdprAction;
use wcf\system\mulink\MulinkAccounts;
use wcf\system\mulink\MulinkHandler;

/**
 * Ergänzt die Datenauskunft um Figuren und Mitteilungen des Kontos.
 */
final class MulinkUserExportListener implements IParameterizedEventListener
{
    /**
     * @param UserExportGdprAction $eventObj
     */
    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        $eventObj->data[MulinkHandler::PACKAGE] = MulinkAccounts::report($eventObj->user->getDecoratedObject());
    }
}
