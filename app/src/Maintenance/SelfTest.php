<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Standalone\App;
use MuLink\Standalone\Http\Input;
use MuLink\Standalone\Http\Proxies;
use MuLink\Support\Server;

/**
 * Prüft die Instanz von außen, so wie Partner und Fremde sie sehen.
 *
 * @phpstan-import-type Finding from Requirements
 */
final class SelfTest
{
    /** @var list<Finding> */
    private array $findings = [];

    /** @var list<array{url: string, label: string, expect: string, absent: bool}> */
    private array $probes = [];

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Prüfungen für den Browser, falls sich der Server selbst nicht erreicht.
     *
     * @return list<array{url: string, label: string, expect: string, absent: bool}>
     */
    public function probes(): array
    {
        return $this->probes;
    }

    /** @return list<Finding> */
    public function run(): array
    {
        $this->findings = $this->probes = [];
        $reachable = $this->reachable();
        $this->https();
        $this->proxy();
        $this->dataFolder($reachable);
        if ($reachable) {
            $this->wellKnown();
        } else {
            $this->probes[] = ['url' => $this->app->wellKnown()->url(), 'label' => 'Andere Staaten finden deinen Staat', 'expect' => $this->app->node()->states()->default()->id ?? 'mn_', 'absent' => false];
        }
        $this->operation();
        foreach (Requirements::check($this->app->paths) as $finding) {
            $this->findings[] = $finding;
        }
        $this->files();
        // Handlungsbedarf steht oben, die Reihenfolge innerhalb einer Stufe bleibt.
        $rank = ['danger' => 0, 'warning' => 1, 'info' => 2, 'success' => 3];
        \usort($this->findings, static fn (array $a, array $b): int => $rank[$a['tone']] <=> $rank[$b['tone']]);

        return $this->findings;
    }

    private function add(string $tone, string $title, string $text = ''): void
    {
        $this->findings[] = ['title' => $title, 'tone' => $tone, 'text' => $text];
    }

    private function reachable(): bool
    {
        $url = $this->app->pingUrl();
        \parse_str((string)\parse_url($url, \PHP_URL_QUERY), $query);
        $body = '{"pruefung":"' . \bin2hex(\random_bytes(8)) . '"}';
        $response = SelfRequest::send($url, $body, ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $query['t']]);
        if ($response === null) {
            $this->add('info', 'Der Server erreicht seine eigene Adresse nicht', 'Bei manchen Anbietern ist das gesperrt. Dein Browser übernimmt die Prüfung weiter unten.');

            return false;
        }
        $answer = $response['status'] === 200 ? \json_decode($response['body'], true) : null;
        if (!\is_array($answer) || !isset($answer['version'])) {
            $this->add('danger', 'Die Adresse führt nicht zu dieser Anwendung', $this->app->config->url() . ' antwortet mit HTTP ' . $response['status'] . '. Andere Staaten erreichen dich so nicht.');

            return false;
        }
        $this->add('success', 'Die Adresse ist erreichbar');
        if (($answer['body'] ?? '') !== \hash('sha256', $body)) {
            $this->add('danger', 'Nachrichten kommen verändert an', 'Der Webserver verändert gesendete Daten. Bitte wende dich an deinen Anbieter.');
        }
        if (($answer['authorization'] ?? false) !== true) {
            $this->add('warning', 'Der Kopf Authorization kommt nicht an', 'Angeschlossene Programme können sich so nicht anmelden. Prüfe, ob die mitgelieferte .htaccess im Ordner der Anwendung liegt.');
        }

        return true;
    }

    /** Leitet der Server beliebige Wege an die Anwendung weiter? null: Er kann es nicht selbst prüfen. */
    public static function detectsRewrite(App $app): ?bool
    {
        $url = \str_replace('/index.php?', '/pruefung/umschreiben?', $app->pingUrl());
        $response = SelfRequest::send($url);
        if ($response === null) {
            return null;
        }
        $answer = $response['status'] === 200 ? \json_decode($response['body'], true) : null;

        return \is_array($answer) && isset($answer['version']);
    }

    private function https(): void
    {
        if ($this->app->config->isHttps()) {
            if ($this->app->config->allowsInsecure()) {
                $this->add('warning', 'Ungesicherte Verbindungen sind erlaubt', 'In der Konfigurationsdatei steht allow_insecure auf true. Das ist nur für Tests gedacht.');
            }

            return;
        }
        Input::isLocalHost((string)\preg_replace('#^http://([^/]+).*$#', '$1', $this->app->config->url()))
            ? $this->add('info', 'Testbetrieb ohne HTTPS', 'Diese Adresse ist nur auf deinem Rechner erreichbar.')
            : $this->add('danger', 'HTTPS fehlt', 'Ohne HTTPS können sich andere Staaten nicht verbinden, und Kennwörter sind auf dem Weg lesbar. Schalte bei deinem Anbieter ein Zertifikat ein.');
    }

    private function proxy(): void
    {
        $warning = \PHP_SAPI === 'cli' || Input::isLocalHost((string)\preg_replace('#^https?://([^/]+).*$#', '$1', $this->app->config->url())) ? '' : Proxies::warning();
        if ($warning !== '') {
            $this->add('warning', 'Dieser Server steht hinter einem Vorschaltserver', $warning);
        }
    }

    /** Legt Prüfdateien an und versucht, sie über das Web zu lesen. */
    private function dataFolder(bool $reachable): void
    {
        $base = \rtrim(\str_replace('\\', '/', (string)(\realpath($this->app->paths->root) ?: $this->app->paths->root)), '/');
        $data = \str_replace('\\', '/', (string)(\realpath($this->app->paths->data) ?: $this->app->paths->data));
        if (!\str_starts_with($data . '/', $base . '/')) {
            $this->add('success', 'Der Datenordner liegt außerhalb des Webordners');

            return;
        }
        $open = [];
        foreach (['', 'sicherungen'] as $sub) {
            $dir = $this->app->paths->prepareData($sub);
            $token = \bin2hex(\random_bytes(16));
            $name = 'pruefung-' . \bin2hex(\random_bytes(6)) . ($sub === '' ? '.sqlite' : '.mu');
            if (@\file_put_contents($dir . '/' . $name, $token) === false) {
                continue;
            }
            $url = $this->app->config->url() . \substr($data, \strlen($base)) . ($sub === '' ? '' : '/' . $sub) . '/' . $name;
            if (!$reachable) {
                // Der Hintergrundlauf räumt die Datei später weg.
                $this->probes[] = ['url' => $url, 'label' => $sub === '' ? 'Die Daten sind geschützt' : 'Die Sicherungen sind geschützt', 'expect' => $token, 'absent' => true];
                continue;
            }
            $response = SelfRequest::send($url);
            @\unlink($dir . '/' . $name);
            if ($response !== null && \str_contains($response['body'], $token)) {
                $open[] = $sub;
            }
        }
        if ($open !== []) {
            $this->add('danger', 'Deine Daten sind aus dem Internet abrufbar', 'Der Webserver beachtet die Schutzregeln nicht. Verschiebe den Datenordner aus dem Webordner und trage den neuen Ort in datenordner.php ein. Wie das geht, steht in LIESMICH.txt. Unter nginx hilft auch die mitgelieferte Beispielkonfiguration.');
        } elseif ($reachable) {
            $this->add('success', 'Daten und Sicherungen sind von außen nicht abrufbar');
        }
    }

    private function wellKnown(): void
    {
        $wellKnown = $this->app->wellKnown();
        $check = $wellKnown->check();
        if ($check['ok'] === true) {
            $this->add('success', 'Andere Staaten finden deinen Staat');

            return;
        }
        $hint = $wellKnown->needsFile() ? ' Lege die Datei an wie weiter unten beschrieben.' : '';
        $this->add('danger', 'Andere Staaten finden deinen Staat nicht', $wellKnown->url() . ': ' . $check['text'] . $hint);
    }

    private function operation(): void
    {
        $options = $this->app->options();
        $cron = $this->app->backgroundRun()->cron();
        $this->add($cron['tone'], $cron['title'], $cron['tone'] === 'success' ? '' : $cron['text']);
        if (($options->get('mail')['transport'] ?? 'none') === 'none') {
            $this->add('info', 'E-Mail-Versand ist ausgeschaltet', 'Vergessene Kennwörter setzen nur Betreiber zurück.');
        }
        if ($options->get('backup_interval') === 'off') {
            $this->add('warning', 'Automatische Sicherungen sind ausgeschaltet');
        } elseif ($options->text('backup_error') !== '') {
            $this->add('danger', 'Die letzte automatische Sicherung ist gescheitert', $options->text('backup_error'));
        }
        if (Server::bytes((string)\ini_get('post_max_size')) > 0 && Server::bytes((string)\ini_get('post_max_size')) < 4194304) {
            $this->add('info', 'Kleine Obergrenze für Dateien', 'Der Server nimmt höchstens ' . Backups::limit('post_max_size') . ' auf einmal an.');
        }
    }

    private function files(): void
    {
        $sums = Package::sums($this->app->paths->root);
        if ($sums === []) {
            return;
        }
        $different = Package::differences($this->app->paths->root);
        $different === [] ? $this->add('success', 'Alle Programmdateien sind vollständig') : $this->add('danger', 'Programmdateien fehlen oder sind verändert', \count($different) . ' Dateien weichen ab: ' . \implode(', ', \array_slice($different, 0, 5)) . (\count($different) > 5 ? ' und weitere' : '') . '. Lade das Paket noch einmal vollständig hoch.');
    }

    /** Entfernt Prüfdateien, die der Browser gebraucht hat. */
    public static function cleanup(App $app): void
    {
        foreach (['', 'sicherungen/'] as $sub) {
            foreach (\glob($app->paths->data($sub . 'pruefung-*')) ?: [] as $file) {
                if ((int)@\filemtime($file) < \time() - 900) {
                    @\unlink($file);
                }
            }
        }
    }
}
