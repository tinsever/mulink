<?php

declare(strict_types=1);

namespace MuLink\Standalone;

use MuLink\Support\Codec;

/**
 * Die Konfigurationsdatei `daten/config.php`. Sie enthält alles, was vor der Datenbank bekannt sein muss.
 */
final class Configuration
{
    private const GUARD = "<?php\n\n// Konfiguration von µLink. Diese Datei enthält Zugangsdaten und gehört nicht in fremde Hände.\nif (!defined('MULINK')) {\n    http_response_code(404);\n    exit;\n}\n\n";

    /** @param array<string, mixed> $values */
    private function __construct(private readonly string $file, private array $values)
    {
    }

    public static function load(Paths $paths): self
    {
        $file = $paths->data('config.php');
        $values = \is_file($file) ? require $file : [];

        return new self($file, \is_array($values) ? $values : []);
    }

    /** Vorgaben für eine neue Instanz. @param array<string, mixed> $values @return array<string, mixed> */
    public static function fresh(array $values): array
    {
        return $values + [
            'url' => '', 'rewrite' => false, 'secret' => Codec::token(48), 'database' => [], 'cron_key' => Codec::token(24),
            'backup_password' => self::readablePassword(), 'web_update' => true, 'allow_insecure' => false, 'trusted_proxies' => [], 'installed_at' => null,
        ];
    }

    public function exists(): bool
    {
        return $this->values !== [];
    }

    public function isInstalled(): bool
    {
        return ($this->values['installed_at'] ?? null) !== null;
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $this->values[$name] ?? $default;
    }

    public function text(string $name): string
    {
        $value = $this->values[$name] ?? '';

        return \is_string($value) ? $value : '';
    }

    /** @return array<string, mixed> */
    public function database(): array
    {
        return (array)($this->values['database'] ?? []);
    }

    /** Basis aller Adressen ohne Schrägstrich am Ende. */
    public function url(): string
    {
        return \rtrim($this->text('url'), '/');
    }

    /** Adresse der Instanz im Standard: Rechnername und Unterordner. */
    public function address(): string
    {
        return (string)\preg_replace('#^https?://#', '', $this->url());
    }

    public function isHttps(): bool
    {
        return \str_starts_with($this->url(), 'https://');
    }

    public function allowsInsecure(): bool
    {
        return ($this->values['allow_insecure'] ?? false) === true;
    }

    /** Vorschaltserver, denen dieser Server die Angaben über Besucher glaubt. @return list<string> */
    public function trustedProxies(): array
    {
        return \array_values(\array_filter((array)($this->values['trusted_proxies'] ?? []), \is_string(...)));
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        $this->values = $values + $this->values;
        $code = self::GUARD . 'return ' . self::export($this->values) . ";\n";
        self::write($this->file, $code);
    }

    /** Schreibt eine PHP-Datei in einem Zug, damit nie eine halbe Fassung geladen wird. */
    public static function write(string $file, string $content): void
    {
        $temporary = $file . '.' . \bin2hex(\random_bytes(4)) . '.neu.php';
        if (@\file_put_contents($temporary, $content, \LOCK_EX) !== \strlen($content)) {
            @\unlink($temporary);
            throw new \RuntimeException('Die Datei ' . \basename($file) . ' lässt sich nicht schreiben. Prüfe Schreibrechte und Speicherplatz.');
        }
        @\chmod($temporary, 0640);
        if (!@\rename($temporary, $file)) {
            @\unlink($temporary);
            throw new \RuntimeException('Die Datei ' . \basename($file) . ' lässt sich nicht ersetzen. Prüfe die Schreibrechte.');
        }
        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($file, true);
        }
    }

    /** @param array<string, mixed> $values */
    private static function export(array $values, int $depth = 1): string
    {
        $lines = '';
        foreach ($values as $key => $value) {
            $lines .= \str_repeat('    ', $depth) . \var_export($key, true) . ' => ' . (\is_array($value) ? self::export($value, $depth + 1) : ($value === null ? 'null' : \var_export($value, true))) . ",\n";
        }

        return "[\n" . $lines . \str_repeat('    ', $depth - 1) . ']';
    }

    /** Kennwort zum Abschreiben: Gruppen ohne leicht verwechselbare Zeichen, rund 100 Bit. */
    public static function readablePassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $groups = [];
        for ($g = 0; $g < 5; $g++) {
            $group = '';
            for ($i = 0; $i < 4; $i++) {
                $group .= $alphabet[\random_int(0, \strlen($alphabet) - 1)];
            }
            $groups[] = $group;
        }

        return \implode('-', $groups);
    }

    /** Werte, die nie in einem Protokoll stehen dürfen. @return list<string> */
    public function secrets(): array
    {
        return \array_values(\array_filter(
            [$this->text('secret'), $this->text('cron_key'), $this->text('backup_password'), (string)($this->database()['password'] ?? '')],
            static fn (string $v): bool => \strlen($v) >= 4
        ));
    }
}
