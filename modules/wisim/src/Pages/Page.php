<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Pages\Page as BankPage;
use MuLink\Modules\Extent;
use MuLink\Node;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\WiSim\Depth;
use MuLink\WiSim\Unit;
use MuLink\WiSim\WiSim;

/**
 * Gemeinsame Teile der Wirtschaftsseiten. Rechte, Beträge und Auswahlfelder kommen vom Bankmodul.
 */
abstract class Page extends BankPage
{
    public const ALL = [Overview::class, Nation::class, Market::class, Orders::class, Invoices::class, Companies::class, Stock::class, Production::class, Loans::class, Arrivals::class, Customs::class, Statistics::class, Settings::class];

    protected const BASE = 'wirtschaft';

    protected const MODULE = 'wisim';

    protected const EXTENTS = Extent::EVERY;

    public function __construct(Node $node, protected readonly WiSim $wisim)
    {
        parent::__construct($node, $wisim->bank());
    }

    /** Blendet einen Menüpunkt aus, solange der Staat keinen dieser Bereiche nutzt. @param list<string> $areas @param (callable(Context): bool)|null $else wer ihn trotzdem sieht @return callable(Context): bool */
    protected function whenUsed(array $areas, ?callable $else = null): callable
    {
        return fn (Context $c): bool => \array_intersect($areas, $this->wisim->depth()->areas($c->state)) !== [] || ($else !== null && $else($c));
    }

    protected static function quantity(string $value, string $unit = ''): string
    {
        return CaseForm::number($value) . ($unit === '' ? '' : ' ' . Unit::of($value, $unit));
    }

    /** Zahlen des Kreditgeschäfts einer Bank, null ohne ausgezahlte Kredite. */
    protected function loanBook(Context $c, string $bankId, string $title): ?Block
    {
        $summary = $this->wisim->loans()->summary($c->state, $bankId);
        if ($summary === []) {
            return null;
        }
        $rows = [];
        foreach ($summary as $asset => $s) {
            $money = fn (string $amount): string => $this->money($c, (string)$asset, $amount);
            $rows[] = Block::facts(['Laufende Kredite' => (string)$s['count'], 'Restschuld' => $money($s['outstanding']), 'Davon im Verzug' => $s['late'] === '0' ? $money('0') : Inline::badge($money($s['late']), 'warning'), 'Bisher ausgezahlt' => $money($s['disbursed']), 'Zinsen erhalten' => $money($s['interest']), 'Gebühren erhalten' => $money($s['fees']), 'Erlassen' => $money($s['waived'])]);
        }

        return Block::section($title, $rows);
    }

    /** Hinweis für Bereiche, die der Staat ausgeschaltet hat. */
    protected function areaNotice(Context $c, string $area): ?Block
    {
        if ($this->wisim->depth()->has($c->state, $area)) {
            return null;
        }
        [$title, , $without] = Depth::AREAS[$area];

        return Block::notice("Der Bereich „{$title}“ ist ausgeschaltet. {$without}", 'info', $c->isGameMaster() ? new Button('Einstellungen öffnen', 'wirtschaft/einstellungen') : null);
    }
}
