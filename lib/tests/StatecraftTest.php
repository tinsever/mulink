<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spielt jede Vorgangsart der Verwaltung und Diplomatie über die Oberfläche beider Staaten durch.
 *
 * Clara lebt in Navaria und führt dessen Außenministerium. Milan leitet in Sorben ein Amt und das Außenministerium.
 * Jede Aktion muss mindestens einmal vorkommen, auch der Ablauf von Fristen. Fehlt eine, scheitert der Test.
 */
final class StatecraftTest extends TestCase
{
    private World $w;

    /** @var array<string, array{Node, State, Browser}> */
    private array $side = [];

    /** @var array<string, Entity> */
    private array $who = [];

    protected function setUp(): void
    {
        $this->w = new World();
        $a = $this->w->node('navaria.example');
        $b = $this->w->node('sorben.example');
        $sa = $this->w->state('', 'Navaria', $a);
        $sb = $this->w->state('', 'Sorben', $b);
        $this->w->connect($a, $sa, $b, $sb);
        foreach (['clara' => [$a, $sa], 'milan' => [$b, $sb]] as $name => [$node, $state]) {
            $figure = $this->who[$name] = World::figure($node, $state, \ucfirst($name));
            $ministry = $node->entities()->local($state->id . '.state');
            $node->authority()->appoint($state, $node->authority()->createPosition($state, $ministry, 'Außenministerium', ['*']), $figure, Actor::system());
            $this->side[$name] = [$node, $state, new Browser($node, $state, new TestSession('konto-' . $name))];
            $this->who[$name . ' staat'] = $ministry;
        }
        $this->who['amt'] = World::office($b, $sb, 'Bürgeramt', 'Leiterin', $this->who['milan'], ['*']);
    }

    /**
     * Je Lauf: Vorgangsart, für wen Clara eröffnet, Beteiligte, Eingaben, dann die Schritte [wer, Aktion, Eingaben].
     *
     * @return iterable<string, array{string, list<array{string, array<string, string>, array<string, mixed>, list<array{0: string, 1: string, 2?: array<string, mixed>}>}>}>
     */
    public static function stories(): iterable
    {
        $question = [['milan', 'ask', ['question' => 'Stimmt das?']], ['clara', 'answer', ['answer' => 'Ja.']]];
        $dates = ['validFrom' => '2020-01-01', 'validUntil' => '2099-12-31'];
        $reason = ['reason' => 'Aus gutem Grund.'];
        $open = ['authority' => 'amt'];
        yield 'Allgemeiner Antrag' => ['application.general', [
            ['clara', $open, ['subject' => 'Bootssteg', 'text' => 'Ich möchte einen Steg bauen.'], [...$question, ['milan', 'grant', ['decision' => 'Bewilligt.']]]],
            ['clara', $open, ['subject' => 'Zweiter Steg', 'text' => 'Noch einer.'], [['milan', 'refuse', $reason]]],
            ['clara', $open, ['subject' => 'Dritter Steg', 'text' => 'Und noch einer.'], [['clara', 'withdraw']]],
        ]];
        $papers = [
            'Staatsangehörigkeit' => ['citizenship.application', ['fullName' => 'Clara Degen', 'reason' => 'Ich lebe hier.'], ['validFrom' => '2020-01-01']],
            'Personalausweis' => ['identity.application', ['fullName' => 'Clara Degen'], ['number' => 'A-1'] + $dates],
            'Reisepass' => ['passport.application', ['fullName' => 'Clara Degen', 'nationality' => 'Navaria'], ['number' => 'P-1'] + $dates],
            'Genehmigung' => ['licence.application', ['subject' => 'Angeln', 'details' => 'Am Nordufer.'], ['conditions' => 'Nur mit Rute.'] + $dates],
        ];
        foreach ($papers as $title => [$type, $data, $grant]) {
            yield $title => [$type, [
                ['clara', $open, $data, [...$question, ['milan', 'grant', $grant], ['milan', 'revoke', $reason]]],
                ['clara', $open, $data, [['milan', 'refuse', $reason]]],
                ['clara', $open, $data, [['clara', 'withdraw']]],
                ...($type !== 'citizenship.application' ? [] : [['clara', $open, $data, [['milan', 'grant', $grant], ['clara', 'renounce', ['statement' => 'Ich ziehe fort.']]]]]),
            ]];
        }
        $ask = ['subject' => 'Schiffsregister', 'question' => 'Wem gehört die „Möwe“?', 'purpose' => 'Hafengebühren'];
        yield 'Auskunftsersuchen' => ['information.request', [
            ['clara staat', ['respondent' => 'amt'], $ask, [['milan', 'ask', ['query' => 'Welche „Möwe“?']], ['clara', 'clarify', ['clarification' => 'Die blaue.']], ['milan', 'answer', ['answer' => 'Der Reederei Nord.']]]],
            ['clara staat', ['respondent' => 'amt'], $ask, [['milan', 'refuse', $reason]]],
            ['clara staat', ['respondent' => 'amt'], $ask, [['clara', 'withdraw']]],
        ]];
        $relations = ['level' => 'embassy', 'note' => 'Auf gute Nachbarschaft.'];
        yield 'Diplomatische Beziehungen' => ['diplomacy.relations', [
            ['clara staat', ['partner' => 'milan staat'], $relations, [['milan', 'decline', $reason]]],
            ['clara staat', ['partner' => 'milan staat'], $relations, [['clara', 'withdraw']]],
            ['clara staat', ['partner' => 'milan staat'], $relations, [['milan', 'accept'], ['clara', 'note', ['message' => 'Wir laden ein.']], ['milan', 'suspend', $reason], ['clara', 'resume'], ['milan', 'resume'], ['clara', 'end', $reason]]],
        ]];
        $envoy = ['envoy' => 'clara', 'receiver' => 'milan staat'];
        $mission = ['rank' => 'ambassador', 'mission' => 'Botschaft in Sorben'];
        yield 'Akkreditierung' => ['accreditation', [
            ['clara staat', $envoy, $mission, [['milan', 'agree'], ['clara', 'present', ['letter' => 'Hiermit beglaubigen wir Clara.']], ['milan', 'accredit', $dates], ['clara', 'recall']]],
            ['clara staat', $envoy, $mission, [['milan', 'agree'], ['milan', 'accredit', $dates], ['milan', 'expel', $reason]]],
            ['clara staat', $envoy, $mission, [['milan', 'refuse']]],
            ['clara staat', $envoy, $mission, [['clara', 'withdraw']]],
        ]];
        $law = ['name' => 'Fischereiabkommen', 'text' => 'Alle dürfen fischen.'];
        $new = ['name' => 'Fischereiabkommen', 'text' => 'Alle dürfen maßvoll fischen.'];
        $both = static fn (string $action): array => [['clara', $action], ['milan', $action]];
        yield 'Vertrag' => ['treaty', [
            ['clara staat', ['party' => 'milan staat'], $law, [['milan', 'revise', $new], ['clara', 'comment', ['comment' => 'Einverstanden.']], ...$both('agree'), ...$both('sign'), ...$both('ratify'), ['milan', 'terminate', $reason]]],
            ['clara staat', ['party' => 'milan staat'], $law, [['milan', 'reject', $reason]]],
        ]];
        yield 'Gemeinsames Dokument' => ['document', [
            ['clara', ['participant' => 'milan'], $law, [['milan', 'revise', $new], ['milan', 'comment', ['comment' => 'So passt es.']], ['clara', 'submit', []], ['clara', 'reopen'], ['clara', 'submit', ['validUntil' => '2099-12-31']], ...$both('sign'), ['milan', 'acknowledge'], ['clara', 'revoke', $reason]]],
            ['clara', ['participant' => 'milan'], $law, [['clara', 'submit', []], ['milan', 'reject', $reason]]],
            ['clara', ['participant' => 'milan'], $law, [['clara', 'discard']]],
            ['clara', ['participant' => 'milan'], $law, [['clara', 'submit', ['signUntil' => '+3']], ['uhr', 'lapse']]],
            ['clara', ['participant' => 'milan'], $law, [['clara', 'submit', ['validUntil' => '+3']], ...$both('sign'), ['uhr', 'expire']]],
        ]];
        $letter = ['kind' => 'decision', 'name' => 'Bescheid 7', 'text' => 'Bitte zahlen Sie die Hafengebühr.'];
        yield 'Zustellung' => ['document.delivery', [
            ['clara staat', ['recipient' => 'milan'], $letter, [['milan', 'acknowledge', []], ['milan', 'reply', ['reply' => 'Schon bezahlt.']], ['clara', 'revoke', $reason]]],
            ['clara staat', ['recipient' => 'milan'], $letter, [['milan', 'refuse', $reason]]],
            ['clara staat', ['recipient' => 'milan'], ['replyUntil' => '+3'] + $letter, [['uhr', 'lapse']]],
            ['clara staat', ['recipient' => 'milan'], ['validUntil' => '+3'] + $letter, [['milan', 'acknowledge', []], ['uhr', 'expire']]],
        ]];
    }

    /** @param list<array{string, array<string, string>, array<string, mixed>, list<array{0: string, 1: string, 2?: array<string, mixed>}>}> $runs */
    #[DataProvider('stories')]
    public function testEveryActionWorksForBothSides(string $type, array $runs): void
    {
        $definition = $this->side['clara'][0]->definitions()->get($type);
        $done = ['open' => true];
        foreach ($runs as $number => [$as, $parties, $data, $steps]) {
            [$node, $state, $clara] = $this->side['clara'];
            $clara->get('vorgaenge/neu/' . $type, ['als' => $this->who[$as]->id]);
            $values = $this->dates($data);
            foreach ($parties as $role => $party) {
                $values['party_' . $role] = $this->who[$party]->address;
            }
            $clara->submit('Absenden', $values);
            self::assertSame(200, $clara->page?->status, $this->text($clara));
            $case = $clara->page->context->param('id');
            $this->settled($case, $definition->action('open')['to'], "{$type}, Lauf {$number}, Eröffnung");
            foreach ($steps as $step) {
                [$actor, $action] = $step;
                $before = $node->cases()->get($state, $case)->status;
                $title = $definition->action($action)['title'];
                if ($actor === 'uhr') {
                    $this->w->run(3, 4 * 86400);
                } else {
                    $browser = $this->side[$actor][2];
                    $browser->get('vorgaenge/' . $case);
                    $browser->submit($title, $this->dates($step[2] ?? []));
                    self::assertSame(200, $browser->page?->status, "{$type}, {$title}: " . $this->text($browser));
                }
                $this->settled($case, $action === 'resume' && $actor === 'clara' || \in_array($action, ['agree', 'sign', 'ratify'], true) ? null : $definition->action($action)['to'] ?? $before, "{$type}, Lauf {$number}, {$title}");
                $done[$action] = true;
                $spec = $definition->action($action);
                if (isset($spec['issues']) || isset($spec['credentialStatus'])) {
                    $this->credential($case, isset($spec['issues']) ? 'valid' : 'revoked', "{$type}, {$title}");
                }
            }
            // Beide Seiten haben dieselbe Akte, und jeder kann sie ohne die andere prüfen.
            $files = [];
            foreach ($this->side as $name => [$own, , $browser]) {
                $browser->get("vorgaenge/{$case}/beleg");
                $file = \json_decode($browser->html, true);
                $files[$name] = $file['entries'];
                self::assertTrue($own->evidence()->verify($file)['valid'], "{$type}, Beleg bei {$name}");
            }
            self::assertSame($files['clara'], $files['milan']);
        }
        self::assertSame([], \array_values(\array_diff(\array_keys($definition->actions()), \array_keys($done))), "{$type}: nicht durchgespielt");
    }

    /** Nach jedem Schritt zeigen beide Staaten denselben Stand. */
    private function settled(string $case, ?string $status, string $where): void
    {
        $this->w->run();
        $seen = [];
        foreach ($this->side as $name => [$node, $state, $browser]) {
            $file = $node->cases()->get($state, $case);
            self::assertNull($file->pending, "{$where}: offener Schritt bei {$name}");
            self::assertNull($file->frozen, "{$where}: angehalten bei {$name}");
            $seen[] = [$file->status, $file->headSeq, $file->headDigest];
            $browser->get('vorgaenge/' . $case);
            self::assertSame(200, $browser->page?->status, "{$where}: Seite bei {$name}");
        }
        self::assertSame($seen[0], $seen[1], $where);
        if ($status !== null) {
            self::assertSame($status, $seen[0][0], $where);
        }
    }

    /** Claras Nachweis hat bei beiden Staaten denselben Stand, und ihre Seite zeigt ihn. */
    private function credential(string $case, string $status, string $where): void
    {
        [$a, $sa, $clara] = $this->side['clara'];
        [$b, $sb] = $this->side['milan'];
        $held = \array_values(\array_filter($a->credentials()->list($sa, 'held', [$this->who['clara']->id]), static fn (array $c): bool => $c['case_id'] === $case));
        self::assertCount(1, $held, $where);
        self::assertSame([$status, $status], [$held[0]['status'], $b->credentials()->get($sb, $held[0]['id'], 'issued')['status']], $where);
        self::assertSame([true, $status], \array_values(\array_intersect_key($a->credentials()->verify($sa, $a->credentials()->get($sa, $held[0]['id'], 'held')['jws']), ['authentic' => 1, 'status' => 1])), $where);
        $clara->get('nachweise/' . $held[0]['id']);
        self::assertStringContainsString($status === 'valid' ? 'Gültig' : 'Widerrufen', $clara->html, $where);
    }

    /** `+3` steht für heute in drei Tagen. @param array<string, mixed> $values @return array<string, mixed> */
    private function dates(array $values): array
    {
        return \array_map(fn (mixed $v): mixed => \is_string($v) && \preg_match('/^\+\d$/', $v) === 1 ? \gmdate('Y-m-d', $this->w->clock->now() + 86400 * (int)$v) : $v, $values);
    }

    private function text(Browser $browser): string
    {
        return \mb_substr(\trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $browser->html)))), 0, 900);
    }
}
