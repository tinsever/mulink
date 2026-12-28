<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Services\Administration;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/**
 * „Verwaltung aufbauen“: Behörden, Ämter und Leistungen in einem Schritt anlegen und freie Ämter besetzen.
 *
 * @phpstan-import-type Row from Administration
 */
final class AdministrationScreen extends Screen
{
    public const ROUTE = 'behoerden/aufbauen';

    private const KINDS = ['body' => 'Behörde', 'office' => 'Amt', 'service' => 'Leistung'];

    public function register(Ui $ui): void
    {
        $ui->route(self::ROUTE, $this->page(...), ['nav' => 'behoerden']);
    }

    /** Knopf auf diese Seite, auch für andere Bildschirme. */
    public static function button(bool $primary = false): Button
    {
        return new Button('Verwaltung aufbauen', self::ROUTE, [], 'sitemap', $primary);
    }

    private function page(Context $c): Page|Response
    {
        if (!StateScreen::mayCreate($c)) {
            throw UserError::denied();
        }
        if ($c->isPost('build')) {
            return $this->build($c);
        }
        if ($c->isPost('interim')) {
            return $this->interim($c);
        }
        $sizes = $this->node->administration()->sizes();
        $size = $c->query('groesse') ?: ($c->form() === 'build' ? $c->post('groesse') : '');

        return isset($sizes[$size]) ? $this->preview($c, $size, $sizes) : $this->overview($c, $sizes);
    }

    /** @param array<string, array{title: string, text: string}> $sizes */
    private function overview(Context $c, array $sizes): Page
    {
        $items = [];
        foreach ($sizes as $key => $size) {
            $rows = $this->node->administration()->plan($c->state, $key);
            $new = self::count(\array_filter($rows, static fn (array $r): bool => $r['status'] === 'new'));
            $items[] = [
                'title' => $size['title'], 'text' => $size['text'], 'route' => self::ROUTE . '?groesse=' . $key,
                'meta' => [\ucfirst(self::counted(self::count($rows))), ...($new === self::count($rows) ? [] : [\array_sum($new) === 0 ? 'Alles schon vorhanden' : 'Davon neu: ' . self::counted($new)])],
            ];
        }
        $free = $this->free($c);
        $choice = Block::section($free === [] ? 'Wie groß soll die Verwaltung sein?' : 'Verwaltung ausbauen', [Block::items($items)], 'Du siehst zuerst eine Vorschau und kannst alles anpassen. Was es schon gibt, bleibt unverändert.');

        return new Page('Verwaltung aufbauen', [...$free, $choice], ($this->node->areas()->isBuiltin($c->state, 'services') ? 'Behörden, Ämter und Leistungen' : 'Behörden und Ämter') . ' für das ganze Land in einem Schritt.', [], ['behoerden' => 'Behörden und Ämter']);
    }

    /** Ämter, für die noch jemand fehlt. @return list<Block> */
    private function free(Context $c): array
    {
        $vacancies = $this->node->administration()->vacancies($c->state);
        if ($vacancies === []) {
            $any = \array_filter($this->node->authority()->positionsByEntity($c->state)) !== [];

            return $any ? [Block::section('Freie Ämter', [Block::notice('Alle Ämter der Behörden sind besetzt.', 'success')])] : [];
        }
        $free = \count(\array_filter($vacancies, static fn (array $v): bool => $v['interim'] === null));
        $table = Block::table(['title' => 'Amt', 'body:clear' => 'Behörde', 'status:clear' => 'Stand'], \array_map(static fn (array $v): array => [
            '_route' => 'behoerden/' . $v['entity']->id, 'title' => $v['title'], 'body' => $v['entity']->name,
            'status' => $v['interim'] === null ? Inline::badge('Frei', 'warning') : Inline::stack(Inline::badge('Vorläufig besetzt', 'info'), $v['interim']),
        ], $vacancies));
        $intro = match (true) {
            $free === 0 => 'Kein Amt ist frei. Einige sind nur vorläufig besetzt.',
            $free === 1 => 'Ein Amt ist noch frei.',
            default => "{$free} Ämter sind noch frei.",
        } . ' Ein Amt besetzt du auf der Seite der Behörde.';

        return [Block::section('Freie Ämter', [
            $table,
            ...($free === 0 ? [] : [Block::form(self::ROUTE, [$this->holderField($c, true, 'interim')], $free === 1 ? 'Vorläufig besetzen' : 'Alle vorläufig besetzen', ['id' => 'interim', 'style' => ''])]),
        ], $intro)];
    }

    private function holderField(Context $c, bool $required, string $form): Field
    {
        // Wer allein anfängt, übernimmt meist selbst. Beim Anlegen bleibt das Feld leer, dort ist es freiwillig.
        $own = $required && $c->figure()?->kind === 'person' ? $c->figure()->address : '';

        return Field::entity('holder', $required ? 'Figur für alle freien Ämter' : 'Freie Ämter vorläufig besetzen mit', $c->old('holder', $own, $form), [
            'kinds' => ['person'], 'required' => $required, 'help' => 'Die Figur übernimmt jedes freie Amt der Behörden. Besetzt du später eines anders, scheidet sie dort aus.',
        ]);
    }

    /** @param array<string, array{title: string, text: string}> $sizes */
    private function preview(Context $c, string $size, array $sizes): Page
    {
        $failed = $c->error !== null && $c->form() === 'build';
        $names = $failed ? (array)($c->request->post['name'] ?? []) : [];
        $picked = $failed ? $c->postList('pick') : null;
        $rows = $this->node->administration()->plan($c->state, $size, $names);
        $serves = StateScreen::mayManageServices($c);
        $table = [];
        $open = $barred = $lacksState = false;
        $new = [];
        foreach ($rows as $row) {
            $body = \strtok($row['key'], '/:');
            $may = match ($row['kind']) {
                'body' => true, 'office' => $this->mayGrant($c, $row['scopes'], $row['entity']), 'service' => $serves,
            };
            $selectable = $may && \in_array($row['status'], ['new', 'removed'], true);
            $follows = $row['kind'] === 'body' || $row['entity'] !== null ? '' : (string)$body;
            $open = $open || $selectable;
            $barred = $barred || (!$may && \in_array($row['status'], ['new', 'removed'], true));
            $lacksState = $lacksState || $row['lacksState'];
            if ($selectable && $row['status'] === 'new') {
                $new[] = $row;
            }
            $kind = self::KINDS[$row['kind']];
            $table[] = [
                '_strong' => $row['kind'] === 'body', '_sub' => $row['kind'] !== 'body',
                'name' => $selectable ? Inline::row(
                    Inline::check('pick[]', $row['key'], "{$row['name']} anlegen", $picked === null ? $row['status'] === 'new' : \in_array($row['key'], $picked, true), $follows),
                    Inline::input("name[{$row['key']}]", $row['name'], "{$kind}: Bezeichnung", $row['kind'] === 'service' ? 150 : 120, $follows)
                ) : ($row['entity'] !== null && $row['kind'] !== 'service' ? Inline::link($row['name'], 'behoerden/' . $row['entity']->id) : $row['name']),
                'kind' => $kind, 'text' => $row['kind'] === 'body' && $row['state'] ? Inline::stack($row['text'], 'Handelt auch für den Staat') : $row['text'], 'status' => self::status($row, $may),
            ];
        }
        $counts = self::count($rows);
        $fresh = self::count($new);
        $blocks = [
            Block::tabs(\array_map(static fn (string $key, array $s): array => ['title' => $s['title'], 'route' => self::ROUTE, 'params' => ['groesse' => $key], 'active' => $key === $size], \array_keys($sizes), $sizes)),
            Block::text($sizes[$size]['text'] . ' ' . (\array_sum($fresh) === \array_sum($counts) ? 'Dazu gehören ' . self::counted($counts) . '.' : (\array_sum($fresh) === 0 ? 'Davon gibt es schon alles.' : 'Neu sind ' . self::counted($fresh) . '.'))),
            ...$this->portals($c),
            ...($barred ? [Block::notice('Einige Zeilen kannst du nicht anlegen. Dafür fehlt dir die Befugnis. Die Spielleitung kann das übernehmen.', 'warning')] : []),
            ...($lacksState ? [Block::notice('Eine vorhandene Behörde handelt noch nicht für den Staat. Für ihre Aufgaben ist das nötig. Einschalten lässt es sich auf ihrer Seite.', 'warning')] : []),
        ];
        $list = Block::table(['name' => 'Bezeichnung', 'kind:clear' => 'Art', 'text:clear' => 'Aufgabe', 'status:clear' => 'Stand'], $table);
        $blocks[] = $open ? Block::form(self::ROUTE, [
            Field::hidden('groesse', $size), Block::text('Angelegt wird, was angekreuzt ist. Die Bezeichnungen kannst du ändern.'), $list, $this->holderField($c, false, 'build'),
        ], 'Anlegen', ['id' => 'build', 'wide' => true, 'cancel' => self::ROUTE]) : $list;

        return new Page('Verwaltung aufbauen: ' . $sizes[$size]['title'], $blocks, '', [], ['behoerden' => 'Behörden und Ämter', self::ROUTE => 'Verwaltung aufbauen']);
    }

    /** Was eigene Portale erledigen, fehlt in der Vorschau. Das soll niemand suchen. @return list<Block> */
    private function portals(Context $c): array
    {
        $titles = [];
        foreach ($this->node->areas()->all() as $key => $area) {
            if ($this->node->areas()->isPortal($c->state, $key)) {
                $titles[] = $area['title'];
            }
        }

        return $titles === [] ? [] : [Block::notice('Ein eigenes Portal führt: ' . \implode(', ', $titles) . '. Dafür entstehen hier keine Ämter und Leistungen.')];
    }

    /** @param Row $row */
    private static function status(array $row, bool $may): Inline
    {
        return match (true) {
            $row['status'] === 'exists' => $row['where'] === '' ? Inline::badge('Vorhanden', 'success') : Inline::stack(Inline::badge('Vorhanden', 'success'), $row['where']),
            $row['status'] === 'closed' => Inline::badge('Geschlossen'),
            !$may => Inline::badge('Befugnis fehlt', 'warning'),
            $row['status'] === 'removed' => Inline::badge('Früher entfernt'),
            default => Inline::badge('Neu', 'info'),
        };
    }

    /**
     * Wie `StateScreen::mayGrant()`, auch für eine Behörde, die es noch nicht gibt. Dort zählt nur, was jemand beim Staat hat.
     *
     * @param list<string> $scopes
     */
    private function mayGrant(Context $c, array $scopes, ?Entity $entity): bool
    {
        if ($entity === null && !$c->isGameMaster()) {
            return \array_filter($scopes, static fn (string $s): bool => !$c->holds($c->state->entityId(), $s)) === [];
        }
        try {
            $entity === null || StateScreen::mayGrant($c, $scopes, $entity, null, true);
        } catch (UserError) {
            return false;
        }

        return true;
    }

    private function build(Context $c): Response
    {
        $administration = $this->node->administration();
        $holder = $c->post('holder') === '' ? null : CaseForm::resolve($c, $c->post('holder'), 'holder');
        $grant = static fn (array $scopes, Entity $entity) => StateScreen::mayGrant($c, $scopes, $entity, null, true);
        [$done, $interim] = $this->node->db->transaction(function () use ($c, $administration, $holder, $grant): array {
            $done = $administration->build($c->state, $c->post('groesse'), $c->postList('pick'), (array)($c->request->post['name'] ?? []), $c->accountId(), $grant, $c->mayDelegateState(), StateScreen::mayManageServices($c));

            return [$done, $holder === null ? null : $administration->takeOver($c->state, $holder, self::actor($c), $grant)];
        });
        $new = ['body' => $done['bodies'], 'office' => $done['offices'], 'service' => $done['services']];
        if (\array_sum($new) === 0 && $done['existing'] === 0 && ($interim['taken'] ?? 0) === 0) {
            throw new UserError($done['orphaned'] === 0 ? 'Bitte kreuze mindestens eine Zeile an.' : 'Ämter und Leistungen brauchen eine Behörde. Bitte kreuze auch die Behörde an.');
        }

        return $c->redirect(self::ROUTE, \implode(' ', \array_filter([
            \array_sum($new) === 0 ? 'Es war schon alles vorhanden. Neu angelegt wurde nichts.' : 'Angelegt: ' . self::counted($new) . '.',
            $done['orphaned'] === 0 ? '' : ($done['orphaned'] === 1 ? 'Eine Zeile blieb aus, weil ihre Behörde nicht angekreuzt war.' : "{$done['orphaned']} Zeilen blieben aus, weil ihre Behörde nicht angekreuzt war."),
            $holder === null || $interim === null ? '' : self::interimText($holder, $interim),
        ])));
    }

    private function interim(Context $c): Response
    {
        $holder = CaseForm::resolve($c, $c->post('holder'), 'holder');
        $result = $this->node->administration()->takeOver($c->state, $holder, self::actor($c), static fn (array $scopes, Entity $entity) => StateScreen::mayGrant($c, $scopes, $entity, null, true));

        return $c->redirect(self::ROUTE, self::interimText($holder, $result), [], $result['taken'] === 0 ? 'warning' : 'success');
    }

    /** @param array{taken: int, refused: int} $result */
    private static function interimText(Entity $holder, array $result): string
    {
        return match ($result['taken']) {
            0 => $result['refused'] === 0 ? 'Es war kein Amt mehr frei.' : 'Kein Amt wurde besetzt.', 1 => "{$holder->name} führt vorläufig ein Amt.", default => "{$holder->name} führt vorläufig {$result['taken']} Ämter.",
        } . match ($result['refused']) {
            0 => '', 1 => ' Ein Amt bleibt frei, weil es mehr Befugnisse hat als du.', default => " {$result['refused']} Ämter bleiben frei, weil sie mehr Befugnisse haben als du.",
        };
    }

    private static function actor(Context $c): Actor
    {
        return $c->figure() === null ? Actor::system('Spielleitung') : $c->actor();
    }

    /** @param array<array-key, Row> $rows @return array<string, int> */
    private static function count(array $rows): array
    {
        return \array_count_values(\array_column($rows, 'kind')) + ['body' => 0, 'office' => 0, 'service' => 0];
    }

    /** @param array<string, int> $counts */
    private static function counted(array $counts): string
    {
        $parts = [];
        foreach (['body' => ['eine Behörde', 'Behörden'], 'office' => ['ein Amt', 'Ämter'], 'service' => ['eine Leistung', 'Leistungen']] as $kind => [$one, $many]) {
            if ($counts[$kind] > 0) {
                $parts[] = $counts[$kind] === 1 ? $one : "{$counts[$kind]} {$many}";
            }
        }
        $last = \array_pop($parts);

        return $parts === [] ? (string)$last : \implode(', ', $parts) . ' und ' . $last;
    }
}
