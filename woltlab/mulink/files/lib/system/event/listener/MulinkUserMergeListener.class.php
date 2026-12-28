<?php

declare(strict_types=1);

namespace wcf\system\event\listener;

/**
 * Überträgt Figuren und Mitteilungen beim Zusammenführen von Konten.
 */
final class MulinkUserMergeListener extends AbstractUserMergeListener
{
    protected $databaseTables = [
        ['name' => 'wcf{WCF_N}_mulink_controller', 'userID' => 'account_id', 'username' => null, 'ignore' => true],
        ['name' => 'wcf{WCF_N}_mulink_notification', 'userID' => 'account_id', 'username' => null],
        ['name' => 'wcf{WCF_N}_mulink_preference', 'userID' => 'account_id', 'username' => null, 'ignore' => true],
        ['name' => 'wcf{WCF_N}_mulink_audit', 'userID' => 'account_id', 'username' => null],
    ];
}
