<?php

declare(strict_types=1);

namespace MuLink\Flughafen;

use MuLink\Cases\CaseFile;
use MuLink\Http\Response;
use MuLink\Node;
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

/** Der Flughafen ohne Verwaltung: eine Tafel mit allen Knöpfen darauf und ein Formular für einen neuen Flug. */
final class Plain
{
    /** Schritte, die mit einem Klick gehen, mit ihrem Text auf dem Knopf. */
    private const STEPS = ['approve' => 'Genehmigen', 'refuse' => 'Ablehnen', 'depart' => 'Abflug melden', 'arrive' => 'Ankunft melden', 'cancel' => 'Streichen'];

    /** So lange stehen erledigte Flüge noch auf der Tafel. */
    private const SHOWN = 86400;

    public function __construct(private readonly Node $node, private readonly Flughafen $module)
    {
    }

    public function board(Context $c): Page|Response
    {
        $airports = $this->module->airports($c->state);
        if ($c->isPost()) {
            return $this->act($c);
        }
        $now = $this->node->clock->now();
        $rows = ['departure' => [], 'arrival' => []];
        foreach ($this->node->cases()->list($c->state, ['type' => Flughafen::FLIGHT, 'entities' => \array_keys($airports), 'updatedAfter' => $now - 90 * 86400], 500) as $case) {
            foreach (['departure' => ['origin', 'destination'], 'arrival' => ['destination', 'origin']] as $field => [$here, $there]) {
                $time = (int)Clock::parse($case->value($field));
                if (!isset($airports[$case->partyId($here)]) || ($case->final && \max($time, $case->updatedAt) < $now - self::SHOWN)) {
                    continue;
                }
                $party = $case->party($there);
                $rows[$field][] = [$time, [
                    'time' => Inline::time($time), 'number' => Inline::stack((string)$case->value('number'), (string)$case->value('airline', '')), 'where' => Inline::stack((string)$party['name'], $c->stateName($party['state'])),
                    'status' => $case->pending !== null ? Inline::badge('Wird übermittelt') : Inline::badge($case->status === 'planned' ? 'Wartet auf Genehmigung' : $case->statusTitle(), $case->tone()),
                    'act' => $this->buttons($c, $case, $here),
                ]];
            }
        }
        $table = static function (array $list, string $where, string $empty): Block {
            \usort($list, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

            return Block::table(['time' => 'Zeit', 'number:clear' => 'Flug', 'where' => $where, 'status:clear' => 'Stand', 'act' => ''], \array_column($list, 1), $empty);
        };
        $may = $c->session->accountId() !== null && $c->principalOptions(Flughafen::FLIGHT . '.open', ['institution', 'company']) !== [];

        return new Page('Flughafen', $airports === [] ? [Block::notice('Hier gibt es noch keinen Flughafen.')] : [
            Block::section('Abflüge', [$table($rows['departure'], 'Nach', 'Keine Abflüge geplant.')]), Block::section('Ankünfte', [$table($rows['arrival'], 'Aus', 'Keine Ankünfte erwartet.')]),
        ], \implode(', ', \array_map(static fn (array $a): string => "{$a['city']} ({$a['code']})", $airports)), $may ? [new Button('Flug anmelden', 'flughafen/anmelden', [], 'plane-departure', true)] : []);
    }

    /** Was die Person mit diesem Flug an diesem Flughafen jetzt tun kann. */
    private function buttons(Context $c, CaseFile $case, string $role): Inline|string
    {
        if ($c->session->accountId() === null || $c->figure() === null || $case->pending !== null) {
            return '';
        }
        $party = $case->partyId($role);
        $found = [];
        foreach (\array_intersect_key(self::STEPS, $case->actionsFor($role, $party)) as $action => $title) {
            if ($c->may($party, $case->definition->scope($action))) {
                $found[] = Inline::post($title, 'flughafen', ['_form' => 'step', 'flight' => $case->id, 'action' => $action], \in_array($action, ['refuse', 'cancel'], true) ? '' : 'primary', $action === 'cancel' ? 'Diesen Flug wirklich streichen?' : null);
            }
        }

        return $found === [] ? '' : Inline::row(...$found);
    }

    private function act(Context $c): Response
    {
        $case = $this->node->cases()->find($c->state, $c->post('flight'));
        $action = $c->post('action');
        if ($case === null || $case->type() !== Flughafen::FLIGHT || !isset(self::STEPS[$action])) {
            throw UserError::notFound('Dieser Flug');
        }
        $party = $case->partyId((string)(((array)$case->definition->action($action))['by'][0] ?? ''));
        // Eine Ablehnung braucht im Protokoll einen Grund.
        $case = $this->node->cases()->act($c->state, $case->id, $c->actor(), $party, $action, $action === 'refuse' ? ['reason' => 'Die Landung passt gerade nicht.'] : [], $c->stepId());

        return $c->redirect('flughafen', $case->pending === null ? "Flug {$case->value('number')}: {$case->statusTitle()}." : 'Der Schritt ist unterwegs.');
    }

    /** Flughäfen im eigenen Land und bei allen Partnern. @return array<string, array<string, string>|string> Land → Kennung → Name */
    private function destinations(Context $c, string $from): array
    {
        $found = [];
        foreach ($c->partnerOptions() as $id => $name) {
            try {
                foreach ($this->node->offers()->remote((string)$id) as $offer) {
                    if ($offer['type'] === Flughafen::FLIGHT) {
                        $found[$name][$offer['institution']['id']] = $offer['institution']['name'];
                    }
                }
            } catch (ProtocolError) {
                // Ein Land, das gerade nicht antwortet, hält die anderen nicht auf.
            }
        }
        foreach ($this->module->airports($c->state) as $id => $airport) {
            if ($id !== $from) {
                $found[$c->state->name][$id] = $airport['name'];
            }
        }

        return $found;
    }

    public function file(Context $c): Page|Response
    {
        $origins = $c->principalOptions(Flughafen::FLIGHT . '.open', ['institution', 'company']);
        $origins = \array_intersect_key(\array_map(static fn (array $a): string => "{$a['city']} ({$a['code']})", $this->module->airports($c->state)), $origins);
        if ($origins === []) {
            throw UserError::denied('Flüge melden hier nur die Betreiber an.');
        }
        $from = isset($origins[$c->post('origin')]) ? $c->post('origin') : (string)\array_key_first($origins);
        $destinations = $this->destinations($c, \count($origins) === 1 ? $from : '');
        $fields = \array_column($this->node->definitions()->get(Flughafen::FLIGHT)->action('open')['fields'] ?? [], null, 'name');
        if ($c->isPost()) {
            $to = $c->post('destination');
            if ($to === $from || \array_filter($destinations, static fn (array|string $group): bool => isset(((array)$group)[$to])) === []) {
                throw new UserError('Bitte wähle, wohin der Flug geht.', 'destination');
            }
            $case = $this->node->cases()->open($c->state, $c->actor(), Flughafen::FLIGHT, $from, ['origin' => [$from], 'destination' => [$to]], CaseForm::data($c, \array_values($fields)), ['step' => $c->stepId()]);

            return $c->redirect('flughafen', "Flug {$case->value('number')} ist angemeldet." . ($case->status === 'planned' ? ' Jetzt muss der Zielflughafen die Landung genehmigen.' : ''));
        }
        if ($destinations === []) {
            return new Page('Flug anmelden', [Block::notice('Noch kein verbundenes Land hat einen Flughafen.', 'info', $c->isGameMaster() ? new Button('Land verbinden', 'einstellungen') : null)], '', [], ['flughafen' => 'Flughafen']);
        }
        $soon = \intdiv($this->node->clock->now(), 900) * 900;
        $values = ['departure' => $this->node->clock->iso($soon + 3 * 3600), 'arrival' => $this->node->clock->iso($soon + 5 * 3600)];
        $main = CaseForm::fields($c, [$fields['number'], $fields['departure'], $fields['arrival']], $values);
        $more = CaseForm::fields($c, \array_values(\array_diff_key($fields, ['number' => 1, 'departure' => 1, 'arrival' => 1])));

        return new Page('Flug anmelden', [Block::form('flughafen/anmelden', [
            \count($origins) === 1 ? Field::hidden('origin', $from) : Field::select('origin', 'Von', $origins, $from, ['required' => true]),
            Field::select('destination', 'Nach', $destinations, (string)$c->old('destination'), ['required' => true]), ...$main,
            Block::fieldset('Mehr angeben', $more, 'Fluggesellschaft, Flugzeug, Reisende und Fracht. Alles freiwillig.', true),
        ], 'Anmelden', ['cancel' => 'flughafen'])], '', [], ['flughafen' => 'Flughafen']);
    }
}
