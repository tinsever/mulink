<?php

declare(strict_types=1);

namespace MuLink\Ui;

/**
 * Eingabefeld. Typen: text, textarea, number, date, datetime, select, radio, checkbox, checks, file, password, entity,
 * hidden, money, rows, static.
 */
final class Field
{
    /** @param array<string, mixed> $props */
    private function __construct(public readonly string $type, public readonly string $name, public readonly string $label, public array $props = [])
    {
    }

    /** @param array<string, mixed> $props help, required, max, placeholder, autocomplete, rows, options, multiple, code, settled … */
    public static function make(string $type, string $name, string $label, mixed $value = null, array $props = []): self
    {
        return new self($type, $name, $label, ['value' => $value] + $props);
    }

    /** @param array<string, mixed> $props */
    public static function text(string $name, string $label, mixed $value = '', array $props = []): self
    {
        return self::make('text', $name, $label, $value, $props);
    }

    /** @param array<string, mixed> $props */
    public static function textarea(string $name, string $label, mixed $value = '', array $props = []): self
    {
        return self::make('textarea', $name, $label, $value, $props);
    }

    /**
     * @param array<int|string, string|array<string, string>> $options Wert → Bezeichnung, verschachtelt als Gruppe
     * @param array<string, mixed> $props
     */
    public static function select(string $name, string $label, array $options, mixed $value = '', array $props = []): self
    {
        return self::make('select', $name, $label, $value, ['options' => $options] + $props);
    }

    /** Auswahlknöpfe, auf Wunsch mit Erklärung und Bild (Daten-URI). @param array<string, string|array{0: string, 1: string, 2?: string}> $options @param array<string, mixed> $props */
    public static function radio(string $name, string $label, array $options, mixed $value = '', array $props = []): self
    {
        return self::make('radio', $name, $label, $value, ['options' => $options] + $props);
    }

    /** @param array<string, mixed> $props */
    public static function checkbox(string $name, string $label, bool $value = false, array $props = []): self
    {
        return self::make('checkbox', $name, $label, $value, $props);
    }

    /** Mehrere Kästchen, Werte kommen als Liste. @param array<string, string> $options @param list<string> $value @param array<string, mixed> $props */
    public static function checks(string $name, string $label, array $options, array $value = [], array $props = []): self
    {
        return self::make('checks', $name, $label, $value, ['options' => $options] + $props);
    }

    public static function hidden(string $name, string $value): self
    {
        return self::make('hidden', $name, '', $value);
    }

    /** Teilnehmer, eingegeben als Adresse mit Vorschlägen. @param array<string, mixed> $props kinds, multiple */
    public static function entity(string $name, string $label, mixed $value = '', array $props = []): self
    {
        return self::make('entity', $name, $label, $value, $props);
    }

    /** @param array<string, mixed> $props */
    public static function file(string $name, string $label, array $props = []): self
    {
        return self::make('file', $name, $label, null, $props);
    }
}
