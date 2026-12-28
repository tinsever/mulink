<?php

declare(strict_types=1);

require dirname(__DIR__) . '/buergerportal.php';

/** Die Seiten des Portals. Fachliches steht in `buergerportal.php`. */
final class Seiten
{
    private const VERKNUEPFUNG = ['none' => 'Nicht verknüpft', 'asked' => 'Wartet auf Zustimmung', 'linked' => 'Verknüpft', 'declined' => 'Abgelehnt', 'ended' => 'Beendet'];

    private const STAND = ['valid' => 'Gültig', 'suspended' => 'Ausgesetzt', 'revoked' => 'Widerrufen'];

    public function __construct(private readonly Buergerportal $portal, private readonly string $name, private readonly string $startseite = '')
    {
    }

    public function zeige(string $seite): void
    {
        match ($seite) {
            'client' => $this->json($this->portal->dienst()),
            'meldung' => $this->meldung(),
            default => $this->seite($seite),
        };
    }

    /** @param array<string, mixed> $daten */
    private function json(array $daten): void
    {
        header('Content-Type: application/json');
        echo json_encode($daten, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function meldung(): void
    {
        $gut = $this->portal->klingel((string)file_get_contents('php://input', false, null, 0, 1048576), (string)($_SERVER['HTTP_X_MULINK_TIME'] ?? ''), (string)($_SERVER['HTTP_X_MULINK_SIGNATURE'] ?? ''));
        http_response_code($gut ? 204 : 403);
        if ($gut) {
            // Erst antworten, dann arbeiten.
            function_exists('fastcgi_finish_request') && fastcgi_finish_request();
            $this->portal->abgleich();
        }
    }

    private function seite(string $seite): void
    {
        // `Lax`, damit die Sitzung den Rückweg von der Anmeldung in µLink übersteht.
        session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => str_starts_with($this->portal->adresse(''), 'https://'), 'use_strict_mode' => true]);
        $_SESSION['schutz'] ??= bin2hex(random_bytes(16));
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' https:; base-uri 'none'; frame-ancestors 'none'");
        header('Cache-Control: no-store');
        $fehler = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' || $seite === 'zurueck') {
            try {
                if ($seite !== 'zurueck' && !hash_equals($_SESSION['schutz'], self::feld('schutz'))) {
                    throw new InvalidArgumentException('Die Seite war zu lange offen. Schick das Formular noch einmal ab.');
                }
                $ziel = $seite === 'zurueck' ? $this->zurueck() : $this->handle($seite);
                header('Location: ' . (str_starts_with($ziel, 'https://') ? $ziel : $this->portal->adresse($ziel)), true, 303);

                return;
            } catch (InvalidArgumentException | Stoerung | Ablehnung $e) {
                $fehler = $e->getMessage();
            }
        }
        try {
            [$titel, $inhalt] = $this->inhalt($seite);
        } catch (InvalidArgumentException | Stoerung | Ablehnung $e) {
            http_response_code(404);
            [$titel, $inhalt] = ['Das hat nicht geklappt', self::hinweis($e->getMessage(), 'schlecht')];
        }
        $hinweis = $_SESSION['hinweis'] ?? '';
        unset($_SESSION['hinweis']);
        $this->rahmen($titel, ($fehler === '' ? '' : self::hinweis($fehler, 'schlecht')) . ($hinweis === '' ? '' : self::hinweis($hinweis, 'gut')) . $inhalt);
    }

    private static function feld(string $name): string
    {
        return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    }

    private static function frage(string $name): string
    {
        return is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
    }

    private function amt(): void
    {
        ($_SESSION['amt'] ?? false) === true || throw new InvalidArgumentException('Hier arbeitet das Bürgeramt. Melde dich dafür als Mitarbeiter an.');
    }

    private function ich(): string
    {
        return $_SESSION['buerger'] ?? throw new InvalidArgumentException('Melde dich zuerst an.');
    }

    // Handeln

    /** @return string Seite, auf der es weitergeht */
    private function handle(string $seite): string
    {
        $p = $this->portal;
        switch ($seite) {
            case 'anmelden':
                if (!$p->anmelden(self::feld('nummer'), self::feld('kennwort'))) {
                    throw new InvalidArgumentException('Nummer oder Kennwort stimmen nicht.');
                }
                $this->sitzung(['buerger' => self::feld('nummer')]);

                return 'ich';
            case 'anmelden-amt':
                if (!$p->anmeldenAmt(self::feld('kennwort'))) {
                    throw new InvalidArgumentException('Das Kennwort stimmt nicht.');
                }
                $this->sitzung(['amt' => true]);

                return 'amt';
            case 'abmelden':
                $this->sitzung([]);

                return '';
            case 'figur':
                ['url' => $url, 'gemerkt' => $_SESSION['anmeldung']] = $p->anmeldungBeginnen();

                return $url;
        }
        $this->amt();
        $nummer = self::feld('buerger');
        $ziel = 'amt/buerger?nummer=' . rawurlencode($nummer);
        switch ($seite) {
            case 'amt/neu':
                $neu = $p->buergerAnlegen(self::feld('name'), self::feld('geboren'), self::feld('wohnort'), self::feld('figur'));
                $_SESSION['hinweis'] = "Angelegt. Gib der Person diese Zugangsdaten: Nummer {$neu['nummer']}, Kennwort {$neu['kennwort']}. Das Kennwort siehst du nur jetzt.";
                $ziel = 'amt/buerger?nummer=' . $neu['nummer'];
                break;
            case 'amt/aendern':
                $p->buergerAendern($nummer, self::feld('name'), self::feld('wohnort'));
                break;
            case 'amt/kennwort':
                $_SESSION['hinweis'] = 'Neues Kennwort: ' . $p->kennwortNeu($nummer) . '. Du siehst es nur jetzt.';
                break;
            case 'amt/verknuepfen':
                self::feld('loesen') === '1' ? $p->figurLoesen($nummer) : $p->figurFragen($nummer, self::feld('figur'));
                break;
            case 'amt/ausweis':
                $p->ausweisAusstellen($nummer, self::feld('art'), self::feld('bis'));
                break;
            case 'amt/stand':
                self::feld('bis') !== '' ? $p->ausweisVerlaengern(self::feld('ausweis'), self::feld('bis')) : $p->ausweisStand(self::feld('ausweis'), self::feld('stand'), self::feld('grund'));
                break;
            case 'amt/antrag':
                $p->entscheiden(self::feld('id'), self::feld('aktion'), array_filter($_POST, is_string(...)), (int)self::feld('seq'));
                $ziel = 'amt/antrag?id=' . rawurlencode(self::feld('id'));
                break;
            default:
                throw new InvalidArgumentException('Diese Seite gibt es nicht.');
        }
        // Jetzt gleich weitergeben. Klappt es nicht, holt der Cronjob es nach.
        $p->abgleich();

        return $ziel;
    }

    /** @param array<string, mixed> $inhalt */
    private function sitzung(array $inhalt): void
    {
        session_regenerate_id(true);
        $_SESSION = $inhalt + ['schutz' => bin2hex(random_bytes(16))];
    }

    // Seiten

    /** @return array{string, string} Titel und Inhalt */
    private function inhalt(string $seite): array
    {
        return match ($seite) {
            '', 'anmelden', 'figur', 'abmelden', 'zurueck' => isset($_SESSION['buerger']) ? $this->meineAusweise() : $this->start(),
            'ich' => $this->meineAusweise(),
            'anmelden-amt' => ['Anmeldung für das Bürgeramt', $this->formular('anmelden-amt', self::eingabe('kennwort', 'Kennwort', 'password'), 'Anmelden')],
            'amt', 'amt/neu' => $this->buergerListe(),
            'amt/buerger', 'amt/aendern', 'amt/kennwort', 'amt/verknuepfen', 'amt/ausweis', 'amt/stand' => $this->buerger(self::frage('nummer') ?: self::feld('buerger')),
            'amt/antraege' => $this->antraege(),
            'amt/antrag' => $this->antrag(self::frage('id') ?: self::feld('id')),
            default => throw new InvalidArgumentException('Diese Seite gibt es nicht.'),
        };
    }

    /** @return array{string, string} */
    private function start(): array
    {
        return ['Willkommen', '<p>Hier siehst du deine Ausweise. Ausgestellt werden sie vom Bürgeramt.</p><div class="zwei">'
            . '<section><h2>Mit Bürgernummer</h2>' . $this->formular('anmelden', self::eingabe('nummer', 'Bürgernummer') . self::eingabe('kennwort', 'Kennwort', 'password'), 'Anmelden') . '</section>'
            . '<section><h2>Mit deiner Figur</h2><p>Dein Staat bestätigt, wer du bist. Du brauchst dafür kein Kennwort dieses Portals.</p>' . $this->formular('figur', '', 'Mit Figur anmelden') . '</section></div>'];
    }

    /** Rückweg aus µLink: Wer schon angemeldet ist, verknüpft seine Figur. Wer es nicht ist, meldet sich mit ihr an. */
    private function zurueck(): string
    {
        $gemerkt = $_SESSION['anmeldung'] ?? [];
        unset($_SESSION['anmeldung']);
        $figur = $this->portal->anmeldungAbschliessen($_GET, $gemerkt);
        if (isset($_SESSION['buerger'])) {
            $this->portal->verknuepfen($_SESSION['buerger'], $figur['ausweis']);
            $this->portal->abgleich();
            $_SESSION['hinweis'] = 'Deine Figur ist verknüpft.';
        } else {
            $this->sitzung(['buerger' => $this->portal->buergerDerFigur($figur['sub']) ?? throw new InvalidArgumentException("Zu „{$figur['name']}“ gibt es hier keinen Eintrag. Melde dich mit deiner Bürgernummer an und verknüpfe deine Figur.")]);
        }

        return 'ich';
    }

    /** @return array{string, string} */
    private function meineAusweise(): array
    {
        $b = $this->portal->buerger($this->ich());
        $karten = '';
        foreach ($this->portal->ausweise($b['nummer']) as $a) {
            $karten .= '<section><h2>' . h(Buergerportal::ARTEN[$a['art']]) . ' ' . self::marke(self::STAND[$a['stand']], $a['stand']) . '</h2>' . self::angaben(['Nummer' => $a['nummer'], 'Name' => $b['name'], 'Gültig' => self::tag($a['von']) . ' bis ' . self::tag($a['bis']), 'Grund' => $a['grund']]) . '</section>';
        }
        $figur = $b['verknuepfung'] === 'linked'
            ? '<p>Deine Figur <strong>' . h($b['figur_name']) . '</strong> ist verknüpft. Deine Ausweise liegen dort unter „Nachweise“ und lassen sich in anderen Staaten vorzeigen.</p>'
            : '<p>Verknüpfe deine Figur. Dann liegen deine Ausweise auch dort und gelten in anderen Staaten. Weitergegeben werden nur Name, Nummer und Gültigkeit.</p>' . $this->formular('figur', '', 'Figur verknüpfen');

        return [$b['name'], ($karten === '' ? '<p>Für dich ist noch kein Ausweis ausgestellt.</p>' : '<div class="zwei">' . $karten . '</div>') . '<section><h2>Deine Figur</h2>' . $figur . '</section>' . $this->formular('abmelden', '', 'Abmelden', 'leise')];
    }

    /** @return array{string, string} */
    private function buergerListe(): array
    {
        $this->amt();
        $suche = self::frage('suche');
        $zeilen = '';
        foreach ($this->portal->buergerListe($suche) as $b) {
            $zeilen .= '<tr><td><a href="' . h($this->portal->adresse('amt/buerger?nummer=' . rawurlencode($b['nummer']))) . '">' . h($b['name']) . '</a></td><td>' . h($b['nummer']) . '</td><td>' . self::marke(self::VERKNUEPFUNG[$b['verknuepfung']] ?? $b['verknuepfung'], $b['verknuepfung']) . '</td></tr>';
        }

        return ['Bürger', $this->lage() . '<form method="get" action="' . h($this->portal->adresse('amt')) . '" class="reihe">' . self::eingabe('suche', 'Name oder Nummer', 'text', $suche, false) . '<button class="leise">Suchen</button></form>'
            . ($zeilen === '' ? '<p>Niemand gefunden.</p>' : '<div class="tabelle"><table><thead><tr><th>Name</th><th>Nummer</th><th>Figur</th></tr></thead><tbody>' . $zeilen . '</tbody></table></div>')
            . '<section><h2>Bürger anlegen</h2>' . $this->formular('amt/neu', self::eingabe('name', 'Name') . self::eingabe('geboren', 'Geburtstag', 'date') . self::eingabe('wohnort', 'Wohnort') . self::eingabe('figur', 'Adresse der Figur (freiwillig)', 'text', '', false), 'Anlegen') . '</section>'];
    }

    /** @return array{string, string} */
    private function buerger(string $nummer): array
    {
        $this->amt();
        $b = $this->portal->buerger($nummer);
        $verborgen = self::verborgen(['buerger' => $nummer]);
        $verknuepft = in_array($b['verknuepfung'], ['asked', 'linked'], true);
        $ausweise = '';
        foreach ($this->portal->ausweise($nummer) as $a) {
            $diesen = $verborgen . self::verborgen(['ausweis' => $a['nummer']]);
            $knoepfe = $a['stand'] === 'revoked' ? '' : '<div class="reihe">'
                . $this->formular('amt/stand', $diesen . self::verborgen(['stand' => $a['stand'] === 'valid' ? 'suspended' : 'valid']), $a['stand'] === 'valid' ? 'Aussetzen' : 'Wieder freigeben', 'leise')
                . $this->formular('amt/stand', $diesen . self::eingabe('bis', 'Verlängern bis', 'date'), 'Verlängern', 'leise')
                . $this->formular('amt/stand', $diesen . self::verborgen(['stand' => 'revoked']) . self::eingabe('grund', 'Grund'), 'Widerrufen', 'gefahr') . '</div>';
            $draussen = $a['gemeldet'] === 0 ? 'noch nicht weitergegeben' : ($a['gemeldet'] < $a['fassung'] ? 'Änderung wartet auf den nächsten Abgleich' : 'aktuell');
            $ausweise .= '<section><h2>' . h(Buergerportal::ARTEN[$a['art']]) . ' ' . self::marke(self::STAND[$a['stand']], $a['stand']) . '</h2>'
                . self::angaben(['Nummer' => $a['nummer'], 'Gültig' => self::tag($a['von']) . ' bis ' . self::tag($a['bis']), 'Grund' => $a['grund'], 'In µLink' => $draussen]) . ($a['fehler'] === '' ? '' : self::hinweis($a['fehler'], 'schlecht')) . $knoepfe . '</section>';
        }
        $arten = implode('', array_map(static fn (string $k, string $t): string => '<option value="' . h($k) . '">' . h($t) . '</option>', array_keys(Buergerportal::ARTEN), Buergerportal::ARTEN));

        return [$b['name'], self::angaben(['Nummer' => $nummer, 'Geboren' => self::tag($b['geboren']), 'Wohnort' => $b['wohnort']]) . $ausweise
            . '<section><h2>Ausweis ausstellen</h2>' . $this->formular('amt/ausweis', $verborgen . '<label>Art<select name="art">' . $arten . '</select></label>' . self::eingabe('bis', 'Gültig bis', 'date'), 'Ausstellen') . '</section>'
            . '<section><h2>Figur ' . self::marke(self::VERKNUEPFUNG[$b['verknuepfung']] ?? $b['verknuepfung'], $b['verknuepfung']) . '</h2>' . ($b['fehler'] === '' ? '' : self::hinweis($b['fehler'], 'schlecht'))
            . self::angaben(['Name' => $b['figur_name'], 'Adresse' => $b['figur'], 'Auftrag' => $b['auftrag'] === '' ? '' : ($b['auftrag'] === 'loesen' ? 'Verknüpfung lösen' : "{$b['auftrag']} fragen") . ', wartet auf den nächsten Abgleich', 'Hinweis' => $b['verknuepfung'] === 'linked' && $b['figur_stand'] !== 'active' ? 'Die Figur ist nicht mehr aktiv.' : ''])
            . ($verknuepft ? $this->formular('amt/verknuepfen', $verborgen . self::verborgen(['loesen' => '1']), 'Verknüpfung lösen', 'leise') : '<p>Trägst du die Adresse ein, bekommt die Person in µLink eine Anfrage. Sie kann sich auch hier anmelden und ihre Figur selbst verknüpfen.</p>' . $this->formular('amt/verknuepfen', $verborgen . self::eingabe('figur', 'Adresse der Figur', 'text', $b['figur']), 'Person fragen')) . '</section>'
            . '<section><h2>Angaben ändern</h2>' . $this->formular('amt/aendern', $verborgen . self::eingabe('name', 'Name', 'text', $b['name']) . self::eingabe('wohnort', 'Wohnort', 'text', $b['wohnort']), 'Speichern') . '</section>'
            . '<section><h2>Zugang zum Portal</h2><p>Hat die Person ihr Kennwort vergessen, bekommt sie von dir ein neues.</p>' . $this->formular('amt/kennwort', $verborgen, 'Neues Kennwort', 'leise') . '</section>'];
    }

    /** @return array{string, string} */
    private function antraege(): array
    {
        $this->amt();
        $zeilen = '';
        foreach ($this->portal->antraege() as $a) {
            $zeilen .= '<tr><td><a href="' . h($this->portal->adresse('amt/antrag?id=' . rawurlencode($a['id']))) . '">' . h($a['vorgang']['title']) . '</a></td><td>' . h($a['vorgang']['parties']['applicant'][0]['name'] ?? '') . '</td><td>'
                . self::marke($a['entscheidung'] !== null ? 'Wird übermittelt' : $a['stand'], $a['offen'] === 1 ? 'asked' : '') . '</td><td>' . date('d.m.Y', $a['geaendert']) . '</td></tr>';
        }

        return ['Anträge aus anderen Staaten', $this->lage() . ($zeilen === '' ? '<p>Es liegt nichts vor.</p>' : '<div class="tabelle"><table><thead><tr><th>Antrag</th><th>Von</th><th>Stand</th><th>Geändert</th></tr></thead><tbody>' . $zeilen . '</tbody></table></div>')];
    }

    /** Die Felder kommen aus der Antwort der Schnittstelle. Deshalb klappt das mit jeder Vorgangsart. @return array{string, string} */
    private function antrag(string $id): array
    {
        $this->amt();
        $a = $this->portal->antrag($id);
        $v = $a['vorgang'];
        $von = $v['parties']['applicant'][0] ?? ['name' => '', 'address' => ''];
        $aktionen = '';
        foreach ($a['entscheidung'] === null ? $v['actions'] : [] as $aktion) {
            $felder = self::verborgen(['id' => $id, 'aktion' => $aktion['action'], 'seq' => (string)$a['seq']]);
            foreach ($aktion['fields'] as $f) {
                $pflicht = $f['required'] ?? false;
                $felder .= match ($f['type']) {
                    'date' => self::eingabe($f['name'], $f['title'], 'date', '', $pflicht),
                    'longtext' => '<label>' . h($f['title']) . '<textarea name="' . h($f['name']) . '" rows="3"' . ($pflicht ? ' required' : '') . '></textarea></label>',
                    'text' => self::eingabe($f['name'], $f['title'], 'text', '', $pflicht),
                    default => '',
                };
            }
            $aktionen .= '<section><h2>' . h($aktion['title']) . '</h2>' . $this->formular('amt/antrag', $felder, $aktion['title'], ($aktion['style'] ?? '') === 'danger' ? 'gefahr' : 'leise') . '</section>';
        }

        return [$v['title'], self::angaben(['Von' => "{$von['name']} ({$von['address']})", 'Eingegangen' => date('d.m.Y', (int)strtotime($v['openedAt'])), 'Stand' => $a['stand']] + $a['angaben']) . ($a['fehler'] === '' ? '' : self::hinweis('Die letzte Entscheidung kam nicht durch: ' . $a['fehler'], 'schlecht'))
            . ($a['entscheidung'] !== null ? self::hinweis('Deine Entscheidung ist gespeichert und wird beim nächsten Abgleich übermittelt.', '') : '') . '<div class="zwei">' . $aktionen . '</div>'];
    }

    private function lage(): string
    {
        $lage = $this->portal->lage();
        if ($lage['stoerung'] === '' && $lage['kontakt'] > 0) {
            return '<p class="klein">Letzter Abgleich: ' . date('d.m.Y, H:i', $lage['kontakt']) . ' Uhr' . ($lage['offen'] > 0 ? ". {$lage['offen']} Änderungen warten." : '') . '</p>';
        }

        return self::hinweis($lage['stoerung'] === '' ? 'Noch kein Abgleich. Prüfe den Cronjob.' : "µLink ist gerade nicht verbunden: {$lage['stoerung']} Du kannst weiterarbeiten. {$lage['offen']} Änderungen gehen später hinaus.", 'schlecht');
    }

    // Bausteine

    private function formular(string $ziel, string $felder, string $knopf, string $art = ''): string
    {
        return '<form method="post" action="' . h($this->portal->adresse($ziel)) . '">' . self::verborgen(['schutz' => $_SESSION['schutz']]) . $felder . '<button class="' . h($art) . '">' . h($knopf) . '</button></form>';
    }

    private static function eingabe(string $name, string $titel, string $art = 'text', string $wert = '', bool $pflicht = true): string
    {
        return '<label>' . h($titel) . '<input name="' . h($name) . '" type="' . h($art) . '" value="' . h($wert) . '"' . ($pflicht ? ' required' : '') . '></label>';
    }

    /** @param array<string, string> $felder */
    private static function verborgen(array $felder): string
    {
        return implode('', array_map(static fn (string $n, string $w): string => '<input type="hidden" name="' . h($n) . '" value="' . h($w) . '">', array_keys($felder), $felder));
    }

    /** @param array<string, string> $angaben */
    private static function angaben(array $angaben): string
    {
        $zeilen = '';
        foreach ($angaben as $name => $wert) {
            $zeilen .= $wert === '' ? '' : '<div><dt>' . h((string)$name) . '</dt><dd>' . nl2br(h($wert)) . '</dd></div>';
        }

        return $zeilen === '' ? '' : "<dl>{$zeilen}</dl>";
    }

    private static function marke(string $text, string $art): string
    {
        return '<span class="marke ' . h($art) . '">' . h($text) . '</span>';
    }

    private static function hinweis(string $text, string $art): string
    {
        return '<p class="hinweis ' . h($art) . '" role="status">' . h($text) . '</p>';
    }

    private static function tag(string $datum): string
    {
        return date('d.m.Y', (int)strtotime($datum));
    }

    private function rahmen(string $titel, string $inhalt): void
    {
        $ziele = ($_SESSION['amt'] ?? false) === true ? ['amt' => 'Bürger', 'amt/antraege' => 'Anträge'] : (isset($_SESSION['buerger']) ? ['ich' => 'Meine Ausweise'] : ['' => 'Anmelden', 'anmelden-amt' => 'Bürgeramt']);
        $menue = implode('', array_map(fn (string $z, string $t): string => '<a href="' . h($this->portal->adresse($z)) . '">' . h($t) . '</a>', array_keys($ziele), $ziele));
        if ($this->startseite !== '') {
            $menue .= '<a href="' . h($this->startseite) . '">Startseite des Staates</a>';
        }
        echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h("{$titel} | {$this->name}") . '</title><style>' . file_get_contents(__DIR__ . '/portal.css') . '</style></head><body>'
            . '<header><strong>' . h($this->name) . '</strong><nav>' . $menue . (($_SESSION['amt'] ?? false) === true ? $this->formular('abmelden', '', 'Abmelden', 'leise') : '') . '</nav></header><main><h1>' . h($titel) . '</h1>' . $inhalt . '</main></body></html>';
    }
}

function h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5);
}

$datei = getenv('PORTAL_EINSTELLUNGEN') ?: dirname(__DIR__) . '/einstellungen.json';
$einstellungen = json_decode((string)file_get_contents($datei), true);
(new Seiten(buergerportal($datei), $einstellungen['name'], $einstellungen['startseite'] ?? ''))->zeige(trim((string)($_SERVER['PATH_INFO'] ?? ''), '/'));
