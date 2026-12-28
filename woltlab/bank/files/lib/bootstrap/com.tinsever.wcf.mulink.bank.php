<?php

declare(strict_types=1);

use wcf\event\mulink\ModuleCollecting;
use wcf\system\event\EventHandler;

return static function (): void {
    EventHandler::getInstance()->register(ModuleCollecting::class, static function (ModuleCollecting $event): void {
        $event->register(WCF_DIR . 'lib/mulink-modules/com.tinsever.wcf.mulink.bank');
    });
};
