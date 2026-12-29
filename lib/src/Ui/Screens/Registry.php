<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Ui\Ui;

/** Meldet alle Seiten des Kerns an. Bei ähnlichen Wegen gewinnt die zuerst gemeldete Seite: `behoerden/aufbauen` steht vor `behoerden/{id}`. */
final class Registry
{
    private const SCREENS = [
        Start::class, AlertScreen::class, BulkScreen::class, CaseScreen::class, MailScreen::class, BulletinScreen::class, FeedScreen::class, NewsScreen::class, WorldScreen::class, AdministrationScreen::class,
        StateScreen::class, FirstStepsScreen::class, FigureScreen::class, CredentialScreen::class, LoginScreen::class,
        SystemScreen::class, SiteScreen::class, LimitScreen::class, NetworkScreen::class, ApiScreen::class, AiScreen::class, ToolScreen::class, AreaScreen::class, ExtentScreen::class, PortalScreen::class, HelpScreen::class,
    ];

    public static function register(Ui $ui): void
    {
        foreach (self::SCREENS as $class) {
            (new $class($ui->node()))->register($ui);
        }
    }
}
