<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use wcf\data\mulink\notification\MulinkNotification;
use wcf\data\user\group\UserGroup;
use wcf\system\database\util\PreparedStatementConditionBuilder;
use wcf\system\SingletonFactory;
use wcf\system\user\notification\object\MulinkUserNotificationObject;
use wcf\system\user\notification\UserNotificationHandler;
use wcf\system\WCF;

/**
 * Verbindet die Mitteilungen der Bibliothek mit den Benachrichtigungen des Forums.
 */
final class MulinkNotifier extends SingletonFactory
{
    public const OBJECT_TYPE = 'com.tinsever.wcf.mulink.notification';

    /**
     * Stellt eine neue Mitteilung im Forum zu. Pakete können für ihre Art ein eigenes Ereignis zum selben Objekttyp
     * anmelden, alle übrigen Arten laufen unter „Weitere“.
     *
     * @param array<string, mixed> $row
     */
    public function deliver(array $row): void
    {
        $userID = (int)$row['account_id'];
        if ($userID === 0) {
            return;
        }
        $handler = UserNotificationHandler::getInstance();
        $handler->fireEvent(
            $handler->getEvent(self::OBJECT_TYPE, (string)$row['kind']) === null ? 'other' : (string)$row['kind'],
            self::OBJECT_TYPE,
            new MulinkUserNotificationObject(new MulinkNotification(null, $row)),
            [$userID]
        );
    }

    /**
     * Konten, die µLink verwalten dürfen.
     *
     * @return list<string>
     */
    public function operators(): array
    {
        return $this->accountsWith('admin.mulink.canManage');
    }

    /**
     * Konten der Spielleitung. Das Recht gilt im Forum für alle Staaten.
     *
     * @return list<string>
     */
    public function gameMasters(): array
    {
        return $this->accountsWith('mod.mulink.canManageState');
    }

    /** @return list<string> */
    private function accountsWith(string $permission): array
    {
        $groupIDs = [];
        foreach (UserGroup::getAllGroups() as $group) {
            if ($group->getGroupOption($permission) > 0 && $group->groupType != UserGroup::GUESTS) {
                $groupIDs[] = $group->groupID;
            }
        }
        if ($groupIDs === []) {
            return [];
        }
        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('user_to_group.groupID IN (?)', [$groupIDs]);
        $conditions->add('user_table.banned = ?', [0]);
        $statement = WCF::getDB()->prepare("
            SELECT DISTINCT user_table.userID
            FROM            wcf1_user_to_group user_to_group
            INNER JOIN      wcf1_user user_table
            ON              user_table.userID = user_to_group.userID
            {$conditions}
            ORDER BY        user_table.userID", 200);
        $statement->execute($conditions->getParameters());

        return \array_map(\strval(...), $statement->fetchList('userID'));
    }

    /** Gleicht den Lesestand auf eigenen Seiten in beide Richtungen ab. */
    public function synchronize(int $userID): void
    {
        $statement = WCF::getDB()->prepare('
            SELECT      notification.id, event.eventName, notification.read_at, user_notification.confirmTime
            FROM        wcf1_user_notification user_notification
            INNER JOIN  wcf1_user_notification_event event
            ON          event.eventID = user_notification.eventID
            INNER JOIN  wcf1_object_type object_type
            ON          object_type.objectTypeID = event.objectTypeID
            INNER JOIN  wcf1_mulink_notification notification
            ON          notification.id = user_notification.objectID
            WHERE       user_notification.userID = ?
                    AND object_type.objectType = ?
                    AND notification.account_id = ?
                    AND (
                            (user_notification.confirmTime = ? AND notification.read_at IS NOT NULL)
                        OR  (user_notification.confirmTime > ? AND notification.read_at IS NULL)
                    )');
        $statement->execute([$userID, self::OBJECT_TYPE, (string)$userID, 0, 0]);
        $confirm = [];
        $read = [];
        while ($row = $statement->fetchArray()) {
            if ($row['read_at'] !== null) {
                $confirm[$row['eventName']][] = $row['id'];
            } else {
                $read[] = $row['id'];
            }
        }
        foreach ($confirm as $eventName => $ids) {
            UserNotificationHandler::getInstance()->markAsConfirmed($eventName, self::OBJECT_TYPE, [$userID], $ids);
        }
        if ($read !== []) {
            $conditions = new PreparedStatementConditionBuilder();
            $conditions->add('id IN (?)', [$read]);
            WCF::getDB()->prepare("UPDATE wcf1_mulink_notification SET read_at = ? {$conditions}")->execute([TIME_NOW, ...$conditions->getParameters()]);
        }
    }
}
