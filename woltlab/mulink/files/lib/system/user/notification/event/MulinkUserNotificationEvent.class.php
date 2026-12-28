<?php

declare(strict_types=1);

namespace wcf\system\user\notification\event;

use wcf\data\user\User;
use wcf\data\user\UserProfile;
use wcf\system\user\notification\object\MulinkUserNotificationObject;
use wcf\util\StringUtil;

/**
 * Stellt eine Mitteilung aus µLink dar. Alle Arten nutzen diese Klasse, jede Art ist einzeln abschaltbar.
 *
 * @method MulinkUserNotificationObject getUserNotificationObject()
 */
class MulinkUserNotificationEvent extends AbstractUserNotificationEvent
{
    private ?UserProfile $state = null;

    /** Mitteilungen kommen vom Staat, nicht von einem Konto des Forums. */
    #[\Override]
    public function getAuthor()
    {
        return $this->state ??= new UserProfile(new User(null, ['username' => $this->getUserNotificationObject()->getStateName()]));
    }

    #[\Override]
    public function getTitle(): string
    {
        return $this->getUserNotificationObject()->getTitle();
    }

    #[\Override]
    public function getMessage(): string
    {
        $object = $this->getUserNotificationObject();

        return '<strong>' . StringUtil::encodeHTML($object->title) . '</strong>'
            . ($object->body === '' ? '' : '<br>' . StringUtil::encodeHTML(StringUtil::truncate($object->body, 200)));
    }

    #[\Override]
    public function getEmailMessage($notificationType = 'instant')
    {
        $object = $this->getUserNotificationObject();

        return [
            'template' => 'email_notification_mulink',
            'application' => 'wcf',
            'variables' => ['mulinkNotification' => $object, 'notificationURL' => $this->getLink()],
        ];
    }

    #[\Override]
    public function getLink(): string
    {
        return $this->getUserNotificationObject()->getURL();
    }
}
