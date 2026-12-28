<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

use MuLink\Identity\Entity;
use MuLink\Ui\Button;
use MuLink\Ui\Inline;
use MuLink\Ui\Renderer;
use MuLink\Ui\Text;

/**
 * Darstellung der Bausteine mit den Zeichen der eigenständigen Anwendung.
 */
final class StandaloneRenderer extends Renderer
{
    public function __construct(private readonly string $sprite)
    {
    }

    protected function icon(string $name): string
    {
        return Icons::svg($name, $this->sprite);
    }

    protected function notice(string $text, string $tone, ?Button $action = null): string
    {
        $icon = match ($tone) {
            'success' => 'circle-check', 'warning' => 'triangle-exclamation', 'danger' => 'circle-exclamation', default => 'circle-info',
        };

        return '<div class="mu-notice mu-' . self::e($tone) . '" role="' . ($tone === 'danger' ? 'alert' : 'status') . '"><p>' . $this->icon($icon) . Text::inline($text) . '</p>' . ($action === null ? '' : $this->button($action)) . '</div>';
    }

    protected function emblem(string $src): string
    {
        return Emblem::image($this->c->picture($src), Emblem::size($this->c->node, $src), 'mu-emblem');
    }

    /** Figuren zeigen ihr Bild oder ihre Anfangsbuchstaben, Staaten nur ihr eigenes Wappen, alle anderen ein Zeichen ihrer Art. */
    public function avatar(Entity $entity, string $class = ''): string
    {
        $emblem = $entity->kind === 'state' ? $this->emblem($this->c->stateEmblem($entity->stateId)) : '';
        if ($emblem !== '') {
            return '<span class="mu-emblem-box ' . $class . '">' . $emblem . '</span>';
        }
        if ($entity->isPersonal() || $this->c->picture($entity->text('image')) !== '') {
            return parent::avatar($entity, $class);
        }

        return '<span class="mu-avatar app-avatar-kind ' . $class . '" aria-hidden="true">' . $this->icon(match ($entity->kind) {
            'state' => 'flag', 'company' => 'building', 'bank' => 'vault', 'institution' => 'landmark', default => 'users',
        }) . '</span>';
    }

    /** Marke neben der Überschrift. */
    public function mark(string|Inline $badge): string
    {
        return $badge instanceof Inline ? $this->inline($badge) : $this->badge($badge, 'neutral');
    }
}
