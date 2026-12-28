<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/** Setzt an jede Stelle einer fremden Angabe falsche Werte und sammelt, was dabei umfällt. */
trait WrongTypes
{
    /** @return list<array{string, mixed}> jede Stelle einmal durch jeden Wert ersetzt */
    protected static function wrongly(array $data, string $path = '', ?array $values = null): array
    {
        $values ??= [null, true, 7, -1.5, 'x', '', [], ['a'], [['a' => 1]], ['x' => ['y' => 'z']]];
        $list = [];
        foreach ($data as $k => $v) {
            foreach ($values as $value) {
                $copy = $data;
                $copy[$k] = $value;
                $list[] = ["{$path}{$k}=" . \json_encode($value), $copy];
            }
            $copy = $data;
            unset($copy[$k]);
            $list[] = ["{$path}{$k} fehlt", \array_is_list($data) ? \array_values($copy) : $copy];
            if (\is_array($v)) {
                foreach (self::wrongly($v, "{$path}{$k}.", $values) as [$name, $inner]) {
                    $copy = $data;
                    $copy[$k] = $inner;
                    $list[] = [$name, $copy];
                }
            }
        }

        return $list;
    }

    /** @param array<string, true> $errors */
    protected static function tolerates(array &$errors, string $name, callable $f): void
    {
        // WoltLab macht aus jeder Warnung einen Fehler (WCF::handleError).
        \set_error_handler(static fn (int $level, string $text, string $file, int $line) => throw new \ErrorException($text, 0, $level, $file, $line));
        try {
            $f();
        } catch (UserError | ProtocolError) {
        } catch (\Throwable $e) {
            $where = \basename($e->getFile()) . ':' . $e->getLine();
            $errors[$where . ' ' . $e::class . ' ' . \mb_substr($e->getMessage(), 0, 110)] ??= $name;
        } finally {
            \restore_error_handler();
        }
    }
}
