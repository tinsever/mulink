<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Bank\Account;
use MuLink\Bank\Bank;
use MuLink\Bank\Keeper;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Cases\Cases;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Gemeinsamer Aufbau: Staaten mit eigener Instanz, Währung und Bank, ohne weitere Module. */
abstract class BankCase extends TestCase
{
    protected World $w;

    protected function setUp(): void
    {
        $this->w = new World([\dirname(__DIR__)]);
    }

    /** @param string $ledger wer die Konten führt, siehe `Keeper::MODES` @param string $code Kürzel der Währung, leer: noch keine */
    protected function country(string $name, string $ledger = Keeper::BUILTIN, string $code = ''): Country
    {
        $node = $this->w->node(\strtolower($name) . '.example');
        $state = $this->w->state('', $name, $node);
        $node->modules()->enable($state, 'bank');
        $module = $node->modules()->find('bank');
        self::assertInstanceOf(Bank::class, $module, \implode(', ', $node->modules()->errors));
        $country = new Country($node, $state, $module, $this->w);
        if ($ledger !== Keeper::BUILTIN) {
            $country->ledger($ledger);
        }
        if ($code !== '') {
            $module->banks()->setUp($state, Actor::system(), ['code' => $code, 'name' => $code, 'decimals' => 2, 'bank' => "Zentralbank {$name}", 'treasury' => '0', 'step' => 'test']);
        }

        return $country;
    }

    protected function connect(Country $a, Country $b): void
    {
        $this->w->connect($a->node, $a->state, $b->node, $b->state);
        $this->w->run(3, 2); // Abonnements der Themen folgen kurz danach.
    }

    /**
     * Läufe, in denen Meldungen im Protokoll dazugehören, etwa weil ein Eintrag abgelehnt wird.
     *
     * @return list<string> diese Meldungen
     */
    protected function runPast(int $rounds = 4, int $advance = 60): array
    {
        for ($i = 0; $i < $rounds; $i++) {
            $this->w->clock->advance($advance);
            foreach ($this->w->nodes as $node) {
                $node->run();
            }
        }
        $messages = \array_map(static fn (\Throwable $e): string => $e->getMessage(), $this->w->errors);
        $this->w->errors = [];

        return $messages;
    }

    protected static function assertAmount(string $expected, string $actual, string $message = ''): void
    {
        self::assertTrue(Num::of($expected)->isEqualTo(Num::of($actual)), ($message === '' ? '' : $message . ': ') . "erwartet {$expected}, ist {$actual}");
    }

    /** Kontobuch stimmt, nichts ist mehr vorgemerkt, beide Seiten haben dieselbe Akte. */
    protected static function assertSound(Country ...$countries): void
    {
        foreach ($countries as $country) {
            self::assertSame([], $country->module->ledger()->audit($country->state), $country->state->name);
        }
    }

    protected static function assertNoHolds(Country ...$countries): void
    {
        foreach ($countries as $country) {
            self::assertSame([], $country->node->db->all("SELECT id, account, asset, amount FROM {bank_hold} WHERE state_id = ? AND status = 'active'", [$country->state->id]), "Vormerkungen in {$country->state->name}");
        }
    }

    protected static function assertSameCase(string $id, Country $a, Country $b): void
    {
        $left = $a->node->cases()->get($a->state, $id);
        $right = $b->node->cases()->get($b->state, $id);
        self::assertSame($left->headDigest, $right->headDigest);
        self::assertSame($left->record, $right->record);
        self::assertNull($left->pending);
        self::assertNull($right->pending);
    }

    /** Der Protokollführer in einem anderen Staat hat das Eröffnen abgelehnt. */
    protected static function assertRefused(string $reason, Country $country, CaseFile $case): void
    {
        $case = $country->case($case->id);
        self::assertSame('_rejected', $case->status);
        self::assertStringContainsString($reason, (string)$case->value('_error'));
    }

    /** Verrechnungskonten beider Banken sind spiegelgleich. */
    protected static function assertMirrored(Country $a, string $bankA, Country $b, string $bankB, string $asset): void
    {
        $left = $a->module->ledger()->balance($a->state, $a->module->banks()->clearing($a->state, $bankA, $bankB)->number, $asset)['amount'];
        $right = $b->module->ledger()->balance($b->state, $b->module->banks()->clearing($b->state, $bankB, $bankA)->number, $asset)['amount'];
        self::assertAmount('0', (string)Num::of($left)->plus(Num::of($right)), "Verrechnung {$left} und {$right}");
    }
}

/** Ein Staat mit seiner Instanz und Abkürzungen für Tests. */
class Country
{
    public readonly string $id;

    public function __construct(public readonly Node $node, public readonly State $state, public readonly Bank $module, private readonly World $world)
    {
        $this->id = $state->id;
    }

    public function figure(string $name): Entity
    {
        return World::figure($this->node, $this->state, $name);
    }

    public static function actor(Entity $figure): Actor
    {
        return Actor::figure($figure);
    }

    public function browser(string $figure): Browser
    {
        return new Browser($this->node, $this->state, new TestSession('konto-' . \strtolower($figure)));
    }

    public function gameMaster(): Browser
    {
        return new Browser($this->node, $this->state, new TestSession('konto-spielleitung', false, true));
    }

    public function asset(): string
    {
        return $this->module->currencies()->main($this->state);
    }

    public function bank(): Entity
    {
        return $this->module->banks()->central($this->state);
    }

    public function account(Entity $holder, string $money = '0'): Account
    {
        $account = $this->module->ledger()->primary($this->state, $holder->id) ?? $this->module->banks()->openAccount($this->state, $this->bank()->id, $holder);
        if ($money !== '0') {
            $this->module->currencies()->issue($this->state, Actor::system(), $this->asset(), $account->number, $money, 'Startgeld');
        }

        return $account;
    }

    public function balance(Account|string $account, string $asset = ''): string
    {
        return $this->module->ledger()->balance($this->state, $account instanceof Account ? $account->number : $account, $asset ?: $this->asset())['amount'];
    }

    public function available(Account|string $account, string $asset = ''): string
    {
        return (string)$this->module->ledger()->balance($this->state, $account instanceof Account ? $account->number : $account, $asset ?: $this->asset())['available'];
    }

    public function case(string $id): CaseFile
    {
        return $this->node->cases()->get($this->state, $id);
    }

    /** Eröffnet einen Vorgang an den Seiten vorbei. @param array<string, list<string>> $parties @param array<string, mixed> $data @param array<string, mixed> $options */
    public function open(string $type, Entity $party, array $parties, array $data, array $options = []): CaseFile
    {
        return $this->node->cases()->open($this->state, Actor::system('Test'), $type, $party->id, $parties, $data, $options);
    }

    /** @param array<string, mixed> $data */
    public function act(string $case, Entity $party, string $action, array $data = []): CaseFile
    {
        return $this->node->cases()->act($this->state, $case, Actor::system('Test'), $party->id, $action, $data);
    }

    /**
     * Betrag in der eigenen Währung.
     *
     * @return array{amount: string, currency: string, issuer: string}
     */
    public function money(string $amount): array
    {
        return Money::of($this->asset(), $amount);
    }

    /** Ein Staat mit veränderter Software: Seine fachlichen Prüfungen und Buchungen sind abgeschaltet. */
    public function cheats(): void
    {
        foreach (['guards', 'effects', 'preparers'] as $name) {
            (new \ReflectionProperty(Cases::class, $name))->setValue($this->node->cases(), []);
        }
    }

    /** Macht Teilnehmer anderer Staaten hier bekannt, damit Vorgänge sie nennen können. */
    public function meet(Entity ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->node->entities()->resolve($entity->address);
        }
    }

    /** Wechselt, wer die Konten führt. */
    public function ledger(string $mode): void
    {
        $this->module->keeper()->change($this->state, $mode, $mode === Keeper::APP ? 'https://bank.example/' : null);
    }

    /** Eine Anwendung mit Zugang für einen Teilnehmer. @param list<string> $scopes @return callable(string, string, ?array<string, mixed>): array<string, mixed> */
    public function app(Entity $entity, array $scopes): callable
    {
        $token = $this->node->apps()->create($this->state, $entity, 'Werkzeug', $scopes, [])['token'];

        return function (string $method, string $path, ?array $body = null) use ($token): array {
            $response = $this->world->network->send($method, "https://{$this->state->address}/{$this->state->handle}/mulink/api?path={$path}", $body === null ? '' : \json_encode($body, \JSON_THROW_ON_ERROR), ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']);

            return ['status' => $response->status] + (array)\json_decode($response->body, true);
        };
    }

    /** Titel und Text aller Mitteilungen an ein Konto. */
    public function notices(string $account = 'betreiber'): string
    {
        return \implode("\n", \array_map(static fn (array $n): string => "{$n['title']} {$n['body']}", $this->node->db->all('SELECT title, body FROM {notification} WHERE account_id = ? ORDER BY id', [$account])));
    }

    /** @return list<CaseFile> */
    public function cases(string $type): array
    {
        return $this->node->cases()->list($this->state, ['type' => $type], 200);
    }

    public function isDown(bool $down): void
    {
        $this->world->network->down[\strtolower($this->state->name) . '.example'] = $down;
    }
}
