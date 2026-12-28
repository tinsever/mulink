<?php

declare(strict_types=1);

namespace MuLink\Standalone\Maintenance;

use MuLink\Standalone\App;
use MuLink\Support\Codec;

/**
 * Sorgt dafür, dass `/.well-known/mulink.json` im Hauptordner der Domain antwortet, auch wenn die Anwendung in
 * einem Unterordner liegt oder der Server keine Adressen umschreibt.
 */
final class WellKnown
{
    private const FILE = '/.well-known/mulink.json';

    public function __construct(private readonly App $app)
    {
    }

    /** Pfad der Anwendung unterhalb der Domain, leer im Hauptordner. */
    public function basePath(): string
    {
        return \rtrim((string)\parse_url($this->app->config->url(), \PHP_URL_PATH), '/');
    }

    public function url(): string
    {
        return \substr($this->app->config->url(), 0, \strlen($this->app->config->url()) - \strlen($this->basePath())) . self::FILE;
    }

    /** Hauptordner der Domain auf der Platte, wenn er sich bestimmen lässt. */
    private function documentRoot(): ?string
    {
        $root = \str_replace('\\', '/', $this->app->paths->root);
        $base = $this->basePath();
        if ($base === '') {
            return $root;
        }
        if (\str_ends_with($root, $base)) {
            return \substr($root, 0, -\strlen($base));
        }
        $configured = \rtrim(\str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');

        return $configured !== '' && \is_dir($configured) && \is_dir($configured . $base) ? $configured : null;
    }

    public function file(): ?string
    {
        $root = $this->documentRoot();

        return $root === null ? null : $root . self::FILE;
    }

    /** Braucht es eine feste Datei? Im Hauptordner mit umgeschriebenen Adressen antwortet die Anwendung selbst. */
    public function needsFile(): bool
    {
        return $this->basePath() !== '' || !$this->app->usesRewrite();
    }

    /** Ablage im Ordner der Anwendung. Dort suchen andere Staaten, wenn der Hauptordner nichts über den Staat weiß. */
    private function ownFile(): string
    {
        return $this->app->paths->root . self::FILE;
    }

    /** Inhalt der Datei im Hauptordner. */
    public function content(): string
    {
        return Codec::json($this->merged($this->app->node()->states()->hostDocument()));
    }

    /**
     * Auf einer Domain können mehrere Instanzen liegen. Fremde Einträge in der Datei bleiben erhalten.
     *
     * @param array<string, mixed> $own
     * @return array<string, mixed>
     */
    private function merged(array $own): array
    {
        $file = $this->file();
        $existing = $file !== null && \is_file($file) ? \json_decode((string)@\file_get_contents($file), true) : null;
        $address = $this->app->config->address();
        $ids = \array_column($own['states'], 'id');
        foreach (\is_array($existing) && \is_array($existing['states'] ?? null) ? $existing['states'] : [] as $entry) {
            if (!\is_array($entry) || !\is_string($entry['address'] ?? null) || !\is_string($entry['id'] ?? null) || \in_array($entry['id'], $ids, true)) {
                continue;
            }
            $theirs = $entry['address'];
            // Unterhalb der eigenen Adresse liegen eigene weitere Staaten. Gibt es dort einen Ordner, ist es eine andere Instanz.
            if ($theirs === $address || (\str_starts_with($theirs, $address . '/') && !\is_dir($this->app->paths->root . \substr($theirs, \strlen($address))))) {
                continue;
            }
            // Nur ein Staat im Hauptordner selbst darf dort der Standard sein.
            $own['states'][] = ['default' => ($entry['default'] ?? false) === true && !\str_contains($theirs, '/')] + $entry;
        }
        if ($this->basePath() !== '') {
            foreach ($own['states'] as $i => $entry) {
                if (\in_array($entry['id'], $ids, true)) {
                    $own['states'][$i]['default'] = false;
                }
            }
        }

        return $own;
    }

    /** Antwortet unter der Hauptadresse schon eine andere Anwendung, etwa ein Forum? */
    private function servedByOthers(): bool
    {
        $file = $this->file();
        if ($file === null || \is_file($file)) {
            return false;
        }
        $response = SelfRequest::send($this->url());
        $document = $response !== null && $response['status'] === 200 ? \json_decode($response['body'], true) : null;

        return \is_array($document) && isset($document['mulink']) && \array_intersect(\array_column((array)($document['states'] ?? []), 'id'), \array_keys($this->app->node()->states()->all())) === [];
    }

    /**
     * Legt die Datei an oder erneuert sie.
     *
     * @return string 'dynamic': Die Anwendung antwortet selbst, 'written': im Hauptordner angelegt, 'own': im eigenen
     *                Ordner angelegt, 'foreign': Im Hauptordner antwortet eine andere Anwendung, 'failed'
     */
    public function install(): string
    {
        if (!$this->needsFile()) {
            $this->refresh();

            return 'dynamic';
        }
        $foreign = $this->servedByOthers();
        $file = $this->file();
        if (!$foreign && $file !== null && $this->write($file, $this->content())) {
            return 'written';
        }
        // Mit umgeschriebenen Adressen antwortet die Anwendung unter dem eigenen Ordner schon selbst.
        if ($this->basePath() !== '' && !$this->app->usesRewrite() && $this->write($this->ownFile(), Codec::json($this->app->node()->states()->hostDocument()))) {
            return 'own';
        }

        return $foreign ? 'foreign' : 'failed';
    }

    private function write(string $file, string $content): bool
    {
        if ($this->app->node()->states()->all() === []) {
            return false;
        }
        $dir = \dirname($file);
        if (!\is_dir($dir) && !@\mkdir($dir, 0755, true)) {
            return false;
        }
        if (\is_file($file) && @\file_get_contents($file) === $content) {
            return true;
        }
        $temporary = $file . '.' . \bin2hex(\random_bytes(4));
        if (@\file_put_contents($temporary, $content) !== \strlen($content)) {
            @\unlink($temporary);

            return false;
        }
        @\chmod($temporary, 0644);
        if (@\rename($temporary, $file)) {
            return true;
        }
        @\unlink($temporary);

        return false;
    }

    /**
     * Hält vorhandene Dateien aktuell, etwa nach einem Schlüsselwechsel. Auch im Hauptordner nötig: Legt eine zweite
     * Instanz dort eine feste Datei an, verdeckt sie die Antwort der Anwendung.
     */
    public function refresh(): void
    {
        $file = $this->file();
        if ($file !== null && \is_file($file)) {
            $this->write($file, $this->content());
        }
        if ($file !== $this->ownFile() && \is_file($this->ownFile())) {
            $this->write($this->ownFile(), Codec::json($this->app->node()->states()->hostDocument()));
        }
    }

    /** Regel für die .htaccess im Hauptordner. Sie bleibt richtig, wenn sich das Profil ändert. */
    public function redirectRule(): string
    {
        return 'Redirect 302 ' . self::FILE . ' ' . $this->app->config->url() . '/index.php?x=mulink';
    }

    /**
     * Sucht den Staat so, wie es andere tun: zuerst im Hauptordner, dann im Ordner der Anwendung.
     *
     * @return array{ok: bool|null, text: string} null: Der Server konnte es nicht selbst prüfen
     */
    public function check(): array
    {
        $result = $this->checkUrl($this->url());
        if ($result['ok'] === false && $this->basePath() !== '') {
            $own = $this->checkUrl($this->app->config->url() . self::FILE);
            if ($own['ok'] === true) {
                return $own;
            }
        }

        return $result;
    }

    /** @return array{ok: bool|null, text: string} */
    private function checkUrl(string $url): array
    {
        for ($hop = 0; $hop < 4; $hop++) {
            $response = SelfRequest::send($url);
            if ($response === null) {
                return ['ok' => null, 'text' => 'Der Server erreicht seine eigene Adresse nicht.'];
            }
            if (!\in_array($response['status'], [301, 302, 307, 308], true) || ($response['headers']['location'] ?? '') === '') {
                break;
            }
            $url = \MuLink\Http\SafeClient::resolve($url, $response['headers']['location']);
        }
        if ($response['status'] !== 200) {
            return ['ok' => false, 'text' => "Die Adresse antwortet mit HTTP {$response['status']}."];
        }
        $document = \json_decode($response['body'], true);
        $found = \is_array($document) ? \array_column((array)($document['states'] ?? []), null, 'id') : [];
        foreach ($this->app->node()->states()->all() as $state) {
            if (!isset($found[$state->id])) {
                return ['ok' => false, 'text' => "Das Dokument nennt {$state->name} nicht."];
            }
            if (($found[$state->id]['profile'] ?? '') !== $this->app->node()->states()->profileJws($state)) {
                return ['ok' => false, 'text' => "{$state->name}: Das Dokument enthält einen veralteten Stand."];
            }
        }

        return ['ok' => true, 'text' => 'Das Dokument ist erreichbar und aktuell.'];
    }
}
