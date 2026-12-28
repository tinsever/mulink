<?php

declare(strict_types=1);

namespace MuLink\Support;

/**
 * Liest ein JSON-Objekt aus einer offenen Datei, ohne sie ganz in den Arbeitsspeicher zu holen. Lange Listen der obersten
 * Ebene kommen Element für Element.
 */
final class JsonFile
{
    private const CHUNK = 262144;

    /** So groß darf ein einzelner Wert sein, in Byte. */
    private const MAX_VALUE = 16777216;

    private string $buffer = '';

    private int $at = 0;

    /** @param resource $file */
    public function __construct(private readonly mixed $file)
    {
    }

    /**
     * Alle Felder außer den genannten.
     *
     * @param list<string> $without
     * @return array<string, mixed>
     */
    public function fields(array $without): array
    {
        $found = [];
        foreach ($this->names() as $name) {
            if (\array_key_exists($name, $found)) {
                throw self::broken();
            }
            $found[$name] = \in_array($name, $without, true) ? $this->text(false) : Codec::value($this->text());
        }
        if ($this->next() !== '') {
            throw self::broken();
        }

        return \array_diff_key($found, \array_flip($without));
    }

    /** Die Elemente einer Liste der obersten Ebene. Fehlt das Feld, kommt nichts. @return \Generator<int, mixed> */
    public function items(string $wanted): \Generator
    {
        foreach ($this->names() as $name) {
            if ($name !== $wanted) {
                $this->text(false);
                continue;
            }
            $this->expect('[');
            if ($this->next() === ']') {
                return;
            }
            do {
                yield Codec::value($this->text());
                $more = $this->next() === ',';
                $this->expect($more ? ',' : ']');
            } while ($more);

            return;
        }
    }

    /** Geht die Felder des Objekts durch. Wer ein Feld bekommt, muss den Wert dahinter lesen. @return \Generator<int, string> */
    private function names(): \Generator
    {
        \rewind($this->file);
        $this->buffer = '';
        $this->at = 0;
        $this->expect('{');
        if ($this->next() === '}') {
            $this->at++;

            return;
        }
        do {
            if ($this->next() !== '"') {
                throw self::broken();
            }
            $name = Codec::text(Codec::value($this->text()), 1000);
            $this->expect(':');
            yield $name;
            $more = $this->next() === ',';
            $this->expect($more ? ',' : '}');
        } while ($more);
    }

    /** Der nächste Wert als Text. Mit `$keep` = false wird er nur übersprungen. */
    private function text(bool $keep = true): string
    {
        $this->next();
        $text = '';
        $depth = 0;
        $quoted = false;
        do {
            if ($this->at >= \strlen($this->buffer) && !$this->fill()) {
                throw self::broken();
            }
            $length = \strcspn($this->buffer, $quoted ? '"\\' : ($depth === 0 ? "\"[]{},: \t\r\n" : '"[]{}'), $this->at);
            $sign = $this->buffer[$this->at + $length] ?? '';
            if ($sign === '\\' && !isset($this->buffer[$this->at + $length + 1]) && !$this->fill()) {
                throw self::broken();
            }
            $end = $depth === 0 && !$quoted && $sign !== '' && !\in_array($sign, ['"', '[', '{'], true);
            $length += $end || $sign === '' ? 0 : ($sign === '\\' ? 2 : 1);
            if ($keep) {
                $text .= \substr($this->buffer, $this->at, $length);
                if (\strlen($text) > self::MAX_VALUE) {
                    throw new ProtocolError('too_large', 'Eine Angabe in der Datei ist zu lang.');
                }
            }
            $this->at += $length;
            if ($end) {
                break;
            }
            if ($sign === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted) {
                $depth += ['[' => 1, '{' => 1, ']' => -1, '}' => -1][$sign] ?? 0;
            }
        } while ($quoted || $depth > 0 || $sign === '');

        return $text;
    }

    /** Das nächste Zeichen, das kein Leerraum ist, ohne es zu verbrauchen. Am Ende der Datei leer. */
    private function next(): string
    {
        do {
            $this->at += \strspn($this->buffer, " \t\r\n", $this->at);
        } while (!isset($this->buffer[$this->at]) && $this->fill());

        return $this->buffer[$this->at] ?? '';
    }

    private function expect(string $sign): void
    {
        if ($this->next() !== $sign) {
            throw self::broken();
        }
        $this->at++;
    }

    private function fill(): bool
    {
        $more = (string)\fread($this->file, self::CHUNK);
        $this->buffer = \substr($this->buffer, $this->at) . $more;
        $this->at = 0;

        return $more !== '';
    }

    private static function broken(): ProtocolError
    {
        return new ProtocolError('invalid_request', 'Der Inhalt ist kein gültiges JSON.');
    }
}
