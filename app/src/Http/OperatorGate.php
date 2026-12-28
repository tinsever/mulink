<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

use MuLink\Standalone\Accounts\Account;
use MuLink\Standalone\Accounts\WebSession;
use MuLink\Standalone\App;
use MuLink\Support\UserError;

/**
 * Formular für Betreiber auf Seiten, die ohne Sitzung auskommen müssen: unterbrochene Aktualisierung und Umzug.
 */
final class OperatorGate
{
    public function __construct(private readonly App $app)
    {
    }

    public function isSubmitted(string $action): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['_betreiber'] ?? '') === $action;
    }

    public function verify(): Account
    {
        $text = static fn (string $key): string => \is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
        $account = $this->app->accounts()->authenticate($text('name'), $text('kennwort'), (string)($_SERVER['REMOTE_ADDR'] ?? ''), WebSession::device($this->app->config->isHttps(), \rtrim((string)\parse_url($this->app->config->url(), \PHP_URL_PATH), '/') . '/'));
        if (!$account->isOperator) {
            throw UserError::denied('Das dürfen nur Betreiber.');
        }
        if ($account->hasSecondFactor && !$this->app->accounts()->checkSecondFactor($account, $text('code'))) {
            throw new UserError('Der Code des zweiten Faktors stimmt nicht.');
        }

        return $account;
    }

    public function form(string $action, string $submit, string $extra = ''): string
    {
        return '<details class="mu-details"><summary>Für Betreiber</summary><div class="mu-details-body"><form method="post" class="mu-form"><input type="hidden" name="_betreiber" value="' . $action . '">'
            . '<div class="mu-field"><label for="g-name">Name oder E-Mail</label><input id="g-name" name="name" autocomplete="username" required></div>'
            . '<div class="mu-field"><label for="g-kennwort">Kennwort</label><input id="g-kennwort" type="password" name="kennwort" autocomplete="current-password" required></div>'
            . '<div class="mu-field"><label for="g-code">Code des zweiten Faktors <span class="mu-optional">falls eingerichtet</span></label><input id="g-code" name="code" inputmode="numeric" autocomplete="one-time-code"></div>'
            . $extra . '<div class="mu-form-buttons"><button type="submit" class="mu-button mu-primary">' . \htmlspecialchars($submit) . '</button></div></form></div></details>';
    }
}
