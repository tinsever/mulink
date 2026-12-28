<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use wcf\data\ITitledLinkObject;

/**
 * Eintrag im Navigationspfad.
 */
final class MulinkBreadcrumb implements ITitledLinkObject
{
    public function __construct(private readonly string $title, private readonly string $link)
    {
    }

    #[\Override]
    public function getTitle(): string
    {
        return $this->title;
    }

    #[\Override]
    public function getLink(): string
    {
        return $this->link;
    }

    public function __toString(): string
    {
        return $this->title;
    }
}
