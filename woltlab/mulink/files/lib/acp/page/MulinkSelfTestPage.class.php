<?php

declare(strict_types=1);

namespace wcf\acp\page;

use wcf\page\AbstractPage;
use wcf\system\mulink\MulinkHandler;
use wcf\system\mulink\MulinkSelfTest;
use wcf\system\mulink\MulinkWellKnown;
use wcf\system\request\LinkHandler;
use wcf\system\WCF;
use wcf\util\HeaderUtil;

/**
 * Selbsttest mit Hilfe für den Fall, dass die Datei für andere Staaten von Hand angelegt werden muss.
 */
final class MulinkSelfTestPage extends AbstractPage
{
    public $activeMenuItem = 'wcf.acp.menu.link.mulink.selfTest';

    public $neededPermissions = ['admin.mulink.canManage'];

    #[\Override]
    public function readParameters()
    {
        parent::readParameters();

        if (!MulinkHandler::getInstance()->isReady()) {
            HeaderUtil::redirect(LinkHandler::getInstance()->getControllerLink(MulinkOverviewPage::class));

            exit;
        }
    }

    #[\Override]
    public function assignVariables()
    {
        parent::assignVariables();

        $node = MulinkHandler::getInstance()->node();
        $state = $node->states()->default();
        \assert($state !== null);
        $results = (new MulinkSelfTest($node, $state))->run();
        $path = MulinkWellKnown::forumPath();
        $current = MulinkWellKnown::isCurrent($node);
        $problems = \array_column(\array_filter($results, static fn (array $r): bool => $r['tone'] !== MulinkSelfTest::OK), 'check');
        WCF::getTPL()->assign([
            'results' => $results,
            'problems' => \count($problems),
            'fileCurrent' => $current,
            // Regeln und Dateiinhalt braucht nur, wessen Datei nicht von selbst funktioniert.
            'fileFine' => $current && !\in_array('wellKnown', $problems, true),
            'filePath' => MulinkWellKnown::file(),
            'fileContent' => MulinkWellKnown::content($node),
            'fileUrl' => MulinkWellKnown::url(),
            'forumPath' => $path,
            'inSubfolder' => $path !== '/',
        ]);
    }
}
