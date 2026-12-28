<?php

declare(strict_types=1);

namespace MuLink\Ui;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Alles, was ein Bildschirm für seine Arbeit braucht.
 */
final class Context
{
    public ?UserError $error = null;

    /** So viele Byte an Wappen und Flaggen trägt eine Seite. Wie viele Partner sie zeigt, bestimmt nicht immer der Betreiber. */
    private const EMBLEMS = 2097152;

    /** Weiter blättert niemand. Größere Zahlen würden beim Rechnen überlaufen. */
    private const LAST_PAGE = 1000000;

    private int $emblems = 0;

    private ?Entity $figure = null;

    /** @param array<string, string> $params Platzhalter aus der Route */
    public function __construct(
        public readonly Node $node,
        public readonly State $state,
        public readonly Request $request,
        public readonly Session $session,
        public readonly string $route,
        public readonly array $params = [],
    ) {
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    public function query(string $name, string $default = ''): string
    {
        return $this->request->query($name, $default);
    }

    /** Seitenzahl aus der Adresse. Sinnlose Werte führen auf die erste Seite, zu große auf die letzte erlaubte. */
    public function page(int $last = self::LAST_PAGE): int
    {
        // Als Kommazahl, weil eine zu lange Zahl sonst je nach Rechner überläuft.
        return (int)\max(1, \min($last, self::LAST_PAGE, (float)$this->query('seite', '1')));
    }

    /** Formular wurde abgeschickt und noch nicht beanstandet. */
    public function isPost(?string $form = null): bool
    {
        return $this->request->isPost() && $this->error === null && ($form === null || $this->form() === $form);
    }

    /** Kennung des abgeschickten Formulars. */
    public function form(): string
    {
        return $this->request->post('_form');
    }

    public function post(string $name, string $default = ''): string
    {
        return \trim($this->request->post($name, $default));
    }

    /** @return list<string> */
    public function postList(string $name): array
    {
        $value = $this->request->post[$name] ?? [];

        return \is_array($value) ? \array_values(\array_filter($value, \is_string(...))) : [];
    }

    /** Eingabe nach einem Fehler wiederherstellen, sonst der gespeicherte Wert. */
    public function old(string $name, mixed $default = '', string $form = ''): mixed
    {
        if ($this->error === null || ($form !== '' && $this->form() !== $form)) {
            return $default;
        }

        return $this->request->post[$name] ?? (\is_bool($default) ? false : (\is_array($default) ? [] : $default));
    }

    /** Einmalige Kennung des Formulars. Doppeltes Absenden löst nur eine Aktion aus. */
    public function stepId(): string
    {
        $id = $this->request->post('_step');

        return Codec::isUuid($id) ? $id : Codec::uuid();
    }

    /** Feld für `requirePassword()`, leer für Konten ohne Kennwort. @return list<Field> */
    public function passwordField(): array
    {
        return $this->node->config->password?->has($this->accountId()) !== true ? [] : [Field::make('password', 'current', 'Kennwort deines Kontos', null, ['required' => true, 'autocomplete' => 'current-password'])];
    }

    /** Verlangt vor einem folgenreichen Schritt das Kennwort des Kontos. */
    public function requirePassword(): void
    {
        $this->node->config->password?->check($this->accountId(), $this->request->post('current'));
    }

    /** @param array<string, string|int> $params */
    public function redirect(string $route, string $message = '', array $params = [], string $tone = 'success'): Response
    {
        if ($message !== '') {
            $this->session->set('flash', ['text' => $message, 'tone' => $tone]);
        }

        return Response::redirect($this->url($route, $params), 303);
    }

    /** Adresse einer Seite. Die Route darf Parameter enthalten: `leistungen?staat=…`. @param array<string, string|int> $params */
    public function url(string $route, array $params = []): string
    {
        if (\preg_match('#^https?://#', $route) === 1) {
            return \MuLink\Http\Url::with($route, $params);
        }
        if (\str_contains($route, '?')) {
            [$route, $query] = \explode('?', $route, 2);
            \parse_str($query, $extra);
            $params += $extra;
        }

        return $this->node->config->urls->page($route, $this->state, $params);
    }

    public function accountId(): string
    {
        return $this->session->accountId() ?? throw UserError::denied('Bitte melde dich an.');
    }

    /** Figuren des Kontos in diesem Staat. @return list<Entity> */
    public function figures(): array
    {
        $account = $this->session->accountId();

        return $account === null ? [] : \array_values(\array_filter(
            $this->node->entities()->controlledBy($account, $this->state),
            static fn (Entity $e): bool => $e->status === 'active' && $e->isPersonal()
        ));
    }

    /** Die Figur, mit der das Konto gerade handelt. */
    public function figure(): ?Entity
    {
        if ($this->figure === null) {
            $figures = $this->figures();
            $active = $this->session->get('figure:' . $this->state->id);
            foreach ($figures as $figure) {
                if ($figure->id === $active) {
                    return $this->figure = $figure;
                }
            }
            // Ohne eigene Wahl handelt eine Figur im Spiel. Als Spieler tritt nur auf, wer das ausdrücklich will.
            $this->figure = \array_values(\array_filter($figures, static fn (Entity $f): bool => $f->kind !== 'player'))[0] ?? $figures[0] ?? null;
        }

        return $this->figure;
    }

    public function switchFigure(string $id): void
    {
        foreach ($this->figures() as $figure) {
            if ($figure->id === $id) {
                $this->session->set('figure:' . $this->state->id, $id);
                $this->figure = $figure;

                return;
            }
        }
        throw UserError::denied('Diese Figur gehört nicht zu deinem Konto.');
    }

    public function actor(): Actor
    {
        return Actor::figure($this->figure() ?? throw new UserError('Lege zuerst eine Figur an.'), $this->session->accountId());
    }

    /** Darf die aktive Figur für einen Teilnehmer handeln? */
    public function may(string $principalId, string $scope): bool
    {
        return $this->figure() !== null && $this->node->authority()->may($this->actor(), $principalId, $scope);
    }

    /** Wie `may()`, aber ohne Befugnisse, die nur über eine Behörde für den Staat gelten. */
    public function holds(string $principalId, string $scope): bool
    {
        return $this->figure() !== null && $this->node->authority()->holds($this->actor(), $principalId, $scope);
    }

    /** Erklärt, was der aktiven Figur für eine Handlung fehlt. */
    public function missing(string $principalId, string $scope): string
    {
        return $this->figure() === null ? 'Dafür brauchst du eine Figur.' : $this->node->authority()->missing($this->actor(), $principalId, $scope);
    }

    /** Hinweis, wenn eine Befugnis der aktiven Figur nur für ihre Behörde gilt und nicht für den Staat. */
    public function onlyInstitution(string $scope): ?string
    {
        return $this->figure() === null ? null : $this->node->authority()->onlyInstitution($this->actor(), $this->state->entityId(), $scope);
    }

    /** Darf eine Behörde für den Staat handeln lassen: Spielleitung oder wer alle Befugnisse des Staates hat. */
    public function mayDelegateState(): bool
    {
        return $this->isGameMaster() || ($this->figure() !== null && $this->node->authority()->mayDelegateState($this->actor(), $this->state->id));
    }

    /** Teilnehmer, für die die aktive Figur mit einer Befugnis sprechen darf. @return list<Entity> */
    public function principals(?string $scope = null): array
    {
        return $this->figure() === null ? [] : $this->node->authority()->principals($this->actor(), $scope);
    }

    /** Auswahlliste „Handeln als“. @return array<string, string> */
    public function principalOptions(?string $scope = null, ?array $kinds = null): array
    {
        $options = [];
        foreach ($this->principals($scope) as $entity) {
            if ($kinds === null || \in_array($entity->kind, $kinds, true)) {
                $options[$entity->id] = $entity->name . ($entity->kind === 'person' ? '' : " ({$entity->kindTitle()})");
            }
        }

        return $options;
    }

    public function isOperator(): bool
    {
        return $this->session->isOperator();
    }

    public function isGameMaster(): bool
    {
        return $this->session->isOperator() || $this->session->isGameMaster($this->state->id);
    }

    public function requireGameMaster(): void
    {
        if (!$this->isGameMaster()) {
            throw UserError::denied('Das ist der Spielleitung vorbehalten.');
        }
    }

    /** Darf Ämter und Angaben eines Teilnehmers verwalten: Spielleitung oder ein Amt mit `office.manage`. */
    public function manages(Entity $entity): bool
    {
        return $this->isGameMaster() || $this->may($entity->id, 'office.manage') || $this->may($this->state->entityId(), 'office.manage');
    }

    /** Gast, der sich über seinen Heimatstaat angemeldet hat. @return array<string, mixed>|null */
    public function guest(): ?array
    {
        $guest = $this->session->get('guest:' . $this->state->id);

        return \is_array($guest) ? $guest : null;
    }

    public function date(?int $time, bool $withTime = false): string
    {
        if ($time === null) {
            return '';
        }
        $date = (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone((string)$this->node->settings->get('', 'timezone', 'Europe/Berlin')));

        return $date->format($withTime ? 'd.m.Y, H:i' : 'd.m.Y');
    }

    public function stateName(string $stateId): string
    {
        return $this->node->discovery()->name($stateId);
    }

    /** Wappen oder Flagge eines bekannten Staates als Bildquelle. Leer ohne Bild oder wenn die Seite schon genug Bilder trägt. */
    public function stateEmblem(string $stateId): string
    {
        if ($this->emblems > self::EMBLEMS) {
            return '';
        }
        $flag = $this->node->discovery()->known($stateId)?->text('flag') ?? '';
        $this->emblems += \strlen($flag);

        return $flag;
    }

    /** Quelle eines Bildes für die Seite. Fremde Bilder kommen vom eigenen Server. Leer, solange es keines gibt. */
    public function picture(string $src): string
    {
        return !Renderer::isImage($src) ? '' : (\str_starts_with($src, 'https://') ? $this->node->pictures()->url($this->state, $src) : $src);
    }

    /** Verbundene Staaten als Auswahl. @return array<string, string> */
    public function partnerOptions(bool $withOwn = false): array
    {
        $options = $withOwn ? [$this->state->id => $this->state->name . ' (eigener Staat)'] : [];
        foreach ($this->node->peers()->connected($this->state) as $peer) {
            $options[$peer['peer_id']] = (string)$peer['name'];
        }

        return $options;
    }
}
