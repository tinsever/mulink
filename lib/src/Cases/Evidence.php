<?php

declare(strict_types=1);

namespace MuLink\Cases;

use MuLink\Crypto\Jws;
use MuLink\Crypto\KeyLog;
use MuLink\Node;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\JsonFile;
use MuLink\Support\ProtocolError;
use MuLink\Version;

/**
 * Prüft Belegdateien. Dafür muss keiner der beteiligten Server erreichbar sein.
 */
final class Evidence
{
    /** So viele Schritte und Probleme nennt das Ergebnis einer Prüfung. Geprüft werden alle. */
    private const MAX_STEPS = 500;

    private const MAX_PROBLEMS = 100;

    /** Umfang der Schritte im Ergebnis nach `Codec::weight()` */
    private const MAX_WEIGHT = 8388608;

    public function __construct(private readonly Node $node)
    {
    }

    /**
     * Schreibt eine Belegdatei. Ein langer Vorgang passt nicht in den Arbeitsspeicher, deshalb geht jeder Eintrag einzeln hinein.
     *
     * @param array<string, mixed> $head Felder vor den Einträgen
     * @param iterable<string> $entries
     * @param iterable<array{message: string, receipt: string}> $receipts
     * @return resource
     */
    public function write(array $head, iterable $entries, iterable $receipts): mixed
    {
        $file = \fopen('php://temp', 'w+b');
        $head = ['mulink' => Version::PROTOCOL, 'kind' => 'evidence'] + $head + ['exportedAt' => $this->node->clock->iso()];
        \fwrite($file, \substr(Codec::json($head), 0, -1));
        $used = [];
        $note = static function (Jws $jws) use (&$used): void {
            $time = self::time($jws);
            [$from, $to] = $used[$jws->signer()][$jws->keyName()] ?? [$time, $time];
            $used[$jws->signer()][$jws->keyName()] = [\min($from, $time), \max($to, $time)];
        };
        $list = static function (string $name, iterable $items, callable $sign) use ($file): void {
            \fwrite($file, ",\"{$name}\":[");
            $comma = '';
            foreach ($items as $item) {
                \fwrite($file, $comma . Codec::json($item));
                $comma = ',';
                $sign($item);
            }
            \fwrite($file, ']');
        };
        $list('entries', $entries, static function (string $entry) use ($note): void {
            $jws = Jws::parse($entry, Jws::ENTRY);
            $note($jws);
            $note(Jws::parse($jws->payload['step'], Jws::STEP));
        });
        $list('receipts', $receipts, static function (array $pair) use ($note): void {
            $note(Jws::parse($pair['message'], Jws::MESSAGE));
            $note(Jws::parse($pair['receipt'], Jws::RECEIPT));
        });
        \fwrite($file, ',"keyLogs":' . Codec::json($this->keyLogs($used) ?: new \stdClass()) . '}');
        \rewind($file);

        return $file;
    }

    /**
     * Schlüsselakten aller Unterzeichner. Ein Staat könnte einen Schlüssel später rückdatiert zurückziehen und so alte
     * Unterschriften entwerten. Deshalb gilt der neueste Stand der Akte, zu dem alle Unterschriften passen.
     *
     * @param array<string, array<string, array{int, int}>> $used Staat → Schlüssel → früheste und späteste Unterschrift
     * @return array<string, list<string>>
     */
    private function keyLogs(array $used): array
    {
        $logs = [];
        foreach ($used as $id => $keys) {
            $entries = $this->node->discovery()->known($id)?->keys->entries;
            if ($entries === null) {
                continue;
            }
            $logs[$id] = $entries;
            for ($count = \count($entries); $count > 0; $count--) {
                $log = KeyLog::verify($id, \array_slice($entries, 0, $count));
                foreach ($keys as $name => [$from, $to]) {
                    if (!$log->covers((string)$name, $from, $to)) {
                        continue 2;
                    }
                }
                $logs[$id] = $log->entries;
                break;
            }
        }

        return $logs;
    }

    private static function time(Jws $jws): int
    {
        return Clock::parse($jws->payload['time'] ?? null);
    }

    /**
     * Prüft eine Belegdatei von beliebiger Länge.
     *
     * @param resource $file
     * @return array<string, mixed> wie `verify()`
     */
    public function verifyFile(mixed $file): array
    {
        $json = new JsonFile($file);

        return $this->check($json->fields(['entries', 'receipts']), $json->items('entries'), $json->items('receipts'));
    }

    /**
     * @param array<string, mixed> $file
     * @return array{valid: bool, title: string, type: string, status: ?string, definition: ?Definition, count: int, steps: list<array<string, mixed>>, signers: array<string, array{name: ?string, known: bool, matches: bool}>, receipts: int, problems: list<string>, notes: list<string>}
     */
    public function verify(array $file): array
    {
        if (!\is_array($file['entries'] ?? null)) {
            throw new ProtocolError('invalid_data', 'Das ist keine Belegdatei von µLink.');
        }

        return $this->check($file, $file['entries'], \is_array($file['receipts'] ?? null) ? $file['receipts'] : []);
    }

    /**
     * @param array<string, mixed> $file
     * @param iterable<mixed> $entries
     * @param iterable<mixed> $given
     * @return array<string, mixed>
     */
    private function check(array $file, iterable $entries, iterable $given): array
    {
        $problems = [];
        $problem = static function (string $text) use (&$problems): void {
            if (\count($problems) < self::MAX_PROBLEMS) {
                $problems[] = $text;
            } else {
                $problems[self::MAX_PROBLEMS] = 'Nach so vielen Problemen endet die Prüfung. Der Rest der Datei ist ungeprüft.';
            }
        };
        $notes = [];
        $steps = [];
        $signers = [];
        $logs = [];
        $receipts = 0;
        if (($file['kind'] ?? null) !== 'evidence' || !Version::supports($file['mulink'] ?? null) || !\is_array($file['keyLogs'] ?? null)) {
            throw new ProtocolError('invalid_data', 'Das ist keine Belegdatei von µLink.');
        }
        $isHopeless = static function () use (&$problems): bool {
            return \count($problems) > self::MAX_PROBLEMS;
        };
        foreach ($file['keyLogs'] as $id => $keyLog) {
            if ($isHopeless()) {
                break;
            }
            try {
                $logs[$id] = KeyLog::verify((string)$id, $keyLog);
                $known = $this->node->discovery()->known((string)$id);
                $matches = $known === null || $known->keys->continues($logs[$id]) || $logs[$id]->continues($known->keys);
                $signers[$id] = ['name' => $known?->name, 'known' => $known !== null, 'matches' => $matches];
                if (!$matches) {
                    $problem("{$known->name}: Die Schlüsselakte im Beleg weicht von der hier bekannten Akte ab.");
                }
            } catch (ProtocolError $e) {
                $problem('Schlüsselakte ' . \mb_substr((string)$id, 0, 60) . ": {$e->getMessage()}");
            }
        }
        $check = function (Jws $jws, string $claimed) use ($logs, &$notes): void {
            // Die Angabe im Inhalt muss zum Unterzeichner passen, sonst spräche einer im Namen des anderen.
            if (($jws->payload[$claimed] ?? null) !== $jws->signer()) {
                throw new ProtocolError('invalid_signature', 'Die Unterschrift stammt nicht von dem Staat, der im Inhalt steht.');
            }
            $log = $logs[$jws->signer()] ?? throw new ProtocolError('unknown_key', 'Die Schlüsselakte des Unterzeichners fehlt im Beleg.');
            $log->check($jws, self::time($jws));
            if ($log->isRevoked($jws->keyName()) || $this->node->discovery()->known($jws->signer())?->keys->isRevoked($jws->keyName()) === true) {
                $notes[$jws->header['kid']] = "Der Schlüssel {$jws->header['kid']} wurde später widerrufen. Allein mit ihm ist nichts bewiesen. Frag beim Unterzeichner nach.";
            }
        };
        $previous = null;
        $definition = null;
        $case = null;
        $files = [];
        $n = 0;
        $weight = 0;
        foreach ($isHopeless() ? [] : $entries as $compact) {
            if ($isHopeless()) {
                break;
            }
            $n++;
            try {
                $entry = Jws::parse($compact, Jws::ENTRY);
                $step = Jws::parse($entry->payload['step'] ?? null, Jws::STEP);
                $check($entry, 'host');
                $check($step, 'author');
                foreach ([$logs[$step->signer()], $this->node->discovery()->known($step->signer())?->keys] as $log) {
                    $log?->checkRecorded($step, self::time($entry));
                }
                if (($entry->payload['seq'] ?? null) !== $n || ($entry->payload['prev'] ?? null) !== $previous || ($step->payload['case'] ?? null) !== ($file['case'] ?? null) || ($entry->payload['case'] ?? null) !== ($file['case'] ?? null)) {
                    throw new ProtocolError('conflict', 'Der Eintrag schließt nicht an den vorigen an.');
                }
                $content = $this->node->cases()->readStep($step);
                $definition ??= $this->definition($content, $file, $notes);
                foreach ([$content, $entry->payload] as $part) {
                    if (($part['type'] ?? null) !== $definition->type() || ($part['version'] ?? null) !== $definition->version()) {
                        throw new ProtocolError('conflict', 'Eintrag und Schritt nennen verschiedene Vorgangsarten.');
                    }
                }
                $case = $this->replay($case, $definition, $content, $entry, static fn (string $digest): bool => isset($files[$digest]));
                foreach (Fields::attached($definition->action($content['action'])['fields'] ?? [], $content['data']) as [, $attached]) {
                    $files[$attached['digest']] = true;
                }
                $weight += $weight > self::MAX_WEIGHT ? 0 : Codec::weight(Codec::json($content['data']));
                if (\count($steps) >= self::MAX_STEPS || $weight > self::MAX_WEIGHT) {
                    continue;
                }
                $steps[] = [
                    'seq' => $n, 'action' => $step->payload['action'], 'actor' => $step->payload['actor'], 'author' => $step->signer(), 'time' => $step->payload['time'], 'recorded' => $entry->payload['time'],
                    'host' => $entry->signer(), 'status' => $entry->payload['status'], 'data' => $step->payload['data'], 'title' => $n === 1 ? $case->title : null,
                ];
            } catch (ProtocolError $e) {
                $problem("Eintrag {$n}: {$e->getMessage()}");
            } finally {
                $previous = \is_string($compact) ? Codec::digest($compact) : null;
            }
        }
        $number = 0;
        foreach ($isHopeless() ? [] : $given as $pair) {
            if ($isHopeless()) {
                break;
            }
            $number++;
            try {
                $message = Jws::parse(\is_array($pair) ? $pair['message'] ?? null : null, Jws::MESSAGE);
                $receipt = Jws::parse(\is_array($pair) ? $pair['receipt'] ?? null : null, Jws::RECEIPT);
                $check($message, 'from');
                $check($receipt, 'from');
                $m = $message->payload;
                $r = $receipt->payload;
                if (($r['digest'] ?? null) !== $message->digest() || ($r['message'] ?? null) !== ($m['id'] ?? '') || $r['from'] !== ($m['to'] ?? null) || ($r['to'] ?? null) !== $m['from']) {
                    throw new ProtocolError('conflict', 'Quittung und Nachricht gehören nicht zusammen.');
                }
                // Auch eine Ablehnung ist unterschrieben, sie belegt aber keine Zustellung.
                $receipts += ($r['status'] ?? null) === 'accepted' ? 1 : 0;
            } catch (ProtocolError $e) {
                $problem("Quittung {$number}: {$e->getMessage()}");
            }
        }

        return [
            'valid' => $problems === [] && ($n > 0 || $receipts > 0), 'title' => Codec::text($file['title'] ?? null, 200), 'type' => $definition?->type() ?? Codec::text($file['type'] ?? null, 200), 'status' => $case?->status, 'definition' => $definition, 'count' => $n, 'steps' => $steps,
            'signers' => $signers, 'receipts' => $receipts, 'problems' => $problems, 'notes' => \array_values($notes),
        ];
    }

    /**
     * Maßgeblich ist die eigene Fassung einer Standardvorgangsart, nie die aus der Datei. Mit Namensraum zählt die
     * unterschriebene aus dem ersten Schritt.
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed> $file
     * @param array<string, string> $notes
     */
    private function definition(array $step, array $file, array &$notes): Definition
    {
        $definition = $this->node->definitions()->forStep($step);
        if ($definition !== null) {
            return $definition;
        }
        $definition = !\str_contains($step['type'], ':') && \is_array($file['definition'] ?? null) ? Definition::from($file['definition']) : null;
        if ($definition === null || $definition->type() !== $step['type'] || $definition->version() !== $step['version']) {
            throw new ProtocolError('unsupported', "Die Vorgangsart {$step['type']} in Version {$step['version']} ist hier nicht bekannt.");
        }
        $notes['definition'] = 'Die Vorgangsart ist hier nicht bekannt. Geprüft wurde mit der Beschreibung aus der Datei.';

        return $definition;
    }

    /**
     * Rechnet den Vorgang nach. So fällt auf, wenn der protokollführende Staat einen Zustand behauptet, der sich aus
     * den Schritten nicht ergibt.
     *
     * @param array<string, mixed> $step
     * @param callable(string): bool $hasFile
     */
    private function replay(?CaseFile $case, Definition $definition, array $step, Jws $entry, callable $hasFile): CaseFile
    {
        $host = $entry->signer();
        if ($case === null ? $step['action'] !== 'open' || $this->node->cases()->hostOf($definition, $step) !== $host : $case->hostId !== $host) {
            throw new ProtocolError('conflict', 'Der Eintrag stammt nicht vom protokollführenden Staat.');
        }
        [$status, $progress, $record] = $this->node->cases()->evaluate($definition, $case, $step, $hasFile);
        if ($status !== ($entry->payload['status'] ?? null)) {
            throw new ProtocolError('conflict', 'Der behauptete Zustand folgt nicht aus der Vorgangsart.');
        }
        $at = self::time($entry);

        return new CaseFile(
            $host,
            $step['case'],
            $definition,
            $case->title ?? $step['title'],
            $status,
            $definition->isFinal($status),
            $host,
            true,
            $case->parties ?? $step['parties'],
            $record,
            $progress,
            $entry->payload['seq'],
            $entry->digest(),
            null,
            null,
            null,
            $case->openedAt ?? $at,
            $at
        );
    }
}
