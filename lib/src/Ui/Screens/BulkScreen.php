<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Cases\Bulk;
use MuLink\Cases\CaseFile;
use MuLink\Http\Response;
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

/**
 * Mehrere Vorgänge derselben Art und desselben Stands gemeinsam bearbeiten, siehe `Cases\Bulk`.
 */
final class BulkScreen extends Screen
{
    public const ROUTE = 'vorgaenge/gemeinsam';

    /** Kennung des Formulars mit den Kästchen in der Vorgangsliste. */
    public const PICK = 'auswahl';

    public const MAX = Bulk::MAX;

    private const RESULTS = ['done' => ['Erledigt', 'success'], 'sent' => ['Wird übermittelt', 'info'], 'skipped' => ['Übersprungen', 'warning'], 'left' => ['Nicht mehr geschafft', 'neutral']];

    public function register(Ui $ui): void
    {
        $ui->route(self::ROUTE, $this->page(...), ['nav' => 'vorgaenge', 'figure' => true]);
    }

    /** Gibt es für einen Vorgang mindestens eine Aktion, die sich gemeinsam ausführen lässt? */
    public static function isPossible(Context $c, CaseFile $case): bool
    {
        return self::options($c, $case) !== [];
    }

    /**
     * Aktionen, die in jedem Vorgang ohne eigene Angaben auskommen.
     *
     * @return array<string, array{party: array{role: string, id: string, name: string}, name: string, spec: array<string, mixed>}> Schlüssel aus Aktion und Rolle
     */
    private static function options(Context $c, CaseFile $case): array
    {
        $found = [];
        foreach (CaseScreen::actions($c, $case) as $action) {
            if (Bulk::isShared($action['spec'])) {
                $found["{$action['name']}|{$action['party']['role']}"] ??= $action;
            }
        }

        return $found;
    }

    private function page(Context $c): Page|Response
    {
        if (!$c->request->isPost()) {
            return $this->result($c);
        }
        if ($c->form() === self::PICK) {
            return $this->choose($c, $c->postList('pick'));
        }

        return $c->isPost() ? $this->run($c) : $this->choose($c, \explode(',', $c->post('auswahl')));
    }

    /** Angaben, mit denen es zur selben Ansicht der Liste zurückgeht. @return array<string, string> */
    private static function origin(Context $c): array
    {
        return \array_filter(\array_map(static fn (string $name): string => \mb_substr($c->post($name), 0, 200), ['ansicht' => 'ansicht', 'art' => 'art', 'suche' => 'suche']));
    }

    // Auswählen und bestätigen

    /** @param list<string> $ids */
    private function choose(Context $c, array $ids): Page
    {
        $origin = self::origin($c);
        $ids = \array_values(\array_unique(\array_filter($ids, Codec::isUuid(...))));
        $problem = match (true) {
            $ids === [] => 'Bitte kreuze in der Liste mindestens einen Vorgang an.',
            \count($ids) > self::MAX => 'Bitte kreuze höchstens ' . self::MAX . ' Vorgänge an.',
            default => null,
        };
        $actor = $c->actor();
        $cases = $problem !== null ? [] : \array_values(\array_filter(
            $this->node->cases()->list($c->state, ['ids' => $ids], self::MAX),
            fn (CaseFile $case): bool => $this->node->cases()->visibleTo($actor, $case)
        ));
        $blocks = $problem === null ? [] : [Block::notice($problem, 'warning')];
        // Fremde und unbekannte Vorgänge bekommen dieselbe Antwort.
        $missing = $problem !== null ? 0 : \count($ids) - \count($cases);
        if ($missing > 0) {
            $blocks[] = Block::notice(self::number($missing) . ($missing === 1 ? ' ist' : ' sind') . ' für dich nicht zugänglich und ' . ($missing === 1 ? 'fehlt' : 'fehlen') . ' hier.', 'warning');
        }
        $groups = [];
        foreach ($cases as $case) {
            $groups["{$case->type()}|{$case->status}"][] = $case;
        }
        foreach ($groups as $group) {
            $blocks[] = Block::section("{$group[0]->definition->title()}: {$group[0]->statusTitle()}", [
                ...$this->forms($c, $group, $cases, $origin),
                Block::details(self::number(\count($group)) . ' in dieser Auswahl', [CaseScreen::table($c, $group)], \count($group) <= 10),
            ]);
        }
        $blocks[] = Block::buttons([new Button('Zurück zur Liste', 'vorgaenge', $origin, 'arrow-left')]);

        return new Page('Gemeinsam bearbeiten', $blocks, \count($groups) > 1
            ? 'Deine Auswahl enthält verschiedene Arten oder Stände. Jede Gruppe hat eigene Knöpfe.'
            : 'Die Aktion gilt für alle genannten Vorgänge. Jeder Vorgang wird dabei einzeln geprüft und bekommt einen eigenen Eintrag im Verlauf.', [], ['vorgaenge' => 'Vorgänge']);
    }

    /**
     * @param list<CaseFile> $group Vorgänge derselben Art und desselben Stands
     * @param list<CaseFile> $all ganze Auswahl, damit nach einem Fehler nichts fehlt
     * @param array<string, string> $origin
     * @return list<Block>
     */
    private function forms(Context $c, array $group, array $all, array $origin): array
    {
        $options = $cases = $roles = [];
        foreach ($group as $case) {
            foreach (self::options($c, $case) as $key => $action) {
                $options[$key] ??= $action;
                $cases[$key][] = $case;
                $roles[$action['name']][$action['party']['role']] = true;
            }
        }
        if ($options === []) {
            return [Block::notice('Für diese Vorgänge gibt es gerade keine gemeinsame Aktion.')];
        }
        // Zuerst, was die Vorgänge voranbringt, zuletzt, was sie abbricht.
        \uasort($options, static fn (array $a, array $b): int => self::rank($a['spec']) <=> self::rank($b['spec']));
        $main = CaseScreen::mainAction($group[0]->definition, $group[0]->status, \array_map(static fn (array $o): array => $o['spec'], $options));
        $forms = [];
        foreach ($options as $key => ['name' => $name, 'party' => $party, 'spec' => $spec]) {
            $id = "{$key}|{$group[0]->type()}|{$group[0]->status}";
            $count = \count($cases[$key]);
            $title = $spec['title'] . (\count($roles[$name]) > 1 ? ' (als ' . ($group[0]->definition->roles()[$party['role']]['title'] ?? $party['role']) . ')' : '');
            $notes = [];
            if ($count < \count($group)) {
                $notes[] = Block::notice('Das ist bei ' . $count . ' von ' . \count($group) . ' Vorgängen möglich. Die übrigen bleiben unverändert.');
            }
            if (isset($spec['pins'])) {
                $notes[] = Block::notice('Du stimmst damit in jedem Vorgang der Fassung zu, die jetzt in der Akte steht. Bitte lies die Texte vorher.', 'warning');
            }
            if (isset($spec['issues'])) {
                $notes[] = Block::notice('Mit diesem Schritt stellst du in jedem Vorgang einen Nachweis aus.', $group[0]->definition->own ? 'info' : 'warning');
            }
            $required = Bulk::required($spec);
            if (\count($spec['fields'] ?? []) > \count($required)) {
                $notes[] = Block::text('Freiwillige Angaben bleiben leer. Wer sie braucht, öffnet den einzelnen Vorgang.');
            }
            $button = "{$title} (" . self::number($count) . ')';
            $form = Block::form(self::ROUTE, [
                Field::hidden('vorgaenge', \implode(',', \array_map(static fn (CaseFile $case): string => "{$case->id}:{$case->headSeq}", $cases[$key]))),
                Field::hidden('auswahl', \implode(',', \array_map(static fn (CaseFile $case): string => $case->id, $all))),
                ...\array_map(Field::hidden(...), \array_keys($origin), $origin),
                ...CaseForm::fields($c, $required, [], $id),
            ], $button, ['id' => $id, 'style' => $key === $main ? 'primary' : (($spec['style'] ?? '') === 'danger' ? 'danger' : ''), 'confirm' => "„{$title}“ jetzt für " . self::number($count) . ' ausführen?']);
            $forms[] = $required === [] && $notes === [] ? $form : Block::details($title, [...$notes, $form], $required === [] || \count($options) === 1 || ($c->error !== null && $c->form() === $id));
        }

        return $forms;
    }

    /** @param array<string, mixed> $spec */
    private static function rank(array $spec): int
    {
        return ($spec['style'] ?? '') === 'danger' ? 2 : (($spec['concurrent'] ?? false) ? 1 : 0);
    }

    private static function number(int $count): string
    {
        return $count === 1 ? '1 Vorgang' : "{$count} Vorgänge";
    }

    // Ausführen

    private function run(Context $c): Response
    {
        [$name, $role] = \explode('|', $c->form()) + ['', ''];
        $picked = [];
        foreach (\explode(',', $c->post('vorgaenge')) as $pair) {
            [$id, $seq] = \explode(':', $pair, 2) + ['', ''];
            if (Codec::isUuid($id) && \ctype_digit($seq)) {
                $picked[$id] = (int)$seq;
            }
        }
        if ($picked === [] || \count($picked) > self::MAX) {
            throw new UserError($picked === [] ? 'Bitte kreuze mindestens einen Vorgang an.' : 'Bitte kreuze höchstens ' . self::MAX . ' Vorgänge an.');
        }
        $actor = $c->actor();
        $cases = [];
        $title = '';
        foreach ($this->node->cases()->list($c->state, ['ids' => \array_keys($picked)], self::MAX) as $case) {
            if ($this->node->cases()->visibleTo($actor, $case)) {
                $cases[$case->id] = $case;
                $title = $title !== '' ? $title : (string)($case->definition->action($name)['title'] ?? '');
            }
        }
        if ($title === '') {
            throw UserError::notFound('Diese Aktion');
        }
        $results = (new Bulk($this->node))->run($c->state, $actor, $picked, $cases, $name, $role, $c->post('reason'), static fn (string $id): string => Codec::uuidFrom("{$c->stepId()}:{$id}"));
        $c->session->set('gemeinsam:' . $c->state->id, ['at' => $this->node->clock->now(), 'action' => $title, 'results' => $results, 'origin' => self::origin($c)]);

        return $c->redirect(self::ROUTE);
    }

    // Ergebnis

    private function result(Context $c): Page
    {
        $saved = $c->session->get('gemeinsam:' . $c->state->id);
        if (!\is_array($saved) || $saved['at'] < $this->node->clock->now() - 3600) {
            return new Page('Gemeinsam bearbeiten', [
                Block::text('Kreuze in der Liste Vorgänge derselben Art an. Dann wähle „Gemeinsam bearbeiten“.'),
                Block::buttons([new Button('Zur Liste', 'vorgaenge')]),
            ], '', [], ['vorgaenge' => 'Vorgänge']);
        }
        $count = \array_count_values(\array_column($saved['results'], 'result'));
        $blocks = [];
        foreach (['done' => 'Erledigt: %s.', 'sent' => 'Wird übermittelt: %s. Die Gegenseite muss den Schritt noch bestätigen.', 'skipped' => 'Übersprungen: %s. Den Grund nennt die Liste.', 'left' => 'Nicht mehr geschafft: %s. Sie sind unverändert.'] as $result => $text) {
            if (isset($count[$result])) {
                $blocks[] = Block::notice(\sprintf($text, self::number($count[$result])), self::RESULTS[$result][1] === 'neutral' ? 'warning' : self::RESULTS[$result][1]);
            }
        }
        $left = \array_values(\array_filter($saved['results'], static fn (array $r): bool => $r['result'] === 'left'));
        if ($left !== []) {
            $blocks[] = Block::form(self::ROUTE, [
                ...\array_map(static fn (array $r): Field => Field::hidden('pick[]', $r['id']), $left),
                ...\array_map(Field::hidden(...), \array_keys($saved['origin']), $saved['origin']),
            ], 'Mit den übrigen weitermachen', ['id' => self::PICK]);
        }
        // Zuerst, was noch Arbeit macht.
        $order = \array_flip(['left', 'skipped', 'sent', 'done']);
        \usort($saved['results'], static fn (array $a, array $b): int => $order[$a['result']] <=> $order[$b['result']]);
        $why = \array_filter(\array_column($saved['results'], 'reason')) === [] ? [] : ['reason' => 'Grund'];
        $blocks[] = Block::table(['title' => 'Vorgang', 'result:clear' => 'Ergebnis'] + $why, \array_map(static fn (array $r): array => [
            'title' => $r['title'] === '' ? Inline::muted('Unbekannter Vorgang') : Inline::link($r['title'], 'vorgaenge/' . $r['id']),
            'result' => Inline::badge(...self::RESULTS[$r['result']]), 'reason' => $r['reason'],
        ], $saved['results']));
        $blocks[] = Block::buttons([new Button('Zurück zur Liste', 'vorgaenge', $saved['origin'], 'arrow-left', $left === [])]);

        return new Page('Ergebnis', $blocks, "„{$saved['action']}“ für " . self::number(\count($saved['results'])), [], ['vorgaenge' => 'Vorgänge']);
    }
}
