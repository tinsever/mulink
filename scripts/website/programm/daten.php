<?php

// Beispielwelt für die Programmbilder der Website: zwei erfundene Staaten mit sechs Wochen Spielbetrieb.
// Aufruf über bilder.mjs: php daten.php <Kopie des Projekts> <Datenordner Navaria> <Datenordner Brauland> <Kennwort> <Kopfbild>
declare(strict_types=1);

[, $root, $dirA, $dirB, $password, $bannerFile] = $argv;
require $root . '/app/src/bootstrap.php';

use MuLink\Http\Client;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Standalone\App;
use MuLink\Standalone\Paths;
use MuLink\Standalone\Setup\Installer;
use MuLink\Standalone\Ui\Color;
use MuLink\Support\Clock;
use MuLink\Support\ProtocolError;

const DAYS = 42;
// Beide Staaten laufen in diesem Prozess und erreichen sich ohne Netz.
$net = new class () implements Client {
    /** @var array<string, \MuLink\Node> */
    public array $hosts = [];

    public function send(string $method, string $url, string $body = '', array $headers = [], int $maxBytes = 1048576): Response
    {
        $parts = parse_url($url);
        $node = $this->hosts[$parts['host'] ?? ''] ?? throw new ProtocolError('unavailable', 'Nicht erreichbar.');
        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);
        if ($path === '/.well-known/mulink.json') {
            return $node->endpoint()->wellKnown();
        }
        $response = $node->endpoint()->handle($node->states()->default(), (string)($query['x'] ?? ''), new Request($method, $path, $query, [], $body, array_change_key_case($headers), '192.0.2.1'));

        return $response->file === null ? $response : new Response($response->status, (string)stream_get_contents($response->file, null, 0), $response->headers);
    }
};
$clock = new Clock(-DAYS * 86400);
// Eingerichtet wird mit derselben Uhr. Sonst lägen die Schlüssel in der Zukunft.
$found = static function (string $dir, string $url, string $name, string $handle, string $text, string $operator, array $modules) use ($clock, $net, $password): App {
    $installer = new Installer(Paths::detect($dir));
    $installer->prepare($url, Installer::sqlite(), ['allow_insecure' => true]);
    $app = new App(Paths::detect($dir), null, null, $clock, $net);
    $installer->createState($app, $name, $handle, $text, Color::FALLBACK, $modules);
    $app->accounts()->create($operator, '', $password, true);
    $app->config->save(['rewrite' => true, 'installed_at' => gmdate('c', $clock->now())]);
    $ready = new App(Paths::detect($dir), null, null, $clock, $net);
    $ready->node()->states()->publish($ready->node()->states()->default()->id);
    $ready->options()->set('backup_last', time());

    return $ready;
};
$a = $found($dirA, 'http://navaria.example', 'Republik Navaria', 'navaria', 'Inselstaat mit großem Hafen und vielen Gästen.', 'Clara', ['wisim']);
$b = $found($dirB, 'http://brauland.example', 'Freistaat Brauland', 'brauland', 'Hügelland mit Hopfen und Musik.', 'Milan', []);
[$na, $nb] = [$a->node(), $b->node()];
$net->hosts = ['navaria.example' => $na, 'brauland.example' => $nb];
[$sa, $sb] = [$na->states()->default(), $nb->states()->default()];
[$opA, $opB] = [$a->accounts()->operators()[0], $b->accounts()->operators()[0]];
$run = static function (int $rounds = 3) use ($na, $nb): void {
    for ($i = 0; $i < $rounds; $i++) {
        foreach ([$na, $nb] as $n) {
            $n->runDeferred();
            $n->run(10);
        }
    }
};
// Stellt die Uhr auf eine Uhrzeit vor so vielen Tagen und lässt die Tage dazwischen ablaufen. Nie über die Gegenwart hinaus.
$to = static function (int $ago, int $hour, int $minute = 0) use ($clock, $run): void {
    $target = min((new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin')))->modify("-{$ago} days")->setTime($hour, $minute)->getTimestamp(), time() - 60);
    while ($target - $clock->now() > 86400) {
        $clock->advance(86400);
        $run(1);
    }
    $clock->advance(max(0, $target - $clock->now()));
    $run(1);
};
$day = static fn (int $offset): string => gmdate('Y-m-d', $clock->now() + $offset * 86400);
$figure = static fn ($n, $s, string $name, ?string $account, string $bio): Entity => $n->entities()->create($s, 'person', $name, null, ['bio' => $bio], true, $account);
$body = static fn ($n, $s, string $name, string $bio): Entity => $n->entities()->create($s, 'institution', $name, null, ['bio' => $bio]);
$office = static function ($n, $s, Entity $body, string $title, Entity $holder, array $scopes): void {
    $n->authority()->appoint($s, $n->authority()->createPosition($s, $body, $title, $scopes), $holder, Actor::system());
};

// Navaria: die Hauptfigur Clara Degen und ihr Staat
$clara = $figure($na, $sa, 'Clara Degen', $opA, 'Hafenmeisterin von Port Navaria.');
$jon = $figure($na, $sa, 'Jon Tiedemann', 'spieler-jon', 'Kapitän der Fähre Seeadler.');
$ida = $figure($na, $sa, 'Ida Falk', 'spieler-ida', 'Redakteurin beim Navarischen Boten.');
$harbour = $body($na, $sa, 'Hafenamt', 'Fracht, Anlegeplätze und Fahrpläne.');
$visaOffice = $body($na, $sa, 'Einwanderungsamt', 'Visa für Gäste aus allen Partnerstaaten.');
$foreign = $body($na, $sa, 'Außenministerium', 'Verträge und Beziehungen zu anderen Staaten.');
$paper = $body($na, $sa, 'Navarischer Bote', 'Die Zeitung der Inseln.');
$office($na, $sa, $harbour, 'Hafenmeisterin', $clara, ['*']);
$office($na, $sa, $visaOffice, 'Leitung', $clara, ['*']);
$office($na, $sa, $foreign, 'Außenministerin', $clara, ['*']);
$office($na, $sa, $paper, 'Redaktion', $ida, ['events.publish']);
$office($na, $sa, $foreign, 'Botschafter', $jon, ['mail.official']);

// Brauland
$milan = $figure($nb, $sb, 'Milan Horn', $opB, 'Leiter der Visastelle.');
$greta = $figure($nb, $sb, 'Greta Malz', 'spieler-greta', 'Braumeisterin und Gründerin der Brauerei Hopfental.');
$oskar = $figure($nb, $sb, 'Oskar Lind', 'spieler-oskar', 'Geiger im Orchester von Hopfental.');
$embassy = $body($nb, $sb, 'Visastelle', 'Visa für Reisen nach Brauland.');
$council = $body($nb, $sb, 'Staatskanzlei', 'Die Regierung von Brauland.');
$gazette = $body($nb, $sb, 'Hopfentaler Anzeiger', 'Nachrichten aus Brauland.');
$office($nb, $sb, $embassy, 'Leitung', $milan, ['*']);
$office($nb, $sb, $council, 'Kanzlerin', $greta, ['*']);
$office($nb, $sb, $gazette, 'Redaktion', $oskar, ['events.publish']);

$na->peers()->request($sa, 'brauland.example', 'Guten Tag, wir möchten uns mit euch verbinden.');
$run();
$nb->peers()->accept($sb, $sa->id);
$run(4);
$at = static fn ($n, string $address): Entity => $n->entities()->resolve($address);

// Wirtschaft in Navaria läuft von selbst
$wisim = $na->modules()->find('wisim');
$nation = $wisim->nation();
$nation->build($sa, Actor::system('Aufbau'), ['population' => 240000, 'income' => '1800', 'vat' => '19', 'companies' => 1, 'growth' => '2', 'modes' => $nation->modes($sa, 'balanced')], ['code' => 'NVD', 'name' => 'Navarischer Dukaten']);
$run();

// Aussehen: Navaria mit eigenem Kopfbild, Brauland mit einer anderen Vorlage
$banner = $na->site()->files->find($sa->id, $na->site()->files->addImage($sa, ['name' => 'hafen.png', 'content' => (string)file_get_contents($bannerFile)], 'banner'));
$na->states()->update($sa, $sa->name, ['color' => '#1c2f8f']);
$na->settings->set($sa->id, 'design', ['banner' => ['id' => $banner['id'], 'width' => $banner['width'], 'height' => $banner['height'], 'alt' => 'Der Hafen von Navaria', 'focus' => 'center', 'everywhere' => false]]);
$nb->states()->update($sb, $sb->name, ['color' => '#1f6b3a']);
$nb->settings->set($sb->id, 'design', ['template' => 'kanzlei']);
$run();

$news = static function ($n, $s, Entity $who, Entity $source, string $title, string $summary, string $text) use ($run): void {
    $n->events()->publish($s, Actor::figure($who), $source, 'news.article', $title, $summary, [], ['body' => $text]);
    $run();
};
$visa = static function (Entity $who, $n, $s, string $address, string $purpose, string $arrival, string $departure, string $remarks) use ($run, $at): string {
    $id = $n->cases()->open($s, Actor::figure($who), 'visa.application', $who->id, ['authority' => [$at($n, $address)->id]], ['purpose' => $purpose, 'arrival' => $arrival, 'departure' => $departure, 'remarks' => $remarks])->id;
    $run();

    return $id;
};

$to(22, 9, 20);
$news($na, $sa, $ida, $paper, 'Neue Fähre nach Brauland', 'Die Seeadler legt ab sofort dreimal in der Woche ab.', "Die Seeadler verbindet Port Navaria jetzt dreimal in der Woche mit Brauland.\n\nDie Überfahrt dauert vier Stunden.");
$to(18, 10, 5);
$concert = $visa($oskar, $nb, $sb, 'einwanderungsamt@navaria.example', 'Konzert zum Lichterfest', $day(4), $day(8), 'Wir reisen mit acht Instrumenten.');
$to(18, 15, 40);
$na->cases()->act($sa, $concert, Actor::figure($clara), $visaOffice->id, 'grant', ['validFrom' => $day(3), 'validUntil' => $day(33)]);
$run();
$to(16, 18, 30);
$news($nb, $sb, $oskar, $gazette, 'Orchester reist nach Navaria', 'Zum Lichterfest spielt Hopfental in Port Navaria.', 'Acht Musiker aus Hopfental spielen beim Lichterfest in Port Navaria. Die Visa sind bereits erteilt.');
$to(13, 19, 10);
$news($na, $sa, $ida, $paper, 'Lichterfest am Hafen', 'Drei Abende Musik, mit Gästen aus Brauland.', "Am Hafen von Port Navaria brennen wieder die Laternen.\n\nDas Orchester aus Hopfental eröffnet den ersten Abend.");

// Der Vorgang von der Startseite: ein Visum für das Hafenfest im nächsten Januar
$to(8, 11, 15);
$year = (int)gmdate('Y') + 1;
$own = $visa($clara, $na, $sa, 'visastelle@brauland.example', 'Besuch des Hafenfests', "{$year}-01-12", "{$year}-01-16", '');
$to(8, 14, 30);
$nb->cases()->act($sb, $own, Actor::figure($milan), $embassy->id, 'ask', ['question' => 'Wo übernachten Sie?']);
$run();
$to(8, 17, 45);
$na->cases()->act($sa, $own, Actor::figure($clara), $clara->id, 'answer', ['answer' => 'Im Gasthaus am Hafen.']);
$run();
$to(7, 9, 50);
$nb->cases()->act($sb, $own, Actor::figure($milan), $embassy->id, 'grant', ['validFrom' => "{$year}-01-10", 'validUntil' => "{$year}-01-31"]);
$run();

$to(4, 10, 25);
$na->mailbox()->send($sa, Actor::figure($clara), $clara, [$at($na, 'greta.malz@brauland.example')], 'Bier für den Empfang', "Liebe Greta,\n\nfür unseren Empfang brauchen wir 40 Kisten Bier. Schafft ihr das?\n\nHerzliche Grüße\nClara");
$run();
$to(3, 12, 10);
$news($nb, $sb, $oskar, $gazette, 'Hafenfest öffnet im Januar', 'Gäste aus allen Partnerstaaten sind willkommen.', 'Am Hafen von Brauland spielt drei Tage lang Musik. Gäste aus allen Partnerstaaten sind willkommen.');
$to(2, 16, 35);
$mail = $nb->mailbox()->list([$greta->id], 'inbox')[0] ?? null;
$nb->mailbox()->send($sb, Actor::figure($greta), $greta, [$at($nb, 'clara.degen@navaria.example')], 'Re: Bier für den Empfang', "Liebe Clara,\n\ndas schaffen wir. Die Kisten kommen mit der Seeadler:\n\n- 25 Kisten Helles\n- 15 Kisten Hafendunkel\n\nBeste Grüße\nGreta", [], $mail['mail_id'] ?? null);
$run();
$to(2, 17, 5);
$visa($greta, $nb, $sb, 'einwanderungsamt@navaria.example', 'Lieferung für den Empfang', $day(6), $day(8), 'Ich begleite 40 Kisten Bier auf der Seeadler.');
$to(1, 11, 30);
$visa($milan, $nb, $sb, 'einwanderungsamt@navaria.example', 'Treffen der Hafenämter', $day(9), $day(11), '');
$nb->mailbox()->send($sb, Actor::figure($milan), $milan, [$at($nb, 'clara.degen@navaria.example')], 'Neue Öffnungszeiten der Visastelle', "Guten Tag,\n\ndie Visastelle bearbeitet Anträge ab sofort auch am Wochenende.\n\nMilan Horn");
$run();
$to(0, 9, 0);
$news($na, $sa, $ida, $paper, 'Hafenamt lädt zum Empfang', 'Mit Bier aus Brauland und Musik bis Mitternacht.', "Das Hafenamt lädt alle Bürger zum Empfang ein.\n\nDie Brauerei Hopfental liefert 40 Kisten Bier.");
$run(4);
echo json_encode(['visum' => $own]), "\n";
