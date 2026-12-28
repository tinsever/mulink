<?php

declare(strict_types=1);

namespace MuLink\Services;

/**
 * Ein Punkt des Lageberichts: etwas steht still oder läuft bald ab, und jemand muss sich darum kümmern.
 */
final class Alert
{
    /** Schwere → Bezeichnung, dringendste zuerst */
    public const TONES = ['danger' => 'Dringend', 'warning' => 'Bitte ansehen', 'info' => 'Hinweis'];

    /**
     * @param string $id feste Kennung, höchstens 100 Zeichen. Dieselbe Sache trägt immer dieselbe, sonst gilt sie als neu.
     * @param string $text Was ist los, und woran liegt es? Jeder in `$for` liest das, deshalb gehören keine Titel von Vorgängen hinein.
     * @param string $route Seite, auf der sich der Punkt erledigen lässt. Alle, die ihn sehen, müssen sie öffnen dürfen.
     * @param int|null $since seit wann es so ist, null: der Lagebericht merkt sich, wann er den Punkt zuerst sah
     * @param list<array{string, string}> $for Teilnehmer und Befugnis. Wer sie durch ein Amt oder eine Vollmacht hat,
     *        sieht den Punkt ebenso wie die Spielleitung.
     * @param bool $technical Technik des Servers. Dann sehen ihn die Betreiber, nicht die übrige Spielleitung.
     * @param bool $notify ohne: Der Punkt steht nur auf der Übersicht, etwa weil es dazu schon eine eigene Mitteilung gibt
     */
    public function __construct(
        public readonly string $id,
        public readonly string $tone,
        public readonly string $title,
        public readonly string $text,
        public readonly string $route,
        public readonly string $button,
        public readonly ?int $since,
        public readonly array $for = [],
        public readonly bool $technical = false,
        public readonly bool $notify = true,
    ) {
        if (!isset(self::TONES[$tone]) || $id === '' || \strlen($id) > 100) {
            throw new \InvalidArgumentException("Der Punkt „{$id}“ braucht eine Kennung mit höchstens 100 Zeichen und eine bekannte Schwere.");
        }
    }

    public function since(int $since): self
    {
        return new self($this->id, $this->tone, $this->title, $this->text, $this->route, $this->button, $since, $this->for, $this->technical, $this->notify);
    }
}
