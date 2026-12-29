<?php

declare(strict_types=1);

namespace MuLink\Identity;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Ui\Session;

/**
 * Mitglieder ohne Verwaltung: Jedes Konto bekommt beim ersten Besuch eine Figur mit seinem Namen, und Betreiber leiten alles,
 * was die Einrichtung angelegt hat. Niemand muss dafür Figuren anlegen oder Ämter vergeben.
 */
final class Members
{
    /** Amt, das Betreiber von selbst haben, solange es keine Verwaltung gibt. */
    private const OFFICE = 'Landesleitung';

    public function __construct(private readonly Node $node)
    {
    }

    /** Bekommt ein Konto seine Figur hier von selbst? */
    public function isAutomatic(State $state): bool
    {
        return $this->node->extent()->isPlain($state) || $this->node->settings->get($state->id, 'auto_figure') === true;
    }

    /** Zeigt die Seite, mit welcher Figur jemand handelt? Ohne Verwaltung erst, wenn es etwas zu wählen gibt. @param list<Entity> $figures */
    public function showsFigure(State $state, array $figures): bool
    {
        return \count($figures) > 1 || !$this->node->extent()->isPlain($state);
    }

    public function setAutomatic(State $state, bool $automatic): void
    {
        $this->node->settings->set($state->id, 'auto_figure', $automatic);
    }

    /** Sorgt beim Besuch einer Seite dafür, dass das Konto eine Figur hat und Betreiber handeln können. */
    public function welcome(State $state, Session $session): void
    {
        $account = $session->accountId();
        $leads = $session->isOperator() || $session->isGameMaster($state->id);
        $beginning = $leads && $this->node->extent()->isBeginning($state);
        if ($account === null || $state->status !== 'active' || (!$beginning && !$this->isAutomatic($state))) {
            return;
        }
        $figure = $this->figureOf($state, $account);
        if ($figure === null) {
            if (!$session->mayCreateFigures() || $this->node->entities()->controlledBy($account, $state) !== []) {
                return;
            }
            $figure = $this->create($state, $account, $session->accountName(), true);
            if (!$beginning) {
                $session->set('flash', ['text' => "Du bist jetzt als „{$figure->name}“ dabei. Diesen Namen sehen auch Partnerländer.", 'tone' => 'info']);
            }
        } elseif (\in_array($figure->id, $this->expected($state), true)) {
            $this->node->entities()->update($figure, $figure->name, $figure->profile, true);
            $this->node->settings->set($state->id, 'expected_members', \array_values(\array_diff($this->expected($state), [$figure->id])));
        }
        if ($beginning || $this->node->extent()->isPlain($state)) {
            $this->assign($state, $figure, $leads);
        }
    }

    /** Figur eines Kontos, das noch nie hier war, etwa weil ihm jemand Geld schickt. Partner sehen sie erst nach seinem ersten Besuch. */
    public function expect(State $state, string $account, string $name): Entity
    {
        $figure = $this->figureOf($state, $account);
        if ($figure === null) {
            $figure = $this->create($state, $account, $name, false);
            $this->node->settings->set($state->id, 'expected_members', [...$this->expected($state), $figure->id]);
        }

        return $figure;
    }

    /** @return list<string> */
    private function expected(State $state): array
    {
        return \array_values((array)$this->node->settings->get($state->id, 'expected_members', []));
    }

    private function figureOf(State $state, string $account): ?Entity
    {
        foreach ($this->node->entities()->controlledBy($account, $state) as $entity) {
            if ($entity->kind === 'person' && $entity->status === 'active') {
                return $entity;
            }
        }

        return null;
    }

    private function create(State $state, string $account, string $name, bool $listed): Entity
    {
        return $this->node->db->transaction(function () use ($state, $account, $name, $listed): Entity {
            // Zwei Seiten, die zugleich laden, legen nur eine Figur an.
            $this->node->db->lock("member:{$state->id}:{$account}");
            $known = $this->figureOf($state, $account);
            if ($known !== null) {
                return $known;
            }
            try {
                return $this->node->entities()->create($state, 'person', $name, null, [], $listed, $account);
            } catch (UserError) {
                // So heißt schon eine Behörde.
                return $this->node->entities()->create($state, 'person', \mb_substr($name, 0, 100) . ' (Mitglied)', null, [], $listed, $account);
            }
        });
    }

    // Leitung

    /** Betreiber dürfen für diesen Teilnehmer alles, etwa für die Bank oder den Flughafen. */
    public function lead(State $state, string $principalId): void
    {
        $leads = $this->leads($state);
        if (!isset($leads[$principalId])) {
            $leads[$principalId] = $this->node->authority()->createPosition($state, $this->node->entities()->local($principalId), self::OFFICE, ['*']);
            $this->node->settings->set($state->id, 'leads', $leads);
        }
    }

    /** @return array<string, string> Teilnehmer → Amt */
    private function leads(State $state): array
    {
        return (array)$this->node->settings->get($state->id, 'leads', []);
    }

    private function assign(State $state, Entity $figure, bool $leads): void
    {
        $held = \array_column($this->node->authority()->officesOf($figure->id), 'id', 'position_id');
        foreach ($this->leads($state) as $position) {
            if ($leads && !isset($held[$position]) && $this->node->db->value('SELECT 1 FROM {position} WHERE id = ? AND closed_at IS NULL', [$position]) !== null) {
                $this->node->authority()->appoint($state, $position, $figure, Actor::system(), replace: false, notify: false);
            } elseif (!$leads && isset($held[$position])) {
                $this->node->authority()->end($state, $held[$position], Actor::system());
            }
        }
    }
}
