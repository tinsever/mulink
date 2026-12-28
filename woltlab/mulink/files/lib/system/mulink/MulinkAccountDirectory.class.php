<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Identity\AccountDirectory;
use wcf\data\user\User;
use wcf\system\cache\runtime\UserRuntimeCache;
use wcf\system\database\util\PreparedStatementConditionBuilder;
use wcf\system\WCF;

/**
 * Auskunft der Bibliothek über Forenkonten.
 */
final class MulinkAccountDirectory implements AccountDirectory
{
    /** Gesperrte und gelöschte Benutzer handeln auch nicht über ihre Anwendungen. */
    #[\Override]
    public function active(array $accountIds): array
    {
        $userIDs = \array_values(\array_filter(\array_map(\intval(...), $accountIds)));
        if ($userIDs === []) {
            return [];
        }
        // Immer frisch aus der Datenbank, denn im Hintergrundlauf kann eine Sperre gerade erst dazukommen.
        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('userID IN (?)', [$userIDs]);
        $conditions->add('banned = ?', [0]);
        $statement = WCF::getDB()->prepare("SELECT userID FROM wcf1_user {$conditions}");
        $statement->execute($conditions->getParameters());

        return \array_map(\strval(...), $statement->fetchList('userID'));
    }

    #[\Override]
    public function since(string $accountId): ?int
    {
        $user = UserRuntimeCache::getInstance()->getObject((int)$accountId);

        return $user instanceof User ? $user->registrationDate : null;
    }
}
