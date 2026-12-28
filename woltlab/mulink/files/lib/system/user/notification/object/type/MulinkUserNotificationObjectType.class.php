<?php

declare(strict_types=1);

namespace wcf\system\user\notification\object\type;

use wcf\data\mulink\notification\MulinkNotification;
use wcf\data\mulink\notification\MulinkNotificationList;
use wcf\system\user\notification\object\MulinkUserNotificationObject;

final class MulinkUserNotificationObjectType extends AbstractUserNotificationObjectType
{
    protected static $decoratorClassName = MulinkUserNotificationObject::class;

    protected static $objectClassName = MulinkNotification::class;

    protected static $objectListClassName = MulinkNotificationList::class;
}
