<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Keeper;
use MuLink\Support\UserError;
use MuLink\WiSim\Depth;

require_once __DIR__ . '/EconomyCase.php';

/** Die Stufe von WiSim und die Einstellung, wer die Konten führt, sagen immer dasselbe. */
final class KeeperLevelTest extends EconomyCase
{
    public function testLevelAndLedgerNeverContradict(): void
    {
        $c = $this->country('Navaria', 'manual', 'TAL');
        $keeper = $c->wisim->bank()->keeper();
        self::assertSame([Keeper::MANUAL, false], [$keeper->mode($c->state), $c->wisim->depth()->has($c->state, 'accounts')]);
        foreach (['accounts', 'stock', 'full'] as $preset) {
            $c->depth($preset);
            self::assertSame([Keeper::BUILTIN, $preset], [$keeper->mode($c->state), Depth::presetOf($c->wisim->depth()->areas($c->state))]);
        }
        $account = $c->account($c->figure('Clara'), '10');

        // Wechselt jemand auf der Seite der Bank, folgt die Stufe.
        $c->ledger(Keeper::MANUAL);
        self::assertNotContains('accounts', $c->wisim->depth()->areas($c->state));
        self::assertContains('stock', $c->wisim->depth()->areas($c->state), 'Das Übrige bleibt.');
        $c->ledger(Keeper::BUILTIN);
        self::assertSame('full', Depth::presetOf($c->wisim->depth()->areas($c->state)));

        // Führt eine App die Konten, kann WiSim sie nicht an sich ziehen.
        $c->ledger(Keeper::APP);
        self::assertNotContains('accounts', $c->wisim->depth()->areas($c->state));
        try {
            $c->depth('accounts');
            self::fail('Die Stufe hätte der App die Konten weggenommen.');
        } catch (UserError $e) {
            self::assertStringContainsString('eigene Bank-App', $e->getMessage());
        }
        $c->depth('manual');
        self::assertSame(Keeper::APP, $keeper->mode($c->state));
        $page = $c->gameMaster();
        self::assertStringContainsString('Bank-App', $page->get('wirtschaft/einstellungen'));
        $c->ledger(Keeper::BUILTIN);
        self::assertAmount('10', $c->balance($account));
    }

    /** Die Automatik läuft weiter, bucht aber kein Geld, solange eine App die Konten führt. */
    public function testAutomationLeavesTheLedgerOfTheAppAlone(): void
    {
        $c = $this->country('Navaria', 'full', 'TAL');
        $brewery = $c->company('Brauerei', $c->figure('Clara'), true);
        $c->account($brewery, '500');
        $c->ledger(Keeper::APP);
        $entries = static fn (): int => (int)$c->node->db->value('SELECT COUNT(*) FROM {bank_entry}');
        $before = $entries();
        $this->w->run(5, 86400);
        self::assertSame($before, $entries());
        self::assertSame([], $this->w->errors);
        foreach (['wirtschaft', 'wirtschaft/unternehmen', 'wirtschaft/kredite', 'wirtschaft/rechnungen', 'bank/konten'] as $page) {
            $browser = $c->browser('Clara');
            $browser->get($page);
            self::assertSame(200, $browser->page->status, $page);
        }
    }
}
