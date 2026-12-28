// Gemeinsames für die Tests: Beispiele laden, Beispielstaaten nachbauen, Instanzen starten und verbinden.
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after } from 'node:test';
import { lesen, TYP } from '../lib/jws.mjs';
import { abruf } from '../lib/netz.mjs';
import { serverStarten } from '../lib/server.mjs';
import { SPEZIFIKATION, Staat } from '../lib/staat.mjs';
import { zeit, zeittext } from '../lib/werte.mjs';

export const beispiel = (name) => JSON.parse(readFileSync(join(SPEZIFIKATION, 'examples', name + '.json'), 'utf8'));

const aufraeumen = [];
after(async () => {
  for (const tun of aufraeumen.reverse()) await tun();
});
export const spaeter = (tun) => aufraeumen.push(tun);

export function ordner() {
  const pfad = mkdtempSync(join(tmpdir(), 'spielwelt-'));
  spaeter(() => rmSync(pfad, { recursive: true, force: true }));
  return pfad;
}

/** Öffnet einen Staat und schließt ihn nach den Tests. */
export function oeffnen(pfad, umgebung) {
  const staat = new Staat(pfad, umgebung);
  spaeter(() => { try { staat.schliessen(); } catch { /* schon geschlossen */ } });
  return staat;
}

/**
 * Baut die Staaten der Beispiele mit ihren öffentlichen Testschlüsseln nach.
 * `welt.zeit` stellt die gemeinsame Uhr, `welt.netz` leitet Abrufe zum richtigen Staat.
 */
export function beispielwelt() {
  const daten = beispiel('schluessel');
  const welt = { jetzt: 0, staaten: {}, stelle: (text) => (welt.jetzt = zeit(text)) };
  welt.stelle('2027-01-15T10:00:00Z');
  const uhr = () => welt.jetzt;
  const holen = async (url, { methode = 'GET', koerper } = {}) => {
    const { host, pathname } = new URL(url);
    const staat = welt.staaten[host];
    if (!staat) throw new Error('nicht erreichbar');
    if (pathname === '/.well-known/mulink.json') return antwort(200, staat.hostdokument());
    if (methode === 'POST') { const e = await staat.posteingang.annehmen(koerper); return antwort(e.status, e.koerper); }
    throw new Error('nicht erreichbar');
  };
  for (const [adresse, d] of Object.entries(daten.states)) {
    const pfad = ordner();
    Staat.anlegen(pfad, { name: d.name, adresse }, { uhr }).schliessen();
    const staat = oeffnen(pfad, { uhr, holen });
    const { speicher } = staat;
    staat.id = d.id;
    for (const [k, w] of Object.entries({ id: d.id, akte: d.keyLog, profil: d.profile })) speicher.merken(k, w);
    staat.geheimnisseErsetzen({ root: Buffer.from(d.root.seedHex, 'hex'), k1: Buffer.from(d.k1.seedHex, 'hex') });
    speicher.merken('angebot', d.decoded.payload.capabilities.map((c) => c.id).filter((id) => staat.arten[id]));
    speicher.tun('DELETE FROM teilnehmer');
    for (const t of daten.entities.filter((x) => x.id.startsWith(d.id + '.'))) {
      speicher.tun('INSERT INTO teilnehmer (id, lokal, art, name) VALUES (?, ?, ?, ?)', t.id, t.address.split('@')[0], t.kind, t.name);
    }
    welt.staaten[adresse] = staat;
  }
  return welt;
}

export function verbunden(...staaten) {
  for (const a of staaten) for (const b of staaten) {
    if (a !== b) a.speicher.tun('INSERT OR REPLACE INTO staaten (id, stand, profil, geladen) VALUES (?, ?, ?, ?)', b.id, 'connected', b.profil, a.uhr());
  }
}

export const antwort = (status, inhalt, kopf = {}) => ({ status, kopf, koerper: Buffer.from(typeof inhalt === 'string' ? inhalt : JSON.stringify(inhalt)) });

/** Öffnet die Quittung aus einer Antwort des Posteingangs. */
export const quittung = ({ koerper }) => lesen(koerper.receipt, TYP.quittung).inhalt;

/** Zwei oder mehr eigene Instanzen mit echtem HTTP auf dem eigenen Rechner. */
export async function instanz(name, wahl = {}) {
  const pfad = ordner();
  const port = wahl.port ?? (await freierPort());
  Staat.anlegen(pfad, { name, adresse: `127.0.0.1:${port}`, port, test: true, ...wahl }).schliessen();
  const i = { pfad, port, umgebung: wahl.umgebung ?? {} };
  i.start = async () => {
    i.staat = oeffnen(pfad, i.umgebung);
    i.server = await serverStarten(i.staat, { port });
    return i.staat;
  };
  i.stopp = async () => {
    i.server?.closeAllConnections();
    await new Promise((fertig) => (i.server ? i.server.close(fertig) : fertig()));
    i.server = undefined;
  };
  spaeter(i.stopp);
  await i.start();
  return i;
}

export async function freierPort() {
  const { createServer } = await import('node:net');
  return new Promise((ja) => {
    const s = createServer().listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => ja(port)); });
  });
}

/** Lässt mehrere Staaten so lange zustellen, bis nichts mehr fällig ist. */
export async function ruhe(...staaten) {
  for (let i = 0; i < 6; i++) for (const s of staaten) { await s.versand.zustellen(); await new Promise((f) => setTimeout(f, 5)); }
}

export const code = (erwartet) => (fehler) => fehler.code === erwartet || assert.fail(`${fehler.stack} statt ${erwartet}`);
export const letzte = (staat) => staat.vorgaenge.liste()[0];
export const ausgang = (staat, typ) => staat.speicher.alle('SELECT * FROM ausgang WHERE typ = ? ORDER BY reihe', typ);

/** Zwei verbundene Staaten mit gemeinsamer Uhr. `uhr.vor(n)` stellt sie n Sekunden weiter. */
export async function paar(...weitere) {
  const uhr = { versatz: 0, vor: (n) => (uhr.versatz += n) };
  const stoerung = {}; // Name des Staates: Funktion, die einen Abruf ersetzt
  const umgebung = (name) => ({
    uhr: () => Math.floor(Date.now() / 1000) + uhr.versatz,
    holen: (url, wahl) => (stoerung[name] ?? ((_, weiter) => weiter()))({ url, ...wahl }, () => abruf(url, { ...wahl, test: true })),
  });
  const instanzen = [];
  for (const name of ['Nord', 'Sued', ...weitere]) instanzen.push(await instanz(name, { umgebung: umgebung(name) }));
  const [a, b] = instanzen;
  const clara = a.staat.teilnehmerAnlegen('clara', 'Clara Nord');
  b.staat.teilnehmerAnlegen('milan', 'Milan Sued');
  a.staat.teilnehmerAnlegen('amt', 'Amt Nord', 'institution');
  b.staat.teilnehmerAnlegen('amt', 'Amt Sued', 'institution');
  b.staat.amtVergeben('milan', 'amt', 'Beamter');
  for (const x of instanzen.slice(1)) await verbinden(a, x);
  return { a, b, instanzen, uhr, stoerung, clara };
}

export async function verbinden(a, b) {
  await a.staat.verbinden(b.staat.adresse, 'Guten Tag');
  await ruhe(a.staat, b.staat);
  assert.equal(b.staat.partner(a.staat.id).stand, 'invited');
  b.staat.annehmen(a.staat.id);
  await ruhe(b.staat, a.staat);
  assert.equal(a.staat.partner(b.staat.id).stand, 'connected');
}

export const visum = (a, b) => a.staat.vorgaenge.eroeffnen('visa.application', {
  als: 'clara', beteiligte: { authority: [`amt@${b.staat.adresse}`] }, daten: { purpose: 'Besuch', arrival: '2027-02-10' },
});

/** Unterschreibt eine beliebige Nachricht und wirft sie ein, am eigenen Versand vorbei. Liefert die geöffnete Quittung oder den einfachen Fehler. */
export async function einwurf(von, an, type, body, rest = {}) {
  const jetzt = von.uhr();
  const message = von.unterschreiben(TYP.nachricht, { mulink: '1.0', id: crypto.randomUUID(), type, from: von.id, to: an.id, time: zeittext(jetzt), expires: zeittext(jetzt + 3600), body, ...rest });
  const antwort = await an.posteingang.annehmen(JSON.stringify({ message }));
  return antwort.koerper.receipt ? quittung(antwort) : antwort.koerper;
}

/** Unterschreibt einen beliebigen Schritt, ohne ihn zu prüfen. */
export const schrittVon = (staat, angaben) => staat.unterschreiben(TYP.schritt, {
  mulink: '1.0', step: crypto.randomUUID(), version: 1, author: staat.id, actor: { name: 'Probe', automated: true }, time: zeittext(staat.uhr()), ...angaben });
