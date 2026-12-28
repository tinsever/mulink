<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;

require_once __DIR__ . '/BankCase.php';

/** Das Bankmodul kommt ohne WiSim aus: im Code und in allem, was jemand zu sehen bekommt. */
final class BankAloneTest extends BankCase
{
    /** Woran jemand erkennt, dass es mehr als eine Bank gibt. */
    private const WORDS = '\bWaren?\b|\bGüter|\bRechnung|\bKredit|\bSteuer|\bZoll|\bZölle|\bProduktion|\bDepots?\b|Börse|Aktie|\bHandel\b(?! und Gewerbe)|\bLager\b|\bHaushalte|Unternehmen gründe|Bestellung|Wertpapier|WiSim|wisim|boerse|trade\.|bank\.loan';

    /** Pfade der Seiten, die nur Betreiber sehen und die jedes mitgelieferte Modul oder jede Vorgangsart nennen dürfen */
    private const EXCEPT = '#^verwaltung/(module|protokoll)#';

    public function testTheCodeKnowsNoOtherModule(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (\str_starts_with($file->getPathname(), __DIR__)) {
                continue;
            }
            \preg_match_all('/MuLink\\\\+(?:WiSim|Boerse)|wisim|boerse|\btrade\.|bank\.loan/i', (string)\file_get_contents($file->getPathname()), $m);
            foreach ($m[0] as $word) {
                $found[] = \basename($file->getPathname()) . ': ' . $word;
            }
        }
        self::assertSame([], $found);
        self::assertSame([], \json_decode((string)\file_get_contents(\dirname(__DIR__) . '/module.json'), true)['needs'] ?? []);
    }

    /** @return array{Country, array<string, Browser>} Ein Staat mit Leben, dazu alle, die seine Seiten öffnen */
    private function living(): array
    {
        $c = $this->country('Navaria', 'builtin', 'NAD');
        $so = $this->country('Sorben', 'builtin', 'SOT');
        $this->connect($c, $so);
        [$clara, $milan] = [$c->figure('Clara'), $so->figure('Milan')];
        $account = $c->account($clara, '100');
        $c->meet($milan, $so->bank());
        foreach (['bankdirektion', 'zentralbank'] as $key) {
            $office = $c->node->modules()->offices($c->state)[$key];
            $c->node->authority()->appoint($c->state, $c->node->authority()->createPosition($c->state, $c->bank(), $office['office'], $office['scopes']), $c->figure('Nora'), \MuLink\Identity\Actor::system());
        }
        $c->module->payments()->transfer($c->state, Country::actor($clara), ['from' => $account->number, 'amount' => '10', 'asset' => $c->asset(), 'to' => $so->account($milan)->number, 'purpose' => 'Gruß', 'bank' => $so->bank()->id, 'payee' => $milan->id]);
        $c->open('bank.account', $clara, ['bank' => [$c->bank()->id]], ['accountKind' => 'current', 'currency' => 'NAD']);
        $this->w->run(3);

        return [$c, [
            'Betreiber' => new Browser($c->node, $c->state, new TestSession('konto-betreiber', true, true)), 'Nora' => $c->browser('Nora'), 'Clara' => $c->browser('Clara'), 'Gast' => new Browser($c->node, $c->state, new TestSession(null)),
        ]];
    }

    /** @param iterable<string, string> $texts @return list<string> */
    private static function traces(iterable $texts): array
    {
        $found = [];
        foreach ($texts as $where => $text) {
            $text = (string)\preg_replace('/\s+/', ' ', $text);
            if (\preg_match('/' . self::WORDS . '/u', $text, $m, \PREG_OFFSET_CAPTURE) === 1) {
                $found[] = "{$where}: " . \mb_strcut($text, \max(0, $m[0][1] - 60), 140);
            }
        }

        return $found;
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'µLink' => ['builtin'];
        yield 'Bank-App' => ['app'];
        yield 'niemand' => ['manual'];
    }

    /**
     * Alle Seiten, Menü, Hilfe, Leistungen, Mitteilungen, Formulare und Einstellungen.
     *
     * @dataProvider modes
     */
    public function testNoPageMentionsTradeOrIndustry(string $ledger): void
    {
        [$c, $people] = $this->living();
        if ($ledger !== 'builtin') {
            $c->ledger($ledger);
        }
        $found = [];
        foreach ($people as $who => $browser) {
            $browser->crawl("{$ledger}, {$who}");
            foreach (['hilfe', 'hilfe/spieler', 'hilfe/betreiber', 'leistungen', 'vorgaenge/neu', 'mitteilungen'] as $page) {
                $browser->get($page);
                $browser->visited[$page] ??= \html_entity_decode(\strip_tags(\str_replace('<', ' <', $browser->html)));
            }
            $texts = \array_filter($browser->visited, static fn (string $page): bool => \preg_match(self::EXCEPT, $page) !== 1, \ARRAY_FILTER_USE_KEY);
            \array_push($found, ...\array_map(static fn (string $trace): string => "{$who}, {$trace}", self::traces($texts)));
        }
        self::assertSame([], $found);
        self::assertSame([], \array_map(static fn (\Throwable $e): string => $e->getMessage(), $this->w->errors));
    }

    /** Was Seiten nicht zeigen oder Programme lesen: Befugnisse, Ämter, Behördenaufbau, Profil, Themen, Schnittstelle. */
    public function testNothingBehindThePagesDoesEither(): void
    {
        [$c] = $this->living();
        $node = $c->node;
        $text = static fn (mixed $value): string => (string)\json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $call = $c->app($c->bank(), ['*']);
        $openapi = $call('GET', 'openapi', null);
        self::assertArrayHasKey('/bank/transfers', $openapi['paths']);
        $builder = $c->gameMaster();
        $sizes = [];
        foreach (['klein', 'mittel', 'gross'] as $size) {
            $sizes["Aufbau {$size}"] = \strip_tags(\str_replace('<', ' <', $builder->get('behoerden/aufbauen', ['groesse' => $size])));
            self::assertStringContainsString('Zentralbank', $sizes["Aufbau {$size}"]);
        }
        self::assertSame(['bankdirektion', 'zentralbank', 'staatskasse'], \array_keys($node->modules()->offices($c->state)));
        self::assertSame([], self::traces($sizes + [
            'Befugnisse' => $text($node->authority()->scopes($c->state)),
            'Ämter' => $text([$node->modules()->offices($c->state), $node->authority()->templates($c->state, 'institution'), $node->authority()->templates($c->state, 'company')]),
            'Profil' => (string)\base64_decode(\strtr(\explode('.', $node->states()->profileJws($c->state))[1], '-_', '+/')),
            'Schnittstelle' => $text($openapi),
            'Bank' => $text($call('GET', 'bank', null)),
        ]));
        // Die Vorgangsarten selbst sind Teil des Standards und in jedem Staat gleich. Nur ihre Anzeige lässt weg, was es hier nicht gibt.
        self::assertStringContainsString('"invoice"', $text($call('GET', 'definitions/payment.transfer', null)));

        // Die ersten Schritte nennen das Konto, sonst nichts aus der Wirtschaft.
        $browser = $c->browser('Clara');
        $browser->get('');
        self::assertSame(['bank-account'], \array_values(\array_filter(\array_column($node->ui()->steps($browser->page->context, $browser->page->context->figure()), 'id'), static fn (string $id): bool => \preg_match('/^(bank|wisim|boerse)/', $id) === 1)));
    }
}
