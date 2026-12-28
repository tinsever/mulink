#!/usr/bin/env node
// Prüft diese Spielwelt gegen eine laufende Instanz von µLink Standalone, über echtes HTTP auf dem eigenen Rechner.
//
//   node pruefung-gegenstelle.mjs --adresse 127.0.0.1:8165 --name Betreiber --kennwort <Kennwort> [--port 8168] [--schnell] [--server '<Befehl>']
//
// Mit --schnell entfällt die Probe, die 30 Sekunden wartet.
// Mit --server startet das Skript die Gegenstelle selbst. Nur dann kann es auch ihren Ausfall prüfen.
// Das Skript legt einen eigenen Wegwerfstaat an und auf der Gegenstelle neue Teilnehmer. Es lässt sich beliebig oft wiederholen.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { parseArgs } from 'node:util';
import { Oberflaeche } from './gegenstelle/oberflaeche.mjs';
import { auswerten, bestaetigungen } from './lib/auswertung.mjs';
import { belegPruefen } from './lib/beleg.mjs';
import { lesen, schluesselpaar, TYP, unterschreiben } from './lib/jws.mjs';
import { abruf, mitParametern, webadresse } from './lib/netz.mjs';
import { serverStarten } from './lib/server.mjs';
import { Staat } from './lib/staat.mjs';
import { spaeter, tilgungsplan } from './lib/kredit.mjs';
import { istObjekt, ohne, sha256, zeittext } from './lib/werte.mjs';

const { values: wahl } = parseArgs({ options: { adresse: { type: 'string' }, name: { type: 'string' }, kennwort: { type: 'string' }, port: { type: 'string', default: '8168' }, server: { type: 'string' }, schnell: { type: 'boolean' } } });
if (!wahl.adresse || !wahl.name || !(wahl.kennwort ?? process.env.GEGENSTELLE_KENNWORT)) {
  console.error('Aufruf: node pruefung-gegenstelle.mjs --adresse <Adresse> --name <Konto> --kennwort <Kennwort> [--port 8168] [--server <Befehl>]');
  process.exit(2);
}
const beginn = Date.now();
const lauf = Date.now().toString(36).slice(-5); // macht Namen auf der Gegenstelle eindeutig
const port = Number(wahl.port);
const ordner = mkdtempSync(join(tmpdir(), 'spielwelt-gegenstelle-'));

// ---- Der eigene Staat ----

let leitung = (_, weiter) => weiter(); // ersetzt einzelne Abrufe, um Störungen zu spielen
let stumm = false; // true: Anfragen verarbeiten, aber die Antwort verlieren
let wir, server;

async function hochfahren() {
  wir = new Staat(join(ordner, 'staat'), { holen: async (url, w) => leitung({ url, ...w }, () => abruf(url, { ...w, test: true })) });
  const { posteingang } = wir;
  const annehmen = posteingang.annehmen.bind(posteingang);
  posteingang.annehmen = async (koerper) => {
    const antwort = await annehmen(koerper);
    if (stumm) server.closeAllConnections();
    return antwort;
  };
  server = await serverStarten(wir, { port });
}

async function herunterfahren() {
  server.closeAllConnections();
  await new Promise((fertig) => server.close(fertig));
  await wir.fertig();
  wir.schliessen();
}

Staat.anlegen(join(ordner, 'staat'), { name: `Nodeland ${lauf}`, adresse: `127.0.0.1:${port}`, port, test: true }).schliessen();
await hochfahren();
wir.teilnehmerAnlegen('clara', 'Clara Node');
wir.teilnehmerAnlegen('amt', 'Einreiseamt Nodeland', 'institution');
wir.teilnehmerAnlegen('kontor', 'Kontor Nodeland', 'company');
wir.teilnehmerAnlegen('bank', 'Bank von Nodeland', 'bank');

// ---- Die Gegenstelle ----

const sie = new Oberflaeche(webadresse(wahl.adresse, true) + '/');
let gegen; // ihre Staatskennung

let ihrServer;
// Auch nach einem Abbruch bleiben weder Server noch Ordner übrig.
process.on('exit', () => {
  if (ihrServer) process.kill(-ihrServer.pid, 'SIGTERM');
  rmSync(ordner, { recursive: true, force: true });
});
for (const zeichen of ['SIGINT', 'SIGTERM']) process.on(zeichen, () => process.exit(1));
/** Startet den Server der Gegenstelle in einer eigenen Prozessgruppe und wartet, bis er antwortet. */
async function gegenstelleStarten() {
  if (!wahl.server) return;
  const prozess = spawn('/bin/sh', ['-c', wahl.server], { detached: true, stdio: 'ignore' });
  prozess.once('exit', () => { if (ihrServer === prozess) ihrServer = undefined; });
  ihrServer = prozess;
  for (let i = 0; i < 100; i++) {
    if (await fetch(webadresse(wahl.adresse, true) + '/.well-known/mulink.json').then(async (r) => (await r.arrayBuffer(), r.ok)).catch(() => false)) return;
    await pause(100);
  }
  throw new Error('Die Gegenstelle antwortet nach dem Start nicht.');
}
async function gegenstelleBeenden() {
  if (!ihrServer) return;
  const ende = new Promise((fertig) => ihrServer.once('exit', fertig));
  process.kill(-ihrServer.pid, 'SIGTERM'); // nur die eigene Prozessgruppe
  await ende;
}

const pause = (ms) => new Promise((fertig) => setTimeout(fertig, ms));

/** Stellt auf beiden Seiten zu, bis die Bedingung erfüllt ist. */
async function bis(was, bedingung, sekunden = 8) {
  const ende = Date.now() + sekunden * 1000;
  for (;;) {
    await wir.versand.zustellen();
    if (await bedingung()) return;
    if (Date.now() > ende) {
      const offen = wir.speicher.alle("SELECT typ, stand, fehler FROM ausgang WHERE stand != 'zugestellt' ORDER BY reihe DESC LIMIT 3").map((z) => `${z.typ} ${z.stand} ${z.fehler ?? ''}`);
      throw new Error(`Nicht eingetreten: ${was}. ${offen.join('; ')} ${wir.speicher.alle('SELECT text FROM meldungen ORDER BY nr DESC LIMIT 3').map((m) => m.text).join(' | ')}`);
    }
    await sie.arbeiten();
    await pause(50);
  }
}

const unser = (id) => wir.vorgaenge.vorgang(id);
const zustand = (id, api, name) => bis(`Vorgang ${id} ist auf beiden Seiten ${name}`, async () => {
  const [v, w] = [unser(id), await api.vorgang(id)];
  return v?.stand.zustand === name && w?.status === name && w.seq === v.stand.nr && !v.offen && !w.pending;
});
const tun = (id, aktion, daten, rest) => wir.vorgaenge.handeln(id, aktion, { daten, ...rest });
const letzte = (typ) => wir.speicher.alle('SELECT * FROM ausgang WHERE typ = ? AND an = ? ORDER BY reihe', typ, gegen).at(-1);
const einwerfen = async (jws) => JSON.parse((await abruf(wir.partner(gegen).profil.endpoints.inbox, { methode: 'POST', koerper: JSON.stringify({ message: jws }), test: true })).koerper);
const quittung = (antwort) => (antwort.receipt ? lesen(antwort.receipt, TYP.quittung).inhalt : antwort);

/** Unterschreibt eine Nachricht, ohne sie in den Ausgang zu legen. */
const nachricht = (type, body, rest = {}, staat = wir) => staat.unterschreiben(TYP.nachricht, {
  mulink: '1.0', id: crypto.randomUUID(), type, from: staat.id, to: gegen, time: zeittext(wir.uhr()), expires: zeittext(wir.uhr() + 3600), body, ...rest });

// ---- Ablauf ----

const ergebnisse = [];
async function pruefe(name, tun) {
  const start = Date.now();
  try {
    await tun();
    ergebnisse.push(true);
    console.log(`✔ ${name} (${Date.now() - start} ms)`);
  } catch (fehler) {
    ergebnisse.push(false);
    leitung = (_, weiter) => weiter();
    stumm = false;
    console.log(`✖ ${name}\n    ${String(fehler.stack ?? fehler).split('\n').filter((z) => !z.includes('node:internal')).slice(0, 16).join('\n    ')}`);
  }
}

async function schluss() {
  const warnungen = wir.speicher.alle('SELECT text FROM meldungen WHERE warnung = 1');
  if (warnungen.length) console.log('Warnungen bei uns:\n  ' + warnungen.map((w) => w.text).join('\n  '));
  await herunterfahren();
  await gegenstelleBeenden();
  const fehl = ergebnisse.filter((e) => !e).length;
  console.log(`\n${ergebnisse.length - fehl} von ${ergebnisse.length} Abläufen erfolgreich, ${Math.round((Date.now() - beginn) / 1000)} s`);
  process.exit(fehl ? 1 : 0);
}

await gegenstelleStarten();
await sie.anmelden(wahl.name, wahl.kennwort ?? process.env.GEGENSTELLE_KENNWORT);
let amt, werft, milan, staat;
const adressen = { amt: `amt-${lauf}@${wahl.adresse}`, werft: `werft-${lauf}@${wahl.adresse}`, milan: `milan-${lauf}@${wahl.adresse}` };
const hier = (name) => `${name}@${wir.adresse}`;

await pruefe('Verbinden: Einladung, Annahme, danach bestehen Abos in beide Richtungen', async () => {
  const p = await wir.verbinden(wahl.adresse, 'Prüfung');
  gegen = p.id;
  await bis('Anfrage zugestellt', () => letzte('link.request').stand === 'zugestellt');
  assert.equal(wir.partner(gegen).stand, 'requested');
  await sie.absenden(`verwaltung/partner/${wir.id}`, 'Annehmen');
  await bis('verbunden', () => wir.partner(gegen).stand === 'connected');
  await bis('Abo der Gegenstelle', () => wir.speicher.eine("SELECT 1 FROM abos WHERE richtung = 'bei uns'"));
});
if (!ergebnisse[0]) await schluss();

await pruefe('Teilnehmer und Anwendungen auf der Gegenstelle anlegen', async () => {
  amt = await sie.anwendung(`Amt ${lauf}`, await sie.teilnehmer('institution', `Einreiseamt ${lauf}`, `amt-${lauf}`));
  werft = await sie.anwendung(`Werft ${lauf}`, await sie.teilnehmer('company', `Werft ${lauf}`, `werft-${lauf}`));
  milan = await sie.anwendung(`Milan ${lauf}`, await sie.teilnehmer('person', `Milan ${lauf}`, `milan-${lauf}`));
  staat = await sie.anwendung(`Staat ${lauf}`, `${gegen}.state`);
  if (!wir.partner(gegen).profil.capabilities.some((c) => c.id === 'trade.order')) throw new Error('Schalte auf der Gegenstelle zuerst das Modul WiSim ein.');
  await sie.absenden('wirtschaft/einstellungen', 'Tiefe übernehmen', { preset: 'manual' });
});

await pruefe('Post hin und zurück, mit Anhang, als Antwort im selben Faden', async () => {
  const inhalt = Buffer.from('Grüße aus Nodeland');
  const id = await wir.post.senden({ von: 'clara', an: [adressen.amt], betreff: 'Anfrage', text: 'Guten Tag',
    anhaenge: [{ name: 'gruss.txt', mediaType: 'text/plain', size: inhalt.length, digest: sha256(inhalt), content: inhalt.toString('base64') }] });
  let post;
  await bis('Post angekommen', async () => (post = (await amt.hole('mail')).mail.find((m) => m.subject === 'Anfrage')));
  assert.equal(post.text, 'Guten Tag');
  assert.equal(post.attachments[0].digest, sha256(inhalt));
  await amt.sende('mail', { to: [hier('clara')], subject: 'Re: Anfrage', text: 'Willkommen', replyTo: post.mail, id: crypto.randomUUID() });
  await bis('Antwort angekommen', () => wir.post.liste('clara').some((m) => m.subject === 'Re: Anfrage'));
  const antwort = wir.post.liste('clara').find((m) => m.subject === 'Re: Anfrage');
  assert.deepEqual([antwort.thread, antwort.replyTo], [id, id]);
});

let visum;
await pruefe('Visum bei der Gegenstelle: Rückfrage, Antwort, Erteilung, Nachweis, Widerruf', async () => {
  visum = await wir.vorgaenge.eroeffnen('visa.application', { als: 'clara', beteiligte: { authority: [adressen.amt] }, daten: { purpose: 'Staatsbesuch', arrival: '2027-02-10' } });
  await zustand(visum, amt, 'submitted');
  await amt.handle(visum, 'ask', { question: 'Wo wohnen Sie?' });
  await zustand(visum, amt, 'question');
  tun(visum, 'answer', { answer: 'Im Hotel am Hafen.' });
  await bis('Antwort eingetragen', async () => (await amt.vorgang(visum)).seq === 3);
  await amt.handle(visum, 'grant', { validFrom: '2020-01-01', validUntil: '2099-12-31', conditions: 'Keine Arbeit' });
  await zustand(visum, amt, 'granted');
  const nachweis = wir.nachweise.liste('clara').find((n) => n.case === visum);
  assert.deepEqual([nachweis.kind, nachweis.claims.conditions], ['visa', 'Keine Arbeit']);
  assert.deepEqual(await wir.nachweise.pruefen(nachweis.jws).then((p) => [p.echt, p.gueltig, p.aktuell]), [true, true, true]);
  await amt.handle(visum, 'revoke', { reason: 'Einladung zurückgezogen' });
  await zustand(visum, amt, 'revoked');
  assert.equal(wir.nachweise.liste('clara').find((n) => n.case === visum).status, 'revoked');
  assert.equal((await wir.nachweise.pruefen(nachweis.jws)).gueltig, false);
});

let visumHier;
await pruefe('Visum bei uns: Antrag der Gegenstelle, Erteilung, sie prüft den Nachweis live, Widerruf', async () => {
  visumHier = (await milan.eroeffne('visa.application', { authority: [hier('amt')] }, { purpose: 'Studium', arrival: '2027-03-01' })).id;
  await zustand(visumHier, milan, 'submitted');
  tun(visumHier, 'grant', { validFrom: '2020-01-01', validUntil: '2099-12-31' });
  await zustand(visumHier, milan, 'granted');
  const { id, jws } = wir.nachweise.liste().find((n) => n.case === visumHier);
  const vorher = await milan.hole('credentials/' + id);
  assert.deepEqual([vorher.authentic, vorher.status, vorher.live], [true, 'valid', true]);
  tun(visumHier, 'revoke', { reason: 'Studium abgebrochen' });
  await zustand(visumHier, milan, 'revoked');
  assert.equal((await milan.hole('credentials/' + id)).status, 'revoked');
  assert.match((await sie.absenden('nachweise/pruefen', 'Prüfen', { code: jws })).lesbar, /widerrufen/i);
});

let vertrag;
await pruefe('Vertrag: verhandeln, Zustimmung verfällt bei neuer Fassung, unterschreiben, ratifizieren', async () => {
  vertrag = await wir.vorgaenge.eroeffnen('treaty', { als: 'staat', beteiligte: { party: [wahl.adresse] }, daten: { name: 'Fischereiabkommen', text: 'Alle dürfen fischen.' } });
  await bis('Entwurf da', async () => (await staat.vorgang(vertrag))?.seq === 1);
  tun(vertrag, 'agree');
  await bis('Zustimmung da', async () => (await staat.vorgang(vertrag)).seq === 2);
  await staat.handle(vertrag, 'revise', { name: 'Fischereiabkommen', text: 'Alle dürfen maßvoll fischen.' });
  await bis('neue Fassung eingetragen', () => unser(vertrag).stand.akte.text.includes('maßvoll'));
  assert.deepEqual(unser(vertrag).stand.zustimmungen, {});
  for (const aktion of ['agree', 'sign', 'ratify']) {
    tun(vertrag, aktion);
    await bis(`${aktion} bei uns`, async () => !unser(vertrag).offen && (await staat.vorgang(vertrag)).seq === unser(vertrag).stand.nr);
    const { seq } = await staat.handle(vertrag, aktion);
    await bis(`${aktion} dort`, async () => unser(vertrag).stand.nr > seq || !(await staat.vorgang(vertrag)).pending);
    await bis('gleicher Stand', async () => unser(vertrag).stand.nr === (await staat.vorgang(vertrag)).seq);
  }
  await zustand(vertrag, staat, 'in_force');
});

const geld = (amount) => ({ amount, currency: 'NOD', issuer: wir.id });
let bestellung;
await pruefe('Bestellung als Verkäufer: Angebot, Teillieferung, Fehlmenge, Rechnung, Teilzahlung', async () => {
  bestellung = (await werft.eroeffne('trade.order', { seller: [hier('kontor')] }, { items: [{ name: 'Segeltuch', quantity: '12.5', unit: 'Meter' }], decimals: 2 })).id;
  await zustand(bestellung, werft, 'submitted');
  const items = [{ name: 'Segeltuch', quantity: '12.5', unit: 'Meter', unitPrice: geld('3.33') }];
  tun(bestellung, 'quote', { items, netTotal: geld('41.63'), decimals: 2 });
  await zustand(bestellung, werft, 'quoted');
  await werft.handle(bestellung, 'accept');
  await zustand(bestellung, werft, 'confirmed');
  tun(bestellung, 'ship', { deliveryNote: 'LS-1', shipped: [{ position: 1, quantity: '10' }] });
  await zustand(bestellung, werft, 'in_delivery');
  await werft.handle(bestellung, 'receive', { deliveryNote: 'LS-1', received: [{ position: 1, quantity: '9.5' }] });
  await bis('Eingang eingetragen', () => unser(bestellung).stand.nr === 5);
  assert.throws(() => tun(bestellung, 'ship', { deliveryNote: 'LS-2', shipped: [{ position: 1, quantity: '3.1' }] }), { code: 'invalid_data' });
  tun(bestellung, 'ship', { deliveryNote: 'LS-2', shipped: [{ position: 1, quantity: '3' }] });
  await bis('zweite Lieferung da', async () => (await werft.vorgang(bestellung)).seq === 6);
  await werft.handle(bestellung, 'receive', { deliveryNote: 'LS-2', received: [{ position: 1, quantity: '3' }] });
  await bis('zweiter Eingang', () => unser(bestellung).stand.nr === 7);

  const rechnung = await wir.vorgaenge.eroeffnen('trade.invoice', { als: 'kontor', beteiligte: { recipient: [adressen.werft] }, related: bestellung, daten: {
    number: `R-${lauf}`, order: bestellung, invoiceDate: '2027-01-10', decimals: 2, items: [{ position: 1, name: 'Segeltuch', quantity: '12.5', unit: 'Meter', unitPrice: geld('3.33'), net: geld('41.63'), taxRate: '7' }],
    netTotal: geld('41.63'), taxes: [{ rate: '7', base: geld('41.63'), amount: geld('2.91') }], taxTotal: geld('2.91'), total: geld('44.54') } });
  await zustand(rechnung, werft, 'issued');
  await werft.handle(rechnung, 'reportPayment', { paidAmount: geld('44.54'), method: 'cash' });
  await zustand(rechnung, werft, 'reported');
  tun(rechnung, 'confirmPartial', { receivedAmount: geld('40.00') });
  await zustand(rechnung, werft, 'issued');
  assert.throws(() => tun(rechnung, 'confirmPayment', { receivedAmount: geld('4.53') }), { code: 'invalid_data' });
  tun(rechnung, 'confirmPayment', { receivedAmount: geld('4.54') });
  await zustand(rechnung, werft, 'paid');
  tun(bestellung, 'complete');
  await zustand(bestellung, werft, 'completed');
});

let bestellungDort;
await pruefe('Bestellung als Käufer: Bestätigung, Lieferung, Eingang, Rechnung der Gegenstelle nachgerechnet', async () => {
  const preis = (amount) => ({ amount, currency: 'REF', issuer: gegen });
  bestellungDort = await wir.vorgaenge.eroeffnen('trade.order', { als: 'kontor', beteiligte: { seller: [adressen.werft] }, daten: {
    items: [{ name: 'Bootsreparatur', quantity: '2', unit: 'Stunde', unitPrice: preis('41.625'), service: true, category: 'services' }], decimals: 2, netTotal: preis('83.25') } });
  await zustand(bestellungDort, werft, 'submitted');
  await werft.handle(bestellungDort, 'confirm');
  await zustand(bestellungDort, werft, 'confirmed');
  await werft.handle(bestellungDort, 'ship', { deliveryNote: `W-${lauf}`, shipped: [{ position: 1, quantity: '2' }] });
  await zustand(bestellungDort, werft, 'in_delivery');
  tun(bestellungDort, 'receive', { deliveryNote: `W-${lauf}`, received: [{ position: 1, quantity: '2' }] });
  await bis('Eingang eingetragen', () => !unser(bestellungDort).offen && unser(bestellungDort).stand.nr === 4);
  const { id: rechnung } = await werft.eroeffne('trade.invoice', { recipient: [hier('kontor')] }, {
    number: `W-${lauf}`, order: bestellungDort, invoiceDate: '2027-01-10', decimals: 2, items: [{ position: 1, name: 'Bootsreparatur', quantity: '2', unitPrice: preis('41.625'), net: preis('83.25') }],
    netTotal: preis('83.25'), taxTotal: preis('0'), total: preis('83.25') }, { related: bestellungDort });
  await zustand(rechnung, werft, 'issued');
  assert.deepEqual(wir.vorgaenge.rechnungPruefen(rechnung), []);
  tun(rechnung, 'reportPayment', { paidAmount: preis('83.25'), method: 'cash' });
  await zustand(rechnung, werft, 'reported');
  await werft.handle(rechnung, 'confirmPayment', { receivedAmount: preis('83.25') });
  await zustand(rechnung, werft, 'paid');
});

const heute = zeittext(wir.uhr()).slice(0, 10);
let zentralbank, zentrale, taler, kontoClara, kontoWerft, altesLimit; // für die folgenden Abläufe
/** Setzt das Limit für alle Partnerstaaten, auf Wunsch nur für eine Bank. Liefert das bisherige. */
const limitSetzen = async (clearingLimit, bank) => {
  const [seite, knopf] = bank ? ['bank/banken/' + bank, 'Regeln speichern'] : ['bank/einstellungen', 'Grenzen speichern'];
  const bisher = (await sie.seite(seite)).text.match(/<input[^>]*name="clearingLimit"[^>]*>/)[0].match(/value="([^"]*)"/)?.[1] ?? '';
  await sie.absenden(seite, knopf, { clearingLimit });
  return bisher;
};
/** Claras Guthaben bei der Gegenstelle steht nur in ihrem Kontoauszug. */
const claraHat = async () => {
  const konto = wir.vorgaenge.liste().find((v) => v.art.type === 'bank.account');
  const { nr } = konto.stand;
  tun(konto.id, 'requestStatement', { requestedFrom: heute, requestedTo: heute });
  await bis('Kontoauszug da', () => unser(konto.id).stand.nr === nr + 2);
  return Number(unser(konto.id).stand.akte.balances?.[0]?.closing ?? 0);
};
const stand = async (nummer) => Number((await werft.hole('bank/accounts/' + nummer)).balances?.[0]?.amount ?? 0);
/** Überweist und wartet auf die Entscheidung der Gegenstelle. Liefert den Vorgang und das Ergebnis. */
async function ueberwiesen(an, amount, { als = 'clara', payerBank = 'bank', payee = 'clara', ...daten } = {}) {
  const id = await wir.vorgaenge.eroeffnen('payment.transfer', { als, beteiligte: { payerBank: [payerBank], payee: [payee], payeeBank: [zentralbank] }, daten: { amount, payeeAccount: an, purpose: 'Probe', ...daten }, related: daten.invoice ?? daten.loan });
  await bis('Überweisung entschieden', () => !unser(id).offen && ['completed', '_rejected'].includes(wir.vorgaenge.zustand(unser(id))));
  return { id, ergebnis: unser(id).stand.zustand ?? JSON.parse(letzte('case.step').fehler).code };
}
const ueberweisen = async (...wahl) => (await ueberwiesen(...wahl)).ergebnis;
/** Führt eine Aktion bei der Gegenstelle aus, von der wir eine Ablehnung erwarten. */
const abgelehnt = async (id, aktion, daten, als) => {
  tun(id, aktion, daten, { als });
  await bis('Schritt entschieden', () => !unser(id).offen);
  const { stand: s, fehler } = letzte('case.step');
  return s === 'zugestellt' ? 'accepted' : [JSON.parse(fehler).code, JSON.parse(fehler).details?.field].filter(Boolean).join(' ');
};

await pruefe('Überweisungen, die Gegenstelle mit Kontobuch, wir ohne: Prüfungen, Gutschrift, Abgleich der Rechnung', async () => {
  await sie.absenden('wirtschaft/einstellungen', 'Tiefe übernehmen', { preset: 'accounts' });
  if (!(await werft.hole('wisim')).currency) await sie.absenden('wirtschaft/einstellungen', 'Alles anlegen', { name: 'Referenztaler', code: 'REF' });
  const { currency: { currency, issuer }, banks: [{ id }] } = await werft.hole('wisim');
  zentralbank = id;
  zentrale = await sie.anwendung(`Zentralbank ${lauf}`, zentralbank);
  altesLimit = await limitSetzen('1000'); // vor der ersten Zahlung, siehe die Abläufe zum Verrechnungslimit
  taler = (amount) => ({ amount, currency, issuer });

  // Clara eröffnet ein Konto bei der Bank der Gegenstelle.
  const konto = await wir.vorgaenge.eroeffnen('bank.account', { als: 'clara', beteiligte: { bank: [zentralbank] }, daten: { accountKind: 'current', currency } });
  await bis('Konto eröffnet', () => unser(konto).stand.zustand === 'active');
  const nummer = kontoClara = unser(konto).stand.akte.accountNumber;
  const ergebnis = {
    'falsches Konto': await ueberweisen('GIBT ES NICHT', taler('5')), 'fremder Inhaber': await ueberweisen(nummer, taler('5'), { payee: 'kontor' }),
    'Betrag 0': await ueberweisen(nummer, taler('0.00')), 'zu viele Stellen': await ueberweisen(nummer, taler('5.001')),
    'erfundene Währung': await ueberweisen(nummer, { ...taler('5'), currency: 'XYZ' }), 'über dem Limit': await ueberweisen(nummer, taler('999999999')),
    'richtig, Nummer anders geschrieben': await ueberweisen(nummer.toLowerCase().replace(/ /g, '-'), taler('12.50')),
  };
  assert.deepEqual(ergebnis, { 'falsches Konto': 'unknown_recipient', 'fremder Inhaber': 'unknown_recipient', 'Betrag 0': 'invalid_data', 'zu viele Stellen': 'invalid_data',
    'erfundene Währung': 'rejected_by_policy', 'über dem Limit': 'limit_exceeded', 'richtig, Nummer anders geschrieben': 'completed' });
  tun(konto, 'requestStatement', { requestedFrom: heute, requestedTo: heute });
  await bis('Kontoauszug da', () => unser(konto).stand.akte.balances);
  assert.deepEqual(unser(konto).stand.akte.balances.map((b) => [b.asset, Number(b.closing)]), [[currency, 12.5]]);
  tun(konto, 'close');
  await bis('Schließen entschieden', () => !unser(konto).offen);
  assert.equal(JSON.parse(letzte('case.step').fehler ?? '{}').code, 'conflict', 'Ein Konto mit Guthaben lässt sich nicht schließen.');

  // Eine Rechnung der Gegenstelle per Überweisung bezahlen. Sie gleicht sie selbst ab (Abschnitt 4.1).
  const { id: kontoDort } = await werft.eroeffne('bank.account', { bank: [zentralbank] }, { accountKind: 'current', currency });
  await bis('Konto der Werft eröffnet', async () => (await werft.vorgang(kontoDort)).status === 'active');
  kontoWerft = (await werft.vorgang(kontoDort)).data.accountNumber;
  const summe = { netTotal: taler('30.00'), total: taler('30.00') };
  const { id: rechnung } = await werft.eroeffne('trade.invoice', { recipient: [hier('clara')] }, { number: `UE-${lauf}`, invoiceDate: heute, items: [{ name: 'Tau', quantity: '3', unitPrice: taler('10.00'), net: taler('30.00') }], ...summe,
    payeeBank: { id: zentralbank, name: 'Bank' }, payeeAccount: kontoWerft });
  await zustand(rechnung, werft, 'issued');
  assert.equal(await ueberweisen(kontoWerft, taler('10.00'), { payee: adressen.werft, invoice: rechnung }), 'completed');
  await bis('Teilzahlung abgeglichen', () => unser(rechnung).stand.akte.receivedAmount?.amount !== undefined);
  assert.equal(unser(rechnung).stand.zustand, 'issued');
  assert.equal(await ueberweisen(kontoWerft, taler('20.00'), { payee: adressen.werft, invoice: rechnung }), 'completed');
  await zustand(rechnung, werft, 'paid');
  assert.deepEqual((await werft.hole('bank/accounts/' + kontoWerft)).balances?.map((b) => Number(b.amount)), [30]);

  // Die Gegenstelle zahlt an uns. Hier entscheidet unsere Bank von Hand.
  await werft.sende('bank/transfers', { from: kontoWerft, to: 'NODE 1', bank: hier('bank'), payee: hier('kontor'), amount: taler('7.50'), purpose: `Zuschuss ${lauf}`, step: crypto.randomUUID() });
  const eingang = () => wir.vorgaenge.liste().find((v) => v.art.type === 'payment.transfer' && v.stand.akte.purpose === `Zuschuss ${lauf}`);
  await bis('Überweisung an uns', eingang);
  tun(eingang().id, 'credit');
  await zustand(eingang().id, werft, 'completed');
  assert.deepEqual((await werft.hole('bank/accounts/' + kontoWerft)).balances.map((b) => Number(b.amount)), [22.5]);
});

/** Eine Rechnung über eine Zeile ohne Steuer. */
const rechnungsdaten = (number, name, quantity, preis, summe, rest) => ({ number, invoiceDate: heute, decimals: 2, items: [{ ...(rest?.order && { position: 1 }), name, quantity, unit: 'Meter', unitPrice: taler(preis), net: taler(summe) }], netTotal: taler(summe), total: taler(summe), ...rest });

await pruefe('Wir kaufen bei der Gegenstelle: Bestellung, Lieferung, Rechnung, Überweisung. Nummer und Zahlung zählen einmal', async () => {
  const vorher = await stand(kontoWerft);
  const kauf = await wir.vorgaenge.eroeffnen('trade.order', { als: 'kontor', beteiligte: { seller: [adressen.werft] }, daten: { items: [{ name: 'Tau', quantity: '3', unit: 'Meter', unitPrice: taler('8.00') }], netTotal: taler('24.00'), decimals: 2 } });
  await zustand(kauf, werft, 'submitted');
  await werft.handle(kauf, 'confirm');
  await zustand(kauf, werft, 'confirmed');
  await werft.handle(kauf, 'ship', { deliveryNote: `K-${lauf}`, shipped: [{ position: 1, quantity: '1' }, { position: 1, quantity: '2' }] }); // zusammen 3
  await zustand(kauf, werft, 'in_delivery');
  assert.equal(await abgelehnt(kauf, 'receive', { deliveryNote: `K-${lauf}`, received: [{ position: 1, quantity: '2' }, { position: 1, quantity: '2' }] }), 'invalid_data received');
  tun(kauf, 'receive', { deliveryNote: `K-${lauf}`, received: [{ position: 1, quantity: '3' }] });
  await bis('Eingang eingetragen', () => !unser(kauf).offen && unser(kauf).stand.nr === 4);

  const stellen = async (number, rest) => (await werft.eroeffne('trade.invoice', { recipient: [hier('kontor')] }, rechnungsdaten(number, 'Tau', '3', '8.00', '24.00', { payeeBank: { id: zentralbank, name: 'Bank' }, payeeAccount: kontoWerft, ...rest }))).id;
  const rechnung = await stellen(`K-${lauf}`, { order: kauf });
  await assert.rejects(stellen(`K-${lauf}`), { details: { field: 'number' } });
  await zustand(rechnung, werft, 'issued');
  assert.deepEqual(wir.vorgaenge.rechnungPruefen(rechnung), []);
  const { id: zahlung, ergebnis } = await ueberwiesen(kontoWerft, taler('24.00'), { als: 'kontor', payee: adressen.werft, invoice: rechnung });
  assert.equal(ergebnis, 'completed');
  await zustand(rechnung, werft, 'paid');
  assert.equal(unser(rechnung).stand.akte.payment, zahlung);
  assert.equal(await stand(kontoWerft), vorher + 24);

  const zweite = await stellen(`K2-${lauf}`);
  await zustand(zweite, werft, 'issued');
  assert.equal(await abgelehnt(zweite, 'reportPayment', { paidAmount: taler('24.00'), method: 'transfer', payment: zahlung }), 'conflict payment');
  await werft.handle(zweite, 'cancel', { reason: 'Probe' });
  await zustand(zweite, werft, 'cancelled');
  tun(kauf, 'complete');
  await zustand(kauf, werft, 'completed');
});

await pruefe('Die Gegenstelle kauft bei uns: Bestellung, Lieferung, Rechnung, Überweisung, Bestätigung', async () => {
  const vorher = await stand(kontoWerft);
  const { id: verkauf } = await werft.eroeffne('trade.order', { seller: [hier('kontor')] }, { items: [{ name: 'Segeltuch', quantity: '2', unit: 'Meter', unitPrice: taler('3.25') }], netTotal: taler('6.50'), decimals: 2 });
  await zustand(verkauf, werft, 'submitted');
  tun(verkauf, 'confirm');
  await zustand(verkauf, werft, 'confirmed');
  tun(verkauf, 'ship', { deliveryNote: 'LS-9', shipped: [{ position: 1, quantity: '2' }] });
  await zustand(verkauf, werft, 'in_delivery');
  await werft.handle(verkauf, 'receive', { deliveryNote: 'LS-9', received: [{ position: 1, quantity: '2' }] });
  await bis('Eingang eingetragen', () => unser(verkauf).stand.nr === 4);

  const stellen = (number, rest) => wir.vorgaenge.eroeffnen('trade.invoice', { als: 'kontor', beteiligte: { recipient: [adressen.werft] }, related: rest?.order,
    daten: rechnungsdaten(number, 'Segeltuch', '2', '3.25', '6.50', { payeeBank: { id: wir.eigener('bank').id, name: 'Bank von Nodeland' }, payeeAccount: 'NODE 1', ...rest }) });
  const rechnung = await stellen(`V-${lauf}`, { order: verkauf });
  await assert.rejects(stellen(`V-${lauf}`), { code: 'conflict' });
  await zustand(rechnung, werft, 'issued');
  await werft.sende('bank/transfers', { from: kontoWerft, to: 'NODE 1', bank: hier('bank'), payee: hier('kontor'), amount: taler('6.50'), purpose: `V-${lauf}`, invoice: rechnung, step: crypto.randomUUID() });
  const eingang = () => wir.vorgaenge.liste().find((v) => v.art.type === 'payment.transfer' && v.stand.akte.invoice === rechnung);
  await bis('Überweisung an uns', eingang);
  assert.equal(await stand(kontoWerft), vorher, 'Vor der Gutschrift ist nichts gebucht.');
  const { id: zahlung } = eingang();
  tun(zahlung, 'credit');
  await zustand(zahlung, werft, 'completed');
  tun(rechnung, 'confirmPayment', { receivedAmount: taler('6.50'), payment: zahlung });
  await zustand(rechnung, werft, 'paid');
  assert.equal(await stand(kontoWerft), vorher - 6.5);

  const zweite = await stellen(`V2-${lauf}`);
  assert.throws(() => tun(zweite, 'confirmPayment', { receivedAmount: taler('6.50'), payment: zahlung }), { code: 'conflict' });
  tun(zweite, 'cancel', { reason: 'Probe' });
  tun(verkauf, 'complete');
  await zustand(verkauf, werft, 'completed');
});

await pruefe('Zahlen vom Konto bei der Gegenstelle: Deckung, fremdes Konto', async () => {
  const [clara, werftVorher] = [await claraHat(), await stand(kontoWerft)];
  const zahle = (amount, payerAccount = kontoClara) => ueberweisen(kontoWerft, taler(amount), { payerBank: zentralbank, payerAccount, payee: adressen.werft });
  assert.equal(await zahle('1000.00'), 'insufficient_funds');
  assert.equal(await zahle('1.00', kontoWerft), 'unknown_recipient', 'Das Konto gehört jemand anderem (Kapitel 08, Abschnitt 5.3).');
  assert.equal(JSON.parse(letzte('case.step').fehler).details?.field, 'payerAccount');
  assert.equal(await stand(kontoWerft), werftVorher);
  assert.equal(await zahle('2.50'), 'completed');
  assert.deepEqual([await claraHat(), await stand(kontoWerft)], [clara - 2.5, werftVorher + 2.5]);
});

/** Clara zahlt vom Konto bei der Gegenstelle an unsere Bank. Das Protokoll führen wir, belastet wird dort. */
const abbuchen = async (amount, payerAccount) => {
  const id = await wir.vorgaenge.eroeffnen('payment.transfer', { als: 'clara', beteiligte: { payerBank: [zentralbank], payee: ['kontor'], payeeBank: ['bank'] }, daten: { amount: taler(amount), payerAccount, payeeAccount: 'NODE 1', purpose: 'Abbuchung' } });
  await wir.versand.zustellen();
  assert.equal(letzte('case.entry').stand, 'zugestellt');
  return id;
};
await pruefe('Die Gegenstelle ist nur die Bank des Zahlers: Sie gibt frei oder lehnt ab, erst danach wird belastet (Kapitel 08, Abschnitt 5.3)', async () => {
  const vorher = await claraHat();
  const entschieden = async (amount, payerAccount) => {
    const id = await abbuchen(amount, payerAccount);
    await bis('Freigabe entschieden', () => unser(id).stand.zustand !== 'submitted');
    return id;
  };
  assert.equal(unser(await entschieden('1000.00', kontoClara)).stand.zustand, 'declined');
  assert.equal(unser(await entschieden('1.00', kontoWerft)).stand.zustand, 'declined', 'Das Konto gehört jemand anderem.');
  const id = await entschieden('2.00', kontoClara);
  assert.deepEqual([unser(id).stand.zustand, await claraHat()], ['authorized', vorher]);
  tun(id, 'credit');
  await zustand(id, zentrale, 'completed');
  assert.equal(await claraHat(), vorher - 2);
});

await pruefe('Preisliste der Gegenstelle: Wer daraus bestellt, kann keine andere Ware unterschieben (Kapitel 08, Abschnitte 1.3 und 10.1)', async () => {
  const { id: ware } = await werft.sende('wisim/goods', { name: `Bier ${lauf}`, unit: 'Kiste', category: 'beverages' });
  const { offer } = await werft.sende('wisim/offers', { seller: werft.teilnehmer, good: ware, price: taler('2.40'), export: true, active: true });
  let angebot;
  await bis('Preisliste veröffentlicht', async () => {
    await wir.ereignisse.nachladen(gegen);
    const liste = wir.ereignisse.liste({ herkunft: gegen }).find((e) => e.thema === 'trade.offer' && e.inhalt.source.id === werft.teilnehmer);
    return (angebot = liste?.inhalt.data.offers.find((o) => o.offer === offer));
  });
  const bestellen = async (rest) => {
    const { product, origin, name, unit, category, unitPrice } = angebot;
    const id = await wir.vorgaenge.eroeffnen('trade.order', { als: 'kontor', beteiligte: { seller: [adressen.werft] }, daten: { items: [{ offer, product, origin, name, unit, category, unitPrice, quantity: '1', ...rest }] } });
    await bis('Bestellung entschieden', () => !unser(id).offen);
    return unser(id).stand.zustand ?? JSON.parse(letzte('case.step').fehler).code;
  };
  assert.deepEqual([await bestellen({}), await bestellen({ product: 'kanone' }), await bestellen({ origin: wir.id })], ['submitted', 'invalid_data', 'invalid_data']);
});

const zahle = (amount, payerBank) => ueberweisen(kontoWerft, taler(amount), { payerBank, payee: adressen.werft });
await pruefe('Verrechnungslimit: Es gilt für alle Banken unseres Staats zusammen, auch bei nur gemeldeten Zahlungen', async () => {
  wir.teilnehmerAnlegen('sparkasse', 'Sparkasse Nodeland', 'bank');
  assert.deepEqual([await zahle('600.00', 'bank'), await zahle('600.00', 'sparkasse'), await zahle('200.00', 'sparkasse')], ['completed', 'limit_exceeded', 'completed']);
  // Wir melden eine Zahlung von Hand. Die Gegenstelle bucht sie gegen die Verrechnung, aber nur, solange das Limit reicht.
  const melden = async (number, betrag) => {
    const vorher = await stand(kontoWerft);
    const { id } = await werft.eroeffne('trade.invoice', { recipient: [hier('kontor')] }, rechnungsdaten(number, 'Tau', '1', betrag, betrag, { payeeBank: { id: zentralbank, name: 'Bank' }, payeeAccount: kontoWerft }));
    await zustand(id, werft, 'issued');
    tun(id, 'reportPayment', { paidAmount: taler(betrag), method: 'transfer' });
    await zustand(id, werft, 'reported');
    const ergebnis = await werft.handle(id, 'confirmPayment', { receivedAmount: taler(betrag) }).then(() => 'accepted', (f) => f.code);
    return [ergebnis, (await stand(kontoWerft)) - vorher, (await werft.vorgang(id)).status];
  };
  assert.deepEqual(await melden(`G1-${lauf}`, '20.00'), ['accepted', 20, 'paid']);
  // Die Schnittstelle nennt das Kürzel, das auch ein Partner bekäme (Kapitel 10, Abschnitt 1).
  assert.deepEqual(await melden(`G2-${lauf}`, '500.00'), ['limit_exceeded', 0, 'reported'], 'Die Meldung bleibt offen (Kapitel 08, Abschnitt 6).');
});

await pruefe('Verrechnungslimit: Ein gesenktes Limit gilt auch für bekannte Partnerbanken (Kapitel 08, Abschnitt 6)', async () => {
  // Unsere Banken schulden jetzt mehr als 800.
  try {
    await limitSetzen('700');
    const staat = await zahle('1.00', 'bank');
    await limitSetzen('700', zentralbank);
    const bank = await zahle('1.00', 'bank');
    assert.deepEqual({ staat, bank }, { staat: 'limit_exceeded', bank: 'limit_exceeded' });
  } finally {
    await limitSetzen('', zentralbank);
    await limitSetzen(altesLimit);
  }
});

await pruefe('Kredit bei der Gegenstelle: Wir rechnen jeden Plan nach, auch bei verspäteter Auszahlung', async () => {
  const [kasse] = (await sie.seite('bank/banken/' + zentralbank)).lesbar.match(/ZENT [\d ]+(?= Geschäftskonto)/);
  await sie.absenden('bank/waehrung', 'Buchen', { direction: 'in', 'amount[amount]': '5000', account: kasse, reason: 'Für Kredite' });
  const maengel = () => wir.speicher.alle("SELECT text FROM meldungen WHERE warnung = 1 AND text LIKE '%Kläre das mit der Bank%'").map((m) => m.text);
  const beantragen = async (betrag) => {
    const id = await wir.vorgaenge.eroeffnen('bank.loan', { als: 'clara', beteiligte: { bank: [zentralbank] }, daten: { amount: taler(betrag), purpose: `Boot ${lauf}` } });
    await zustand(id, zentrale, 'applied');
    return id;
  };
  // Den Plan rechnet die Gegenstelle aus.
  const anbieten = async (id, bedingungen) => {
    const { seq } = await zentrale.handle(id, 'offer', { principal: unser(id).stand.akte.amount, decimals: 2, annualRate: '6', installments: 6, interval: 'month', repayment: 'annuity', firstDue: '2027-01-31', extraEffect: 'shorter', ...bedingungen });
    await bis('Angebot da', () => unser(id).stand.nr === seq);
  };
  // Kennt die Bank das Konto, zahlt sie von selbst aus. Sonst veranlassen wir es über ihre Schnittstelle.
  const ausgezahlt = async (id, daten) => {
    await bis('angenommen', () => !unser(id).offen);
    await sie.arbeiten();
    if (unser(id).stand.zustand === 'accepted') await zentrale.handle(id, 'disburse', { disbursedOn: heute, ...daten });
    await zustand(id, zentrale, 'active');
  };
  const eins = await beantragen('1234.56');
  for (const bedingungen of [{ repayment: 'linear', installments: 7 }, { repayment: 'bullet', interval: 'quarter', annualRate: '7.35' }, { interval: 'week', installments: 53, annualRate: '19.99' }, { interval: 'day', installments: 120, annualRate: '3.333' },
    { interval: 'year', installments: 4, firstDue: '2028-02-29' }, { decimals: 0, installments: 13, principal: taler('1234') }, { annualRate: '0', installments: 7 }, { installments: 120, annualRate: '0.01' }]) {
    await anbieten(eins, bedingungen);
    assert.deepEqual(maengel(), [], JSON.stringify(bedingungen));
  }
  await anbieten(eins, {});
  const vorher = await claraHat();
  tun(eins, 'accept', { payoutBank: { id: zentralbank, name: 'Bank' }, payoutAccount: kontoClara });
  await ausgezahlt(eins, { payoutMethod: 'account' });
  assert.equal(unser(eins).stand.akte.schedule.length, 6);
  assert.equal(await claraHat(), vorher + 1234.56);

  // Ausgezahlt wird erst am Tag der ersten Rate: Die Bank muss neu rechnen, und wir prüfen es, bevor wir die Schuld übernehmen.
  const morgen = spaeter(heute, 'day', 1);
  const zwei = await beantragen('800.00');
  await anbieten(zwei, { firstDue: morgen, installments: 5, annualRate: '8.25' });
  tun(zwei, 'accept');
  await ausgezahlt(zwei, { payoutMethod: 'cash', disbursedOn: morgen });
  assert.equal(unser(zwei).stand.akte.firstDue, spaeter(morgen, 'month', 1));

  // Auszahlung per Überweisung an unsere Bank. Die Rückzahlung hält die Bank selbst fest.
  const drei = await beantragen('300.00');
  await anbieten(drei, { payeeBank: { id: zentralbank, name: 'Bank' }, payeeAccount: kasse });
  tun(drei, 'accept', { payoutBank: { id: wir.eigener('bank').id, name: 'Bank von Nodeland' }, payoutAccount: 'NODE 1' });
  const unterwegs = () => wir.vorgaenge.liste().find((v) => v.art.type === 'payment.transfer' && v.stand.akte.loan === drei && v.stand.beteiligte.payee[0].id === wir.eigener('clara').id);
  await bis('angenommen', () => !unser(drei).offen);
  for (let i = 0; i < 3 && !unterwegs(); i++) await sie.arbeiten();
  if (!unterwegs()) await zentrale.eroeffne('payment.transfer', { payerBank: [zentralbank], payee: [hier('clara')], payeeBank: [hier('bank')] }, { amount: taler('300.00'), payerAccount: kasse, payeeAccount: 'NODE 1', purpose: 'Auszahlung', loan: drei }, { related: drei });
  await bis('Auszahlung an uns', unterwegs);
  assert.equal(unser(drei).stand.zustand, 'accepted', 'Vor der Gutschrift ist der Kredit nicht ausgezahlt.');
  tun(unterwegs().id, 'credit');
  await zustand(unterwegs().id, zentrale, 'completed');
  await ausgezahlt(drei, { payoutMethod: 'transfer', payoutPayment: unterwegs().id });
  assert.equal(unser(drei).stand.akte.payoutPayment, unterwegs().id);
  const rate = await ueberwiesen(kasse, taler('100.00'), { payee: zentralbank, loan: drei });
  assert.equal(rate.ergebnis, 'completed');
  await bis('Rate festgehalten', () => unser(drei).stand.akte.payment === rate.id);
  assert.equal(Number(unser(drei).stand.akte.outstanding.amount), 201.5, 'Von 100 sind 1,50 Zinsen.');
  tun(drei, 'reportPayment', { reportedAmount: taler('100.00'), paidOn: heute, method: 'transfer', payment: rate.id });
  await bis('Meldung entschieden', () => !unser(drei).offen);
  assert.equal(JSON.parse(letzte('case.step').fehler ?? '{}').code, 'conflict', 'Eine Überweisung zählt einmal.');
  assert.deepEqual(maengel(), []);
});

await pruefe('Prüfungen der Gegenstelle als Protokollführer: falsche Summe, doppelter Eingang, veralteter Stand, falsche Rolle', async () => {
  const falsch = { items: [{ name: 'Mast', quantity: '3', unit: 'Stück', unitPrice: geld('10.00') }], netTotal: geld('30.01') };
  const ablehnung = async (schritt, an) => {
    const jws = wir.unterschreiben(TYP.schritt, { mulink: '1.0', step: crypto.randomUUID(), version: 1, author: wir.id, actor: { name: 'Prüfung', automated: true }, time: new Date().toISOString().replace(/\.\d+/, ''), ...schritt });
    const id = wir.versand.einreihen(gegen, 'case.step', { step: jws });
    await wir.versand.zustellen();
    const z = wir.speicher.eine('SELECT * FROM ausgang WHERE id = ?', id);
    assert.equal(z.stand, 'abgelehnt', `${schritt.type} ${schritt.action} wurde ${z.stand}: ${z.fehler}`);
    assert.equal(JSON.parse(z.fehler).code, an, z.fehler);
    return lesen(z.quittung, TYP.quittung).inhalt;
  };
  const kontor = wir.kurzform(wir.eigener('kontor'));
  const verkaeufer = await wir.teilnehmerFinden(adressen.werft);
  const parties = { buyer: [{ ...kontor, state: wir.id }], seller: [{ id: verkaeufer.id, name: verkaeufer.name, address: verkaeufer.address, kind: verkaeufer.kind, state: gegen }] };
  const eroeffnung = { type: 'trade.order', action: 'open', role: 'buyer', party: kontor.id, base: null, parties, title: 'Falsche Summe' };
  await ablehnung({ ...eroeffnung, case: crypto.randomUUID(), data: falsch }, 'invalid_data');
  const v = unser(bestellungDort);
  const weiter = { type: 'trade.order', case: v.id, role: 'buyer', party: kontor.id };
  const kopf = { seq: v.stand.nr, digest: v.stand.kopf };
  await ablehnung({ ...weiter, action: 'receive', base: kopf, data: { deliveryNote: `W-${lauf}`, received: [{ position: 1, quantity: '2' }] } }, 'conflict');
  await ablehnung({ ...weiter, action: 'claim', base: kopf, data: { claimReason: 'zu viel', claimed: [{ position: 1, quantity: '3' }] } }, 'invalid_data');
  const erster = wir.vorgaenge.eintraege(v.id)[0];
  const { result } = await ablehnung({ ...weiter, action: 'claim', base: { seq: 1, digest: erster.digest }, data: { claimReason: 'veraltet' } }, 'conflict');
  assert.equal(result.entries.length, v.stand.nr - 1, 'Die fehlenden Einträge liegen bei.');
  const { result: beide } = await ablehnung({ ...weiter, action: 'claim', base: { seq: 1, digest: 'a'.repeat(64) }, data: { claimReason: 'andere Fassung' } }, 'conflict');
  assert.equal(beide.entries.length, v.stand.nr, 'Ist schon die Prüfsumme von Eintrag 1 eine andere, liegt auch dieser bei.');
  await ablehnung({ ...eroeffnung, case: crypto.randomUUID(), data: { items: falsch.items }, parties: { buyer: parties.buyer } }, 'invalid_data');
  await ablehnung({ ...weiter, action: 'claim', base: kopf, data: { claimReason: 'x' }, actor: { id: `${gegen}.state`, name: 'Fremder' } }, 'invalid_data');
  const antrag = { type: 'visa.application', action: 'open', role: 'applicant', base: null, title: 'Visum' };
  const clara = wir.kurzform(wir.eigener('clara'));
  const beimAmt = await wir.teilnehmerFinden(adressen.amt);
  await ablehnung({ ...antrag, case: crypto.randomUUID(), party: clara.id, parties: { applicant: [{ ...clara, state: wir.id }], authority: [ohne(beimAmt, 'status')] },
    data: { purpose: 'x', arrival: '2027-03-01', documents: [{ name: 'pass.txt', digest: sha256('pass') }] } }, 'invalid_data');
  await ablehnung({ ...weiter, action: 'ship', base: kopf, data: { deliveryNote: 'x', shipped: [{ position: 1, quantity: '1' }] } }, 'not_allowed');
  await ablehnung({ ...weiter, action: 'cancel', base: kopf, data: { reason: 'zu spät' } }, 'invalid_transition');
  await ablehnung({ ...weiter, action: 'erfunden', base: kopf, data: {} }, 'invalid_transition');
  await ablehnung({ ...weiter, case: crypto.randomUUID(), action: 'claim', base: kopf, data: { claimReason: 'x' } }, 'not_found');
});

await pruefe('Doppelte Zustellung: dieselbe Quittung, eine Wirkung', async () => {
  await wir.post.senden({ von: 'clara', an: [adressen.amt], betreff: `Einmal ${lauf}`, text: 'Text' });
  await bis('zugestellt', () => letzte('mail.send').stand === 'zugestellt');
  const { jws, quittung: erste } = letzte('mail.send');
  const antworten = await Promise.all([1, 2, 3, 4].map(() => einwerfen(jws)));
  for (const a of antworten) assert.equal(a.receipt, erste);
  assert.equal((await amt.hole('mail')).mail.filter((m) => m.subject === `Einmal ${lauf}`).length, 1);
});

await pruefe('Gleichzeitige Erstzustellung: Vier Anfragen, eine Wirkung', async () => {
  const { id: empfaenger } = await wir.teilnehmerFinden(adressen.amt);
  const schluessel = `Gleichzeitig ${lauf}`;
  const id = wir.speicher.zusammen(() => wir.versand.einreihen(gegen, 'mail.send', { recipients: [empfaenger], mail: {
    id: crypto.randomUUID(), thread: crypto.randomUUID(), from: wir.kurzform(wir.eigener('clara')), to: [{ id: empfaenger, name: 'Amt' }], subject: schluessel, text: 'Text', sentAt: new Date().toISOString().replace(/\.\d+/, ''), official: false } }));
  const { jws } = wir.speicher.eine('SELECT jws FROM ausgang WHERE id = ?', id);
  const antworten = await Promise.all([1, 2, 3, 4].map(() => einwerfen(jws)));
  assert.equal(new Set(antworten.map((a) => a.receipt)).size, 1, JSON.stringify(antworten.map(quittung)));
  assert.equal((await amt.hole('mail')).mail.filter((m) => m.subject === schluessel).length, 1);
});

await pruefe('Dateien: Ein späterer Schritt nennt eine frühere Datei ohne Inhalt', async () => {
  const pass = Buffer.from('Reisepass von Clara');
  const datei = { name: 'pass.txt', mediaType: 'text/plain', size: pass.length, digest: sha256(pass) };
  const id = await wir.vorgaenge.eroeffnen('visa.application', { als: 'clara', beteiligte: { authority: [adressen.amt] }, daten: { purpose: 'Akte', arrival: '2027-03-01', documents: [{ ...datei, content: pass.toString('base64') }] } });
  await zustand(id, amt, 'submitted');
  await amt.handle(id, 'ask', { question: 'Haben Sie einen Pass?' });
  await zustand(id, amt, 'question');
  tun(id, 'answer', { answer: 'Siehe Antrag.', documents: [datei] });
  await zustand(id, amt, 'submitted');
  assert.equal(unser(id).stand.nr, 3);
});

let offen;
await pruefe('Verlorene Antwort auf unseren Schritt: Wiederholung findet den Eintrag', async () => {
  await wir.versand.zustellen(); // nichts anderes soll mehr unterwegs sein
  let verloren = 0;
  leitung = async (anfrage, weiter) => {
    const antwort = await weiter();
    if (anfrage.methode === 'POST' && !verloren++) throw new Error('Antwort verloren');
    return antwort;
  };
  offen = await wir.vorgaenge.eroeffnen('visa.application', { als: 'clara', beteiligte: { authority: [adressen.amt] }, daten: { purpose: 'Messe', arrival: '2027-03-01' } });
  await wir.versand.zustellen();
  leitung = (_, weiter) => weiter();
  assert.equal(verloren, 1);
  assert.equal(unser(offen).stand.nr, 0);
  assert.equal((await amt.vorgang(offen)).seq, 1, 'dort schon eingetragen');
  wir.versand.wecken(gegen);
  await zustand(offen, amt, 'submitted');
});

await pruefe('Verlorene Antwort auf einen Eintrag der Gegenstelle: Sie wiederholt, wir nehmen ihn einmal', async () => {
  stumm = true;
  await amt.handle(offen, 'ask', { question: 'Welche Messe?' });
  for (let i = 0; i < 20 && unser(offen).stand.nr < 2; i++) { await sie.arbeiten(); await pause(50); }
  assert.equal(unser(offen).stand.nr, 2, 'angekommen, aber ohne Antwort');
  stumm = false;
  tun(offen, 'answer', { answer: 'Die Hafenmesse.' }); // Unsere Nachricht zeigt der Gegenstelle, dass wir wieder da sind.
  await zustand(offen, amt, 'submitted');
  assert.equal(unser(offen).stand.nr, 3);
  assert.equal(wir.speicher.alle("SELECT 1 FROM meldungen WHERE warnung = 1 AND text LIKE '%angehalten%'").length, 0);
});

await pruefe('Unser Server fällt aus und startet neu: Wartendes kommt auf beiden Seiten an', async () => {
  leitung = () => { throw new Error('keine Leitung'); };
  wir.ereignisse.veroeffentlichen({ thema: 'news.article', titel: `Aus der Zeit des Ausfalls ${lauf}` });
  await wir.versand.zustellen();
  await herunterfahren();
  try {
    await amt.handle(offen, 'grant', { validFrom: '2020-01-01', validUntil: '2099-12-31' });
    await sie.arbeiten();
  } finally {
    leitung = (_, weiter) => weiter();
    await hochfahren();
  }
  assert.equal(unser(offen).stand.nr, 3);
  wir.versand.wecken(gegen);
  await zustand(offen, amt, 'granted');
  await bis('Ereignis angekommen', async () => (await amt.hole('events?topic=news.article')).events.some((e) => e.title === `Aus der Zeit des Ausfalls ${lauf}`));
});

if (wahl.server) await pruefe('Der Server der Gegenstelle fällt aus: Unser Schritt wartet und kommt nach dem Neustart an', async () => {
  const id = await wir.vorgaenge.eroeffnen('visa.application', { als: 'clara', beteiligte: { authority: [adressen.amt] }, daten: { purpose: 'Ausfall', arrival: '2027-03-01' } });
  await zustand(id, amt, 'submitted');
  await gegenstelleBeenden();
  tun(id, 'withdraw');
  await wir.versand.zustellen();
  assert.deepEqual([letzte('case.step').stand, JSON.parse(letzte('case.step').fehler).code], ['wartet', 'unavailable']);
  assert.throws(() => tun(id, 'withdraw'), { code: 'conflict' });
  await gegenstelleStarten();
  wir.versand.wecken(gegen);
  await zustand(id, amt, 'withdrawn');
});

if (!wahl.schnell) await pruefe('Wiederholung ohne Anstoß: Nach 30 Sekunden versucht es die Gegenstelle von selbst noch einmal', async () => {
  await bis('nichts mehr unterwegs', () => !wir.speicher.eine("SELECT 1 FROM ausgang WHERE stand = 'wartet'"));
  await herunterfahren();
  const start = Date.now();
  try {
    await staat.sende('mail', { to: [`clara@127.0.0.1:${port}`], subject: `Geduld ${lauf}`, text: 'Text', id: crypto.randomUUID() });
    await sie.arbeiten();
  } finally {
    await hochfahren();
  }
  const da = () => wir.post.liste('clara').some((m) => m.subject === `Geduld ${lauf}`);
  await sie.arbeiten();
  assert.equal(da(), false, 'Vor Ablauf der Wartezeit kommt kein zweiter Versuch.');
  while (!da() && Date.now() - start < 45_000) { await pause(1000); await sie.arbeiten(); }
  assert.ok(da(), 'Nach 45 Sekunden kam kein zweiter Versuch.');
  console.log(`    angekommen nach ${Math.round((Date.now() - start) / 1000)} s`);
});

await pruefe('Die Gegenstelle ist in Wartung: Ihre Endpunkte bleiben erreichbar', async () => {
  await sie.absenden('verwaltung/server', 'Speichern', { maintenance: '1' });
  tun(vertrag, 'terminate', { reason: 'Neuverhandlung' });
  await wir.versand.zustellen();
  const waehrend = letzte('case.step').stand;
  await sie.absenden('verwaltung/server', 'Speichern', { maintenance: [] });
  assert.equal(waehrend, 'zugestellt');
  await zustand(vertrag, staat, 'terminated');
});

await pruefe('Rückzug eines Schritts, der nie ankam', async () => {
  leitung = async (anfrage, weiter) => { if (anfrage.methode === 'POST') throw new Error('keine Leitung'); return weiter(); };
  const id = await wir.vorgaenge.eroeffnen('visa.application', { als: 'clara', beteiligte: { authority: [adressen.amt] }, daten: { purpose: 'Irrtum', arrival: '2027-03-01' } });
  await wir.versand.zustellen();
  const { jws } = letzte('case.step');
  leitung = (_, weiter) => weiter();
  wir.vorgaenge.zurueckziehen(id);
  await bis('Rückzug bestätigt', () => !unser(id).offen);
  assert.equal(quittung(await einwerfen(jws)).error.code, 'withdrawn');
  assert.equal(await amt.vorgang(id), undefined);
});

await pruefe('Ereignisse in beide Richtungen, mit Rückzug', async () => {
  const id = wir.ereignisse.veroeffentlichen({ thema: 'news.article', titel: `Hafen offen ${lauf}` });
  wir.ereignisse.veroeffentlichen({ thema: 'news.article', titel: `Hafen zu ${lauf}`, ersetzt: id });
  const { id: dort } = await staat.sende('events', { topic: 'news.article', title: `Fest ${lauf}`, body: 'Heute.', id: crypto.randomUUID() });
  await staat.sende('events', { topic: 'news.article', title: `Fest abgesagt ${lauf}`, replaces: dort, id: crypto.randomUUID() });
  await bis('Ereignisse angekommen', async () => {
    const titel = (await staat.hole('events?topic=news.article')).events.map((e) => e.title);
    return titel.includes(`Hafen zu ${lauf}`) && wir.ereignisse.liste().some((e) => e.inhalt.title === `Fest abgesagt ${lauf}`);
  });
  assert.equal(wir.ereignisse.liste().find((e) => e.id === dort).zurueckgezogen, true);
});

await pruefe('Nachweis ohne Vorgang von uns, mit Widerruf', async () => {
  await wir.nachweise.ausstellen({ als: 'amt', inhaber: adressen.milan, art: 'certificate', titel: `Segelschein ${lauf}`, angaben: { klasse: 'A' } });
  const { id } = wir.nachweise.liste().find((n) => n.title === `Segelschein ${lauf}`);
  await bis('zugestellt', () => letzte('credential.issue').stand === 'zugestellt');
  assert.deepEqual(await milan.hole('credentials/' + id).then((n) => [n.authentic, n.status]), [true, 'valid']);
  wir.speicher.zusammen(() => wir.nachweise.statusSetzen(wir.id, id, 'revoked'));
  await bis('Status zugestellt', () => letzte('credential.status').stand === 'zugestellt');
  assert.equal((await milan.hole('credentials/' + id)).status, 'revoked');
});

const blob = (inhalt) => new Blob([JSON.stringify(inhalt)], { type: 'application/json' });
await pruefe('Belege: jede Seite prüft den der anderen, Fälschungen fallen auf', async () => {
  const stimmt = /Alle Unterschriften und die Reihenfolge der Einträge stimmen/;
  for (const id of [visum, vertrag, bestellung]) {
    const { lesbar } = await sie.absenden('belege/pruefen', 'Prüfen', { file: blob(wir.vorgaenge.beleg(id)) });
    assert.match(lesbar, stimmt, lesbar.slice(0, 400));
  }
  const falsch = wir.vorgaenge.beleg(visum);
  falsch.entries.splice(2, 1);
  const { lesbar } = await sie.absenden('belege/pruefen', 'Prüfen', { file: blob(falsch) });
  assert.doesNotMatch(lesbar, stimmt, lesbar.slice(0, 400));
  const post = wir.speicher.eine("SELECT id FROM post WHERE staat = ? LIMIT 1", wir.id).id;
  const postbeleg = wir.vorgaenge.postbeleg(post);
  assert.match((await sie.absenden('belege/pruefen', 'Prüfen', { file: blob(postbeleg) })).lesbar, stimmt);
  for (const [api, id] of [[amt, visum], [milan, visumHier], [staat, vertrag], [werft, bestellungDort]]) {
    const beleg = await api.hole(`cases/${id}/evidence`);
    const e = belegPruefen(beleg, { arten: wir.arten, schemas: wir.schemas, bekannt: (x) => wir.akteVon(x) });
    assert.deepEqual([e.probleme, e.stand.kopf], [[], unser(id).stand.kopf]);
  }
});

await pruefe('Schlüsselwechsel und Widerruf auf beiden Seiten, danach geht alles weiter', async () => {
  const laenge = () => wir.partner(gegen).profil.keyLog.length;
  const current = wahl.kennwort ?? process.env.GEGENSTELLE_KENNWORT;
  wir.schluesselWechseln();
  await bis('neues Profil zugestellt', () => letzte('state.updated').stand === 'zugestellt');
  const { jws: alt } = letzte('state.updated');
  wir.schluesselWechseln({ widerrufen: true });
  await bis('Widerruf zugestellt', () => letzte('state.updated').stand === 'zugestellt');
  assert.equal(quittung(await einwerfen(alt)).error.code, 'unknown_key');
  const vorher = laenge();
  await sie.absenden('verwaltung/schluessel', 'Schlüssel tauschen', { reason: 'routine', current });
  await bis('neuer Schlüssel der Gegenstelle bekannt', () => laenge() === vorher + 1);
  await staat.sende('mail', { to: [hier('clara')], subject: `Neuer Schlüssel ${lauf}`, text: 'Text', id: crypto.randomUUID() });
  await bis('Post mit neuem Schlüssel', () => wir.post.liste('clara').some((m) => m.subject === `Neuer Schlüssel ${lauf}`));
  await sie.absenden('verwaltung/schluessel', 'Schlüssel tauschen', { reason: 'compromised', current });
  await bis('Widerruf der Gegenstelle bekannt', () => laenge() === vorher + 2);
  await wir.post.senden({ von: 'clara', an: [adressen.amt], betreff: `Alles neu ${lauf}`, text: 'Text' });
  await bis('Post zugestellt', () => letzte('mail.send').stand === 'zugestellt');
});

await pruefe('Eigene Vorgangsart mit Namensraum über cases.generic', async () => {
  const definition = { type: 'fischerei.example:quota.request', version: 1, title: 'Fangquote', roles: { a: { title: 'Antragsteller' }, b: { title: 'Amt' } }, opener: 'a', host: 'b',
    states: { neu: { title: 'Neu' }, fertig: { title: 'Fertig', final: true } },
    actions: { open: { title: 'Beantragen', to: 'neu', fields: [{ name: 'tonnen', type: 'decimal', title: 'Tonnen', required: true }] }, ok: { title: 'Genehmigen', by: ['b'], from: ['neu'], to: 'fertig' } } };
  const id = await wir.vorgaenge.eroeffnen(definition.type, { als: 'clara', beteiligte: { b: [adressen.amt] }, daten: { tonnen: '2.5' }, definition });
  await zustand(id, amt, 'neu');
  await amt.handle(id, 'ok');
  await zustand(id, amt, 'fertig');

  // Die Beschreibung prüft die Gegenstelle selbst. Ein Schlüssel mit null gilt als nicht vorhanden.
  const versuch = async (grenze, soll, rest = {}) => {
    const art = Object.assign(structuredClone(definition), rest);
    Object.assign(art.actions.open.fields[0], { max: grenze, help: null });
    const { state: _, ...clara } = { ...wir.kurzform(wir.eigener('clara')) };
    const b = await wir.teilnehmerFinden(adressen.amt);
    const step = wir.unterschreiben(TYP.schritt, { mulink: '1.0', case: crypto.randomUUID(), step: crypto.randomUUID(), type: art.type, version: 1, action: 'open', author: wir.id, role: 'a', party: clara.id,
      actor: { name: 'Prüfung', automated: true }, time: zeittext(wir.uhr()), base: null, title: 'Fangquote', parties: { a: [{ ...clara, state: wir.id }], b: [ohne(b, 'status')] }, data: { tonnen: '0.4' }, definition: art });
    const q = quittung(await einwerfen(nachricht('case.step', { step })));
    assert.equal(q.error?.code ?? q.status, soll, `Obergrenze ${JSON.stringify(grenze)} ${JSON.stringify(rest)}: ${q.error?.message}`);
  };
  await versuch(0.5, 'invalid_data');
  await versuch('0.3', 'invalid_data');
  await versuch('0.5', 'accepted');
  await versuch('0.5', 'accepted', { subject: 'tonnen' });
  await versuch('0.5', 'accepted', { subject: null });
  await versuch('0.5', 'invalid_data', { subject: 'gibtEsNicht' });
});

await pruefe('Fristen: beim Standard von selbst, bei fremden Vorgangsarten nie (Kapitel 05, Abschnitte 11 und 13)', async () => {
  const gestern = zeittext(wir.uhr() - 2 * 86400).slice(0, 10);
  const definition = { type: 'fischerei.example:quota.limited', version: 1, title: 'Befristete Quote', roles: { a: { title: 'Antragsteller' }, b: { title: 'Amt' } }, opener: 'a', host: 'b',
    states: { neu: { title: 'Neu', deadline: { field: 'bis', action: 'ende' } }, fertig: { title: 'Fertig', final: true } },
    actions: { open: { title: 'Beantragen', to: 'neu', fields: [{ name: 'bis', type: 'date', title: 'Bis' }] }, ende: { title: 'Verfallen', by: ['b'], from: ['neu'], to: 'fertig' } } };
  const fremd = await wir.vorgaenge.eroeffnen(definition.type, { als: 'clara', beteiligte: { b: [adressen.amt] }, daten: { bis: gestern }, definition });
  await zustand(fremd, amt, 'neu');
  const { id: zustellung } = await amt.eroeffne('document.delivery', { recipient: [hier('clara')] }, { kind: 'summons', name: `Ladung ${lauf}`, text: 'Bitte kommen Sie.', replyUntil: gestern });
  await zustand(zustellung, amt, 'lapsed');
  const letzter = wir.vorgaenge.schritte(zustellung).at(-1);
  assert.deepEqual([letzter.action, letzter.actor.automated], ['lapse', true]);
  await sie.arbeiten();
  assert.equal((await amt.vorgang(fremd)).status, 'neu');
});

await pruefe('Abgleich: Beide Seiten nennen dieselben Vorgänge mit denselben Prüfsummen', async () => {
  wir.vorgaenge.abgleichen(gegen);
  await bis('Abgleich zugestellt', () => letzte('case.list').stand === 'zugestellt');
  const { cases } = lesen(letzte('case.list').quittung, TYP.quittung).inhalt.result;
  const eigene = wir.vorgaenge.liste().filter((v) => v.stand.nr > 0);
  assert.deepEqual(cases.map((c) => `${c.case} ${c.seq} ${c.digest}`).sort(), eigene.map((v) => `${v.id} ${v.stand.nr} ${v.stand.kopf}`).sort());
  assert.deepEqual(eigene.filter((v) => v.angehalten).map((v) => v.angehalten), []);
});

await pruefe('Fehlerfälle des Posteingangs: Status, Kürzel, unterschrieben oder nicht (Kapitel 04)', async () => {
  const { inbox } = wir.partner(gegen).profil.endpoints;
  const abweichungen = [];
  const fall = async (name, wahl, status, code, unterschrieben) => {
    const r = await abruf(inbox, { methode: 'POST', test: true, ...wahl });
    const inhalt = JSON.parse(r.koerper);
    const q = quittung(inhalt);
    if (inhalt.receipt) await wir.pruefen(lesen(inhalt.receipt, TYP.quittung), q.time, true);
    const ist = [r.status, q.error?.code, inhalt.receipt !== undefined].join(' ');
    if (ist !== [status, code, unterschrieben].join(' ')) abweichungen.push(`${name}: erwartet ${status} ${code} ${unterschrieben}, erhalten ${ist}`);
    if (status === 401 && r.kopf['www-authenticate'] !== 'MuLink') abweichungen.push(`${name}: Der Kopf WWW-Authenticate ist ${r.kopf['www-authenticate']}`);
    if (!/no-store/.test(r.kopf['cache-control'] ?? '')) abweichungen.push(`${name}: Der Kopf Cache-Control ist ${r.kopf['cache-control']}`);
  };
  const mit = (jws) => ({ koerper: JSON.stringify({ message: jws }) });
  const nun = wir.uhr();
  const fremd = Staat.anlegen(join(ordner, 'fremd'), { name: 'Fremdland', adresse: '127.0.0.1:1', test: true });
  const gut = nachricht('case.list', {});
  const verfaelscht = gut.split('.').with(2, wir.unterschreiben(TYP.nachricht, { anders: true }).split('.')[2]).join('.');
  const andereMethode = await abruf(inbox, { test: true }); // Auch ein Webserver davor darf sie ablehnen, mit beliebigem Inhalt.
  if (andereMethode.status < 400) abweichungen.push(`GET: erwartet einen Status ab 400, erhalten ${andereMethode.status}`);
  await fall('kein JSON', { koerper: '{"message":' }, 400, 'invalid_request', false);
  await fall('ohne message', { koerper: '{}' }, 400, 'invalid_request', false);
  await fall('falscher typ-Kopf', mit(wir.unterschreiben(TYP.schritt, { a: 1 })), 400, 'invalid_request', false);
  await fall('verfälschte Unterschrift', mit(verfaelscht), 401, 'invalid_signature', false);
  await fall('Protokollversion 2.0', mit(nachricht('case.list', {}, { mulink: '2.0' })), 422, 'unsupported', false);
  await fall('ungültige id', mit(nachricht('case.list', {}, { id: 'x' })), 400, 'invalid_request', false);
  await fall('ungültige Zeit und falscher Empfänger', mit(nachricht('case.list', {}, { to: fremd.id, time: 'gestern' })), 400, 'invalid_request', false);
  await fall('Liste als body', mit(nachricht('case.list', [1])), 400, 'invalid_request', false);
  await fall('leere Liste als body', mit(nachricht('case.list', [])), 400, 'invalid_request', false);
  await fall('Liste als body und falscher Empfänger', mit(nachricht('case.list', [], { to: fremd.id })), 400, 'invalid_request', false);
  const laufzeit = (tage, rest) => mit(nachricht('case.list', {}, { time: zeittext(nun), expires: zeittext(nun + tage * 86400 + (tage > 60 ? 1 : 0)), ...rest }));
  await fall('Laufzeit von 60 Tagen', laufzeit(60), 200, undefined, true);
  await fall('Laufzeit über 60 Tage', laufzeit(61), 400, 'invalid_request', false);
  await fall('Laufzeit über 60 Tage und falscher Empfänger', laufzeit(61, { to: fremd.id }), 400, 'invalid_request', false);
  await fall('state.updated ohne Profil', mit(nachricht('state.updated', { address: wir.adresse })), 400, 'invalid_request', false);
  await fall('link.request eines Unbekannten ohne Profil', mit(nachricht('link.request', { address: '127.0.0.1:1' }, {}, fremd)), 400, 'invalid_request', false);
  const profil = (aendern, staat = wir) => mit(nachricht('state.updated', { address: wir.adresse, profile: staat.unterschreiben(TYP.profil, { ...lesen(staat.profil, TYP.profil).inhalt, ...aendern }) }));
  await fall('neues Profil, unter der Adresse antwortet niemand', profil({ revision: 9000, address: '127.0.0.1:1' }), 503, 'unavailable', false);
  await fall('neues Profil, unter der Adresse führt das Hostdokument keinen Staat', profil({ revision: 9000, address: `${wir.adresse}/gibt/es/nicht` }), 503, 'unavailable', false);
  await fall('neues Profil mit der Adresse eines anderen Staats', profil({ revision: 9000, address: wahl.adresse }), 401, 'invalid_signature', false);
  await fall('veraltetes Profil mit einer Adresse, die es nicht mehr gibt', profil({ revision: 1, address: '127.0.0.1:1' }), 200, undefined, true);
  await fall('falscher Empfänger', mit(nachricht('case.list', {}, { to: fremd.id })), 404, 'unknown_recipient', false);
  await fall('Zeit in der Zukunft', mit(nachricht('case.list', {}, { time: zeittext(nun + 900) })), 400, 'invalid_request', false);
  await fall('abgelaufen', mit(nachricht('case.list', {}, { time: zeittext(nun - 900), expires: zeittext(nun - 700) })), 410, 'expired', false);
  await fall('unbekannter Absender', mit(nachricht('case.list', {}, {}, fremd)), 403, 'not_connected', false);
  await fall('zu groß', { koerper: 'x'.repeat(4 * 1024 * 1024 + 100) }, 413, 'too_large', false);
  await fall('unbekannter Typ', mit(nachricht('erfunden.nachricht', {})), 422, 'unsupported', true);
  const id = crypto.randomUUID();
  await einwerfen(nachricht('case.list', {}, { id }));
  await fall('gleiche Kennung, anderer Inhalt', mit(nachricht('case.list', { after: crypto.randomUUID() }, { id })), 409, 'conflict', true);
  await fall('Thema ohne Form', mit(nachricht('event.subscribe', { topics: ['NEWS'] })), 422, 'invalid_data', true);
  await fall('Post an Unbekannte', mit(nachricht('mail.send', { recipients: [`${gegen}.gibtesnicht`], mail: { id: crypto.randomUUID(), from: wir.kurzform(wir.eigener('clara')), to: [{ id: `${gegen}.gibtesnicht`, name: 'x' }], subject: 'x', text: 'x', sentAt: zeittext(nun) } })), 404, 'unknown_recipient', true);
  await fall('Schritt ohne Inhalt', mit(nachricht('case.step', {})), 400, 'invalid_request', true);
  await fall('Eintrag eines fremden Protokollführers', mit(nachricht('case.entry', { entry: wir.vorgaenge.eintraege(visum)[0].jws })), 401, 'invalid_signature', true);
  fremd.schliessen();
  assert.deepEqual(abweichungen, []);
});

await pruefe('Inhalte in neuem Umschlag, falsche Inhalte, falsche Einträge: Die Gegenstelle erkennt sie (Kapitel 05 bis 07)', async () => {
  const abweichungen = [];
  const erwarte = async (name, jws, soll, pruefung) => {
    const q = quittung(await einwerfen(jws));
    const ist = q.status === 'accepted' ? 'accepted' : q.error?.code;
    if (![soll].flat().includes(ist)) abweichungen.push(`${name}: erwartet ${soll}, erhalten ${ist} (${q.error?.message ?? ''})`);
    else if (pruefung && !(await pruefung(q))) abweichungen.push(`${name}: Ergebnis ${JSON.stringify(q.result)}, Fehler ${JSON.stringify(q.error)}`);
  };
  const jetzt = () => zeittext(wir.uhr());

  // Derselbe Inhalt in einem neuen Umschlag wirkt nicht doppelt.
  const post = lesen(wir.speicher.eine("SELECT jws FROM ausgang WHERE typ = 'mail.send' AND stand = 'zugestellt'").jws, TYP.nachricht).inhalt.body;
  const anzahl = async () => (await amt.hole('mail')).mail.length;
  const vorher = await anzahl();
  await erwarte('Post in neuem Umschlag', nachricht('mail.send', post), 'accepted');
  if ((await anzahl()) !== vorher) abweichungen.push('Post in neuem Umschlag: liegt doppelt im Posteingang');
  const schritt = lesen(wir.speicher.eine("SELECT jws FROM ausgang WHERE typ = 'case.step' AND stand = 'zugestellt'").jws, TYP.nachricht).inhalt.body.step;
  const erster = wir.vorgaenge.eintraege(lesen(schritt, TYP.schritt).inhalt.case).find((e) => lesen(e.jws, TYP.eintrag).inhalt.step === schritt);
  await erwarte('Schritt in neuem Umschlag', nachricht('case.step', { step: schritt }), 'accepted', (q) => q.result.entry === erster.jws);
  await erwarte('gleiche Schrittkennung, anderer Inhalt', nachricht('case.step', { step: wir.unterschreiben(TYP.schritt, { ...lesen(schritt, TYP.schritt).inhalt, title: 'anders' }) }), 'conflict');

  // Dieselbe Post an weitere Empfänger
  const [beimAmt, beiWerft] = [await wir.teilnehmerFinden(adressen.amt), await wir.teilnehmerFinden(adressen.werft)].map((x) => ohne(x, 'state', 'status'));
  const rundbrief = { id: crypto.randomUUID(), from: { ...wir.kurzform(wir.eigener('clara')), address: `clara@${wahl.adresse}` }, to: [beimAmt, beiWerft], subject: `Rundbrief ${lauf}`, text: 'T', sentAt: jetzt() };
  const bekam = async (api) => (await api.hole('mail')).mail.filter((m) => m.subject === rundbrief.subject);
  await erwarte('Post ohne thread und official', nachricht('mail.send', { mail: rundbrief, recipients: [beimAmt.id] }), 'accepted', async (q) => q.result.delivered.length === 1 && (await bekam(werft)).length === 0);
  await erwarte('dieselbe Post an einen weiteren Empfänger', nachricht('mail.send', { mail: rundbrief, recipients: [beimAmt.id, beiWerft.id] }), 'accepted',
    async (q) => q.result.delivered.length === 2 && (await bekam(werft)).length === 1 && (await bekam(amt)).length === 1);
  const [gezeigt] = await bekam(amt);
  if (gezeigt.from.address !== hier('clara')) abweichungen.push(`Absender mit fremdem Host: angezeigt wird ${gezeigt.from.address}`);
  if (gezeigt.thread !== rundbrief.id || gezeigt.official !== false) abweichungen.push(`Post ohne thread und official: ${JSON.stringify([gezeigt.thread, gezeigt.official])}`);
  const anhang = { name: 'x.bin', digest: sha256('x'), content: Buffer.from('x').toString('base64') };
  const brief = (aendern) => nachricht('mail.send', { mail: { ...rundbrief, id: crypto.randomUUID(), subject: 'Probe', ...aendern }, recipients: [beimAmt.id] });
  await erwarte('Anhang ohne mediaType und size', brief({ attachments: [anhang] }), 'accepted');
  await erwarte('Anhang ohne Inhalt', brief({ attachments: [ohne(anhang, 'content')] }), 'invalid_data');
  const andererStaat = { id: `${gegen}.state`, name: 'Fremder' };
  await erwarte('Post, Handelnder aus anderem Staat', brief({ from: { ...rundbrief.from, actor: andererStaat } }), 'invalid_data');

  // Post, Ereignisse und Nachweise mit fremder Herkunft
  await erwarte('Post im Namen eines anderen Staats', nachricht('mail.send', { ...post, mail: { ...post.mail, id: crypto.randomUUID(), from: { ...post.mail.from, id: `${gegen}.state` } } }), 'not_allowed');
  const e = { mulink: '1.0', id: crypto.randomUUID(), topic: 'news.article', origin: wir.id, source: wir.kurzform(wir.eigener('staat')), time: jetzt(), title: `Probe ${lauf}`, visibility: 'public', data: {} };
  const ereignis = (aendern = {}) => nachricht('event.publish', { event: wir.unterschreiben(TYP.ereignis, { ...e, ...aendern }) });
  await erwarte('Ereignis', ereignis(), 'accepted');
  await erwarte('Ereignis, gleiche Kennung, anderer Inhalt', ereignis({ title: 'anders' }), 'conflict');
  await erwarte('Ereignis ohne Abo', ereignis({ id: crypto.randomUUID(), topic: 'exchange.listing' }), 'rejected_by_policy');
  await erwarte('Ereignis ohne Abo, ausgewählt', ereignis({ id: crypto.randomUUID(), topic: 'probe.meldung', visibility: 'selected' }), 'accepted');
  // Das Modul Börse ist bei der Gegenstelle nicht eingeschaltet (Kapitel 06, Abschnitt 3, Punkt 4).
  await erwarte('Ereignis eines abgeschalteten Moduls, ausgewählt', ereignis({ id: crypto.randomUUID(), topic: 'exchange.listing', visibility: 'selected' }), 'unsupported');
  const clara = wir.kurzform(wir.eigener('clara'));
  for (const topic of ['news.announcement', 'diplomacy.treaty', 'state.office', 'economy.statistics', 'trade.sanction']) {
    await erwarte(`${topic} von einer Figur`, ereignis({ id: crypto.randomUUID(), topic, source: clara, visibility: 'selected' }), 'invalid_data');
  }
  await erwarte('Amtliches von einer Behörde', ereignis({ id: crypto.randomUUID(), topic: 'state.office', source: wir.kurzform(wir.eigener('amt')), visibility: 'selected' }), 'accepted');
  const frueher = crypto.randomUUID();
  await erwarte('Amtliches ohne Angabe der Art', ereignis({ id: frueher, topic: 'state.office', source: ohne(clara, 'kind'), visibility: 'selected' }), 'accepted');
  await erwarte('Rückzug davon, die Art steht dabei', ereignis({ id: crypto.randomUUID(), topic: 'state.office', source: clara, visibility: 'selected', replaces: frueher }), 'accepted');
  await erwarte('Rückzug eines unbekannten Ereignisses durch eine Figur', ereignis({ id: crypto.randomUUID(), topic: 'state.office', source: clara, visibility: 'selected', replaces: crypto.randomUUID() }), 'invalid_data');
  await erwarte('Ereignis fremder Quelle', ereignis({ id: crypto.randomUUID(), source: { id: `${gegen}.state`, name: 'x' } }), 'invalid_data');
  await erwarte('Ereignis fremder Herkunft', ereignis({ id: crypto.randomUUID(), origin: gegen }), 'invalid_data');
  await erwarte('Ereignis, Handelnder aus anderem Staat', ereignis({ id: crypto.randomUUID(), source: { ...e.source, actor: andererStaat } }), 'invalid_data');
  await erwarte('Ereignis mit falschen Daten', ereignis({ id: crypto.randomUUID(), topic: 'diplomacy.recognition', data: { state: 5 } }), 'accepted');
  const ausweis = lesen(wir.nachweise.liste().find((n) => n.title === `Segelschein ${lauf}`).jws, TYP.nachweis).inhalt;
  const nachweis = (aendern) => nachricht('credential.issue', { credential: wir.unterschreiben(TYP.nachweis, { ...ausweis, id: crypto.randomUUID(), issuedAt: jetzt(), ...aendern }) });
  await erwarte('Nachweis einer fremden Stelle', nachweis({ issuer: { ...ausweis.issuer, id: `${gegen}.state` } }), 'invalid_data');
  const firma = wir.eigener('kontor');
  const vonFirma = { state: wir.id, id: firma.id, name: 'Kontor', kind: 'company' };
  await erwarte('Reisepass von einer Firma', nachweis({ issuer: vonFirma, kind: 'passport' }), 'invalid_data');
  await erwarte('Zeugnis von einer Firma', nachweis({ issuer: vonFirma, kind: 'certificate' }), 'accepted');
  await erwarte('Nachweis über 131072 Byte', nachweis({ claims: { text: 'x'.repeat(131072) } }), 'too_large');
  await erwarte('Nachweis für Unbekannte', nachweis({ subject: { ...ausweis.subject, id: `${gegen}.gibtesnicht` } }), 'unknown_recipient');

  const { jws: ersterNachweis } = wir.nachweise.liste().find((n) => n.id === ausweis.id);
  const erneut = wir.unterschreiben(TYP.nachweis, ausweis);
  assert.notEqual(erneut, ersterNachweis, 'Seit dem Ausstellen haben wir den Schlüssel gewechselt.');
  await erwarte('derselbe Nachweis, neu unterschrieben', nachricht('credential.issue', { credential: erneut }), 'accepted');
  await erwarte('gleiche Nummer, anderer Nachweis', nachweis({ id: ausweis.id, title: 'Kapitänspatent' }), 'conflict');
  const auskunft = { mulink: '1.0', credential: ausweis.id, issuer: wir.id, status: 'valid', checkedAt: jetzt() };
  await erwarte('Statusauskunft für einen fremden Aussteller', nachricht('credential.status', { status: wir.unterschreiben(TYP.status, { ...auskunft, issuer: gegen }) }), 'invalid_data');
  await erwarte('Statusauskunft zu unbekannter Nummer', nachricht('credential.status', { status: wir.unterschreiben(TYP.status, { ...auskunft, credential: crypto.randomUUID() }) }), 'accepted', (q) => q.result.known === false);
  const mitGrund = (reason) => nachricht('credential.status', { status: wir.unterschreiben(TYP.status, { ...auskunft, status: 'revoked' }), reason });
  await erwarte('Widerruf mit Grund', mitGrund(`Falsche Angaben ${lauf}`), 'accepted', (q) => q.result.known === true);
  const oeffentlich = (await sie.absenden('nachweise/pruefen', 'Prüfen', { code: ersterNachweis })).lesbar;
  if (oeffentlich.includes(`Falsche Angaben ${lauf}`)) abweichungen.push('Widerruf mit Grund: Die öffentliche Prüfung zeigt den Grund');
  await erwarte('Widerruf ist endgültig', nachricht('credential.status', { status: wir.unterschreiben(TYP.status, auskunft) }), 'accepted', async () => (await milan.hole('credentials/' + ausweis.id)).status === 'revoked');

  // Abgleich
  await erwarte('Abgleich zu unbekanntem Vorgang', nachricht('case.sync', { case: crypto.randomUUID(), after: 0 }), 'accepted', (q) => q.result.known === false && q.result.entries.length === 0);
  await erwarte('Abgleich zu bekanntem Vorgang', nachricht('case.sync', { case: visum, after: 1 }), 'accepted', (q) => q.result.known && q.result.entries.length === unser(visum).stand.nr - 1 && q.result.head.digest === unser(visum).stand.kopf);

  // Wir führen das Protokoll, aber falsch.
  const neu = async () => {
    const { id } = await milan.eroeffne('visa.application', { authority: [hier('amt')] }, { purpose: 'Probe', arrival: '2027-03-01' });
    await zustand(id, milan, 'submitted');
    return id;
  };
  const eintrag = (id, aendern, daten = { question: 'Warum?' }, aktion = 'ask', imSchritt = {}) => {
    const { stand, art } = unser(id);
    const behoerde = stand.beteiligte.authority[0];
    const step = wir.unterschreiben(TYP.schritt, { mulink: '1.0', case: id, step: crypto.randomUUID(), type: art.type, version: 1, action: aktion, author: wir.id, role: 'authority', party: behoerde.id,
      actor: { name: 'Prüfung', automated: true }, time: jetzt(), base: { seq: stand.nr, digest: stand.kopf }, data: daten, ...imSchritt });
    return nachricht('case.entry', { entry: wir.unterschreiben(TYP.eintrag, { mulink: '1.0', case: id, type: art.type, version: 1, host: wir.id, seq: stand.nr + 1, prev: stand.kopf, time: jetzt(), status: 'question', step, ...aendern }) });
  };
  const zustellung = (data) => {
    const [amtHier, person] = [wir.kurzform(wir.eigener('amt')), ohne(milanDort, 'status')];
    const kopf = { mulink: '1.0', case: crypto.randomUUID(), type: 'document.delivery', version: 1 };
    const step = wir.unterschreiben(TYP.schritt, { ...kopf, step: crypto.randomUUID(), action: 'open', author: wir.id, role: 'sender', party: amtHier.id, actor: { name: 'Prüfung', automated: true }, time: jetzt(), base: null,
      title: 'Zustellung', parties: { sender: [{ ...amtHier, state: wir.id }], recipient: [person] }, data });
    return nachricht('case.entry', { entry: wir.unterschreiben(TYP.eintrag, { ...kopf, host: wir.id, seq: 1, prev: null, time: jetzt(), status: 'served', step }) });
  };
  const milanDort = await wir.teilnehmerFinden(adressen.milan);
  await erwarte('Eintrag mit einer Datei, deren Inhalt nirgends steht', zustellung({ kind: 'note', name: 'x', text: 'x', annexes: [ohne(anhang, 'content')] }), 'invalid_data');
  const antragVon = (id) => lesen(lesen(wir.vorgaenge.eintraege(id)[0].jws, TYP.eintrag).inhalt.step, TYP.schritt).inhalt.step;
  const haelt = async (id) => (await milan.vorgang(id)).frozen !== null;
  let id = await neu();
  await erwarte('Eintrag mit falschem Zustand', eintrag(id, { status: 'granted' }), 'conflict', () => haelt(id));
  id = await neu();
  await erwarte('Eintrag ohne Pflichtfeld', eintrag(id, {}, {}), 'invalid_data', () => haelt(id));
  id = await neu();
  await erwarte('Eintrag mit falschem Vorgänger', eintrag(id, { prev: 'a'.repeat(64) }), 'conflict', () => haelt(id));
  id = await neu();
  // Die Kennung gehört schon zum Antrag, also zu einem Schritt eines anderen Verfassers (Kapitel 05, Abschnitt 7, Punkt 19).
  await erwarte('Eintrag mit der Schrittkennung eines anderen Verfassers', eintrag(id = await neu(), {}, { question: 'x' }, 'ask', { step: antragVon(id) }), 'conflict', () => haelt(id));
  id = await neu();
  await erwarte('Eintrag aus der Zukunft', eintrag(id, { time: zeittext(wir.uhr() + 900) }), ['invalid_request', 'invalid_data'], async () => !(await haelt(id)));
  await erwarte('Eintrag, Handelnder aus anderem Staat', eintrag(id, {}, { question: 'x' }, 'ask', { actor: andererStaat }), 'invalid_data');
  await erwarte('Eintrag mit Lücke', eintrag(id, { seq: 3 }), 'gap', (q) => q.error.details?.have === 1 && q.error.temporary === true);
  await sie.arbeiten();
  if (!wir.speicher.alle("SELECT jws FROM eingang WHERE typ = 'case.sync'").some((z) => lesen(z.jws, TYP.nachricht).inhalt.body.case === id)) abweichungen.push('Eintrag mit Lücke: Es folgte kein case.sync');
  await erwarte('Schritt aus der Zeit vor seinem Schlüssel', eintrag(id, {}, { question: 'x' }, 'ask', { time: zeittext(wir.uhr() - 5000) }), 'unknown_key', async () => !(await haelt(id)));
  await erwarte('Rückzug, obwohl wir das Protokoll führen', nachricht('case.sync', { case: id, after: 0, withdraw: crypto.randomUUID() }), 'invalid_request');
  await erwarte('Eintrag richtig', eintrag(id, {}), 'accepted', (q) => q.result.seq === 2);
  await erwarte('zweite Fassung desselben Eintrags', eintrag(id, {}, { question: 'Anders?' }), 'conflict', () => haelt(id));
  wir.speicher.tun("UPDATE vorgaenge SET angehalten = 'Probe' WHERE id = ?", id);

  // Nachweise in Einträgen: schon vergebene Nummer, unbekannter Schlüssel, falsche Unterschrift
  const erteilung = (vorgang, aendern, signieren = (inhalt) => wir.unterschreiben(TYP.nachweis, inhalt)) => {
    const { stand } = unser(vorgang);
    const credential = signieren({ ...ohne(ausweis, 'claims'), id: crypto.randomUUID(), kind: 'visa', title: 'Visum', claims: {}, issuer: { state: wir.id, id: stand.beteiligte.authority[0].id, name: 'Amt' }, subject: ohne(stand.beteiligte.applicant[0], 'state', 'kind'),
      issuedAt: jetzt(), case: vorgang, ...aendern });
    return { credential, jws: eintrag(vorgang, { status: 'granted' }, { validFrom: '2027-01-01', validUntil: '2027-12-31', credential }, 'grant') };
  };
  id = await neu();
  await erwarte('Nachweis im Vorgang, Nummer schon vergeben', erteilung(id, { id: ausweis.id }).jws, 'conflict', () => haelt(id));
  const mitFremdem = (kid, paar = schluesselpaar()) => (inhalt) => unterschreiben(TYP.nachweis, `${wir.id}#${kid}`, paar.geheim, inhalt);
  id = await neu();
  const ungeprueft = erteilung(id, {}, mitFremdem('k99'));
  await erwarte('Nachweis im Vorgang mit unbekanntem Schlüssel', ungeprueft.jws, 'accepted', async () => !(await haelt(id)));
  const gezeigterNachweis = await milan.hole('credentials/' + lesen(ungeprueft.credential, TYP.nachweis).inhalt.id).catch((f) => ({ fehler: f.code }));
  if (gezeigterNachweis.authentic === true) abweichungen.push('Nachweis im Vorgang mit unbekanntem Schlüssel: gilt schon als echt');
  id = await neu();
  await erwarte('Nachweis im Vorgang mit falscher Unterschrift', erteilung(id, {}, mitFremdem('k1')).jws, 'invalid_data', () => haelt(id));
  assert.deepEqual(abweichungen, []);
});

/** Ein Eintrag, den `host` als Protokollführer von Hand unterschreibt, am eigenen Programm vorbei. `step` gibt einen fertigen Schritt vor. */
function gefaelscht(host, id, action, { role, data = {}, step }) {
  const { art, stand } = host.vorgaenge.vorgang(id);
  const kopf = { mulink: '1.0', case: id, type: art.type, version: 1 };
  step ??= host.unterschreiben(TYP.schritt, { ...kopf, step: crypto.randomUUID(), action, author: host.id, role, party: stand.beteiligte[role][0].id, actor: { name: 'Prüfung', automated: true },
    time: zeittext(host.uhr()), base: { seq: stand.nr, digest: stand.kopf }, data });
  const { zustand: status } = auswerten(art, stand, lesen(step, TYP.schritt).inhalt);
  return host.unterschreiben(TYP.eintrag, { ...kopf, host: host.id, seq: stand.nr + 1, prev: stand.kopf, time: zeittext(host.uhr()), status, step });
}
/** Wirft einen Eintrag ein und meldet, ob das Kürzel stimmt und ob die Gegenstelle anhält. */
async function urteil(entry, api) {
  const q = quittung(await einwerfen(nachricht('case.entry', { entry })));
  const { frozen } = (await api.vorgang(lesen(entry, TYP.eintrag).inhalt.case)) ?? {};
  return `${q.status === 'accepted' ? 'accepted' : q.error.code}${frozen ? ', hält an' : ''}`;
}

/** Eine Bestellung der Gegenstelle bei uns über 10 Meter, 4 davon sind geliefert. */
const geliefert = async () => {
  const { id } = await werft.eroeffne('trade.order', { seller: [hier('kontor')] }, { items: [{ name: 'Tau', quantity: '10', unit: 'Meter' }] });
  await zustand(id, werft, 'submitted');
  tun(id, 'confirm');
  await zustand(id, werft, 'confirmed');
  tun(id, 'ship', { deliveryNote: 'L1', shipped: [{ position: 1, quantity: '4' }] });
  await zustand(id, werft, 'in_delivery');
  return id;
};

await pruefe('Wir betrügen als Verkäufer und Bank: Die Gegenstelle prüft für ihre eigenen Bücher (Kapitel 08, Abschnitt 1.3)', async () => {
  const [soll, ist] = [{}, {}];
  const erwarte = async (name, entry, api, urteile) => { soll[name] = urteile; ist[name] = await urteil(entry, api); };

  const versand = (id, deliveryNote, ...shipped) => gefaelscht(wir, id, 'ship', { role: 'seller', data: { deliveryNote, shipped: shipped.map(([position, quantity]) => ({ position, quantity })) } });
  await erwarte('mehr geliefert als bestellt, auf zwei Zeilen verteilt', versand(await geliefert(), 'L2', [1, '4'], [1, '3']), werft, 'invalid_data, hält an');
  await erwarte('Lieferschein doppelt', versand(await geliefert(), 'L1', [1, '1']), werft, 'conflict, hält an');
  await erwarte('unbekannte Position', versand(await geliefert(), 'L2', [2, '1']), werft, 'invalid_data, hält an');
  await erwarte('Abschluss ohne Eingang', gefaelscht(wir, await geliefert(), 'complete', { role: 'seller' }), werft, 'accepted');

  // Eine falsche Rechnung bewegt noch nichts. Die Gegenstelle nimmt sie an und hält nicht an.
  const { stand: { beteiligte: { seller: issuer, buyer: recipient } } } = unser(await geliefert());
  const kopf = { mulink: '1.0', case: crypto.randomUUID(), type: 'trade.invoice', version: 1 };
  const step = wir.unterschreiben(TYP.schritt, { ...kopf, step: crypto.randomUUID(), action: 'open', author: wir.id, role: 'issuer', party: issuer[0].id, actor: { name: 'Prüfung', automated: true }, time: zeittext(wir.uhr()), base: null, title: 'Falsche Rechnung',
    parties: { issuer, recipient }, data: rechnungsdaten(`F-${lauf}`, 'Tau', '1', '5.00', '6.00') });
  await erwarte('Rechnung mit falscher Summe', wir.unterschreiben(TYP.eintrag, { ...kopf, host: wir.id, seq: 1, prev: null, time: zeittext(wir.uhr()), status: 'issued', step }), werft, 'accepted');

  // Clara lässt ein Konto bei der Gegenstelle belasten, erst ihr eigenes, dann ein fremdes. Wir schreiben gut, ohne die Freigabe abzuwarten.
  const [clara, firma] = [await claraHat(), await stand(kontoWerft)];
  const { annehmen } = wir.posteingang;
  wir.posteingang.annehmen = async () => ({ status: 503, koerper: { error: { code: 'unavailable', message: 'Probe', temporary: true } } }); // Ihre Freigabe soll uns nicht erreichen.
  try {
    for (const [name, konto] of [['Gutschrift ohne Freigabe, eigenes Konto', kontoClara], ['Gutschrift ohne Freigabe, fremdes Konto', kontoWerft]]) {
      const abbuchung = await abbuchen('1.00', konto);
      assert.equal(unser(abbuchung).stand.zustand, 'submitted');
      await erwarte(name, gefaelscht(wir, abbuchung, 'credit', { role: 'payeeBank' }), zentrale, 'invalid_transition, hält an');
      wir.speicher.tun("UPDATE vorgaenge SET angehalten = 'Probe' WHERE id = ?", abbuchung);
    }
  } finally {
    wir.posteingang.annehmen = annehmen;
  }
  assert.deepEqual([await claraHat(), await stand(kontoWerft)], [clara, firma], 'Kein Konto ist belastet.');

  // Für den Kredit geben wir uns kurz als Bank aus.
  const angebot = wir.angeboten;
  const nennen = async (arten) => { wir.speicher.zusammen(() => { wir.speicher.merken('angebot', arten); wir.profilErneuern(); wir.bekanntgeben(); }); await bis('Profil zugestellt', () => letzte('state.updated').stand === 'zugestellt'); };
  await nennen([...angebot, 'bank.loan']);
  try {
    const bedingungen = { principal: taler('1200.00'), decimals: 2, annualRate: '6', installments: 6, interval: 'month', repayment: 'annuity', extraEffect: 'shorter' };
    const betrag = (n) => `${n / 100000000n}.${String((n % 100000000n) / 1000000n).padStart(2, '0')}`;
    const plan = (erste) => tilgungsplan(bedingungen, erste).map((z) => Object.fromEntries(Object.entries(z).map(([k, w]) => [k, typeof w === 'bigint' ? betrag(w) : w])));
    // Ausgezahlt wird immer heute, denn einen Tag in der Zukunft lehnt die Gegenstelle ab. Verspätet ist das, wenn die erste Rate heute fällig ist.
    const inEinemMonat = spaeter(heute, 'month', 1);
    const faelltHeute = (d) => Object.assign(d, { firstDue: heute, schedule: plan(heute) });
    const angenommen = async (aendern = () => {}, ziel = {}) => {
      const { id: kredit } = await milan.eroeffne('bank.loan', { bank: [hier('bank')] }, { amount: bedingungen.principal, purpose: 'Boot' });
      await zustand(kredit, milan, 'applied');
      const daten = { ...bedingungen, firstDue: inEinemMonat, schedule: plan(inEinemMonat), totalInterest: taler('21.08') };
      aendern(daten);
      tun(kredit, 'offer', daten);
      await zustand(kredit, milan, 'offered');
      await milan.handle(kredit, 'accept', ziel);
      await zustand(kredit, milan, 'accepted');
      return kredit;
    };
    const auszahlung = (kredit, data) => gefaelscht(wir, kredit, 'disburse', { role: 'bank', data: { disbursedOn: heute, payoutMethod: 'cash', ...data } });
    const verspaetet = { firstDue: inEinemMonat, schedule: plan(inEinemMonat) };
    await erwarte('Auszahlung rechtzeitig, mit neuem Plan', auszahlung(await angenommen(), { schedule: plan(inEinemMonat) }), milan, 'invalid_data, hält an');
    await erwarte('Auszahlung verspätet, ohne neuen Plan', auszahlung(await angenommen(faelltHeute), {}), milan, 'invalid_data, hält an');
    await erwarte('Auszahlung verspätet, ein Cent zu viel', auszahlung(await angenommen(faelltHeute), { ...verspaetet, schedule: verspaetet.schedule.with(2, { ...verspaetet.schedule[2], interest: '4.03' }) }), milan, 'invalid_data, hält an');
    await erwarte('Auszahlung verspätet, erste Rate zu früh', auszahlung(await angenommen(faelltHeute), { firstDue: spaeter(heute, 'day', 1), schedule: plan(spaeter(heute, 'day', 1)) }), milan, 'invalid_data, hält an');
    await erwarte('Auszahlung verspätet, richtig', auszahlung(await angenommen(faelltHeute), verspaetet), milan, 'accepted');
    await erwarte('Auszahlung mit einem Tag in der Zukunft', auszahlung(await angenommen(), { disbursedOn: spaeter(heute, 'day', 3) }), milan, 'invalid_data, hält an');
    await erwarte('Auszahlung durch unbekannte Überweisung', auszahlung(await angenommen(), { payoutMethod: 'transfer', payoutPayment: crypto.randomUUID() }), milan, 'unavailable');
    const fremde = wir.vorgaenge.liste().find((v) => v.art.type === 'payment.transfer' && v.stand.zustand === 'completed');
    await erwarte('Auszahlung durch fremde Überweisung', auszahlung(await angenommen(), { payoutMethod: 'transfer', payoutPayment: fremde.id }), milan, 'invalid_data, hält an');
    await erwarte('Auszahlung nach einem Angebot mit falschem Plan', auszahlung(await angenommen((d) => { d.schedule[0].interest = '7.00'; d.schedule[0].payment = '204.51'; }), {}), milan, 'accepted');

    // Zulässig, aber auffällig: Eine Auszahlung über dem Limit übernimmt die Gegenstelle. Sie bucht nicht selbst, eine Person der Bank entscheidet.
    const { id: antrag } = await milan.eroeffne('bank.account', { bank: [zentralbank] }, { accountKind: 'current', currency: taler('0').currency });
    await bis('Konto eröffnet', async () => (await milan.vorgang(antrag)).status === 'active');
    const konto = (await milan.vorgang(antrag)).data.accountNumber;
    const guthaben = async () => Number((await milan.hole('bank/accounts/' + konto)).balances?.[0]?.amount ?? 0);
    const wohin = { payoutBank: { id: zentralbank, name: 'Bank' }, payoutAccount: konto };
    const mitBetrag = (summe) => (d) => Object.assign(d, { principal: taler(summe), annualRate: '0', installments: 1, totalInterest: taler('0'), schedule: [{ number: 1, due: d.firstDue, payment: summe, interest: '0', principal: summe, balance: '0' }] });
    await erwarte('Auszahlung im Limit', auszahlung(await angenommen(mitBetrag('50.00'), wohin), { payoutMethod: 'transfer' }), milan, 'accepted');
    assert.equal(await guthaben(), 50);
    await erwarte('Auszahlung über dem Limit', auszahlung(await angenommen(mitBetrag('5000000.00'), wohin), { payoutMethod: 'transfer' }), milan, 'accepted');
    assert.equal(await guthaben(), 50);
    assert.match((await sie.seite('bank/banken/' + zentralbank)).lesbar, /Zahlungseingänge zur Freigabe.*5\.000\.000,00/);
  } finally {
    await nennen(angebot);
  }
  assert.deepEqual(ist, soll);
});

await pruefe('Ein Eingang ein zweites Mal eingetragen: Die Gegenstelle lehnt ab und hält an (Kapitel 08, Abschnitte 1.3 und 3.4)', async () => {
  const id = await geliefert();
  await werft.handle(id, 'receive', { deliveryNote: 'L1', received: [{ position: 1, quantity: '4' }] });
  await bis('Eingang eingetragen', () => unser(id).stand.nr === 4);
  const { step } = lesen(wir.vorgaenge.eintraege(id).at(-1).jws, TYP.eintrag).inhalt;
  assert.equal(await urteil(gefaelscht(wir, id, 'receive', { step }), werft), 'conflict, hält an');
});

await pruefe('Protokollführer: Lehnt ein Beteiligter einen Eintrag ab, hält die Gegenstelle den Vorgang an (Kapitel 05, Abschnitt 10)', async () => {
  const { annehmen } = wir.posteingang;
  const abweichungen = [];
  for (const [kuerzel, haelt, unterschrieben = true] of [['invalid_request', true], ['unknown_key', true], ['unknown_key', false, false], ['conflict', true], ['unsupported', false]]) {
    const id = await wir.vorgaenge.eroeffnen('visa.application', { als: 'clara', beteiligte: { authority: [adressen.amt] }, daten: { purpose: `Ablehnung ${kuerzel}`, arrival: '2027-03-01' } });
    await zustand(id, amt, 'submitted');
    let gefragt = 0;
    wir.posteingang.annehmen = async (koerper) => {
      const g = lesen(JSON.parse(koerper).message, TYP.nachricht);
      if (g.inhalt.type !== 'case.entry') return annehmen(koerper);
      gefragt++;
      if (!unterschrieben) return { status: 401, koerper: { error: { code: kuerzel, message: 'Probe', temporary: false } } };
      return { status: 422, koerper: { receipt: wir.unterschreiben(TYP.quittung, { mulink: '1.0', message: g.inhalt.id, digest: g.digest, from: wir.id, to: gegen, time: zeittext(wir.uhr()), status: 'rejected', result: {}, error: { code: kuerzel, message: 'Probe', temporary: false } }) } };
    };
    try {
      await amt.handle(id, 'ask', { question: 'Warum?' });
      await sie.arbeiten();
    } finally {
      wir.posteingang.annehmen = annehmen;
    }
    const { frozen } = await amt.vorgang(id);
    if (!gefragt || (frozen !== null) !== haelt) abweichungen.push(`${kuerzel}${unterschrieben ? '' : ' ohne Unterschrift'}: ${gefragt} Zustellungen, angehalten: ${frozen}`);
    if (unterschrieben) continue;
    wir.versand.wecken(gegen);
    await einwerfen(nachricht('case.list', {})); // ein Lebenszeichen
    await bis('Der Eintrag kommt noch einmal', () => unser(id).stand.nr === 2);
  }
  assert.deepEqual(abweichungen, []);
});

const sortiert = (wert) => JSON.stringify(wert, (_, w) => (istObjekt(w) ? Object.fromEntries(Object.entries(w).sort(([a], [b]) => (a < b ? -1 : 1))) : w));
// Ein dritter Staat. Sein erster Schlüssel ist eine Stunde alt, damit sich ein Widerruf in der Vergangenheit spielen lässt.
const fremder = Staat.anlegen(join(ordner, 'fremder'), { name: `Dritter ${lauf}`, adresse: `127.0.0.1:${port + 1}`, port: port + 1, test: true }, { uhr: () => Math.floor(Date.now() / 1000) - 3600 });
fremder.uhr = wir.uhr;
fremder.teilnehmerAnlegen('maria', 'Maria Drei');
fremder.teilnehmerAnlegen('amt', 'Amt Drei', 'institution');
let seinServer;
const seinerStarten = async () => (seinServer = await serverStarten(fremder, { port: port + 1 }));
const seinerBeenden = async () => { seinServer.closeAllConnections(); await new Promise((fertig) => seinServer.close(fertig)); };
await seinerStarten();

await pruefe('Unbekannter Verfasser: Der Eintrag wartet, bis die Gegenstelle ihn über seine Adresse findet (Kapitel 05, Abschnitt 7)', async () => {
  // Wir führen das Protokoll. Die Gegenstelle kennt den dritten Staat noch nicht.
  await fremder.verbinden(wir.adresse);
  await fremder.versand.zustellen();
  wir.annehmen(fremder.id);
  await bis('mit dem dritten Staat verbunden', () => fremder.partner(wir.id).stand === 'connected');
  const id = await wir.vorgaenge.eroeffnen('treaty', { als: 'staat', beteiligte: { party: [wahl.adresse, fremder.adresse] }, daten: { name: 'Zu dritt', text: 'Alle dürfen fischen.' } });
  await bis('Entwurf überall da', async () => (await staat.vorgang(id))?.seq === 1 && fremder.vorgaenge.vorgang(id));
  await seinerBeenden();
  fremder.vorgaenge.handeln(id, 'agree');
  await fremder.versand.zustellen();
  assert.equal(unser(id).stand.nr, 2);
  await wir.versand.zustellen();
  assert.deepEqual([letzte('case.entry').stand, JSON.parse(letzte('case.entry').fehler ?? '{}').code], ['wartet', 'unavailable']);
  const v = await staat.vorgang(id);
  assert.deepEqual([v.seq, v.frozen], [1, null], 'Ungeprüftes steht nicht im Vorgang, und er läuft weiter.');
  await seinerStarten();
  wir.versand.wecken(gegen);
  await bis('Eintrag nachgeholt', async () => (await staat.vorgang(id)).seq === 2);
});

await pruefe('Die Zusage zur Verbindung geht allen anderen Nachrichten voraus (Kapitel 03, Abschnitt 4)', async () => {
  const angekommen = [];
  let offline = true;
  const annehmen = fremder.posteingang.annehmen.bind(fremder.posteingang);
  fremder.posteingang.annehmen = async (koerper) => {
    angekommen.push(lesen(JSON.parse(koerper).message, TYP.nachricht).inhalt.type);
    return offline ? { status: 503, koerper: { error: { code: 'unavailable', message: 'Probe', temporary: true } } } : annehmen(koerper);
  };
  const abonnieren = fremder.empfang['event.subscribe'];
  fremder.empfang['event.subscribe'] = (von, { topics }) => { // Nachrichten verweigert er, alles andere erlaubt er.
    const denied = topics.filter((t) => t === 'news.*');
    if (denied.length < topics.length) abonnieren(von, { topics: topics.filter((t) => !denied.includes(t)) });
    return { denied };
  };
  await fremder.verbinden(wahl.adresse, 'Prüfung');
  await fremder.versand.zustellen();
  await sie.absenden(`verwaltung/partner/${fremder.id}`, 'Annehmen');
  for (let i = 0; i < 3; i++) await sie.arbeiten();
  assert.deepEqual([...new Set(angekommen)], ['link.accept']);
  offline = false;
  await einwerfen(nachricht('link.request', { address: fremder.adresse, profile: fremder.profil }, {}, fremder)); // ein Lebenszeichen
  await bis('dritter Staat verbunden', () => fremder.partner(gegen).stand === 'connected', 40);
  await bis('Abo nachgeholt', () => angekommen.includes('event.subscribe'), 40);
});

await pruefe('Verweigertes Abo: Die Gegenstelle nimmt zu diesem Thema nichts an (Kapitel 06, Abschnitt 4)', async () => {
  const gewuenscht = () => fremder.speicher.alle("SELECT jws FROM eingang WHERE typ = 'event.subscribe' AND von = ?", gegen).flatMap((z) => lesen(z.jws, TYP.nachricht).inhalt.body.topics);
  await bis('Abos da', () => ['news.*', 'diplomacy.*'].every((t) => gewuenscht().includes(t)), 40);
  const schicken = async (topic) => {
    const q = quittung(await einwerfen(nachricht('event.publish', { event: fremder.unterschreiben(TYP.ereignis, { mulink: '1.0', id: crypto.randomUUID(), topic, origin: fremder.id, source: fremder.kurzform(fremder.eigener('staat')), time: zeittext(fremder.uhr()), title: `Probe ${lauf}`, visibility: 'public', data: {} }) }, {}, fremder)));
    return q.error?.code ?? q.status;
  };
  assert.deepEqual([await schicken('news.article'), await schicken('diplomacy.treaty')], ['rejected_by_policy', 'accepted']);
});

await pruefe('Anerkennung: Der betroffene Staat bekommt sie auch ohne Abo (Kapitel 06, Abschnitt 6)', async () => {
  fremder.ereignisse.abbestellen(gegen, ['news.*', 'diplomacy.*', 'state.*']);
  await fremder.versand.zustellen();
  assert.equal(fremder.speicher.eine("SELECT stand FROM ausgang WHERE typ = 'event.unsubscribe'").stand, 'zugestellt');
  await staat.sende('events', { topic: 'diplomacy.recognition', title: `Anerkennung ${lauf}`, data: { state: fremder.id, status: 'recognized' }, id: crypto.randomUUID() });
  await bis('Anerkennung da', () => fremder.ereignisse.anerkennung(gegen, fremder.id) === 'recognized');
});

await pruefe('Anerkennung: Für den Staat spricht nur der Staat (Kapitel 06, Abschnitt 6, und Kapitel 10, Abschnitt 4)', async () => {
  const abweichungen = [];
  for (const topic of ['diplomacy.recognition', 'diplomacy.treaty', 'state.office', 'trade.sanction', 'economy.rate', 'economy.statistics', 'exchange.listing', 'exchange.prices']) {
    const ist = await werft.sende('events', { topic, title: `Anmaßung ${lauf}`, data: { state: wir.id, status: 'none' }, id: crypto.randomUUID() }).then(() => 'angenommen', (f) => f.code);
    if (ist !== 'not_allowed') abweichungen.push(`${topic} von einer Firma: ${ist}`);
  }
  // Unsere Erklärungen: Die einer Behörde ist nur eine Nachricht.
  const erklaeren = async (quelle, status) => {
    const event = wir.unterschreiben(TYP.ereignis, { mulink: '1.0', id: crypto.randomUUID(), topic: 'diplomacy.recognition', origin: wir.id, source: wir.kurzform(wir.eigener(quelle)), time: zeittext(wir.uhr()), title: `Haltung ${quelle} ${status} ${lauf}`, visibility: 'public', data: { state: gegen, status } });
    const q = quittung(await einwerfen(nachricht('event.publish', { event })));
    return q.error?.code ?? q.status;
  };
  const unsereHaltung = async () => (await sie.seite(`diplomatie/${wir.id}`)).lesbar.match(/Ihre Haltung (Anerkannt|Nicht anerkannt)/)?.[1];
  assert.equal(await erklaeren('amt', 'recognized'), 'accepted');
  if ((await unsereHaltung()) !== 'Nicht anerkannt') abweichungen.push('Die Erklärung einer Behörde ändert den Stand.');
  assert.equal(await erklaeren('staat', 'recognized'), 'accepted');
  if ((await unsereHaltung()) !== 'Anerkannt') abweichungen.push('Die Erklärung des Staats ändert den Stand nicht.');
  // Ohne Abo kommt nur eine echte Anerkennung durch (Abschnitt 3, Punkt 3).
  await sie.absenden(`verwaltung/partner/${wir.id}`, 'Abbestellen');
  const abbestellt = wir.speicher.eine("SELECT jws FROM eingang WHERE typ = 'event.unsubscribe' ORDER BY zeit DESC");
  assert.deepEqual(abbestellt && lesen(abbestellt.jws, TYP.nachricht).inhalt.body.topics, ['diplomacy.*'], 'Das erste Abo auf der Partnerseite ist nicht mehr „Diplomatie“.');
  if ((await erklaeren('amt', 'none')) !== 'rejected_by_policy') abweichungen.push('Ohne Abo kommt die Erklärung einer Behörde an.');
  if ((await erklaeren('staat', 'none')) !== 'accepted') abweichungen.push('Ohne Abo kommt die Erklärung des Staats nicht an.');
  if ((await unsereHaltung()) !== 'Nicht anerkannt') abweichungen.push('Ohne Abo ändert die Erklärung des Staats den Stand nicht.');
  const quellen = wir.ereignisse.liste({ herkunft: gegen }).filter((e) => e.thema === 'diplomacy.recognition').map((e) => e.inhalt.source.id);
  if (!quellen.length || quellen.some((id) => id !== `${gegen}.state`)) abweichungen.push(`Anerkennungen der Gegenstelle stammen von ${quellen}`);
  assert.deepEqual(abweichungen, []);
});

await pruefe('Der dritte Staat mischt sich ein: Seine Schritte und Einträge bleiben ohne Wirkung (Kapitel 05, Abschnitte 6 bis 10)', async () => {
  // Beide Vorgänge laufen zwischen der Gegenstelle und uns. Einmal führt sie das Protokoll, einmal wir.
  const dort = await wir.vorgaenge.eroeffnen('visa.application', { als: 'clara', beteiligte: { authority: [adressen.amt] }, daten: { purpose: 'Zu zweit', arrival: '2027-03-01' } });
  await zustand(dort, amt, 'submitted');
  const { id: bei } = await milan.eroeffne('visa.application', { authority: [hier('amt')] }, { purpose: 'Zu zweit', arrival: '2027-03-01' });
  await zustand(bei, milan, 'submitted');
  const abweichungen = [];
  const beimAmt = ohne(await fremder.teilnehmerFinden(adressen.amt), 'status');
  const eroeffnet = (id) => { // ein richtiger eigener Antrag, nur mit fremder Kennung
    const maria = fremder.kurzform(fremder.eigener('maria'));
    return fremder.unterschreiben(TYP.schritt, { mulink: '1.0', case: id, step: crypto.randomUUID(), type: 'visa.application', version: 1, action: 'open', author: fremder.id, role: 'applicant', party: maria.id, actor: { name: 'Prüfung', automated: true },
      time: zeittext(fremder.uhr()), base: null, title: 'Visum', parties: { applicant: [{ ...maria, state: fremder.id }], authority: [beimAmt] }, data: { purpose: 'x', arrival: '2027-03-01' } });
  };
  const senden = async (name, typ, body, soll, pruefung = () => true) => {
    const q = quittung(await einwerfen(nachricht(typ, body, {}, fremder)));
    const ist = q.status === 'accepted' ? 'accepted' : q.error?.code;
    if (!soll.includes(ist) || !pruefung(q)) abweichungen.push(`${name}: erwartet ${soll.join(' oder ')}, erhalten ${JSON.stringify(q.error ?? q.result)}`);
  };
  for (const [api, id] of [[amt, dort], [milan, bei]]) {
    const { stand } = unser(id);
    const [person, amtDort] = [stand.beteiligte.applicant[0], stand.beteiligte.authority[0]];
    const schritt = (base, aendern) => fremder.unterschreiben(TYP.schritt, { mulink: '1.0', case: id, step: crypto.randomUUID(), type: 'visa.application', version: 1, action: 'withdraw', author: fremder.id, role: 'applicant', party: `${fremder.id}.state`,
      actor: { name: 'Prüfung', automated: true }, time: zeittext(fremder.uhr()), base, data: {}, ...aendern });
    const eintrag = (seq, prev, step, status) => ({ entry: fremder.unterschreiben(TYP.eintrag, { mulink: '1.0', case: id, type: 'visa.application', version: 1, host: fremder.id, seq, prev, time: zeittext(fremder.uhr()), status, step }) });
    const kopf = { seq: stand.nr, digest: stand.kopf };
    const eroeffnung = schritt(null, { action: 'open', title: 'Visum', parties: { applicant: [person], authority: [amtDort] }, data: { purpose: 'x', arrival: '2027-03-01' } });
    await senden('fremder Schritt', 'case.step', { step: schritt(kopf) }, ['not_found']);
    await senden('fremder Abgleich', 'case.sync', { case: id, after: 0 }, ['accepted'], (q) => q.result.known === false);
    await senden('fremder Eintrag mit bekannter Nummer', 'case.entry', eintrag(1, null, eroeffnung, 'submitted'), ['conflict']);
    await senden('fremder Eintrag mit nächster Nummer', 'case.entry', eintrag(stand.nr + 1, stand.kopf, schritt(kopf), 'withdrawn'), ['gap'], (q) => q.error.details?.have === 0);
    await senden('fremder Eintrag mit Lücke', 'case.entry', eintrag(9, stand.kopf, schritt(kopf), 'withdrawn'), ['gap'], (q) => q.error.details?.have === 0);
    await senden('fremder Rückzug', 'case.sync', { case: id, after: 0, withdraw: crypto.randomUUID() }, ['accepted'], (q) => JSON.stringify(sortiert(q.result)) === JSON.stringify(sortiert({ known: false, entries: [], withdrawn: true })));
    // Auf eine Lücke folgt case.sync. Bliebe es nur hier aus, wüsste der Fremde, dass es den Vorgang gibt.
    const gefragt = (vorgang) => fremder.speicher.alle("SELECT jws FROM eingang WHERE typ = 'case.sync' AND von = ?", gegen).map((z) => lesen(z.jws, TYP.nachricht).inhalt.body).filter((x) => x.case === vorgang).map((x) => x.after);
    fremder.empfang['case.sync'] = (_, body) => ({ known: true, entries: [eintrag(1, null, eroeffnung, 'submitted').entry], head: { seq: 9, digest: 'a'.repeat(64) }, ...(body.withdraw && { withdrawn: true }) });
    await sie.arbeiten();
    if (!gefragt(id).length || gefragt(id).some((after) => after !== 0)) abweichungen.push(`Nachfrage beim Fremden: erwartet case.sync mit after 0, erhalten ${JSON.stringify(gefragt(id))}`);
    await senden('fremdes open mit vergebener Kennung', 'case.step', { step: eroeffnet(id) }, ['conflict']);
    const v = await api.vorgang(id);
    if (v.frozen !== null || v.seq !== stand.nr) abweichungen.push(`Der Vorgang steht danach bei ${v.seq}, angehalten: ${v.frozen}`);
  }
  assert.deepEqual(abweichungen, []);
});

await pruefe('Der dritte Staat nennt in seiner Liste einen fremden Vorgang: Die Gegenstelle fragt, als kennte sie ihn nicht (Kapitel 05, Abschnitt 8)', async () => {
  const { id: bekannt } = await milan.eroeffne('visa.application', { authority: [hier('amt')] }, { purpose: 'Liste', arrival: '2027-03-01' });
  await zustand(bekannt, milan, 'submitted');
  const unbekannt = crypto.randomUUID();
  const { 'case.list': liste, 'case.sync': abgleich } = fremder.empfang;
  const gefragt = [];
  fremder.empfang['case.list'] = () => ({ cases: [bekannt, unbekannt].map((id) => ({ case: id, seq: 7, digest: 'a'.repeat(64), host: fremder.id })) });
  fremder.empfang['case.sync'] = (_, body) => { gefragt.push(body); return { known: true, entries: wir.vorgaenge.eintraege(bekannt).map((e) => e.jws), head: { seq: 7, digest: 'a'.repeat(64) } }; };
  try {
    await sie.absenden(`verwaltung/partner/${fremder.id}`, 'Jetzt prüfen und abgleichen');
    await bis('case.sync zu beiden Vorgängen', () => new Set(gefragt.map((x) => x.case)).size === 2);
  } finally {
    Object.assign(fremder.empfang, { 'case.list': liste, 'case.sync': abgleich });
  }
  for (const id of [bekannt, unbekannt]) assert.deepEqual([...new Set(gefragt.filter((x) => x.case === id).map((x) => x.after))], [0]);
  const v = await milan.vorgang(bekannt);
  assert.deepEqual([v.seq, v.frozen], [1, null]);
});

let doppelt;
await pruefe('Dieselbe Nummer von zwei Ausstellern: Ein Fremder stört weder Nachweis noch Vorgang (Kapitel 07, Abschnitt 5, und Kapitel 05, Abschnitt 12)', async () => {
  const beiMilan = ohne(await wir.teilnehmerFinden(adressen.milan), 'state', 'status');
  const nachweis = (staat, id, titel, rest = {}) => staat.unterschreiben(TYP.nachweis, { mulink: '1.0', id, kind: 'certificate', title: `${titel} ${lauf}`, issuer: { state: staat.id, id: `${staat.id}.state`, name: staat.name }, subject: beiMilan,
    claims: {}, validFrom: '2020-01-01', issuedAt: zeittext(wir.uhr()), ...rest });
  const senden = async (staat, credential) => { const q = quittung(await einwerfen(nachricht('credential.issue', { credential }, {}, staat))); return q.error?.code ?? q.status; };
  const nummer = crypto.randomUUID();
  doppelt = nummer;
  const [unserer, seiner] = [nachweis(wir, nummer, 'Unser Schein'), nachweis(fremder, nummer, 'Sein Schein')];
  wir.nachweise.ablegen(unserer);
  fremder.nachweise.ablegen(seiner);
  assert.deepEqual([await senden(fremder, seiner), await senden(wir, unserer), await senden(wir, nachweis(wir, nummer, 'Anderer Schein'))], ['accepted', 'accepted', 'conflict']);
  wir.speicher.zusammen(() => wir.nachweise.statusSetzen(wir.id, nummer, 'revoked'));
  await bis('Widerruf zugestellt', () => letzte('credential.status').stand === 'zugestellt');
  const stand = async (jws) => { const n = await milan.hole('credentials/' + jws); return [n.authentic, n.status, n.credential.title]; };
  assert.deepEqual([await stand(unserer), await stand(seiner)], [[true, 'revoked', `Unser Schein ${lauf}`], [true, 'valid', `Sein Schein ${lauf}`]]);

  // Der dritte Staat kennt Nummer und Vorgang und ist schneller als unser Eintrag.
  const { id } = await milan.eroeffne('visa.application', { authority: [hier('amt')] }, { purpose: 'Belegte Nummer', arrival: '2027-03-01' });
  await zustand(id, milan, 'submitted');
  leitung = async (anfrage, weiter) => { if (anfrage.methode === 'POST') throw new Error('keine Leitung'); return weiter(); };
  tun(id, 'grant', { validFrom: '2020-01-01', validUntil: '2099-12-31' });
  await wir.versand.zustellen();
  const visumsnummer = wir.nachweise.liste().find((n) => n.case === id).id;
  assert.equal(await senden(fremder, nachweis(fremder, visumsnummer, 'Vorab', { case: id })), 'accepted');
  leitung = (_, weiter) => weiter();
  wir.versand.wecken(gegen);
  await zustand(id, milan, 'granted');
  assert.equal((await milan.vorgang(id)).frozen, null);
});

await pruefe('Dieselbe Nummer von zwei Ausstellern: Der Inhaber kann beide Nachweise öffnen (Kapitel 07, Abschnitt 5)', async () => {
  const { text } = await sie.seite('nachweise');
  const wege = new Set([...text.matchAll(/href="[^"]*[?&](?:amp;)?r=([^"]*)"/g)].map((m) => m[1].replaceAll('&amp;', '&')).filter((weg) => weg.includes(doppelt)));
  const seiten = await Promise.all([...wege].map(async (weg) => (await sie.seite(weg)).lesbar));
  assert.ok(seiten.length, 'Auf der Seite „Nachweise“ fehlt der Link.');
  for (const titel of ['Unser Schein', 'Sein Schein']) assert.ok(seiten.some((s) => s.includes(`${titel} ${lauf}`)), `„${titel}“ lässt sich nicht öffnen. ${wege.size} Link für beide.`);
  // Eine Anwendung muss den Aussteller dazusagen (Kapitel 10, Abschnitt 3).
  await assert.rejects(milan.hole('credentials/' + doppelt), { code: 'conflict' });
  for (const [aussteller, titel] of [[wir, 'Unser Schein'], [fremder, 'Sein Schein']]) assert.equal((await milan.hole(`credentials/${doppelt}?issuer=${aussteller.id}`)).credential.title, `${titel} ${lauf}`);
});

await pruefe('Adresse eines Dritten: Als Protokollführer verlangt die Gegenstelle sie, als Beteiligte nicht (Kapitel 05, Abschnitt 3)', async () => {
  const abweichungen = [];
  const beimAmt = ohne(await wir.teilnehmerFinden(adressen.amt), 'status');
  const antrag = (host, address) => {
    const definition = { type: 'fischerei.example:quota.shared', version: 1, title: 'Geteilte Quote', roles: { a: { title: 'Antragsteller' }, b: { title: 'Amt' }, c: { title: 'Nachbar' } }, opener: 'a', host,
      states: { neu: { title: 'Neu', final: true } }, actions: { open: { title: 'Beantragen', to: 'neu' } } };
    const [clara, dritter] = [wir.kurzform(wir.eigener('clara')), fremder.kurzform(fremder.eigener('amt'))];
    const kopf = { mulink: '1.0', case: crypto.randomUUID(), type: definition.type, version: 1 };
    const step = wir.unterschreiben(TYP.schritt, { ...kopf, step: crypto.randomUUID(), action: 'open', author: wir.id, role: 'a', party: clara.id, actor: { name: 'Prüfung', automated: true }, time: zeittext(wir.uhr()), base: null, title: `Quote ${lauf}`, data: {}, definition,
      parties: { a: [{ ...clara, state: wir.id }], b: [beimAmt], c: [{ ...ohne(dritter, 'address'), state: fremder.id, ...(address !== undefined && { address }) }] } });
    return { kopf, step };
  };
  for (const [name, address, soll] of [['fehlt', undefined, 'invalid_data'], ['ist keine Adresse', 'Quatsch', 'invalid_data'], ['stimmt', `amt@${fremder.adresse}`, 'accepted']]) {
    const alsHost = quittung(await einwerfen(nachricht('case.step', { step: antrag('b', address).step })));
    if ((alsHost.error?.code ?? alsHost.status) !== soll) abweichungen.push(`Protokollführer, Adresse ${name}: erwartet ${soll}, erhalten ${JSON.stringify(alsHost.error ?? alsHost.status)}`);
    const { kopf, step } = antrag('opener', address);
    const entry = wir.unterschreiben(TYP.eintrag, { ...kopf, host: wir.id, seq: 1, prev: null, time: zeittext(wir.uhr()), status: 'neu', step });
    const beteiligt = quittung(await einwerfen(nachricht('case.entry', { entry })));
    if (beteiligt.status !== 'accepted') { abweichungen.push(`Beteiligter, Adresse ${name}: erhalten ${JSON.stringify(beteiligt.error)}`); continue; }
    const beleg = await amt.hole(`cases/${kopf.case}/evidence`);
    if (!belegPruefen(beleg, { arten: wir.arten, schemas: wir.schemas }).gueltig) abweichungen.push(`Beleg, Adresse ${name}: bei uns ungültig`);
    const { lesbar } = await sie.absenden('belege/pruefen', 'Prüfen', { file: blob(beleg) });
    if (!/Alle Unterschriften und die Reihenfolge der Einträge stimmen/.test(lesbar)) abweichungen.push(`Beleg, Adresse ${name}: ${lesbar.slice(0, 300)}`);
  }
  assert.deepEqual(abweichungen, []);
});

await pruefe('Abweichende Liste beim Abgleich: Die Gegenstelle fragt nach, statt anzuhalten (Kapitel 05, Abschnitt 8)', async () => {
  const strittig = unser(visum);
  const { 'case.list': liste, 'case.sync': abgleich } = wir.empfang;
  const gefragt = [];
  wir.empfang['case.list'] = (von, body) => { const a = liste(von, body); return { ...a, cases: a.cases.map((c) => (c.case === visum ? { ...c, digest: 'a'.repeat(64) } : c)) }; };
  wir.empfang['case.sync'] = (von, body) => { gefragt.push(body); return abgleich(von, body); };
  try {
    await sie.absenden(`verwaltung/partner/${wir.id}`, 'Jetzt prüfen und abgleichen');
    await bis('case.sync zum strittigen Vorgang', () => gefragt.some((x) => x.case === visum));
  } finally {
    Object.assign(wir.empfang, { 'case.list': liste, 'case.sync': abgleich });
  }
  assert.deepEqual(gefragt.filter((x) => x.case === visum).map((x) => x.after), [strittig.stand.nr - 1]);
  const v = await amt.vorgang(visum);
  assert.deepEqual([v.seq, v.frozen], [strittig.stand.nr, null]);
});

await pruefe('Widerrufener Schlüssel: Schritte zählen nur, wenn sie rechtzeitig im Protokoll standen (Kapitel 02, Abschnitt 5)', async () => {
  const beantragen = async () => {
    const { id } = await milan.eroeffne('visa.application', { authority: [`amt@${fremder.adresse}`] }, { purpose: 'Widerruf', arrival: '2027-03-01' });
    await bis('Antrag beim dritten Staat', async () => (await milan.vorgang(id)).seq === 1);
    return { id, stand: fremder.vorgaenge.vorgang(id).stand };
  };
  const vorgaenge = [await beantragen(), await beantragen()];
  const [amtDrei, maria] = ['amt', 'maria'].map((n) => fremder.kurzform(fremder.eigener(n)));
  const amtDort = ohne(await fremder.teilnehmerFinden(adressen.amt), 'status');
  const nun = wir.uhr();
  const schritt = (alter, angaben) => fremder.unterschreiben(TYP.schritt, { mulink: '1.0', step: crypto.randomUUID(), type: 'visa.application', version: 1, author: fremder.id, actor: { name: 'Prüfung', automated: true }, time: zeittext(nun - alter), ...angaben });
  const frage = (alter, { id, stand }) => schritt(alter, { case: id, action: 'ask', role: 'authority', party: amtDrei.id, base: { seq: 1, digest: stand.kopf }, data: { question: 'Warum?' } });
  const antrag = (alter) => schritt(alter, { case: crypto.randomUUID(), action: 'open', role: 'applicant', party: maria.id, base: null, title: 'Visum', parties: { applicant: [{ ...maria, state: fremder.id }], authority: [amtDort] }, data: { purpose: 'x', arrival: '2027-03-01' } });
  const wechseln = (alter, wahl) => { fremder.uhr = () => nun - alter; fremder.schluesselWechseln(wahl); fremder.uhr = wir.uhr; };

  // k1 ist seit 2000 Sekunden ausgemustert, k2 galt bis eben. Beide sind seit 650 Sekunden widerrufen.
  const mitK1 = { frage: frage(2100, vorgaenge[0]), antrag: antrag(2100), ...vorgaenge[0] };
  wechseln(2000);
  const mitK2 = { frage: frage(700, vorgaenge[1]), antrag: antrag(700), ...vorgaenge[1] };
  wechseln(650, { widerrufen: true, fruehere: true });
  await fremder.versand.zustellen();

  const abweichungen = [];
  for (const [name, { frage, antrag, id, stand }] of Object.entries({ 'erst ausgemustert, später widerrufen': mitK1, 'gleich widerrufen': mitK2 })) {
    const senden = async (was, typ, body, soll) => {
      const q = quittung(await einwerfen(nachricht(typ, body, {}, fremder)));
      if ((q.error?.code ?? q.status) !== soll) abweichungen.push(`${name}, ${was}: erwartet ${soll}, erhalten ${JSON.stringify(q.error ?? q.status)}`);
    };
    const eintrag = (alter) => ({ entry: fremder.unterschreiben(TYP.eintrag, { mulink: '1.0', case: id, type: 'visa.application', version: 1, host: fremder.id, seq: 2, prev: stand.kopf, time: zeittext(nun - alter), status: 'question', step: frage }) });
    await senden('neuer Schritt', 'case.step', { step: antrag }, 'unknown_key');
    await senden('Eintrag 650 Sekunden nach dem Widerruf', 'case.entry', eintrag(0), 'invalid_signature');
    await senden('Eintrag, der vor seinen Vorgänger rückdatiert ist', 'case.entry', eintrag(640), 'invalid_signature');
    const v = await milan.vorgang(id);
    if (v.seq !== 1 || v.frozen !== null) abweichungen.push(`${name}: Der Vorgang steht danach bei ${v.seq}, angehalten: ${v.frozen}`);
    await senden('Eintrag 350 Sekunden nach dem Widerruf', 'case.entry', eintrag(300), 'accepted');
  }
  assert.deepEqual(abweichungen, []);
});

await pruefe('Beleg mit widerrufenem Schlüssel: Beide Seiten urteilen gleich (Kapitel 09, Abschnitt 3)', async () => {
  // Der dritte Staat stimmt einem Vertrag zu und widerruft danach seinen Schlüssel. Wir führen das Protokoll.
  const id = await wir.vorgaenge.eroeffnen('treaty', { als: 'staat', beteiligte: { party: [wahl.adresse, fremder.adresse] }, daten: { name: 'Beleg', text: 'Alle dürfen fischen.' } });
  const { art, stand } = unser(id);
  const nun = wir.uhr();
  const zusage = { mulink: '1.0', case: id, step: crypto.randomUUID(), type: 'treaty', version: 1, action: 'agree', author: fremder.id, role: 'party', party: `${fremder.id}.state`, actor: { name: 'Prüfung', automated: true },
    time: zeittext(nun - 640), base: { seq: 1, digest: stand.kopf }, data: {}, pins: bestaetigungen(art.actions.agree, stand.akte) };
  const step = fremder.unterschreiben(TYP.schritt, zusage);
  fremder.uhr = () => nun - 620;
  fremder.schluesselWechseln({ widerrufen: true });
  fremder.uhr = wir.uhr;
  await fremder.versand.zustellen();
  const beleg = wir.vorgaenge.beleg(id);
  for (const [alter, gueltig] of [[300, true], [0, false]]) {
    const eintrag = wir.unterschreiben(TYP.eintrag, { mulink: '1.0', case: id, type: 'treaty', version: 1, host: wir.id, seq: 2, prev: stand.kopf, time: zeittext(nun - alter), status: auswerten(art, stand, zusage).zustand, step });
    // Mit der kurzen Akte verschweigt die Datei den Widerruf. Beide Seiten kennen ihn aus ihrer eigenen.
    for (const akte of [fremder.akte, fremder.akte.slice(0, -1)]) {
      const datei = { ...beleg, entries: [beleg.entries[0], eintrag], keyLogs: { ...beleg.keyLogs, [fremder.id]: akte } };
      const { lesbar } = await sie.absenden('belege/pruefen', 'Prüfen', { file: blob(datei) });
      assert.deepEqual([belegPruefen(datei, { arten: wir.arten, schemas: wir.schemas, bekannt: (x) => wir.akteVon(x) }).gueltig, /Alle Unterschriften und die Reihenfolge der Einträge stimmen/.test(lesbar)], [gueltig, gueltig], lesbar.slice(0, 400));
      assert.match(lesbar, /später widerrufen/);
    }
  }
});

await pruefe('Ungültige Quittung: Der Schritt bleibt offen und gilt nicht als abgelehnt (Kapitel 04, Abschnitt 6)', async () => {
  const annehmen = wir.posteingang.annehmen;
  wir.posteingang.annehmen = async (koerper) => {
    const n = lesen(JSON.parse(koerper).message, TYP.nachricht).inhalt;
    if (n.type !== 'case.step') return annehmen(koerper);
    return { status: 409, koerper: { receipt: wir.unterschreiben(TYP.quittung, { mulink: '1.0', message: crypto.randomUUID(), digest: 'a'.repeat(64), from: wir.id, to: n.from, time: zeittext(wir.uhr()), status: 'rejected', result: {}, error: { code: 'conflict', message: 'Probe', temporary: false } }) } };
  };
  try {
    const { id } = await milan.eroeffne('visa.application', { authority: [hier('amt')] }, { purpose: 'Ohne Beweis', arrival: '2027-03-01' });
    await sie.arbeiten();
    const v = await milan.vorgang(id);
    assert.deepEqual([v.status, v.pending !== null], ['_sending', true]);
  } finally {
    wir.posteingang.annehmen = annehmen;
  }
});

await seinerBeenden();
await fremder.fertig();
fremder.schliessen();

await pruefe('Leseendpunkte: Teilnehmer, Status, Ereignisse, Beschreibungen, Köpfe', async () => {
  const { entities, events, status, definitions } = wir.partner(gegen).profil.endpoints;
  const abweichungen = [];
  const lese = async (url, parameter) => { const r = await abruf(mitParametern(url, parameter), { test: true }); return { ...r, inhalt: JSON.parse(r.koerper) }; };
  const gleich = (name, ist, soll) => { try { assert.deepEqual(ist, soll); } catch { abweichungen.push(`${name}: erwartet ${JSON.stringify(soll)}, erhalten ${JSON.stringify(ist)}`); } };
  const fehlt = await lese(entities, { name: 'niemand' });
  gleich('unbekannter Teilnehmer', [fehlt.status, fehlt.inhalt.error?.code], [404, 'not_found']);
  const liste = await lese(entities, { q: lauf });
  gleich('Suche', liste.inhalt.entities.length, 3);
  for (const jws of liste.inhalt.entities) gleich('Teilnehmerprofil', wir.schemas.fehler('entity', lesen(jws, TYP.teilnehmer).inhalt), null);
  const unbekannt = await lese(status, { id: crypto.randomUUID() });
  gleich('unbekannter Nachweis', lesen(unbekannt.inhalt.status, TYP.status).inhalt.status, 'unknown');
  gleich('Status mit falscher Kennung', (await lese(status, { id: '5' })).status, 400);
  const seite = await lese(events, { topic: 'news.*', limit: 2 });
  gleich('Ereignisse je Seite', seite.inhalt.events.length <= 2, true);
  if (seite.inhalt.next) gleich('Ereignisse, nächste Seite', seite.inhalt.events.includes((await lese(events, { topic: 'news.*', limit: 2, before: seite.inhalt.next })).inhalt.events[0]), false);
  const { inhalt } = await lese(definitions, {});
  for (const art of inhalt.definitions) if (wir.arten[art.type]) gleich(`Beschreibung ${art.type}`, sha256(sortiert(ohne(art, '$schema'))), sha256(sortiert(ohne(wir.arten[art.type], '$schema'))));
  const eine = await lese(definitions, { type: 'visa.application' });
  gleich('einzelne Beschreibung', eine.inhalt.type, 'visa.application');
  gleich('fremde Beschreibung', (await lese(definitions, { type: 'gibt.es.nicht' })).status, 404);
  for (const [name, r] of Object.entries({ entities: liste, status: unbekannt, events: seite, definitions: eine })) gleich(`Cache-Control ${name}`, r.kopf['cache-control'], 'no-store');
  const host = await lese(webadresse(wahl.adresse, true) + '/.well-known/mulink.json', {});
  gleich('Hostdokument', wir.schemas.fehler('host-document', host.inhalt), null);
  gleich('CORS am Hostdokument', host.kopf['access-control-allow-origin'], '*');
  assert.deepEqual(abweichungen, []);
});

await pruefe('Handelnde: Anwendungen nennen sich in actor als automated (Kapitel 10, Abschnitt 2)', async () => {
  await milan.sende('mail', { to: [hier('clara')], subject: `Bote ${lauf}`, text: 'Text', id: crypto.randomUUID() });
  await bis('Post da', () => wir.post.liste('clara').some((m) => m.subject === `Bote ${lauf}`));
  const schritte = wir.vorgaenge.liste().flatMap((v) => wir.vorgaenge.schritte(v.id)).filter((s) => s.author === gegen).map((s) => s.actor);
  const post = wir.post.liste('clara').filter((m) => m.from.id.startsWith(gegen)).map((m) => m.from.actor);
  const eigene = wir.ereignisse.liste({ herkunft: gegen }).filter((e) => e.inhalt.title.includes(lauf)); // ohne Meldungen, die ihre Software selbst erzeugt
  assert.ok(eigene.length, 'Kein Ereignis einer Anwendung angekommen.');
  const ereignisse = eigene.map((e) => e.inhalt.source.actor);
  const falsch = (liste) => liste.filter((a) => a?.automated !== true).map((a) => JSON.stringify(a) ?? 'actor fehlt');
  const fehlt = Object.entries({ schritte, post, ereignisse }).map(([name, liste]) => [name, [...new Set(falsch(liste))]]).filter(([, a]) => a.length);
  assert.deepEqual(Object.fromEntries(fehlt), {});
});

await pruefe('Schnittstelle: Falsche Kennungen werden sofort abgelehnt, Post zeigt alle Angaben (Kapitel 10, Abschnitte 3 und 4)', async () => {
  const abweichungen = [];
  const falsch = async (feld, aufruf) => {
    const ist = await aufruf().then(() => 'angenommen', (f) => `${f.code} ${f.details?.field}`);
    if (ist !== `invalid_data ${feld}`) abweichungen.push(`${feld}: ${ist}`);
  };
  const brief = { to: [hier('clara')], subject: `Falsche Kennung ${lauf}`, text: 'Text' };
  for (const wert of [16, 'quatsch']) await falsch('replyTo', () => amt.sende('mail', { ...brief, replyTo: wert, id: crypto.randomUUID() }));
  await falsch('id', () => amt.sende('mail', { ...brief, id: 'quatsch' }));
  const ereignis = { topic: 'news.article', title: `Falsche Kennung ${lauf}` };
  await falsch('replaces', () => staat.sende('events', { ...ereignis, replaces: 'quatsch', id: crypto.randomUUID() }));
  await falsch('id', () => staat.sende('events', { ...ereignis, id: 'quatsch' }));
  const antrag = ['visa.application', { authority: [hier('amt')] }, { purpose: `Falsche Kennung ${lauf}`, arrival: '2027-03-01' }];
  await falsch('step', () => milan.eroeffne(...antrag, { step: 'quatsch' }));
  await falsch('related', () => milan.eroeffne(...antrag, { related: 'quatsch' }));
  await falsch('step', () => amt.sende(`cases/${offen}/actions`, { action: 'revoke', data: { reason: 'x' }, step: 'quatsch' }));
  const unbekanntesFeld = async (name, aufruf) => {
    const ist = await aufruf().then(() => 'angenommen', (f) => `${f.code} ${f.details?.field}`);
    if (!/^invalid_data (data\.)?porpose$/.test(ist)) abweichungen.push(`unbekanntes Feld, ${name}: ${ist}`);
  };
  await unbekanntesFeld('neuer Vorgang', () => milan.eroeffne(antrag[0], antrag[1], { ...antrag[2], porpose: 'x' }));
  await unbekanntesFeld('Aktion', () => amt.sende(`cases/${offen}/actions`, { action: 'revoke', data: { reason: 'x', porpose: 'x' }, step: crypto.randomUUID() }));
  for (let i = 0; i < 2; i++) await sie.arbeiten();
  const spuren = [...wir.post.liste('clara').map((m) => m.subject), ...wir.ereignisse.liste().map((x) => x.inhalt.title), ...wir.vorgaenge.liste().map((v) => v.titel)].filter((x) => x.includes(`Falsche Kennung ${lauf}`));
  if (spuren.length) abweichungen.push(`Trotzdem angekommen: ${spuren.join(', ')}`);
  if ((await amt.vorgang(offen)).status !== 'granted') abweichungen.push('Der Widerruf mit falscher Kennung hat gewirkt.');

  const frage = await wir.post.senden({ von: 'clara', an: [adressen.amt], betreff: `Angaben ${lauf}`, text: 'Text' });
  await bis('Post da', async () => (await amt.hole('mail')).mail.some((m) => m.mail === frage));
  const m = (await amt.hole('mail')).mail.find((x) => x.mail === frage);
  assert.deepEqual([Number.isInteger(m.id), m.thread, m.official, m.replyTo ?? null, m.from.address, typeof m.read, 'sentAt' in m, 'attachments' in m], [true, frage, false, null, hier('clara'), 'boolean', true, true]);
  assert.deepEqual(abweichungen, []);
});

await pruefe('Strom der Anwendungen: Ein leeres Objekt bleibt {} (Kapitel 01, Abschnitt 6, und Kapitel 10, Abschnitt 6)', async () => {
  const dort = await staat.sende('events', { topic: 'news.article', title: `Ohne Daten ${lauf}`, id: crypto.randomUUID() });
  const hiesig = wir.ereignisse.veroeffentlichen({ von: 'amt', thema: 'news.article', titel: `Ohne Daten hier ${lauf}` });
  await bis('zugestellt', () => letzte('event.publish').stand === 'zugestellt');
  const strom = [];
  for (let teil; !teil || teil.length; strom.push(...teil)) teil = (await staat.hole(`stream?limit=500&after=${strom.at(-1)?.id ?? 0}`)).events;
  const daten = (id) => strom.find((m) => m.data.event === id)?.data.data;
  assert.deepEqual({ eigenes: daten(dort.id), fremdes: daten(hiesig) }, { eigenes: {}, fremdes: {} });
});

await pruefe('Schnittstelle: Ein Nachweis ohne Angaben behält {} (Kapitel 01, Abschnitt 6, und Kapitel 10, Abschnitt 3)', async () => {
  const jws = await wir.nachweise.ausstellen({ als: 'amt', inhaber: adressen.milan, art: 'certificate', titel: `Ohne Angaben ${lauf}` });
  await bis('zugestellt', () => letzte('credential.issue').stand === 'zugestellt');
  assert.deepEqual((await milan.hole('credentials/' + jws)).credential.claims, {});
});

await pruefe('Trennen und neu verbinden', async () => {
  wir.trennen(gegen, 'Bis bald');
  await bis('getrennt', () => letzte('link.end').stand === 'zugestellt');
  await sie.absenden('verwaltung/partner', 'Verbindung anfragen', { address: wir.adresse });
  await bis('Anfrage da', () => wir.partner(gegen).stand === 'invited');
  wir.annehmen(gegen);
  await bis('wieder verbunden', () => letzte('link.accept').stand === 'zugestellt');
  await wir.post.senden({ von: 'clara', an: [adressen.amt], betreff: `Zurück ${lauf}`, text: 'Text' });
  await bis('Post zugestellt', () => letzte('mail.send').stand === 'zugestellt');
});

await schluss();
