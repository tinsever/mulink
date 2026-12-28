<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Cases\CaseFile;
use MuLink\Cases\Definition;
use MuLink\Federation\State;
use MuLink\Cases\Todo;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Vorgänge: Liste, Eröffnung, Akte mit Aktionen, Belege. Dokumente sind Vorgänge mit Text und Unterschriften. */
final class CaseScreen extends Screen
{
    private const PER_PAGE = 30;

    /** Schritte im Verlauf je Seite */
    private const STEPS = 40;

    /** So viele Fassungen eines Textes stehen zur Auswahl. */
    private const VERSIONS = 200;

    /** So viele Beteiligte nennt eine Zeile in einer Liste. */
    private const NAMES = 5;

    /** Wer Vorgänge derselben Art gemeinsam bearbeitet, sieht mehr davon auf einer Seite. */
    private const PER_PAGE_GROUP = BulkScreen::MAX;

    /** Wortwechsel gehört in den Verlauf, nicht in die Zusammenfassung der Akte. */
    private const TALK = ['note', 'comment', 'question', 'query', 'answer', 'clarification', 'message'];

    /** @var \WeakMap<Context, array{steps: list<array{string, string, string, string}>, ids: list<string>}>|null */
    private static ?\WeakMap $waiting = null;

    public function register(Ui $ui): void
    {
        $case = ['nav' => 'vorgaenge'];
        $ui->route('vorgaenge', $this->list(...), $case);
        $ui->route('vorgaenge/neu', $this->choose(...), $case + ['figure' => true, 'when' => fn (State $s): bool => $this->node->areas()->openable($s) !== []]);
        $ui->route('vorgaenge/neu/{type}', $this->open(...), $case + ['figure' => true, 'when' => fn (State $s, array $p): bool => isset($this->node->areas()->openable($s)[$p['type']])]);
        $ui->route('vorgaenge/{id}', $this->show(...), $case);
        $ui->route('vorgaenge/{id}/beleg', $this->evidence(...), $case);
        $ui->route('vorgaenge/{id}/fassungen', $this->versions(...), $case);
        $ui->route('vorgaenge/{id}/schritt/{seq}', $this->step(...), $case);
        $ui->route('vorgaenge/{id}/datei/{digest}', $this->file(...), $case);
        $ui->route('dokumente', $this->documents(...), ['nav' => 'dokumente', 'area' => 'documents']);
        $ui->nav('personal', 'vorgaenge', 'Vorgänge', 'vorgaenge', ['icon' => 'folder-open', 'sort' => 20, 'count' => self::countTodo(...), 'visible' => self::hasCases(...)]);
        $ui->nav('personal', 'dokumente', 'Dokumente', 'dokumente', ['icon' => 'file-lines', 'sort' => 30, 'area' => 'documents']);
    }

    /** Kennt der Staat Vorgänge? Wo alle Arten aus sind, bleiben nur die alten Akten. */
    public static function hasCases(Context $c): bool
    {
        return $c->node->definitions()->active($c->state) !== [] || !$c->node->areas()->isOff($c->state, 'foreign') || $c->node->cases()->count($c->state, []) > 0;
    }

    /**
     * Offene Vorgänge, in denen die aktive Figur jetzt etwas tun kann, höchstens 500. Die genaue Zahl nennt `countTodo()`.
     *
     * @return list<CaseFile>
     */
    public static function todo(Context $c): array
    {
        return $c->node->cases()->list($c->state, ['waiting' => self::waiting($c)], 500);
    }

    /** Wie viele Vorgänge auf die aktive Figur warten. Menü und Liste zählen dieselben. */
    public static function countTodo(Context $c): int
    {
        $waiting = self::waiting($c);

        return $waiting === ['steps' => [], 'ids' => []] ? 0 : $c->node->cases()->count($c->state, ['waiting' => $waiting]);
    }

    /**
     * Worauf die Vorgänge warten, bei denen die aktive Figur etwas tun kann, als Filter für `Cases::list()`.
     *
     * @return array{steps: list<array{string, string, string, string}>, ids: list<string>}
     */
    private static function waiting(Context $c): array
    {
        self::$waiting ??= new \WeakMap();
        if (isset(self::$waiting[$c])) {
            return self::$waiting[$c];
        }

        return self::$waiting[$c] = $c->figure() === null ? ['steps' => [], 'ids' => []]
            : (new Todo($c->node, $c->state, $c->actor()))->waiting(\array_map(static fn (Entity $e): string => $e->id, $c->principals()));
    }

    /**
     * Welche von mehreren Aktionen hervorgehoben wird. Es ist immer nur eine: am besten der Schritt, auf den der Vorgang
     * wartet und den die Vorgangsart selbst hervorhebt, sonst der erste erwartete, sonst der erste hervorgehobene.
     *
     * @template K of int|string
     * @param array<K, array<string, mixed>> $specs
     * @return K|null
     */
    public static function mainAction(Definition $definition, string $status, array $specs): int|string|null
    {
        $rank = static fn (array $spec): int => (Todo::isExpected($definition, $status, $spec) ? 2 : 0) + (($spec['style'] ?? '') === 'primary' ? 1 : 0);
        $main = null;
        foreach ($specs as $key => $spec) {
            if ($rank($spec) > ($main === null ? 0 : $rank($specs[$main]))) {
                $main = $key;
            }
        }

        return $main;
    }

    /**
     * Vorgänge, deren Akte die aktive Figur lesen darf, höchstens 500.
     *
     * @param array<string, mixed> $filter siehe `Cases::list()`
     * @return list<CaseFile>
     */
    public static function readable(Context $c, array $filter): array
    {
        return $c->figure() === null ? [] : $c->node->cases()->list($c->state, $filter + self::mine($c), 500);
    }

    /** Wie viele Vorgänge die aktive Figur lesen darf. @param array<string, mixed> $filter siehe `Cases::list()` */
    public static function countReadable(Context $c, array $filter): int
    {
        return $c->figure() === null ? 0 : $c->node->cases()->count($c->state, $filter + self::mine($c));
    }

    /** Filter für `Cases::list()`: nur Akten, die die aktive Figur lesen darf. @return array<string, mixed> */
    private static function mine(Context $c): array
    {
        return $c->figure() === null ? ['ids' => []] : ['readable' => $c->node->cases()->readable(
            $c->state,
            $c->actor(),
            \array_map(static fn (Entity $e): string => $e->id, $c->principals()),
            static fn (): bool => false
        )];
    }

    /**
     * Aktionen, die die aktive Figur ausführen darf.
     *
     * @param bool $expected Nur Schritte, auf die der Vorgang wartet, also keine Anmerkungen und Kündigungen
     * @return list<array{party: array{role: string, id: string, name: string}, name: string, spec: array<string, mixed>}>
     */
    public static function actions(Context $c, CaseFile $case, bool $expected = false): array
    {
        return $c->figure() === null ? [] : (new Todo($c->node, $c->state, $c->actor()))->actions($case, $expected);
    }

    private function list(Context $c): Page
    {
        $view = $c->query('ansicht', 'offen');
        $search = \mb_substr($c->query('suche'), 0, 100);
        $cases = $this->node->cases();
        $all = \in_array($view, ['staat', 'angehalten'], true) && $c->isGameMaster();
        $filter = match ($view) {
            'wartend' => ['waiting' => self::waiting($c)],
            'erledigt' => ['open' => false],
            'angehalten' => ['frozen' => true],
            'staat' => [],
            default => ['open' => true],
        } + ($all || $view === 'wartend' ? [] : self::mine($c));
        // Auswahl nach Art und Stand. Vorgänge derselben Gruppe lassen sich gemeinsam bearbeiten.
        $groups = [];
        foreach ($cases->groups($c->state, $filter) as $group) {
            $groups["{$group['type']}|{$group['status']}"] = "{$group['title']} ({$group['count']})";
        }
        $group = isset($groups[$c->query('art')]) ? $c->query('art') : '';
        if ($group !== '') {
            [$filter['type'], $filter['status']] = \explode('|', $group, 2);
        }
        $filter['search'] = $search;
        $params = \array_filter(['ansicht' => $view === 'offen' ? '' : $view, 'art' => $group, 'suche' => $search]);
        $tabs = [
            ['title' => 'Laufend', 'route' => 'vorgaenge', 'active' => $view === 'offen'],
            ['title' => 'Warten auf dich', 'route' => 'vorgaenge', 'params' => ['ansicht' => 'wartend'], 'active' => $view === 'wartend', 'count' => self::countTodo($c)],
            ['title' => 'Erledigt', 'route' => 'vorgaenge', 'params' => ['ansicht' => 'erledigt'], 'active' => $view === 'erledigt'],
        ];
        if ($c->isGameMaster()) {
            $tabs[] = ['title' => 'Alle im Staat', 'route' => 'vorgaenge', 'params' => ['ansicht' => 'staat'], 'active' => $view === 'staat'];
            $frozen = $cases->count($c->state, ['frozen' => true]);
            if ($frozen > 0 || $view === 'angehalten') {
                $tabs[] = ['title' => 'Angehalten', 'route' => 'vorgaenge', 'params' => ['ansicht' => 'angehalten'], 'active' => $view === 'angehalten', 'count' => $frozen];
            }
        }

        return new Page('Vorgänge', [
            Block::tabs($tabs),
            ...($groups === [] && $search === '' ? [] : [Block::form('vorgaenge', [
                Field::hidden('ansicht', $view),
                ...(\count($groups) < 2 ? [] : [Field::select('art', 'Art und Stand', ['' => 'Alle'] + $groups, $group)]),
                Field::make('search', 'suche', 'Suche im Titel', $search),
            ], 'Anzeigen', ['method' => 'get', 'compact' => true, 'style' => ''])]),
            ...self::paged($c, $filter, $group === '' ? self::PER_PAGE : self::PER_PAGE_GROUP, $params, $view === 'wartend' && $search === '' ? 'Gerade wartet kein Vorgang auf dich.' : 'Keine Vorgänge gefunden.', true),
        ], '', [new Button('Neuer Vorgang', 'vorgaenge/neu', [], 'plus', true)]);
    }

    /**
     * Eine Seite einer langen Liste. Gezählt wird in der Datenbank, deshalb stimmt die Zahl auch bei vielen Vorgängen.
     *
     * @param array<string, mixed> $filter siehe `Cases::list()`
     * @param array<string, string> $params Angaben, die beim Blättern erhalten bleiben
     * @param bool $pick mit Kästchen für die gemeinsame Bearbeitung
     * @return list<Block>
     */
    private static function paged(Context $c, array $filter, int $size, array $params, string $empty, bool $pick = false): array
    {
        $total = $c->node->cases()->count($c->state, $filter);
        $pages = \max(1, (int)\ceil($total / $size));
        $page = $c->page($pages);
        $cases = $total === 0 ? [] : $c->node->cases()->list($c->state, $filter, $size, ($page - 1) * $size);
        $caption = $pages === 1 ? '' : ($page - 1) * $size + 1 . ' bis ' . \min($total, $page * $size) . ' von ' . \number_format($total, 0, ',', '.') . ' Vorgängen';
        $picks = [];
        foreach ($pick ? $cases : [] as $case) {
            if (BulkScreen::isPossible($c, $case)) {
                $picks[$case->id] = Inline::check('pick[]', $case->id, "„{$case->title}“ auswählen");
            }
        }
        $table = self::table($c, $cases, $empty, $caption, $picks);

        return [
            $picks === [] ? $table : Block::form(BulkScreen::ROUTE, [...\array_map(Field::hidden(...), \array_keys($params), $params), $table], 'Gemeinsam bearbeiten', ['id' => BulkScreen::PICK, 'wide' => true]),
            Block::pages($page, $pages, $c->route, $params),
        ];
    }

    /** @param list<CaseFile> $cases @param array<string, Inline> $picks Kästchen je Vorgang */
    public static function table(Context $c, array $cases, string $empty = 'Noch keine Vorgänge.', string $caption = '', array $picks = []): Block
    {
        $columns = ['title' => 'Vorgang', 'parties:clear' => 'Beteiligte', 'status:clear' => 'Stand', 'updated:clear' => 'Zuletzt geändert'];

        return Block::table(($picks === [] ? [] : ['pick:pick' => 'Auswahl']) + $columns, \array_map(static fn (CaseFile $case): array => [
            '_route' => 'vorgaenge/' . $case->id,
            'pick' => $picks[$case->id] ?? '',
            'title' => Inline::stack($case->title, $case->definition->title()),
            'parties' => self::names($case),
            'status' => $case->pending !== null ? Inline::badge('Wird übermittelt', 'neutral') : Inline::badge($case->statusTitle(), $case->tone()),
            'updated' => Inline::time($case->updatedAt),
        ], $cases), $empty, $caption);
    }

    private static function names(CaseFile $case): string
    {
        $names = \array_values(\array_unique(\array_map(static fn (array $m): string => $m['name'], \array_merge(...\array_values($case->parties)))));

        return \implode(', ', \array_slice($names, 0, self::NAMES)) . (\count($names) > self::NAMES ? ' und ' . (\count($names) - self::NAMES) . ' weitere' : '');
    }

    private function documents(Context $c): Page
    {
        $types = [];
        foreach ($this->node->definitions()->active($c->state) as $definition) {
            if ($definition->category() === 'documents') {
                $types[] = $definition;
            }
        }

        return new Page('Dokumente', self::paged(
            $c,
            ['type' => \array_map(static fn (Definition $d): string => $d->type(), $types)] + self::mine($c),
            self::PER_PAGE,
            [],
            'Noch keine Dokumente. Gemeinsame Texte und förmliche Zustellungen erscheinen hier.'
        ), 'Texte gemeinsam schreiben und unterschreiben oder Schriftstücke förmlich zustellen.', \array_map(
            static fn (Definition $d): Button => new Button((string)$d->action('open')['title'], 'vorgaenge/neu/' . $d->type(), [], 'file-lines', $d->type() === 'document'),
            \array_values(\array_filter($types, static fn (Definition $d): bool => $c->figure() === null || $c->principalOptions($d->scope('open'), $d->roles()[$d->opener()]['kinds'] ?? null) !== []))
        ));
    }

    private function choose(Context $c): Page
    {
        $blocks = [];
        $areas = $this->node->areas();
        $portals = [];
        foreach ($areas->all() as $key => $area) {
            $portal = isset($area['types']) ? $areas->portal($c->state, $key) : null;
            if ($portal !== null) {
                $portals[$portal['title'] . ' ' . $portal['url']] ??= ['title' => $portal['title'], 'text' => '', 'route' => $portal['url']];
                $portals[$portal['title'] . ' ' . $portal['url']]['text'] .= ($portals[$portal['title'] . ' ' . $portal['url']]['text'] === '' ? '' : ', ') . $area['title'];
            }
        }
        if ($portals !== []) {
            $blocks[] = Block::section('Eigene Portale', [Block::items(\array_values($portals))], "Diese Angelegenheiten erledigst du in {$c->state->name} dort.");
        }
        $own = $areas->isBuiltin($c->state, 'services') ? $this->node->offers()->list($c->state) : [];
        if ($own !== []) {
            $blocks[] = Block::section("Leistungen ({$c->state->name})", [self::offers($c, $own)]);
        }
        foreach ($this->node->peers()->connected($c->state) as $peer) {
            $blocks[] = Block::details('Leistungen (' . $peer['name'] . ')', [Block::buttons([new Button('Leistungen anzeigen', 'leistungen', ['staat' => $peer['peer_id']])])]);
        }
        $groups = [];
        $abroad = $this->node->peers()->connected($c->state) !== [];
        foreach ($areas->openable($c->state) as $definition) {
            $definition = $this->node->ui()->shown($c->state, $definition);
            $portal = $areas->portalFor($c->state, $definition->type()) !== null;
            if ((!$portal || $abroad) && $c->principalOptions($definition->scope('open'), $definition->roles()[$definition->opener()]['kinds'] ?? null) !== []) {
                $groups[$portal ? 'abroad' : $definition->category()][] = ['title' => (string)$definition->action('open')['title'], 'text' => $definition->description(), 'route' => 'vorgaenge/neu/' . $definition->type()];
            }
        }
        foreach (['administration' => 'Behörden und Anträge', 'abroad' => 'Anträge in anderen Staaten', 'documents' => 'Dokumente', 'diplomacy' => 'Diplomatie', 'economy' => 'Wirtschaft'] as $category => $title) {
            if (isset($groups[$category])) {
                $blocks[] = Block::section($title, [Block::items($groups[$category])]);
                unset($groups[$category]);
            }
        }
        if ($groups !== []) {
            $blocks[] = Block::section('Weitere', [Block::items(\array_merge(...\array_values($groups)))]);
        }
        $blocked = [];
        foreach ($areas->openable($c->state) as $definition) {
            $kinds = $definition->roles()[$definition->opener()]['kinds'] ?? null;
            $reason = $kinds !== null && \in_array('state', $kinds, true) ? $c->onlyInstitution($definition->scope('open')) : null;
            if ($reason !== null && $c->principalOptions($definition->scope('open'), $kinds) === []) {
                $blocked[] = ['title' => (string)$definition->action('open')['title'], 'text' => $reason];
            }
        }
        if ($blocked !== []) {
            $blocks[] = Block::details('Was dein Amt noch nicht erlaubt', [Block::items($blocked)], true);
        }

        return new Page('Neuer Vorgang', $blocks, 'Wähle, was du beginnen möchtest.', [], ['vorgaenge' => 'Vorgänge']);
    }

    /** Leistungen zum Anklicken. Was sich von hier aus nicht beantragen lässt, fehlt. @param list<array<string, mixed>> $offers */
    public static function offers(Context $c, array $offers): Block
    {
        $areas = $c->node->areas();
        $openable = $areas->openable($c->state);
        $items = [];
        foreach ($offers as $o) {
            $id = $o['institution_id'] ?? $o['institution']['id'];
            $portal = Entity::stateOf($id) === $c->state->id ? $areas->portalFor($c->state, $o['type']) : null;
            if ($portal !== null || isset($openable[$o['type']])) {
                $items[] = [
                    'title' => $o['title'], 'text' => $o['description'], 'meta' => [$o['institution_name'] ?? $o['institution']['name'], ...($portal === null ? [] : [$portal['title']])],
                    'route' => $portal['url'] ?? "vorgaenge/neu/{$o['type']}?an={$id}",
                ];
            }
        }

        return Block::items($items, $offers === [] ? 'Keine Leistungen eingetragen.' : 'Keine Leistungen, die du von hier aus beantragen kannst.');
    }

    private function open(Context $c): Page|Response
    {
        $definition = $this->node->definitions()->find($c->param('type'));
        if ($definition === null || !isset($this->node->areas()->openable($c->state)[$definition->type()])) {
            throw UserError::notFound('Diese Vorgangsart');
        }
        $definition = $this->node->ui()->shown($c->state, $definition);
        $portal = $this->node->areas()->portalFor($c->state, $definition->type());
        $spec = $definition->action('open');
        $openerRole = $definition->opener();
        $as = $c->principalOptions($definition->scope('open'), $definition->roles()[$openerRole]['kinds'] ?? null);
        if ($as === []) {
            throw UserError::denied($this->whyNot($c, $definition));
        }
        if ($c->isPost()) {
            $party = $c->post('as');
            if (!isset($as[$party])) {
                throw new UserError('Bitte wähle, für wen du handelst.', 'as');
            }
            $parties = [];
            foreach ($definition->roles() as $role => $r) {
                $input = $c->post('party_' . $role);
                foreach (\array_filter(\array_map(\trim(...), \preg_split('/[,;\n]+/', $input) ?: []), static fn (string $v): bool => $v !== '') as $address) {
                    $parties[$role][] = CaseForm::resolve($c, $address, 'party_' . $role)->id;
                }
            }
            foreach ($portal === null ? [] : $parties[$definition->host()] ?? [] as $id) {
                if (Entity::stateOf($id) === $c->state->id) {
                    throw new UserError("Anträge an Behörden in {$c->state->name} nimmt „{$portal['title']}“ an. Hier geht es nur um andere Staaten.", 'party_' . $definition->host());
                }
            }
            $related = $c->post('related');
            $case = $this->node->cases()->open($c->state, $c->actor(), $definition->type(), $party, $parties, CaseForm::data($c, $spec['fields'] ?? []), [
                'title' => $c->post('case_title'), 'step' => $c->stepId(),
            ] + (Codec::isUuid($related) ? ['related' => $related] : []));

            $what = $definition->category() === 'administration' ? 'Dein Antrag' : "„{$case->title}“";

            return $c->redirect('vorgaenge/' . $case->id, match (true) {
                $case->status === '_rejected' => '', // Den Grund nennt die Seite des Vorgangs.
                $case->pending !== null => "{$what} ist gespeichert und wird übermittelt.",
                default => "{$what} ist abgeschickt.",
            });
        }
        $fields = [];
        $selected = (string)$c->old('as', isset($as[$c->query('als')]) ? $c->query('als') : \array_key_first($as));
        $fields[] = \count($as) > 1 ? Field::select('as', 'Handeln als', $as, $selected, ['required' => true]) : Field::hidden('as', (string)\array_key_first($as));
        foreach ($definition->roles() as $role => $r) {
            $many = (bool)($r['many'] ?? false);
            if ($role === $openerRole && !$many) {
                continue;
            }
            $preset = '';
            if ($role === $definition->host() || ($role !== $openerRole && \count($definition->roles()) === 2) || $role === $openerRole) {
                $preset = CaseForm::addressOf($c, $c->query('an'));
            }
            $kinds = \array_map(static fn (string $k): string => Entity::KINDS[$k] ?? $k, $r['kinds'] ?? []);
            $fields[] = Field::entity('party_' . $role, $r['title'], $c->old('party_' . $role, $preset), [
                'required' => !($r['optional'] ?? false), 'kinds' => $r['kinds'] ?? null, 'multiple' => $many, 'max' => 2000,
                'help' => ($many ? 'Trenne mehrere Adressen mit Komma. ' : '') . ($kinds === [] ? '' : 'Möglich: ' . \implode(', ', $kinds) . '.'),
            ]);
        }
        // Verweise dürfen einfache Felder vorbelegen, etwa `?symbol=BRAU` oder `?limit=12.50 NAD@mn_…`, Beträge auch nur
        // mit der Währung. Abgeschickt wird erst nach Durchsicht.
        $given = [];
        foreach ($spec['fields'] ?? [] as $field) {
            if ($field['type'] === 'money' && \preg_match('/^(?:(\d{1,18}(?:\.\d{1,8})?) )?([A-Z0-9]{2,8})@(mn_[a-z0-9]{10,60})$/D', $c->query($field['name']), $m) === 1) {
                $given[$field['name']] = ['amount' => $m[1], 'currency' => $m[2], 'issuer' => $m[3]];
            } elseif ($c->query($field['name']) !== '' && \in_array($field['type'], ['text', 'choice', 'integer', 'decimal', 'date'], true)) {
                $given[$field['name']] = \mb_substr($c->query($field['name']), 0, 250);
            }
        }
        \array_push($fields, ...CaseForm::fields($c, $spec['fields'] ?? [], $given));
        if (!isset($definition->data['subject'])) {
            $fields[] = Field::text('case_title', 'Titel des Vorgangs', $c->old('case_title'), ['max' => 200, 'help' => 'Ohne Angabe heißt der Vorgang „' . $definition->title() . '“.']);
        }
        if (Codec::isUuid($c->query('zu')) || Codec::isUuid((string)$c->old('related'))) {
            $fields[] = Field::hidden('related', (string)$c->old('related', $c->query('zu')));
        }

        return new Page((string)$spec['title'], [...($portal === null ? [] : [Block::notice("Hier stellst du den Antrag bei einem anderen Staat. Für Behörden in {$c->state->name} ist „{$portal['title']}“ da.", 'info', new Button('Zum Portal', $portal['url'], [], 'arrow-right'))]), ...$this->node->ui()->extensions('new:' . $definition->type(), $c), Block::form('vorgaenge/neu/' . $definition->type(), $fields, $spec['submit'] ?? 'Absenden', ['cancel' => 'vorgaenge'])], $definition->description(), [], ['vorgaenge' => 'Vorgänge', 'vorgaenge/neu' => 'Neu']);
    }

    /** Erklärt, welches Amt für eine neue Akte fehlt. */
    private function whyNot(Context $c, Definition $definition): string
    {
        $title = "„{$definition->action('open')['title']}“";
        $kinds = $definition->roles()[$definition->opener()]['kinds'] ?? null;
        $only = $kinds !== null && \in_array('state', $kinds, true) ? $c->onlyInstitution($definition->scope('open')) : null;
        if ($only !== null) {
            return "{$title} kann nur, wer für den Staat handelt. {$only}";
        }
        if ($c->figure()?->kind === 'player' && $kinds !== null && \in_array('person', $kinds, true)) {
            return "{$title} kann nur eine Figur. Du handelst gerade selbst als Spieler. Wechsle zu einer deiner Figuren.";
        }
        $kinds = \array_map(static fn (string $k): string => Entity::KINDS[$k] ?? $k, $kinds ?? []);

        return "{$title} kannst du nur mit einem passenden Amt oder einer Vollmacht" . ($kinds === [] ? '.' : ' bei: ' . \implode(', ', $kinds) . '.')
            . " Nötig ist die Befugnis „{$definition->title()}: {$definition->action('open')['title']}“. Ämter vergeben die Staatsleitung und die Spielleitung.";
    }

    private function visible(Context $c): CaseFile
    {
        $case = $this->node->cases()->get($c->state, $c->param('id'));
        if (!$c->isGameMaster() && !$c->isOperator() && ($c->figure() === null || !$this->node->cases()->visibleTo($c->actor(), $case))) {
            foreach ($c->figures() as $figure) {
                if ($this->node->cases()->visibleTo(\MuLink\Identity\Actor::figure($figure), $case)) {
                    throw UserError::otherFigure('Dieser Vorgang', $figure);
                }
            }
            throw UserError::denied('Diese Akte dürfen nur die Beteiligten lesen.');
        }

        return $case;
    }

    private function show(Context $c): Page|Response
    {
        $case = $this->visible($c);
        $route = 'vorgaenge/' . $case->id;
        if ($c->isPost()) {
            return $this->act($c, $case, $route);
        }
        $definition = $case->definition;
        $page = $c->page();
        $entries = $this->node->cases()->history($c->state, $case->id, self::STEPS + 1, ($page - 1) * self::STEPS);
        $versions = \count($this->node->cases()->entriesWith($case, 'text'));
        $blocks = $this->state($c, $case, $route);
        \array_push($blocks, ...$this->message($c, $case));
        \array_push($blocks, ...$this->forms($c, $case, $route));
        \array_push($blocks, ...$this->node->ui()->extensions('case:' . $case->type(), $c, $case));
        $record = $case->record;
        $view = CaseForm::view($c, $this->summaryFields($this->node->ui()->shown($c->state, $definition)), $record, $route . '/datei');
        if ($view !== []) {
            $blocks[] = Block::section(isset($record['text']) ? 'Aktuelle Fassung' : 'Akte', $view, '', $versions > 1 ? [new Button($versions . ' Fassungen vergleichen', $route . '/fassungen', [], 'code-compare')] : []);
        }
        $progress = $this->progress($case);
        if ($progress !== null) {
            $blocks[] = $progress;
        }
        $blocks[] = Block::section('Beteiligte', [$this->parties($c, $case)]);
        $blocks[] = Block::section('Verlauf', [$this->timeline($c, $case, $entries, $route, $versions > 1), Block::pages($page, (int)\ceil($case->headSeq / self::STEPS), $route)], '', $entries === [] ? [] : [new Button('Beleg herunterladen', $route . '/beleg', [], 'file-shield')]);
        $related = $this->related($c, $case);
        if ($related !== []) {
            $blocks[] = Block::section('Zugehörige Vorgänge', [self::table($c, $related)]);
        }

        return new Page($case->title, $blocks, $definition->title() . ', Aktenzeichen ' . CaseForm::short($case->id) . '. Verwaltet von: ' . $c->stateName($case->hostId) . '.', [], ['vorgaenge' => 'Vorgänge'], Inline::badge($case->statusTitle(), $case->tone()));
    }

    /** Felder, die den Inhalt des Vorgangs ausmachen. @return list<array<string, mixed>> */
    private function summaryFields(Definition $definition): array
    {
        $fields = [];
        foreach ($definition->actions() as $name => $spec) {
            if ($name !== 'open' && (($spec['concurrent'] ?? false) || ($spec['style'] ?? '') === 'danger')) {
                continue;
            }
            foreach ($spec['fields'] ?? [] as $field) {
                if ($name === 'open' ? $field['name'] !== 'note' : !\in_array($field['name'], self::TALK, true)) {
                    $fields[$field['name']] ??= $field;
                }
            }
        }

        return \array_values($fields);
    }

    private function act(Context $c, CaseFile $case, string $route): Response
    {
        $form = $c->form();
        if ($form === 'withdraw-step') {
            if ($case->pending === null || $c->figure() === null || !$this->node->cases()->permitsPending($c->state, $c->actor(), $case)) {
                throw UserError::denied('Zurückziehen darf den Schritt nur, wer ihn auch ausführen darf.');
            }
            $this->node->cases()->withdraw($c->state, $case);

            return $c->redirect($route, 'Der Schritt wird zurückgezogen, sobald die Gegenseite das bestätigt.', [], 'info');
        }
        if ($form === 'unfreeze') {
            if (!$c->isOperator()) {
                throw UserError::denied();
            }
            $this->node->cases()->unfreeze($c->state, $case->id);
            $this->node->audit()->add($c->state->id, $c->accountId(), 'case.unfrozen', ['case' => $case->id]);

            return $c->redirect($route, 'Die Sperre ist aufgehoben. Der Stand wird neu abgeglichen.');
        }
        [$action, $party] = \explode('|', $form, 2) + ['', ''];
        $spec = $case->definition->action($action) ?? throw UserError::notFound('Diese Aktion');
        if ($this->node->areas()->handler($c->state, $case, $party) !== null) {
            throw UserError::denied('Diesen Vorgang bearbeitet ein eigenes Portal des Staates.');
        }
        if (($spec['internal'] ?? false) === true) {
            throw UserError::denied('Diese Aktion führt die Software selbst aus.');
        }
        $after = $this->node->cases()->act($c->state, $case->id, $c->actor(), $party, $action, CaseForm::data($c, $spec['fields'] ?? []), $c->stepId(), (int)$c->post('seq'));

        return $c->redirect($route, $after->pending === null ? "Erledigt: {$spec['title']}." : "„{$spec['title']}“ ist gespeichert und wird übermittelt.", [], $after->pending === null ? 'success' : 'info');
    }

    /** @return list<Block> */
    private function state(Context $c, CaseFile $case, string $route): array
    {
        $blocks = [];
        if ($case->frozen !== null) {
            $blocks[] = Block::notice("Dieser Vorgang ist angehalten: {$case->frozen} Die Betreiber beider Staaten müssen sich abstimmen. Bis dahin gilt der zuletzt gemeinsam bestätigte Stand.", 'danger');
            if ($c->isOperator()) {
                $blocks[] = Block::form($route, [], 'Sperre aufheben und neu abgleichen', ['id' => 'unfreeze', 'style' => '', 'confirm' => 'Hast du dich mit der Gegenseite abgestimmt?']);
            }
        }
        if ($case->status === '_rejected') {
            $blocks[] = Block::notice('Die Gegenseite hat den Vorgang nicht angenommen: ' . (string)$case->value('_error', 'kein Grund genannt'), 'danger');
        }
        if ($case->pending !== null) {
            $title = (string)($case->definition->action($case->pending['action'])['title'] ?? $case->pending['action']);
            $stalled = $case->pending['stalled'] ?? null;
            $blocks[] = Block::notice(
                "„{$title}“ wird übermittelt. Empfänger: {$c->stateName($case->hostId)}." . ($stalled === null ? ' Das wiederholt sich von selbst, bis die Gegenseite antwortet.' : " Die Übermittlung ist gescheitert: {$stalled}"),
                $stalled === null ? 'info' : 'warning'
            );
            if ($c->figure() !== null && $this->node->cases()->permitsPending($c->state, $c->actor(), $case) && $case->pending['at'] < $this->node->clock->now() - 60) {
                $blocks[] = Block::form($route, [], 'Schritt zurückziehen', ['id' => 'withdraw-step', 'style' => '']);
            }
        }
        foreach ($case->final ? [] : $case->ownParties() as $party) {
            $app = $this->node->areas()->handler($c->state, $case, $party['id']);
            if ($app !== null) {
                $portal = $this->node->areas()->portalFor($c->state, $case->type());
                $blocks[] = Block::notice("Diesen Vorgang bearbeitet „{$portal['title']}“ für „{$party['name']}“. Entscheidungen von dort erscheinen hier von selbst.", 'info', $c->may($party['id'], $case->type() . '.*') || $c->isGameMaster() ? new Button('Zum Portal', $portal['url'], [], 'arrow-right') : null);
            }
        }

        return $blocks;
    }

    /** @return list<Block> */
    private function forms(Context $c, CaseFile $case, string $route): array
    {
        $actions = self::actions($c, $case);
        if ($actions === []) {
            return $this->blocked($c, $case);
        }
        $several = \count(\array_unique(\array_column(\array_column($actions, 'party'), 'id'))) > 1;
        $issues = function (array $spec) use ($case): array {
            // Bei mitgebrachten Vorgangsarten bestimmt die Gegenseite, was ein Knopf bewirkt. Das muss dabeistehen.
            $subject = isset($spec['issues']) && !$case->definition->own ? $case->party((string)$spec['issues']['subject']) : null;

            return $subject === null ? [] : [Block::notice('Mit diesem Schritt stellst du einen Nachweis aus: „' . ($spec['issues']['title'] ?? $case->definition->title()) . '“. Inhaber: ' . $subject['name'] . '.', 'warning')];
        };
        // Zuerst die wichtigste Aktion, dann, was den Vorgang sonst voranbringt, zuletzt, was ihn abbricht. Knöpfe ohne Angaben
        // stehen vor Formularen.
        $forms = [];
        $main = self::mainAction($case->definition, $case->status, \array_column($actions, 'spec'));
        foreach ($actions as $i => $action) {
            $spec = $this->node->ui()->shown($c->state, $case->definition)->action($action['name']) ?? $action['spec'];
            $id = $action['name'] . '|' . $action['party']['id'];
            $title = $spec['title'] . ($several ? ' (' . $action['party']['name'] . ')' : '');
            $danger = ($spec['style'] ?? '') === 'danger';
            $values = ($spec['resets'] ?? []) !== [] || isset($spec['clears']) ? $case->record : [];
            $options = ['id' => $id, 'style' => $i === $main ? 'primary' : ($danger ? 'danger' : '')] + ($danger && ($spec['fields'] ?? []) === [] ? ['confirm' => "{$spec['title']}?"] : []);
            $form = Block::form($route, [Field::hidden('seq', (string)$case->headSeq), ...CaseForm::fields($c, $spec['fields'] ?? [], \array_diff_key($values, ['note' => 1]), $id)], $spec['title'], $options);
            $rank = $i === $main ? 0 : ($danger ? 5 : (($spec['concurrent'] ?? false) ? 3 : 1));
            if (($spec['fields'] ?? []) === []) {
                $forms[$rank] = [...($forms[$rank] ?? []), ...($several ? [Block::section($action['party']['name'], [...$issues($spec), $form])] : [...$issues($spec), $form])];
            } else {
                $forms[$rank === 0 ? 0 : $rank + 1][] = Block::details($title, [...$issues($spec), $form], $i === $main || ($c->error !== null && $c->form() === $id));
            }
        }
        \ksort($forms);
        $hint = '';
        foreach ($actions as $action) {
            if (isset($action['spec']['pins'])) {
                $hint = 'Deine Zustimmung gilt genau für die unten gezeigte Fassung.';
            }
        }

        return [Block::section('Deine Möglichkeiten', \array_merge(...\array_values($forms)), $hint)];
    }

    /**
     * Wartet der Vorgang auf eine Seite, für die der Leser nicht handeln darf, sagt ein Hinweis, was ihm fehlt.
     *
     * @return list<Block>
     */
    private function blocked(Context $c, CaseFile $case): array
    {
        foreach ($case->ownParties() as $party) {
            foreach ($this->node->areas()->handler($c->state, $case, $party['id']) !== null ? [] : $case->actionsFor($party['role'], $party['id']) as $name => $spec) {
                if ($this->node->cases()->entrustedTo($c->state, $case->definition, $name, $party['role'], $party['id'], $case->parties) !== null) {
                    continue;
                }
                $scope = $case->definition->scope($name);
                $reason = $party['id'] === $c->state->entityId() ? $c->onlyInstitution($scope) : null;
                if ($reason === null && $c->isGameMaster() && $c->figure() !== null && !($spec['concurrent'] ?? false) && ($spec['style'] ?? '') !== 'danger') {
                    $reason = $c->missing($party['id'], $scope);
                }
                if ($reason !== null) {
                    return [Block::notice("„{$spec['title']}“ kann jetzt „{$party['name']}“. {$reason}")];
                }
            }
        }

        return [];
    }

    /**
     * Was die andere Seite zuletzt geschrieben hat, steht über den Antworten und nicht erst im Verlauf.
     *
     * @return list<Block>
     */
    private function message(Context $c, CaseFile $case): array
    {
        $last = $case->headSeq === 0 ? null : $this->node->cases()->entry($c->state, $case->id, $case->headSeq);
        // Nur für die Seite, die jetzt antworten soll.
        $replies = \array_filter(self::actions($c, $case, true), static fn (array $a): bool => $last !== null && $a['party']['id'] !== $last['party_id']);
        if ($last === null || $last['action'] === 'open' || $replies === []) {
            return [];
        }
        $spec = $case->definition->action($last['action']);
        $fields = \array_values(\array_filter($spec['fields'] ?? [], static fn (array $f): bool => \in_array($f['name'], self::TALK, true) && ($last['data'][$f['name']] ?? '') !== ''));
        if ($fields === []) {
            return [];
        }

        return [Block::section($fields[0]['title'] . ' (' . $this->node->entities()->name((string)$last['party_id']) . ')', [Block::text(\implode("\n\n", \array_map(static fn (array $f): string => (string)$last['data'][$f['name']], $fields)))])];
    }

    /** Wer bei gemeinsamen Schritten schon zugestimmt hat. */
    private function progress(CaseFile $case): ?Block
    {
        $rows = $columns = [];
        foreach ($case->definition->actions() as $name => $spec) {
            if (($spec['when'] ?? '') !== 'all' || (!isset($case->progress[$name]) && !\in_array($case->status, (array)$spec['from'], true))) {
                continue;
            }
            foreach ((array)$spec['by'] as $role) {
                foreach ($case->parties[$role] ?? [] as $member) {
                    $rows[$member['id']]['name'] = $member['name'];
                    $rows[$member['id']][$name] = \in_array($member['id'], $case->progress[$name] ?? [], true) ? Inline::badge('Erfolgt', 'success') : Inline::badge('Offen', 'neutral');
                }
            }
            $columns[$name] = $spec['title'];
        }

        return $rows === [] ? null : Block::section('Zustimmungen', [Block::table(['name' => 'Seite'] + $columns, \array_values($rows))]);
    }

    private function parties(Context $c, CaseFile $case): Block
    {
        $rows = [];
        foreach ($case->parties as $role => $members) {
            foreach ($members as $member) {
                $rows[] = [
                    'name' => Inline::link($member['name'], 'adressbuch/' . $member['id']), 'role' => (string)($case->definition->roles()[$role]['title'] ?? $role), 'state' => $c->stateName($member['state']),
                ];
            }
        }

        return Block::table(['name' => 'Name', 'role:clear' => 'Rolle', 'state:clear' => 'Staat'], $rows);
    }

    /** @param list<array<string, mixed>> $entries die neuesten zuerst, einer mehr als gezeigt wird */
    private function timeline(Context $c, CaseFile $case, array $entries, string $route, bool $versions): Block
    {
        $items = [];
        foreach (\array_slice($entries, 0, self::STEPS) as $i => $entry) {
            $previous = $entries[$i + 1]['status'] ?? null;
            $spec = $this->node->ui()->shown($c->state, $case->definition)->action($entry['action']);
            $actor = $entry['actor'];
            $party = '';
            foreach ($case->parties as $members) {
                foreach ($members as $member) {
                    if ($member['id'] === $entry['party_id'] && $member['name'] !== $actor['name']) {
                        $party = $member['name'];
                    }
                }
            }
            $who = CaseForm::actor($actor) . ($party === '' ? '' : " ({$party})");
            $changed = $previous !== null && $previous !== $entry['status'];
            $fields = $spec['fields'] ?? [];
            if (isset($entry['data']['text']) && $versions) {
                // Lange Texte stehen im Vergleich der Fassungen, im Verlauf nur der Hinweis darauf.
                $fields = \array_filter($fields, static fn (array $f): bool => $f['name'] !== 'text');
            } elseif ($entry['action'] === 'open') {
                $fields = \array_filter($fields, static fn (array $f): bool => $f['name'] === 'note');
            }
            $items[] = [
                'title' => (string)($spec['title'] ?? $entry['action']),
                'tone' => ($spec['style'] ?? '') === 'danger' ? 'danger' : (string)($case->definition->state($entry['status'])['tone'] ?? 'neutral'),
                'meta' => \array_values(\array_filter([$who, $c->stateName($entry['author_id']), Inline::time((int)$entry['at']), $changed ? Inline::badge((string)$case->definition->state($entry['status'])['title'], (string)($case->definition->state($entry['status'])['tone'] ?? 'neutral')) : null])),
                'blocks' => $entry['data'] === null ? [Block::buttons([new Button('Ganzen Schritt lesen', $route . '/schritt/' . $entry['seq'])])] : CaseForm::view($c, \array_values($fields), $entry['data'], $route . '/datei'),
            ];
        }

        return $items === [] ? Block::notice('Der erste Schritt ist noch unterwegs.') : Block::timeline($items);
    }

    /** @return list<CaseFile> */
    private function related(Context $c, CaseFile $case): array
    {
        $related = $this->node->cases()->list($c->state, ['related' => $case->id], 50);
        $parent = $case->related === null ? null : $this->node->cases()->find($c->state, $case->related);

        return \array_values(\array_filter([$parent, ...$related], fn (?CaseFile $r): bool => $r !== null && ($c->isGameMaster() || ($c->figure() !== null && $this->node->cases()->visibleTo($c->actor(), $r)))));
    }

    /** Ein einzelner Schritt mit allen Angaben, etwa wenn sie für den Verlauf zu lang sind. */
    private function step(Context $c): Page
    {
        $case = $this->visible($c);
        $route = 'vorgaenge/' . $case->id;
        $entry = $this->node->cases()->entry($c->state, $case->id, (int)$c->param('seq')) ?? throw UserError::notFound('Dieser Schritt');
        $spec = $this->node->ui()->shown($c->state, $case->definition)->action($entry['action']);

        return new Page((string)($spec['title'] ?? $entry['action']), [
            Block::facts(['Von' => CaseForm::actor($entry['actor']), 'Staat' => $c->stateName($entry['author_id']), 'Zeitpunkt' => Inline::time((int)$entry['at'])]),
            ...CaseForm::view($c, $spec['fields'] ?? [], $entry['data'], $route . '/datei'),
        ], $case->title, [], ['vorgaenge' => 'Vorgänge', $route => $case->title]);
    }

    private function versions(Context $c): Page
    {
        $case = $this->visible($c);
        $cases = $this->node->cases();
        $versions = $cases->entriesWith($case, 'text');
        if ($versions === []) {
            throw UserError::notFound('Eine Textfassung');
        }
        $count = \count($versions);
        $to = \max(1, \min($count, (int)$c->query('bis', (string)$count)));
        $from = \max(1, \min($count, (int)$c->query('von', (string)\max(1, $to - 1))));
        $options = [];
        foreach ($versions as $i => $version) {
            // Ältere Fassungen erreicht man über die Adresse, sonst würde die Auswahl endlos lang.
            if ($i >= $count - self::VERSIONS || $i === $from - 1 || $i === $to - 1) {
                $options[(string)($i + 1)] = 'Fassung ' . ($i + 1) . ' vom ' . $c->date($version['at'], true) . ' (' . $version['name'] . ')';
            }
        }
        $text = static fn (int $number, string $field = 'text'): string => (string)($cases->entry($c->state, $case->id, $versions[$number - 1]['seq'])['data'][$field] ?? '');
        $route = 'vorgaenge/' . $case->id;
        [$before, $after, $note] = [$text($from), $text($to), $text($to, 'note')];

        return new Page('Fassungen vergleichen', [
            Block::form($route . '/fassungen', [Field::select('von', 'Von', $options, (string)$from), Field::select('bis', 'Bis', $options, (string)$to)], 'Vergleichen', ['method' => 'get', 'compact' => true, 'style' => '']),
            ...($note === '' ? [] : [Block::section('Anmerkung zur Fassung ' . $to, [Block::text($note)])]),
            Block::section("Änderungen von Fassung {$from} zu Fassung {$to}", [
                $before === $after ? Block::notice('Beide Fassungen haben denselben Text.') : Block::diff($before, $after),
            ]),
        ], $case->title, [], ['vorgaenge' => 'Vorgänge', $route => $case->title]);
    }

    private function evidence(Context $c): Response
    {
        $case = $this->visible($c);
        $name = 'beleg-' . \strtolower(CaseForm::short($case->id)) . '-' . \gmdate('Y-m-d', $this->node->clock->now()) . '.json';

        return Response::download($this->node->cases()->evidenceFile($c->state, $case->id), $name, 'application/json');
    }

    private function file(Context $c): Response
    {
        $case = $this->visible($c);
        $name = $this->node->cases()->fileName($c->state, $case->id, $c->param('digest')) ?? throw UserError::notFound('Die Datei');

        return $this->node->blobs()->response($c->param('digest'), $name);
    }
}
