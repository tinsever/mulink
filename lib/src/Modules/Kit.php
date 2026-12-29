<?php

declare(strict_types=1);

namespace MuLink\Modules;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Ui\Context;
use MuLink\Ui\Field;

/**
 * Baustein, den die Einrichtung in einem Schritt anlegt, etwa Bank oder Flughafen. Er bringt für jede Angabe einen Vorschlag mit.
 *
 * Die Namen der Felder beginnen mit der Kennung des Bausteins, denn alle stehen in einem Formular.
 */
interface Kit
{
    public function title(): string;

    /** Ein Satz, was man damit macht. */
    public function text(): string;

    /** Seite, auf der Mitglieder den Baustein benutzen. */
    public function route(): string;

    public function isOn(State $state): bool;

    /** Ist alles angelegt, auch wenn der Baustein gerade aus ist? Dann genügt es, ihn wieder einzuschalten. */
    public function isReady(State $state): bool;

    /** Vorschlag je Feld. @return array<string, string> */
    public function defaults(State $state): array;

    /** Felder der Einrichtung. Keines ist Pflicht im Browser, denn sie sind verborgen, solange der Baustein nicht gewählt ist. @return list<Field> */
    public function fields(Context $c): array;

    /** Legt an, was fehlt, und schaltet den Baustein ein. @param array<string, string> $values */
    public function start(State $state, Actor $actor, array $values): void;

    /** Blendet den Baustein aus. Was darin steht, bleibt erhalten. */
    public function stop(State $state): void;

    /** Regler unter „Einstellungen“. @return list<Field> */
    public function controls(Context $c): array;

    public function save(Context $c): void;
}
