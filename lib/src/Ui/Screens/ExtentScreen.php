<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Modules\Extent;
use MuLink\Modules\Kit;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Einrichtung nach Ziel und danach die eine Seite mit allen Einstellungen. */
final class ExtentScreen extends Screen
{
    public const SETUP = 'einrichten';

    public const SETTINGS = 'einstellungen';

    private const STEPS = ['ziel' => 'Ziel', 'bausteine' => 'Bausteine', 'wirtschaft' => 'Wirtschaft', 'verwaltung' => 'Verwaltung', 'partner' => 'Partnerland'];

    public function register(Ui $ui): void
    {
        $ui->route(self::SETUP, $this->start(...), ['gameMaster' => true, 'nav' => 'umfang']);
        $ui->route(self::SETUP . '/{schritt}', $this->step(...), ['gameMaster' => true, 'nav' => 'umfang']);
        $ui->route(self::SETTINGS, $this->settings(...), ['gameMaster' => true, 'nav' => 'umfang']);
        $master = static fn (Context $c): bool => $c->isGameMaster();
        $ui->nav('admin', 'umfang', 'Einstellungen', self::SETTINGS, [
            'icon' => 'sliders', 'sort' => 95, 'in' => Extent::SMALL, 'visible' => $master, 'count' => fn (Context $c): int => $c->isGameMaster() ? \count($this->node->peers()->list($c->state, 'invited')) : 0,
        ]);
        $ui->nav('admin', 'umfang-aendern', 'Umfang', self::SETUP . '/ziel', ['icon' => 'layer-group', 'under' => 'module', 'visible' => $master]);
    }

    private function log(Context $c, string $action, array $detail = []): void
    {
        $this->node->audit()->add($c->state->id, $c->accountId(), $action, $detail);
    }

    private static function actor(Context $c): Actor
    {
        return $c->figure() === null ? Actor::system('Spielleitung') : $c->actor();
    }

    // Einrichtung

    private function start(Context $c): Response
    {
        return $c->redirect(self::SETUP . '/ziel');
    }

    /** Schritte für den gewählten Umfang. @return list<string> */
    private function steps(Context $c): array
    {
        $extent = $this->node->extent();
        $economy = $extent->economy() !== null && ($extent->of($c->state) === Extent::ECONOMY || ($extent->setup($c->state)['economy'] ?? false) === true);

        return ['ziel', 'bausteine', ...($economy ? ['wirtschaft'] : []), ...($extent->isPlain($c->state) ? [] : ['verwaltung']), 'partner'];
    }

    private function step(Context $c): Page|Response
    {
        $steps = $this->steps($c);
        $step = $c->param('schritt');
        $place = \array_search($step, $steps, true);
        if ($place === false) {
            throw UserError::notFound();
        }
        $result = match ($step) {
            'ziel' => $this->goal($c),
            'bausteine' => $this->kits($c),
            'wirtschaft' => $this->economy($c),
            'verwaltung' => $this->administration($c),
            default => $this->partner($c),
        };
        if ($result instanceof Page) {
            // Vor der Wahl des Ziels steht noch nicht fest, wie viele Schritte es werden.
            $intro = $step === 'ziel' ? $result->intro : 'Schritt ' . ($place + 1) . ' von ' . \count($steps) . '. ' . $result->intro;

            return new Page($result->title, $result->blocks, $intro, [], $place === 0 ? [] : [self::SETUP . '/' . $steps[$place - 1] => 'Zurück: ' . self::STEPS[$steps[$place - 1]]]);
        }
        if ($result !== null) {
            return $result;
        }
        // Mit der Antwort eines Schritts können sich die folgenden ändern.
        $steps = $this->steps($c);
        $next = $steps[(int)\array_search($step, $steps, true) + 1] ?? null;

        return $next === null ? $this->done($c) : $c->redirect(self::SETUP . '/' . $next);
    }

    private function done(Context $c): Response
    {
        $extent = $this->node->extent();
        $extent->finish($c->state);
        $this->log($c, 'extent.ready', ['extent' => $extent->of($c->state)]);
        $home = match ($extent->of($c->state)) {
            Extent::WHOLE => '', Extent::ECONOMY => $extent->economy()?->route(), default => $extent->home($c->state),
        } ?? self::SETTINGS;

        return $c->redirect($home, "{$c->state->name} ist eingerichtet.");
    }

    /** Jeder Schritt gibt `null` zurück, wenn er erledigt ist. */
    private function goal(Context $c): Page|Response|null
    {
        $extent = $this->node->extent();
        $current = $extent->of($c->state);
        $beginning = $extent->isBeginning($c->state);
        $choices = $extent->choices();
        if ($c->isPost()) {
            $goal = $c->post('goal');
            if (!isset($choices[$goal])) {
                throw new UserError('Bitte wähle, was du machen möchtest.', 'goal');
            }
            $order = \array_keys(Extent::ALL);
            $smaller = \array_search($goal, $order, true) < \array_search($current, $order, true);
            if ($goal !== $current) {
                $extent->change($c->state, $goal);
                $this->log($c, 'extent.changed', ['extent' => $goal]);
            }
            if ($beginning) {
                return null;
            }
            if ($goal === $current || $smaller) {
                return $c->redirect($extent->isPlain($c->state) ? self::SETTINGS : 'verwaltung', $goal === $current ? '' : 'Der Umfang ist jetzt kleiner. Alles, was verschwunden ist, bleibt gespeichert.');
            }

            return null;
        }
        $form = Block::form(self::SETUP . '/ziel', [Field::radio('goal', 'Dein Ziel', $choices, (string)$c->old('goal', $current), ['required' => true])], $beginning ? 'Weiter' : 'Übernehmen', $beginning ? [] : ['cancel' => $extent->isPlain($c->state) ? self::SETTINGS : 'verwaltung']);

        return new Page('Was möchtest du machen?', [$form], $beginning ? 'Du kannst klein anfangen und später mehr dazunehmen.' : 'Ein größerer Umfang behält alles, was da ist. Ein kleinerer blendet nur aus.');
    }

    /** @return array<string, string> Eingaben eines Bausteins, leere mit dem Vorschlag gefüllt */
    private static function values(Context $c, Kit $kit): array
    {
        $values = $kit->defaults($c->state);
        foreach ($values as $name => $default) {
            $values[$name] = $c->post($name) === '' ? $default : $c->post($name);
        }

        return $values;
    }

    /** Kästchen und Felder eines Bausteins. Solange das Kästchen leer ist, blendet das Aussehen die Felder aus. */
    private function choice(Context $c, string $id, Kit $kit, bool $on): Block
    {
        return Block::fieldset($kit->title(), [
            Field::checkbox('kit_' . $id, $kit->title() . ' nutzen', (bool)$c->old('kit_' . $id, $on || $kit->isOn($c->state))), ...($kit->isReady($c->state) ? [] : $kit->fields($c)),
        ], $kit->text())->with(['optional' => true]);
    }

    private function kits(Context $c): ?Page
    {
        $extent = $this->node->extent();
        $kits = $extent->kits();
        // Die Wirtschaft rechnet mit Konten.
        $needsBank = $extent->of($c->state) === Extent::ECONOMY;
        if ($c->isPost()) {
            $chosen = \array_filter($kits, static fn (Kit $kit, string $id): bool => $c->post('kit_' . $id) === '1' || ($id === 'bank' && $needsBank), \ARRAY_FILTER_USE_BOTH);
            $economy = $c->post('kit_wirtschaft') === '1';
            if ($chosen === [] && $extent->isPlain($c->state)) {
                throw new UserError('Bitte wähle mindestens einen Baustein.');
            }
            if ($economy && isset($kits['bank'])) {
                $chosen += ['bank' => $kits['bank']];
            }
            $this->node->db->transaction(function () use ($c, $kits, $chosen): void {
                foreach ($chosen as $id => $kit) {
                    if (!$kit->isOn($c->state) || !$kit->isReady($c->state)) {
                        $kit->start($c->state, self::actor($c), self::values($c, $kit));
                        $this->log($c, 'kit.started', ['kit' => $id]);
                    }
                }
                foreach ($this->node->extent()->isPlain($c->state) ? \array_diff_key($kits, $chosen) : [] as $id => $kit) {
                    if ($kit->isOn($c->state)) {
                        $kit->stop($c->state);
                        $this->log($c, 'kit.stopped', ['kit' => $id]);
                    }
                }
            });
            $extent->note($c->state, ['economy' => $economy]);

            return null;
        }
        $beginning = $extent->isBeginning($c->state);
        $fields = $there = [];
        foreach ($kits as $id => $kit) {
            // Ein größerer Umfang nimmt nichts weg. Was schon läuft, steht deshalb nicht zur Wahl.
            if (!$extent->isPlain($c->state) && $kit->isOn($c->state) && $kit->isReady($c->state)) {
                $there[] = $kit->title();
                continue;
            }
            $fields[] = $id === 'bank' && $needsBank
                ? Block::fieldset($kit->title(), $kit->isReady($c->state) ? [] : $kit->fields($c), $kit->text() . ' Gehört hier dazu.')
                : $this->choice($c, $id, $kit, $beginning && $id !== 'post');
        }
        $economy = $extent->economy();
        if (!$extent->isPlain($c->state) && $economy !== null && $economy->isOn($c->state)) {
            $there[] = $economy->title();
        } elseif (!$extent->isPlain($c->state) && $economy !== null) {
            $fields[] = Block::fieldset($economy->title(), [Field::checkbox('kit_wirtschaft', $economy->title() . ' nutzen', (bool)$c->old('kit_wirtschaft', $economy->isOn($c->state)))], $economy->text());
        }

        return new Page($extent->isPlain($c->state) ? 'Was möchtest du verbinden?' : 'Was gehört dazu?', [...($there === [] ? [] : [Block::notice('Schon dabei: ' . \implode(', ', $there) . '.', 'success')]), Block::form(self::SETUP . '/bausteine', $fields, 'Weiter')], ($extent->isPlain($c->state) ? 'Alles andere bleibt unsichtbar.' : 'Behörden und Ausweise kommen im nächsten Schritt.') . ($fields === [] ? '' : ' Die Felder sind mit Vorschlägen gefüllt.'));
    }

    private function economy(Context $c): ?Page
    {
        $kit = $this->node->extent()->economy() ?? throw UserError::notFound();
        if ($c->isPost()) {
            $kit->start($c->state, self::actor($c), self::values($c, $kit));
            $this->log($c, 'kit.started', ['kit' => 'wirtschaft']);

            return null;
        }

        return new Page('Wie soll die Wirtschaft laufen?', [Block::form(self::SETUP . '/wirtschaft', $kit->fields($c), 'Weiter')], 'Die Vorschläge passen für den Anfang. Du kannst alles später ändern.');
    }

    private function administration(Context $c): ?Page
    {
        $administration = $this->node->administration();
        $sizes = $administration->sizes();
        if ($c->isPost()) {
            $size = $c->post('size');
            if ($size !== '' && !isset($sizes[$size])) {
                throw new UserError('Bitte wähle eine Größe.', 'size');
            }
            $this->node->members()->setAutomatic($c->state, $c->post('figures') === 'eine');
            if ($size !== '') {
                $keys = \array_column($administration->plan($c->state, $size), 'key');
                // Wer den Staat einrichtet, darf hier alles vergeben.
                $all = static function (): void {
                };
                $administration->build($c->state, $size, $keys, [], $c->accountId(), $all, true, true);
                if ($c->figure()?->kind === 'person') {
                    $administration->takeOver($c->state, $c->figure(), self::actor($c), $all);
                }
            }

            return null;
        }

        return new Page('Wie groß soll die Verwaltung sein?', [Block::form(self::SETUP . '/verwaltung', [
            Field::radio('size', 'Größe', \array_map(static fn (array $s): array => [$s['title'], $s['text']], $sizes) + ['' => ['Noch keine', 'Du legst Behörden und Ämter später selbst an.']], (string)$c->old('size', (string)\array_key_first($sizes)), ['settled' => true]),
            Field::radio('figures', 'Figuren', [
                'eine' => ['Jedes Mitglied spielt eine Figur', 'Sie entsteht beim ersten Besuch und heißt wie das Konto. Weitere kann jeder selbst anlegen.'],
                'mehr' => ['Jedes Mitglied legt seine Figuren selbst an', 'Gut für Rollenspiel mit mehreren Personen.'],
            ], (string)$c->old('figures', 'eine'), ['required' => true]),
        ], 'Weiter')], 'Alle Ämter übernimmst zuerst du. Später gibst du sie weiter.');
    }

    private function partner(Context $c): ?Page
    {
        if ($c->isPost()) {
            if ($c->post('skip') === '1') {
                return null;
            }
            $this->connect($c);

            return null;
        }
        $connected = $this->node->peers()->connected($c->state);

        return new Page('Mit welchem Land möchtest du dich verbinden?', [
            ...($connected === [] ? [] : [Block::notice('Schon verbunden: ' . \implode(', ', \array_column($connected, 'name')) . '.', 'success')]),
            Block::form(self::SETUP . '/partner', [self::addressField($c)], 'Verbinden und fertig', ['secondary' => [['Überspringen', 'skip', '1']]]),
            Block::copy('Deine Adresse für andere Länder', $c->state->address),
        ], 'Das andere Land bekommt eine Anfrage und muss zustimmen.');
    }

    private static function addressField(Context $c): Field
    {
        return Field::text('address', 'Adresse des anderen Landes', $c->old('address'), ['max' => 300, 'placeholder' => 'navaria.example', 'help' => 'Die Internetadresse des Forums oder der Anwendung. Ein Link von dort geht auch.']);
    }

    private function connect(Context $c): string
    {
        if ($c->post('address') === '') {
            throw new UserError('Bitte gib die Adresse des anderen Landes an.', 'address');
        }
        $id = $this->node->peers()->request($c->state, $c->post('address'));
        $this->log($c, 'peer.request', ['peer' => $id]);

        return $id;
    }

    // Einstellungen

    private function settings(Context $c): Page|Response
    {
        if ($c->isPost()) {
            return $this->change($c);
        }
        $extent = $this->node->extent();
        $plain = $extent->isPlain($c->state);
        $background = $this->node->ui()->background();
        $blocks = [];
        if ($extent->isBeginning($c->state)) {
            $blocks[] = Block::notice('Die Einrichtung ist noch nicht fertig.', 'info', new Button('Weiter einrichten', self::SETUP, [], 'arrow-right', true));
        }
        if ($background['tone'] !== 'success' && $c->isOperator()) {
            $blocks[] = Block::notice("**{$background['title']}** {$background['text']}", $background['tone'], isset($background['route']) ? new Button('Ansehen', $background['route']) : null);
        }
        if ($c->isOperator() && !$extent->isBeginning($c->state) && $this->node->settings->get($c->state->id, 'recovery_saved') === null) {
            $blocks[] = Block::notice('Lade einmal die Wiederherstellungsdatei herunter. Damit rettest du dein Land, falls der Server ausfällt.', 'warning', new Button('Herunterladen', 'verwaltung/schluessel', [], 'key'));
        }
        $blocks[] = $this->peers($c);
        $blocks[] = Block::section('Bausteine', \array_map(fn (string $id, Kit $kit): Block => $this->kit($c, $id, $kit), \array_keys($extent->kits()), $extent->kits()));
        [$title, $text] = $extent->choices()[$extent->of($c->state)] ?? Extent::ALL[$extent->of($c->state)];
        $blocks[] = Block::section('Umfang', [Block::text("**{$title}.** {$text}"), Block::buttons([new Button('Umfang ändern', self::SETUP . '/ziel', [], 'layer-group')])], 'Ein größerer Umfang behält alles, was da ist. Ein kleinerer blendet nur aus.');
        $advanced = $this->node->ui()->advanced($c);
        if ($plain && $advanced !== []) {
            $blocks[] = Block::details('Erweitert', [Block::text('Das brauchst du nur selten.'), Block::buttons(\array_map(static fn (array $a): Button => new Button($a['title'], $a['route']), $advanced))]);
        }

        return new Page('Einstellungen', $blocks);
    }

    private function peers(Context $c): Block
    {
        $rows = [];
        foreach ($this->node->peers()->list($c->state) as $peer) {
            [$title, $tone] = NetworkScreen::STATUS[$peer['status']] ?? [(string)$peer['status'], 'neutral'];
            $hidden = static fn (string $form): array => ['_form' => $form, 'peer' => $peer['peer_id']];
            $rows[] = [
                'name' => Inline::stack((string)($peer['name'] ?? 'Unbekanntes Land'), (string)$peer['address']), 'status' => Inline::badge($title, $tone),
                'act' => !$c->isOperator() ? '' : match ($peer['status']) {
                    'invited' => Inline::row(Inline::post('Annehmen', self::SETTINGS, $hidden('accept'), 'primary'), Inline::post('Ablehnen', self::SETTINGS, $hidden('decline'))),
                    'requested' => Inline::post('Zurückziehen', self::SETTINGS, $hidden('end')),
                    'connected' => Inline::post('Trennen', self::SETTINGS, $hidden('end'), '', 'Verbindung wirklich beenden? Laufende Flüge und Zahlungen bleiben dann stehen.'),
                    default => '',
                },
            ];
        }

        return Block::section('Partnerländer', [
            Block::table(['name:clear' => 'Land', 'status:clear' => 'Stand', 'act' => ''], $rows, 'Noch kein Land verbunden.'),
            ...($c->isOperator() ? [Block::form(self::SETTINGS, [self::addressField($c)], 'Land verbinden', ['id' => 'peer', 'style' => ''])] : []),
        ], 'Deine Adresse für andere Länder: ' . $c->state->address);
    }

    private function kit(Context $c, string $id, Kit $kit): Block
    {
        $hidden = Field::hidden('kit', $id);
        if (!$kit->isOn($c->state)) {
            return Block::details($kit->title() . ' (aus)', [Block::text($kit->text()), Block::form(self::SETTINGS, [$hidden, ...($kit->isReady($c->state) ? [] : $kit->fields($c))], 'Einschalten', ['id' => 'start-' . $id])], $c->form() === 'start-' . $id);
        }
        $controls = $kit->controls($c);
        $locked = $id === 'bank' && $this->node->extent()->economy()?->isOn($c->state) === true;

        return Block::details($kit->title(), [
            Block::text($kit->text()),
            ...($controls === [] ? [] : [Block::form(self::SETTINGS, [$hidden, ...$controls], 'Speichern', ['id' => 'save-' . $id])]),
            ...($locked ? [Block::notice('Die Wirtschaft braucht die Bank. Deshalb lässt sie sich hier nicht ausschalten.')]
                : [Block::form(self::SETTINGS, [$hidden], 'Ausschalten', ['id' => 'stop-' . $id, 'style' => ''])]),
        ], $c->form() === 'save-' . $id);
    }

    private function change(Context $c): Response
    {
        $peers = $this->node->peers();
        $form = $c->form();
        if (\in_array($form, ['peer', 'accept', 'decline', 'end'], true)) {
            if (!$c->isOperator()) {
                throw UserError::denied('Verbindungen verwalten nur die Betreiber.');
            }
            $id = $form === 'peer' ? $this->connect($c) : $c->post('peer');
            match ($form) {
                'accept' => $peers->accept($c->state, $id), 'decline' => $peers->decline($c->state, $id), 'end' => $peers->end($c->state, $id), default => null,
            };
            $form === 'peer' || $this->log($c, 'peer.' . $form, ['peer' => $id]);
            $connected = ($peers->find($c->state, $id)['status'] ?? '') === 'connected';

            return $c->redirect(self::SETTINGS, match (true) {
                $form === 'decline' => 'Die Anfrage ist abgelehnt.', $form === 'end' => 'Die Verbindung ist beendet.', $connected => 'Die Verbindung steht.', default => 'Die Anfrage ist unterwegs. Jetzt muss das andere Land zustimmen.',
            });
        }
        [$action, $id] = \explode('-', $form, 2) + ['', ''];
        $kit = $this->node->extent()->kits()[$id] ?? throw UserError::notFound('Diesen Baustein');
        switch ($action) {
            case 'start':
                $this->node->db->transaction(fn () => $kit->start($c->state, self::actor($c), self::values($c, $kit)));
                break;
            case 'stop':
                $kit->stop($c->state);
                break;
            case 'save':
                $kit->save($c);
                break;
            default:
                throw UserError::notFound('Diese Aktion');
        }
        $this->log($c, 'kit.' . ['start' => 'started', 'stop' => 'stopped', 'save' => 'changed'][$action], ['kit' => $id]);

        return $c->redirect(self::SETTINGS, match ($action) {
            'start' => "„{$kit->title()}“ ist eingeschaltet.", 'stop' => "„{$kit->title()}“ ist aus. Was darin steht, bleibt gespeichert.", default => 'Gespeichert.',
        });
    }
}
