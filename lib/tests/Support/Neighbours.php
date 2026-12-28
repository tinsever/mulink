<?php

declare(strict_types=1);

namespace MuLink\Tests\Support;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;

/**
 * Zwei verbundene Staaten, in denen von allem etwas vorkommt: Vorgänge jeder Art, Post, Nachrichten, Nachweise, Register, Leistungen,
 * Regeln, Anwendungen und auf Wunsch alle Module. In Navaria lebt Clara, Otto führt dort das Bürgeramt und den Staat. In Sorben
 * macht Milan beides.
 */
final class Neighbours
{
    public readonly World $w;

    public readonly Node $a;

    public readonly Node $b;

    public readonly State $na;

    public readonly State $sb;

    public readonly Entity $clara;

    public readonly Entity $otto;

    public readonly Entity $milan;

    public readonly Entity $office;

    public readonly Entity $abroad;

    /** @var array<string, CaseFile> Vorgangsart → laufender Vorgang in Navaria */
    public array $cases = [];

    /** @param list<string> $modules Module, die Navaria einschaltet */
    public function __construct(array $modules = [], bool $installed = true)
    {
        $this->w = new World($installed ? [\dirname(__DIR__, 3) . '/modules'] : []);
        $this->a = $this->w->node('navaria.example');
        $this->b = $this->w->node('sorben.example');
        $this->na = $this->w->state('', 'Navaria', $this->a);
        $this->sb = $this->w->state('', 'Sorben', $this->b);
        $this->w->connect($this->a, $this->na, $this->b, $this->sb);
        foreach ($modules as $module) {
            $this->a->modules()->enable($this->na, $module);
            $this->b->modules()->enable($this->sb, $module);
        }
        $this->clara = World::figure($this->a, $this->na, 'Clara');
        $this->otto = World::figure($this->a, $this->na, 'Otto');
        $this->milan = World::figure($this->b, $this->sb, 'Milan');
        foreach ([[$this->a, $this->na, $this->otto], [$this->b, $this->sb, $this->milan]] as [$node, $state, $figure]) {
            $node->authority()->appoint($state, $node->authority()->createPosition($state, $node->entities()->local($state->entityId()), 'Regierung', ['*']), $figure, Actor::system());
        }
        $this->office = World::office($this->a, $this->na, 'Bürgeramt', 'Leitung', $this->otto, ['*']);
        $this->abroad = World::office($this->b, $this->sb, 'Amt für alles', 'Leitung', $this->milan, ['*']);
        $this->w->run();
    }

    /** Legt in jedem Bereich etwas an. */
    public function live(): self
    {
        [$a, $na, $clara, $otto] = [$this->a, $this->na, $this->clara, $this->otto];
        $state = $na->entityId();
        foreach (['citizenship.application', 'identity.application', 'visa.application', 'licence.application', 'application.general'] as $type) {
            $a->offers()->save($na, null, $this->office, $type, '', '');
            $this->b->offers()->save($this->sb, null, $this->abroad, $type, '', '');
        }
        foreach (['clara' => $this->abroad->address, 'milan' => $this->office->address] as $who => $address) {
            ($who === 'clara' ? $a : $this->b)->entities()->resolve($address);
        }
        $a->entities()->resolve($this->milan->address);
        $papers = ['fullName' => 'Clara Degen', 'reason' => 'Ich lebe hier.'];
        $open = function (string $type, Entity $figure, string $party, array $parties, array $data): void {
            $this->cases[$type] = $this->a->cases()->open($this->na, Actor::figure($figure), $type, $party, $parties, $data);
        };
        $open('citizenship.application', $clara, $clara->id, ['authority' => [$this->office->id]], $papers);
        $open('identity.application', $clara, $clara->id, ['authority' => [$this->office->id]], ['fullName' => 'Clara Degen']);
        $open('visa.application', $clara, $clara->id, ['authority' => [$this->abroad->id]], ['purpose' => 'Staatsbesuch', 'arrival' => '2027-01-10']);
        $open('licence.application', $clara, $clara->id, ['authority' => [$this->office->id]], ['subject' => 'Angeln', 'details' => 'Am Nordufer.']);
        $open('document', $otto, $otto->id, ['participant' => [$this->milan->id]], ['name' => 'Entwurf', 'text' => 'Erste Fassung.']);
        $open('document.delivery', $otto, $state, ['recipient' => [$clara->id]], ['kind' => 'decision', 'name' => 'Bescheid 7', 'text' => 'Bitte zahlen Sie.']);
        $open('treaty', $otto, $state, ['party' => [$this->sb->entityId()]], ['name' => 'Seevertrag', 'text' => 'Alle dürfen fischen.']);
        $open('diplomacy.relations', $otto, $state, ['partner' => [$this->sb->entityId()]], ['level' => 'embassy', 'note' => 'Auf gute Nachbarschaft.']);
        // Ein Antrag von außen liegt beim eigenen Amt.
        $foreign = $this->b->cases()->open($this->sb, Actor::figure($this->milan), 'visa.application', $this->milan->id, ['authority' => [$this->office->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-02-01']);
        $this->w->run();
        $this->cases['foreign'] = $a->cases()->get($na, $foreign->id);
        $a->mailbox()->send($na, Actor::figure($clara), $clara, [$a->entities()->find($this->milan->id)], 'Einladung', 'Kommen Sie?');
        $this->b->mailbox()->send($this->sb, Actor::figure($this->milan), $this->milan, [$this->b->entities()->resolve($clara->address)], 'Antwort', 'Gern.');
        $a->events()->publish($na, Actor::figure($otto), $a->entities()->local($state), 'news.article', 'Hafenfest', 'Am Samstag.');
        $a->diplomacy()->declare($na, Actor::figure($otto), $this->sb->id, 'recognized', 'Auf gute Nachbarschaft.');
        $a->credentials()->issue($na, Actor::figure($otto), $this->office, $clara, 'certificate', 'Zeugnis', ['Note' => 'gut']);
        $register = $a->registers()->create($na, 'vereine', 'Vereinsregister');
        $a->registers()->put($na, $register, ['number' => '1', 'title' => 'Ruderclub', 'body' => 'Gegründet 2020.']);
        $a->automations()->save($na, null, 'Anfragen annehmen', 'document.delivery', 'served', $this->office->id, 'acknowledge', [], []);
        $a->apps()->create($na, $this->office, 'Werkzeug', ['visa.application.*', 'mail.send', 'events.publish'], ['case.*', 'news.*'], portal: true);
        $paper = $a->entities()->create($na, 'organization', 'Hafenbote');
        $this->w->network->static['https://zeitung.example/feed'] = self::feed('Fischpreise steigen');
        $a->incomingFeeds()->add($na, $paper, 'https://zeitung.example/feed', 'draft', 1, 'konto-otto');
        $a->mcp()->enable($na, true);
        $this->w->run();
        if ($a->modules()->isActive($na, 'boerse')) {
            $this->trade();
        }

        return $this;
    }

    /** Feed einer Zeitung, der neueste Beitrag zuerst. */
    public static function feed(string ...$titles): Response
    {
        $items = \array_map(static fn (string $title): string => "<item><title>{$title}</title><link>https://zeitung.example/" . \md5($title) . '</link></item>', $titles);

        return new Response(200, '<?xml version="1.0"?><rss version="2.0"><channel><title>Hafenbote</title>' . \implode('', $items) . '</channel></rss>', ['content-type' => 'application/rss+xml']);
    }

    /** Währung, Bank, Firma, Bestellung, Börse mit einem Papier, Flughafen mit einem Flug. Die Klassen lädt erst das Modul. */
    private function trade(): void
    {
        [$a, $na, $clara] = [$this->a, $this->na, $this->clara];
        $wisim = $a->modules()->find('wisim');
        $boerse = $a->modules()->find('boerse');
        $wisim->depth()->change($na, \MuLink\WiSim\Depth::PRESETS['full'][2]);
        $wisim->setUp($na, Actor::system(), ['code' => 'NAD', 'name' => 'Taler', 'decimals' => 2, 'bank' => 'Zentralbank Navaria', 'treasury' => '0', 'households' => '0', 'step' => 'test']);
        $asset = $wisim->currencies()->main($na);
        $account = $wisim->banks()->openAccount($na, $wisim->banks()->central($na)->id, $clara);
        $wisim->currencies()->issue($na, Actor::system(), $asset, $account->number, '1000', 'Startgeld');
        $brewery = $wisim->companies()->found($na, $clara, Actor::figure($clara), 'Brauerei Möwe', ['purpose' => 'Bier', 'bank' => $wisim->banks()->central($na)->id]);
        $venue = $a->entities()->create($na, 'institution', 'Handelsplatz');
        $boerse->venue()->open($na, $venue, $asset);
        $boerse->venue()->configure($na, '0', '', false, true);
        $boerse->securities()->apply($na, Actor::figure($clara), $brewery, ['kind' => 'share', 'symbol' => 'BRAU', 'name' => 'Brauerei Möwe']);
        $this->cases['trade.order'] = $a->cases()->open($na, Actor::system('Test'), 'trade.order', $this->office->id, ['seller' => [$brewery->id]], [
            'items' => [['name' => 'Bier', 'quantity' => '5', 'unit' => 'Kiste']],
        ]);
        $operator = $this->people()['Betreiber'];
        $operator->get('flughafen/verwaltung');
        $operator->submit('Eröffnen', ['entity' => $this->office->id, 'city' => 'Navhafen', 'code' => 'NAV']);
        $time = fn (int $offset): string => $a->clock->iso($a->clock->now() + $offset);
        $this->cases['mulink.flughafen:flight'] = $a->cases()->open($na, Actor::figure($this->otto), 'mulink.flughafen:flight', $this->office->id, ['destination' => [$this->abroad->id]], ['number' => 'NA 101', 'departure' => $time(7200), 'arrival' => $time(10800)]);
        $this->w->run();
    }

    /** Konten, die eine Oberfläche verschieden sehen. @return array<string, Browser> */
    public function people(): array
    {
        return [
            'Betreiber' => new Browser($this->a, $this->na, new TestSession('konto-otto', true, true)), 'Clara' => new Browser($this->a, $this->na, new TestSession('konto-clara')),
            'Neuling' => new Browser($this->a, $this->na, new TestSession('konto-neu')), 'Gast' => new Browser($this->a, $this->na, new TestSession(null)),
        ];
    }
}
