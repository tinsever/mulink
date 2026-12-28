<?php

declare(strict_types=1);

/**
 * Ein kleines Bürgerportal, das sich über die Anwendungsschnittstelle anschließt (spec/10-anwendungen.md, Abschnitt 11).
 *
 * Bürger, Ausweise und Entscheidungen stehen in der eigenen Datenbank des Portals. Jede Änderung gilt sofort hier und
 * geht beim nächsten Abgleich nach außen. Ist die Gegenseite nicht erreichbar, arbeitet das Amt weiter.
 *
 * Aufruf, etwa alle fünf Minuten per Cronjob: php buergerportal.php [einstellungen.json]
 */
final class Buergerportal
{
    public const ARTEN = ['identity' => 'Personalausweis', 'passport' => 'Reisepass'];

    /** So viele Einträge nimmt ein Aufruf an. */
    private const PAKET = 200;

    private const TAG = 86400;

    /**
     * @param array<string, mixed> $einstellungen
     * @param callable(string, string, string, array<string, string>): array{int, string} $netz Methode, Adresse, Körper, Kopfzeilen
     * @param callable(): int $uhr
     */
    public function __construct(private readonly PDO $db, private readonly array $einstellungen, private $netz, private $uhr)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA busy_timeout = 5000');
        // `auftrag` ist die Adresse einer Figur, die gefragt werden soll, oder `loesen`. Was gilt, steht in `verknuepfung` und den Spalten dahinter.
        $db->exec("CREATE TABLE IF NOT EXISTS buerger (
            nummer TEXT PRIMARY KEY, name TEXT NOT NULL, geboren TEXT NOT NULL, wohnort TEXT NOT NULL, kennwort TEXT NOT NULL, auftrag TEXT NOT NULL DEFAULT '',
            verknuepfung TEXT NOT NULL DEFAULT 'none', figur TEXT NOT NULL DEFAULT '', figur_id TEXT NOT NULL DEFAULT '', figur_name TEXT NOT NULL DEFAULT '', figur_stand TEXT NOT NULL DEFAULT '', fehler TEXT NOT NULL DEFAULT ''
        )");
        // `fassung` steigt mit jeder Änderung. `gemeldet` ist die letzte Fassung, die drüben angekommen ist, `inhaber` die Figur, auf die sie lautet.
        $db->exec("CREATE TABLE IF NOT EXISTS ausweis (
            nummer TEXT PRIMARY KEY, buerger TEXT NOT NULL REFERENCES buerger (nummer), art TEXT NOT NULL, von TEXT NOT NULL, bis TEXT NOT NULL, stand TEXT NOT NULL, grund TEXT NOT NULL DEFAULT '',
            fassung INTEGER NOT NULL DEFAULT 1, gemeldet INTEGER NOT NULL DEFAULT 0, kennung TEXT NOT NULL DEFAULT '', inhaber TEXT NOT NULL DEFAULT '', fehler TEXT NOT NULL DEFAULT ''
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS antrag (
            id TEXT PRIMARY KEY, seq INTEGER NOT NULL, stand TEXT NOT NULL, offen INTEGER NOT NULL, vorgang TEXT NOT NULL, geaendert INTEGER NOT NULL, entscheidung TEXT NOT NULL DEFAULT '', fehler TEXT NOT NULL DEFAULT ''
        )");
        $db->exec('CREATE TABLE IF NOT EXISTS merker (name TEXT PRIMARY KEY, wert TEXT NOT NULL)');
    }

    // Bürger

    /** @return array{nummer: string, kennwort: string} Das Kennwort steht nur hier im Klartext. */
    public function buergerAnlegen(string $name, string $geboren, string $wohnort, string $figur = ''): array
    {
        $kennwort = \bin2hex(\random_bytes(5));
        $nummer = $this->nummer('B-');
        $this->setze('INSERT INTO buerger (nummer, name, geboren, wohnort, kennwort) VALUES (?, ?, ?, ?, ?)', [$nummer, self::text($name, 'Name'), self::datum($geboren, 'Geburtstag'), self::text($wohnort, 'Wohnort'), \password_hash($kennwort, \PASSWORD_DEFAULT)]);
        if ($figur !== '') {
            $this->figurFragen($nummer, $figur);
        }

        return ['nummer' => $nummer, 'kennwort' => $kennwort];
    }

    /** Ein neuer Name steht auch auf den Ausweisen. */
    public function buergerAendern(string $nummer, string $name, string $wohnort): void
    {
        $alt = $this->buerger($nummer);
        $this->setze('UPDATE buerger SET name = ?, wohnort = ? WHERE nummer = ?', [self::text($name, 'Name'), self::text($wohnort, 'Wohnort'), $nummer]);
        if ($alt['name'] !== \trim($name)) {
            $this->setze("UPDATE ausweis SET fassung = fassung + 1 WHERE buerger = ? AND stand <> 'revoked'", [$nummer]);
        }
    }

    /** Das Amt trägt eine Adresse ein. Ob die Figur wirklich zu diesem Bürger gehört, sagt erst die Person selbst. */
    public function figurFragen(string $nummer, string $adresse): void
    {
        $this->buerger($nummer);
        if (!\str_contains($adresse, '@')) {
            throw new InvalidArgumentException('Die Adresse einer Figur sieht so aus: ina.falk@merow.example');
        }
        $this->setze("UPDATE buerger SET auftrag = ?, fehler = '' WHERE nummer = ?", [self::text($adresse, 'Adresse der Figur'), $nummer]);
    }

    public function figurLoesen(string $nummer): void
    {
        $this->setze("UPDATE buerger SET auftrag = 'loesen', fehler = '' WHERE nummer = ? AND verknuepfung IN ('asked', 'linked')", [$nummer]);
    }

    public function kennwortNeu(string $nummer): string
    {
        $kennwort = \bin2hex(\random_bytes(5));
        $this->setze('UPDATE buerger SET kennwort = ? WHERE nummer = ?', [\password_hash($kennwort, \PASSWORD_DEFAULT), $this->buerger($nummer)['nummer']]);

        return $kennwort;
    }

    /** @return array<string, mixed> */
    public function buerger(string $nummer): array
    {
        return $this->alle('SELECT * FROM buerger WHERE nummer = ?', [$nummer])[0] ?? throw new InvalidArgumentException('Diese Bürgernummer gibt es nicht.');
    }

    /** @return list<array<string, mixed>> */
    public function buergerListe(string $suche = ''): array
    {
        return $this->alle("SELECT * FROM buerger WHERE nummer = ? OR name LIKE ? ESCAPE '!' ORDER BY name, nummer LIMIT 200", [$suche, '%' . \strtr($suche, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%']);
    }

    /** Anmeldung mit den eigenen Zugangsdaten des Portals. */
    public function anmelden(string $nummer, string $kennwort): bool
    {
        $hash = $this->alle('SELECT kennwort FROM buerger WHERE nummer = ?', [$nummer])[0]['kennwort'] ?? '';

        return $hash !== '' && $this->darf('buerger:' . $nummer, static fn (): bool => \password_verify($kennwort, $hash));
    }

    public function anmeldenAmt(string $kennwort): bool
    {
        return $this->darf('amt', fn (): bool => \password_verify($kennwort, (string)$this->einstellungen['kennwortAmt']));
    }

    /** Nach fünf Fehlversuchen ist eine Viertelstunde Pause. @param callable(): bool $stimmt */
    private function darf(string $wer, callable $stimmt): bool
    {
        $merker = 'versuche:' . \hash('sha256', $wer);
        [$zahl, $seit] = \array_map(\intval(...), \explode(' ', $this->gemerkt($merker) . ' 0'));
        if ($this->jetzt() - $seit > 900) {
            $zahl = 0;
        }
        if ($zahl >= 5) {
            throw new InvalidArgumentException('Zu viele Versuche. Warte eine Viertelstunde.');
        }
        $ja = $stimmt();
        $this->merke($merker, $ja ? '0 0' : ($zahl + 1) . ' ' . $this->jetzt());

        return $ja;
    }

    // Ausweise

    public function ausweisAusstellen(string $buerger, string $art, string $bis): string
    {
        $this->buerger($buerger);
        if (!isset(self::ARTEN[$art])) {
            throw new InvalidArgumentException('Wähle eine Art aus.');
        }
        $von = \gmdate('Y-m-d', $this->jetzt());
        if (self::datum($bis, 'Gültig bis') <= $von) {
            throw new InvalidArgumentException('Der Ausweis muss länger als bis heute gelten.');
        }
        $nummer = $this->nummer($art === 'identity' ? 'PA-' : 'RP-');
        $this->setze("INSERT INTO ausweis (nummer, buerger, art, von, bis, stand) VALUES (?, ?, ?, ?, ?, 'valid')", [$nummer, $buerger, $art, $von, $bis]);

        return $nummer;
    }

    /** Aussetzen, wieder freigeben oder für immer widerrufen. */
    public function ausweisStand(string $nummer, string $stand, string $grund = ''): void
    {
        if (!\in_array($stand, ['valid', 'suspended', 'revoked'], true)) {
            throw new InvalidArgumentException('Diesen Stand gibt es nicht.');
        }
        $this->ausweisAendern('stand = ?, grund = ?', [$stand, \mb_substr(\trim($grund), 0, 500)], $nummer);
    }

    public function ausweisVerlaengern(string $nummer, string $bis): void
    {
        $this->ausweisAendern('bis = ?', [self::datum($bis, 'Gültig bis')], $nummer);
    }

    /** @param list<string> $werte */
    private function ausweisAendern(string $felder, array $werte, string $nummer): void
    {
        if ($this->setze("UPDATE ausweis SET {$felder}, fassung = fassung + 1, fehler = '' WHERE nummer = ? AND stand <> 'revoked'", [...$werte, $nummer]) === 0) {
            throw new InvalidArgumentException('Diesen Ausweis gibt es nicht, oder er ist widerrufen. Stelle einen neuen aus.');
        }
    }

    /** @return list<array<string, mixed>> */
    public function ausweise(string $buerger): array
    {
        return $this->alle('SELECT * FROM ausweis WHERE buerger = ? ORDER BY nummer DESC', [$buerger]);
    }

    // Anträge aus anderen Staaten

    /** @return list<array<string, mixed>> Offene zuerst. `vorgang` hat die Form aus Kapitel 10, Abschnitt 3. */
    public function antraege(): array
    {
        return \array_map($this->lies(...), $this->alle('SELECT * FROM antrag ORDER BY offen DESC, geaendert DESC LIMIT 200', []));
    }

    /** @return array<string, mixed> */
    public function antrag(string $id): array
    {
        return $this->lies($this->alle('SELECT * FROM antrag WHERE id = ?', [$id])[0] ?? throw new InvalidArgumentException('Diesen Antrag gibt es nicht.'));
    }

    /**
     * Hält eine Entscheidung fest. Sie gilt für genau den Stand, den das Amt vor sich hatte.
     *
     * @param array<string, string> $daten
     */
    public function entscheiden(string $id, string $aktion, array $daten, int $seq): void
    {
        $antrag = $this->antrag($id);
        if ($antrag['seq'] !== $seq) {
            throw new InvalidArgumentException('Der Antrag hat sich inzwischen geändert. Sieh ihn dir noch einmal an.');
        }
        $erlaubt = \array_column($antrag['vorgang']['actions'], null, 'action')[$aktion] ?? throw new InvalidArgumentException('Diese Entscheidung ist gerade nicht möglich.');
        $werte = [];
        foreach ($erlaubt['fields'] as $feld) {
            $wert = \trim($daten[$feld['name']] ?? '');
            if ($wert !== '') {
                $werte[$feld['name']] = $feld['type'] === 'date' ? self::datum($wert, $feld['title']) : $wert;
            } elseif ($feld['required'] ?? false) {
                throw new InvalidArgumentException("Es fehlt: {$feld['title']}.");
            }
        }
        $this->setze("UPDATE antrag SET entscheidung = ?, fehler = '' WHERE id = ?", [self::json(['action' => $aktion, 'party' => $erlaubt['party'], 'data' => $werte, 'seq' => $seq]), $id]);
    }

    /** @param array<string, mixed> $zeile @return array<string, mixed> Dazu `angaben` mit den Titeln aus der Vorgangsart */
    private function lies(array $zeile): array
    {
        $vorgang = \json_decode($zeile['vorgang'], true);
        $art = \json_decode($this->gemerkt('art:' . $vorgang['type']) ?: '{}', true) + ['felder' => [], 'staende' => []];
        $angaben = [];
        foreach ($vorgang['data'] ?? [] as $name => $wert) {
            $feld = $art['felder'][$name] ?? ['title' => $name, 'type' => 'text'];
            $angaben[$feld['title']] = \is_scalar($wert) ? ($feld['type'] === 'date' ? \date('d.m.Y', (int)\strtotime((string)$wert)) : (string)$wert) : 'Siehe Vorgang in µLink';
        }

        return ['vorgang' => $vorgang, 'angaben' => $angaben, 'stand' => $art['staende'][$zeile['stand']] ?? $zeile['stand'], 'entscheidung' => $zeile['entscheidung'] === '' ? null : \json_decode($zeile['entscheidung'], true)] + $zeile;
    }

    /** Merkt sich, wie Felder und Zustände einer Vorgangsart heißen. */
    private function holeArten(): void
    {
        foreach ($this->frage('GET', 'definitions')['definitions'] as $d) {
            $felder = \array_merge(...\array_values(\array_map(static fn (array $a): array => \array_column($a['fields'] ?? [], null, 'name'), $d['actions'])));
            $this->merke('art:' . $d['type'], self::json(['felder' => \array_map(static fn (array $f): array => ['title' => $f['title'], 'type' => $f['type']], $felder), 'staende' => \array_map(static fn (array $s): string => $s['title'], $d['states'])]));
        }
    }

    // Abgleich

    /** Bringt beide Seiten auf denselben Stand. Bricht ein Lauf ab, macht der nächste dort weiter. */
    public function abgleich(): bool
    {
        // Zwei Läufe gleichzeitig würden sich nur gegenseitig überholen.
        $sperre = \fopen($this->einstellungen['datenbank'] . '.sperre', 'c');
        if ($sperre === false || !\flock($sperre, \LOCK_EX | \LOCK_NB)) {
            return false;
        }
        try {
            $this->hole();
            $this->sendePersonen();
            $this->sendeAusweise();
            $this->sendeEntscheidungen();
        } catch (Stoerung | Ablehnung $e) {
            $this->merke('stoerung', $e->getMessage());

            return false;
        }
        $this->merke('stoerung', '');
        $this->merke('kontakt', (string)$this->jetzt());

        return true;
    }

    /** @return array{kontakt: int, stoerung: string, offen: int} */
    public function lage(): array
    {
        $offen = \count($this->zuSenden()) + (int)$this->alle("SELECT (SELECT COUNT(*) FROM buerger WHERE auftrag <> '') + (SELECT COUNT(*) FROM antrag WHERE entscheidung <> '') AS n", [])[0]['n'];

        return ['kontakt' => (int)$this->gemerkt('kontakt'), 'stoerung' => $this->gemerkt('stoerung'), 'offen' => $offen];
    }

    /** Liest neue Meldungen. Beim ersten Mal und dann täglich liest das Portal alles, falls doch einmal eine fehlt. */
    private function hole(): void
    {
        $nach = $this->gemerkt('meldung') === '' ? $this->frage('GET', 'stream?limit=1')['head'] : (int)$this->gemerkt('meldung');
        $antraege = [];
        $ganz = (int)$this->gemerkt('ganz') <= $this->jetzt() - self::TAG;
        if ($ganz) {
            $this->holeArten();
            for ($ab = 0; $ab !== null; $ab = $seite['nextOffset'] ?? null) {
                $seite = $this->frage('GET', "portal/persons?offset={$ab}");
                \array_map($this->uebernimm(...), $seite['persons']);
            }
            $antraege = \array_column($this->alle('SELECT id FROM antrag WHERE offen = 1', []), 'id');
            for ($ab = 0; $ab === 0 || \count($seite['cases']) === self::PAKET; $ab += self::PAKET) {
                $seite = $this->frage('GET', 'cases?open=1&limit=' . self::PAKET . '&offset=' . $ab);
                \array_push($antraege, ...\array_column($seite['cases'], 'id'));
            }
        }
        do {
            $meldungen = $this->frage('GET', "stream?limit=500&after={$nach}")['events'];
            foreach ($meldungen as $meldung) {
                if (\str_starts_with($meldung['topic'], 'person.')) {
                    $this->uebernimm($meldung['data']);
                } elseif (isset($meldung['data']['case'])) {
                    $antraege[] = $meldung['data']['case'];
                }
                $nach = $meldung['id'];
            }
        } while (\count($meldungen) === 500);
        // Die Meldung sagt nur, dass sich etwas getan hat. Den Stand liest das Portal immer am Vorgang selbst.
        \array_map($this->holeAntrag(...), \array_unique($antraege));
        $this->merke('meldung', (string)$nach);
        if ($ganz) {
            $this->merke('ganz', (string)$this->jetzt());
        }
    }

    private function holeAntrag(string $id): void
    {
        try {
            $v = $this->frage('GET', "cases/{$id}");
        } catch (Ablehnung) {
            $this->setze('UPDATE antrag SET offen = 0 WHERE id = ?', [$id]); // Dafür ist das Portal nicht mehr zuständig.

            return;
        }
        // Kommt der Antrag aus dem eigenen Staat, nennt `actions` auch die Schritte des Antragstellers.
        $amt = \array_column($v['parties']['authority'] ?? [], 'id');
        $v['actions'] = \array_values(\array_filter($v['actions'], static fn (array $a): bool => \in_array($a['party'], $amt, true)));
        $offen = \in_array('grant', \array_column($v['actions'], 'action'), true);
        $this->setze(
            'INSERT INTO antrag (id, seq, stand, offen, vorgang, geaendert) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (id) DO UPDATE SET seq = excluded.seq, stand = excluded.stand, offen = excluded.offen, vorgang = excluded.vorgang, geaendert = excluded.geaendert',
            [$id, $v['seq'], $v['status'], (int)$offen, self::json(\array_diff_key($v, ['entries' => 1])), (int)\strtotime($v['updatedAt'])]
        );
    }

    /** Stand einer Verknüpfung. Meldung, Liste und Antwort haben dieselbe Form. Nummern, die das Portal nicht führt, bleiben ohne Wirkung. @param array<string, mixed> $p */
    private function uebernimm(array $p): void
    {
        $figur = $p['figure'] ?? ['id' => '', 'address' => '', 'name' => ''];
        $this->setze('UPDATE buerger SET verknuepfung = ?, figur_id = ?, figur = ?, figur_name = ?, figur_stand = ? WHERE nummer = ?', [$p['link'], $figur['id'], $figur['address'], $figur['name'], $p['figureStatus'] ?? '', $p['number']]);
        if ($p['link'] === 'linked') {
            // Hat der Bürger eine neue Figur, ziehen seine Ausweise mit um.
            $this->setze("UPDATE ausweis SET fassung = fassung + 1, inhaber = '' WHERE buerger = ? AND stand <> 'revoked' AND inhaber NOT IN ('', ?)", [$p['number'], $figur['id']]);
        }
    }

    private function sendePersonen(): void
    {
        foreach (\array_chunk($this->alle("SELECT * FROM buerger WHERE auftrag <> '' ORDER BY nummer", []), self::PAKET) as $paket) {
            $liste = \array_map(static fn (array $b): array => ['number' => $b['nummer']] + ($b['auftrag'] === 'loesen' ? ['link' => false] : ['figure' => $b['auftrag']]), $paket);
            foreach ($this->frage('POST', 'portal/persons', ['persons' => $liste])['results'] as $i => $ergebnis) {
                // Hat das Amt inzwischen etwas anderes eingetragen, bleibt der neue Auftrag stehen.
                $gilt = $this->setze("UPDATE buerger SET auftrag = '', fehler = ? WHERE nummer = ? AND auftrag = ?", [$ergebnis['error']['message'] ?? '', $paket[$i]['nummer'], $paket[$i]['auftrag']]);
                if ($gilt === 1 && !isset($ergebnis['error'])) {
                    $this->uebernimm($ergebnis);
                }
            }
        }
    }

    /**
     * Gültige Ausweise verknüpfter Bürger, dazu jede Sperre eines Ausweises, den es draußen schon gibt.
     *
     * @return list<array<string, mixed>>
     */
    private function zuSenden(): array
    {
        return $this->alle(
            "SELECT a.*, b.name, b.figur_id FROM ausweis a JOIN buerger b ON b.nummer = a.buerger
            WHERE a.fassung > a.gemeldet AND ((a.stand = 'valid' AND b.verknuepfung = 'linked') OR (a.stand <> 'valid' AND a.kennung <> '')) ORDER BY a.nummer",
            []
        );
    }

    private function sendeAusweise(): void
    {
        foreach (\array_chunk($this->zuSenden(), self::PAKET) as $paket) {
            foreach ($this->frage('POST', 'portal/credentials', ['credentials' => \array_map(self::nachweis(...), $paket)])['results'] as $i => $ergebnis) {
                if (isset($ergebnis['error'])) {
                    $this->setze('UPDATE ausweis SET fehler = ? WHERE nummer = ?', [$ergebnis['error']['message'], $paket[$i]['nummer']]);
                    continue;
                }
                // Hat das Amt während des Aufrufs weitergearbeitet, ist `fassung` schon höher und der nächste Lauf meldet es.
                $this->setze("UPDATE ausweis SET gemeldet = ?, kennung = ?, inhaber = ?, fehler = '' WHERE nummer = ?", [$paket[$i]['fassung'], $ergebnis['id'], $paket[$i]['figur_id'], $paket[$i]['nummer']]);
            }
        }
    }

    /** Nur diese Angaben verlassen das Portal. Geburtstag und Wohnort gehören nicht dazu. @param array<string, mixed> $a @return array<string, mixed> */
    private static function nachweis(array $a): array
    {
        $kopf = ['number' => $a['nummer'], 'version' => $a['fassung'], 'status' => $a['stand']];
        if ($a['stand'] !== 'valid') {
            return $kopf + ['reason' => $a['grund']];
        }

        return $kopf + ['person' => $a['buerger'], 'kind' => $a['art'], 'title' => self::ARTEN[$a['art']], 'claims' => ['fullName' => $a['name'], 'number' => $a['nummer']], 'validFrom' => $a['von'], 'validUntil' => $a['bis']];
    }

    private function sendeEntscheidungen(): void
    {
        foreach ($this->alle("SELECT * FROM antrag WHERE entscheidung <> '' ORDER BY geaendert", []) as $zeile) {
            $e = \json_decode($zeile['entscheidung'], true);
            $fehler = '';
            try {
                // Aus derselben Entscheidung wird immer dieselbe `step`. Eine Wiederholung nach einem Abbruch schadet nicht.
                $this->frage('POST', "cases/{$zeile['id']}/actions", ['data' => $e['data'] === [] ? new stdClass() : $e['data'], 'step' => self::uuid($zeile['id'] . $zeile['entscheidung'])] + $e);
            } catch (Ablehnung $a) {
                $fehler = $a->getMessage();
            }
            $this->setze("UPDATE antrag SET entscheidung = '', fehler = ? WHERE id = ? AND entscheidung = ?", [$fehler, $zeile['id'], $zeile['entscheidung']]);
            $this->holeAntrag($zeile['id']);
        }
    }

    /**
     * Prüft einen Webhook. Er ist nur die Klingel: Danach holt `abgleich()` alles Neue selbst ab.
     * So ist es gleich, ob eine Meldung doppelt, verspätet oder gar nicht ankommt.
     */
    public function klingel(string $koerper, string $zeit, string $unterschrift): bool
    {
        $soll = 'sha256=' . \hash_hmac('sha256', "{$zeit}.{$koerper}", (string)$this->einstellungen['webhookGeheimnis']);

        return \ctype_digit($zeit) && \abs($this->jetzt() - (int)$zeit) <= 600 && \hash_equals($soll, $unterschrift);
    }

    // Anmeldung mit einer Figur (spec/07-identitaet-nachweise.md, Abschnitt 8)

    /** Beschreibung dieses Dienstes, abrufbar unter der eigenen `client_id`. @return array<string, mixed> */
    public function dienst(): array
    {
        return [
            'client_id' => $this->adresse('client'), 'client_name' => $this->einstellungen['name'], 'client_uri' => $this->adresse(''), 'redirect_uris' => [$this->adresse('zurueck')],
            'grant_types' => ['authorization_code'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none',
        ];
    }

    public function adresse(string $seite): string
    {
        return \rtrim((string)$this->einstellungen['adresse'], '/') . '/' . $seite;
    }

    /** @return array{url: string, gemerkt: array<string, string>} `gemerkt` gehört in die Sitzung des Browsers. */
    public function anmeldungBeginnen(): array
    {
        $gemerkt = ['state' => self::zufall(), 'nonce' => self::zufall(), 'verifier' => self::zufall() . self::zufall()];

        $freigabe = $this->heimat()['authorization_endpoint'];

        // In manchen Foren enthält die Adresse schon Angaben, etwa https://forum.example/index.php?mulink/anmeldung/freigabe/
        return ['gemerkt' => $gemerkt, 'url' => $freigabe . (\str_contains($freigabe, '?') ? '&' : '?') . \http_build_query([
            'response_type' => 'code', 'client_id' => $this->adresse('client'), 'redirect_uri' => $this->adresse('zurueck'), 'scope' => 'openid', 'state' => $gemerkt['state'], 'nonce' => $gemerkt['nonce'],
            'code_challenge' => self::b64(\hash('sha256', $gemerkt['verifier'], true)), 'code_challenge_method' => 'S256',
        ])];
    }

    /**
     * @param array<string, mixed> $anfrage Parameter des Rücksprungs
     * @param array<string, string> $gemerkt
     * @return array{sub: string, name: string, ausweis: string} geprüft
     */
    public function anmeldungAbschliessen(array $anfrage, array $gemerkt): array
    {
        $heimat = $this->heimat();
        if (!isset($gemerkt['state']) || !\is_string($anfrage['state'] ?? null) || !\hash_equals($gemerkt['state'], $anfrage['state']) || ($anfrage['iss'] ?? null) !== $heimat['issuer']) {
            throw new InvalidArgumentException('Diese Anmeldung gehört nicht zu diesem Browser. Beginne noch einmal.');
        }
        if (!\is_string($anfrage['code'] ?? null)) {
            throw new InvalidArgumentException('Du hast die Anmeldung abgebrochen.');
        }
        $antwort = $this->rufe('POST', $heimat['token_endpoint'], \http_build_query(['grant_type' => 'authorization_code', 'code' => $anfrage['code'], 'client_id' => $this->adresse('client'), 'redirect_uri' => $this->adresse('zurueck'), 'code_verifier' => $gemerkt['verifier']]), ['Content-Type' => 'application/x-www-form-urlencoded']);
        $angaben = $this->pruefeAusweis((string)($antwort['id_token'] ?? ''), $heimat, $gemerkt['nonce']);

        return ['sub' => $angaben['sub'], 'name' => (string)$angaben['name'], 'ausweis' => $antwort['id_token']];
    }

    /** Wer sich mit einer Figur angemeldet hat, ist der Bürger, mit dem sie verknüpft ist. */
    public function buergerDerFigur(string $sub): ?string
    {
        return $this->alle("SELECT nummer FROM buerger WHERE figur_id = ? AND verknuepfung = 'linked'", [$sub])[0]['nummer'] ?? null;
    }

    /** Der Ausweis aus der Anmeldung beweist die Zustimmung. Eine zweite Nachfrage in µLink entfällt. */
    public function verknuepfen(string $nummer, string $ausweis): void
    {
        $ergebnis = $this->frage('POST', 'portal/persons', ['persons' => [['number' => $nummer, 'login' => $ausweis]]])['results'][0];
        if (isset($ergebnis['error'])) {
            throw new InvalidArgumentException($ergebnis['error']['message']);
        }
        $this->uebernimm($ergebnis);
        $this->setze("UPDATE buerger SET auftrag = '', fehler = '' WHERE nummer = ?", [$nummer]);
    }

    /** @return array<string, string> Endpunkte des eigenen Staates */
    private function heimat(): array
    {
        $staat = $this->frage('GET', 'me')['state'];
        $aussteller = 'https://' . $staat['address'];
        $heimat = $this->rufe('GET', $aussteller . '/.well-known/openid-configuration');
        if (($heimat['issuer'] ?? null) !== $aussteller) {
            throw new Stoerung('Der Staat bietet keine Anmeldung an.');
        }

        return ['staat' => $staat['id']] + $heimat;
    }

    /** @param array<string, string> $heimat @return array<string, mixed> */
    private function pruefeAusweis(string $jws, array $heimat, string $nonce): array
    {
        $teile = \explode('.', $jws);
        $kopf = \json_decode(self::unb64($teile[0]), true);
        $angaben = \json_decode(self::unb64($teile[1] ?? ''), true);
        $schluessel = \array_column($this->rufe('GET', $heimat['jwks_uri'])['keys'] ?? [], 'x', 'kid')[$kopf['kid'] ?? ''] ?? '';
        $unterschrift = self::unb64($teile[2] ?? '');
        $jetzt = $this->jetzt();
        $gut = \count($teile) === 3 && ($kopf['alg'] ?? '') === 'EdDSA' && ($kopf['typ'] ?? '') === 'JWT'
            && \strlen($unterschrift) === \SODIUM_CRYPTO_SIGN_BYTES && \strlen(self::unb64($schluessel)) === \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && \sodium_crypto_sign_verify_detached($unterschrift, "{$teile[0]}.{$teile[1]}", self::unb64($schluessel))
            && $angaben['iss'] === $heimat['issuer'] && $angaben['aud'] === $this->adresse('client') && \hash_equals($nonce, (string)$angaben['nonce'])
            && $angaben['exp'] >= $jetzt - 600 && $angaben['iat'] <= $jetzt + 600 && \str_starts_with($angaben['sub'], $heimat['staat'] . '.');

        return $gut ? $angaben : throw new InvalidArgumentException('Die Anmeldung ließ sich nicht bestätigen. Beginne noch einmal.');
    }

    // Werkzeug

    /** @param array<string, mixed>|null $daten @return array<string, mixed> */
    private function frage(string $methode, string $pfad, ?array $daten = null): array
    {
        // Der Pfad steht im Parameter `path`, weitere Parameter folgen danach.
        $ziel = $this->einstellungen['schnittstelle'] . (\str_contains($this->einstellungen['schnittstelle'], '?') ? '&' : '?') . 'path=' . \preg_replace('/\?/', '&', $pfad, 1);

        return $this->rufe($methode, $ziel, $daten === null ? '' : self::json($daten), ['Authorization' => 'Bearer ' . $this->einstellungen['zugangsschluessel'], 'Content-Type' => 'application/json']);
    }

    /** @param array<string, string> $kopf @return array<string, mixed> */
    private function rufe(string $methode, string $ziel, string $koerper = '', array $kopf = []): array
    {
        [$status, $text] = ($this->netz)($methode, $ziel, $koerper, $kopf);
        $antwort = \json_decode($text, true);
        if ($status >= 200 && $status < 300 && \is_array($antwort)) {
            return $antwort;
        }
        $grund = \is_array($antwort) && \is_string($antwort['error']['message'] ?? null) ? $antwort['error']['message'] : "Der Server antwortet mit HTTP {$status}.";
        // Bei diesen Antworten liegt es nicht an der Anfrage. Ein späterer Versuch kann gelingen.
        throw \in_array($status, [401, 429], true) || $status >= 500 || $status < 400 ? new Stoerung($grund) : new Ablehnung($grund);
    }

    private function jetzt(): int
    {
        return ($this->uhr)();
    }

    private function nummer(string $vorsatz): string
    {
        $this->setze("INSERT INTO merker (name, wert) VALUES (?, '1') ON CONFLICT (name) DO UPDATE SET wert = wert + 1", ['zaehler:' . $vorsatz]);

        return $vorsatz . \str_pad($this->gemerkt('zaehler:' . $vorsatz), 5, '0', \STR_PAD_LEFT);
    }

    private function gemerkt(string $name): string
    {
        return (string)($this->alle('SELECT wert FROM merker WHERE name = ?', [$name])[0]['wert'] ?? '');
    }

    private function merke(string $name, string $wert): void
    {
        $this->setze('INSERT INTO merker (name, wert) VALUES (?, ?) ON CONFLICT (name) DO UPDATE SET wert = excluded.wert', [$name, $wert]);
    }

    /** @param list<mixed> $werte @return list<array<string, mixed>> */
    private function alle(string $sql, array $werte): array
    {
        $abfrage = $this->db->prepare($sql);
        $abfrage->execute($werte);

        return $abfrage->fetchAll();
    }

    /** @param list<mixed> $werte */
    private function setze(string $sql, array $werte): int
    {
        $abfrage = $this->db->prepare($sql);
        $abfrage->execute($werte);

        return $abfrage->rowCount();
    }

    private static function text(string $wert, string $feld): string
    {
        $wert = \trim($wert);

        return $wert !== '' && \mb_strlen($wert) <= 200 ? $wert : throw new InvalidArgumentException("{$feld}: Gib 1 bis 200 Zeichen an.");
    }

    private static function datum(string $wert, string $feld): string
    {
        $tag = DateTimeImmutable::createFromFormat('!Y-m-d', $wert);

        return $tag !== false && $tag->format('Y-m-d') === $wert ? $wert : throw new InvalidArgumentException("{$feld}: Gib ein Datum an.");
    }

    private static function json(mixed $wert): string
    {
        return \json_encode($wert, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    private static function zufall(): string
    {
        return self::b64(\random_bytes(24));
    }

    private static function b64(string $bytes): string
    {
        return \rtrim(\strtr(\base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unb64(string $text): string
    {
        return (string)\base64_decode(\strtr($text, '-_', '+/'), true);
    }

    /** Aus demselben Text wird immer dieselbe UUID (Version 8). */
    private static function uuid(string $text): string
    {
        $hex = \substr(\hash('sha256', 'buergerportal:' . $text), 0, 32);
        $hex[12] = '8';
        $hex[16] = \dechex(8 | (\hexdec($hex[16]) & 3));

        return \implode('-', [\substr($hex, 0, 8), \substr($hex, 8, 4), \substr($hex, 12, 4), \substr($hex, 16, 4), \substr($hex, 20)]);
    }
}

/** Die Gegenseite ist gerade nicht erreichbar. Alles bleibt liegen und geht beim nächsten Lauf hinaus. */
final class Stoerung extends RuntimeException
{
}

/** Die Gegenseite hat diesen einen Aufruf abgelehnt. Jemand im Amt muss ihn ansehen. */
final class Ablehnung extends RuntimeException
{
}

/** @param array<string, string> $kopf @return array{int, string} */
function buergerportalNetz(string $methode, string $ziel, string $koerper, array $kopf): array
{
    // Der Zugangsschlüssel geht nie unverschlüsselt über das Netz. Der eigene Rechner ist zum Ausprobieren erlaubt.
    if (\preg_match('#^(https://|http://(127\.0\.0\.1|localhost)[:/])#', $ziel) !== 1) {
        throw new Stoerung('Die Adresse muss mit https:// beginnen.');
    }
    $strom = @\fopen($ziel, 'r', false, \stream_context_create(['http' => [
        'method' => $methode, 'header' => \implode('', \array_map(static fn (string $n, string $w): string => "{$n}: {$w}\r\n", \array_keys($kopf), $kopf)), 'content' => $koerper, 'ignore_errors' => true, 'timeout' => 20, 'follow_location' => 0,
    ]]));
    if ($strom === false) {
        throw new Stoerung('Der Server deines Staates ist nicht erreichbar.');
    }
    \preg_match('/^HTTP\/\S+ (\d{3})/', (string)(\stream_get_meta_data($strom)['wrapper_data'][0] ?? ''), $m);

    return [(int)($m[1] ?? 500), (string)\stream_get_contents($strom, 16 * 1024 * 1024)];
}

function buergerportal(string $datei): Buergerportal
{
    $einstellungen = \json_decode((string)\file_get_contents($datei), true, 16, \JSON_THROW_ON_ERROR);
    \date_default_timezone_set($einstellungen['zeitzone'] ?? 'UTC');
    $einstellungen['datenbank'] = \dirname($datei) . '/' . $einstellungen['datenbank'];

    return new Buergerportal(new PDO('sqlite:' . $einstellungen['datenbank']), $einstellungen, buergerportalNetz(...), \time(...));
}

if (\PHP_SAPI === 'cli' && \realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $portal = buergerportal(\realpath($argv[1] ?? __DIR__ . '/einstellungen.json') ?: exit("Es fehlt die Datei mit den Einstellungen.\n"));
    $portal->abgleich();
    $lage = $portal->lage();
    echo $lage['stoerung'] === '' ? '' : $lage['stoerung'] . "\n";
    exit($lage['stoerung'] === '' ? 0 : 1);
}
