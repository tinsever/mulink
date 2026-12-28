<?php

declare(strict_types=1);

namespace MuLink\Standalone\Accounts;

use MuLink\Identity\AccountDirectory;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\Limiter;
use MuLink\Support\UserError;

/**
 * Konten der Betreiber und Spieler.
 */
final class Accounts implements AccountDirectory
{
    /** @var array<string, Account|null> */
    private array $cache = [];

    public function __construct(private readonly Node $node)
    {
    }

    /** @param array<string, mixed> $row */
    private function account(array $row): Account
    {
        return $this->cache[$row['id']] = new Account(
            $row['id'], $row['name'], $row['email'], (bool)$row['operator'], $row['status'], (string)$row['note'], $row['password'] !== '', ($row['totp'] ?? '') !== '',
            \count(Codec::stored($row['recovery'] ?? '[]')), (bool)$row['notify'], \array_column($this->node->db->all('SELECT state_id FROM {user_role} WHERE user_id = ? ORDER BY state_id', [$row['id']]), 'state_id'),
            (int)$row['created_at'], $row['last_login_at'] === null ? null : (int)$row['last_login_at']
        );
    }

    public function find(string $id): ?Account
    {
        if (!\array_key_exists($id, $this->cache)) {
            $row = $this->row($id);
            $this->cache[$id] = $row === null ? null : $this->account($row);
        }

        return $this->cache[$id];
    }

    public function get(string $id): Account
    {
        return $this->find($id) ?? throw UserError::notFound('Das Konto');
    }

    /** @return array<string, mixed>|null */
    private function row(string $id): ?array
    {
        return $this->node->db->one('SELECT * FROM {user} WHERE id = ?', [$id]);
    }

    /**
     * @param list<string> $ids
     * @return array<string, string>
     */
    public function names(array $ids): array
    {
        $ids = \array_values(\array_unique($ids));

        return $ids === [] ? [] : \array_column($this->node->db->all('SELECT id, name FROM {user} WHERE id IN (' . \implode(',', \array_fill(0, \count($ids), '?')) . ')', $ids), 'name', 'id');
    }

    /** Sucht über Name oder E-Mail-Adresse. */
    public function byLogin(string $login): ?Account
    {
        $key = self::key($login);
        if ($key === '') {
            return null;
        }
        $column = \str_contains($key, '@') ? 'email_key' : 'name_key';
        $row = $this->node->db->one("SELECT * FROM {user} WHERE {$column} = ?", [$key]);

        // MySQL vergleicht großzügiger, etwa ä und a. Hier zählt nur die genaue Schreibweise.
        return $row === null || $row[$column] !== $key ? null : $this->account($row);
    }

    public static function key(string $text): string
    {
        return \mb_strtolower(\trim((string)\preg_replace('/\s+/u', ' ', $text)));
    }

    /** @return list<Account> */
    public function list(string $search = '', string $status = '', int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = $this->filter($search, $status);

        return \array_map($this->account(...), $this->node->db->all("SELECT * FROM {user} WHERE {$where} ORDER BY name_key LIMIT {$limit} OFFSET {$offset}", $params));
    }

    public function count(string $search = '', string $status = ''): int
    {
        [$where, $params] = $this->filter($search, $status);

        return (int)$this->node->db->value("SELECT COUNT(*) FROM {user} WHERE {$where}", $params);
    }

    /** @return array{string, list<string>} */
    private function filter(string $search, string $status): array
    {
        $where = '1 = 1';
        $params = [];
        if ($search !== '') {
            $like = '%' . \strtr(self::key($search), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where .= " AND (name_key LIKE ? ESCAPE '!' OR email_key LIKE ? ESCAPE '!')";
            $params = [$like, $like];
        }
        if ($status !== '') {
            $where .= ' AND status = ?';
            $params[] = $status;
        }

        return [$where, $params];
    }

    public function active(array $accountIds): array
    {
        return $accountIds === [] ? [] : \array_column($this->node->db->all("SELECT id FROM {user} WHERE status = 'active' AND id IN (" . \implode(',', \array_fill(0, \count($accountIds), '?')) . ')', $accountIds), 'id');
    }

    public function since(string $accountId): ?int
    {
        return $this->find($accountId)?->createdAt;
    }

    /** Kennungen aller aktiven Betreiber. @return list<string> */
    public function operators(): array
    {
        return \array_column($this->node->db->all("SELECT id FROM {user} WHERE operator = 1 AND status = 'active' ORDER BY created_at, id"), 'id');
    }

    /** Kennungen der aktiven Konten, die zur Spielleitung dieses Staates gehören. @return list<string> */
    public function gameMasters(string $stateId): array
    {
        return \array_column($this->node->db->all("SELECT u.id FROM {user} u JOIN {user_role} r ON r.user_id = u.id WHERE r.state_id = ? AND u.status = 'active' ORDER BY u.created_at, u.id", [$stateId]), 'id');
    }

    public static function validName(string $name): string
    {
        $name = \trim((string)\preg_replace('/\s+/u', ' ', $name));
        if (\mb_strlen($name) < 2 || \mb_strlen($name) > 40) {
            throw new UserError('Der Name braucht 2 bis 40 Zeichen.', 'name');
        }
        if (\preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\p{M} ._\'-]*$/u', $name) !== 1) {
            throw new UserError('Der Name darf Buchstaben, Ziffern, Leerzeichen, Punkt, Bindestrich und Unterstrich enthalten.', 'name');
        }

        return $name;
    }

    public static function validEmail(string $email): ?string
    {
        $email = \trim($email);
        if ($email === '') {
            return null;
        }
        if (\strlen($email) > 190 || \filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
            throw new UserError('Das ist keine gültige E-Mail-Adresse.', 'email');
        }

        return $email;
    }

    public static function validSender(string $email, string $field = 'from'): string
    {
        $email = \trim($email);
        if ($email === '' || \filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
            throw new UserError('Bitte gib eine gültige E-Mail-Adresse an.', $field);
        }

        return $email;
    }

    private function assertFree(string $name, ?string $email, string $except = ''): void
    {
        foreach (['name' => $name, 'email' => $email] as $field => $value) {
            if ($value !== null && $this->node->db->value("SELECT id FROM {user} WHERE {$field}_key = ? AND id <> ?", [self::key($value), $except]) !== null) {
                throw new UserError($field === 'name' ? 'Diesen Namen verwendet schon jemand.' : 'Diese E-Mail-Adresse gehört schon zu einem Konto.', $field);
            }
        }
    }

    /** Ohne Kennwort ist das Konto erst nach einer Einladung oder einem neuen Kennwort benutzbar. */
    public function create(string $name, string $email = '', ?string $password = null, bool $operator = false, string $status = 'active'): Account
    {
        $name = self::validName($name);
        $email = self::validEmail($email);
        if ($password !== null) {
            Passwords::check($password, [$name, (string)$email]);
        }
        $hash = $password === null ? '' : Passwords::hash($password);

        return $this->node->db->transaction(function () use ($name, $email, $hash, $operator, $status): Account {
            $this->node->db->lock('accounts');
            $this->assertFree($name, $email);
            $id = 'u' . Codec::localId();
            $this->node->db->insert('user', [
                'id' => $id, 'name' => $name, 'name_key' => self::key($name), 'email' => $email, 'email_key' => $email === null ? null : self::key($email), 'password' => $hash, 'operator' => $operator, 'status' => $status,
                'note' => null, 'totp' => null, 'totp_last' => 0, 'recovery' => null, 'notify' => $email !== null, 'notified_at' => $this->node->clock->now(), 'created_at' => $this->node->clock->now(), 'last_login_at' => null,
            ]);
            unset($this->cache[$id]);

            return $this->get($id);
        });
    }

    /**
     * Konto aus der offenen Registrierung, das seine E-Mail-Adresse noch bestätigen muss. Gehört die Adresse schon jemandem,
     * entsteht ein Platzhalter ohne Adresse: Der Name ist dann ebenso vergeben wie sonst, und nichts verrät den Unterschied.
     *
     * @return array{Account, ?Account} neues Konto und das vorhandene mit derselben Adresse
     */
    public function register(string $name, string $email, string $password): array
    {
        $email = self::validEmail($email) ?? throw new UserError('Bitte gib deine E-Mail-Adresse an.', 'email');
        Passwords::check($password, [$name, $email]);

        return $this->node->db->transaction(function () use ($name, $email, $password): array {
            $this->node->db->lock('accounts');
            $id = $this->node->db->value('SELECT id FROM {user} WHERE email_key = ?', [self::key($email)]);

            return [$this->create($name, $id === null ? $email : '', $password, false, 'unconfirmed'), $id === null ? null : $this->get($id)];
        });
    }

    /** @param array<string, mixed> $set */
    private function update(string $id, array $set): Account
    {
        $this->node->db->update('user', $set, ['id' => $id]);
        unset($this->cache[$id]);

        return $this->get($id);
    }

    public function rename(Account $account, string $name): Account
    {
        $name = self::validName($name);
        $this->assertFree($name, null, $account->id);

        return $this->update($account->id, ['name' => $name, 'name_key' => self::key($name)]);
    }

    public function setEmail(Account $account, string $email): Account
    {
        $email = self::validEmail($email);
        $this->assertFree($account->name, $email, $account->id);

        return $this->update($account->id, ['email' => $email, 'email_key' => $email === null ? null : self::key($email)] + ($email === null ? ['notify' => false] : []));
    }

    public function setNotify(Account $account, bool $notify): Account
    {
        return $this->update($account->id, ['notify' => $notify && $account->email !== null, 'notified_at' => $this->node->clock->now()]);
    }

    public function setNote(Account $account, string $note): Account
    {
        return $this->update($account->id, ['note' => \trim($note) === '' ? null : \mb_substr(\trim($note), 0, 1000)]);
    }

    /** Neues Kennwort. Alle anderen Anmeldungen enden, andere Geräte gelten nicht mehr als bekannt. */
    public function setPassword(Account $account, string $password, ?string $keepSession = null, string $field = 'password'): Account
    {
        Passwords::check($password, [$account->name, (string)$account->email], $field);
        $this->endSessions($account->id, $keepSession);
        $this->node->db->delete('user_device', ['user_id' => $account->id]);
        // Fremde Fehlversuche galten dem alten Kennwort.
        foreach (\array_filter([$account->name, $account->email]) as $login) {
            $this->node->limiter()->clear('login::' . \substr(\hash('sha256', self::key($login)), 0, 24));
        }
        $this->node->db->run("DELETE FROM {user_token} WHERE user_id = ? AND kind = 'reset'", [$account->id]);

        return $this->update($account->id, ['password' => Passwords::hash($password)]);
    }

    public function setOperator(Account $account, bool $operator): Account
    {
        if (!$operator) {
            $this->assertNotLastOperator($account, 'Mindestens ein Konto muss Betreiber bleiben.');
        }

        return $this->update($account->id, ['operator' => $operator]);
    }

    public function setStatus(Account $account, string $status): Account
    {
        if (!\in_array($status, ['active', 'waiting', 'unconfirmed', 'locked'], true)) {
            throw new \InvalidArgumentException('Unbekannter Status.');
        }
        if ($status !== 'active') {
            $this->assertNotLastOperator($account, 'Der letzte Betreiber lässt sich nicht sperren.');
            $this->endSessions($account->id);
        }

        return $this->update($account->id, ['status' => $status]);
    }

    private function assertNotLastOperator(Account $account, string $message): void
    {
        if ($account->isOperator && $account->isActive() && $this->operators() === [$account->id]) {
            throw new UserError($message);
        }
    }

    /** @param list<string> $stateIds */
    public function setGameMasterOf(Account $account, array $stateIds): Account
    {
        $this->node->db->transaction(function () use ($account, $stateIds): void {
            $this->node->db->delete('user_role', ['user_id' => $account->id]);
            foreach (\array_unique($stateIds) as $id) {
                if ($this->node->states()->find($id) !== null) {
                    $this->node->db->insert('user_role', ['user_id' => $account->id, 'state_id' => $id]);
                }
            }
        });
        unset($this->cache[$account->id]);

        return $this->get($account->id);
    }

    // Anmeldung

    /** Ab so vielen Versuchen in einer Stunde bekommt jeder Anschluss für dieses Konto nur noch wenige. */
    private const SLOW = 100;

    /** Ab so vielen kommen nur noch bekannte Geräte hinein. */
    private const CLOSED = 1000;

    private const DEVICE_LIFETIME = 15552000;

    private const MAX_DEVICES = 20;

    /**
     * Prüft Name und Kennwort. Fremde Fehlversuche verlangsamen die Anmeldung, sie sperren aber nie ein Gerät aus, auf dem
     * sich das Konto schon einmal angemeldet hat.
     *
     * @param string|null $device Kennung des Geräts aus dem Cookie, siehe `rememberDevice()`
     */
    public function authenticate(string $login, string $password, string $ip, ?string $device = null): Account
    {
        $who = \substr(\hash('sha256', self::key($login)), 0, 24);
        $limiter = $this->node->limiter();
        $account = $this->byLogin($login);
        $known = $account !== null && $device !== null && $this->knowsDevice($account->id, $device) ? 'login:device:' . \substr(\hash('sha256', $device . $account->id), 0, 40) : null;
        if ($known !== null) {
            // Ein Gerät hat seine eigene Zählung. Wer das Cookie stiehlt, rät damit nicht schneller als andere.
            $wait = $limiter->allow($known, 10, 900) ? null : 'Zu viele Versuche. Bitte warte 15 Minuten.';
        } else {
            $wait = $this->throttle($who, $ip);
        }
        if ($wait !== null) {
            throw new UserError($wait, 'login', 429);
        }
        $hash = $account === null ? '' : (string)$this->row($account->id)['password'];
        if (!Passwords::verify($password, $hash) || $account === null) {
            throw new UserError('Name oder Kennwort stimmt nicht.', 'password');
        }
        foreach ($known !== null ? [$known] : \array_map(static fn (string $net): string => "login:{$who}:{$net}", Limiter::nets($ip)) as $bucket) {
            $limiter->clear($bucket);
        }
        $this->assertMayLogIn($account);
        if (Passwords::needsRehash($hash)) {
            $this->update($account->id, ['password' => Passwords::hash($password)]);
        }

        return $account;
    }

    /** Zählt einen Versuch von einem unbekannten Gerät. Die Antwort verrät nicht, ob es das Konto gibt. @return string|null Grund, wenn es zu viele sind */
    private function throttle(string $who, string $ip): ?string
    {
        $limiter = $this->node->limiter();
        $all = $limiter->used("login::{$who}");
        // Die enge Grenze gilt je Anschluss und Konto. Sie greift vor der Zählung für das ganze Konto: Ein einzelner Anschluss
        // treibt diese nicht in die Höhe.
        if (!$limiter->allowFrom("login:{$who}", $ip, 6, 900) || ($all >= self::SLOW && !$limiter->allowFrom("login:slow:{$who}", $ip, 2, 900)) || !$limiter->allowFrom('login', $ip, 40, 900)) {
            return 'Zu viele Versuche. Bitte warte 15 Minuten.';
        }
        if ($all >= self::CLOSED) {
            return 'Für dieses Konto gab es sehr viele Fehlversuche. Melde dich auf einem Gerät an, das du schon benutzt hast, oder vergib über „Kennwort vergessen“ ein neues Kennwort.';
        }
        $limiter->charge("login::{$who}", 1, 3600);

        return null;
    }

    private function knowsDevice(string $accountId, string $token): bool
    {
        return $this->node->db->value('SELECT 1 FROM {user_device} WHERE id = ? AND user_id = ? AND expires_at > ?', [\hash('sha256', $token), $accountId, $this->node->clock->now()]) !== null;
    }

    /** Merkt sich ein Gerät nach gelungener Anmeldung oder einem neuen Kennwort. @return string Kennung für das Cookie */
    public function rememberDevice(string $accountId, ?string $token): string
    {
        $token ??= Codec::token();
        $now = $this->node->clock->now();
        $key = ['id' => \hash('sha256', $token), 'user_id' => $accountId];
        $times = ['seen_at' => $now, 'expires_at' => $now + self::DEVICE_LIFETIME];
        if (!$this->node->db->insertIfMissing('user_device', $key + $times)) {
            $this->node->db->update('user_device', $times, $key);
        }
        foreach (\array_slice($this->node->db->all('SELECT id FROM {user_device} WHERE user_id = ? ORDER BY seen_at DESC, id', [$accountId]), self::MAX_DEVICES) as $old) {
            if ($old['id'] !== $key['id']) {
                $this->node->db->delete('user_device', $old + ['user_id' => $accountId]);
            }
        }

        return $token;
    }

    public function assertMayLogIn(Account $account): void
    {
        if (!$account->isActive()) {
            throw new UserError(match ($account->status) {
                'waiting' => 'Dein Konto wartet noch auf die Freigabe durch die Betreiber.',
                'unconfirmed' => 'Bitte bestätige zuerst deine E-Mail-Adresse. Den Link haben wir dir geschickt.',
                default => 'Dieses Konto ist gesperrt. Wende dich an die Betreiber.',
            }, null, 422);
        }
    }

    /** Prüft das Kennwort eines angemeldeten Kontos vor folgenreichen Änderungen. */
    public function confirm(Account $account, string $password, string $field = 'current'): void
    {
        $bucket = 'confirm:' . $account->id;
        if (!$this->node->limiter()->allow($bucket, 8, 900)) {
            throw new UserError('Zu viele Versuche. Bitte warte 15 Minuten.', $field, 429);
        }
        if (!Passwords::verify($password, (string)$this->row($account->id)['password'])) {
            throw new UserError('Dein aktuelles Kennwort stimmt nicht.', $field);
        }
        $this->node->limiter()->clear($bucket);
    }

    public function loggedIn(Account $account): void
    {
        $this->update($account->id, ['last_login_at' => $this->node->clock->now()]);
    }

    public function endSessions(string $accountId, ?string $keep = null): void
    {
        $this->node->db->run('DELETE FROM {user_session} WHERE user_id = ? AND id <> ?', [$accountId, $keep ?? '']);
    }

    /** @return list<array<string, mixed>> */
    public function sessions(string $accountId): array
    {
        return $this->node->db->all('SELECT id, agent, created_at, seen_at, expires_at FROM {user_session} WHERE user_id = ? AND expires_at > ? ORDER BY seen_at DESC', [$accountId, $this->node->clock->now()]);
    }

    // Zweiter Faktor

    /** Schaltet den zweiten Faktor ein und liefert die Wiederherstellungscodes. @return list<string> */
    public function enableSecondFactor(Account $account, string $secret, string $code): array
    {
        $step = Totp::verify($secret, $code, $this->node->clock->now());
        if ($step === null) {
            throw new UserError('Der Code stimmt nicht. Prüfe auch, ob die Uhr deines Geräts richtig geht.', 'code');
        }
        $codes = self::newRecoveryCodes();
        $this->update($account->id, ['totp' => $this->node->vault->seal($secret), 'totp_last' => $step, 'recovery' => \array_map(self::recoveryHash(...), $codes)]);

        return $codes;
    }

    public function disableSecondFactor(Account $account): Account
    {
        return $this->update($account->id, ['totp' => null, 'totp_last' => 0, 'recovery' => null]);
    }

    /** @return list<string> */
    public function renewRecoveryCodes(Account $account): array
    {
        $codes = self::newRecoveryCodes();
        $this->update($account->id, ['recovery' => \array_map(self::recoveryHash(...), $codes)]);

        return $codes;
    }

    /** @return list<string> */
    private static function newRecoveryCodes(): array
    {
        return \array_map(static fn (): string => \substr(Codec::b32(\random_bytes(10)), 0, 6) . '-' . \substr(Codec::b32(\random_bytes(10)), 0, 6), \range(1, 10));
    }

    private static function recoveryHash(string $code): string
    {
        return \hash('sha256', 'recovery:' . (string)\preg_replace('/[^a-z0-9]/', '', \strtolower($code)));
    }

    /** Prüft den Code aus der App oder einen Wiederherstellungscode. Beide gelten nur einmal. */
    public function checkSecondFactor(Account $account, string $input): bool
    {
        if (!$this->node->limiter()->allow('code:' . $account->id, 8, 900)) {
            throw new UserError('Zu viele Versuche. Bitte warte 15 Minuten.', 'code', 429);
        }
        $valid = $this->node->db->transaction(function () use ($account, $input): bool {
            $this->node->db->lock('account:' . $account->id);
            $row = $this->row($account->id);
            $step = Totp::verify($this->node->vault->open((string)$row['totp']), $input, $this->node->clock->now(), (int)$row['totp_last']);
            if ($step !== null) {
                $this->update($account->id, ['totp_last' => $step]);

                return true;
            }
            $codes = Codec::stored($row['recovery'] ?? '[]');
            $position = \array_search(self::recoveryHash($input), $codes, true);
            if ($position === false) {
                return false;
            }
            unset($codes[$position]);
            $this->update($account->id, ['recovery' => \array_values($codes)]);

            return true;
        });
        if ($valid) {
            $this->node->limiter()->clear('code:' . $account->id);
        }

        return $valid;
    }

    // Einmalige Links

    /** @param array<string, mixed> $data */
    public function createToken(string $kind, ?string $userId, int $lifetime, array $data = [], int $uses = 1, ?string $createdBy = null): string
    {
        $token = Codec::token(24);
        $now = $this->node->clock->now();
        $this->node->db->insert('user_token', [
            'id' => \hash('sha256', $token), 'kind' => $kind, 'user_id' => $userId, 'data' => $data === [] ? '{}' : $data, 'uses' => $uses, 'created_by' => $createdBy, 'created_at' => $now, 'expires_at' => $now + $lifetime,
        ]);

        return $token;
    }

    /** @return array<string, mixed>|null */
    public function token(string $kind, string $token): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {user_token} WHERE id = ? AND kind = ? AND uses > 0 AND expires_at > ?', [\hash('sha256', $token), $kind, $this->node->clock->now()]);
        if ($row !== null) {
            $row['data'] = Codec::stored($row['data']);
        }

        return $row;
    }

    /** Verbraucht einen Link. Bei gleichzeitigen Anfragen gewinnt genau eine. */
    public function useToken(string $kind, string $token): bool
    {
        return $this->node->db->run('UPDATE {user_token} SET uses = uses - 1 WHERE id = ? AND kind = ? AND uses > 0 AND expires_at > ?', [\hash('sha256', $token), $kind, $this->node->clock->now()]) > 0;
    }

    /** @return list<array<string, mixed>> */
    public function invitations(): array
    {
        return \array_map(static fn (array $row): array => ['data' => Codec::stored($row['data'])] + $row, $this->node->db->all("SELECT * FROM {user_token} WHERE kind = 'invite' AND uses > 0 AND expires_at > ? ORDER BY created_at DESC", [$this->node->clock->now()]));
    }

    public function revokeInvitation(string $id): void
    {
        $this->node->db->delete('user_token', ['id' => $id, 'kind' => 'invite']);
    }

    // Löschen und Auskunft

    /** Entfernt das Konto. Figuren bleiben beim Staat, ruhen aber, wenn niemand sonst sie führt. */
    public function delete(Account $account): void
    {
        $this->assertNotLastOperator($account, 'Der letzte Betreiber lässt sich nicht löschen.');
        $this->node->db->transaction(function () use ($account): void {
            foreach ($this->node->entities()->controlledBy($account->id) as $entity) {
                if ($this->node->entities()->accountsOf($entity->id) === [$account->id] && $entity->isPersonal()) {
                    $this->node->entities()->setStatus($entity, 'retired');
                }
            }
            foreach (['controller', 'notification', 'preference'] as $table) {
                $this->node->db->delete($table, ['account_id' => $account->id]);
            }
            foreach (['user_role', 'user_session', 'user_device', 'user_token'] as $table) {
                $this->node->db->delete($table, ['user_id' => $account->id]);
            }
            $this->node->db->delete('user', ['id' => $account->id]);
        });
        unset($this->cache[$account->id]);
    }

    /** Alles, was zu einem Konto gespeichert ist. @return array<string, mixed> */
    public function export(Account $account): array
    {
        $db = $this->node->db;
        $time = fn (mixed $t): ?string => $t === null ? null : $this->node->clock->iso((int)$t);
        $figures = [];
        foreach ($this->node->entities()->controlledBy($account->id) as $entity) {
            $figures[] = [
                'id' => $entity->id, 'name' => $entity->name, 'adresse' => $entity->address, 'art' => $entity->kind, 'status' => $entity->status, 'profil' => $entity->profile ?: new \stdClass(),
                'aemter' => \array_map(static fn (array $m): array => ['titel' => $m['title'], 'bei' => $m['principal_id'], 'seit' => $time($m['since']), 'beendet' => $time($m['ended_at'])], $db->all('SELECT * FROM {mandate} WHERE holder_id = ? ORDER BY since', [$entity->id])),
                'post' => \array_map(static fn (array $m): array => [
                    'ordner' => $m['folder'], 'betreff' => $m['subject'], 'von' => Codec::stored($m['sender']), 'an' => Codec::stored($m['recipients']), 'text' => $m['body'], 'anhaenge' => Codec::stored($m['attachments']), 'zeit' => $time($m['sent_at']),
                ], $db->all('SELECT * FROM {mail} WHERE entity_id = ? ORDER BY sent_at', [$entity->id])),
                'vorgaenge' => \array_map(static fn (array $c): array => ['id' => $c['id'], 'art' => $c['type'], 'titel' => $c['title'], 'rolle' => $c['role'], 'status' => $c['status'], 'eroeffnet' => $time($c['opened_at'])], $db->all('SELECT c.id, c.type, c.title, c.status, c.opened_at, p.role FROM {case_party} p JOIN {case} c ON c.state_id = p.state_id AND c.id = p.case_id WHERE p.entity_id = ? ORDER BY c.opened_at', [$entity->id])),
                'nachweise' => \array_map(static fn (array $c): array => ['id' => $c['id'], 'titel' => $c['title'], 'angaben' => Codec::stored($c['claims']), 'gueltig_ab' => $time($c['valid_from']), 'gueltig_bis' => $time($c['valid_until'])], $db->all("SELECT * FROM {credential} WHERE subject_id = ? AND side = 'held' ORDER BY issued_at", [$entity->id])),
                'freigaben' => \array_map(static fn (array $c): array => ['dienst' => $c['client_name'], 'adresse' => $c['client_id'], 'daten' => Codec::stored($c['scopes']), 'zuletzt' => $time($c['last_used_at'])], $db->all('SELECT * FROM {consent} WHERE entity_id = ? ORDER BY created_at', [$entity->id])),
            ];
        }

        return [
            'erstellt' => $time($this->node->clock->now()),
            'konto' => ['id' => $account->id, 'name' => $account->name, 'email' => $account->email, 'betreiber' => $account->isOperator, 'angelegt' => $time($account->createdAt), 'letzte_anmeldung' => $time($account->lastLoginAt), 'zweiter_faktor' => $account->hasSecondFactor, 'hinweis_der_betreiber' => $account->note],
            'anmeldungen' => \array_map(static fn (array $s): array => ['geraet' => $s['agent'], 'seit' => $time($s['created_at']), 'zuletzt' => $time($s['seen_at'])], $this->sessions($account->id)),
            'figuren' => $figures,
            'mitteilungen' => \array_map(static fn (array $n): array => ['titel' => $n['title'], 'text' => $n['body'], 'zeit' => $time($n['created_at']), 'gelesen' => $time($n['read_at'])], $db->all('SELECT * FROM {notification} WHERE account_id = ? ORDER BY id', [$account->id])),
            'einstellungen' => \array_map(static fn (array $p): array => ['staat' => $p['state_id'], 'name' => $p['name'], 'wert' => \json_decode((string)$p['value'], true)], $db->all('SELECT * FROM {preference} WHERE account_id = ? ORDER BY state_id, name', [$account->id])),
        ];
    }

    // Sicherung und Umzug

    /** @return list<array<string, mixed>> */
    public function backup(): array
    {
        $roles = [];
        foreach ($this->node->db->all('SELECT * FROM {user_role} ORDER BY user_id, state_id') as $row) {
            $roles[$row['user_id']][] = $row['state_id'];
        }

        return \array_map(fn (array $row): array => [
            'id' => $row['id'], 'name' => $row['name'], 'email' => $row['email'], 'password' => $row['password'], 'operator' => (bool)$row['operator'], 'status' => $row['status'], 'note' => $row['note'],
            'totp' => ($row['totp'] ?? '') === '' ? null : $this->node->vault->open($row['totp']), 'recovery' => Codec::stored($row['recovery'] ?? '[]'), 'notify' => (bool)$row['notify'],
            'gameMasterOf' => $roles[$row['id']] ?? [], 'createdAt' => (int)$row['created_at'], 'lastLoginAt' => $row['last_login_at'] === null ? null : (int)$row['last_login_at'],
        ], $this->node->db->all('SELECT * FROM {user} ORDER BY id'));
    }

    /**
     * Ersetzt alle Konten. Angaben aus einem Forum enthalten kein Kennwort, diese Konten brauchen danach eines.
     * Fehlt darin ein Betreiber mit Kennwort, bleiben die bisherigen Betreiber erhalten.
     *
     * @param list<array<string, mixed>> $accounts
     */
    public function restore(array $accounts): void
    {
        $this->cache = [];
        $complete = \array_filter($accounts, static fn ($a): bool => \is_array($a) && ($a['operator'] ?? false) === true && ($a['status'] ?? 'active') === 'active' && \is_string($a['password'] ?? null) && $a['password'] !== '') !== [];
        $keep = $complete ? [] : $this->node->db->all("SELECT * FROM {user} WHERE operator = 1 AND status = 'active'");
        foreach (['user', 'user_role', 'user_session', 'user_device', 'user_token'] as $table) {
            $this->node->db->run("DELETE FROM {{$table}} WHERE 1 = 1");
        }
        $names = [];
        $emails = [];
        foreach ($keep as $row) {
            $this->node->db->insert('user', $row);
            $names[$row['name_key']] = true;
            $emails[(string)$row['email_key']] = true;
        }
        $known = \array_column($keep, 'id');
        $now = $this->node->clock->now();
        foreach ($accounts as $a) {
            $id = \is_array($a) && (\is_string($a['id'] ?? null) || \is_int($a['id'] ?? null)) ? (string)$a['id'] : '';
            if ($id === '' || \strlen($id) > 100 || \in_array($id, $known, true)) {
                continue;
            }
            $known[] = $id;
            $name = self::freeName(\is_string($a['name'] ?? null) ? $a['name'] : 'Konto', $names);
            $email = \is_string($a['email'] ?? null) && \filter_var($a['email'], \FILTER_VALIDATE_EMAIL) !== false && !isset($emails[self::key($a['email'])]) ? $a['email'] : null;
            if ($email !== null) {
                $emails[self::key($email)] = true;
            }
            $password = \is_string($a['password'] ?? null) && (\password_get_info($a['password'])['algo'] ?? null) !== null ? $a['password'] : '';
            $this->node->db->insert('user', [
                'id' => $id, 'name' => $name, 'name_key' => self::key($name), 'email' => $email, 'email_key' => $email === null ? null : self::key($email), 'password' => $password,
                // Betreiber wird nur, wer auch ein Kennwort mitbringt. Alles andere entscheidet der neue Betreiber.
                'operator' => $password !== '' && ($a['operator'] ?? false) === true, 'status' => \in_array($a['status'] ?? null, ['active', 'waiting', 'unconfirmed', 'locked'], true) ? $a['status'] : 'active',
                'note' => \is_string($a['note'] ?? null) ? $a['note'] : null, 'totp' => $password !== '' && \is_string($a['totp'] ?? null) && $a['totp'] !== '' ? $this->node->vault->seal($a['totp']) : null, 'totp_last' => 0,
                'recovery' => \array_values(\array_filter((array)($a['recovery'] ?? []), \is_string(...))), 'notify' => $email !== null && ($a['notify'] ?? true) === true, 'notified_at' => $now,
                'created_at' => \is_int($a['createdAt'] ?? null) ? $a['createdAt'] : $now, 'last_login_at' => \is_int($a['lastLoginAt'] ?? null) ? $a['lastLoginAt'] : null,
            ]);
            foreach (\array_unique(\array_filter((array)($a['gameMasterOf'] ?? []), \is_string(...))) as $stateId) {
                $this->node->db->insertIfMissing('user_role', ['user_id' => $id, 'state_id' => $stateId]);
            }
        }
        $this->adoptUnknown($known, $names);
        // Ein Konto, das nicht mitkam, darf keine Anwendung sperren.
        $this->node->db->run('UPDATE {app} SET account_id = NULL WHERE account_id IS NOT NULL AND account_id NOT IN (SELECT id FROM {user})');
    }

    /**
     * Figuren können zu Konten gehören, die die Sicherung nicht beschreibt. Sie bekommen ein Konto ohne Kennwort.
     *
     * @param list<string> $known
     * @param array<string, bool> $names
     */
    private function adoptUnknown(array $known, array $names): void
    {
        $now = $this->node->clock->now();
        foreach ($this->node->db->all('SELECT c.account_id, MIN(e.name) AS name FROM {controller} c JOIN {entity} e ON e.id = c.entity_id GROUP BY c.account_id ORDER BY c.account_id') as $row) {
            if (\in_array($row['account_id'], $known, true)) {
                continue;
            }
            $name = self::freeName((string)$row['name'], $names);
            $this->node->db->insert('user', [
                'id' => $row['account_id'], 'name' => $name, 'name_key' => self::key($name), 'email' => null, 'email_key' => null, 'password' => '', 'operator' => false, 'status' => 'active', 'note' => 'Aus einer Sicherung übernommen.', 'totp' => null,
                'totp_last' => 0, 'recovery' => null, 'notify' => false, 'notified_at' => $now, 'created_at' => $now, 'last_login_at' => null,
            ]);
        }
    }

    /** @param array<string, bool> $names */
    private static function freeName(string $wanted, array &$names): string
    {
        $wanted = \trim(\mb_substr((string)\preg_replace('/[^\p{L}\p{N}\p{M} ._\'-]+/u', '', $wanted), 0, 36));
        $wanted = \mb_strlen($wanted) < 2 ? 'Konto' : $wanted;
        $name = $wanted;
        for ($i = 2; isset($names[self::key($name)]); $i++) {
            $name = $wanted . ' ' . $i;
        }
        $names[self::key($name)] = true;

        return $name;
    }
}
