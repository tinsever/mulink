<?php

declare(strict_types=1);

namespace wcf\system\cronjob;

use wcf\data\cronjob\Cronjob;
use wcf\system\mulink\MulinkHandler;

/**
 * Regelmäßiger Hintergrundlauf: Zustellung, Fristen, Module, tägliche Pflege.
 */
final class MulinkCronjob extends AbstractCronjob
{
    #[\Override]
    public function execute(Cronjob $cronjob)
    {
        parent::execute($cronjob);

        MulinkHandler::getInstance()->run(\max(5, \min(50, (int)MULINK_RUN_SECONDS)));
    }
}
