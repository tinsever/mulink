// Prüft spec/examples mit der eigenen Rechnung: Werte, Unterschriften, Akten, Abläufe, Fehlerfälle und Belege.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import {
  base32, base64url, fingerabdruck, gleich, liesZeit, pruefsumme, sha256, staatsadresse, staatskennung, staatVon, teilnehmeradresse, unterschied,
} from './werte.mjs';
import { liesJson, ohneNull } from './json.mjs';
import { pruefeMitAkte, schluesselpaar, unterschreibeBytes, zerlege } from './jws.mjs';
import { pruefeAkte } from './akte.mjs';
import { findeStaat, pruefeProfil } from './auffinden.mjs';
import { pruefeBeschreibung, pruefeWert } from './vorgang.mjs';
import { pruefeBeleg } from './beleg.mjs';
import { Staat } from './staat.mjs';

/** Schema und maßgeblicher Zeitpunkt je JWS-Typ (02, Abschnitt 2) */
const ARTEN = {
  'mulink-keys+jws': ['key-entry', 'time', false], 'mulink-profile+jws': ['profile', 'time', true], 'mulink-entity+jws': ['entity', 'time', true],
  'mulink-message+jws': ['message', 'time', true], 'mulink-receipt+jws': ['receipt', 'time', true], 'mulink-status+jws': ['credential-status', 'checkedAt', true],
  JWT: ['id-token', 'iat', true], 'mulink-step+jws': ['step', 'time', false], 'mulink-entry+jws': ['entry', 'time', false], 'mulink-event+jws': ['event', 'time', false],
  'mulink-credential+jws': ['credential', 'issuedAt', false],
};
const istJws = (w) => typeof w === 'string' && /^eyJ[A-Za-z0-9_-]*\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/.test(w);

/** Alle JWS in einem Wert mit ihrem Pfad, auch ineinander verschachtelte. */
function* jwsIn(wert, pfad = '') {
  if (istJws(wert)) {
    let teile;
    try {
      teile = zerlege(wert);
    } catch {
      return;
    }
    yield { pfad, jws: wert, teile };
    yield* jwsIn(teile.inhalt, pfad);
  } else if (typeof wert === 'object' && wert !== null) {
    for (const [k, w] of Object.entries(wert)) yield* jwsIn(w, pfad === '' ? k : `${pfad}.${k}`);
  }
}

/** Ersetzt jedes JWS durch seinen Inhalt, damit die Reihenfolge der Schlüssel beim Vergleich keine Rolle spielt. */
function aufgeklappt(wert) {
  if (istJws(wert)) {
    try {
      return aufgeklappt(zerlege(wert).inhalt);
    } catch {
      return wert;
    }
  }
  if (Array.isArray(wert)) return wert.map(aufgeklappt);
  if (typeof wert === 'object' && wert !== null) return Object.fromEntries(Object.entries(wert).map(([k, w]) => [k, aufgeklappt(w)]));
  return wert;
}

const parameter = (url) => new URL(url).searchParams;

export async function pruefeBeispiele(bericht, spez) {
  const schluessel = spez.beispiel('schluessel');
  const paare = new Map();
  const akten = new Map();
  for (const [adresse, s] of Object.entries(schluessel.states)) {
    for (const k of [s.root, s.k1]) paare.set(k.kid, schluesselpaar(Buffer.from(k.seedHex, 'hex')));
    paare.set(adresse, s);
  }
  await werte(bericht, spez, schluessel, paare, akten);
  await schluesselwechsel(bericht, spez, paare);

  /** Baut die drei Staaten der Beispiele im Speicher nach. */
  const baue = (verbunden, zeit) => {
    const uhr = { jetzt: zeit };
    const staaten = new Map();
    for (const [adresse, s] of Object.entries(schluessel.states)) {
      const p = s.decoded.payload;
      const staat = new Staat({
        spez, name: s.name, adresse, uhr: () => uhr.jetzt, stamm: paare.get(s.root.kid), akte: s.keyLog, paare: { k1: paare.get(s.k1.kid) }, faehigkeiten: p.capabilities, endpunkte: p.endpoints,
        maxBytes: p.limits?.maxMessageBytes, aufloesen: async (gesucht) => pruefeProfil(schluessel.states[gesucht].profile, { schemata: spez.schemata }),
      });
      staat.teilnehmer.clear();
      for (const e of schluessel.entities.filter((x) => staatVon(x.id) === staat.id)) staat.neuerTeilnehmer({ id: e.id, name: e.name, adresse: e.address.split('@')[0], art: e.kind });
      staaten.set(adresse, staat);
    }
    if (verbunden) {
      for (const [a, b] of [['navaria.example', 'sorben.example'], ['sorben.example', 'navaria.example']]) {
        const bekannt = pruefeProfil(schluessel.states[b].profile, { schemata: spez.schemata });
        staaten.get(a).partner.set(bekannt.profil.id, { id: bekannt.profil.id, stand: 'connected', abos: new Set(), meineAbos: new Set(), ...bekannt });
      }
    }
    return { uhr, staaten, wartend: [], nachKennung: new Map([...staaten.values()].map((s) => [s.id, s])) };
  };

  bericht.gruppe('Abläufe');
  // Die Dateien ab visum setzen einander fort: vertrag.json fragt am Ende auch nach dem Vorgang aus visum.json.
  const gemeinsam = baue(true, 0);
  for (const name of ['verbindung', 'visum', 'vertrag', 'wertpapierauftrag', 'post', 'ereignis', 'anmeldung']) await ablauf(bericht, spez, name, { akten, paare, welt: name === 'verbindung' ? baue(false, 0) : gemeinsam, schluessel });
  await anmeldung(bericht, spez, akten);
  await fehlerfaelle(bericht, spez, baue);

  bericht.gruppe('Belege');
  for (const name of ['beleg-visum', 'beleg-post']) {
    await bericht.pruefe(`beispiele.${name}`, `${name}.json ist ein gültiger Beleg`, '09, Abschnitt 5', (p) => {
      const text = readFileSync(join(spez.ordner, 'examples', `${name}.json`), 'utf8');
      const ergebnis = pruefeBeleg(text, spez);
      p.leer(ergebnis.schritte.flatMap((s) => s.probleme), 'Der Beleg ist ungültig');
    });
    await bericht.pruefe(`beispiele.${name}.geaendert`, `${name}.json fällt nach einer Änderung in jedem JWS auf`, '09, Abschnitt 5', (p) => {
      const original = JSON.parse(readFileSync(join(spez.ordner, 'examples', `${name}.json`), 'utf8'));
      const stellen = [...original.entries.map((_, i) => ['entries', i]), ...original.receipts.flatMap((_, i) => [['receipts', i, 'message'], ['receipts', i, 'receipt']]), ...Object.keys(original.keyLogs).map((k) => ['keyLogs', k, 0])];
      for (const stelle of stellen) {
        const kopie = structuredClone(original);
        const ziel = stelle.slice(0, -1).reduce((o, k) => o[k], kopie);
        const jws = ziel[stelle.at(-1)];
        const mitte = Math.floor(jws.split('.')[0].length + 1 + jws.split('.')[1].length / 2);
        ziel[stelle.at(-1)] = jws.slice(0, mitte) + (jws[mitte] === 'A' ? 'B' : 'A') + jws.slice(mitte + 1);
        p.wahr(!pruefeBeleg(JSON.stringify(kopie), spez).gueltig, `Die Änderung an ${stelle.join('.')} blieb unbemerkt.`);
      }
    });
  }
  return bericht;
}

async function werte(bericht, spez, schluessel, paare, akten) {
  const w = spez.beispiel('werte');
  bericht.gruppe('Kennungen, Adressen, Zeiten und Felder');
  await bericht.pruefe('beispiele.werte.staatskennung', 'Staatskennung aus dem Stammschlüssel', '01, Abschnitt 2', (p) => {
    const stamm = Buffer.from(w.stateId.rootPublicHex, 'hex');
    p.gleich(sha256(stamm).toString('hex'), w.stateId.sha256Hex, 'SHA-256');
    p.gleich(sha256(stamm).subarray(0, 20).toString('hex'), w.stateId.first20BytesHex, 'Die ersten 20 Byte');
    p.gleich(base32(sha256(stamm).subarray(0, 20)), w.stateId.base32, 'Base32');
    p.gleich(staatskennung(stamm), w.stateId.stateId, 'Kennung');
  });
  await bericht.pruefe('beispiele.werte.base32', `Base32, ${w.base32.length} Werte`, '01, Abschnitt 2', (p) => w.base32.forEach((b) => p.gleich(base32(Buffer.from(b.ascii)), b.result, b.ascii)));
  await bericht.pruefe('beispiele.werte.fingerabdruck', 'Fingerabdruck', '02, Abschnitt 10', (p) => {
    p.gleich(sha256(w.fingerprint.hashed).subarray(0, 12).toString('hex'), w.fingerprint.first12BytesHex, 'Die ersten 12 Byte');
    p.gleich(fingerabdruck(w.fingerprint.stateId), w.fingerprint.fingerprint, 'Fingerabdruck');
  });
  for (const [id, titel, regel, liste, rechne] of [
    ['staatsadressen', 'Staatsadressen', '01, Abschnitt 4.1', w.stateAddresses, staatsadresse], ['teilnehmeradressen', 'Teilnehmeradressen', '01, Abschnitt 4.2', w.entityAddresses, teilnehmeradresse], ['zeiten', 'Zeitpunkte', '01, Abschnitt 5', w.times, liesZeit],
  ]) {
    await bericht.pruefe(`beispiele.werte.${id}`, `${titel}, ${liste.length} Werte`, regel, (p) => liste.forEach((x) => p.gleich(rechne(x.input), x.result, `Eingabe ${JSON.stringify(x.input)}`)));
  }
  await bericht.pruefe('beispiele.werte.felder', `Feldwerte, ${w.fields.length} Fälle`, '05, Abschnitt 2.5', (p) => w.fields.forEach((f) => p.gleich(pruefeWert(f.field, f.value) === null, f.valid, `${f.field.type} ${JSON.stringify(f.value)}`)));
  await bericht.pruefe('beispiele.vorgangsarten', `${spez.arten.size} Beschreibungen in types/ sind gültig`, '05, Abschnitt 2.6', (p) => {
    for (const art of spez.arten.values()) p.leer(pruefeBeschreibung(art, spez.schemata), art.type);
  });

  bericht.gruppe('Unterschriften und Schlüssel');
  await bericht.pruefe('beispiele.jws', 'Unterschrift Schritt für Schritt', '02, Abschnitt 3', (p) => {
    const s = Object.fromEntries(spez.beispiel('jws').steps.map((x) => [x.step, x.value]));
    p.gleich(base64url(s[1]), s[2], 'Schritt 2');
    p.gleich(base64url(s[3]), s[4], 'Schritt 4');
    p.gleich(`${s[2]}.${s[4]}`, s[5], 'Schritt 5');
    const unterschrift = unterschreibeBytes(s[5], schluesselpaar(Buffer.from(s[6], 'hex')));
    p.gleich(unterschrift.toString('hex'), s[7], 'Schritt 7');
    p.gleich(base64url(unterschrift), s[8], 'Schritt 8');
    p.gleich(`${s[5]}.${s[8]}`, s[9], 'Schritt 9');
    p.gleich(pruefsumme(s[9]), s[10], 'Schritt 10');
  });
  for (const [adresse, s] of Object.entries(schluessel.states)) {
    await bericht.pruefe(`beispiele.staat.${adresse}`, `${s.name}: Schlüssel, Kennung, Akte und Profil`, '02, Abschnitt 4 und 03, Abschnitt 2', (p) => {
      for (const k of [s.root, s.k1]) {
        p.gleich(paare.get(k.kid).oeffentlich.toString('hex'), k.publicHex, `Öffentlicher Schlüssel ${k.kid}`);
        p.gleich(paare.get(k.kid).text, k.public, `Base64url von ${k.kid}`);
      }
      p.gleich(staatskennung(paare.get(s.root.kid).oeffentlich), s.id, 'Kennung');
      p.gleich(fingerabdruck(s.id), s.fingerprint, 'Fingerabdruck');
      const { profil, akte, teile } = pruefeProfil(s.profile, { schemata: spez.schemata });
      p.gleich(profil.address, adresse, 'Adresse');
      p.wahr(gleich(teile.inhalt, s.decoded.payload) && gleich(teile.kopf, s.decoded.header), 'decoded passt nicht zum Profil.');
      p.wahr(gleich(profil.keyLog, s.keyLog), 'keyLog passt nicht zum Profil.');
      akten.set(s.id, akte);
    });
  }
}

async function schluesselwechsel(bericht, spez, paare) {
  const s = spez.beispiel('schluesselwechsel');
  let akte;
  await bericht.pruefe('beispiele.schluesselwechsel.akte', 'Akte mit Wechsel, Widerruf und neuem Stammschlüssel ist gültig', '02, Abschnitt 4', (p) => {
    akte = pruefeAkte(s.keyLog, s.state);
    for (const [name, kid] of [['k2SeedHex', 'k2'], ['k3SeedHex', 'k3']]) p.gleich(schluesselpaar(Buffer.from(s.secrets[name], 'hex')).text, akte.schluessel.get(kid)?.public, kid);
    p.wahr(gleich(s.keyLog.map((j) => zerlege(j).inhalt), s.decoded.map((d) => d.payload)), 'decoded passt nicht zur Akte.');
    p.gleich(schluesselpaar(Buffer.from(s.secrets.root2SeedHex, 'hex')).text, base64url(akte.stamm), 'Neuer Stammschlüssel');
  });
  await bericht.pruefe('beispiele.schluesselwechsel.faelle', `${s.checks.length} Unterschriften zu verschiedenen Zeitpunkten`, '02, Abschnitt 5', (p) => {
    p.wahr(akte !== undefined, 'Die Akte ist ungültig.');
    for (const fall of s.checks) {
      let ergebnis = 'ok';
      try {
        pruefeMitAkte(zerlege(fall.jws), akte, liesZeit(fall.time), fall.fresh);
      } catch (e) {
        ergebnis = e.code;
      }
      p.gleich(ergebnis, fall.result, fall.why);
    }
  });
  await bericht.pruefe('beispiele.schluesselwechsel.ungueltig', `${s.invalidKeyLogs.length} fehlerhafte Akten fallen auf`, '02, Abschnitt 4', (p) => {
    for (const fall of s.invalidKeyLogs) {
      let ergebnis = 'ok';
      try {
        pruefeAkte(fall.keyLog, fall.state);
      } catch (e) {
        ergebnis = e.code;
      }
      p.gleich(ergebnis, fall.result, fall.why);
    }
  });
}

/** Prüft alle JWS eines Austauschs: Typ, Schema, Schlüssel zum Zeitpunkt, decoded und eigene Unterschrift. */
function pruefeJws(p, spez, akten, paare, wert, decoded, wo) {
  const gefunden = [...jwsIn(wert)];
  for (const { pfad, jws, teile } of gefunden) {
    const [schema, feld, frisch] = ARTEN[teile.kopf.typ] ?? p.falsch(`${wo}, ${pfad}: Unbekannter Typ ${teile.kopf.typ}.`);
    p.leer(spez.schemata.pruefe('jws-header', teile.kopf), `${wo}, ${pfad}, Kopf`);
    p.leer(teile.maengel, `${wo}, ${pfad}`);
    const inhalt = ohneNull(teile.inhalt);
    p.leer(spez.schemata.pruefe(schema, inhalt), `${wo}, ${pfad}`);
    const zeit = typeof inhalt[feld] === 'number' ? inhalt[feld] : liesZeit(inhalt[feld]);
    const akte = akten.get(teile.staat) ?? p.falsch(`${wo}, ${pfad}: Unbekannter Staat ${teile.staat}.`);
    try {
      if (schema === 'key-entry') p.wahr(akte.liste.includes(jws), 'Der Eintrag steht nicht in der geprüften Akte.');
      else pruefeMitAkte(teile, akte, zeit, frisch);
    } catch (e) {
      p.falsch(`${wo}, ${pfad}: ${e.message}`);
    }
    p.gleich(base64url(unterschreibeBytes(teile.daten, paare.get(teile.kopf.kid))), jws.split('.')[2], `${wo}, ${pfad}: eigene Unterschrift`);
    if (decoded) p.wahr(gleich(decoded[pfad], { header: teile.kopf, payload: teile.inhalt }), `${wo}: decoded passt nicht zu ${pfad}.`);
  }
  if (decoded && !Array.isArray(decoded)) p.gleich(Object.keys(decoded).length, gefunden.length, `${wo}: Anzahl in decoded`);
}

const liesKoerper = (text) => (text === undefined ? undefined : liesJson(text).wert);

/** Schema für die Antwort eines Leseendpunkts */
const LESEN = [[/mulink\.json$/, 'host-document'], [/\/entities$/, 'responses#entity'], [/\/status$/, 'responses#status'], [/\/events$/, 'responses#events'], [/\/jwks$/, 'responses#jwks']];

async function ablauf(bericht, spez, name, { akten, paare, welt, schluessel }) {
  const beispiel = spez.beispiel(name);
  await bericht.pruefe(`beispiele.${name}.form`, `${name}: Form und Unterschriften aller Anfragen und Antworten`, '02, Abschnitt 3 und 04, Abschnitte 1 und 2', (p) => {
    for (const [n, x] of beispiel.exchanges.entries()) {
      const wo = `Austausch ${n + 1}`;
      const pfad = new URL(x.request.url).pathname;
      if (x.request.method === 'POST' && pfad.endsWith('/inbox')) pruefeJws(p, spez, akten, paare, liesKoerper(x.request.body), x.decoded?.request, `${wo}, Anfrage`);
      const antwort = liesKoerper(x.response.body);
      pruefeJws(p, spez, akten, paare, antwort, x.decoded?.response, `${wo}, Antwort`);
      const schema = pfad.endsWith('/inbox') ? 'responses#receipt' : LESEN.find(([m]) => m.test(pfad))?.[1];
      if (schema) p.leer(spez.schemata.pruefe(schema, antwort), `${wo}, Antwort`);
    }
  });
  if (name === 'anmeldung') return;
  await bericht.pruefe(`beispiele.${name}.ablauf`, `${name}: Die eigene Rechnung kommt zu denselben Antworten`, name === 'verbindung' ? '03, Abschnitt 4' : name === 'post' ? '06, Abschnitt 1' : name === 'ereignis' ? '06, Abschnitte 3 bis 7' : '05, Abschnitte 5 bis 8', async (p) => {
    for (const [n, x] of beispiel.exchanges.entries()) {
      welt.uhr.jetzt = liesZeit(x.time);
      const wo = `Austausch ${n + 1}`;
      const url = new URL(x.request.url);
      const empfaenger = welt.staaten.get(url.host);
      const antwort = liesKoerper(x.response.body);
      if (x.request.method === 'GET') {
        await vergleicheAbruf(p, spez, empfaenger, url, antwort, wo, schluessel);
        continue;
      }
      // Eigene Einträge des Empfängers, die in der Datei erst später ankommen, hat er selbst schon.
      const eintragIn = (wert) => [...jwsIn(wert)].find((j) => j.teile.kopf.typ === 'mulink-entry+jws' && j.teile.inhalt.host === empfaenger.id);
      const neuer = eintragIn(antwort)?.teile.inhalt;
      for (const spaeter of neuer ? beispiel.exchanges.slice(n + 1).filter((y) => y.request.method === 'POST') : []) {
        const e = eintragIn(liesKoerper(spaeter.request.body));
        const kopf = empfaenger.vorgaenge.get(neuer.case)?.stand.kopf;
        if (e?.teile.inhalt.case === neuer.case && e.teile.inhalt.seq < neuer.seq && e.teile.inhalt.seq === (kopf?.seq ?? 0) + 1) empfaenger.uebernimmEintrag(e.jws);
      }
      await vergleicheNachricht(p, spez, welt, empfaenger, x.request.body, x.response, wo);
    }
  });
}

async function vergleicheAbruf(p, spez, staat, url, antwort, wo, schluessel) {
  if (url.pathname.endsWith('mulink.json')) {
    const gefunden = await findeStaat(staat.adresse, async () => ({ status: 200, bytes: Buffer.from(JSON.stringify(antwort)) }), { schemata: spez.schemata });
    p.gleich(gefunden.jws, schluessel.states[staat.adresse].profile, `${wo}: Profil`);
    return;
  }
  const endpunkt = url.pathname.split('/').at(-1);
  if (endpunkt === 'entities') {
    const e = zerlege(antwort.entity).inhalt;
    p.gleich(e.address, `${parameter(url).get('name')}@${staat.adresse}`, `${wo}: Adresse`);
    p.gleich(staatVon(e.id), staat.id, `${wo}: Heimat`);
    return;
  }
  const eigen = staat.lies(endpunkt, url.searchParams).koerper;
  // next hat keine feste Form und darf auch auf der letzten Seite stehen (06, Abschnitt 4).
  const { next: _next, ...dort } = antwort;
  const anders = unterschied(aufgeklappt(eigen), aufgeklappt(dort));
  p.wahr(anders === null, `${wo}: Nach eigener Rechnung: ${anders}.`);
}

/** Trägt die Folgen beim Absender nach: Er kennt seine eigenen Einträge, Abos und offenen Anfragen. */
function vorDemSenden(sender, n) {
  const an = sender.partner.get(n.to);
  if (n.type === 'event.subscribe') n.body.topics.forEach((t) => an.meineAbos.add(t));
  if (n.type === 'case.entry') {
    const e = zerlege(n.body.entry).inhalt;
    if (!sender.vorgaenge.get(e.case)?.eintraege.some((x) => x.seq === e.seq)) {
      const schritt = zerlege(e.step).inhalt;
      if (schritt.author === sender.id) sender.uebernimmEintrag(n.body.entry);
    }
  }
  if (n.type === 'event.publish') sender.eigeneEreignisse.push({ jws: n.body.event, inhalt: zerlege(n.body.event).inhalt });
}

async function vergleicheNachricht(p, spez, welt, empfaenger, koerper, antwort, wo) {
  const anfrage = liesKoerper(koerper);
  let n = null;
  try {
    n = zerlege(anfrage.message).inhalt;
  } catch {
    // Fehlerfälle dürfen unlesbar sein.
  }
  const sender = n && welt.nachKennung.get(n.from);
  if (sender && antwort.status === 200) {
    if (n.type === 'link.request' && !sender.partner.has(n.to)) sender.partner.set(n.to, { id: n.to, stand: 'requested', abos: new Set(), meineAbos: new Set(), ...(await sender.aufloesen(empfaenger.adresse)) });
    vorDemSenden(sender, n);
  }
  if (n?.type === 'link.accept' && sender) sender.partner.get(n.to).stand = 'connected';
  const eigen = await empfaenger.empfange({ methode: 'POST', bytes: Buffer.from(koerper) });
  p.gleich(eigen.status, antwort.status, `${wo}: HTTP-Status`);
  const dort = liesKoerper(antwort.body);
  p.gleich(Object.keys(eigen.koerper)[0], Object.keys(dort)[0], `${wo}: Art der Antwort`);
  const auf = (k) => (k.receipt ? aufgeklappt(k.receipt) : k);
  const [a, b] = [auf(eigen.koerper), auf(dort)].map((x) => {
    const { message: _m, details: _d, ...fehler } = x.error ?? {};
    return { ...x, ...(x.error ? { error: fehler } : {}) };
  });
  const anders = unterschied(a, b);
  p.wahr(anders === null, `${wo}: Nach eigener Rechnung: ${anders}.`);
  // Weiter geht es mit den Bytes aus dem Beispiel, sonst passen spätere Prüfsummen nicht.
  const eintrag = dort.receipt && zerlege(dort.receipt).inhalt.result?.entry;
  if (eintrag) {
    const v = empfaenger.vorgaenge.get(zerlege(eintrag).inhalt.case);
    v.eintraege.at(-1).jws = eintrag;
    v.eintraege.at(-1).digest = v.stand.kopf.digest = pruefsumme(eintrag);
    if (sender && sender !== empfaenger) welt.wartend.push([sender, eintrag]);
    empfaenger.nachrichten.set(`${n.from}|${n.id}`, { digest: pruefsumme(anfrage.message), jws: dort.receipt });
  }
  // Einträge aus Quittungen können frühere überholen. Sie warten, bis die Lücke geschlossen ist.
  welt.wartend = welt.wartend.filter(([staat, jws]) => {
    try {
      staat.uebernimmEintrag(jws);
      return false;
    } catch (e) {
      if (e.code !== 'gap') throw e;
      return true;
    }
  });
}

async function anmeldung(bericht, spez, akten) {
  const a = spez.beispiel('anmeldung');
  await bericht.pruefe('beispiele.anmeldung.ablauf', 'anmeldung: Anfrage, Rücksprung und Ausweis passen zusammen', '07, Abschnitte 8.1 bis 8.5', (p) => {
    const jetzt = liesZeit(a.exchanges[0].time);
    p.leer(spez.schemata.pruefe('client-metadata', a.clientMetadata), 'Beschreibung des Dienstes');
    const frage = parameter(a.authorizationRequest);
    p.gleich(frage.get('response_type'), 'code', 'response_type');
    p.gleich(frage.get('client_id'), a.clientMetadata.client_id, 'client_id');
    p.wahr(a.clientMetadata.redirect_uris.includes(frage.get('redirect_uri')), 'redirect_uri steht nicht in der Beschreibung.');
    p.gleich(frage.get('code_challenge_method'), 'S256', 'code_challenge_method');
    p.gleich(base64url(sha256(a.codeVerifier)), frage.get('code_challenge'), 'code_challenge');
    p.wahr(/^[A-Za-z0-9._~-]{43,128}$/.test(a.codeVerifier), 'code_verifier hat nicht die verlangte Form.');
    for (const [feld, wert] of Object.entries({ response_types_supported: ['code'], grant_types_supported: ['authorization_code'], subject_types_supported: ['public'], id_token_signing_alg_values_supported: ['EdDSA'], code_challenge_methods_supported: ['S256'], token_endpoint_auth_methods_supported: ['none'], authorization_response_iss_parameter_supported: true, client_id_metadata_document_supported: true })) {
      p.wahr(gleich(a.issuerMetadata[feld], wert), `${feld} im Dokument des Heimatstaats weicht ab.`);
    }
    for (const [was, url] of [['Zustimmung', a.authorizationResponse], ['Ablehnung', a.authorizationDenied]]) {
      const zurueck = parameter(url);
      p.gleich(zurueck.get('state'), frage.get('state'), `${was}: state`);
      p.gleich(zurueck.get('iss'), a.issuerMetadata.issuer, `${was}: iss`);
    }
    p.gleich(parameter(a.authorizationDenied).get('error'), 'access_denied', 'Ablehnung: error');
    const tausch = new URLSearchParams(a.exchanges[0].request.body);
    p.gleich(tausch.get('code'), parameter(a.authorizationResponse).get('code'), 'code');
    p.gleich(tausch.get('code_verifier'), a.codeVerifier, 'code_verifier');
    p.gleich(tausch.get('client_id'), a.clientMetadata.client_id, 'client_id beim Tausch');
    p.gleich(tausch.get('redirect_uri'), frage.get('redirect_uri'), 'redirect_uri beim Tausch');
    const teile = zerlege(liesKoerper(a.exchanges[0].response.body).id_token, 'JWT');
    const t = teile.inhalt;
    pruefeMitAkte(teile, akten.get(teile.staat), t.iat, true);
    p.gleich(t.iss, a.issuerMetadata.issuer, 'iss im Ausweis');
    p.gleich(t.aud, a.clientMetadata.client_id, 'aud');
    p.gleich(t.nonce, frage.get('nonce'), 'nonce');
    p.gleich(t.exp, t.iat + 300, 'exp');
    p.wahr(t.exp + 600 >= jetzt && t.iat - 600 <= jetzt, 'Der Ausweis gilt zu diesem Zeitpunkt nicht.');
    p.gleich(staatVon(t.sub), teile.staat, 'Heimat von sub');
    p.gleich(t.mulink_state, teile.staat, 'mulink_state');
    const jwks = liesKoerper(a.exchanges[1].response.body);
    const erwartet = [...akten.get(teile.staat).schluessel.values()].filter((k) => k.status !== 'revoked').map((k) => k.public).sort();
    p.wahr(gleich(jwks.keys.map((k) => k.x).sort(), erwartet), 'jwks nennt andere Schlüssel als die Akte.');
  });
}

async function fehlerfaelle(bericht, spez, baue) {
  const { cases } = spez.beispiel('fehler');
  bericht.gruppe('Fehlerfälle');
  const welt = baue(true, liesZeit(cases[0].time));
  const gesehen = [];
  for (const fall of cases) {
    const empfaenger = welt.staaten.get(fall.to);
    welt.uhr.jetzt = liesZeit(fall.time);
    // Die Datei zeigt nur die Nachrichten der Fehlerfälle. Was dazwischen geschah, trägt der Prüfer nach.
    const eigene = [...jwsIn(liesKoerper(fall.response.body))].filter((j) => j.teile.kopf.typ === 'mulink-entry+jws' && j.teile.inhalt.host === empfaenger.id);
    if (fall.name === 'veralteter-stand') eigene.forEach((j) => empfaenger.uebernimmEintrag(j.jws));
    if (fall.name === 'zwei-fassungen') gesehen.forEach((jws) => empfaenger.uebernimmEintrag(jws));
    await bericht.pruefe(`beispiele.fehler.${fall.name}`, fall.why, '04, Abschnitt 3', async (p) => {
      p.gleich(fall.response.status, fall.expected.status, 'Status in der Datei');
      await vergleicheNachricht(p, spez, welt, empfaenger, fall.request.body, fall.response, fall.name);
      const antwort = liesKoerper(fall.response.body);
      p.gleich(antwort.receipt !== undefined, fall.expected.signed, 'signed');
      const fehler = antwort.receipt ? zerlege(antwort.receipt).inhalt.error : antwort.error;
      p.gleich(fehler?.code ?? null, fall.expected.code, 'code');
    });
    if (fall.name === 'veralteter-stand') gesehen.push(...eigene.map((j) => j.jws));
    if (fall.name === 'luecke') gesehen.push(zerlege(liesKoerper(fall.request.body).message).inhalt.body.entry);
  }
}
