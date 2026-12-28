<?php

declare(strict_types=1);

namespace wcf\system\background\job;

use wcf\system\mulink\MulinkHandler;

/**
 * Versendet Nachrichten kurz nach einer Aktion. Wiederholungen übernimmt der Cronjob.
 */
final class MulinkBackgroundJob extends AbstractUniqueBackgroundJob
{
    #[\Override]
    public function perform()
    {
        MulinkHandler::getInstance()->run(10);
    }

    #[\Override]
    public function queueAgain(): bool
    {
        return false;
    }
}
