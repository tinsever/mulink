<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Modules\Areas;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Welche Bereiche der Staat eingebaut nutzt, welche aus sind und welche ein eigenes Portal führt. */
final class AreaScreen extends Screen
{
    public const ROUTE = 'verwaltung/bereiche';

    private const TONES = [Areas::BUILTIN => 'success', Areas::OFF => 'neutral', Areas::PORTAL => 'info'];

    public function register(Ui $ui): void
    {
        $o = ['operator' => true, 'nav' => 'bereiche'];
        $ui->route(self::ROUTE, $this->list(...), $o);
        $ui->route(self::ROUTE . '/{area}', $this->area(...), $o);
        $ui->nav('admin', 'bereiche', 'Bereiche', self::ROUTE, ['icon' => 'toggle-on', 'under' => 'module', 'visible' => static fn (Context $c): bool => $c->isOperator()]);
    }

    private function list(Context $c): Page
    {
        $areas = $this->node->areas();
        $items = [];
        foreach ($areas->all() as $key => $area) {
            $now = $areas->get($c->state, $key);
            $items[] = [
                'title' => $area['title'], 'text' => $area['text'], 'route' => self::ROUTE . '/' . $key,
                'meta' => [Inline::badge(Areas::MODES[$now['mode']], self::TONES[$now['mode']]), ...($now['mode'] === Areas::PORTAL ? [$now['title']] : [])],
            ];
        }

        return new Page('Bereiche', [
            Block::items($items),
            Block::section('Immer eingeschaltet', [Block::items(\array_map(static fn (string $title, string $why): array => ['title' => $title, 'text' => $why], \array_keys(Areas::FIXED), Areas::FIXED))], 'Ohne diese Teile kann kein Staat mit anderen zusammenarbeiten.'),
        ], 'Nutze nur, was deinem Staat fehlt. Jeden Bereich kannst du ausschalten oder einem eigenen Portal überlassen.', [], ['verwaltung/module' => 'Module']);
    }

    private function area(Context $c): Page|Response
    {
        $areas = $this->node->areas();
        $key = $c->param('area');
        $area = $areas->all()[$key] ?? throw UserError::notFound('Diesen Bereich');
        $route = self::ROUTE . '/' . $key;
        if ($c->isPost()) {
            return $this->save($c, $key, $route);
        }
        $now = $areas->get($c->state, $key);
        $mode = (string)$c->old('mode', $now['mode']);
        $modes = [
            Areas::BUILTIN => [Areas::MODES[Areas::BUILTIN], 'Deine Figuren und Behörden arbeiten hier.'],
            Areas::OFF => [Areas::MODES[Areas::OFF], 'Der Bereich verschwindet überall. Partner erfahren, dass es ihn hier nicht gibt. Alle Daten bleiben erhalten.'],
        ];
        $fields = [];
        if (!isset($area['portal'])) {
            $modes[Areas::PORTAL] = [Areas::MODES[Areas::PORTAL], 'Der Menüpunkt führt zu deinem Portal. Die eingebauten Formulare verschwinden. Partner merken keinen Unterschied.'];
            $known = $this->known($c, $now);
            $fields[] = Block::fieldset('Eigenes Portal', [
                Field::text('title', 'Name im Menü', $c->old('title', $known['title']), ['max' => 60, 'placeholder' => 'Bürgerportal']),
                Field::make('url', 'url', 'Adresse', $c->old('url', $known['url']), ['max' => 500, 'placeholder' => 'https://portal.navaria.example/', 'help' => 'Sie muss mit https:// beginnen.']),
                ...$this->more($c, $key),
            ], 'Nur nötig, wenn du „Eigenes Portal“ wählst.', $mode !== Areas::PORTAL);
        }

        return new Page($area['title'], [
            ...($now['mode'] === Areas::PORTAL ? [$this->connection($c, $key)] : []),
            ...$this->effects($c, $key),
            Block::form($route, [Field::radio('mode', 'So nutzt du den Bereich', $modes, $mode, ['required' => true]), ...$fields]),
            ...(isset($area['portal']) ? [Block::notice("Ein eigenes Portal kann diesen Bereich nicht übernehmen. {$area['portal']}")] : []),
        ], $area['text'], [], ['verwaltung/module' => 'Module', self::ROUTE => 'Bereiche'], Inline::badge(Areas::MODES[$now['mode']], self::TONES[$now['mode']]));
    }

    /**
     * Name und Adresse für das Formular. Meist führt ein Portal mehrere Bereiche, deshalb dient ein anderer als Vorschlag.
     *
     * @param array{mode: string, title: string, url: string, since: int} $now
     * @return array{title: string, url: string}
     */
    private function known(Context $c, array $now): array
    {
        if ($now['url'] !== '') {
            return ['title' => $now['title'], 'url' => $now['url']];
        }
        foreach (\array_keys($this->node->areas()->all()) as $other) {
            $portal = $this->node->areas()->portal($c->state, $other);
            if ($portal !== null) {
                return $portal;
            }
        }

        return ['title' => '', 'url' => ''];
    }

    /** Bereiche, die dasselbe Portal gleich mit übernehmen kann. @return list<Field> */
    private function more(Context $c, string $key): array
    {
        $others = [];
        foreach ($this->node->areas()->all() as $other => $area) {
            if ($other !== $key && !isset($area['portal']) && !$this->node->areas()->isPortal($c->state, $other)) {
                $others[$other] = $area['title'];
            }
        }

        return $others === [] ? [] : [Field::checks('more', 'Dieses Portal führt außerdem', $others, (array)$c->old('more', []))];
    }

    /** Welche Anwendung für das Portal spricht und ob sie erreichbar ist. */
    private function connection(Context $c, string $key): Block
    {
        $portals = $this->node->portals();
        $apps = $portals->appsFor($c->state, $key);
        $connect = new Button('Portal anschließen', 'anwendungen/neu', ['bereich' => $key], 'plug');
        $hint = [];
        $actions = [];
        if ($key === 'news') {
            $hint = [Block::text('Hat das Portal einen Feed, liest µLink neue Beiträge von selbst ein und gibt sie an Partner weiter. Ohne Feed veröffentlicht eine angeschlossene Anwendung.')];
            $actions = [new Button('Feeds', 'nachrichten/feeds', [], 'rss')];
        }
        $decides = isset($this->node->areas()->all()[$key]['types']);
        if ($apps === []) {
            return Block::section('Anschluss', $hint ?: [Block::notice(match (true) {
                $decides => 'Noch ist keine Anwendung angeschlossen. Bis dahin bearbeiten deine Behörden diese Vorgänge weiter hier.',
                $key === 'mail' => 'Noch holt keine Anwendung die Post ab. Bis dahin sind deine Figuren und Behörden nicht anzuschreiben.',
                default => 'Noch ist keine Anwendung angeschlossen. Partner sehen den letzten Stand.',
            } . ' Ist dein Portal schon angeschlossen, öffne es unter „Anwendungen“ und kreuze „Eigenes Portal des Staates“ an.', 'warning')], '', [...$actions, $connect]);
        }

        return Block::section('Anschluss', [...$hint, Block::items(\array_map(function (array $app) use ($portals): array {
            $trouble = $portals->trouble($app);

            return [
                'title' => $app['name'], 'route' => 'anwendungen/' . $app['id'], 'text' => $trouble ?? "Handelt für {$app['entity_name']}.",
                'meta' => $trouble === null && $app['last_used_at'] === null
                    ? [Inline::badge('Wartet auf das Portal', 'info'), 'Noch nie gemeldet']
                    : [$trouble === null ? Inline::badge('Verbunden', 'success') : Inline::badge('Gestört', 'warning'), $app['last_used_at'] === null ? 'Noch nie gemeldet' : Inline::row('Zuletzt gemeldet ', Inline::time((int)$app['last_used_at']))],
            ];
        }, $apps))], 'Fällt das Portal aus, bleibt hier der letzte Stand. Dauert es länger, stelle auf „Eingebaut“ um. Dann ' . ($decides ? 'entscheiden deine Behörden hier.' : 'arbeitest du hier weiter.'), $actions);
    }

    /** Was an dem Bereich hängt. Das steht hier, bevor ihn jemand ausschaltet. @return list<Block> */
    private function effects(Context $c, string $key): array
    {
        $lines = \array_map(
            static fn (array $d): string => '- ' . ($d['title'] === '' ? $d['text'] : "**Modul {$d['title']}:** {$d['text']}" . ($d['blocks'] ? ' Schalte zuerst dieses Modul aus.' : '')),
            $this->node->areas()->dependents($c->state, $key)
        );
        $types = $this->node->areas()->all()[$key]['types'] ?? [];
        $open = $types === [] ? 0 : $this->node->cases()->count($c->state, ['type' => $types, 'open' => true]);
        if ($open > 0) {
            $lines[] = '- ' . ($open === 1 ? 'Ein Vorgang läuft noch. Er lässt sich' : \number_format($open, 0, ',', '.') . ' Vorgänge laufen noch. Sie lassen sich') . ' auch danach zu Ende führen.';
        }

        return $lines === [] ? [] : [Block::section('Das hängt daran', [Block::text(\implode("\n", $lines))])];
    }

    private function save(Context $c, string $key, string $route): Response
    {
        $areas = $this->node->areas();
        $change = ['mode' => $c->post('mode'), 'title' => $c->post('title'), 'url' => $c->post('url')];
        $changes = [$key => $change];
        foreach ($change['mode'] === Areas::PORTAL ? $c->postList('more') : [] as $other) {
            $changes[$other] = $change;
        }
        $areas->save($c->state, $changes);
        $this->node->audit()->add($c->state->id, $c->accountId(), 'areas.save', ['areas' => \implode(', ', \array_map(static fn (string $k): string => $areas->all()[$k]['title'], \array_keys($changes))), 'mode' => Areas::MODES[$change['mode']]]);

        return $c->redirect($route, match ($change['mode']) {
            Areas::OFF => 'Der Bereich ist ausgeschaltet. Alle Daten bleiben erhalten.',
            Areas::PORTAL => \count($changes) === 1 ? 'Der Menüpunkt führt jetzt zu deinem Portal.' : 'Diese Bereiche führt jetzt dein Portal.',
            default => 'Der Bereich ist eingebaut.',
        });
    }
}
