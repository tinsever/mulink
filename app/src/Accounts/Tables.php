<?php

declare(strict_types=1);

namespace MuLink\Standalone\Accounts;

/**
 * Tabellen der Anwendung im Format der Bibliothek.
 */
final class Tables
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'user' => [
                'columns' => [
                    'id' => 'key', 'name' => 'string', 'name_key' => 'string', 'email' => 'string?', 'email_key' => 'string?', 'password' => 'string', 'operator' => 'bool', 'status' => 'key',
                    'note' => 'text?', 'totp' => 'text?', 'totp_last' => 'int', 'recovery' => 'json?', 'notify' => 'bool', 'notified_at' => 'int', 'created_at' => 'int', 'last_login_at' => 'int?',
                ],
                'primary' => ['id'], 'unique' => [['name_key'], ['email_key']],
            ],
            // Spielleitung je Staat
            'user_role' => ['columns' => ['user_id' => 'key', 'state_id' => 'key'], 'primary' => ['user_id', 'state_id']],
            'user_session' => [
                'columns' => ['id' => 'key', 'user_id' => 'key?', 'csrf' => 'key', 'data' => 'json', 'agent' => 'string', 'long' => 'bool', 'created_at' => 'int', 'seen_at' => 'int', 'expires_at' => 'int'],
                'primary' => ['id'], 'index' => [['user_id'], ['expires_at']],
            ],
            // Geräte, auf denen sich ein Konto schon einmal angemeldet hat
            'user_device' => [
                'columns' => ['id' => 'key', 'user_id' => 'key', 'seen_at' => 'int', 'expires_at' => 'int'],
                'primary' => ['id', 'user_id'], 'index' => [['user_id'], ['expires_at']],
            ],
            // Einladungen, neue Kennwörter, Bestätigung der E-Mail-Adresse
            'user_token' => [
                'columns' => ['id' => 'key', 'kind' => 'key', 'user_id' => 'key?', 'data' => 'json', 'uses' => 'int', 'created_by' => 'key?', 'created_at' => 'int', 'expires_at' => 'int'],
                'primary' => ['id'], 'index' => [['kind'], ['user_id'], ['expires_at']],
            ],
        ];
    }
}
