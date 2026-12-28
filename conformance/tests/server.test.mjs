// Voller Lauf gegen einen richtigen Testserver und gegen Server mit verfälschten Antworten.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { readFileSync, rmSync, mkdtempSync } from 'node:fs';
import http from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it } from 'node:test';
import { themaPasst } from '../src/staat.mjs';
import { Umgebung } from '../src/umgebung.mjs';
import { Attrappe } from './attrappe.mjs';
import { HANDELN, pruefeAttrappe, spez } from './lauf.mjs';

const PROGRAMM = fileURLToPath(new URL('../pruefen.mjs', import.meta.url));
const starte = (...argumente) => new Promise((fertig) => {
  const p = spawn(process.execPath, [PROGRAMM, ...argumente]);
  let ausgabe = '';
  for (const strom of [p.stdout, p.stderr]) strom.on('data', (t) => (ausgabe += t));
  p.on('close', (code) => fertig({ code, ausgabe }));
});

describe('Serverprüfung', { concurrency: 4 }, () => {
  it('ein richtiger Server besteht alles, auch mit Handlungen der Gegenseite', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ handeln: true });
    assert.deepEqual(verfehlt(), []);
    // Die Tests kürzen die Wartezeit von 30 Sekunden. Genau das muss auffallen, sonst nichts.
    assert.deepEqual(verfehlt('SOLL'), ['zustellung.stiller.abstand']);
    assert.ok(bericht.pruefungen.length > 300);
  });

  it('ohne Handlungsbefehl werden diese Prüfungen übersprungen und nicht als bestanden gezählt', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe();
    assert.deepEqual(verfehlt(), []);
    assert.equal(bericht.pruefungen.find((p) => p.id === 'handlung.visum').ergebnis, 'übersprungen');
  });

  it('ohne Schnittstelle werden ihre Prüfungen übersprungen, mit falschem Zugangsschlüssel fällt schon der Zugang durch', async () => {
    const ergebnisse = ({ bericht }) => bericht.pruefungen.filter((p) => p.id.startsWith('schnittstelle.')).map((p) => p.ergebnis);
    const ohne = await pruefeAttrappe({ stufe: 'nachweise', optionen: { schnittstelle: undefined, zugangsschluessel: undefined } });
    assert.deepEqual([ohne.verfehlt(), ergebnisse(ohne)], [[], Array(6).fill('übersprungen')]);
    const falsch = await pruefeAttrappe({ stufe: 'nachweise', optionen: { zugangsschluessel: 'mulink_falsch' } });
    assert.deepEqual([falsch.verfehlt(), ergebnisse(falsch)], [['schnittstelle.zugang'], ['nicht bestanden', ...Array(5).fill('übersprungen')]]);
    assert.ok(!falsch.ausgabe.includes('mulink_falsch'));
  });

  it('nicht genannte Fähigkeiten werden übersprungen', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ faehigkeiten: [{ id: 'mail', versions: [1] }] });
    assert.deepEqual(verfehlt(), []);
    assert.equal(bericht.pruefungen.find((p) => p.id === 'events').ergebnis, 'übersprungen');
  });

  it('jede Prüfung nennt eine Fundstelle und hat eine eigene Kennung', async () => {
    const { bericht } = await pruefeAttrappe({ handeln: true });
    for (const p of bericht.pruefungen) assert.match(p.regel, /^\d\d\b/, p.id);
    const ids = bericht.pruefungen.map((p) => p.id);
    assert.deepEqual(ids.filter((id, n) => ids.indexOf(id) !== n), []);
  });

  it('das Programm schreibt JSON und endet mit 0 bei einem richtigen und mit 1 bei einem falschen Server', async () => {
    const ordner = mkdtempSync(join(tmpdir(), 'mulink-test-'));
    try {
      for (const [ausnahmen, code] of [[[], 0], [['ablauf'], 1]]) {
        const a = await Attrappe.starte({ spez, ausnahmen });
        const datei = join(ordner, `${code}.json`);
        const r = await starte('server', a.adresse, '--port', '0', '--stufe', 'kern', '--json', datei).finally(() => a.beende());
        assert.equal(r.code, code, r.ausgabe);
        const j = JSON.parse(readFileSync(datei, 'utf8'));
        assert.equal(j.ergebnis, code === 0 ? 'bestanden' : 'nicht bestanden');
        assert.equal(j.pruefungen.some((p) => p.art === 'MUSS' && p.ergebnis === 'nicht bestanden'), code === 1);
      }
    } finally {
      rmSync(ordner, { recursive: true });
    }
  });

  it('ein gescheiterter Annahmebefehl fällt auf', async () => {
    const { bericht } = await pruefeAttrappe({ handeln: true, stufe: 'kern', optionen: { 'annahme-befehl': 'exit 3' } });
    assert.match(bericht.pruefungen.find((p) => p.id === 'verbinden.annahme').grund, /endete mit 3/);
  });

  it('die freiwillige Handlung abgleich darf fehlen, jede andere nicht', async () => {
    for (const [handlung, id, ergebnis] of [['abgleich', 'abgleich.angabe', 'übersprungen'], ['ereignis', 'handlung.ereignis', 'nicht bestanden']]) {
      const { bericht, verfehlt } = await pruefeAttrappe({ handeln: true, optionen: { 'handlungs-befehl': `test "$PRUEF_HANDLUNG" != ${handlung} && ${HANDELN}` } });
      assert.equal(bericht.pruefungen.find((p) => p.id === id).ergebnis, ergebnis);
      if (handlung === 'abgleich') assert.deepEqual(verfehlt(), []);
    }
  });

  it('hält der Server ein abgelehntes Thema weiter für abonniert, fällt genau das auf, die Ausnahme ohne Abo ist eine eigene Prüfung', async () => {
    for (const [handeln, ergebnis] of [[false, 'übersprungen'], [true, 'bestanden']]) {
      const { bericht, verfehlt } = await pruefeAttrappe({ handeln, stufe: 'ereignisse', ausnahmen: ['abo-trotz-ablehnung'] });
      assert.deepEqual(verfehlt(), ['abo.abgelehnt']);
      assert.equal(bericht.pruefungen.find((p) => p.id === 'ereignis.anerkennung-ohne-abo').ergebnis, ergebnis);
    }
  });

  it('lehnt der Server ein Muster ab, darf dazu nichts ankommen', async () => {
    const vorher = (a) => (a.verweigert = (muster) => themaPasst(muster, 'news.article'));
    for (const [ausnahmen, erwartet] of [[[], []], [['abgelehnt-sendet'], ['abo.abgelehnt-herausgeber']]]) {
      const { bericht, verfehlt } = await pruefeAttrappe({ handeln: true, stufe: 'ereignisse', vorher, ausnahmen });
      assert.deepEqual(verfehlt(), erwartet);
      assert.equal(bericht.pruefungen.find((p) => p.id === 'abo.abgelehnt-herausgeber').ergebnis, erwartet.length === 0 ? 'bestanden' : 'nicht bestanden');
    }
  });

  it('beendet der Server ein Abo von sich aus, gilt das für jedes Muster, das sich damit überschneidet', async () => {
    for (const [ausnahmen, erwartet] of [[[], []], [['sperre-genau'], ['abo.sperre', 'abo.abgelehnt-herausgeber']], [['abgelehnt-sendet'], ['abo.abgelehnt-herausgeber']]]) {
      const { bericht, verfehlt } = await pruefeAttrappe({ handeln: true, stufe: 'ereignisse', ausnahmen });
      assert.deepEqual(verfehlt(), erwartet);
      for (const id of ['abo.sperre', 'abo.abgelehnt-herausgeber']) assert.equal(bericht.pruefungen.find((p) => p.id === id).ergebnis, erwartet.includes(id) ? 'nicht bestanden' : 'bestanden');
    }
  });

  it('eine Behörde oder ein Empfänger, den es nicht gibt, ergibt vor der ersten Prüfung eine Meldung und 2', async () => {
    const a = await Attrappe.starte({ spez });
    try {
      for (const [option, wert, meldung] of [
        ['--behoerde', `gibt.es.nicht@${a.adresse}`, /gibt es beim geprüften Staat nicht/], ['--empfaenger', `gibt.es.nicht@${a.adresse}`, /gibt es beim geprüften Staat nicht/], ['--behoerde', `${a.id}.gibtesnicht234567`, /gibt es beim geprüften Staat nicht/],
        ['--behoerde', 'einwanderungsamt@anderswo.example', /keine Adresse und keine Kennung/], ['--empfaenger', 'clara.degen', /keine Adresse und keine Kennung/],
      ]) {
        const r = await starte('server', a.adresse, '--port', '0', '--stufe', 'kern', option, wert);
        assert.equal(r.code, 2, r.ausgabe);
        assert.match(r.ausgabe, meldung);
        assert.ok(r.ausgabe.includes(`${option}: ${wert}`), r.ausgabe);
        assert.doesNotMatch(r.ausgabe, /MUSS|\bat .*\.mjs/);
      }
    } finally {
      await a.beende();
    }
  });

  it('Behörde und Empfänger lassen sich als Adresse, Kennung oder Adresse des Staates nennen, auch wenn sie nicht gelistet sind', async () => {
    for (const [behoerde, empfaenger, amt, figur] of [
      [(a) => a.kurzform(a.amt).address, (a) => `heimlich@${a.adresse}`, 'Einwanderungsamt', 'Heimliche Figur'], [(a) => a.adresse, (a) => a.figur.id, 'Attrappe', 'Clara Degen'],
    ]) {
      const optionen = {};
      const { bericht, verfehlt } = await pruefeAttrappe({ stufe: 'post,vorgaenge', optionen, vorher: (a) => Object.assign(optionen, { behoerde: behoerde(a), empfaenger: empfaenger(a) }) });
      assert.deepEqual(verfehlt(), []);
      assert.match(bericht.pruefungen.find((p) => p.id === 'visum.antrag').titel, new RegExp(amt));
      assert.match(bericht.pruefungen.find((p) => p.id === 'post.gueltig').titel, new RegExp(figur));
    }
  });

  it('antwortet das Verzeichnis fehlerhaft, melden das die Prüfungen', async () => {
    const optionen = {};
    const { bericht, verfehlt } = await pruefeAttrappe({
      stufe: 'vorgaenge', optionen, vorher: (a) => {
        optionen.behoerde = a.kurzform(a.amt).address;
        a.verfaelsche = (e) => (e.koerper.entity ? { ...e, koerper: { entity: `${e.koerper.entity.slice(0, -86)}${'A'.repeat(86)}` } } : e);
      },
    });
    assert.ok(verfehlt().includes('teilnehmer.behoerde'));
    assert.equal(bericht.pruefungen.find((p) => p.id === 'visum').ergebnis, 'übersprungen');
  });

  it('der örtliche Modus nennt http:// für beide Seiten, auch bei fremder --adresse', async () => {
    const a = await Attrappe.starte({ spez });
    const r = await starte('server', a.adresse, '--port', '0', '--stufe', 'kern', '--adresse', 'pruefung.example', '--wartezeit', '1').finally(() => a.beende());
    assert.match(r.ausgabe, /Die Prüfstaaten nennen Adressen unter http:\/\/pruefung\.example\./);
    assert.match(r.ausgabe, /Örtlicher Modus: Beide Seiten verwenden http:\/\//);
  });

  it('langes Warten sammelt keine Zuhörer an', async () => {
    const u = new Umgebung({ spez, adresse: '127.0.0.1:1', lokal: true, port: 0, lauschen: '127.0.0.1', optionen: {} });
    await u.starte();
    try {
      const warten = u.warteAufNachricht(null, 'gibt.es.nicht', 1300);
      await new Promise((r) => { setTimeout(r, 1200); });
      assert.equal(u.gegenstelle.listenerCount('anfrage'), 1);
      assert.equal(await warten, null);
      assert.equal(u.gegenstelle.listenerCount('anfrage'), 0);
    } finally {
      await u.beende();
    }
  });

  it('kein Prüfstaat schickt mehr Nachrichten in einer Minute, als ein Server annehmen soll', async () => {
    const zeiten = [];
    const server = http.createServer((q, a) => {
      zeiten.push(Date.now());
      a.writeHead(503).end();
    });
    await new Promise((r) => { server.listen(0, '127.0.0.1', r); });
    const u = new Umgebung({ spez, adresse: '127.0.0.1:1', lokal: true, port: 0, lauschen: '127.0.0.1', optionen: {} });
    Object.assign(u, { ziel: { profil: { endpoints: { inbox: `http://127.0.0.1:${server.address().port}/` } } } });
    Object.assign(u.drossel, { zahl: 5, fenster: 400 });
    await Promise.all(['a', 'b'].flatMap((from) => Array.from({ length: 12 }, () => u.poste('{}', { nachricht: { from, type: 'x' } }))));
    server.close();
    assert.equal(zeiten.length, 24);
    // Zwei Absender mit je 5 Nachrichten in 400 Millisekunden
    assert.ok(zeiten.filter((z) => z < zeiten[0] + 300).length <= 10);
    assert.ok(zeiten.at(-1) - zeiten[0] >= 700);
  });

  it('eine Webseite ohne µLink besteht nicht', async () => {
    const server = http.createServer((q, a) => a.writeHead(200, { 'Content-Type': 'text/html' }).end('<h1>Hallo</h1>'));
    await new Promise((r) => { server.listen(0, '127.0.0.1', r); });
    const r = await starte('server', `127.0.0.1:${server.address().port}`, '--port', '0');
    server.close();
    assert.equal(r.code, 1, r.ausgabe);
  });
});
