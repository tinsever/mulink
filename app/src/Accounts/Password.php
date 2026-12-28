<?php

declare(strict_types=1);

namespace MuLink\Standalone\Accounts;

use MuLink\Standalone\App;
use MuLink\Ui\AccountPassword;

/** Die Kennwortabfrage der Bibliothek für die Konten dieser Anwendung. */
final class Password implements AccountPassword
{
    public function __construct(private readonly App $app)
    {
    }

    public function has(string $accountId): bool
    {
        return true;
    }

    public function check(string $accountId, string $password): void
    {
        $accounts = $this->app->accounts();
        $accounts->confirm($accounts->get($accountId), $password);
    }
}
