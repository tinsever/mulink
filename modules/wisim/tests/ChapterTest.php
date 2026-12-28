<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\Definition;
use MuLink\Cases\Fields;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\WiSim\Goods;
use MuLink\WiSim\Invoices;
use MuLink\WiSim\LoanPlan;
use MuLink\WiSim\Trade;

require_once __DIR__ . '/EconomyCase.php';

/** Die Beispiele in spec/08-wirtschaft.md passen zu den Vorgangsarten, den Rechenregeln und den Ereignissen des Moduls. */
final class ChapterTest extends EconomyCase
{
    private const SPEC = __DIR__ . '/../../../spec/';

    private static function chapter(): string
    {
        return (string)\file_get_contents(self::SPEC . '08-wirtschaft.md');
    }

    /** @return array<string, array<string, mixed>> Daten je `Vorgangsart/Aktion` oder Thema */
    private static function examples(): array
    {
        \preg_match_all('/^```json\n(.+?)^```$/ms', self::chapter(), $matches);
        $examples = [];
        foreach ($matches[1] as $json) {
            $block = Codec::object($json);
            $key = $block['topic'] ?? $block['type'] . '/' . $block['action'];
            self::assertArrayNotHasKey($key, $examples);
            $examples[$key] = $block['data'];
        }

        return $examples;
    }

    public function testExamplesFitTheCaseTypes(): void
    {
        $checked = 0;
        foreach (self::examples() as $key => $data) {
            if (!\str_contains($key, '/')) {
                continue;
            }
            [$type, $action] = \explode('/', $key);
            $definition = Definition::from(Codec::object((string)\file_get_contents(self::SPEC . "types/{$type}.json")));
            $fields = $definition->action($action)['fields'] ?? null;
            self::assertIsArray($fields, $key);
            self::assertEqualsCanonicalizing(\array_keys($data), \array_keys(Fields::check($fields, $data)), $key);
            $checked++;
        }
        self::assertSame(9, $checked);
    }

    public function testSumsAndPlansInTheExamplesAreRight(): void
    {
        $this->country('Navaria', 'manual');
        $all = self::examples();
        $order = $all['trade.order/open'];
        self::assertSame($order['netTotal'], Trade::total($order['items'], $order['decimals']));

        $invoice = $all['trade.invoice/open'];
        foreach ($invoice['items'] as $item) {
            self::assertSame($item['net']['amount'], Num::fixed(Trade::net($item, $invoice['decimals']), $invoice['decimals']));
        }
        $sums = Invoices::sums($invoice['items'], $invoice['decimals']);
        foreach (['netTotal', 'taxes', 'taxTotal', 'total'] as $field) {
            self::assertEquals($invoice[$field], $sums[$field], $field);
        }
        self::assertSame($invoice['total'], $all['payment.transfer/open']['amount']);

        $offer = $all['bank.loan/offer'];
        $terms = ['rate' => $offer['annualRate'], 'interval' => $offer['interval'], 'repayment' => $offer['repayment'], 'firstDue' => $offer['firstDue'], 'installments' => $offer['installments'], 'decimals' => $offer['decimals'], 'extra' => $offer['extraEffect']];
        self::assertSame($offer['schedule'], LoanPlan::schedule($terms, Num::of($offer['principal']['amount'])));
        self::assertSame($offer['totalInterest'], Money::of(Money::asset($offer['principal']), Num::sum(\array_column($offer['schedule'], 'interest')), $offer['decimals']));

        $record = $all['bank.loan/recordPayment'];
        $plan = LoanPlan::of([['action' => 'offer', 'data' => $offer]]);
        self::assertNotNull($plan);
        $parts = $plan->allocate($record['received']['amount'], $record['receivedOn']);
        self::assertNotNull($parts);
        self::assertSame(
            [$record['feePart'], $record['interestPart'], $record['principalPart'], $record['outstanding']['amount'], $record['schedule']],
            [Num::fixed($parts['fee'], 2), Num::fixed($parts['interest'], 2), Num::fixed($parts['principal'], 2), Num::fixed($parts['outstanding'], 2), $parts['schedule']]
        );
        self::assertSame('296.49', Num::fixed($parts['extra'], 2));
    }

    public function testEventsHaveTheDescribedForm(): void
    {
        $c = $this->country('Sorben', 'full', 'SOK');
        $other = $this->country('Navaria', 'accounts', 'NVK');
        $this->connect($c, $other);
        $milan = $c->figure('Milan');
        $brewery = $c->company('Brauerei Neustadt', $milan, true);
        $beer = $c->wisim->goods()->create($c->state, 'Bier', 'Kiste', 'beverages');
        $c->wisim->stock()->move($c->state, 'anfang', $brewery->id, $beer, '1200', ['text' => 'Anfangsbestand']);
        $c->wisim->market()->save($c->state, $brewery->id, $beer, ['price' => '2.4', 'asset' => $c->asset(), 'export' => true, 'active' => true, 'description' => 'Hell', 'minQuantity' => '10', 'available' => '500', 'deliveryDays' => 3]);
        $c->wisim->currencies()->learn($c->state, $other->asset());
        $c->wisim->currencies()->configurePair($c->state, $c->asset(), $other->asset(), 'fixed');
        $c->wisim->currencies()->setRate($c->state, $c->asset(), $other->asset(), '0.5', 'central_bank');
        $c->wisim->customs()->sanction($c->state, Actor::system(), ['kind' => 'state', 'id' => $other->id, 'category' => 'weapons', 'reason' => 'Vertragsbruch', 'until' => $this->w->clock->now() + 86400 * 90]);
        $this->w->run(10, 86400);

        foreach (self::examples() as $topic => $example) {
            if (\str_contains($topic, '/')) {
                continue;
            }
            $events = \array_filter(\iterator_to_array($c->node->events()->each($c->state, ['topic' => $topic, 'own' => true], 50), false), static fn (array $e): bool => ($e['data']['offers'] ?? $e['data']['rates'] ?? [1]) !== []);
            self::assertNotSame([], $events, $topic);
            self::assertSame(self::shape($example), self::shape(\reset($events)['data']), $topic);
        }
        self::assertSame([], $this->w->errors);
    }

    /** Pfade und Typen aller Angaben, bei Listen nur vom ersten Eintrag. @return array<string, string> */
    private static function shape(mixed $value, string $path = ''): array
    {
        if (!\is_array($value)) {
            return [$path => \get_debug_type($value)];
        }
        $shape = [];
        foreach (\array_is_list($value) ? \array_slice($value, 0, 1) : $value as $key => $item) {
            $shape += self::shape($item, "{$path}/{$key}");
        }
        \ksort($shape);

        return $shape;
    }

    public function testCategoriesAndErrorsAreTheOnesInUse(): void
    {
        $this->country('Navaria', 'manual');
        \preg_match('/### 9\.1.+?(?=^### 9\.2)/ms', self::chapter(), $section);
        \preg_match_all('/^\| `([a-z-]+)` \| (.+?) \|$/m', $section[0], $rows);
        self::assertSame(Goods::CATEGORIES, \array_combine($rows[1], $rows[2]));

        \preg_match('/^## 12\..+?(?=^## 13)/ms', self::chapter(), $section);
        \preg_match_all('/^\| `([a-z_]+)` \|/m', $section[0], $rows);
        $source = \implode('', \array_map('file_get_contents', \glob(\dirname(__DIR__, 2) . '/{bank,wisim}/src/*.php', \GLOB_BRACE) ?: []));
        \preg_match_all("/new ProtocolError\\('([a-z_]+)'/", $source, $used);
        self::assertSame([], \array_diff($rows[1], $used[1]), 'Beschriebene Fehler, die nie vorkommen');
        self::assertSame([], \array_diff(\array_unique($used[1]), $rows[1], ['not_found', 'not_allowed']), 'Fehler ohne Beschreibung');
    }
}
