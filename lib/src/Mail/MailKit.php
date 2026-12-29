<?php

declare(strict_types=1);

namespace MuLink\Mail;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Modules\Areas;
use MuLink\Modules\Kit;
use MuLink\Node;
use MuLink\Ui\Context;

/** Baustein „Post“. Er braucht keine Angaben, denn jedes Mitglied hat schon ein Postfach. */
final class MailKit implements Kit
{
    public function __construct(private readonly Node $node)
    {
    }

    public function title(): string
    {
        return 'Post';
    }

    public function text(): string
    {
        return 'Briefe an Mitglieder und in andere Länder.';
    }

    public function route(): string
    {
        return 'post';
    }

    public function isOn(State $state): bool
    {
        return $this->node->areas()->isBuiltin($state, 'mail');
    }

    public function isReady(State $state): bool
    {
        return true;
    }

    public function defaults(State $state): array
    {
        return [];
    }

    public function fields(Context $c): array
    {
        return [];
    }

    public function start(State $state, Actor $actor, array $values): void
    {
        $this->node->areas()->save($state, ['mail' => ['mode' => Areas::BUILTIN]]);
    }

    public function stop(State $state): void
    {
        $this->node->areas()->save($state, ['mail' => ['mode' => Areas::OFF]]);
    }

    public function controls(Context $c): array
    {
        return [];
    }

    public function save(Context $c): void
    {
    }
}
