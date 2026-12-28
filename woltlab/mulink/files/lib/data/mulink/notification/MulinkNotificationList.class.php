<?php

declare(strict_types=1);

namespace wcf\data\mulink\notification;

use wcf\data\DatabaseObjectList;

/**
 * @extends DatabaseObjectList<MulinkNotification>
 */
final class MulinkNotificationList extends DatabaseObjectList
{
    public $className = MulinkNotification::class;
}
