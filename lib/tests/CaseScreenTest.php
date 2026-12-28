<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Cases\Definition;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use MuLink\Ui\Screens\CaseScreen;
use PHPUnit\Framework\TestCase;

/** Was Beteiligte bei Vorgängen und Nachweisen sehen. */
final class CaseScreenTest extends TestCase
{
    private World $w;

    private Node $a;

    private Node $b;

    private State $na;

    private State $sb;

    private Entity $clara;

    private Entity $milan;

    private Entity $office;

    private Browser $applicant;

    private Browser $officer;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->a = $this->w->node('navaria.example');
        $this->b = $this->w->node('sorben.example');
        $this->na = $this->w->state('', 'Navaria', $this->a);
        $this->sb = $this->w->state('', 'Sorben', $this->b);
        $this->w->connect($this->a, $this->na, $this->b, $this->sb);
        $this->clara = World::figure($this->a, $this->na, 'Clara');
        $this->milan = World::figure($this->b, $this->sb, 'Milan');
        $this->office = World::office($this->b, $this->sb, 'Visastelle', 'Leitung', $this->milan, ['visa.application.*']);
        $this->applicant = new Browser($this->a, $this->na, new TestSession('konto-clara'));
        $this->officer = new Browser($this->b, $this->sb, new TestSession('konto-milan'));
    }

    private function apply(string $purpose): string
    {
        $case = $this->a->cases()->open($this->na, Actor::figure($this->clara), 'visa.application', $this->clara->id, ['authority' => [$this->a->entities()->resolve($this->office->address)->id]], ['purpose' => $purpose, 'arrival' => '2027-01-10']);
        $this->w->run();

        return $case->id;
    }

    public function testStartPageAndListCountTheSameCases(): void
    {
        $this->apply('Urlaub');
        $second = $this->apply('Arbeit');
        $this->b->cases()->act($this->sb, $second, Actor::figure($this->milan), $this->office->id, 'refuse', ['reason' => 'Kein Platz']);
        $this->officer->get('');
        \preg_match('/mu-tile[^>]*href="[^"]*vorgaenge\?ansicht=wartend"[^>]*>(.*?)<\/a>/s', $this->officer->html, $tile);
        self::assertStringContainsString('1', \strip_tags($tile[1] ?? ''), $this->officer->html);
        $this->officer->get('vorgaenge', ['ansicht' => 'wartend']);
        self::assertStringContainsString('Urlaub', $this->officer->html);
        self::assertStringNotContainsString('Arbeit', $this->officer->html);
        $menu = \array_column(\array_merge(...\array_column($this->b->ui()->menu($this->officer->page->context), 'items')), 'count', 'key');
        self::assertSame(1, $menu['vorgaenge']);
    }

    public function testQuestionStandsAboveTheAnswerAndWithdrawalComesLast(): void
    {
        $id = $this->apply('Urlaub');
        $this->b->cases()->act($this->sb, $id, Actor::figure($this->milan), $this->office->id, 'ask', ['question' => 'Wo werden Sie wohnen?']);
        $this->w->run();
        $this->applicant->get('vorgaenge/' . $id);
        $html = $this->applicant->html;
        $places = \array_map(static fn (string $text): int|false => \strpos($html, $text), ['Frage (Visastelle)', 'Wo werden Sie wohnen?', 'name="answer"', '>Antrag zurückziehen<', 'Verlauf']);
        self::assertNotContains(false, $places, $html);
        $sorted = $places;
        \sort($sorted);
        self::assertSame($sorted, $places);
    }

    public function testEveryStateAndRoleHighlightsOneStep(): void
    {
        $checked = 0;
        foreach (\array_merge((array)\glob(__DIR__ . '/../resources/types/*.json'), (array)\glob(__DIR__ . '/../../modules/*/types/*.json')) as $file) {
            $definition = Definition::from(\json_decode((string)\file_get_contents((string)$file), true), true);
            foreach (\array_keys($definition->data['states']) as $status) {
                foreach (\array_keys($definition->roles()) as $role) {
                    $specs = $definition->actionsIn($status, $role);
                    $where = "{$definition->type()}, {$status}, {$role}";
                    $main = CaseScreen::mainAction($definition, $status, $specs);
                    $due = \array_filter($specs, static fn (array $s): bool => ($s['style'] ?? '') !== 'danger' && !($s['concurrent'] ?? false) && $definition->tone($status) !== 'success');
                    if ($due !== []) {
                        self::assertArrayHasKey((string)$main, $due, "{$where}: Hier ist jemand am Zug, aber kein passender Schritt ist hervorgehoben.");
                    }
                    if ($main !== null) {
                        self::assertNotSame('danger', $specs[$main]['style'] ?? '', "{$where}: Ein Abbruch ist hervorgehoben.");
                    }
                    $checked += $due === [] ? 0 : 1;
                }
            }
        }
        self::assertGreaterThan(60, $checked);
    }

    public function testCasePageShowsOneHighlightedButton(): void
    {
        $highlighted = static function (Browser $browser): array {
            \preg_match_all('/<button type="submit" class="[^"]*mu-primary[^"]*"[^>]*>(.*?)<\/button>/s', $browser->html, $found);

            return \array_map(static fn (string $text): string => \trim(\strip_tags($text)), $found[1]);
        };
        $id = $this->apply('Urlaub');
        $this->officer->get('vorgaenge/' . $id);
        self::assertSame(['Visum erteilen'], $highlighted($this->officer));
        $this->b->cases()->act($this->sb, $id, Actor::figure($this->milan), $this->office->id, 'ask', ['question' => 'Wo werden Sie wohnen?']);
        $this->w->run();
        $this->applicant->get('vorgaenge/' . $id);
        self::assertSame(['Rückfrage beantworten'], $highlighted($this->applicant));
    }

    public function testPeriodsMustNotEndBeforeTheyBegin(): void
    {
        $id = $this->apply('Urlaub');
        $this->officer->get('vorgaenge/' . $id);
        $this->officer->submit('Visum erteilen', ['validFrom' => '2027-02-01', 'validUntil' => '2027-01-01']);
        self::assertSame(422, $this->officer->page->status);
        self::assertStringContainsString('„Gültig bis“ darf nicht vor „Gültig ab“ liegen.', \htmlspecialchars_decode($this->officer->html));
        // Ohne die Oberfläche gilt dieselbe Regel.
        try {
            $this->b->cases()->act($this->sb, $id, Actor::figure($this->milan), $this->office->id, 'grant', ['validFrom' => '2027-02-01', 'validUntil' => '2027-01-01']);
            self::fail('Ein Nachweis endet, bevor er beginnt.');
        } catch (\MuLink\Support\UserError | \MuLink\Support\ProtocolError) {
            self::assertSame('submitted', $this->b->cases()->get($this->sb, $id)->status);
        }
        // Ein einzelner Tag ist erlaubt.
        $this->officer->get('vorgaenge/' . $id);
        $this->officer->submit('Visum erteilen', ['validFrom' => '2027-01-10', 'validUntil' => '2027-01-10']);
        self::assertSame(200, $this->officer->page->status, $this->officer->html);
    }

    public function testCheckNamesTheDayFromWhichACredentialIsValid(): void
    {
        $id = $this->apply('Urlaub');
        $this->b->cases()->act($this->sb, $id, Actor::figure($this->milan), $this->office->id, 'grant', ['validFrom' => '2099-03-01', 'validUntil' => '2099-03-31']);
        $this->w->run();
        $code = $this->b->credentials()->get($this->sb, $this->b->credentials()->list($this->sb, 'issued')[0]['id'])['jws'];
        $this->officer->get('nachweise/pruefen');
        $this->officer->submit('Prüfen', ['code' => $code]);
        self::assertStringContainsString('Echt und gültig ab 01.03.2099, heute noch nicht.', $this->officer->html);
        self::assertStringNotContainsString('ab 2099-03-01', $this->officer->html);
    }

    public function testCredentialShowsTheLastValidDayAndALinkForEveryState(): void
    {
        $id = $this->apply('Urlaub');
        $this->b->cases()->act($this->sb, $id, Actor::figure($this->milan), $this->office->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-06-30']);
        $this->w->run();
        $this->applicant->get('nachweise');
        self::assertStringContainsString('30.06.2030', $this->applicant->html);
        self::assertStringNotContainsString('01.07.2030', $this->applicant->html);

        $this->applicant->follow('#^nachweise/[0-9a-f-]{36}\?von=#');
        self::assertSame(1, \preg_match('#https://[^<\s"]+nachweise/pruefen\?code=[^<\s"]+#', $this->applicant->html, $link), $this->applicant->html);
        $url = \htmlspecialchars_decode($link[0]);
        // Der Link öffnet das Ergebnis, auch ohne Anmeldung.
        $guest = new Browser($this->a, $this->na, new TestSession(null));
        $guest->open(\explode('/seite/', $url, 2)[1]);
        self::assertStringContainsString('Echt', $guest->html);
        // Andere Staaten nehmen ihn samt Vorspann an, den Prüfcode auch mit Umbrüchen.
        \parse_str((string)\parse_url($url, \PHP_URL_QUERY), $query);
        foreach (["Hier ist mein Visum: {$url} Viele Grüße", 'Prüfcode: ' . \chunk_split($query['code'], 76, "\n")] as $pasted) {
            $this->officer->get('nachweise/pruefen');
            $this->officer->submit('Prüfen', ['code' => $pasted]);
            self::assertStringContainsString('Echt', $this->officer->html, $pasted);
        }
        $this->officer->get('nachweise/pruefen');
        $this->officer->submit('Prüfen', ['code' => 'Das ist kein Nachweis.']);
        self::assertStringNotContainsString('Echt', $this->officer->html);
    }
}
