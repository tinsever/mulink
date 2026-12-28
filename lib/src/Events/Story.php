<?php

declare(strict_types=1);

namespace MuLink\Events;

/** Eine Meldung, die von selbst entsteht. Ihr Text kommt aus festen Satzbausteinen. */
final class Story
{
    /**
     * @param string $key was geschehen ist, eindeutig innerhalb des Anlasses. Dieselbe Sache trägt immer denselben Schlüssel, daran
     *        hängt, dass sie nur einmal erscheint, auch nach dem Einspielen einer Sicherung.
     * @param int $at wann es geschehen ist
     * @param non-empty-list<array{0: string, 1: string, 2?: string}> $variants Fassungen aus Überschrift, Kurzfassung und Text. Platzhalter stehen
     *        in geschweiften Klammern. Welche Fassung erscheint, hängt am Schlüssel und bleibt deshalb gleich.
     * @param array<string, string> $values Platzhalter → Wert
     * @param string $ref worauf die Meldung verweist, für `Occasion::$link` und `Occasion::$valid`, höchstens 200 Zeichen
     * @param array<string, mixed> $data Angaben für Programme. Partner bekommen sie mit der Meldung.
     */
    public function __construct(
        public readonly string $key,
        public readonly int $at,
        public readonly array $variants,
        public readonly array $values = [],
        public readonly string $ref = '',
        public readonly array $data = [],
    ) {
    }

    /** @return array{title: string, summary: string, body: string} */
    public function text(): array
    {
        $variant = $this->variants[\hexdec(\substr(\hash('sha256', $this->key), 0, 6)) % \count($this->variants)];
        $values = [];
        foreach ($this->values as $name => $value) {
            $values['{' . $name . '}'] = $value;
        }
        // Ein Durchgang: Steht in einem Namen selbst ein Platzhalter, bleibt er Text.
        [$title, $summary, $body] = \array_map(static fn (string $text): string => \trim(\strtr($text, $values)), $variant + [2 => '']);

        return ['title' => \mb_strimwidth($title, 0, 200, '…'), 'summary' => \mb_strimwidth($summary, 0, 2000, '…'), 'body' => $body];
    }
}
