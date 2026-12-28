<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Identity\Actor;

require_once __DIR__ . '/EconomyCase.php';

/** Konto und Firma stehen nur dann unter den ersten Schritten, wenn der Staat sie anbietet. */
final class FirstStepsTest extends EconomyCase
{
    /** @return array<string, bool> */
    private static function steps(Country $c, string $name): array
    {
        $browser = $c->browser($name);
        $browser->get('figuren/erste-schritte');

        return \array_filter(\array_column($c->node->ui()->steps($browser->page->context, $browser->page->context->figure()), 'done', 'id'), static fn (string $id): bool => \in_array($id, ['bank-account', 'wisim-company'], true), \ARRAY_FILTER_USE_KEY);
    }

    public function testAccountAndCompanyAreCheckedOff(): void
    {
        $c = $this->country('Navaria', 'accounts', 'TAL');
        $c->figure('Clara');
        self::assertSame(['bank-account' => false, 'wisim-company' => false], self::steps($c, 'Clara'));
        $browser = $c->browser('Clara');
        $browser->get('');
        $browser->follow('#^bank/konten/neu$#');
        $browser->submit('Konto eröffnen');
        self::assertSame(['bank-account' => true, 'wisim-company' => false], self::steps($c, 'Clara'));
        $browser->get('');
        $browser->follow('#^wirtschaft/unternehmen/neu$#');
        $browser->submit('Gründen', ['name' => 'Werft Clara', 'purpose' => 'Boote bauen']);
        self::assertSame(['bank-account' => true, 'wisim-company' => true], self::steps($c, 'Clara'));
    }

    public function testNoAccountWithoutABankThatOpensOne(): void
    {
        $manual = $this->country('Sorben', 'manual');
        $manual->figure('Milan');
        self::assertSame(['wisim-company' => false], self::steps($manual, 'Milan'), 'Ohne Konten im Staat gibt es nur die Firma.');

        $c = $this->country('Navaria', 'accounts', 'TAL');
        $clara = $c->figure('Clara');
        $bank = $c->wisim->banks()->central($c->state);
        $c->wisim->banks()->configure($c->state, $bank->id, ['autoApprove' => false], true);
        self::assertSame(['wisim-company' => false], self::steps($c, 'Clara'), 'Die Bank prüft, aber dort sitzt niemand.');
        $nora = $c->figure('Nora');
        $c->node->authority()->appoint($c->state, $c->node->authority()->createPosition($c->state, $bank, 'Kontoführung', ['bank.account.*']), $nora, Actor::system());
        self::assertSame(['bank-account' => false, 'wisim-company' => false], self::steps($c, 'Clara'));
        $c->node->cases()->open($c->state, Actor::figure($clara), 'bank.account', $clara->id, ['bank' => [$bank->id]], ['accountKind' => 'current', 'currency' => 'TAL']);
        self::assertTrue(self::steps($c, 'Clara')['bank-account'], 'Der Antrag läuft.');

        $c->node->modules()->setActive($c->state, 'wisim', false);
        self::assertSame(['bank-account' => true], self::steps($c, 'Clara'), 'Die Bank bleibt ohne WiSim.');
        $c->node->modules()->setActive($c->state, 'bank', false);
        self::assertSame([], self::steps($c, 'Clara'));
    }
}
