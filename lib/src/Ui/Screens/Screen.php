<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Node;
use MuLink\Ui\Ui;

/** Eine Gruppe zusammengehöriger Seiten. */
abstract class Screen
{
    public function __construct(protected readonly Node $node)
    {
    }

    abstract public function register(Ui $ui): void;
}
