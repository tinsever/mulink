<?php

declare(strict_types=1);

namespace MuLink\Mcp;

use MuLink\Apps\Shape;

/**
 * Ein Werkzeug für Programme mit KI. Es ruft immer nur die Schnittstelle auf, nie den Kern.
 */
final class Tool
{
    /**
     * @param string $text wozu das Werkzeug da ist. Das Programm wählt danach aus.
     * @param array<string, array<string, mixed>> $input Angaben wie bei `Apps\Route`
     * @param \Closure(array<string, mixed>, \Closure(string, string, array<string, mixed>=): mixed): mixed $run bekommt die
     *        Angaben und eine Funktion für Aufrufe der Schnittstelle: `$api('GET', 'cases', ['open' => '1'])`
     * @param string $scope Ohne diese Befugnis fehlt das Werkzeug in der Liste. Verbindlich prüft erst die Schnittstelle.
     * @param string $area Ist dieser Bereich aus, fehlt das Werkzeug ebenfalls, siehe `Modules\Areas`
     * @param bool $atState Die Befugnis muss am Staat selbst gelten
     * @param bool $isFinal Die Folgen lassen sich nicht zurücknehmen
     * @param bool $isRepeatable Ein zweiter gleicher Aufruf ändert nichts mehr
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $text,
        public readonly array $input,
        public readonly \Closure $run,
        public readonly bool $isRead = true,
        public readonly string $scope = '',
        public readonly string $area = '',
        public readonly bool $atState = false,
        public readonly bool $isFinal = false,
        public readonly bool $isRepeatable = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function schema(): array
    {
        return Shape::object($this->input, '', false);
    }

    /** Eintrag für `tools/list`. @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'name' => $this->name, 'title' => $this->title, 'description' => $this->text, 'inputSchema' => $this->schema(),
            'annotations' => ['title' => $this->title, 'readOnlyHint' => $this->isRead]
                + ($this->isRead ? [] : ['destructiveHint' => $this->isFinal, 'idempotentHint' => $this->isRepeatable])
                // Fast alles hier kann Inhalte aus anderen Staaten enthalten oder dorthin schicken.
                + ['openWorldHint' => true],
        ];
    }
}
