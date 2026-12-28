<?php

declare(strict_types=1);

namespace MuLink\Support;

use MuLink\Identity\Entity;

/**
 * Verständlicher Fehler für die Oberfläche. Mit Feldname erscheint er am Eingabefeld.
 */
final class UserError extends \RuntimeException
{
    /** Figur desselben Kontos, die hier Zugriff hätte. Die Fehlerseite bietet den Wechsel an. */
    public ?Entity $figure = null;

    /** @param string|null $errorCode Kürzel aus Kapitel 04, das eine Anwendung über die Schnittstelle bekommt */
    public function __construct(string $message, public readonly ?string $field = null, public readonly int $status = 422, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }

    /** Scheitert ein eigener Schritt an einer Regel des Protokolls, sieht der Mensch den Text und eine Anwendung das Kürzel. */
    public static function from(ProtocolError $error): self
    {
        return new self($error->getMessage(), isset($error->details['field']) ? (string)$error->details['field'] : null, 422, $error->errorCode);
    }

    public static function notFound(string $what = 'Diese Seite'): self
    {
        return new self($what . ' wurde nicht gefunden.', null, 404);
    }

    public static function denied(string $why = 'Dafür fehlt dir die Berechtigung.'): self
    {
        return new self($why, null, 403);
    }

    public static function otherFigure(string $what, Entity $figure): self
    {
        $error = self::denied("{$what} gehört zu deiner Figur „{$figure->name}“.");
        $error->figure = $figure;

        return $error;
    }
}
