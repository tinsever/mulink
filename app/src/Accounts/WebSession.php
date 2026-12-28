<?php

declare(strict_types=1);

namespace MuLink\Standalone\Accounts;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Standalone\Http\Addresses;
use MuLink\Standalone\Options;
use MuLink\Support\Codec;
use MuLink\Ui\Session;

/**
 * Anmeldung im Browser. Der Server speichert nur den Hash der Kennung. Gäste bekommen erst dann eine Sitzung, wenn
 * ein Formular oder ein Hinweis sie braucht.
 */
final class WebSession implements Session
{
    private const GUEST = 7200;

    /** So viele Sitzungen legt ein Anschluss ohne Anmeldung in zehn Minuten an. */
    private const GUESTS = 120;

    private const SHORT = 43200;
    private const LONG = 5184000;

    private ?string $id = null;

    private ?string $token = null;

    /** @var array<string, mixed>|null */
    private ?array $row = null;

    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array<string, mixed> */
    private array $changed = [];

    private ?Account $account = null;

    private bool $sendCookie = false;

    /** Neue Kennung des Geräts, die noch ins Cookie muss */
    private ?string $device = null;

    private ?State $state = null;

    public function __construct(private readonly Node $node, private readonly Accounts $accounts, private readonly Options $options, private readonly Addresses $addresses, private readonly string $cookiePath, private readonly bool $secure)
    {
        $token = $_COOKIE[$this->cookieName()] ?? '';
        if (\is_string($token) && \preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1) {
            $this->load(\hash('sha256', $token), $token);
            // Ohne Eintrag in der Datenbank dient die Kennung nur noch dazu, Formulare von Gästen zu prüfen.
            $this->token ??= $token;
        }
    }

    public function useState(State $state): void
    {
        $this->state = $state;
    }

    private function cookieName(): string
    {
        // Browser nehmen Cookies mit diesen Vorsätzen nur über HTTPS an.
        return $this->secure ? ($this->cookiePath === '/' ? '__Host-mulink' : '__Secure-mulink') : 'mulink';
    }

    private function load(string $id, string $token): void
    {
        $now = $this->node->clock->now();
        $row = $this->node->db->one('SELECT * FROM {user_session} WHERE id = ? AND expires_at > ?', [$id, $now]);
        if ($row === null) {
            return;
        }
        if ($row['user_id'] !== null) {
            $account = $this->accounts->find($row['user_id']);
            if ($account === null || !$account->isActive()) {
                $this->node->db->delete('user_session', ['id' => $id]);

                return;
            }
            $this->account = $account;
            if ((int)$row['seen_at'] < $now - 300) {
                $this->node->db->update('user_session', ['seen_at' => $now, 'expires_at' => $now + ($row['long'] ? self::LONG : self::SHORT)], ['id' => $id]);
                $this->sendCookie = (bool)$row['long'];
            }
        }
        $this->id = $id;
        $this->token = $token;
        $this->row = $row;
        $this->data = Codec::stored($row['data']);
    }

    /** @param array<string, mixed> $data */
    private function start(?string $accountId, bool $long, array $data = []): void
    {
        $token = $accountId === null && $this->token !== null ? $this->token : Codec::token();
        $now = $this->node->clock->now();
        $this->id = \hash('sha256', $token);
        $this->token = $token;
        $this->data = $data;
        $this->changed = [];
        $this->row = [
            'id' => $this->id, 'user_id' => $accountId, 'csrf' => $accountId === null ? self::guestKey($token) : Codec::token(24), 'data' => $data === [] ? '{}' : $data, 'agent' => \mb_substr(self::browser((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 100), 'long' => $long,
            'created_at' => $now, 'seen_at' => $now, 'expires_at' => $now + ($accountId === null ? self::GUEST : ($long ? self::LONG : self::SHORT)),
        ];
        $this->node->db->insert('user_session', $this->row);
        $this->sendCookie = true;
    }

    /** Meldet ein Konto an. Die Kennung wechselt dabei immer. */
    public function logIn(Account $account, bool $long = false): void
    {
        if ($this->id !== null) {
            $this->node->db->delete('user_session', ['id' => $this->id]);
        }
        $this->start($account->id, $long);
        $this->account = $account;
        $this->accounts->loggedIn($account);
        $this->rememberDevice($account);
    }

    /** Auf diesem Gerät darf sich das Konto auch dann anmelden, wenn Fremde gerade sein Kennwort raten. */
    public function rememberDevice(Account $account): void
    {
        $this->device = $this->accounts->rememberDevice($account->id, $this->device ?? self::device($this->secure, $this->cookiePath));
    }

    /** Kennung des Geräts aus dem Cookie. Sie meldet niemanden an. */
    public static function device(bool $secure, string $cookiePath): ?string
    {
        $token = $_COOKIE[self::deviceCookie($secure, $cookiePath)] ?? null;

        return \is_string($token) && \preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1 ? $token : null;
    }

    private static function deviceCookie(bool $secure, string $cookiePath): string
    {
        return ($secure ? ($cookiePath === '/' ? '__Host-' : '__Secure-') : '') . 'mulink-geraet';
    }

    public function logOut(): void
    {
        if ($this->id !== null) {
            $this->node->db->delete('user_session', ['id' => $this->id]);
        }
        $this->id = $this->token = $this->account = null;
        $this->row = null;
        $this->data = $this->changed = [];
        $this->sendCookie = true;
    }

    public function sessionId(): ?string
    {
        return $this->id;
    }

    public function account(): ?Account
    {
        return $this->account;
    }

    public function accountId(): ?string
    {
        return $this->account?->id;
    }

    public function accountName(): string
    {
        return $this->account->name ?? 'Gast';
    }

    public function isOperator(): bool
    {
        return $this->account->isOperator ?? false;
    }

    public function isGameMaster(string $stateId): bool
    {
        return $this->account !== null && ($this->account->isOperator || \in_array($stateId, $this->account->gameMasterOf, true));
    }

    public function mayCreateFigures(): bool
    {
        return $this->account !== null && ((bool)$this->options->get('figures') || $this->account->isOperator || $this->account->gameMasterOf !== []);
    }

    public function csrfToken(): string
    {
        if ($this->row !== null) {
            return (string)$this->row['csrf'];
        }
        if ($this->token === null) {
            $this->token = Codec::token();
            $this->sendCookie = true;
        }

        return self::guestKey($this->token);
    }

    /**
     * Sicherheitsschlüssel für Formulare von Gästen. Er folgt aus der Kennung im Cookie, die keine fremde Website lesen
     * kann. So legt das bloße Ansehen einer Seite mit Formular nichts in der Datenbank ab.
     */
    private static function guestKey(string $token): string
    {
        return Codec::b64(\hash_hmac('sha256', 'formular', $token, true));
    }

    public function checkCsrf(string $token): bool
    {
        $key = $this->row !== null ? (string)$this->row['csrf'] : ($this->token === null ? '' : self::guestKey($this->token));

        return $key !== '' && \hash_equals($key, $token);
    }

    public function csrfField(): string
    {
        return '_schluessel';
    }

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        if (($this->data[$key] ?? null) === $value) {
            return;
        }
        $this->data[$key] = $value;
        $this->changed[$key] = $value;
    }

    /** Schreibt nur geänderte Werte, damit zwei gleichzeitige Anfragen einander nichts überschreiben. */
    public function save(): void
    {
        if ($this->changed === []) {
            return;
        }
        if ($this->id === null) {
            if (!$this->node->limiter()->allowFrom('guests', (string)($_SERVER['REMOTE_ADDR'] ?? ''), self::GUESTS, 600)) {
                // Der Gast sieht die Seite trotzdem. Nur einen Hinweis merkt sich der Server dann nicht.
                $this->changed = [];

                return;
            }
            $this->start(null, false, \array_filter($this->data, static fn (mixed $v): bool => $v !== null));

            return;
        }
        $changed = $this->changed;
        $this->changed = [];
        $this->node->db->transaction(function () use ($changed): void {
            $this->node->db->lock('session:' . \substr((string)$this->id, 0, 40));
            $stored = Codec::stored($this->node->db->value('SELECT data FROM {user_session} WHERE id = ?', [$this->id]) ?? '{}');
            $data = \array_filter($changed + $stored, static fn (mixed $v): bool => $v !== null);
            $this->node->db->update('user_session', ['data' => $data === [] ? '{}' : $data], ['id' => $this->id]);
        });
    }

    public function sendCookie(): void
    {
        if ($this->device !== null) {
            \setcookie(self::deviceCookie($this->secure, $this->cookiePath), $this->device, ['expires' => \time() + 15552000, 'path' => $this->cookiePath, 'secure' => $this->secure, 'httponly' => true, 'samesite' => 'Lax']);
            $this->device = null;
        }
        if (!$this->sendCookie) {
            return;
        }
        $this->sendCookie = false;
        \setcookie($this->cookieName(), $this->token ?? '', [
            'expires' => $this->token === null ? 1 : (($this->row['long'] ?? false) ? \time() + self::LONG : 0), 'path' => $this->cookiePath, 'secure' => $this->secure, 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }

    public function loginUrl(string $returnUrl): string
    {
        $state = $this->state ?? $this->node->states()->default() ?? throw new \LogicException('Es gibt noch keinen Staat.');
        $back = $this->relative($returnUrl);

        return $this->addresses->page('anmelden', $state, $back === '' ? [] : ['zurueck' => $back]);
    }

    /** Kürzt eine eigene Adresse auf den Teil hinter der Basis. Fremde Adressen ergeben einen leeren Text. */
    public function relative(string $url): string
    {
        $base = $this->addresses->base() . '/';

        return \str_starts_with($url, $base) ? \substr($url, \strlen($base)) : '';
    }

    /** Baut aus `relative()` wieder eine Adresse. Das Ergebnis bleibt immer innerhalb der Anwendung. */
    public function returnUrl(string $relative, State $state): string
    {
        return $relative === '' || \preg_match('#^[A-Za-z0-9~._\-][^\s\\\\<>"\']*$#', $relative) !== 1 || \preg_match('#^[a-z][a-z0-9+.-]*:#i', $relative) === 1
            ? $this->addresses->page('', $state) : $this->addresses->base() . '/' . $relative;
    }

    public function namesOfAccounts(array $accountIds): array
    {
        return $this->accounts->names($accountIds);
    }

    public function findAccount(string $name): ?string
    {
        return $this->accounts->byLogin($name)?->id;
    }

    /** Verständlicher Name des Geräts statt der langen Browserkennung. */
    public static function browser(string $agent): string
    {
        $browser = 'Unbekannter Browser';
        foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'Vivaldi' => 'Vivaldi', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari', 'curl' => 'curl'] as $mark => $name) {
            if (\str_contains($agent, $mark)) {
                $browser = $name;
                break;
            }
        }
        foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'Mac', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux'] as $mark => $name) {
            if (\str_contains($agent, $mark)) {
                return $browser . ' auf ' . $name;
            }
        }

        return $browser;
    }
}
