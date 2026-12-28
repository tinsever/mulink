<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Was eine neue Figur als Erstes tun kann, und der Willkommenstext der Spielleitung. */
final class FirstStepsScreen extends Screen
{
    /** So lange nach dem Anlegen der Figur steht der Kasten auf der Übersicht */
    private const DAYS = 30;

    /** Einstellung je Konto: Kasten ausgeblendet */
    private const HIDDEN = 'first-steps-hidden';

    private const WELCOME = 'welcome_text';

    /** Damit endet ein Antrag ohne Erfolg. Danach lässt er sich neu stellen. */
    private const FAILED = ['refused', 'withdrawn', 'revoked', 'renounced', '_rejected'];

    public function register(Ui $ui): void
    {
        $ui->route('figuren/erste-schritte', $this->show(...), ['nav' => 'erste-schritte', 'figure' => true]);
        $ui->route('figuren/willkommen', $this->welcome(...), ['nav' => 'willkommen', 'gameMaster' => true]);
        $ui->nav('personal', 'erste-schritte', 'Erste Schritte', 'figuren/erste-schritte', ['icon' => 'list-check', 'under' => 'figuren', 'visible' => static fn (Context $c): bool => $c->figure() !== null]);
        $ui->nav('state', 'willkommen', 'Willkommenstext', 'figuren/willkommen', ['icon' => 'pen', 'under' => 'figuren', 'visible' => static fn (Context $c): bool => $c->isGameMaster()]);

        $ui->step('profile', static fn (Context $c, Entity $figure): array => [
            'title' => $figure->kind === 'player' ? 'Sich vorstellen' : 'Figur vorstellen', 'text' => 'Eine kurze Beschreibung im Adressbuch hilft anderen beim Kennenlernen.', 'route' => "figuren/{$figure->id}?bearbeiten=1", 'button' => 'Beschreibung schreiben', 'done' => $figure->text('description') !== '',
        ], ['sort' => 10]);
        $ui->step('citizenship', fn (Context $c, Entity $figure): ?array => $this->application($c->state, $figure, 'citizenship.application', 'citizenship', 'Staatsangehörigkeit beantragen'), ['sort' => 20]);
        $ui->step('identity', fn (Context $c, Entity $figure): ?array => $this->application($c->state, $figure, 'identity.application', 'identity', 'Ausweis beantragen'), ['sort' => 30]);
        $ui->step('mail', fn (Context $c, Entity $figure): ?array => !$this->node->areas()->isBuiltin($c->state, 'mail') ? null : [
            'title' => 'Post schreiben', 'text' => 'Schreib einer anderen Figur oder frag bei einer Behörde nach.', 'route' => 'post/neu', 'button' => 'Post schreiben',
            'done' => $this->node->db->value("SELECT 1 FROM {mail} WHERE entity_id = ? AND folder = 'sent' LIMIT 1", [$figure->id]) !== null,
        ], ['sort' => 60]);
    }

    /**
     * Antrag bei einer Behörde des Staates oder im eigenen Portal. Der Schritt fehlt, wenn ihn keine anbietet oder gerade niemand entscheiden kann.
     *
     * @return array{title: string, text: string, route: string, button: string, done: bool}|null
     */
    private function application(State $state, Entity $figure, string $type, string $credential, string $title): ?array
    {
        if ($figure->kind !== 'person') {
            return null;
        }
        $portal = $this->node->areas()->portalFor($state, $type);
        if ($portal !== null) {
            return ['title' => $title, 'text' => "Das geht im Portal „{$portal['title']}“.", 'route' => $portal['url'], 'button' => 'Zum Portal', 'done' => $this->node->credentials()->holds($state, $figure->id, $credential, $state->id)];
        }
        if (!$this->node->areas()->mayOpen($state, $type)) {
            return null;
        }
        $office = null;
        foreach ($this->node->offers()->list($state) as $offer) {
            if ($offer['type'] === $type && $this->isServed($state, $offer['institution_id'], $type)) {
                $office = $offer;
                break;
            }
        }
        $cases = $this->node->cases()->list($state, ['type' => $type, 'entities' => [$figure->id]], 20);
        $done = \array_filter($cases, static fn ($case): bool => !\in_array($case->status, self::FAILED, true)) !== [] || $this->node->credentials()->holds($state, $figure->id, $credential, $state->id);
        if ($office === null && !$done) {
            return null;
        }

        return ['title' => $title, 'text' => $office === null ? '' : "Zuständig ist: {$office['institution_name']}.", 'route' => $office === null ? 'vorgaenge' : "vorgaenge/neu/{$type}?an={$office['institution_id']}", 'button' => 'Zum Antrag', 'done' => $done];
    }

    /** Entscheidet bei dieser Stelle jemand über solche Anträge, ein Mensch oder eine Regel? */
    private function isServed(State $state, string $institutionId, string $type): bool
    {
        if ($this->node->entities()->findLocal($institutionId)?->status !== 'active') {
            return false;
        }
        if ($this->node->authority()->holdersOf($institutionId, $type . '.grant') !== []) {
            return true;
        }
        foreach ($this->node->automations()->list($state) as $rule) {
            if ((bool)$rule['active'] && $rule['type'] === $type && $rule['party_id'] === $institutionId && $rule['on_status'] === 'submitted' && $rule['action'] === 'grant') {
                return true;
            }
        }

        return false;
    }

    /** Kasten für die Übersicht: solange die Figur neu ist, etwas offen bleibt und niemand ihn ausgeblendet hat. @return list<Block> */
    public static function box(Context $c): array
    {
        $figure = $c->session->accountId() === null ? null : $c->figure();
        if ($figure === null || (int)$c->node->db->value('SELECT created_at FROM {entity} WHERE id = ?', [$figure->id]) < $c->node->clock->now() - self::DAYS * 86400 || self::isHidden($c)) {
            return [];
        }
        $steps = $c->node->ui()->steps($c, $figure);
        if (\array_filter($steps, static fn (array $s): bool => !$s['done']) === []) {
            return [];
        }

        return [Block::section('Deine ersten Schritte', [
            ...self::greeting($c->state, $c), self::items($steps),
            Block::form('figuren/erste-schritte', [Field::hidden('zeigen', '0')], 'Ausblenden', ['style' => '']),
        ], self::progress($steps))];
    }

    private static function isHidden(Context $c): bool
    {
        return $c->node->preferences()->get($c->accountId(), $c->state->id, self::HIDDEN, false) === true;
    }

    /** @return list<Block> */
    private static function greeting(State $state, Context $c): array
    {
        $text = (string)$c->node->settings->get($state->id, self::WELCOME, '');

        return $text === '' ? [] : [Block::text($text)];
    }

    /** @param list<array{id: string, title: string, text: string, route: string, button: string, done: bool}> $steps */
    private static function items(array $steps): Block
    {
        return Block::items(\array_map(static fn (array $s): array => ['title' => Inline::strong($s['title'])] + ($s['done']
            ? ['meta' => [Inline::badge('Erledigt', 'success')]]
            : ['text' => $s['text'], 'actions' => [Inline::button($s['button'], $s['route'])]]), $steps));
    }

    /** @param list<array{id: string, title: string, text: string, route: string, button: string, done: bool}> $steps */
    private static function progress(array $steps): string
    {
        return \count(\array_filter($steps, static fn (array $s): bool => $s['done'])) . ' von ' . \count($steps) . ' erledigt. Die Reihenfolge bestimmst du.';
    }

    private function show(Context $c): Page|Response
    {
        if ($c->isPost()) {
            $hide = $c->post('zeigen') === '0';
            $this->node->preferences()->set($c->accountId(), $c->state->id, self::HIDDEN, $hide);

            return $c->redirect($hide ? '' : 'figuren/erste-schritte', $hide ? 'Die ersten Schritte sind ausgeblendet. Du findest sie weiter unter „Figuren“, „Erste Schritte“.' : 'Der Kasten steht wieder auf der Übersicht, solange deine Figur neu ist und etwas offen bleibt.');
        }
        $steps = $this->node->ui()->steps($c, $c->figure());

        return new Page('Erste Schritte', [
            ...self::greeting($c->state, $c), self::items($steps),
            ...(self::isHidden($c) ? [Block::form('figuren/erste-schritte', [Field::hidden('zeigen', '1')], 'Wieder auf der Übersicht zeigen', ['style' => ''])] : []),
        ], self::progress($steps));
    }

    private function welcome(Context $c): Page|Response
    {
        if ($c->isPost()) {
            $text = $c->post('text');
            if (\mb_strlen($text) > 3000) {
                throw new UserError('Der Willkommenstext darf höchstens 3.000 Zeichen lang sein.', 'text');
            }
            $this->node->settings->set($c->state->id, self::WELCOME, $text);

            return $c->redirect('figuren/willkommen', $text === '' ? 'Es gibt keinen Willkommenstext mehr.' : 'Gespeichert. Neue Figuren sehen den Text auf der Übersicht.');
        }

        return new Page('Willkommenstext', [Block::form('figuren/willkommen', [
            Field::textarea('text', 'Text', $c->old('text', (string)$this->node->settings->get($c->state->id, self::WELCOME, '')), ['max' => 3000, 'rows' => 8, 'help' => 'Lass das Feld leer, wenn du keinen Text brauchst. Möglich sind Absätze, Listen und Webadressen.']),
        ], 'Speichern')], 'Der Text steht auf der Übersicht über den ersten Schritten. Neue Figuren sehen ihn ' . self::DAYS . ' Tage lang. Nenne zum Beispiel, wen man fragen kann und was gerade los ist.', $c->figure() === null ? [] : [new Button('Erste Schritte ansehen', 'figuren/erste-schritte')], ['figuren' => 'Figuren']);
    }
}
