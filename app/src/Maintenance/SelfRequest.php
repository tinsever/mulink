<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

/**
 * Ruft die eigene öffentliche Adresse auf. Das Ziel stammt immer aus der Konfiguration, nie aus einer Eingabe.
 */
final class SelfRequest
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}|null null, wenn der Server sich selbst nicht erreicht
     */
    public static function send(string $url, string $body = '', array $headers = [], int $timeout = 6, bool $verify = true): ?array
    {
        if (!self::isPossible()) {
            return null;
        }
        $lines = ['Accept: */*', 'User-Agent: MuLink-Selbsttest'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if (\function_exists('curl_init')) {
            $curl = \curl_init($url);
            $received = [];
            \curl_setopt_array($curl, [
                \CURLOPT_RETURNTRANSFER => true, \CURLOPT_TIMEOUT => $timeout, \CURLOPT_CONNECTTIMEOUT => 4, \CURLOPT_FOLLOWLOCATION => false, \CURLOPT_HTTPHEADER => $lines, \CURLOPT_SSL_VERIFYPEER => $verify, \CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                \CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$received): int {
                    if (\str_contains($line, ':')) {
                        [$name, $value] = \explode(':', $line, 2);
                        $received[\strtolower(\trim($name))] = \trim($value);
                    }

                    return \strlen($line);
                },
            ]);
            if ($body !== '') {
                \curl_setopt($curl, \CURLOPT_POSTFIELDS, $body);
            }
            $content = \curl_exec($curl);
            $status = (int)\curl_getinfo($curl, \CURLINFO_RESPONSE_CODE);

            return $content === false || $status === 0 ? null : ['status' => $status, 'body' => (string)$content, 'headers' => $received];
        }
        $context = \stream_context_create([
            'http' => ['method' => $body === '' ? 'GET' : 'POST', 'header' => $lines, 'content' => $body, 'timeout' => $timeout, 'follow_location' => 0, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify],
        ]);
        $handle = @\fopen($url, 'rb', false, $context);
        if ($handle === false) {
            return null;
        }
        $content = (string)\stream_get_contents($handle, 4194304);
        $received = [];
        $status = 0;
        foreach ((array)(\stream_get_meta_data($handle)['wrapper_data'] ?? []) as $line) {
            if (\preg_match('#^HTTP/\S+ (\d{3})#', (string)$line, $m) === 1) {
                $status = (int)$m[1];
            } elseif (\str_contains((string)$line, ':')) {
                [$name, $value] = \explode(':', (string)$line, 2);
                $received[\strtolower(\trim($name))] = \trim($value);
            }
        }

        return ['status' => $status, 'body' => $content, 'headers' => $received];
    }

    /** Der eingebaute Testserver bearbeitet ohne Zusatzprozesse nur eine Anfrage und würde auf sich selbst warten. */
    public static function isPossible(): bool
    {
        return \PHP_SAPI !== 'cli-server' || (int)\getenv('PHP_CLI_SERVER_WORKERS') > 1;
    }
}
