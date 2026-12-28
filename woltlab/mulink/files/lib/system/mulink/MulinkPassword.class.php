<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Support\UserError;
use MuLink\Ui\AccountPassword;
use wcf\data\user\User;

/**
 * Fragt nach dem Kennwort des Forenkontos. Das Forum verlangt es von selbst nur in der Administration.
 */
final class MulinkPassword implements AccountPassword
{
    #[\Override]
    public function has(string $accountId): bool
    {
        // Wer sich über einen anderen Dienst anmeldet, hat im Forum kein Kennwort. Das Forum fragt dort ebenfalls nicht.
        return !(new User((int)$accountId))->authData;
    }

    #[\Override]
    public function check(string $accountId, string $password): void
    {
        $user = new User((int)$accountId);
        if ($user->userID && $user->authData) {
            return;
        }
        $limiter = MulinkHandler::getInstance()->node()->limiter();
        $bucket = 'confirm:' . $accountId;
        if (!$limiter->allow($bucket, 8, 900)) {
            throw new UserError('Zu viele Versuche. Bitte warte 15 Minuten.', 'current', 429);
        }
        if (!$user->userID || !$user->checkPassword($password)) {
            throw new UserError('Das Kennwort deines Kontos stimmt nicht.', 'current');
        }
        $limiter->clear($bucket);
    }
}
