// Spielt die Abläufe aus spec/examples gegen diese Umsetzung nach, mit der Uhr der Beispiele.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { belegPruefen } from '../lib/beleg.mjs';
import { lesen, TYP } from '../lib/jws.mjs';
import { beispiel, beispielwelt, quittung, verbunden } from './hilfe.mjs';

const ziel = (url) => new URL(url).host;

/** Schickt jede Anfrage eines Beispiels an unseren Posteingang und vergleicht die Quittung mit der erwarteten. */
async function nachspielen(welt, schritte, { vorher = {} } = {}) {
  for (const [i, { note, time, request, response }] of schritte.entries()) {
    welt.stelle(time);
    await vorher[i]?.();
    if (request.method !== 'POST') continue;
    const staat = welt.staaten[ziel(request.url)];
    const antwort = await staat.posteingang.annehmen(request.body);
    const erwartet = lesen(JSON.parse(response.body).receipt, TYP.quittung).inhalt;
    assert.equal(antwort.status, response.status, `${note} ${JSON.stringify(antwort.koerper).slice(0, 300)}`);
    assert.deepEqual(quittung(antwort), erwartet, note);
  }
}

test('verbindung.json', async () => {
  const welt = beispielwelt();
  const { 'navaria.example': navaria, 'sorben.example': sorben } = welt.staaten;
  await navaria.verbinden('sorben.example', 'Guten Tag aus Navaria.');
  assert.equal(navaria.partner(sorben.id).stand, 'requested');
  await nachspielen(welt, beispiel('verbindung').exchanges, { vorher: { 2: () => sorben.kennt(navaria.id) && sorben.partner(navaria.id).stand === 'invited' && sorben.annehmen(navaria.id) } });
  assert.equal(navaria.partner(sorben.id).stand, 'connected');
  assert.equal(sorben.partner(navaria.id).stand, 'connected');
});

test('fehler.json: jeder Fall mit Status, Kürzel und Unterschrift', async () => {
  const welt = beispielwelt();
  const { 'navaria.example': navaria, 'sorben.example': sorben } = welt.staaten;
  verbunden(navaria, sorben);
  const { cases } = beispiel('fehler');
  const inhalt = (fall) => lesen(JSON.parse(fall.request.body).message, TYP.nachricht).inhalt.body;
  const fall = (name) => cases.find((c) => c.name === name);
  const alsBekannt = (jws) => navaria.vorgaenge.uebernehmen(jws);
  const vorher = {
    // Sorben hat inzwischen eine Rückfrage gestellt. Eintrag 2 steht in der erwarteten Quittung.
    'veralteter-stand': () => {
      const { result } = lesen(JSON.parse(fall('veralteter-stand').response.body).receipt, TYP.quittung).inhalt;
      sorben.vorgaenge.uebernehmen(result.entries[0]);
    },
    luecke: () => alsBekannt(lesen(JSON.parse(fall('antrag').response.body).receipt, TYP.quittung).inhalt.result.entry),
    'zwei-fassungen': () => {
      for (const { jws } of sorben.vorgaenge.eintraege(lesen(inhalt(fall('luecke')).entry, TYP.eintrag).inhalt.case, 1)) alsBekannt(jws);
      alsBekannt(inhalt(fall('luecke')).entry);
    },
  };
  let erste;
  for (const f of cases) {
    welt.stelle(f.time);
    vorher[f.name]?.();
    const antwort = await welt.staaten[f.to].posteingang.annehmen(f.request.body);
    const unterschrieben = antwort.koerper.receipt !== undefined;
    const kuerzel = unterschrieben ? quittung(antwort).error?.code ?? null : antwort.koerper.error.code;
    assert.deepEqual({ status: antwort.status, code: kuerzel, signed: unterschrieben }, f.expected, `${f.name}: ${f.why}`);
    if (unterschrieben) {
      const erwartet = lesen(JSON.parse(f.response.body).receipt, TYP.quittung).inhalt;
      assert.deepEqual(quittung(antwort).result, erwartet.result, f.name);
    }
    if (f.name === 'gueltig') erste = antwort.koerper.receipt;
    if (f.name === 'wiederholt') assert.equal(antwort.koerper.receipt, erste, 'dieselbe Quittung Byte für Byte');
  }
  assert.ok(navaria.vorgaenge.liste()[0].angehalten, 'Bei zwei Fassungen hält Navaria den Vorgang an.');
  assert.equal(navaria.speicher.eine("SELECT count(*) AS n FROM ausgang WHERE typ = 'case.sync'").n, 1, 'Nach der Lücke fragt Navaria nach.');
});

test('visum.json: Antrag, Rückfrage, Erteilung, Widerruf, Abgleich', async () => {
  const welt = beispielwelt();
  const { 'navaria.example': navaria, 'sorben.example': sorben } = welt.staaten;
  verbunden(navaria, sorben);
  const b = beispiel('visum');
  const einlesen = (staat, i) => { // Den eigenen Teil des Beispiels übernimmt jede Seite aus den fertigen Einträgen.
    const { request, response } = b.exchanges[i];
    const { type, body } = lesen(JSON.parse(request.body).message, TYP.nachricht).inhalt;
    staat.vorgaenge.uebernehmen(type === 'case.entry' ? body.entry : lesen(JSON.parse(response.body).receipt, TYP.quittung).inhalt.result.entry);
  };
  await nachspielen(welt, b.exchanges, { vorher: {
    2: () => { einlesen(navaria, 1); einlesen(sorben, 2); },
    4: () => { einlesen(navaria, 3); einlesen(sorben, 4); },
    6: () => einlesen(sorben, 6),
  } });
  const v = navaria.vorgaenge.vorgang(b.case);
  assert.equal(v.stand.zustand, 'revoked');
  assert.equal(navaria.nachweise.liste('clara.degen')[0].status, 'revoked');
  const auskunft = lesen(sorben.nachweise.auskunft(lesen(b.credential, TYP.nachweis).inhalt.id), TYP.status).inhalt;
  assert.equal(auskunft.status, 'revoked');
});

test('vertrag.json: Änderung, Einigung, Unterschrift, Ratifikation, Vergleich', async () => {
  const welt = beispielwelt();
  const { 'navaria.example': navaria, 'sorben.example': sorben } = welt.staaten;
  verbunden(navaria, sorben);
  const b = beispiel('vertrag');
  const eintrag = (i) => {
    const { request, response } = b.exchanges[i];
    const { type, body } = lesen(JSON.parse(request.body).message, TYP.nachricht).inhalt;
    return type === 'case.entry' ? body.entry : lesen(JSON.parse(response.body).receipt, TYP.quittung).inhalt.result.entry;
  };
  const andere = (i) => (ziel(b.exchanges[i].request.url) === 'sorben.example' ? navaria : sorben);
  const vorher = Object.fromEntries(b.exchanges.slice(0, 8).map((_, i) => [i, () => {
    if (i > 0) andere(i - 1).vorgaenge.uebernehmen(eintrag(i - 1)); // Schritte von Sorben: Sorben bekommt den Eintrag aus der Quittung.
    if (andere(i) === navaria) navaria.vorgaenge.uebernehmen(eintrag(i)); // Navaria führt das Protokoll und nimmt eigene Schritte selbst auf.
  }]));
  // Die letzte Anfrage vergleicht alle gemeinsamen Vorgänge. Das Beispiel setzt den aus visum.json voraus.
  welt.stelle(b.exchanges.at(-1).time);
  for (const jws of beispiel('beleg-visum').entries) navaria.vorgaenge.uebernehmen(jws);
  await nachspielen(welt, b.exchanges, { vorher });
  assert.equal(navaria.vorgaenge.vorgang(b.case).stand.zustand, 'in_force');
});

test('wertpapierauftrag.json: ein Schritt mit concurrent überholt einen Eintrag', async () => {
  const welt = beispielwelt();
  const { 'navaria.example': navaria, 'sorben.example': sorben } = welt.staaten;
  verbunden(navaria, sorben);
  const b = beispiel('wertpapierauftrag');
  const ergebnis = (i) => lesen(JSON.parse(b.exchanges[i].response.body).receipt, TYP.quittung).inhalt.result.entry;
  const gesendet = (i) => lesen(JSON.parse(b.exchanges[i].request.body).message, TYP.nachricht).inhalt.body.entry;
  await nachspielen(welt, b.exchanges, { vorher: {
    1: () => { navaria.vorgaenge.uebernehmen(ergebnis(0)); sorben.vorgaenge.uebernehmen(gesendet(1)); },
    2: () => sorben.vorgaenge.uebernehmen(gesendet(3)),
    4: () => navaria.vorgaenge.uebernehmen(ergebnis(2)),
  } });
  assert.equal(navaria.vorgaenge.vorgang(b.case).stand.zustand, 'cancelled');
});

test('post.json: unbekannter Empfänger und amtliche Antwort', async () => {
  const welt = beispielwelt();
  verbunden(...Object.values(welt.staaten).slice(0, 2));
  await nachspielen(welt, beispiel('post').exchanges);
  assert.equal(welt.staaten['sorben.example'].post.liste()[0].attachments.length, 1);
  assert.equal(welt.staaten['navaria.example'].post.liste('clara.degen')[0].official, true);
});

test('ereignis.json: Abo, Anerkennung, Rückzug, Kursliste', async () => {
  const welt = beispielwelt();
  const { 'navaria.example': navaria, 'sorben.example': sorben } = welt.staaten;
  verbunden(navaria, sorben);
  const { exchanges } = beispiel('ereignis');
  const { body } = lesen(JSON.parse(exchanges[0].request.body).message, TYP.nachricht).inhalt;
  await nachspielen(welt, exchanges, { vorher: { 0: () => navaria.ereignisse.abonnieren(sorben.id, body.topics) } });
  assert.equal(navaria.ereignisse.anerkennung(sorben.id, navaria.id), 'recognized');
  assert.equal(navaria.ereignisse.liste().filter((e) => e.zurueckgezogen).length, 1);
  // Der Endpunkt des Herausgebers zeigt nur Öffentliches, das nicht zurückgezogen ist.
  for (const { jws, inhalt } of navaria.ereignisse.liste().reverse()) {
    sorben.speicher.tun('INSERT INTO ereignisse (herkunft, id, thema, sichtbar, zeit, ersetzt, jws) SELECT ?, ?, ?, ?, ?, ?, ?', sorben.id, inhalt.id, inhalt.topic, inhalt.visibility, welt.jetzt, inhalt.replaces ?? null, jws);
  }
  const erwartet = JSON.parse(exchanges.at(-1).response.body).events;
  assert.deepEqual(new Set(sorben.ereignisse.seite({ limit: '10' }).events), new Set(erwartet));
});

test('Belege: beide Beispiele sind gültig, jede Änderung fällt auf', () => {
  const { 'navaria.example': staat } = beispielwelt().staaten;
  const umgebung = { arten: staat.arten, schemas: staat.schemas };
  for (const name of ['beleg-visum', 'beleg-post']) {
    const datei = beispiel(name);
    const ergebnis = belegPruefen(datei, umgebung);
    assert.deepEqual(ergebnis.probleme, []);
    assert.ok(ergebnis.gueltig);

    const pfade = [['entries', 0], ['entries', 1], ['receipts', 0, 'message'], ['receipts', 0, 'receipt'], ['keyLogs', Object.keys(datei.keyLogs)[0], 0]];
    for (const pfad of pfade) {
      const kopie = structuredClone(datei);
      const letzter = pfad.at(-1);
      const ort = pfad.slice(0, -1).reduce((o, k) => o?.[k], kopie);
      if (typeof ort?.[letzter] !== 'string') continue;
      for (const stelle of [30, Math.floor(ort[letzter].length / 2), ort[letzter].length - 20]) {
        const alt = ort[letzter];
        ort[letzter] = alt.slice(0, stelle) + (alt[stelle] === 'A' ? 'B' : 'A') + alt.slice(stelle + 1);
        assert.equal(belegPruefen(kopie, umgebung).gueltig, false, `${name} ${pfad.join('.')} Stelle ${stelle}`);
        ort[letzter] = alt;
      }
    }
  }
  const visum = beispiel('beleg-visum');
  assert.equal(belegPruefen(visum, umgebung).stand.zustand, 'revoked');
  assert.equal(belegPruefen({ ...visum, entries: visum.entries.toSpliced(1, 1) }, umgebung).gueltig, false, 'ein Eintrag fehlt');
  assert.equal(belegPruefen({ ...visum, keyLogs: {} }, umgebung).gueltig, false, 'die Akten fehlen');
});
