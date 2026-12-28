<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Identity\Actor;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/**
 * Die Beispiele aus docs/ENTWICKLER.md und docs/ANSCHLIESSEN.md müssen genau so laufen, wie sie dort stehen.
 */
final class GuideTest extends TestCase
{
    public function testTheRequestsForPortalsWork(): void
    {
        $w = new World();
        $node = $w->node('navaria.example');
        $state = $w->state('', 'Navaria', $node);
        $clara = World::figure($node, $state, 'Clara Degen');
        $office = $node->entities()->create($state, 'institution', 'Bürgeramt');
        $token = $node->apps()->create($state, $office, 'Portal', ['credential.issue', 'service.manage'], [], portal: true)['token'];
        $guide = (string)\file_get_contents(\dirname(__DIR__, 2) . '/docs/ANSCHLIESSEN.md');
        $spec = (string)\file_get_contents(\dirname(__DIR__, 2) . '/spec/10-anwendungen.md');
        self::assertSame(4, \preg_match_all('/```http\nPOST (portal\/\w+)\n\n(\{.+?\})\n```/s', $guide, $requests, \PREG_SET_ORDER));
        self::assertSame(1, \preg_match('/```json\n(\{\n  "number": "PA-2027-0104".+?\})\n```/s', $spec, $m));
        $send = function (string $path, string $body) use ($w, $state, $token): array {
            $response = $w->network->send('POST', "https://navaria.example/{$state->handle}/mulink/api?path={$path}", $body, ['Authorization' => 'Bearer ' . $token]);
            self::assertSame(201, $response->status, $response->body);
            self::assertStringNotContainsString('"error"', $response->body);

            return \json_decode($response->body, true);
        };
        self::assertSame('asked', $send($requests[0][1], $requests[0][2])['results'][0]['link']);
        $node->portals()->answer($state, $clara, $node->portals()->ofFigure($clara->id)[0]['id'], true);
        self::assertSame('issued', $send($requests[1][1], $requests[1][2])['results'][0]['change']);
        self::assertSame('none', $send('portal/credentials', '{"credentials":[' . $m[1] . ']}')['results'][0]['change'], 'Kapitel 10 und die Anleitung zeigen denselben Ausweis.');
        self::assertSame('revoked', $send($requests[2][1], $requests[2][2])['results'][0]['status']);
        self::assertSame(['services' => 1], $send($requests[3][1], $requests[3][2]));
    }

    public function testTheModuleFromTheGuideWorks(): void
    {
        $guide = (string)\file_get_contents(\dirname(__DIR__, 2) . '/docs/ENTWICKLER.md');
        \preg_match_all('/^```(json|php)\n(.*?)^```$/ms', $guide, $blocks);
        self::assertSame(['json', 'json', 'json', 'php', 'json'], $blocks[1]);
        [$manifest, $type, $addition, $class, $settings] = $blocks[2];
        $join = static fn (string ...$parts): string => \json_encode(\array_merge(...\array_map(static fn (string $p): array => \json_decode($p, true, 9, JSON_THROW_ON_ERROR), $parts)), JSON_THROW_ON_ERROR);

        foreach ([[$manifest, null], [$join($manifest, $addition), $class], [$join($manifest, $addition, $settings), self::extended($guide, $class)]] as [$json, $php]) {
            $dir = \sys_get_temp_dir() . '/mulink-guide-' . \bin2hex(\random_bytes(6)) . '/tauschring';
            \mkdir($dir . '/types', 0o777, true);
            \mkdir($dir . '/src');
            \file_put_contents($dir . '/module.json', \str_contains((string)$php, 'Example\Wunschring') ? \str_replace('Example\\\\Tauschring', 'Example\\\\Wunschring', $json) : $json);
            \file_put_contents($dir . '/types/example.tauschring.swap.json', $type);
            if ($php !== null) {
                \file_put_contents($dir . '/src/Tauschring.php', $php);
            }
            try {
                $this->swap($dir, $php !== null, \str_contains((string)$php, 'tauschring_wish'));
            } finally {
                foreach (\array_merge(\glob($dir . '/*/*') ?: [], [$dir . '/module.json']) as $file) {
                    \unlink($file);
                }
                \array_map(\rmdir(...), [$dir . '/types', $dir . '/src', $dir, \dirname($dir)]);
            }
        }
    }

    /** Die Klasse mit Prüfung, Tabelle und Formular, wie die Anleitung sie danach ergänzt. Jede Klasse hat dabei einen eigenen Namen, denn PHP lädt sie nur einmal. */
    private static function extended(string $guide, string $class): string
    {
        self::assertGreaterThan(8, \preg_match_all('/^\| ((?:`\w+`(?:, )?)+) \| `(MuLink(?:\\\\\w+)+)` \|$/m', $guide, $rows, \PREG_SET_ORDER));
        $uses = '';
        foreach ($rows as [, $names, $namespace]) {
            foreach (\explode(', ', \str_replace('`', '', $names)) as $name) {
                self::assertTrue(\class_exists("{$namespace}\\{$name}"), "{$namespace}\\{$name}");
                $uses .= \str_contains($class, "use {$namespace}\\{$name};") ? '' : "use {$namespace}\\{$name};\n";
            }
        }
        \preg_match_all('/^```PHP\n(.*?)^```$/ms', $guide, $all);
        $block = static fn (string $part): string => \array_values(\array_filter($all[1], static fn (string $b): bool => \str_contains($b, $part)))[0] ?? self::fail("In der Anleitung fehlt: {$part}");
        $nav = "        \$this->node->ui()->nav('state'";
        self::assertStringContainsString($nav, $class);
        $class = \str_replace([$nav, "use MuLink\\Ui\\Page;\n"], [$block('cases()->guard(') . $block("route('tauschring/wuensche'") . $nav, "use MuLink\\Ui\\Page;\n" . $uses], $class);

        return \str_replace('namespace Example\Tauschring;', 'namespace Example\Wunschring;', \substr(\rtrim($class), 0, -1) . $block('function tables()') . "}\n");
    }

    public function testTheSignatureInTheSpecificationIsRight(): void
    {
        $spec = (string)\file_get_contents(\dirname(__DIR__, 2) . '/spec/10-anwendungen.md');
        self::assertSame(1, \preg_match('/\| Webhook-Geheimnis \| `(.+?)` \|\n\| `X-MuLink-Time` \| `(\d+)` \|\n\| Körper \| `(.+?)` \|\n\| `X-MuLink-Signature` \| `(.+?)` \|/', $spec, $m));
        self::assertSame('sha256=' . \hash_hmac('sha256', $m[2] . '.' . $m[3], $m[1]), $m[4]);
    }

    private function swap(string $dir, bool $hasPage, bool $hasWishes): void
    {
        $w = new World();
        $a = $w->node('navaria.example', [$dir]);
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $a->modules()->setActive($na, 'tauschring', true);
        self::assertSame([], $a->modules()->errors);
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');

        $browser = new Browser($a, $na, new TestSession('konto-clara'));
        $browser->get('vorgaenge/neu');
        self::assertStringContainsString('Tausch', $browser->html);
        $browser->get('vorgaenge/neu/example.tauschring:swap');
        $browser->submit('Absenden', ['party_taker' => $milan->id, 'offer' => 'Zwei Briefmarken', 'wish' => 'Eine Münze']);
        self::assertSame(200, $browser->page->status, $browser->html);
        $id = $browser->page->context->param('id');
        $w->run();
        // Sorben kennt das Modul nicht und kann trotzdem antworten.
        $b->cases()->act($sb, $id, Actor::figure($milan), $milan->id, 'accept');
        $w->run();
        self::assertSame(['done', 'done'], [$a->cases()->get($na, $id)->status, $b->cases()->get($sb, $id)->status]);
        $browser->get('tauschring');
        self::assertSame($hasPage ? 200 : 404, $browser->page->status);
        if ($hasPage) {
            self::assertStringContainsString('Zwei Briefmarken gegen Eine Münze', $browser->html);
        }
        if ($hasWishes) {
            $browser->get('vorgaenge/neu/example.tauschring:swap');
            $browser->submit('Absenden', ['party_taker' => $milan->id, 'offer' => 'Netz', 'wish' => 'Netz']);
            self::assertStringContainsString('Du tauschst eine Sache gegen dieselbe.', $browser->html);
            $a->modules()->saveSettings($na, 'tauschring', ['perFigure' => 1]);
            foreach (['Ein Ruderboot' => 'Dein Wunsch hängt aus.', '' => 'Bitte beschreibe deinen Wunsch', 'Eine Angel' => 'so viele Wünsche ausgehängt'] as $text => $answer) {
                $browser->get('tauschring/wuensche');
                $browser->submit('Aushängen', ['text' => $text]);
                self::assertStringContainsString($answer, $browser->html);
            }
            self::assertSame([$clara->id], \array_column($a->db->all('SELECT figure_id FROM {tauschring_wish}'), 'figure_id'));
        }
        self::assertSame([], $w->errors);
    }
}
