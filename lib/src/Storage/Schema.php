<?php

declare(strict_types=1);

namespace MuLink\Storage;

/**
 * Tabellen des Kerns. Module beschreiben ihre Tabellen im selben Format.
 *
 * Spaltentypen: serial, key (bis 100 Zeichen), string (bis 255), text, json, int, bool. Ein `?` erlaubt NULL.
 * Zeiten stehen als Unix-Sekunden in int-Spalten.
 */
final class Schema
{
    /** @return array<string, array<string, mixed>> */
    public static function core(): array
    {
        return [
            'lock' => ['columns' => ['name' => 'key'], 'primary' => ['name']],
            'setting' => [
                'columns' => ['state_id' => 'key', 'name' => 'key', 'value' => 'json'],
                'primary' => ['state_id', 'name'],
            ],
            // Staaten dieser Instanz
            'state' => [
                'columns' => [
                    'id' => 'key', 'handle' => 'key', 'name' => 'string', 'is_default' => 'bool', 'profile' => 'json',
                    'status' => 'key', 'root_public' => 'string', 'root_secret' => 'text?', 'revision' => 'int',
                    'profile_jws' => 'text', 'key_log' => 'json', 'successor' => 'string?', 'created_at' => 'int',
                ],
                'primary' => ['id'], 'unique' => [['handle']],
            ],
            'state_key' => [
                'columns' => ['state_id' => 'key', 'kid' => 'key', 'public' => 'string', 'secret' => 'text', 'status' => 'key', 'since' => 'int', 'until' => 'int?'],
                'primary' => ['state_id', 'kid'],
            ],
            // Öffentliche Profile fremder Staaten, gemeinsam für alle Staaten der Instanz
            'known_state' => [
                'columns' => ['id' => 'key', 'address' => 'string', 'name' => 'string', 'profile_jws' => 'text', 'revision' => 'int', 'fetched_at' => 'int', 'error' => 'text?', 'strange_since' => 'int?'],
                'primary' => ['id'], 'index' => [['address']],
            ],
            // Verbindung eines eigenen Staates mit einem anderen
            'peer' => [
                'columns' => [
                    'state_id' => 'key', 'peer_id' => 'key', 'status' => 'key', 'note' => 'text?', 'policy' => 'json?',
                    'failures' => 'int', 'last_contact_at' => 'int?', 'connected_at' => 'int?', 'updated_at' => 'int', 'alert' => 'text?',
                    'recognition' => 'key', 'recognition_note' => 'text?', 'their_recognition' => 'key', 'their_recognition_note' => 'text?',
                ],
                'primary' => ['state_id', 'peer_id'],
            ],
            // Staat, Figuren, Institutionen, Firmen
            'entity' => [
                'columns' => [
                    'id' => 'key', 'state_id' => 'key', 'local_name' => 'key', 'kind' => 'key', 'name' => 'string', 'profile' => 'json',
                    'listed' => 'bool', 'status' => 'key', 'moved_to' => 'key?', 'moved_from' => 'key?', 'created_at' => 'int', 'updated_at' => 'int',
                    // Die Ämter dieser Behörde gelten auch für den Staat, siehe Authority.
                    'acts_for_state' => 'bool',
                ],
                'primary' => ['id'], 'unique' => [['state_id', 'local_name']], 'index' => [['state_id', 'kind']],
            ],
            'known_entity' => [
                'columns' => ['id' => 'key', 'state_id' => 'key', 'address' => 'string', 'kind' => 'key', 'name' => 'string', 'profile' => 'json', 'fetched_at' => 'int'],
                'primary' => ['id'], 'index' => [['state_id'], ['address']],
            ],
            // Privat: welches Konto welche Figur führt. Verlässt die Instanz nie.
            'controller' => [
                'columns' => ['entity_id' => 'key', 'account_id' => 'key', 'since' => 'int'],
                'primary' => ['entity_id', 'account_id'], 'index' => [['account_id']],
            ],
            'position' => [
                'columns' => ['id' => 'key', 'state_id' => 'key', 'institution_id' => 'key', 'title' => 'string', 'scopes' => 'json', 'sort' => 'int', 'closed_at' => 'int?'],
                'primary' => ['id'], 'index' => [['institution_id']],
            ],
            // Amt (mit position_id) oder Vollmacht (ohne)
            'mandate' => [
                'columns' => [
                    'id' => 'key', 'state_id' => 'key', 'principal_id' => 'key', 'holder_id' => 'key', 'position_id' => 'key?', 'title' => 'string',
                    'scopes' => 'json', 'since' => 'int', 'until' => 'int?', 'ended_at' => 'int?', 'granted_by' => 'key?', 'ended_by' => 'key?', 'note' => 'text?',
                ],
                'primary' => ['id'], 'index' => [['holder_id'], ['principal_id'], ['position_id']],
            ],
            'message' => [
                'columns' => [
                    'id' => 'serial', 'state_id' => 'key', 'direction' => 'key', 'message_id' => 'key', 'peer_id' => 'key', 'type' => 'key',
                    'digest' => 'key', 'jws' => 'text', 'receipt' => 'text?', 'status' => 'key', 'attempts' => 'int', 'next_at' => 'int?',
                    'expires_at' => 'int?', 'error' => 'json?', 'ref' => 'string?', 'created_at' => 'int', 'updated_at' => 'int',
                ],
                'unique' => [['state_id', 'direction', 'peer_id', 'message_id']],
                'index' => [['status', 'next_at'], ['state_id', 'ref'], ['message_id']],
            ],
            'definition' => [
                'columns' => ['digest' => 'key', 'type' => 'key', 'version' => 'int', 'origin' => 'key?', 'definition' => 'json', 'added_at' => 'int'],
                'primary' => ['digest'], 'index' => [['type', 'version']],
            ],
            'case' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'type' => 'key', 'version' => 'int', 'definition' => 'key', 'title' => 'string',
                    'status' => 'key', 'final' => 'bool', 'host_id' => 'key', 'is_host' => 'bool', 'parties' => 'json', 'record' => 'json',
                    'progress' => 'json', 'head_seq' => 'int', 'head_digest' => 'key', 'pending' => 'json?', 'frozen' => 'text?', 'deadline_at' => 'int?',
                    'related' => 'key?', 'opened_at' => 'int', 'updated_at' => 'int',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'type', 'status'], ['state_id', 'updated_at'], ['deadline_at'], ['related']],
            ],
            'case_party' => [
                'columns' => ['id' => 'serial', 'state_id' => 'key', 'case_id' => 'key', 'role' => 'key', 'party_state' => 'key', 'entity_id' => 'key', 'name' => 'string', 'address' => 'string'],
                'index' => [['state_id', 'case_id'], ['entity_id']],
            ],
            'case_entry' => [
                'columns' => [
                    'state_id' => 'key', 'case_id' => 'key', 'seq' => 'int', 'digest' => 'key', 'step_id' => 'key', 'jws' => 'text', 'action' => 'key',
                    'author_id' => 'key', 'role' => 'key', 'party_id' => 'key', 'actor' => 'json', 'data' => 'json', 'status' => 'key', 'at' => 'int', 'recorded_at' => 'int',
                ],
                'primary' => ['state_id', 'case_id', 'seq'], 'unique' => [['state_id', 'case_id', 'step_id']],
            ],
            // Zurückgezogene Schritte dürfen auch verspätet nicht mehr wirken
            'withdrawn_step' => [
                'columns' => ['state_id' => 'key', 'peer_id' => 'key', 'step_id' => 'key', 'at' => 'int'],
                'primary' => ['state_id', 'peer_id', 'step_id'],
            ],
            'mail' => [
                'columns' => [
                    'id' => 'serial', 'state_id' => 'key', 'entity_id' => 'key', 'folder' => 'key', 'mail_id' => 'key', 'origin' => 'key', 'thread_id' => 'key', 'subject' => 'string',
                    'sender' => 'json', 'recipients' => 'json', 'body' => 'text', 'attachments' => 'json', 'official' => 'bool', 'reply_to' => 'key?',
                    'sent_at' => 'int', 'read_at' => 'int?', 'message_id' => 'key?', 'delivery' => 'json?',
                ],
                'unique' => [['entity_id', 'folder', 'origin', 'mail_id']], 'index' => [['entity_id', 'folder', 'sent_at'], ['state_id', 'mail_id']],
            ],
            'blob' => [
                'columns' => ['digest' => 'key', 'media_type' => 'string', 'size' => 'int', 'content' => 'text', 'created_at' => 'int'],
                'primary' => ['digest'],
            ],
            'event' => [
                'columns' => [
                    'id' => 'serial', 'state_id' => 'key', 'event_id' => 'key', 'origin' => 'key', 'topic' => 'key', 'title' => 'string', 'summary' => 'text', 'body' => 'text',
                    'source' => 'json', 'data' => 'json', 'visibility' => 'key', 'audience' => 'json', 'jws' => 'text', 'at' => 'int', 'own' => 'bool', 'withdrawn_at' => 'int?', 'ref' => 'key?',
                    // Kennung des Herausgebers aus `source`. Bei Zeilen aus älteren Fassungen trägt Events sie nach.
                    'source_id' => 'key?',
                ],
                // Kennungen vergibt jeder Staat selbst. Eindeutig sind sie nur zusammen mit ihm.
                'unique' => [['state_id', 'origin', 'event_id']], 'index' => [['state_id', 'topic', 'at'], ['state_id', 'own', 'id'], ['state_id', 'event_id'], ['state_id', 'source_id', 'at']],
            ],
            'subscription' => [
                'columns' => ['state_id' => 'key', 'peer_id' => 'key', 'direction' => 'key', 'topic' => 'key', 'status' => 'key', 'updated_at' => 'int'],
                'primary' => ['state_id', 'peer_id', 'direction', 'topic'],
            ],
            'credential' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'side' => 'key', 'issuer_id' => 'key', 'kind' => 'key', 'title' => 'string', 'subject_id' => 'key', 'subject' => 'json',
                    'claims' => 'json', 'jws' => 'text', 'valid_from' => 'int', 'valid_until' => 'int?', 'status' => 'key', 'status_reason' => 'text?', 'status_jws' => 'text?',
                    'status_at' => 'int', 'case_id' => 'key?', 'issued_at' => 'int',
                ],
                // Nummern vergibt jeder Aussteller selbst. Eindeutig sind sie nur zusammen mit ihm.
                'primary' => ['state_id', 'id', 'issuer_id', 'side'], 'index' => [['subject_id'], ['id']],
            ],
            'notification' => [
                'columns' => ['id' => 'serial', 'account_id' => 'key', 'state_id' => 'key', 'entity_id' => 'key?', 'kind' => 'key', 'title' => 'string', 'body' => 'text', 'route' => 'string', 'created_at' => 'int', 'read_at' => 'int?'],
                'index' => [['account_id', 'read_at'], ['created_at']],
            ],
            // Was ein Konto für sich festgelegt hat, etwa abgeschaltete Hinweise
            'preference' => [
                'columns' => ['account_id' => 'key', 'state_id' => 'key', 'name' => 'key', 'value' => 'json'],
                'primary' => ['account_id', 'state_id', 'name'],
            ],
            // Punkte des Lageberichts, die gerade anstehen. Nur daran erkennt der Hintergrundlauf, was neu ist.
            'alert' => [
                'columns' => ['state_id' => 'key', 'id' => 'key', 'since' => 'int', 'seen_at' => 'int'],
                'primary' => ['state_id', 'id'],
            ],
            // Meldungen, die von selbst entstehen: Entwürfe und was aus ihnen wurde. `id` ist zugleich die Kennung des Ereignisses.
            'story' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'occasion' => 'key', 'topic' => 'key', 'title' => 'string', 'summary' => 'text', 'body' => 'text', 'ref' => 'string', 'data' => 'json',
                    'visibility' => 'key', 'status' => 'key', 'auto' => 'bool', 'at' => 'int', 'created_at' => 'int', 'updated_at' => 'int',
                    // Herausgeber, wenn nicht der Staat selbst spricht, sondern etwa eine Zeitung mit eigenem Feed
                    'source' => 'key?',
                    // Eingereichte Beiträge: wer sie geschrieben hat, dazu Empfänger, Ersatz und Ablauf
                    'submission' => 'json?',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'status', 'created_at']],
            ],
            // Fremde Feeds, deren Beiträge als Nachrichten erscheinen
            'feed' => [
                'columns' => [
                    'id' => 'serial', 'state_id' => 'key', 'entity_id' => 'key', 'url' => 'text', 'title' => 'string', 'mode' => 'key', 'active' => 'bool',
                    // Der nächste Abruf merkt sich nur, was es gibt. So erscheint nach dem Anlegen und nach einer Pause nichts Altes.
                    'mark_only' => 'bool', 'etag' => 'string', 'modified' => 'string',
                    'next_at' => 'int', 'failures' => 'int', 'error' => 'text?', 'checked_at' => 'int?', 'ok_at' => 'int?', 'item_at' => 'int?', 'created_by' => 'key', 'created_at' => 'int',
                ],
                'index' => [['state_id', 'entity_id'], ['active', 'next_at']],
            ],
            // Was ein Feed schon geliefert hat, damit jeder Beitrag nur einmal erscheint
            'feed_item' => [
                'columns' => ['feed_id' => 'int', 'item' => 'key', 'seen_at' => 'int'],
                'primary' => ['feed_id', 'item'],
            ],
            // Angeschlossene Anwendungen und ihr Ereignisstrom
            'app' => [
                'columns' => [
                    'id' => 'key', 'state_id' => 'key', 'entity_id' => 'key', 'name' => 'string', 'token_hash' => 'key', 'scopes' => 'json', 'topics' => 'json',
                    'webhook_url' => 'text?', 'webhook_secret' => 'text?', 'webhook_cursor' => 'int', 'webhook_failures' => 'int', 'webhook_next_at' => 'int?', 'webhook_error' => 'text?',
                    'active' => 'bool', 'created_at' => 'int', 'last_used_at' => 'int?', 'read_only' => 'bool', 'rate_limit' => 'int',
                    // Eigenes Portal des Staates. NULL steht bei Anwendungen aus älteren Fassungen, siehe Portals::adopt().
                    'portal' => 'bool?',
                    // Wer sie angeschlossen hat, wann zuletzt zugestellt wurde, wie oft hintereinander zu langsam, und ob die Zustellung deshalb ruht
                    'account_id' => 'key?', 'webhook_at' => 'int', 'webhook_slow' => 'int', 'webhook_paused' => 'bool',
                ],
                'primary' => ['id'], 'unique' => [['token_hash']], 'index' => [['state_id']],
            ],
            // Eigene Portale: welche Figur hinter der Nummer eines Bürgers steht. `ref` ist die Prüfsumme der Nummer.
            'portal_person' => [
                'columns' => ['id' => 'key', 'state_id' => 'key', 'owner_id' => 'key', 'ref' => 'key', 'number' => 'string', 'entity_id' => 'key', 'status' => 'key', 'origin' => 'key', 'label' => 'string', 'at' => 'int'],
                'primary' => ['id'], 'unique' => [['owner_id', 'ref']], 'index' => [['entity_id']],
            ],
            // Nachweise unter der Nummer des Portals. Den Nachweis selbst führt `credential`.
            'portal_credential' => [
                'columns' => ['owner_id' => 'key', 'ref' => 'key', 'state_id' => 'key', 'number' => 'string', 'credential_id' => 'key', 'issuer_id' => 'key', 'version' => 'int?', 'digest' => 'key', 'at' => 'int'],
                'primary' => ['owner_id', 'ref'], 'index' => [['credential_id']],
            ],
            'stream' => [
                'columns' => ['id' => 'serial', 'state_id' => 'key', 'topic' => 'key', 'entity_ids' => 'json', 'data' => 'json', 'at' => 'int'],
                'index' => [['state_id', 'id'], ['at']],
            ],
            'job' => [
                'columns' => ['id' => 'serial', 'state_id' => 'key', 'kind' => 'key', 'unique_key' => 'string', 'payload' => 'json', 'run_at' => 'int', 'attempts' => 'int', 'error' => 'text?'],
                'unique' => [['unique_key']], 'index' => [['run_at']],
            ],
            // Regeln für automatische Bearbeitung
            'automation' => [
                'columns' => [
                    'id' => 'key', 'state_id' => 'key', 'title' => 'string', 'type' => 'key', 'on_status' => 'key', 'party_id' => 'key', 'conditions' => 'json', 'action' => 'key', 'data' => 'json',
                    'active' => 'bool', 'created_at' => 'int', 'last_run_at' => 'int?', 'last_error' => 'text?',
                    // Ab wann die Regel in dieser Fassung gilt, und der Durchgang durch Vorgänge, die schon vorher warteten
                    'since' => 'int?', 'backlog' => 'json?',
                ],
                'primary' => ['id'], 'index' => [['state_id', 'type', 'on_status']],
            ],
            'login_code' => [
                'columns' => ['code_hash' => 'key', 'state_id' => 'key', 'entity_id' => 'key', 'client_id' => 'text', 'redirect_uri' => 'text', 'challenge' => 'key', 'nonce' => 'string?', 'scopes' => 'json', 'expires_at' => 'int', 'used_at' => 'int?'],
                'primary' => ['code_hash'],
            ],
            'consent' => [
                'columns' => ['entity_id' => 'key', 'client_hash' => 'key', 'client_id' => 'text', 'client_name' => 'string', 'scopes' => 'json', 'created_at' => 'int', 'last_used_at' => 'int'],
                'primary' => ['entity_id', 'client_hash'],
            ],
            'register' => [
                'columns' => ['id' => 'key', 'state_id' => 'key', 'slug' => 'key', 'title' => 'string', 'description' => 'text', 'public' => 'bool', 'created_at' => 'int', 'changed_at' => 'int?'],
                'primary' => ['id'], 'unique' => [['state_id', 'slug']],
            ],
            'register_item' => [
                'columns' => [
                    'id' => 'key', 'state_id' => 'key', 'register_id' => 'key', 'number' => 'string', 'title' => 'string', 'status' => 'key', 'body' => 'text', 'data' => 'json',
                    'source' => 'string?', 'effective_at' => 'int?', 'created_at' => 'int', 'updated_at' => 'int',
                ],
                'primary' => ['id'], 'unique' => [['register_id', 'source']], 'index' => [['register_id', 'updated_at']],
            ],
            // Leistungen, die Behörden anbieten
            'service' => [
                'columns' => ['id' => 'key', 'state_id' => 'key', 'institution_id' => 'key', 'type' => 'key', 'title' => 'string', 'description' => 'text', 'active' => 'bool', 'sort' => 'int'],
                'primary' => ['id'], 'index' => [['state_id', 'active']],
            ],
            // Auftritt eines Staates: eigene Seiten, dazu Bilder und Schriften
            'site_page' => [
                'columns' => ['state_id' => 'key', 'slug' => 'key', 'title' => 'string', 'body' => 'text', 'public' => 'bool', 'menu' => 'key', 'footer' => 'bool', 'updated_at' => 'int'],
                'primary' => ['state_id', 'slug'],
            ],
            'site_file' => [
                'columns' => ['state_id' => 'key', 'id' => 'key', 'kind' => 'key', 'type' => 'key', 'name' => 'string', 'size' => 'int', 'width' => 'int', 'height' => 'int', 'data' => 'text', 'created_at' => 'int'],
                'primary' => ['state_id', 'id'],
            ],
            'module' => [
                'columns' => ['state_id' => 'key', 'id' => 'key', 'active' => 'bool', 'settings' => 'json', 'version' => 'key'],
                'primary' => ['state_id', 'id'],
            ],
            'directory_item' => [
                'columns' => ['id' => 'key', 'address' => 'string', 'name' => 'string', 'description' => 'text', 'status' => 'key', 'checked_at' => 'int', 'tried_at' => 'int?', 'added_at' => 'int'],
                'primary' => ['id'],
            ],
            'audit' => [
                'columns' => ['id' => 'serial', 'state_id' => 'key', 'account_id' => 'key', 'action' => 'key', 'detail' => 'json', 'at' => 'int'],
                'index' => [['state_id', 'at']],
            ],
            // Zwischenspeicher für Bilder fremder Server, siehe `Services\Pictures`
            'picture' => [
                'columns' => ['id' => 'key', 'url' => 'text', 'host' => 'string', 'type' => 'key', 'version' => 'key', 'width' => 'int', 'height' => 'int', 'size' => 'int', 'content' => 'text?', 'next_at' => 'int', 'used_at' => 'int', 'failures' => 'int'],
                'primary' => ['id'], 'index' => [['next_at'], ['used_at']],
            ],
            // Abrufe bei anderen Servern, die gerade laufen
            'fetch' => ['columns' => ['id' => 'serial', 'pool' => 'key', 'owner' => 'key', 'origin' => 'key', 'until' => 'int'], 'index' => [['until']]],
            'rate' => ['columns' => ['bucket' => 'key', 'hits' => 'int', 'reset_at' => 'int'], 'primary' => ['bucket']],
        ];
    }
}
