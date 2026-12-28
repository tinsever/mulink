<?php

declare(strict_types=1);

namespace MuLink\Ui;

use MuLink\Http\Response;

/**
 * Teile innerhalb einer Zeile: Verweise, Marken, Zeiten. Texte werden erst im Renderer maskiert.
 */
final class Inline
{
    /** @param array<string, mixed> $props */
    private function __construct(public readonly string $kind, public readonly array $props)
    {
    }

    /** Verweis auf eine Seite (Route) oder eine vollständige Adresse. @param array<string, string|int> $params */
    public static function link(string $text, string $route, array $params = [], bool $external = false): self
    {
        return new self('link', \compact('text', 'route', 'params', 'external'));
    }

    /** Wie `link()`, aber im Aussehen eines kleinen Knopfes. @param array<string, string|int> $params */
    public static function button(string $text, string $route, array $params = []): self
    {
        return new self('button', \compact('text', 'route', 'params'));
    }

    /** Farben: neutral, info, success, warning, danger */
    public static function badge(string $text, string $tone = 'neutral'): self
    {
        return new self('badge', \compact('text', 'tone'));
    }

    public static function time(int|string|null $time, bool $dateOnly = false): self
    {
        return new self('time', ['time' => $time, 'dateOnly' => $dateOnly]);
    }

    /** Kalendertag, den `Clock::startOf()` oder `Clock::endOf()` in Sekunden übersetzt hat. Er verschiebt sich nicht mit der Zeitzone. */
    public static function day(int $time): self
    {
        return self::time(\gmdate('Y-m-d', $time), true);
    }

    /** Hauptzeile mit kleiner Zusatzzeile. */
    public static function stack(string|self $main, string|self|null $sub): self
    {
        return new self('stack', \compact('main', 'sub'));
    }

    public static function code(string $text): self
    {
        return new self('code', \compact('text'));
    }

    public static function muted(string $text): self
    {
        return new self('muted', \compact('text'));
    }

    public static function strong(string $text): self
    {
        return new self('strong', \compact('text'));
    }

    /** Mehrere Teile nebeneinander. */
    public static function row(string|self ...$parts): self
    {
        return new self('row', ['parts' => $parts]);
    }

    /** Bild einer Figur oder ihre Anfangsbuchstaben, mit Namen. */
    public static function entity(\MuLink\Identity\Entity $entity, bool $link = true): self
    {
        return new self('entity', ['entity' => $entity, 'link' => $link]);
    }

    /** Staat mit Wappen oder Flagge, soweit hinterlegt, und einer Zusatzzeile. */
    public static function state(string $name, string $sub, string $emblem): self
    {
        return new self('state', \compact('name', 'sub', 'emblem'));
    }

    /**
     * Kästchen in einer Zeile, etwa zum Ankreuzen in einer Tabelle. Die Tabelle steht dann in einem Formular.
     *
     * @param string $label steht nur für Vorleseprogramme da
     * @param string $follows Wert eines anderen Kästchens desselben Namens, ohne das dieses keinen Sinn hat
     */
    public static function check(string $name, string $value, string $label, bool $checked = false, string $follows = ''): self
    {
        return new self('check', \compact('name', 'value', 'label', 'checked', 'follows'));
    }

    /** Textfeld in einer Zeile. Beschriftung wie bei `check()`. */
    public static function input(string $name, string $value, string $label, int $max = 120, string $follows = ''): self
    {
        return new self('input', \compact('name', 'value', 'label', 'max', 'follows'));
    }

    /** Knopf in einer Zeile, der sofort ein Formular abschickt. @param array<string, string> $hidden */
    public static function post(string $text, string $route, array $hidden = [], string $style = '', ?string $confirm = null): self
    {
        return new self('post', \compact('text', 'route', 'hidden', 'style', 'confirm'));
    }

    /** Auswahl in einer Zeile. Beschriftung wie bei `check()`. @param array<string, string> $options */
    public static function select(string $name, array $options, string $value, string $label): self
    {
        return new self('select', \compact('name', 'options', 'value', 'label'));
    }

    /** Knopf in einer Zeile, der das Formular um die Tabelle abschickt, samt allen Eingaben. `$label` steht für Vorleseprogramme da. */
    public static function submit(string $text, string $name, string $value, string $label, string $icon = '', bool $disabled = false): self
    {
        return new self('submit', \compact('text', 'name', 'value', 'label', 'icon', 'disabled'));
    }
}
