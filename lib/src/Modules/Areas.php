<?php

declare(strict_types=1);

namespace MuLink\Modules;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Http\Url;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Bereiche des Kerns. Jeder Staat nutzt sie eingebaut, schaltet sie ab oder überlässt sie einem eigenen Portal.
 *
 * Aus: Der Bereich fehlt überall, auch für Partner. Laufende Vorgänge gehen weiter, Daten bleiben erhalten.
 * Eigenes Portal: Partner merken keinen Unterschied. Nur die Formulare für eigene Leute verschwinden, das Menü führt zum Portal.
 */
final class Areas
{
    public const BUILTIN = 'builtin';

    public const OFF = 'off';

    public const PORTAL = 'portal';

    public const MODES = [self::BUILTIN => 'Eingebaut', self::OFF => 'Aus', self::PORTAL => 'Eigenes Portal'];

    /**
     * types: Vorgangsarten, kinds: Arten von Nachweisen, scopes: Befugnisse, topics: Themen, capabilities und endpoints: Angaben im Profil,
     * paths: Pfade der Schnittstelle, nav: Menüpunkt, abroad: Eigene Figuren stellen solche Anträge auch bei anderen Staaten, das nimmt ihnen ein Portal nicht ab,
     * portal: Warum kein Portal diesen Bereich übernehmen kann.
     */
    private const AREAS = [
        'citizens' => [
            'title' => 'Bürgerangelegenheiten', 'text' => 'Staatsangehörigkeit, Personalausweis und Reisepass beantragen und ausstellen.', 'abroad' => true,
            'types' => ['citizenship.application', 'identity.application', 'passport.application'], 'kinds' => ['citizenship', 'identity', 'passport'],
        ],
        'visa' => ['title' => 'Visa', 'text' => 'Visa beantragen, prüfen und erteilen.', 'abroad' => true, 'types' => ['visa.application'], 'kinds' => ['visa']],
        'permits' => [
            'title' => 'Genehmigungen und Anträge', 'text' => 'Genehmigungen, allgemeine Anträge und Anfragen an Behörden.', 'abroad' => true,
            'types' => ['licence.application', 'application.general', 'information.request'], 'kinds' => ['licence'],
        ],
        'documents' => ['title' => 'Dokumente und Zustellungen', 'text' => 'Dokumente gemeinsam bearbeiten, unterschreiben und förmlich zustellen.', 'types' => ['document', 'document.delivery'], 'nav' => 'dokumente'],
        'diplomacy' => [
            'title' => 'Diplomatie', 'text' => 'Verträge, Beziehungen, Anerkennung und Akkreditierungen.', 'types' => ['treaty', 'diplomacy.relations', 'accreditation'], 'kinds' => ['accreditation'],
            'scopes' => ['diplomacy.recognize'], 'topics' => ['diplomacy.*'], 'paths' => ['partners/{id}/recognition'], 'nav' => 'diplomatie',
        ],
        'news' => ['title' => 'Nachrichten', 'text' => 'Nachrichten und Bekanntmachungen lesen und veröffentlichen, auch als Feed.', 'scopes' => ['events.publish'], 'topics' => ['news.*', 'state.*'], 'paths' => ['events', 'drafts'], 'nav' => 'nachrichten'],
        'mail' => ['title' => 'Post', 'text' => 'Persönliche und amtliche Post an Figuren und Behörden, auch in anderen Staaten.', 'scopes' => ['mail.send'], 'capabilities' => ['mail'], 'paths' => ['mail'], 'nav' => 'post'],
        'registers' => ['title' => 'Register', 'text' => 'Verzeichnisse des Staates, etwa für Gesetze oder Vereine.', 'scopes' => ['register.read', 'register.manage'], 'endpoints' => ['registers'], 'paths' => ['registers', 'portal/register'], 'nav' => 'register'],
        'services' => ['title' => 'Leistungen', 'text' => 'Welche Behörde welche Anträge bearbeitet, auch für Bürger anderer Staaten.', 'scopes' => ['service.manage'], 'endpoints' => ['services'], 'paths' => ['services', 'portal/services'], 'nav' => 'leistungen'],
        'login' => [
            'title' => 'Anmeldung für andere Staaten', 'text' => 'Deine Figuren melden sich mit µLink bei Diensten anderer Staaten an, und Gäste von dort bei dir.',
            'capabilities' => ['login'], 'endpoints' => ['authorize', 'token', 'jwks'],
            'portal' => 'Der Staat unterschreibt jede Anmeldung mit seinem eigenen Schlüssel. Das kann ihm kein anderes Programm abnehmen. Ein Portal kann diese Anmeldung aber selbst verwenden.',
        ],
        'foreign' => [
            'title' => 'Besondere Vorgänge anderer Staaten', 'text' => 'Vorgangsarten, die ein Partner selbst entworfen hat und mitschickt.', 'capabilities' => ['cases.generic'],
            'portal' => 'Diese Vorgänge kennt vorher niemand. µLink baut die Formulare aus der Beschreibung, die der Partner mitschickt.',
        ],
    ];

    /** Was jeder Staat braucht. @var array<string, string> Bezeichnung → Grund */
    public const FIXED = [
        'Verbindung zu anderen Staaten' => 'Profil, Schlüssel und Zustellung. Ohne sie erreicht dich kein Partner.',
        'Figuren und Adressbuch' => 'Jeder Vorgang und jeder Nachweis nennt Teilnehmer. Partner fragen deren Angaben hier ab.',
        'Behörden und Ämter' => 'Du legst fest, wer für wen handelt. Auch ein angeschlossenes Portal handelt für eine Behörde.',
        'Vorgänge' => 'Die Akten sind Belege. Laufende Vorgänge gehen auch dann zu Ende, wenn ihr Bereich aus ist.',
        'Nachweise' => 'Andere Staaten prüfen deine Nachweise jederzeit hier. Ein eigenes Portal trägt seine Ausweise darüber ein.',
    ];

    /** Umfang bei der Einrichtung: alles eingebaut, oder nur Banken und Zahlungen. */
    public const WHOLE = 'staat';

    public const BANK = 'bank';

    public const EXTENTS = [
        self::WHOLE => ['Ganzer Staat', 'Alles ist da: Anträge, Ausweise, Diplomatie, Nachrichten, Register und mehr.'],
        self::BANK => ['Nur Bank', 'Konten, Währung und Überweisungen, dazu Post. Die übrigen Bereiche sind aus.'],
    ];

    /** Was im Kern leidet, wenn ein Bereich aus ist. @var array<string, list<string>> */
    private const EFFECTS = [
        'services' => ['Die Auswahl neuer Vorgänge und die ersten Schritte nennen keine zuständige Behörde mehr. Wer einen Antrag stellt, muss ihre Adresse kennen.'],
        'mail' => ['Behörden und Figuren sind für Partner nicht mehr anzuschreiben.'],
        'login' => ['Auch ein eigenes Portal kann dann niemanden mehr mit seiner Figur anmelden.'],
        'news' => ['Landesnachrichten entstehen nicht mehr von selbst. Offene Entwürfe bleiben liegen.', 'Ist der Bereich aus, gibt es auch keine Feeds, weder fremde noch eigene. Das gilt auch für Register.'],
    ];

    /** @var array<string, string>|null Vorgangsart → Bereich */
    private static ?array $types = null;

    public function __construct(private readonly Node $node)
    {
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return self::AREAS;
    }

    /** Stand eines Bereichs. @return array{mode: string, title: string, url: string, since: int} */
    public function get(State $state, string $area): array
    {
        $saved = ((array)$this->node->settings->get($state->id, 'areas', []))[$area] ?? [];

        return ['mode' => $saved['mode'] ?? self::BUILTIN, 'title' => $saved['title'] ?? '', 'url' => $saved['url'] ?? '', 'since' => (int)($saved['since'] ?? 0)];
    }

    public function mode(State $state, string $area): string
    {
        return $this->get($state, $area)['mode'];
    }

    public function isOff(State $state, string $area): bool
    {
        return $this->mode($state, $area) === self::OFF;
    }

    public function isPortal(State $state, string $area): bool
    {
        return $this->mode($state, $area) === self::PORTAL;
    }

    /** Arbeitet der Staat hier mit den eingebauten Seiten? */
    public function isBuiltin(State $state, string $area): bool
    {
        return $this->mode($state, $area) === self::BUILTIN;
    }

    // Zuordnung

    public static function ofType(string $type): string
    {
        self::$types ??= \array_merge(...\array_map(static fn (string $key, array $a): array => \array_fill_keys($a['types'] ?? [], $key), \array_keys(self::AREAS), self::AREAS));

        return self::$types[$type] ?? '';
    }

    public static function ofKind(string $kind): string
    {
        return self::find('kinds', $kind);
    }

    /** Bereich eines Themens. Themen der Module gehören zu keinem. */
    public static function ofTopic(string $topic): string
    {
        foreach (self::AREAS as $key => $area) {
            if (\MuLink\Services\Stream::matches($area['topics'] ?? [], $topic) || \in_array($topic, $area['topics'] ?? [], true)) {
                return $key;
            }
        }

        return $topic === 'mail.received' ? 'mail' : '';
    }

    private static function find(string $list, string $value): string
    {
        foreach (self::AREAS as $key => $area) {
            if (\in_array($value, $area[$list] ?? [], true)) {
                return $key;
            }
        }

        return '';
    }

    /** Gibt es den Bereich in diesem Staat, eingebaut oder im Portal? Was zu keinem Bereich gehört, gibt es immer. */
    private function exists(State $state, string $area): bool
    {
        return $area === '' || !$this->isOff($state, $area);
    }

    public function hasType(State $state, string $type): bool
    {
        return $this->exists($state, self::ofType($type));
    }

    public function hasScope(State $state, string $scope): bool
    {
        return $this->exists($state, self::find('scopes', $scope));
    }

    public function hasEndpoint(State $state, string $endpoint): bool
    {
        return $endpoint === 'events' ? $this->hasEvents($state) : $this->exists($state, self::find('endpoints', \in_array($endpoint, ['client', 'openid'], true) ? 'token' : $endpoint));
    }

    /** Bereich, zu dem ein Pfad der Schnittstelle gehört. Vorgänge und Nachweise prüfen ihre Art selbst. */
    private static function ofPath(string $path): string
    {
        foreach (self::AREAS as $key => $area) {
            foreach ($area['paths'] ?? [] as $own) {
                if (\str_starts_with($path . '/', $own . '/')) {
                    return $key;
                }
            }
        }

        return '';
    }

    /** Auch Module veröffentlichen Ereignisse. Solange eines davon an ist, bleibt der Weg dafür ohne den Bereich „Nachrichten“ offen. */
    public function hasPath(State $state, string $path): bool
    {
        return $this->exists($state, self::ofPath($path)) || (\str_starts_with($path . '/', 'events/') && $this->moduleHasEvents($state));
    }

    /** Lässt eine Anwendung wissen, dass es den Pfad hier nicht gibt. */
    public function requirePath(State $state, string $path): void
    {
        if (!$this->hasPath($state, $path)) {
            throw $this->unsupported($state, self::AREAS[self::ofPath($path)]['title']);
        }
    }

    /** Arbeiten Menschen mit dieser Befugnis hier, oder erledigt das ein eigenes Portal? */
    public function isManual(State $state, string $scope): bool
    {
        $area = self::find('scopes', $scope) ?: self::ofType((string)\preg_replace('/\.[^.]+$/', '', $scope));

        return $area === '' || $this->isBuiltin($state, $area);
    }

    /**
     * Trifft eine Bedingung zu? Sie nennt eingebaute Bereiche und eingeschaltete Module: `mail|news` eines davon, `mail+bank` beide,
     * `!mail` keines, `cases` irgendeine Vorgangsart, `portal` irgendein eigenes Portal.
     */
    public function applies(State $state, string $condition): bool
    {
        if (\preg_match('/[|+]/', $condition, $m) === 1) {
            $met = \array_filter(\explode($m[0], $condition), fn (string $part): bool => $this->applies($state, $part));

            return $m[0] === '|' ? $met !== [] : \count($met) === \substr_count($condition, '+') + 1;
        }

        return match (true) {
            $condition === '' => true,
            $condition[0] === '!' => !$this->applies($state, \substr($condition, 1)),
            $condition === 'portal' => \array_filter(\array_keys(self::AREAS), fn (string $area): bool => $this->isPortal($state, $area)) !== [],
            $condition === 'cases' => $this->openable($state) !== [] || !$this->isOff($state, 'foreign'),
            isset(self::AREAS[$condition]) => $this->isBuiltin($state, $condition),
            default => $this->node->modules()->isActive($state, $condition),
        };
    }

    /** Lässt aus einer Anleitung weg, was es hier nicht gibt: `[[mail:Text]]`, siehe `applies()`. */
    public function text(State $state, string $text): string
    {
        $choose = fn (array $m): string => $this->applies($state, $m[1]) ? $m[2] . ($m[3] ?? '') : '';
        $mark = '\[\[([a-z0-9|+!-]+):((?:(?!\]\]).)*)\]\]';

        // Füllt eine Stelle ganze Zeilen, verschwindet auch der Umbruch. Sonst zerfielen Listen.
        return (string)\preg_replace_callback("/{$mark}/su", $choose, (string)\preg_replace_callback("/^{$mark}(\n)/msu", $choose, $text));
    }

    /**
     * Ein Satz über Aufgaben, der nur nennt, was es hier gibt.
     *
     * @param string|array<string, string> $tasks fertiger Satz oder Bedingung → Tätigkeit, siehe `applies()`, ohne Bedingung immer
     */
    public function sentence(State $state, string|array $tasks): string
    {
        if (\is_string($tasks)) {
            return $tasks;
        }
        $parts = [];
        foreach ($tasks as $condition => $task) {
            if ($this->applies($state, (string)$condition)) {
                $parts[] = $task;
            }
        }
        $last = (string)\array_pop($parts);
        $text = $parts === [] ? $last : \implode(', ', $parts) . ' und ' . $last;

        return $text === '' ? '' : \mb_strtoupper(\mb_substr($text, 0, 1)) . \mb_substr($text, 1) . '.';
    }

    /** Dürfen Behörden hier von Hand solche Nachweise ausstellen? Führt sie ein Portal, stellt nur das Portal sie aus. */
    public function hasKind(State $state, string $kind): bool
    {
        $area = self::ofKind($kind);

        return $area === '' || $this->isBuiltin($state, $area);
    }

    /** Ereignisse sind auch ein Weg für andere Bereiche und für Module. Erst wenn sie niemand braucht, entfällt der Weg. */
    public function hasEvents(State $state): bool
    {
        return !$this->isOff($state, 'news') || !$this->isOff($state, 'diplomacy') || $this->moduleHasEvents($state);
    }

    private function moduleHasEvents(State $state): bool
    {
        return \array_filter($this->node->modules()->active($state), static fn (Module $m): bool => (array)($m->manifest['topics'] ?? []) !== []) !== [];
    }

    public function hasTopic(State $state, string $topic): bool
    {
        return $this->exists($state, self::ofTopic($topic));
    }

    /**
     * Fähigkeiten des Kerns für das Profil.
     *
     * @return list<string>
     */
    public function capabilities(State $state): array
    {
        return \array_values(\array_filter(
            ['mail', 'events', 'credentials', 'login', 'cases.generic'],
            fn (string $c): bool => $c === 'events' ? $this->hasEvents($state) : $this->exists($state, self::find('capabilities', $c))
        ));
    }

    /** Lässt einen Partner wissen, dass es den Bereich hier nicht gibt. */
    public function require(State $state, string $area): void
    {
        if ($this->isOff($state, $area)) {
            throw $this->unsupported($state, self::AREAS[$area]['title']);
        }
    }

    public function unsupported(State $state, string $what): ProtocolError
    {
        return new ProtocolError('unsupported', "{$state->name} bietet „{$what}“ nicht an.");
    }

    // Eigene Formulare

    /**
     * Können eigene Figuren einen solchen Vorgang hier eröffnen? Beim eigenen Portal bleiben nur Anträge bei anderen Staaten,
     * denn deren Behörden erreicht niemand über das eigene Portal.
     */
    public function mayOpen(State $state, string $type): bool
    {
        $area = self::ofType($type);

        return $area === '' || match ($this->mode($state, $area)) {
            self::BUILTIN => true, self::PORTAL => self::AREAS[$area]['abroad'] ?? false, default => false,
        };
    }

    /** Vorgangsarten, die eigene Figuren hier eröffnen können. @return array<string, \MuLink\Cases\Definition> */
    public function openable(State $state): array
    {
        return \array_filter($this->node->definitions()->active($state), fn (string $type): bool => $this->mayOpen($state, $type), \ARRAY_FILTER_USE_KEY);
    }

    /** Portal, das Anträge dieser Art bei den eigenen Behörden annimmt. @return array{title: string, url: string}|null */
    public function portalFor(State $state, string $type): ?array
    {
        $area = self::ofType($type);

        return $area === '' ? null : $this->portal($state, $area);
    }

    /** @return array{title: string, url: string}|null */
    public function portal(State $state, string $area): ?array
    {
        $saved = $this->get($state, $area);

        return $saved['mode'] === self::PORTAL ? ['title' => $saved['title'], 'url' => $saved['url']] : null;
    }

    /**
     * Anwendung, die einen Vorgang für einen eigenen Teilnehmer bearbeitet. Ohne sie entscheiden weiter Menschen in µLink, ebenso bei
     * Vorgängen aus der Zeit vor dem Portal: Von denen weiß es nichts.
     *
     * @return array<string, mixed>|null
     */
    public function handler(State $state, CaseFile $case, string $partyId): ?array
    {
        $area = self::ofType($case->type());
        if ($area === '' || !$this->isPortal($state, $area) || $case->openedAt < $this->get($state, $area)['since'] || !\in_array($partyId, \array_column($case->ownParties(), 'id'), true)) {
            return null;
        }

        return $this->node->apps()->handling($state, $partyId, $case->type() . '.');
    }

    /** Liest jemand die Post dieses Teilnehmers? Beim eigenen Portal nur, wenn es sie abholt oder eine Figur dafür selbst ein Programm hat. */
    public function readsMail(State $state, string $entityId): bool
    {
        return $this->isPortal($state, 'mail') ? $this->node->apps()->handling($state, $entityId, 'mail.send', false, $this->node->entities()->isKind($entityId, Entity::AUTHORITIES)) !== null : !$this->isOff($state, 'mail');
    }

    // Ändern

    /**
     * Was an einem Bereich hängt.
     *
     * @return list<array{title: string, text: string, blocks: bool}> blocks: Der Bereich lässt sich nicht abgeben, solange das Modul an ist.
     */
    public function dependents(State $state, string $area): array
    {
        $found = \array_map(static fn (string $text): array => ['title' => '', 'text' => $text, 'blocks' => false], self::EFFECTS[$area] ?? []);
        foreach ($this->node->modules()->active($state) as $module) {
            $use = $module->manifest['areas'][$area] ?? null;
            if (\is_array($use)) {
                $found[] = ['title' => (string)$module->manifest['title'], 'text' => (string)($use['text'] ?? ''), 'blocks' => ($use['required'] ?? false) === true];
            }
        }

        return $found;
    }

    /** Bereiche, ohne die ein Modul nicht arbeitet und die gerade nicht eingebaut sind. @return list<string> Bezeichnungen */
    public function missingFor(State $state, Module $module): array
    {
        $missing = [];
        foreach ((array)($module->manifest['areas'] ?? []) as $area => $use) {
            if (isset(self::AREAS[$area]) && ($use['required'] ?? false) === true && !$this->isBuiltin($state, (string)$area)) {
                $missing[] = self::AREAS[$area]['title'];
            }
        }

        return $missing;
    }

    /** Lässt nur die Bank übrig: Post bleibt, dazu Bereiche, die ein eingeschaltetes Modul nennt. Alles andere geht aus. */
    public function onlyBank(State $state): void
    {
        $this->node->modules()->enable($state, 'bank');
        $keep = ['mail' => true];
        foreach ($this->node->modules()->active($state) as $module) {
            $keep += (array)($module->manifest['areas'] ?? []);
        }
        $this->save($state, \array_fill_keys(\array_keys(\array_diff_key(self::AREAS, $keep)), ['mode' => self::OFF]));
    }

    /**
     * Legt fest, wie der Staat seine Bereiche nutzt. Nicht genannte Bereiche bleiben, wie sie sind.
     *
     * @param array<string, array{mode: string, title?: string, url?: string}> $changes
     */
    public function save(State $state, array $changes): void
    {
        $this->node->states()->requireHere($state);
        $saved = (array)$this->node->settings->get($state->id, 'areas', []);
        foreach ($changes as $key => $change) {
            $area = self::AREAS[$key] ?? throw UserError::notFound('Diesen Bereich');
            if (!isset(self::MODES[$change['mode']])) {
                throw new UserError("Bitte wähle bei „{$area['title']}“, wie du den Bereich nutzt.", 'mode');
            }
            $before = $this->get($state, $key);
            $next = ['mode' => $change['mode']];
            if ($change['mode'] === self::PORTAL) {
                $next += $this->checkPortal($area, \trim($change['title'] ?? ''), \trim($change['url'] ?? ''));
                $next['since'] = $before['mode'] === self::PORTAL ? $before['since'] : $this->node->clock->now();
            }
            if ($change['mode'] !== self::BUILTIN && $before['mode'] !== $change['mode']) {
                foreach ($this->dependents($state, $key) as $dependent) {
                    if ($dependent['blocks']) {
                        throw new UserError("Schalte zuerst das Modul „{$dependent['title']}“ aus. Es braucht den eingebauten Bereich „{$area['title']}“.", 'mode');
                    }
                }
            }
            // Titel und Adresse bleiben stehen, damit ein späteres Umschalten sie nicht noch einmal verlangt.
            $saved[$key] = $next + \array_filter(['title' => $before['title'], 'url' => $before['url']]);
            if ($change['mode'] === self::BUILTIN && !isset($saved[$key]['url'])) {
                unset($saved[$key]);
            }
        }
        if ($saved === (array)$this->node->settings->get($state->id, 'areas', [])) {
            return;
        }
        $off = \array_map(fn (string $key): bool => $this->isOff($state, $key), \array_combine(\array_keys($changes), \array_keys($changes)));
        $this->node->stream()->switching($state, fn () => $this->node->settings->set($state->id, 'areas', $saved === [] ? new \stdClass() : $saved));
        $this->node->ui()->forget();
        foreach ($off as $key => $wasOff) {
            if ($wasOff !== $this->isOff($state, $key) && isset(self::AREAS[$key]['topics'])) {
                $this->node->events()->pause($state, $key, !$wasOff);
            }
        }
        $this->node->states()->publish($state->id);
        $this->node->peers()->announceProfile($this->node->states()->get($state->id));
        $this->node->flush();
    }

    /** @param array<string, mixed> $area @return array{title: string, url: string} */
    private function checkPortal(array $area, string $title, string $url): array
    {
        if (isset($area['portal'])) {
            throw new UserError("„{$area['title']}“ kann kein eigenes Portal übernehmen. {$area['portal']}", 'mode');
        }
        if ($title === '' || \mb_strlen($title) > 60 || \preg_match('/[\x00-\x1f]/', $title) === 1) {
            throw new UserError("Bitte gib an, wie das Portal im Menü heißt. Möglich sind 60 Zeichen.", 'title');
        }
        if (\strlen($url) > 500 || !Url::isWeb($url, false)) {
            throw new UserError("Die Adresse des Portals muss mit https:// beginnen.", 'url');
        }

        return ['title' => $title, 'url' => $url];
    }
}
