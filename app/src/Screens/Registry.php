<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Standalone\App;

/** Meldet alle Seiten an, die nur die eigenständige Anwendung hat. */
final class Registry
{
    public static function register(App $app): void
    {
        foreach ([LoginScreens::class, OwnAccount::class, AccountAdministration::class, SettingsScreen::class, DesignScreen::class, BackupScreen::class, UpdateScreen::class, SelfTestScreen::class, WelcomeScreen::class] as $class) {
            (new $class($app))->register($app->node()->ui());
        }
    }
}
