<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Cases\CaseFile;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Services\Diplomacy;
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

/** Partnerstaaten, Beziehungen und das internationale Adressbuch. */
final class WorldScreen extends Screen
{
    private const TONES = ['recognized' => 'success', 'suspended' => 'warning', 'none' => 'neutral'];

    /** Stände, in denen ein Vertrag, eine Beziehung oder eine Vertretung gilt */
    private const IN_FORCE = ['in_force', 'established', 'accredited', 'suspended'];

    public function register(Ui $ui): void
    {
        $ui->route('diplomatie', $this->partners(...), ['nav' => 'diplomatie', 'area' => 'diplomacy']);
        $ui->route('diplomatie/{id}', $this->partner(...), ['nav' => 'diplomatie', 'area' => 'diplomacy']);
        $ui->route('adressbuch', $this->book(...), ['nav' => 'adressbuch']);
        $ui->route('adressbuch/{id}', $this->entity(...), ['nav' => 'adressbuch', 'public' => true]);
        $ui->nav('world', 'diplomatie', 'Staaten und Verträge', 'diplomatie', ['icon' => 'handshake', 'sort' => 20, 'area' => 'diplomacy']);
        $ui->nav('world', 'adressbuch', 'Adressbuch', 'adressbuch', ['icon' => 'address-book', 'sort' => 30]);
    }

    private static function recognition(string $status): Inline
    {
        return Inline::badge(Diplomacy::STATUS[$status] ?? $status, self::TONES[$status] ?? 'neutral');
    }

    private function partners(Context $c): Page
    {
        $rows = [];
        foreach ($this->node->peers()->connected($c->state) as $peer) {
            $rows[] = [
                '_route' => 'diplomatie/' . $peer['peer_id'], 'name' => Inline::state((string)$peer['name'], (string)$peer['address'], $c->stateEmblem((string)$peer['peer_id'])), 'ours' => self::recognition($peer['recognition']), 'theirs' => self::recognition($peer['their_recognition']),
                'relations' => $this->relations($c, $peer['peer_id']) ?? 'Keine',
            ];
        }
        $actions = [];
        $hints = [];
        $state = $c->state->entityId();
        foreach (['treaty' => ['Vertrag vorschlagen', 'file-signature'], 'diplomacy.relations' => ['Beziehungen vorschlagen', 'handshake'], 'accreditation' => ['Vertreter entsenden', 'user-tie']] as $type => [$title, $icon]) {
            if ($c->may($state, "{$type}.open")) {
                $actions[] = new Button($title, 'vorgaenge/neu/' . $type, ['als' => $state], $icon, $type === 'treaty');
            } else {
                $hints[] = $c->onlyInstitution("{$type}.open");
            }
        }
        $hints = \array_values(\array_unique(\array_filter([...$hints, $c->onlyInstitution('diplomacy.recognize')])));

        return new Page('Staaten und Verträge', [
            ...\array_map(static fn (string $hint): Block => Block::notice($hint), $hints),
            Block::table(['name' => 'Staat', 'ours' => 'Unsere Haltung', 'theirs' => 'Ihre Haltung', 'relations' => 'Beziehungen'], $rows, 'Noch keine verbundenen Staaten. Verbindungen knüpft die Technik unter „Partner“.'),
            Block::section('Verträge, Beziehungen und Vertretungen', [$this->treaties($c, $c->state->entityId())], $actions === [] && $hints === [] ? 'Verträge schlägt vor, wer ein Amt beim Staat hat oder bei einer Behörde, die für den Staat handeln darf.' : ''),
        ], '', $actions);
    }

    /** Was gilt, ist öffentlich und steht zuerst. Laufende Verhandlungen sieht nur, wer daran beteiligt ist. */
    private function treaties(Context $c, string $entityId): Block
    {
        $filter = ['type' => ['treaty', 'diplomacy.relations', 'accreditation'], 'entities' => [$entityId]];
        $cases = $this->node->cases()->list($c->state, $filter + ['status' => self::IN_FORCE], 200);
        foreach ($c->figure() === null && !$c->isGameMaster() ? [] : $this->node->cases()->list($c->state, $filter, 100) as $case) {
            if (!\in_array($case->status, self::IN_FORCE, true) && ($c->isGameMaster() || $this->node->cases()->visibleTo($c->actor(), $case))) {
                $cases[] = $case;
            }
        }
        $cases = \array_values(\array_filter($cases, static fn (CaseFile $case): bool => \in_array($c->state->id, $case->states(), true)));

        return Block::table(['title' => 'Bezeichnung', 'with:clear' => 'Mit', 'status:clear' => 'Stand', 'date' => 'Zuletzt geändert'], \array_map(fn (CaseFile $case): array => [
            '_route' => $c->isGameMaster() || ($c->figure() !== null && $this->node->cases()->visibleTo($c->actor(), $case)) ? 'vorgaenge/' . $case->id : null,
            'title' => Inline::stack($case->title, $case->definition->title()), 'with' => \implode(', ', \array_map($c->stateName(...), \array_values(\array_diff($case->states(), [$c->state->id])))),
            'status' => Inline::badge($case->statusTitle(), $case->tone()), 'date' => Inline::time($case->updatedAt, true),
        ], $cases), 'Noch keine Verträge.');
    }

    /** Stand der diplomatischen Beziehungen aus dem jüngsten Vorgang, den der Leser sehen darf. Was gilt, sehen alle. */
    private function relations(Context $c, string $peerId): ?Inline
    {
        $filter = ['type' => 'diplomacy.relations', 'entities' => [$peerId . '.state']];
        $found = [];
        foreach ([$filter + ['status' => self::IN_FORCE], ...($c->figure() === null && !$c->isGameMaster() ? [] : [$filter])] as $wanted) {
            foreach ($this->node->cases()->list($c->state, $wanted, 5) as $case) {
                if (\in_array($c->state->id, $case->states(), true) && (\in_array($case->status, self::IN_FORCE, true) || $c->isGameMaster() || $this->node->cases()->visibleTo($c->actor(), $case))) {
                    $found[] = $case;
                    break;
                }
            }
        }
        \usort($found, static fn (CaseFile $a, CaseFile $b): int => $b->updatedAt <=> $a->updatedAt);
        foreach ($found as $case) {
            return Inline::badge($case->statusTitle(), $case->tone());
        }

        return null;
    }

    private function partner(Context $c): Page|Response
    {
        $id = $c->param('id');
        $peer = $this->node->peers()->find($c->state, $id) ?? throw UserError::notFound('Dieser Staat');
        $route = 'diplomatie/' . $id;
        $mayRecognize = $c->may($c->state->entityId(), 'diplomacy.recognize');
        if ($c->isPost()) {
            $this->node->diplomacy()->declare($c->state, $c->actor(), $id, $c->post('status'), $c->post('note'));

            return $c->redirect($route, 'Die Erklärung ist veröffentlicht.');
        }
        $profile = $this->node->discovery()->known($id);
        $blocks = [];
        if ($profile !== null && $profile->status !== 'active') {
            $blocks[] = Block::notice(match ($profile->status) {
                'closing' => 'Dieser Staat stellt den Betrieb bald ein. Sichere wichtige Belege.', 'closed' => 'Dieser Staat hat den Betrieb eingestellt. Belege bleiben prüfbar.', default => 'Dieser Staat ist umgezogen: ' . $profile->text('successor'),
            }, 'warning');
        }
        if ($profile !== null && $profile->text('description') !== '') {
            $blocks[] = Block::text($profile->text('description'));
        }
        $blocks[] = Block::facts([
            'Adresse' => $profile?->address, 'Unsere Haltung' => self::recognition($peer['recognition']), 'Unsere Erklärung' => $peer['recognition_note'], 'Ihre Haltung' => self::recognition($peer['their_recognition']), 'Ihre Erklärung' => $peer['their_recognition_note'],
            'Beziehungen' => $this->relations($c, $id), 'Webseite' => $profile !== null && \MuLink\Http\Url::isWeb($profile->text('website')) ? Inline::link($profile->text('website'), $profile->text('website'), [], true) : null,
            'Letzter Kontakt' => $peer['last_contact_at'] === null ? null : Inline::time((int)$peer['last_contact_at']),
        ]);
        if ($mayRecognize) {
            $blocks[] = Block::details('Haltung zu diesem Staat erklären', [Block::form($route, [
                Field::radio('status', 'Erklärung', Diplomacy::STATUS, (string)$c->old('status', $peer['recognition']), ['required' => true]),
                Field::textarea('note', 'Begründung', $c->old('note'), ['max' => 2000, 'rows' => 4, 'help' => 'Die Erklärung ist öffentlich.']),
            ], 'Veröffentlichen')], $c->error !== null);
        } elseif ($c->onlyInstitution('diplomacy.recognize') !== null) {
            $blocks[] = Block::notice('Die Haltung zu diesem Staat kannst du nicht erklären. ' . $c->onlyInstitution('diplomacy.recognize'));
        }
        $blocks[] = Block::section('Verträge, Beziehungen und Vertretungen', [$this->treaties($c, $id . '.state')]);
        \array_push($blocks, ...$this->node->ui()->extensions('partner', $c, $id));
        $people = $this->node->entities()->search($c->state, '', ['institution', 'company', 'bank', 'organization'], $id, 50);
        $blocks[] = Block::section('Behörden und Unternehmen', [self::entities($people, 'Noch keine Einträge bekannt.')]);

        return new Page($c->stateName($id), $blocks, '', [
            new Button('Leistungen', 'leistungen', ['staat' => $id], 'landmark'), new Button('Nachrichten', 'nachrichten', ['staat' => $id], 'newspaper'), new Button('Adressbuch', 'adressbuch', ['staat' => $id], 'address-book'),
        ], ['diplomatie' => 'Staaten und Verträge'], self::recognition($peer['recognition']));
    }

    /** @param list<Entity> $entities */
    public static function entities(array $entities, string $empty): Block
    {
        return Block::table(['name' => 'Name', 'kind:clear' => 'Art'], \array_map(static fn (Entity $e): array => ['name' => Inline::entity($e), 'kind' => $e->kindTitle()], $entities), $empty);
    }

    private function book(Context $c): Page|Response
    {
        $search = \mb_substr($c->query('suche'), 0, 100);
        $kind = isset(Entity::KINDS[$c->query('art')]) ? $c->query('art') : '';
        $origin = $c->query('staat');
        $notice = [];
        if (\str_contains($search, '@')) {
            try {
                return $c->redirect('adressbuch/' . CaseForm::resolve($c, $search)->id);
            } catch (UserError | ProtocolError $e) {
                $notice[] = Block::notice($e->getMessage(), 'warning');
            }
        }
        $found = $this->node->entities()->search($c->state, \str_contains($search, '@') ? '' : $search, $kind === '' ? null : [$kind], $origin === '' ? null : $origin, 200);

        return new Page('Adressbuch', [
            Block::form('adressbuch', [
                Field::make('search', 'suche', 'Name oder Adresse', $search), Field::select('art', 'Art', ['' => 'Alle'] + Entity::KINDS, $kind), Field::select('staat', 'Staat', ['' => 'Alle Staaten'] + $c->partnerOptions(true), $origin),
            ], 'Suchen', ['method' => 'get', 'compact' => true, 'style' => '']),
            ...$notice,
            Block::table(['name' => 'Name', 'kind:clear' => 'Art', 'state:clear' => 'Staat'], \array_map(static fn (Entity $e): array => ['name' => Inline::entity($e), 'kind' => $e->kindTitle(), 'state' => $c->stateName($e->stateId)], $found), 'Niemand gefunden.'),
        ], 'Figuren, Spieler, Behörden und Unternehmen aus allen verbundenen Staaten.');
    }

    /**
     * Die andere Seite eines Umzugs, wenn beide Profile aufeinander zeigen. Sonst ist es nur eine Behauptung, mit der sich
     * jeder als Fortsetzung einer bekannten Figur ausgeben könnte.
     *
     * @param 'movedTo'|'movedFrom' $back
     */
    private function otherHome(Entity $entity, ?string $id, string $back, bool $ask): ?Entity
    {
        $other = $id === null ? null : $this->node->entities()->find($id);
        if ($id !== null && $other?->$back !== $entity->id && $ask && $this->node->limiter()->allow('umzug:' . $id, 1, 600)) {
            try {
                $other = $other === null ? $this->node->entities()->resolve($id) : $this->node->entities()->refresh($other);
            } catch (ProtocolError | UserError) {
                return null;
            }
        }

        return $other?->$back === $entity->id ? $other : null;
    }

    private function entity(Context $c): Page
    {
        $id = $c->param('id');
        if (!Entity::isId($id)) {
            throw UserError::notFound('Dieser Teilnehmer');
        }
        $signedIn = $c->session->accountId() !== null;
        // Neue Teilnehmer eines Partners stehen erst nach dem täglichen Abgleich im Adressbuch.
        $entity = $this->node->entities()->find($id) ?? ($signedIn && $this->node->peers()->isConnected($c->state, Entity::stateOf($id)) ? $this->node->entities()->resolve($id) : throw UserError::notFound('Dieser Teilnehmer'));
        if (!$signedIn && (!$entity->listed || $entity->stateId !== $c->state->id)) {
            throw UserError::denied('Bitte melde dich an, um dieses Profil zu sehen.');
        }
        $blocks = [];
        if ($entity->status === 'moved') {
            $target = $this->otherHome($entity, $entity->movedTo, 'movedFrom', $signedIn);
            $blocks[] = Block::notice(($entity->kind === 'player' ? 'Dieser Spieler' : 'Diese Figur') . ' ist umgezogen' . ($target === null ? '.' : " und heißt jetzt {$target->address}."), 'warning', $target === null ? null : new Button('Zum neuen Profil', 'adressbuch/' . $target->id));
        } elseif ($entity->status !== 'active') {
            $blocks[] = Block::notice('Dieser Teilnehmer ist nicht mehr aktiv.', 'warning');
        }
        $former = $this->otherHome($entity, $entity->movedFrom, 'movedTo', $signedIn);
        if ($former !== null) {
            $blocks[] = Block::notice("Früher {$former->address}. Beide Staaten bestätigen den Umzug.", 'info', new Button('Zum alten Profil', 'adressbuch/' . $former->id));
        }
        if (\MuLink\Ui\Renderer::isImage($entity->text('image'))) {
            $blocks[] = Block::image($entity->text('image'), $entity->name);
        }
        if ($entity->text('description') !== '') {
            $blocks[] = Block::text($entity->text('description'));
        }
        $offices = $entity->profile['offices'] ?? [];
        if ($entity->isLocal && $entity->kind === 'person') {
            $offices = \array_map(static fn (array $o): array => ['title' => $o['title'], 'institution' => ['id' => $o['principal_id'], 'name' => $o['principal_name']]], $this->node->authority()->officesOf($entity->id));
        }
        $blocks[] = Block::facts([
            'Adresse' => Inline::code($entity->address), 'Staat' => $c->stateName($entity->stateId), 'Titel' => $entity->text('title'), 'Pronomen' => $entity->text('pronouns'),
            'Webseite' => \MuLink\Http\Url::isWeb($entity->text('website')) ? Inline::link($entity->text('website'), $entity->text('website'), [], true) : null,
        ]);
        if ($offices !== []) {
            $blocks[] = Block::section('Ämter', [Block::table(['title' => 'Amt', 'institution:clear' => 'Bei'], \array_map(static fn (array $o): array => [
                'title' => $o['title'], 'institution' => $o['institution'] === null ? '' : Inline::link($o['institution']['name'], 'adressbuch/' . $o['institution']['id']),
            ], $offices))]);
        }
        if ($entity->isLocal && !$entity->isPersonal()) {
            $rows = [];
            foreach ($this->node->authority()->positions($entity->id) as $position) {
                $rows[] = ['title' => $position['title'], 'holder' => $position['holders'] === [] ? Inline::muted('Unbesetzt') : Inline::row(...\array_map(static fn (array $h): Inline => Inline::link($h['name'], 'adressbuch/' . $h['holder_id']), $position['holders']))];
            }
            if ($rows !== []) {
                $blocks[] = Block::section('Ämter', [Block::table(['title' => 'Amt', 'holder:clear' => 'Inhaber'], $rows)]);
            }
        }
        if (!$entity->isPersonal()) {
            $offers = $entity->isLocal
                ? \array_values(\array_filter($this->node->offers()->list($this->node->states()->get($entity->stateId)), static fn (array $o): bool => $o['institution_id'] === $entity->id)) : [];
            if ($offers !== [] && $signedIn) {
                $blocks[] = Block::section('Leistungen', [CaseScreen::offers($c, $offers)]);
            }
        }
        \array_push($blocks, ...$this->node->ui()->extensions('entity', $c, $entity));
        $actions = [];
        if ($signedIn && $entity->status === 'active') {
            $actions[] = new Button('Post schreiben', 'post/neu', ['an' => $entity->id], 'envelope', true);
            if ($entity->isLocal && ($c->isGameMaster() || $this->node->entities()->isController($entity->id, $c->accountId()) || (!$entity->isPersonal() && $c->manages($entity)))) {
                $actions[] = new Button('Verwalten', ($entity->isPersonal() ? 'figuren/' : 'behoerden/') . $entity->id, [], 'gear');
            }
        }

        return new Page($entity->name, $blocks, '', $actions, $signedIn ? ['adressbuch' => 'Adressbuch'] : [], Inline::badge($entity->kindTitle()));
    }
}
