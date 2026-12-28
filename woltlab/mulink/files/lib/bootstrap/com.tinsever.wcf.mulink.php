<?php

declare(strict_types=1);

use wcf\acp\page\MulinkOverviewPage;
use wcf\acp\page\MulinkSelfTestPage;
use wcf\event\acp\menu\item\ItemCollecting;
use wcf\event\package\PackageUninstallationStarted;
use wcf\system\background\job\MulinkBackgroundJob;
use wcf\system\event\EventHandler;
use wcf\system\menu\acp\AcpMenuItem;
use wcf\system\mulink\MulinkHandler;
use wcf\system\mulink\MulinkSecret;
use wcf\system\mulink\MulinkWellKnown;
use wcf\system\request\LinkHandler;
use wcf\system\WCF;

return static function (): void {
    EventHandler::getInstance()->register(ItemCollecting::class, static function (ItemCollecting $event): void {
        if (!WCF::getSession()->getPermission('admin.mulink.canManage')) {
            return;
        }
        $event->register(new AcpMenuItem('wcf.acp.menu.link.mulink', parentMenuItem: 'wcf.acp.menu.link.application'));
        foreach (['overview' => MulinkOverviewPage::class, 'selfTest' => MulinkSelfTestPage::class] as $name => $controller) {
            $event->register(new AcpMenuItem(
                'wcf.acp.menu.link.mulink.' . $name,
                parentMenuItem: 'wcf.acp.menu.link.mulink',
                link: LinkHandler::getInstance()->getControllerLink($controller),
            ));
        }
    });

    EventHandler::getInstance()->register(PackageUninstallationStarted::class, static function (PackageUninstallationStarted $event): void {
        // Diese Dateien sind im Betrieb entstanden, die Paketverwaltung kennt sie nicht.
        if ($event->package->package === MulinkHandler::PACKAGE) {
            MulinkWellKnown::delete();
            MulinkSecret::delete();
            WCF::getDB()->prepare('DELETE FROM wcf1_background_job WHERE identifier = ?')->execute([MulinkBackgroundJob::class]);
        }
    });
};
