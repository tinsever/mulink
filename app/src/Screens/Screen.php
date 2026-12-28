<?php

declare(strict_types=1);

namespace MuLink\Standalone\Screens;

use MuLink\Standalone\Accounts\Account;
use MuLink\Standalone\Accounts\WebSession;
use MuLink\Standalone\App;
use MuLink\Support\UserError;
use MuLink\Ui\Context;
use MuLink\Ui\Ui;

abstract class Screen
{
    public function __construct(protected readonly App $app)
    {
    }

    abstract public function register(Ui $ui): void;

    protected function session(Context $c): WebSession
    {
        return $c->session instanceof WebSession ? $c->session : throw new \LogicException('Diese Seite braucht eine Sitzung der Anwendung.');
    }

    protected function account(Context $c): Account
    {
        return $this->session($c)->account() ?? throw UserError::denied('Bitte melde dich an.');
    }

    /** Merkt sich etwas, das genau einmal zu sehen sein soll. */
    protected function once(Context $c, string $key): mixed
    {
        $value = $c->session->get($key);
        $c->session->set($key, null);

        return $value;
    }

    protected function audit(Context $c, string $action, array $detail = []): void
    {
        $this->app->node()->audit()->add('', $c->session->accountId() ?? 'gast', $action, $detail);
    }
}
