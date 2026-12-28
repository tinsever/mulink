<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Ui\Context;

/** Was eine neue Figur in der Wirtschaft als Erstes tun kann. */
final class FirstSteps
{
    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function register(): void
    {
        $this->node->ui()->step('wisim-company', $this->company(...), ['sort' => 50, 'module' => 'wisim']);
    }

    /** @return array{title: string, text: string, route: string, button: string, done: bool}|null */
    private function company(Context $c, Entity $figure): ?array
    {
        return $figure->kind !== 'person' ? null : [
            'title' => 'Unternehmen gründen', 'text' => 'Damit bietest du Waren und Dienste an.', 'route' => 'wirtschaft/unternehmen/neu', 'button' => 'Unternehmen gründen',
            'done' => $this->wisim->companies()->holdings($c->state, $figure->id) !== [],
        ];
    }
}
