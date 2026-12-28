<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use MuLink\Tests\Support\WrongTypes;
use PHPUnit\Framework\TestCase;

/** Hilfen für die Angriffe: Der Angreifer besitzt die Schlüssel seines eigenen Staates und unterschreibt, was er will. */
abstract class AttackCase extends TestCase
{
    use WrongTypes;

    /** @return array{World, Node, State, Node, State} */
    protected function two(): array
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);

        return [$w, $a, $na, $b, $sb];
    }

    /** @return array{World, Node, State, Node, State, Node, State} */
    protected function three(): array
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $c = $w->node('delmara.example');
        $dc = $w->state('', 'Delmara', $c);
        $w->connect($a, $na, $c, $dc);
        $w->connect($b, $sb, $c, $dc);

        return [$w, $a, $na, $b, $sb, $c, $dc];
    }

    /** @param array<string, mixed> $body */
    protected static function message(Node $node, State $sender, string $to, string $type, array $body, array $more = []): string
    {
        return $node->states()->sign($sender, Jws::MESSAGE, $more + [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'type' => $type, 'from' => $sender->id, 'to' => $to, 'time' => $node->clock->iso(), 'expires' => $node->clock->iso($node->clock->now() + 600), 'body' => $body === [] ? new \stdClass() : $body,
        ]);
    }

    /** @return array<string, mixed> */
    protected static function receipt(Response $r): array
    {
        $body = \json_decode($r->body, true);

        return isset($body['receipt']) ? Jws::parse($body['receipt'], Jws::RECEIPT)->payload : (array)$body;
    }

    /** @param array<string, mixed> $more @return array<string, mixed> */
    protected static function step(Node $node, State $author, array $more): array
    {
        return $more + ['mulink' => '1.0', 'case' => Codec::uuid(), 'step' => Codec::uuid(), 'version' => 1, 'author' => $author->id, 'actor' => ['name' => 'Angreifer'], 'time' => $node->clock->iso(), 'base' => null, 'data' => new \stdClass()];
    }

    /**
     * Der Staat `$bad` beantwortet Nachrichten ab jetzt selbst. `$answer` bekommt Typ und Umschlag und liefert Status,
     * Ergebnis und Fehler oder null für das gewöhnliche Verhalten.
     *
     * @param callable(string, array<string, mixed>): ?array{0: string, 1: mixed, 2?: mixed} $answer
     */
    protected static function answers(World $w, Node $node, State $bad, callable $answer): void
    {
        $w->network->services[$node->config->urls->endpoint('inbox', $bad)] = static function (string $body) use ($node, $bad, $answer): Response {
            $compact = \json_decode($body, true)['message'];
            $jws = Jws::parse($compact, Jws::MESSAGE);
            $own = $answer($jws->payload['type'], $jws->payload);

            return $own === null ? $node->messenger()->accept($bad, $compact) : Response::json(['receipt' => $node->states()->sign($bad, Jws::RECEIPT, [
                'mulink' => '1.0', 'message' => $jws->payload['id'], 'digest' => $jws->digest(), 'from' => $bad->id, 'to' => $jws->payload['from'], 'time' => $node->clock->iso(), 'status' => $own[0], 'result' => $own[1],
            ] + (isset($own[2]) ? ['error' => $own[2]] : []))]);
        };
    }

    /** Eine Kennung, die sich aus einer Nummer ergibt. */
    protected static function uuid(int $n): string
    {
        return \sprintf('%08x-0000-4000-8000-%012x', $n, $n);
    }

    protected static function visitor(Node $node, State $state, ?string $account, bool $operator = false): Browser
    {
        return new Browser($node, $state, new TestSession($account, $operator, $operator));
    }

    /**
     * Anfrage einer angeschlossenen Anwendung.
     *
     * @param array<string, mixed>|null $body
     * @return array{int, array<string, mixed>}
     */
    protected static function call(Node $node, State $state, string $token, string $path, ?array $body = null): array
    {
        $r = $node->endpoint()->handle($state, 'api', new Request($body === null ? 'GET' : 'POST', '/', ['path' => $path], [], $body === null ? '' : Codec::json($body), ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'], '192.0.2.7'));

        return [$r->status, (array)\json_decode($r->body, true)];
    }
}
