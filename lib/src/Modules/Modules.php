<?php

declare(strict_types=1);

namespace MuLink\Modules;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Services\Stream;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Findet und lädt Module. Jeder Staat schaltet sie einzeln ein.
 */
final class Modules
{
    /** @var array<string, Module>|null */
    private ?array $modules = null;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $status = [];

    /** @var array<string, string> Fehler beim Laden */
    public array $errors = [];

    public function __construct(private readonly Node $node)
    {
    }

    /** @return array<string, Module> */
    public function all(): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }
        $this->modules = [];
        foreach ($this->node->config->moduleDirs as $dir) {
            $dir = \rtrim($dir, '/');
            foreach (\is_file($dir . '/module.json') ? [$dir . '/module.json'] : (\glob($dir . '/*/module.json') ?: []) as $file) {
                try {
                    $this->load($file);
                } catch (\Throwable $e) {
                    $this->fail(\basename(\dirname($file)), $e);
                }
            }
        }
        foreach ($this->inOrder() as $id => $module) {
            try {
                $module->boot();
            } catch (\Throwable $e) {
                // Ein fehlerhaftes Modul darf nicht die ganze Instanz lahmlegen.
                unset($this->modules[$id]);
                $this->fail($id, $e);
            }
        }

        return $this->modules;
    }

    /** Ein Modul startet nach denen, auf denen es aufbaut, gleich in welchem Ordner sie liegen. @return array<string, Module> */
    private function inOrder(): array
    {
        $ordered = [];
        $visit = function (string $id) use (&$visit, &$ordered): void {
            static $open = [];
            if (isset($ordered[$id]) || isset($open[$id]) || !isset($this->modules[$id])) {
                return;
            }
            $open[$id] = true;
            foreach ((array)($this->modules[$id]->manifest['needs'] ?? []) as $needed) {
                $visit((string)$needed);
            }
            $ordered[$id] = $this->modules[$id];
        };
        foreach (\array_keys($this->modules) as $id) {
            $visit((string)$id);
        }

        return $ordered;
    }

    private function fail(string $id, \Throwable $e): void
    {
        $this->errors[$id] = $e->getMessage();
        $this->node->log($e);
    }

    private function load(string $file): void
    {
        $manifest = Codec::object((string)\file_get_contents($file));
        $id = $manifest['id'] ?? null;
        if (!\is_string($id) || \preg_match('/^[a-z][a-z0-9-]{1,60}$/', $id) !== 1 || !\is_string($manifest['title'] ?? null) || !\is_string($manifest['version'] ?? null)) {
            throw new \RuntimeException('In module.json fehlen id, title oder version.');
        }
        if (isset($this->modules[$id])) {
            throw new \RuntimeException("Das Modul {$id} ist doppelt vorhanden.");
        }
        if (\version_compare(Version::NUMBER, (string)($manifest['requires'] ?? '0.9.0'), '<')) {
            throw new \RuntimeException("Das Modul braucht µLink {$manifest['requires']} oder neuer.");
        }
        $path = \dirname($file);
        $class = PlainModule::class;
        if (isset($manifest['class'])) {
            $prefix = \rtrim((string)($manifest['namespace'] ?? ''), '\\') . '\\';
            $source = $path . '/' . \trim((string)($manifest['source'] ?? 'src'), '/');
            \spl_autoload_register(static function (string $name) use ($prefix, $source): void {
                if (\str_starts_with($name, $prefix)) {
                    $target = $source . '/' . \str_replace('\\', '/', \substr($name, \strlen($prefix))) . '.php';
                    if (\is_file($target)) {
                        require_once $target;
                    }
                }
            });
            $class = $prefix . $manifest['class'];
            if (!\is_subclass_of($class, Module::class)) {
                throw new \RuntimeException("Die Klasse {$class} fehlt oder erweitert MuLink\\Modules\\Module nicht.");
            }
        }
        $module = new $class($this->node, $manifest, $path);
        foreach (\glob($path . '/types/*.json') ?: [] as $type) {
            $this->node->definitions()->register(Codec::object((string)\file_get_contents($type)), $id);
        }
        $this->modules[$id] = $module;
    }

    public function find(string $id): ?Module
    {
        return $this->all()[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    private function status(State $state): array
    {
        if (!isset($this->status[$state->id])) {
            $this->status[$state->id] = [];
            foreach ($this->node->db->all('SELECT * FROM {module} WHERE state_id = ?', [$state->id]) as $row) {
                $row['settings'] = Codec::stored($row['settings']);
                $this->status[$state->id][$row['id']] = $row;
            }
        }

        return $this->status[$state->id];
    }

    public function isActive(State $state, string $id): bool
    {
        return isset($this->all()[$id]) && (bool)($this->status($state)[$id]['active'] ?? false);
    }

    /** @return array<string, Module> */
    public function active(State $state): array
    {
        return \array_filter($this->all(), fn (Module $m): bool => $this->isActive($state, $m->id()));
    }

    /** Module, auf denen dieses aufbaut. @return array<string, string> Kennung → Name */
    public function needs(string $id): array
    {
        $needs = \array_map(\strval(...), (array)($this->find($id)?->manifest['needs'] ?? []));

        return \array_combine($needs, \array_map(fn (string $needed): string => (string)($this->find($needed)?->manifest['title'] ?? $needed), $needs));
    }

    /**
     * Schaltet ein Modul ein, vorher alle, auf denen es aufbaut.
     *
     * @return list<string> Namen der Module, die dafür dazukamen
     */
    public function enable(State $state, string $id): array
    {
        $added = [];
        foreach ($this->needs($id) as $needed => $title) {
            if ($needed !== $id && $this->find($needed) !== null && !$this->isActive($state, $needed)) {
                \array_push($added, ...$this->enable($state, $needed));
                $added[] = $title;
            }
        }
        if (!$this->isActive($state, $id)) {
            $this->setActive($state, $id, true);
        }

        return $added;
    }

    public function setActive(State $state, string $id, bool $active): void
    {
        $module = $this->find($id) ?? throw UserError::notFound('Das Modul');
        foreach ($active ? $this->needs($id) : [] as $needed => $title) {
            if (!$this->isActive($state, $needed)) {
                throw new UserError("Schalte zuerst das Modul „{$title}“ ein.");
            }
        }
        $missing = $active ? $this->node->areas()->missingFor($state, $module) : [];
        if ($missing !== []) {
            throw new UserError("„{$module->manifest['title']}“ braucht einen eingebauten Bereich: " . \implode(', ', $missing) . '. Stelle ihn zuerst unter „Bereiche“ auf „Eingebaut“.');
        }
        foreach ($active ? [] : $this->active($state) as $other) {
            if (\array_key_exists($id, $this->needs($other->id()))) {
                throw new UserError("Schalte zuerst das Modul „{$other->manifest['title']}“ aus. Es baut auf diesem auf.");
            }
        }
        $this->node->stream()->switching($state, fn () => $this->save($state, $id, ['active' => $active, 'version' => $module->manifest['version']]));
        $this->node->ui()->forget();
        $this->node->events()->pauseModule($state);
        if ($active) {
            $module->activate($state);
        }
        $this->node->states()->publish($state->id);
        $this->node->peers()->announceProfile($this->node->states()->get($state->id));
        $this->node->flush();
    }

    /** @return array<string, mixed> */
    public function settings(State $state, string $id): array
    {
        return ($this->status($state)[$id]['settings'] ?? []) + (array)($this->find($id)?->manifest['defaults'] ?? []);
    }

    /** @param array<string, mixed> $settings */
    public function saveSettings(State $state, string $id, array $settings): void
    {
        $this->save($state, $id, ['settings' => $settings === [] ? '{}' : $settings]);
    }

    /** @param array<string, mixed> $set */
    private function save(State $state, string $id, array $set): void
    {
        $this->node->db->insertIfMissing('module', ['state_id' => $state->id, 'id' => $id, 'active' => false, 'settings' => '{}', 'version' => '']);
        $this->node->db->update('module', $set, ['state_id' => $state->id, 'id' => $id]);
        unset($this->status[$state->id]);
    }

    /** Fähigkeiten für das öffentliche Profil. @return list<array<string, mixed>> */
    public function capabilities(State $state): array
    {
        $list = \array_map(static fn (string $id): array => ['id' => $id, 'versions' => [1]], $this->node->areas()->capabilities($state));
        foreach ($this->node->definitions()->active($state) as $definition) {
            $item = ['id' => $definition->type(), 'versions' => [$definition->version()], 'title' => $definition->title()];
            if ($definition->isExtension()) {
                $item['definition'] = \MuLink\Http\Url::with($this->node->config->urls->endpoint('definitions', $state), ['type' => $definition->type()]);
            }
            $list[] = $item;
        }
        foreach ($this->active($state) as $module) {
            foreach ($module->capabilities($state) as $capability) {
                $list[] = ['id' => $capability, 'versions' => [1]];
            }
        }

        return $list;
    }

    /** @return array<string, string> */
    public function scopes(State $state): array
    {
        $scopes = [];
        foreach ($this->active($state) as $module) {
            $scopes += $module->scopes();
        }

        return $scopes;
    }

    /**
     * Vorlagen für Ämter, siehe `Module::offices()`. Nennt ein Modul eine Vorlage aus einem Modul, auf dem es aufbaut, kommen
     * seine Befugnisse dazu und seine Texte gelten statt der alten.
     *
     * @return array<string, array<string, mixed>>
     */
    public function offices(State $state): array
    {
        $offices = $owners = $extended = [];
        foreach ($this->active($state) as $id => $module) {
            foreach ($module->offices() as $key => $office) {
                if (isset($office['title']) && !isset($offices[$key])) {
                    $offices[$key] = $office;
                    $owners[$key] = $id;
                } else {
                    $extended[] = [$id, $key, $office];
                }
            }
        }
        foreach ($extended as [$id, $key, $office]) {
            if (isset($offices[$key]) && $this->buildsOn($id, $owners[$key])) {
                $offices[$key] = ['scopes' => \array_values(\array_unique([...$offices[$key]['scopes'], ...$office['scopes'] ?? []]))] + $office + $offices[$key];
            }
        }

        return $offices;
    }

    /** Baut ein Modul auf einem anderen auf, auch über Umwege? */
    private function buildsOn(string $id, string $other): bool
    {
        foreach (\array_keys($this->needs($id)) as $needed) {
            if ($needed === $other || ($needed !== $id && $this->buildsOn($needed, $other))) {
                return true;
            }
        }

        return false;
    }

    /** Themen mit Bezeichnung. @return array<string, string> */
    public function topics(State $state): array
    {
        $topics = \array_filter(\MuLink\Events\Events::TOPICS, fn (string $topic): bool => $this->node->areas()->hasTopic($state, $topic), \ARRAY_FILTER_USE_KEY);
        foreach ($this->active($state) as $module) {
            $topics += (array)($module->manifest['topics'] ?? []);
        }

        return $topics;
    }

    /** Themen, die zu Abgeschaltetem gehören, auch als Muster wie `news.*`. @return list<string> */
    public function sleepingTopics(State $state): array
    {
        $topics = [];
        foreach ($this->node->areas()->all() as $key => $area) {
            if ($this->node->areas()->isOff($state, $key)) {
                \array_push($topics, ...$area['topics'] ?? []);
            }
        }
        $awake = $this->topics($state);
        foreach ($this->all() as $module) {
            \array_push($topics, ...\array_keys(\array_diff_key((array)($module->manifest['topics'] ?? []), $awake)));
        }

        return $topics;
    }

    /** Gehört ein Thema oder Muster zu Abgeschaltetem? Unbekannte Themen gehören zu nichts. */
    public function sleeps(State $state, string $topic): bool
    {
        $sleeping = $this->sleepingTopics($state);
        $covers = static fn (array $topics): bool => \array_filter($topics, static fn (string $t): bool => Stream::matches([$topic], $t)) !== [];

        return \in_array($topic, $sleeping, true) || Stream::matches($sleeping, $topic) || ($covers($sleeping) && !$covers(\array_keys($this->topics($state))));
    }

    /** @return array<string, array<string, mixed>> */
    public function tables(): array
    {
        $tables = [];
        foreach ($this->all() as $module) {
            $tables += $module->tables();
        }

        return $tables;
    }

    public function forget(): void
    {
        $this->status = [];
    }
}
