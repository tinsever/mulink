<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Services\Administration;
use MuLink\Support\Clock;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Behörden, Ämter, Vollmachten, Leistungen und Register des eigenen Staates. */
final class StateScreen extends Screen
{
    /** Teilnehmer, die Ämter vergeben. */
    private const BODIES = ['institution', 'company', 'bank', 'organization'];


    public function register(Ui $ui): void
    {
        $bodies = ['nav' => 'behoerden'];
        $ui->route('behoerden', $this->bodies(...), $bodies);
        $ui->route('behoerden/neu', $this->create(...), $bodies);
        $ui->route('behoerden/{id}', $this->body(...), $bodies);
        $ui->route('behoerden/{id}/aemter/{position}', $this->position(...), $bodies);
        $ui->nav('state', 'behoerden', 'Behörden und Ämter', 'behoerden', ['icon' => 'landmark', 'sort' => 10]);
        $services = ['nav' => 'leistungen', 'area' => 'services'];
        $ui->route('leistungen', $this->services(...), $services + ['abroad' => true]);
        $ui->route('leistungen/bearbeiten', $this->service(...), $services);
        $ui->nav('state', 'leistungen', 'Leistungen', 'leistungen', ['icon' => 'bell-concierge', 'sort' => 20, 'area' => 'services']);
        $keep = ['nav' => 'register', 'area' => 'registers'];
        $registers = $keep + ['public' => true];
        $ui->route('register', $this->registers(...), $registers);
        $ui->route('register/neu', $this->editRegister(...), $keep);
        $ui->route('register/{id}', $this->showRegister(...), $registers);
        $ui->route('register/{id}/bearbeiten', $this->editRegister(...), $keep);
        $ui->route('register/{id}/eintrag', $this->editItem(...), $keep);
        $ui->route('register/{id}/eintrag/{item}', $this->item(...), $registers);
        $ui->nav('state', 'register', 'Register', 'register', ['icon' => 'book', 'sort' => 30, 'public' => true, 'area' => 'registers']);
    }

    /** Erklärt „Darf für den Staat handeln“ mit Beispielen, die es in diesem Staat gibt. */
    private static function forStateHelp(Context $c): string
    {
        $examples = \array_keys(\array_filter(['Verträge und Anerkennungen' => $c->node->areas()->isBuiltin($c->state, 'diplomacy'), 'die Post des Staates' => $c->node->areas()->isBuiltin($c->state, 'mail')]));

        return 'Dann gelten die Befugnisse der Ämter dort auch für den Staat selbst' . ($examples === [] ? '' : ', etwa für ' . \implode(' und ', $examples)) . '. Endet ein Amt, endet beides sofort.';
    }

    /**
     * Befugnisse abgeschalteter Bereiche und Module stehen nicht im Formular. Sie bleiben trotzdem, sonst wären sie nach dem
     * Wiedereinschalten weg.
     *
     * @param list<string> $before @param list<string> $chosen @return list<string>
     */
    public static function keepHidden(Context $c, array $before, array $chosen): array
    {
        return [...$chosen, ...\array_values(\array_diff($before, \array_keys($c->node->authority()->scopes($c->state)), $chosen))];
    }

    private static function actor(Context $c): Actor
    {
        return $c->figure() === null ? Actor::system('Spielleitung') : $c->actor();
    }

    // Behörden

    private function bodies(Context $c): Page
    {
        $rows = [];
        $first = true;
        $positions = $this->node->authority()->positionsByEntity($c->state);
        foreach ($this->node->entities()->listLocal($c->state, ['state', ...self::BODIES]) as $entity) {
            $first = $first && $entity->kind !== 'institution';
            $holders = [];
            foreach ($positions[$entity->id] ?? [] as $position) {
                \array_push($holders, ...\array_map(static fn (array $h): string => "{$h['name']} ({$position['title']})", $position['holders']));
            }
            $rows[] = [
                'name' => Inline::entity($entity, false), '_route' => 'behoerden/' . $entity->id, 'kind' => $entity->kindTitle(), 'offices' => $holders === [] ? Inline::muted('Keine Ämter besetzt') : \implode(', ', $holders),
                'status' => $entity->status !== 'active' ? Inline::badge('Geschlossen', 'neutral') : ($entity->actsForState ? Inline::badge('Handelt für den Staat', 'info') : ''),
            ];
        }

        $create = self::mayCreate($c);

        return new Page('Behörden und Ämter', [
            ...($create && $first ? [Block::notice('Hier gibt es noch keine Behörden. „Verwaltung aufbauen“ legt Behörden, Ämter und Leistungen in einem Schritt an.', 'info', AdministrationScreen::button(true))] : []),
            Block::table(['name' => 'Name', 'kind:clear' => 'Art', 'offices' => 'Ämter', 'status' => ''], $rows),
        ], 'Ämter geben Figuren Befugnisse. Endet ein Amt, enden sie sofort.', $create ? [new Button('Behörde oder Organisation anlegen', 'behoerden/neu', [], 'plus', !$first), ...($first ? [] : [AdministrationScreen::button()])] : []);
    }

    /** Darf Behörden anlegen: Spielleitung oder ein Amt beim Staat, das Ämter besetzt. */
    public static function mayCreate(Context $c): bool
    {
        return $c->isGameMaster() || $c->may($c->state->entityId(), 'office.manage');
    }

    private function create(Context $c): Page|Response
    {
        if (!self::mayCreate($c)) {
            throw UserError::denied();
        }
        $kinds = \array_intersect_key(Entity::KINDS, \array_flip(self::BODIES));
        if ($c->isPost()) {
            if (!isset($kinds[$c->post('kind')])) {
                throw new UserError('Bitte wähle die Art.', 'kind');
            }
            $entity = $this->node->db->transaction(function () use ($c): Entity {
                $entity = $this->node->entities()->create($c->state, $c->post('kind'), $c->post('name'), $c->post('local_name') ?: null, ['description' => $c->post('description')]);
                $this->node->audit()->add($c->state->id, $c->accountId(), 'entity.created', ['entity' => $entity->id, 'name' => $entity->name]);
                if ($c->post('acts_for_state') === '1') {
                    $this->actForState($c, $entity, true);
                }

                return $entity;
            });

            return $c->redirect('behoerden/' . $entity->id, 'Angelegt. Richte jetzt die Ämter ein.');
        }

        return new Page('Behörde oder Organisation anlegen', [Block::form('behoerden/neu', [
            Field::select('kind', 'Art', $kinds, (string)$c->old('kind', 'institution'), ['required' => true]), Field::text('name', 'Name', $c->old('name'), ['required' => true, 'max' => 120, 'placeholder' => 'Auswärtiges Amt']),
            Field::text('local_name', 'Adresse vor dem @', $c->old('local_name'), ['max' => 40, 'help' => "Ohne Angabe wird sie aus dem Namen gebildet. Dahinter steht @{$c->state->address}."]),
            Field::textarea('description', 'Beschreibung', $c->old('description'), ['max' => 5000, 'rows' => 4]),
            ...($c->mayDelegateState() ? [Field::checkbox('acts_for_state', 'Darf für den Staat handeln', (bool)$c->old('acts_for_state', false), ['help' => self::forStateHelp($c) . ' Nur für Behörden. Du kannst das später ändern.'])] : []),
        ], 'Anlegen', ['cancel' => 'behoerden'])], '', [], ['behoerden' => 'Behörden und Ämter']);
    }

    /** Schaltet um, ob die Ämter einer Behörde auch für den Staat gelten. */
    private function actForState(Context $c, Entity $entity, bool $acts): void
    {
        if (!$c->mayDelegateState()) {
            throw UserError::denied('Für den Staat handeln lässt eine Behörde nur, wer alle Befugnisse des Staates hat, oder die Spielleitung.');
        }
        if ($acts !== $entity->actsForState) {
            $this->node->entities()->setActsForState($entity, $acts);
            $this->node->audit()->add($c->state->id, $c->accountId(), $acts ? 'entity.state-on' : 'entity.state-off', ['entity' => $entity->id, 'name' => $entity->name]);
        }
    }

    private function managed(Context $c): Entity
    {
        $entity = $this->node->entities()->findLocal($c->param('id'));
        if ($entity === null || $entity->stateId !== $c->state->id) {
            throw UserError::notFound('Diese Behörde');
        }

        return $entity;
    }

    private function body(Context $c): Page|Response
    {
        $entity = $this->managed($c);
        $route = 'behoerden/' . $entity->id;
        $manages = $c->manages($entity);
        if ($c->isPost()) {
            if (!$manages) {
                throw UserError::denied();
            }

            return $this->change($c, $entity, $route);
        }
        $blocks = [];
        $rows = [];
        foreach ($this->node->authority()->positions($entity->id) as $position) {
            $holders = \array_map(fn (array $h): Inline => Inline::row(
                Inline::link($h['name'], 'adressbuch/' . $h['holder_id']),
                ...($h['until'] === null ? [] : [Inline::muted('bis ' . \gmdate('d.m.Y', (int)$h['until']))]),
                ...($h['note'] === Administration::INTERIM ? [Inline::muted('vorläufig')] : []),
                ...($manages ? [Inline::post('Entlassen', $route, ['_form' => 'end', 'mandate' => $h['id']], '', "{$h['name']} aus dem Amt „{$position['title']}“ entlassen?")] : [])
            ), $position['holders']);
            $rows[] = [
                'title' => $manages ? Inline::link($position['title'], "{$route}/aemter/{$position['id']}") : $position['title'], 'holder' => $holders === [] ? Inline::muted('Unbesetzt') : Inline::row(...$holders),
                'scopes' => Inline::muted($this->scopeText($c, $position['scopes'])),
            ];
        }
        $blocks[] = Block::section('Ämter', [Block::table(['title' => 'Amt', 'holder:clear' => 'Inhaber', 'scopes' => 'Befugnisse'], $rows, 'Noch keine Ämter.')], '', $manages ? [new Button('Amt schaffen', "{$route}/aemter/neu", [], 'plus')] : []);
        if ($manages && $rows !== []) {
            $positions = [];
            foreach ($this->node->authority()->positions($entity->id) as $position) {
                $positions[$position['id']] = $position['title'];
            }
            $blocks[] = Block::details('Amt besetzen', [Block::form($route, [
                Field::select('position', 'Amt', $positions, (string)$c->old('position'), ['required' => true]), Field::entity('holder', 'Figur', $c->old('holder'), ['required' => true, 'kinds' => ['person']]),
                Field::make('date', 'until', 'Befristet bis', $c->old('until')),
                Field::radio('replace', 'Bisherige Inhaber', ['1' => ['Scheiden aus', 'Ihre Befugnisse enden im selben Augenblick'], '0' => ['Bleiben im Amt', 'Mehrere Personen teilen sich das Amt']], (string)$c->old('replace', '1'), ['required' => true]),
            ], 'Besetzen', ['id' => 'appoint'])], $c->form() === 'appoint');
        }
        \array_push($blocks, ...$this->forState($c, $entity, $route, $manages));
        $blocks[] = Block::section('Vollmachten', [$this->proxies($c, $entity, $route, $manages)]);
        if ($manages) {
            $blocks[] = Block::details('Vollmacht erteilen', [$this->proxyForm($c, $route)], $c->form() === 'proxy');
            $history = \array_map(fn (array $m): array => [
                'title' => $m['title'], 'holder' => (string)$m['holder_name'], 'since' => Inline::time((int)$m['since'], true), 'end' => $m['ended_at'] === null ? ($m['until'] === null ? 'Läuft' : Inline::day((int)$m['until'])) : Inline::time((int)$m['ended_at'], true),
            ], $this->node->authority()->history($entity->id));
            $blocks[] = Block::details('Frühere und aktuelle Inhaber', [Block::table(['title' => 'Amt oder Vollmacht', 'holder:clear' => 'Figur', 'since' => 'Seit', 'end' => 'Ende'], $history)]);
            if ($entity->kind !== 'state') {
                $blocks[] = Block::details('Angaben bearbeiten', [Block::form($route, [
                    Field::text('name', 'Name', $c->old('name', $entity->name, 'edit'), ['required' => true, 'max' => 120]), Field::textarea('description', 'Beschreibung', $c->old('description', $entity->text('description'), 'edit'), ['max' => 5000, 'rows' => 5]),
                    Field::text('website', 'Webseite', $c->old('website', $entity->text('website'), 'edit'), ['max' => 500]), Field::checkbox('listed', 'Im Adressbuch zeigen', (bool)$c->old('listed', $entity->listed, 'edit')),
                    Field::file('image', 'Bild oder Wappen', ['help' => 'PNG, JPEG oder WebP bis 250 KB.', 'accept' => 'image/png,image/jpeg,image/webp']),
                ], 'Speichern', ['id' => 'edit'])], $c->form() === 'edit');
                $blocks[] = $entity->status === 'active'
                    ? Block::form($route, [], 'Schließen', ['id' => 'close', 'style' => 'danger', 'confirm' => "„{$entity->name}“ schließen? Sie handelt dann nicht mehr und nimmt nichts mehr an."])
                    : Block::form($route, [], 'Wieder eröffnen', ['id' => 'reopen', 'style' => '']);
            }
        }
        \array_push($blocks, ...$this->node->ui()->extensions('body', $c, $entity));

        return new Page($entity->name, $blocks, $entity->text('description'), [new Button('Profil', 'adressbuch/' . $entity->id, [], 'address-card')], ['behoerden' => 'Behörden und Ämter'], Inline::badge($entity->kindTitle()));
    }

    /** Welche Ämter für den Staat selbst handeln. @return list<Block> */
    private function forState(Context $c, Entity $entity, string $route, bool $manages): array
    {
        if ($entity->kind === 'state') {
            $rows = [];
            foreach ($this->node->entities()->listLocal($c->state, ['institution']) as $body) {
                foreach ($body->actsForState && $body->status === 'active' ? $this->node->authority()->positions($body->id) : [] as $position) {
                    $rows[] = [
                        'body' => Inline::link($body->name, 'behoerden/' . $body->id), 'title' => $position['title'],
                        'holder' => $position['holders'] === [] ? Inline::muted('Unbesetzt') : \implode(', ', \array_column($position['holders'], 'name')), 'scopes' => Inline::muted($this->scopeText($c, $position['scopes'])),
                    ];
                }
            }

            return $rows === [] ? [] : [Block::section('Behörden, die für den Staat handeln', [Block::table(['body' => 'Behörde', 'title' => 'Amt', 'holder:clear' => 'Inhaber', 'scopes' => 'Befugnisse'], $rows)], 'Die Befugnisse dieser Ämter gelten auch für den Staat. Den Staat selbst verwalten sie nicht.')];
        }
        if ($entity->kind !== 'institution' || $entity->status !== 'active' || (!$entity->actsForState && !$manages)) {
            return [];
        }
        $may = $manages && $c->mayDelegateState();

        return [Block::section('Handeln für den Staat', [
            Block::text($entity->actsForState
                ? "Diese Behörde darf für den Staat handeln. Die Befugnisse ihrer Ämter gelten auch für „{$c->state->name}“ selbst. Vollmachten dieser Behörde gelten nur hier. Ämter des Staates besetzen und Anwendungen für ihn anschließen kann die Behörde nicht."
                : "Die Ämter gelten bisher nur für diese Behörde. Für „{$c->state->name}“ selbst handeln kann sie damit nicht."
                . ($may ? '' : ' Ändern kann das, wer alle Befugnisse des Staates hat, oder die Spielleitung.')),
            ...($may ? [Block::form($route, [Field::checkbox('acts_for_state', 'Darf für den Staat handeln', $entity->actsForState, ['help' => self::forStateHelp($c)])], 'Speichern', ['id' => 'state', 'style' => ''])] : []),
        ])];
    }

    /** @param list<string> $scopes */
    private function scopeText(Context $c, array $scopes): string
    {
        $all = $this->node->authority()->scopes($c->state);
        // Was es im Staat gerade nicht gibt, hat keine Bezeichnung und wirkt auch nicht.
        $names = \array_values(\array_filter(\array_map(static fn (string $s): string => $all[$s] ?? '', $scopes)));

        return \count($names) > 4 ? \implode(', ', \array_slice($names, 0, 4)) . ' und ' . (\count($names) - 4) . ' weitere' : \implode(', ', $names);
    }

    public static function readImage(Context $c, string $field, int $kilobytes = 250): ?string
    {
        $file = $c->request->files[$field] ?? null;
        if ($file === null) {
            return null;
        }
        $type = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($file['content']);
        if (!\in_array($type, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new UserError('Bitte wähle ein Bild als PNG, JPEG oder WebP.', $field);
        }
        if (\strlen($file['content']) > $kilobytes * 1024) {
            throw new UserError("Das Bild ist zu groß. Erlaubt sind {$kilobytes} KB.", $field);
        }

        return 'data:' . $type . ';base64,' . \base64_encode($file['content']);
    }

    private function change(Context $c, Entity $entity, string $route): Response
    {
        $authority = $this->node->authority();
        $actor = self::actor($c);
        switch ($c->form()) {
            case 'appoint':
                $position = $this->ownPosition($entity, $c->post('position'));
                self::mayGrant($c, $position['scopes'], $entity, 'position', true);
                $holder = CaseForm::resolve($c, $c->post('holder'), 'holder');
                $authority->appoint($c->state, $position['id'], $holder, $actor, Clock::endOf($c->post('until') ?: null), $c->post('replace') !== '0');

                return $c->redirect($route, "{$holder->name} hat das Amt übernommen.");
            case 'proxy':
                self::mayGrant($c, $c->postList('scopes'), $entity);
                $holder = CaseForm::resolve($c, $c->post('holder'), 'holder');
                $authority->grant($c->state, $entity, $holder, $c->post('title'), $c->postList('scopes'), $actor, Clock::endOf($c->post('until') ?: null), $c->post('note'));

                return $c->redirect($route, "{$holder->name} ist bevollmächtigt.");
            case 'end':
                foreach ($authority->history($entity->id) as $mandate) {
                    if ($mandate['id'] === $c->post('mandate')) {
                        if ($mandate['holder_id'] !== $c->figure()?->id) {
                            self::mayGrant($c, $mandate['scopes'], $entity, null, $mandate['position_id'] !== null);
                        }
                        $authority->end($c->state, $mandate['id'], $actor);

                        return $c->redirect($route, 'Beendet. Die Befugnisse sind sofort erloschen.');
                    }
                }
                throw UserError::notFound('Dieses Amt');
            case 'edit':
                $profile = ['description' => $c->post('description'), 'website' => $c->post('website'), 'image' => self::readImage($c, 'image') ?? $entity->text('image')];
                $this->node->entities()->update($entity, $c->post('name'), $profile + $entity->profile, $c->post('listed') === '1');

                return $c->redirect($route, 'Gespeichert.');
            case 'state':
                $this->actForState($c, $entity, $c->post('acts_for_state') === '1');

                return $c->redirect($route, $c->post('acts_for_state') === '1' ? "„{$entity->name}“ handelt jetzt auch für den Staat." : "„{$entity->name}“ handelt nicht mehr für den Staat. Die Befugnisse sind sofort erloschen.");
            case 'close':
            case 'reopen':
                if ($entity->kind === 'state') {
                    throw UserError::denied();
                }
                if ($c->form() === 'close') {
                    $this->mayClose($c, $entity);
                }
                if ($entity->actsForState) {
                    $this->node->audit()->add($c->state->id, $c->accountId(), 'entity.state-off', ['entity' => $entity->id, 'name' => $entity->name]);
                }
                $this->node->entities()->setStatus($entity, $c->form() === 'close' ? 'retired' : 'active');

                return $c->redirect($route, $c->form() === 'close' ? 'Geschlossen.' : 'Wieder eröffnet.');
        }
        throw UserError::notFound('Diese Aktion');
    }

    /** Mit der Behörde enden alle Ämter und Vollmachten. Schließen darf sie deshalb nur, wer jede davon auch einzeln beenden dürfte. */
    private function mayClose(Context $c, Entity $entity): void
    {
        if ($c->isGameMaster()) {
            return;
        }
        $allowed = !$entity->actsForState || $this->node->authority()->mayDelegateState($c->actor(), $entity->stateId);
        foreach ($this->node->authority()->history($entity->id) as $mandate) {
            $over = $mandate['ended_at'] !== null || ($mandate['until'] !== null && (int)$mandate['until'] < $this->node->clock->now()) || $mandate['holder_id'] === $c->figure()?->id;
            foreach ($over ? [] : $mandate['scopes'] as $scope) {
                $allowed = $allowed && $this->node->authority()->mayPass($c->actor(), $entity, $scope, $mandate['position_id'] !== null);
            }
        }
        if (!$allowed) {
            throw new UserError('Hier haben Personen Ämter mit mehr Befugnissen, als du selbst hast. Schließen kann diese Stelle nur, wer dieselben Befugnisse hat, oder die Spielleitung.');
        }
    }

    /** @return array<string, mixed> */
    private function ownPosition(Entity $entity, string $id): array
    {
        foreach ($this->node->authority()->positions($entity->id) as $position) {
            if ($position['id'] === $id) {
                return $position;
            }
        }
        throw UserError::notFound('Dieses Amt');
    }

    private function position(Context $c): Page|Response
    {
        $entity = $this->managed($c);
        if (!$c->manages($entity)) {
            throw UserError::denied();
        }
        $route = 'behoerden/' . $entity->id;
        $position = $c->param('position') === 'neu' ? null : $this->ownPosition($entity, $c->param('position'));
        if ($c->isPost()) {
            if ($position !== null) {
                self::mayGrant($c, $position['scopes'], $entity, null, true);
            }
            if ($c->form() === 'close' && $position !== null) {
                $this->node->authority()->closePosition($c->state, $position['id'], self::actor($c));

                return $c->redirect($route, 'Das Amt ist abgeschafft.');
            }
            $scopes = $c->postList('scopes');
            $kept = self::keepHidden($c, $position['scopes'] ?? [], $scopes);
            if ($kept === []) {
                throw new UserError('Bitte wähle mindestens eine Befugnis.', 'scopes');
            }
            self::mayGrant($c, $scopes, $entity, 'scopes', true);
            if ($position === null) {
                $this->node->authority()->createPosition($c->state, $entity, $c->post('title'), $scopes, (int)$c->post('sort'));

                return $c->redirect($route, 'Das Amt ist geschaffen. Besetze es jetzt.');
            }
            $this->node->authority()->updatePosition($c->state, $position['id'], $c->post('title') ?: $position['title'], $kept);

            return $c->redirect($route, 'Gespeichert. Neue Befugnisse gelten sofort.');
        }
        $templates = $position === null ? $this->templates($c, $entity) : [];
        $template = $templates[$c->query('vorlage')] ?? null;
        $blocks = [];
        if ($entity->actsForState) {
            $blocks[] = Block::notice('Diese Behörde handelt für den Staat. Die Befugnisse dieses Amtes gelten deshalb auch dort.');
        } elseif ($template !== null && $template['state'] && $entity->kind === 'institution') {
            $blocks[] = Block::notice('Zu dieser Vorlage gehören Befugnisse, die für den ganzen Staat gelten. Dafür muss die Behörde auch für den Staat handeln dürfen. ' . ($c->mayDelegateState() ? 'Das schaltest du auf ihrer Seite ein.' : 'Das schaltet ein, wer alle Befugnisse des Staates hat, oder die Spielleitung.'), 'warning', new Button('Zur Behörde', $route));
        }
        if ($templates !== [] && $template === null && $c->error === null) {
            $blocks[] = Block::section('Mit einer Vorlage beginnen', [Block::items(\array_map(
                static fn (string $key, array $t): array => ['title' => $t['title'], 'text' => $t['text'], 'route' => "{$route}/aemter/neu?vorlage={$key}"],
                \array_keys($templates),
                $templates
            ))], 'Die Vorlage wählt passende Befugnisse aus. Danach kannst du alles ändern.');
        }
        $form = Block::form("{$route}/aemter/" . ($position['id'] ?? 'neu'), [
            Field::text('title', 'Amtsbezeichnung', $c->old('title', $position['title'] ?? $template['office'] ?? ''), ['required' => true, 'max' => 120, 'placeholder' => 'Außenministerin']),
            ...self::scopeFields($c, (array)$c->old('scopes', $position['scopes'] ?? $template['scopes'] ?? [])),
            Field::make('number', 'sort', 'Reihenfolge', (string)$c->old('sort', (string)($position['sort'] ?? 0)), ['help' => 'Kleine Zahlen stehen oben.']),
        ], $position === null ? 'Amt schaffen' : 'Speichern', ['cancel' => $route]);
        $blocks[] = match (true) {
            $template !== null => Block::section('Vorlage: ' . $template['title'], [$form], $template['text'], [new Button('Andere Vorlage', "{$route}/aemter/neu")]),
            $templates !== [] && $c->error === null => Block::section('Ohne Vorlage', [$form]),
            default => $form,
        };
        if ($position !== null) {
            $blocks[] = Block::form("{$route}/aemter/{$position['id']}", [], 'Amt abschaffen', ['id' => 'close', 'style' => 'danger', 'confirm' => 'Das Amt abschaffen? Alle Inhaber verlieren ihre Befugnisse.']);
        }

        return new Page($position === null ? 'Amt schaffen' : $position['title'], $blocks, $entity->name, [], ['behoerden' => 'Behörden und Ämter', $route => $entity->name]);
    }

    /**
     * Niemand vergibt, ändert oder entzieht mehr, als er selbst hat.
     *
     * @param list<string> $scopes
     * @param bool $office Geht es um ein Amt? Ämter können auch für den Staat gelten, Vollmachten nicht.
     */
    public static function mayGrant(Context $c, array $scopes, Entity $entity, ?string $field = 'scopes', bool $office = false): void
    {
        if ($c->isGameMaster()) {
            return;
        }
        foreach ($scopes as $scope) {
            if ($c->figure() === null || !$c->node->authority()->mayPass($c->actor(), $entity, $scope, $office)) {
                throw new UserError($field === 'scopes'
                    ? 'Du kannst nur Befugnisse vergeben, die du selbst hast.' . ($office && $entity->actsForState ? ' Ämter gelten hier auch für den Staat. Deshalb zählen nur deine Ämter, keine Vollmachten.' : '')
                    : 'Dieses Amt hat mehr Befugnisse als du. Ändern kann es nur, wer dieselben Befugnisse hat, oder die Spielleitung.', $field);
            }
        }
    }

    /**
     * Vorlagen, beschränkt auf das, was die aktive Figur vergeben darf.
     *
     * @return array<string, array{title: string, text: string, office: string, scopes: list<string>, state: bool}>
     */
    private function templates(Context $c, Entity $entity): array
    {
        $templates = $this->node->authority()->templates($c->state, $entity->kind);
        if ($c->isGameMaster()) {
            return $templates;
        }
        $actor = $c->actor();
        foreach ($templates as $key => $template) {
            $templates[$key]['scopes'] = \array_values(\array_filter($template['scopes'], fn (string $scope): bool => $this->node->authority()->mayPass($actor, $entity, $scope, true)));
        }

        return \array_filter($templates, static fn (array $t): bool => $t['scopes'] !== []);
    }

    /**
     * Befugnisse, nach Vorgangsart gruppiert. Gewählte Gruppen stehen offen da, die übrigen hinter einem Aufklapper.
     *
     * @param list<string> $selected
     * @return list<Block>
     */
    public static function scopeFields(Context $c, array $selected): array
    {
        $groups = ['Allgemein' => []];
        foreach ($c->node->authority()->scopes($c->state) as $scope => $title) {
            [$group, $label] = \str_contains($title, ': ') ? \explode(': ', $title, 2) : ['Allgemein', $title];
            $groups[$group][$scope] = \mb_strtoupper(\mb_substr($label, 0, 1)) . \mb_substr($label, 1);
        }
        $open = $more = [];
        foreach ($groups as $group => $options) {
            $chosen = \array_values(\array_intersect($selected, \array_keys($options)));
            $fields = [Field::checks('scopes', $group === 'Allgemein' ? 'Befugnisse' : 'Befugnisse bei „' . $group . '“', $options, $chosen, ['required' => true])];
            if ($group === 'Allgemein' || $chosen !== []) {
                $open[] = Block::fieldset($group . ($chosen === [] ? '' : ' (' . \count($chosen) . ' gewählt)'), $fields);
            } else {
                $more[] = Block::fieldset($group, $fields, '', true);
            }
        }

        return [...$open, ...($more === [] ? [] : [Block::details('Befugnisse bei einzelnen Vorgängen', $more)])];
    }

    private function proxies(Context $c, Entity $entity, string $route, bool $manages): Block
    {
        $rows = [];
        foreach ($this->node->authority()->history($entity->id) as $m) {
            if ($m['position_id'] !== null || $m['ended_at'] !== null || ($m['until'] !== null && (int)$m['until'] < $this->node->clock->now())) {
                continue;
            }
            $rows[] = [
                'title' => $m['title'], 'holder' => Inline::link((string)$m['holder_name'], 'adressbuch/' . $m['holder_id']), 'scopes' => Inline::muted($this->scopeText($c, $m['scopes'])), 'until' => $m['until'] === null ? 'Unbefristet' : Inline::day((int)$m['until']),
                'action' => $manages ? Inline::post('Entziehen', $route, ['_form' => 'end', 'mandate' => $m['id']], '', 'Diese Vollmacht entziehen?') : '',
            ];
        }

        return Block::table(['title' => 'Vollmacht', 'holder:clear' => 'Figur', 'scopes' => 'Befugnisse', 'until' => 'Bis', 'action' => ''], $rows, 'Keine Vollmachten.');
    }

    private function proxyForm(Context $c, string $route): Block
    {
        return Block::form($route, [
            Field::entity('holder', 'Figur', $c->old('holder'), ['required' => true, 'kinds' => ['person']]), Field::text('title', 'Bezeichnung', $c->old('title', 'Vollmacht'), ['max' => 120]),
            ...self::scopeFields($c, (array)$c->old('scopes', [])), Field::make('date', 'until', 'Befristet bis', $c->old('until')), Field::textarea('note', 'Vermerk', $c->old('note'), ['max' => 1000, 'rows' => 2]),
        ], 'Vollmacht erteilen', ['id' => 'proxy']);
    }

    // Leistungen

    private function services(Context $c): Page
    {
        $stateId = $c->query('staat', $c->state->id);
        $options = $c->partnerOptions(true);
        if (!isset($options[$stateId])) {
            throw UserError::notFound('Dieser Staat');
        }
        $own = $stateId === $c->state->id;
        $blocks = [Block::form('leistungen', [Field::select('staat', 'Staat', $options, $stateId)], 'Anzeigen', ['method' => 'get', 'compact' => true, 'style' => ''])];
        $portal = $own ? $this->node->areas()->portal($c->state, 'services') : null;
        if ($portal !== null) {
            $blocks[] = Block::notice("Die Leistungen von {$c->state->name} stehen in einem eigenen Portal. Hier findest du die Leistungen anderer Staaten.", 'info', new Button($portal['title'], $portal['url'], [], 'arrow-right', true));
        } elseif ($own) {
            $manage = self::mayManageServices($c);
            $offers = $this->node->offers()->list($c->state, !$manage);
            $blocks[] = $manage ? Block::table(['title' => 'Leistung', 'institution:clear' => 'Zuständig', 'type:clear' => 'Vorgangsart', 'status' => ''], \array_map(fn (array $o): array => [
                '_route' => 'leistungen/bearbeiten?id=' . $o['id'], 'title' => $o['title'], 'institution' => $o['institution_name'], 'type' => $this->node->definitions()->find($o['type'])?->title() ?? $o['type'], 'status' => $o['active'] ? '' : Inline::badge('Ruht'),
            ], \array_values(\array_filter($offers, fn (array $o): bool => $this->node->definitions()->isActive($c->state, $o['type'])))), 'Noch keine Leistungen. Lege fest, welche Behörde welche Anträge bearbeitet.') : CaseScreen::offers($c, $offers);
        } else {
            try {
                $blocks[] = CaseScreen::offers($c, $this->node->offers()->remote($stateId));
            } catch (ProtocolError $e) {
                $blocks[] = Block::notice($e->getMessage(), 'warning');
            }
        }

        return new Page('Leistungen', $blocks, 'Anträge an Behörden, im eigenen Staat und bei Partnern.', $own && self::mayManageServices($c) ? [new Button('Leistung anbieten', 'leistungen/bearbeiten', [], 'plus', true)] : []);
    }

    public static function mayManageServices(Context $c): bool
    {
        return $c->isGameMaster() || $c->may($c->state->entityId(), 'service.manage');
    }

    private function service(Context $c): Page|Response
    {
        if (!self::mayManageServices($c)) {
            throw UserError::denied();
        }
        $id = $c->query('id') ?: $c->post('id');
        $current = null;
        foreach ($this->node->offers()->list($c->state, false) as $offer) {
            $current = $offer['id'] === $id ? $offer : $current;
        }
        $types = [];
        foreach ($this->node->definitions()->active($c->state) as $definition) {
            if ($definition->category() === 'administration') {
                $types[$definition->type()] = $definition->title();
            }
        }
        $institutions = [];
        foreach ($this->node->entities()->listLocal($c->state, ['institution', 'state', 'organization']) as $entity) {
            if ($entity->status === 'active') {
                $institutions[$entity->id] = $entity->name;
            }
        }
        if ($c->isPost()) {
            if ($c->form() === 'remove' && $current !== null) {
                $this->node->offers()->remove($c->state, $current['id']);

                return $c->redirect('leistungen', 'Die Leistung ist entfernt.');
            }
            if (!isset($types[$c->post('type')], $institutions[$c->post('institution')])) {
                throw new UserError('Bitte wähle Vorgangsart und Behörde.', 'type');
            }
            $this->node->offers()->save($c->state, $current['id'] ?? null, $this->node->entities()->local($c->post('institution')), $c->post('type'), $c->post('title'), $c->post('description'), $c->post('active') === '1');

            return $c->redirect('leistungen', 'Gespeichert.');
        }
        $blocks = [Block::form('leistungen/bearbeiten', [
            Field::hidden('id', (string)($current['id'] ?? '')), Field::select('type', 'Vorgangsart', $types, (string)$c->old('type', $current['type'] ?? ''), ['required' => true]),
            Field::select('institution', 'Zuständige Behörde', $institutions, (string)$c->old('institution', $current['institution_id'] ?? ''), ['required' => true]),
            Field::text('title', 'Titel', $c->old('title', $current['title'] ?? ''), ['max' => 150, 'help' => 'Ohne Angabe gilt der Name der Vorgangsart.']),
            Field::textarea('description', 'Hinweise für Antragsteller', $c->old('description', $current['description'] ?? ''), ['max' => 3000, 'rows' => 4]),
            Field::checkbox('active', 'Wird angeboten', (bool)$c->old('active', (bool)($current['active'] ?? true))),
        ], 'Speichern', ['cancel' => 'leistungen'])];
        if ($current !== null) {
            $blocks[] = Block::form('leistungen/bearbeiten', [Field::hidden('id', $current['id'])], 'Entfernen', ['id' => 'remove', 'style' => 'danger', 'confirm' => 'Diese Leistung entfernen? Laufende Vorgänge bleiben bestehen.']);
        }

        return new Page($current === null ? 'Leistung anbieten' : $current['title'], $blocks, '', [], ['leistungen' => 'Leistungen']);
    }

    // Register

    private function mayKeepRegisters(Context $c): bool
    {
        return $c->isGameMaster() || $c->may($c->state->entityId(), 'register.manage');
    }

    private function registers(Context $c): Page
    {
        $keep = $this->mayKeepRegisters($c);
        $rows = \array_map(static fn (array $r): array => [
            '_route' => 'register/' . $r['id'], 'title' => Inline::stack($r['title'], \mb_strimwidth($r['description'], 0, 140, '…')), 'items' => (string)$r['items'], 'public' => $r['public'] ? 'Öffentlich' : 'Nur intern',
        ], $this->node->registers()->list($c->state, $c->session->accountId() === null));

        return new Page('Register', [Block::table(['title' => 'Register', 'items:num' => 'Einträge', 'public:clear' => 'Zugang'], $rows, 'Noch keine Register.')], 'Verzeichnisse des Staates, etwa Gesetze, Unternehmen oder Fahrzeuge.', $keep ? [new Button('Register anlegen', 'register/neu', [], 'plus', true)] : []);
    }

    /** @return array<string, mixed> */
    private function findRegister(Context $c): array
    {
        foreach ($this->node->registers()->list($c->state, $c->session->accountId() === null) as $register) {
            if ($register['id'] === $c->param('id')) {
                return $register;
            }
        }
        throw UserError::notFound('Dieses Register');
    }

    private function editRegister(Context $c): Page|Response
    {
        if (!$this->mayKeepRegisters($c)) {
            throw UserError::denied();
        }
        $current = $c->param('id') === '' ? null : $this->findRegister($c);
        if ($c->isPost()) {
            if ($current === null) {
                $id = $this->node->registers()->create($c->state, '', $c->post('title'), $c->post('description'), $c->post('public') === '1');

                return $c->redirect('register/' . $id, 'Das Register ist angelegt.');
            }
            if ($c->post('title') === '') {
                throw new UserError('Bitte gib einen Titel an.', 'title');
            }
            $this->node->registers()->update($c->state, $current['id'], $c->post('title'), $c->post('description'), $c->post('public') === '1');

            return $c->redirect('register/' . $current['id'], 'Gespeichert.');
        }

        return new Page($current === null ? 'Register anlegen' : $current['title'], [Block::form($current === null ? 'register/neu' : "register/{$current['id']}/bearbeiten", [
            Field::text('title', 'Titel', $c->old('title', $current['title'] ?? ''), ['required' => true, 'max' => 120, 'placeholder' => 'Handelsregister']), Field::textarea('description', 'Beschreibung', $c->old('description', $current['description'] ?? ''), ['max' => 2000, 'rows' => 3]),
            Field::checkbox('public', 'Öffentlich, auch für andere Staaten abrufbar', (bool)$c->old('public', (bool)($current['public'] ?? true))),
        ], $current === null ? 'Anlegen' : 'Speichern', ['cancel' => $current === null ? 'register' : 'register/' . $current['id']])], '', [], ['register' => 'Register']);
    }

    private function showRegister(Context $c): Page
    {
        $register = $this->findRegister($c);
        $search = \mb_substr($c->query('suche'), 0, 100);
        $page = $c->page();
        $items = $this->node->registers()->items($register['id'], $search, 51, ($page - 1) * 50);
        $keep = $this->mayKeepRegisters($c);

        return new Page($register['title'], [
            Block::form('register/' . $register['id'], [Field::make('search', 'suche', 'Suche', $search)], 'Suchen', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::table(['number' => 'Nummer', 'title' => 'Eintrag', 'status:clear' => 'Stand', 'updated' => 'Geändert'], \array_map(static fn (array $i): array => [
                '_route' => "register/{$register['id']}/eintrag/{$i['id']}", 'number' => $i['number'] === '' ? 'Ohne' : $i['number'], 'title' => $i['title'], 'status' => self::itemStatus($i['status']), 'updated' => Inline::time((int)$i['updated_at'], true),
            ], \array_slice($items, 0, 50)), 'Keine Einträge.'),
            Block::pages($page, \count($items) > 50 ? $page + 1 : $page, 'register/' . $register['id'], \array_filter(['suche' => $search])),
            ...($register['public'] ? FeedScreen::subscribe($c, ['register' => (string)$register['slug']]) : []),
        ], $register['description'], $keep ? [new Button('Eintrag hinzufügen', "register/{$register['id']}/eintrag", [], 'plus', true), new Button('Register bearbeiten', "register/{$register['id']}/bearbeiten", [], 'pen')] : [], ['register' => 'Register']);
    }

    private static function itemStatus(string $status): Inline
    {
        return match ($status) {
            'active' => Inline::badge('Gültig', 'success'), 'planned' => Inline::badge('Geplant', 'info'), 'ended' => Inline::badge('Aufgehoben', 'neutral'), default => Inline::badge($status),
        };
    }

    private function item(Context $c): Page|Response
    {
        $register = $this->findRegister($c);
        $item = $this->node->registers()->item($c->param('item'));
        if ($item === null || $item['register_id'] !== $register['id']) {
            throw UserError::notFound('Dieser Eintrag');
        }
        $keep = $this->mayKeepRegisters($c);
        if ($c->isPost() && $keep) {
            $this->node->registers()->remove($c->state, $item['id']);

            return $c->redirect('register/' . $register['id'], 'Der Eintrag ist gelöscht.');
        }
        $facts = ['Nummer' => $item['number'], 'Wirksam ab' => $item['effective_at'] === null ? null : Inline::day((int)$item['effective_at']), 'Zuletzt geändert' => Inline::time((int)$item['updated_at'])];
        foreach ($item['data'] as $label => $value) {
            if (\is_scalar($value) && !\in_array($label, ['case'], true)) {
                $facts[(string)$label] = (string)$value;
            }
        }
        if (\is_string($item['data']['case'] ?? null) && $c->session->accountId() !== null) {
            $facts['Herkunft'] = Inline::link('Zum Vorgang', 'vorgaenge/' . $item['data']['case']);
        }
        $blocks = [Block::facts($facts), ...($item['body'] === '' ? [] : [Block::text($item['body'], true)])];
        if ($keep && $item['source'] === null) {
            $blocks[] = Block::form("register/{$register['id']}/eintrag/{$item['id']}", [], 'Eintrag löschen', ['style' => 'danger', 'confirm' => 'Diesen Eintrag endgültig löschen?']);
        }

        return new Page($item['title'], $blocks, '', $keep ? [new Button('Bearbeiten', "register/{$register['id']}/eintrag?id={$item['id']}", [], 'pen')] : [], ['register' => 'Register', 'register/' . $register['id'] => $register['title']], self::itemStatus($item['status']));
    }

    private function editItem(Context $c): Page|Response
    {
        if (!$this->mayKeepRegisters($c)) {
            throw UserError::denied();
        }
        $register = $this->findRegister($c);
        $id = $c->query('id') ?: $c->post('id');
        $current = $id === '' ? null : $this->node->registers()->item($id);
        if ($current !== null && $current['register_id'] !== $register['id']) {
            throw UserError::notFound('Dieser Eintrag');
        }
        if ($c->isPost()) {
            $item = $this->node->registers()->put($c->state, $register['id'], [
                'number' => $c->post('number'), 'title' => $c->post('title'), 'status' => \in_array($c->post('status'), ['active', 'planned', 'ended'], true) ? $c->post('status') : 'active', 'body' => \mb_substr($c->post('body'), 0, 500000),
                'effective_at' => Clock::startOf($c->post('effective') ?: null), 'data' => $current['data'] ?? [],
            ], $current['id'] ?? null);

            return $c->redirect("register/{$register['id']}/eintrag/{$item}", 'Gespeichert.');
        }

        return new Page($current === null ? 'Eintrag hinzufügen' : $current['title'], [Block::form("register/{$register['id']}/eintrag", [
            Field::hidden('id', (string)($current['id'] ?? '')), Field::text('title', 'Titel', $c->old('title', $current['title'] ?? ''), ['required' => true, 'max' => 200]), Field::text('number', 'Nummer', $c->old('number', $current['number'] ?? ''), ['max' => 100]),
            Field::select('status', 'Stand', ['active' => 'Gültig', 'planned' => 'Geplant', 'ended' => 'Aufgehoben'], (string)$c->old('status', $current['status'] ?? 'active')),
            Field::make('date', 'effective', 'Wirksam ab', $c->old('effective', ($current['effective_at'] ?? null) === null ? '' : \gmdate('Y-m-d', (int)$current['effective_at']))),
            Field::textarea('body', 'Text', $c->old('body', $current['body'] ?? ''), ['max' => 500000, 'rows' => 16]),
        ], 'Speichern', ['cancel' => 'register/' . $register['id']])], '', [], ['register' => 'Register', 'register/' . $register['id'] => $register['title']]);
    }
}
