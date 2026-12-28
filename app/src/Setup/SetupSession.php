<?php

declare(strict_types=1);

namespace MuLink\Standalone\Setup;

use MuLink\Standalone\Configuration;
use MuLink\Standalone\Paths;
use MuLink\Support\Codec;
use MuLink\Ui\Session;

/**
 * Stand der Einrichtung in `daten/einrichtung.php`. Die Datei gehört dem Browser, der die Einrichtung begonnen hat.
 * Ein anderer kann nur mit dem Einrichtungscode von vorn beginnen.
 */
final class SetupSession implements Session
{
    private const COOKIE = 'mulink_einrichtung';
    private const GUARD = "<?php\n\nif (!defined('MULINK')) {\n    http_response_code(404);\n    exit;\n}\n\nreturn ";

    /** @var array<string, mixed> */
    private array $data = [];

    private bool $owner = false;

    private bool $changed = false;

    private readonly string $file;

    public function __construct(Paths $paths, private readonly string $cookiePath, private readonly bool $secure)
    {
        $this->file = $paths->data('einrichtung.php');
        $data = \is_file($this->file) ? require $this->file : null;
        if (\is_array($data)) {
            $this->data = $data;
            $token = $_COOKIE[self::COOKIE] ?? '';
            $this->owner = \is_string($token) && $token !== '' && \hash_equals((string)$data['token'], \hash('sha256', $token));
        }
    }

    public function isClaimed(): bool
    {
        return $this->data !== [];
    }

    public function isOwner(): bool
    {
        return $this->owner;
    }

    /** Bindet die Einrichtung an diesen Browser. */
    public function claim(): void
    {
        $token = Codec::token();
        $this->data = ['token' => \hash('sha256', $token), 'csrf' => Codec::token(24), 'step' => 'start'];
        $this->owner = $this->changed = true;
        $this->cookie($token, 0);
        $this->save();
    }

    private function cookie(string $value, int $expires): void
    {
        \setcookie(self::COOKIE, $value, ['expires' => $expires, 'path' => $this->cookiePath, 'secure' => $this->secure, 'httponly' => true, 'samesite' => 'Strict']);
    }

    public function save(): void
    {
        if ($this->changed && $this->owner) {
            Configuration::write($this->file, self::GUARD . \var_export($this->data, true) . ";\n");
            $this->changed = false;
        }
    }

    /** Die Einrichtung ist fertig oder beginnt von vorn. */
    public function close(): void
    {
        $this->changed = false;
        $this->data = [];
        @\unlink($this->file);
        $this->cookie('', 1);
    }

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
        $this->changed = true;
    }

    public function csrfToken(): string
    {
        return (string)($this->data['csrf'] ?? '');
    }

    public function checkCsrf(string $token): bool
    {
        return $this->owner && $this->csrfToken() !== '' && \hash_equals($this->csrfToken(), $token);
    }

    public function csrfField(): string
    {
        return '_schluessel';
    }

    public function accountId(): ?string
    {
        return null;
    }

    public function accountName(): string
    {
        return '';
    }

    public function isOperator(): bool
    {
        return false;
    }

    public function isGameMaster(string $stateId): bool
    {
        return false;
    }

    public function mayCreateFigures(): bool
    {
        return false;
    }

    public function loginUrl(string $returnUrl): string
    {
        return $returnUrl;
    }

    public function namesOfAccounts(array $accountIds): array
    {
        return [];
    }

    public function findAccount(string $name): ?string
    {
        return null;
    }
}
