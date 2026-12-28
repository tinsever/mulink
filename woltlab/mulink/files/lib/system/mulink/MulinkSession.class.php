<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Node;
use MuLink\Ui\Session;
use wcf\data\user\User;
use wcf\form\LoginForm;
use wcf\system\cache\runtime\UserRuntimeCache;
use wcf\system\request\LinkHandler;
use wcf\system\WCF;

/**
 * Das angemeldete Forenkonto mit seinen Rechten.
 */
final class MulinkSession implements Session
{
    private const PREFIX = 'mulink:';

    public function __construct(private readonly Node $node)
    {
    }

    #[\Override]
    public function accountId(): ?string
    {
        return WCF::getUser()->userID ? (string)WCF::getUser()->userID : null;
    }

    #[\Override]
    public function accountName(): string
    {
        return WCF::getUser()->userID ? WCF::getUser()->username : '';
    }

    #[\Override]
    public function isOperator(): bool
    {
        return (bool)WCF::getSession()->getPermission('admin.mulink.canManage');
    }

    #[\Override]
    public function isGameMaster(string $stateId): bool
    {
        return (bool)WCF::getSession()->getPermission('mod.mulink.canManageState');
    }

    #[\Override]
    public function mayCreateFigures(): bool
    {
        if ($this->accountId() === null || !WCF::getSession()->getPermission('user.mulink.canCreateFigure')) {
            return false;
        }
        $limit = (int)WCF::getSession()->getPermission('user.mulink.maxFigures');

        return $limit === -1 || $limit > (int)$this->node->db->value(
            "SELECT COUNT(*) FROM {controller} c JOIN {entity} e ON e.id = c.entity_id WHERE c.account_id = ? AND e.status = 'active' AND e.kind IN ('person', 'player')",
            [$this->accountId()]
        );
    }

    #[\Override]
    public function csrfToken(): string
    {
        return WCF::getSession()->getSecurityToken();
    }

    #[\Override]
    public function checkCsrf(string $token): bool
    {
        return WCF::getSession()->checkSecurityToken($token);
    }

    #[\Override]
    public function get(string $key): mixed
    {
        return WCF::getSession()->getVar(self::PREFIX . $key);
    }

    #[\Override]
    public function set(string $key, mixed $value): void
    {
        if ($value === null) {
            WCF::getSession()->unregister(self::PREFIX . $key);
        } else {
            WCF::getSession()->register(self::PREFIX . $key, $value);
        }
    }

    #[\Override]
    public function csrfField(): string
    {
        return 't';
    }

    #[\Override]
    public function loginUrl(string $returnUrl): string
    {
        return LinkHandler::getInstance()->getControllerLink(LoginForm::class, [], \http_build_query(['url' => $returnUrl]));
    }

    #[\Override]
    public function namesOfAccounts(array $accountIds): array
    {
        $userIDs = \array_values(\array_unique(\array_filter(\array_map(\intval(...), $accountIds))));
        $names = [];
        foreach ($userIDs === [] ? [] : UserRuntimeCache::getInstance()->getObjects($userIDs) as $userID => $user) {
            if ($user !== null) {
                $names[(string)$userID] = $user->username;
            }
        }

        return $names;
    }

    #[\Override]
    public function findAccount(string $name): ?string
    {
        $user = User::getUserByUsername(\trim($name));

        return $user->userID ? (string)$user->userID : null;
    }
}
