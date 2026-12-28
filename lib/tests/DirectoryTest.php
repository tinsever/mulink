<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Node;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Ein freiwilliges Verzeichnis hilft beim Finden. Verbindungen brauchen es nicht. */
final class DirectoryTest extends TestCase
{
    private World $w;

    private function operator(string $host, string $name): Browser
    {
        $node = $this->w->node($host);

        return new Browser($node, $this->w->state('', $name, $node), new TestSession('betreiber', true, true));
    }

    private function shows(Browser $browser, string ...$texts): void
    {
        $text = \html_entity_decode(\trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $browser->html)))));
        foreach ($texts as $wanted) {
            self::assertStringContainsString($wanted, $text);
        }
    }

    /** Wer einen Link auf irgendeine Seite einfügt, meint den Staat dahinter. */
    public function testLinksToPagesLeadToTheState(): void
    {
        foreach ([
            'https://navaria.example/nachrichten/5' => ['navaria.example/nachrichten/5', 'navaria.example/nachrichten', 'navaria.example'],
            'https://host.example/insel/post?ordner=sent#a' => ['host.example/insel/post', 'host.example/insel', 'host.example'],
            'https://host.example/welt/index.php?r=insel/post&seite=2' => ['host.example/welt/insel/post', 'host.example/welt/insel', 'host.example/welt', 'host.example'],
            'https://host.example/forum/index.php?mulink/~insel/nachrichten/' => ['host.example/forum/insel', 'host.example/forum', 'host.example/insel', 'host.example'],
            'https://host.example/forum/index.php?mulink/nachweise/pruefen/&code=a/~b/' => ['host.example/forum', 'host.example'],
            'https://host.example/~post/post/1' => ['host.example/post', 'host.example'],
            'host.example/insel/post' => ['host.example/insel/post'],
        ] as $input => $expected) {
            self::assertSame($expected, \MuLink\Federation\Address::guesses($input), $input);
        }
    }

    public function testStatesFindEachOtherThroughADirectoryAnyoneCanRun(): void
    {
        $this->w = new World();
        $cape = $this->operator('nordkap.example', 'Nordkap');
        $a = $this->operator('navaria.example', 'Navaria');
        $b = $this->operator('sorben.example', 'Sorben');
        $url = $this->w->nodes[0]->config->urls->endpoint('directory', $this->w->nodes[0]->states()->default());

        // Ohne Zutun gibt es kein Verzeichnis.
        self::assertSame(404, $this->w->nodes[0]->directory()->handle(new Request('GET', '/'))->status);
        $a->get('verwaltung/verzeichnis');
        $a->submit('Hinzufügen', ['url' => $url]);
        self::assertSame(422, $a->page?->status);

        $cape->get('verwaltung/verzeichnis');
        $cape->submit('Speichern', ['enabled' => '1', 'title' => 'Verzeichnis der Nordstaaten', 'open' => '']);
        $this->shows($cape, 'Gespeichert.', 'Adresse deines Verzeichnisses');

        // Navaria trägt sich ein, der Betreiber gibt den Eintrag frei.
        $a->get('verwaltung/verzeichnis');
        $a->submit('Hinzufügen', ['url' => $url]);
        $this->shows($a, 'Dieses Verzeichnis ist leer.');
        $a->submit('Eigenen Staat eintragen');
        $this->shows($a, 'wartet auf Freigabe', 'Dieses Verzeichnis ist leer.');
        $cape->get('verwaltung/verzeichnis');
        $this->shows($cape, 'Navaria', 'Wartet');
        $cape->submit('Zeigen');
        $this->shows($cape, 'Sichtbar');

        // Sorben findet Navaria dort und verbindet sich direkt.
        $b->get('verwaltung/verzeichnis');
        $b->submit('Hinzufügen', ['url' => $url]);
        $this->shows($b, 'Navaria', 'navaria.example');
        $b->follow('#^verwaltung/partner\?adresse=navaria#');
        $this->w->network->down['nordkap.example'] = true;
        $b->submit('Verbindung anfragen');
        $this->shows($b, 'Die Anfrage ist unterwegs');
        $a->get('verwaltung/partner/' . $this->w->nodes[2]->states()->default()->id);
        $a->submit('Annehmen');
        $this->shows($a, 'Die Verbindung steht');
        $b->get('verwaltung/verzeichnis', ['quelle' => $url]);
        $this->shows($b, 'nicht erreichbar');
        $this->w->network->down = [];

        // Verborgenes bleibt verborgen, auch nach einer neuen Eintragung.
        $cape->submit('Verbergen');
        $a->get('verwaltung/verzeichnis');
        $a->submit('Eigenen Staat eintragen');
        $this->shows($a, 'wartet auf Freigabe');
        self::assertSame([], $this->w->nodes[0]->directory()->list('listed'));
    }

    public function testADirectoryChecksForItselfAndForgetsLostStates(): void
    {
        $this->w = new World();
        $directory = $this->w->node('nordkap.example');
        $directory->settings->set('', 'directory_enabled', true);
        $a = $this->w->node('navaria.example');
        $sa = $this->w->state('', 'Navaria', $a);
        $enter = static fn (array $data): array => [($r = $directory->directory()->handle(new Request('POST', '/', body: (string)\json_encode($data), headers: ['content-type' => 'application/json'], clientIp: '192.0.2.7')))->status, \json_decode($r->body, true)];

        // Angaben neben der Adresse glaubt das Verzeichnis nicht.
        self::assertSame([200, ['status' => 'listed']], $enter(['address' => 'navaria.example', 'name' => 'Großreich', 'id' => 'mn_falsch']));
        self::assertSame([[$sa->id, 'Navaria']], $this->names($directory));
        self::assertGreaterThanOrEqual(400, $enter(['address' => 'gibt-es-nicht.example'])[0]);
        self::assertGreaterThanOrEqual(400, $enter(['address' => ['navaria.example']])[0]);
        for ($i = 0; $i < 10; $i++) {
            $last = $enter(['address' => 'navaria.example']);
        }
        self::assertSame('rate_limited', $last[1]['error']['code'] ?? null);

        // Unter der Adresse antwortet inzwischen ein anderer Staat.
        $new = $this->newOwner('navaria.example');
        $this->w->clock->advance(8 * 86400);
        $directory->directory()->refresh();
        // Der neue Besitzer steht nicht von selbst im Verzeichnis. Er meldet sich an wie jeder andere.
        self::assertSame([[$sa->id, 'Navaria']], $this->names($directory));
        $this->w->clock->advance(60 * 86400);
        $directory->directory()->refresh();
        self::assertSame([], $this->names($directory));
        $this->w->clock->advance(3601);
        self::assertSame([200, ['status' => 'listed']], $enter(['address' => 'navaria.example']));
        self::assertSame([[$new->id, 'Neuland']], $this->names($directory));

        // Kurze Ausfälle schaden nicht, lange schon.
        $this->w->network->down['navaria.example'] = true;
        $this->w->clock->advance(20 * 86400);
        $directory->directory()->refresh();
        self::assertCount(1, $this->names($directory));
        $this->w->clock->advance(50 * 86400);
        $directory->directory()->refresh();
        self::assertSame([], $this->names($directory));
    }

    private function newOwner(string $host): State
    {
        return $this->w->state($host, 'Neuland');
    }

    /** @return list<array{string, string}> */
    private function names(Node $directory): array
    {
        $states = \json_decode($directory->directory()->handle(new Request('GET', '/'))->body, true)['states'];

        return \array_map(static fn (array $s): array => [$s['id'], $s['name']], $states);
    }
}
