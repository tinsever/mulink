<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Identity\Actor;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;

/** Zwei Figuren desselben Kontos. Nach außen darf nichts die eine mit der anderen verbinden. */
final class HiddenIdentityTest extends AttackCase
{
    /** Packt JWS und JSON aus, bis nur noch Text übrig ist. */
    private static function plain(string $text, int $depth = 0): string
    {
        if ($depth > 6) {
            return $text;
        }

        return $text . (string)\preg_replace_callback('/[A-Za-z0-9_-]{40,}/', static fn (array $m): string => ' ' . self::plain((string)\base64_decode(\strtr($m[0], '-_', '+/')), $depth + 1), $text);
    }

    public function testNothingLinksTwoFiguresOfAnAccount(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara', 'konto-geheim4711');
        $viktor = World::figure($a, $na, 'Viktor', 'konto-geheim4711');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $milan, ['*']);
        $foreignOffice = $a->entities()->resolve($office->address);
        $browser = new Browser($a, $na, new TestSession('konto-geheim4711'));
        $w->network->log = [];
        $w->network->recorded = [];
        foreach ([$clara, $viktor] as $figure) {
            $browser->post('figur-wechseln', ['figure' => $figure->id, 'back' => '']);
            $browser->get('post/neu', ['an' => $milan->address]);
            $browser->submit('Absenden', ['subject' => 'Gruß', 'text' => 'Guten Tag']);
            $a->cases()->open($na, Actor::figure($figure, 'konto-geheim4711'), 'visa.application', $figure->id, ['authority' => [$foreignOffice->id]], ['purpose' => 'Reise', 'arrival' => '2031-01-10']);
        }
        $w->run();
        // Alles, was Navaria verlassen hat, dazu alle öffentlichen Endpunkte.
        $outgoing = [];
        foreach ($w->network->log as [$method, $url, $body]) {
            if (!\str_contains($url, 'navaria.example')) {
                $outgoing[] = self::plain($url . ' ' . $body);
            }
        }
        self::assertNotEmpty($outgoing);
        foreach (['entity', 'entities', 'profile'] as $endpoint) {
            foreach (['', '&id=' . $clara->id, '&id=' . $viktor->id, '&address=' . $viktor->address] as $query) {
                $outgoing["{$endpoint}{$query}"] = self::plain($w->network->send('GET', "https://navaria.example/navaria/mulink/{$endpoint}?x=1{$query}")->body);
            }
        }
        foreach ($outgoing as $where => $text) {
            self::assertStringNotContainsString('geheim4711', $text, (string)$where);
            // Nur die Liste aller Teilnehmer darf beide nennen.
            if (!\str_starts_with((string)$where, 'entities')) {
                self::assertFalse(\str_contains($text, 'Clara') && \str_contains($text, 'Viktor'), "{$where}: " . \substr($text, 0, 600));
            }
        }
        // Und was eine Mitspielerin im selben Staat sieht.
        World::figure($a, $na, 'Nora', 'konto-nora');
        $nora = new Browser($a, $na, new TestSession('konto-nora'));
        foreach (['adressbuch/' . $clara->id, 'adressbuch/' . $viktor->id, 'figuren/' . $viktor->id] as $page) {
            $html = $nora->get($page);
            self::assertStringNotContainsString('geheim4711', $html);
            self::assertFalse(\str_contains($html, 'Clara') && \str_contains($html, 'Viktor'), $page);
        }
    }

    /** Wer sein Konto löscht, dessen Figuren ruhen alle in derselben Sekunde. */
    public function testIdsRevealNoOrder(): void
    {
        [, $a, $na] = $this->two();
        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $ids[] = \explode('.', World::figure($a, $na, 'Figur ' . $i, 'konto-x')->id)[1];
        }
        $sorted = $ids;
        \sort($sorted);
        self::assertNotSame($sorted, $ids, 'Kennungen steigen nicht mit der Zeit.');
        self::assertCount(12, \array_unique(\array_map(static fn (string $id): string => \substr($id, 0, 4), $ids)));
    }
}
