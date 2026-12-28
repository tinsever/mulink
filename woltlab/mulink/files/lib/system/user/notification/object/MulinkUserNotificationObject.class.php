<?php

declare(strict_types=1);

namespace wcf\system\user\notification\object;

use wcf\data\DatabaseObjectDecorator;
use wcf\data\mulink\notification\MulinkNotification;
use wcf\system\mulink\MulinkAddress;
use wcf\system\WCF;

/**
 * @mixin MulinkNotification
 * @extends DatabaseObjectDecorator<MulinkNotification>
 */
final class MulinkUserNotificationObject extends DatabaseObjectDecorator implements IUserNotificationObject
{
    protected static $baseClass = MulinkNotification::class;

    /** @var array<string, array{name: string, handle: string, is_default: int}>|null */
    private static ?array $states = null;

    #[\Override]
    public function getTitle(): string
    {
        return (string)$this->title;
    }

    #[\Override]
    public function getURL(): string
    {
        $state = $this->state();

        return MulinkAddress::build(MulinkAddress::pageName() . ($state === null || $state['is_default'] ? '' : '/~' . $state['handle']) . '/' . ($this->route === '' ? '' : $this->route . '/'));
    }

    /** Name des Staates, der die Mitteilung verschickt. */
    public function getStateName(): string
    {
        return $this->state()['name'] ?? '';
    }

    /**
     * Die Glocke des Forums erscheint auf jeder Seite. Sie soll dafür nicht den ganzen Knoten laden.
     *
     * @return array{name: string, handle: string, is_default: int}|null
     */
    private function state(): ?array
    {
        if (self::$states === null) {
            self::$states = [];
            $statement = WCF::getDB()->prepare('SELECT id, name, handle, is_default FROM wcf1_mulink_state');
            $statement->execute();
            while ($row = $statement->fetchArray()) {
                self::$states[$row['id']] = $row;
            }
        }

        return self::$states[$this->state_id] ?? null;
    }

    #[\Override]
    public function getAuthorID()
    {
        return null;
    }
}
