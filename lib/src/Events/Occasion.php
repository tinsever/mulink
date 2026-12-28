<?php

declare(strict_types=1);

namespace MuLink\Events;

/** Anlass, zu dem Landesnachrichten von selbst entstehen, etwa Ernennungen. Je Anlass wählt der Staat, was damit geschieht. */
final class Occasion
{
    /**
     * @param string $id Kleinbuchstaben, Ziffern und Bindestrich
     * @param string $title Bezeichnung in den Einstellungen
     * @param string $text Erklärung in den Einstellungen
     * @param \Closure $collect `fn(State, int $since): iterable<Story>`, alles seit diesem Zeitpunkt. Sie wird alle paar Minuten gefragt und
     *        liefert dasselbe ruhig mehrfach. Entwürfe lesen alle, die für den Staat veröffentlichen dürfen. Deshalb gehört nur hinein, was
     *        schon öffentlich ist oder jeder sehen darf.
     * @param string $topic Thema des Ereignisses
     * @param \Closure|null $link `fn(Context, string $ref): ?Button`, Verweis auf Vorgang oder Statistik, null: Der Leser darf dort nichts sehen.
     * @param \Closure|null $valid `fn(State, string $ref): bool`, gilt der Entwurf noch? Sonst verfällt er sofort.
     * @param string $module nur, solange der Staat dieses Modul nutzt
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $text,
        public readonly \Closure $collect,
        public readonly string $topic = 'news.article',
        public readonly ?\Closure $link = null,
        public readonly ?\Closure $valid = null,
        public readonly string $module = '',
    ) {
        if (\preg_match('/^[a-z][a-z0-9-]{0,40}$/D', $id) !== 1) {
            throw new \InvalidArgumentException("Der Anlass „{$id}“ braucht eine Kennung aus Kleinbuchstaben, Ziffern und Bindestrichen.");
        }
    }
}
