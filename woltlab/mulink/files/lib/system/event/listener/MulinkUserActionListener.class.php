<?php

declare(strict_types=1);

namespace wcf\system\event\listener;

use wcf\data\user\UserAction;
use wcf\system\mulink\MulinkAccounts;

/**
 * Löst Figuren von gelöschten Konten. Umbenennen braucht nichts, weil die Zuordnung an der Nummer des Kontos hängt.
 */
final class MulinkUserActionListener implements IParameterizedEventListener
{
    /**
     * @param UserAction $eventObj
     */
    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        if ($eventObj->getActionName() === 'delete') {
            MulinkAccounts::detach(\array_map(\intval(...), \array_values($eventObj->getObjectIDs())));
        }
    }
}
