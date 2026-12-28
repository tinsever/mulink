<?php

declare(strict_types=1);

namespace MuLink\Storage;

use MuLink\Crypto\SealedStream;
use MuLink\Crypto\Vault;
use MuLink\Support\Codec;
use MuLink\Support\Server;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Eine Sicherung, die von Anfang bis Ende geprüft ist. Ihre Zeilen kommen einzeln aus der Datei und liegen nie alle
 * zugleich im Arbeitsspeicher.
 *
 * Entpackt besteht sie aus Zeilen mit JSON: ein Kopf, dann `[Tabelle, Zeile]`, zum Schluss die Anzahl der Zeilen.
 */
final class BackupFile
{
    private const NAME = 'MuLink-Sicherung ';

    /** Abschnittsweise verschlüsselt, siehe `SealedStream`. Davor stehen 16 Byte Salz. */
    private const MAGIC = self::NAME . "2\n";

    /** Frühere Form: am Stück verschlüsselt. Solche Dateien müssen einmal ganz in den Arbeitsspeicher. */
    private const WHOLE = self::NAME . "1\n";

    private const SALT = 16;

    /** @var array<string, mixed> */
    public readonly array $head;

    /** Anzahl der Zeilen */
    public readonly int $count;

    private string $key = '';

    /** Gepackter Inhalt einer Datei im früheren Format */
    private ?string $whole = null;

    /** @param resource $source Die Datei muss offen bleiben, solange jemand Zeilen liest. */
    public function __construct(private readonly mixed $source, #[\SensitiveParameter] string $password)
    {
        $magic = (string)\stream_get_contents($source, \strlen(self::MAGIC), 0);
        if ($magic === self::WHOLE) {
            $this->whole = $this->openWhole($password);
        } elseif ($magic === self::MAGIC) {
            $this->key = Vault::passwordKey($password, (string)\stream_get_contents($source, self::SALT));
        } elseif (\str_starts_with($magic, self::NAME)) {
            throw new UserError('Die Sicherung stammt aus einer neueren Version. Aktualisiere zuerst die Anwendung.', 'file');
        } else {
            throw new UserError('Das ist keine Sicherung von µLink.', 'file');
        }
        $head = Codec::stored($this->lines()->current());
        if (!\is_string($head['version'] ?? null) || !\is_string($head['time'] ?? null) || !\is_array($head['secrets'] ?? null)) {
            throw self::damaged();
        }
        if (\version_compare($head['version'], Version::NUMBER, '>')) {
            throw new UserError("Die Sicherung stammt aus der neueren Version {$head['version']}. Aktualisiere zuerst die Anwendung.", 'file');
        }
        $this->head = $head;
        // Erst wenn auch die letzte Zeile lesbar ist, darf jemand vorhandene Daten ersetzen.
        $count = 0;
        foreach ($this->rows() as $_) {
            $count++;
        }
        $this->count = $count;
    }

    public static function open(string $path, #[\SensitiveParameter] string $password): self
    {
        return new self(@\fopen($path, 'rb') ?: throw new UserError('Die Datei lässt sich nicht lesen.', 'file'), $password);
    }

    /**
     * Verschlüsselt eine neue Sicherung.
     *
     * @param iterable<string> $lines
     * @return \Generator<int, string>
     */
    public static function seal(iterable $lines, #[\SensitiveParameter] string $password): \Generator
    {
        $salt = \random_bytes(self::SALT);
        yield self::MAGIC . $salt;
        yield from SealedStream::seal(self::pack($lines), Vault::passwordKey($password, $salt));
    }

    /**
     * @param iterable<string> $lines
     * @return \Generator<int, string>
     */
    private static function pack(iterable $lines): \Generator
    {
        $zip = \deflate_init(\ZLIB_ENCODING_GZIP, ['level' => 6]);
        $text = '';
        foreach ($lines as $i => $line) {
            $text .= $i === 0 ? $line : "\n" . $line;
            if (\strlen($text) > 65536) {
                yield (string)\deflate_add($zip, $text, \ZLIB_NO_FLUSH);
                $text = '';
            }
        }
        yield (string)\deflate_add($zip, $text, \ZLIB_FINISH);
    }

    /**
     * Jeder Aufruf liest und prüft die Datei von vorn.
     *
     * @return \Generator<int, array{string, array<string, mixed>, int}> Tabelle, Zeile und deren Länge in der Datei
     */
    public function rows(): \Generator
    {
        $count = -1; // Der Kopf zählt nicht mit.
        $end = null;
        foreach ($this->lines() as $line) {
            if ($end !== null) {
                throw self::damaged();
            }
            if ($count++ < 0) {
                continue;
            }
            $entry = \json_decode($line, true, 64);
            if (\is_array($entry) && \is_int($entry['end'] ?? null)) {
                $end = $entry['end'];
            } elseif (\is_array($entry) && \is_string($entry[0] ?? null) && \is_array($entry[1] ?? null)) {
                yield [$entry[0], $entry[1], \strlen($line)];
            } else {
                throw self::damaged();
            }
        }
        if ($end !== $count - 1) {
            throw self::damaged();
        }
    }

    /** @return \Generator<int, string> */
    private function lines(): \Generator
    {
        $zip = \inflate_init(\ZLIB_ENCODING_GZIP);
        $rest = '';
        foreach ($this->parts() as $part) {
            $text = @\inflate_add($zip, $part);
            if ($text === false) {
                throw self::damaged();
            }
            $lines = \explode("\n", $text);
            $lines[0] = $rest . $lines[0];
            $rest = (string)\array_pop($lines);
            yield from $lines;
        }
        if (\inflate_get_status($zip) !== \ZLIB_STREAM_END) {
            throw self::damaged();
        }
        yield $rest;
    }

    /**
     * Gepackte Daten in kleinen Stücken, denn beim Entpacken wachsen sie bis zum Tausendfachen.
     *
     * @return \Generator<int, string>
     */
    private function parts(): \Generator
    {
        if ($this->whole === null) {
            \fseek($this->source, \strlen(self::MAGIC) + self::SALT);
        }
        foreach ($this->whole === null ? SealedStream::open($this->source, $this->key) : [$this->whole] as $chunk) {
            for ($i = 0, $length = \strlen($chunk); $i < $length; $i += 8192) {
                yield \substr($chunk, $i, 8192);
            }
        }
    }

    private function openWhole(#[\SensitiveParameter] string $password): string
    {
        $size = (int)(\fstat($this->source)['size'] ?? 0);
        $limit = Server::memory();
        if ($limit !== null && \memory_get_usage() + 2 * $size + 16777216 > $limit) {
            throw new UserError(
                'Diese Sicherung ist noch im früheren Format. Zum Einspielen braucht PHP dafür etwa ' . (int)\ceil((\memory_get_usage() + 2 * $size) / 1048576 + 16) . ' MB Arbeitsspeicher, erlaubt sind '
                . \intdiv($limit, 1048576) . ' MB. Erhöhe memory_limit in den Einstellungen von PHP.',
                'file'
            );
        }
        $key = Vault::passwordKey($password, (string)\stream_get_contents($this->source, self::SALT));
        $nonce = (string)\stream_get_contents($this->source, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return Vault::openWhole((string)\stream_get_contents($this->source), $nonce, $key);
    }

    private static function damaged(): UserError
    {
        return new UserError('Die Sicherung ist beschädigt oder unvollständig.', 'file');
    }
}
