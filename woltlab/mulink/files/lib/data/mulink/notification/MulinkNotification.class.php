<?php

declare(strict_types=1);

namespace wcf\data\mulink\notification;

use wcf\data\DatabaseObject;

/**
 * Mitteilung an ein Konto. Die Bibliothek legt sie an, das Forum stellt sie zusätzlich zu.
 *
 * @property-read int $id
 * @property-read string $account_id
 * @property-read string $state_id
 * @property-read ?string $entity_id
 * @property-read string $kind
 * @property-read string $title
 * @property-read string $body
 * @property-read string $route
 * @property-read int $created_at
 * @property-read ?int $read_at
 */
final class MulinkNotification extends DatabaseObject
{
    protected static $databaseTableName = 'mulink_notification';

    protected static $databaseTableIndexName = 'id';
}
