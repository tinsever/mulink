// Posteingang gegenüber einem verbundenen Staat: Quittungen, genau einmal, Schlüssel, Grenzen (Kapitel 01, 02 und 04).
import { base64url, liesBase64url } from '../werte.mjs';
import { ORDNUNG, schluesselpaar, unterschreibe } from '../jws.mjs';
import { erwarteAlle, fallFuer } from './hilfe.mjs';

const TAG = 86400;
const jetzt = () => Math.floor(Date.now() / 1000);

/** Ändert S zu S + L. Mathematisch passt die Unterschrift noch, sie ist aber nicht erlaubt (02, Abschnitt 3). */
export function mitGrossemS(jws) {
  const teile = jws.split('.');
  const bytes = liesBase64url(teile[2]);
  let s = BigInt(`0x${Buffer.from(bytes.subarray(32)).reverse().toString('hex')}`) + ORDNUNG;
  for (let i = 32; i < 64; i++) {
    bytes[i] = Number(s & 255n);
    s >>= 8n;
  }
  return `${teile[0]}.${teile[1]}.${base64url(bytes)}`;
}

/** Eine harmlose Nachricht, die jeder verbundene Staat annimmt: das eigene Profil noch einmal */
export const harmlos = (u, staat, { body, ...o } = {}) => staat.nachricht(u.ziel.id, 'state.updated', { address: staat.adresse, profile: staat.profil(), ...body }, o);

export async function pruefeKern(u) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  const f = u.staaten.get('fremd');
  const an = u.ziel.id;
  const fall = fallFuer(u);
  const ohne = { unterschrieben: false };

  b.gruppe('Quittungen und genau einmal');
  await fall('kern.verbunden', 'link.request eines verbundenen Staates ergibt connected', '03, Abschnitt 4, Tabelle', null, () => u.sende(a, 'link.request', { address: a.adresse, profile: a.profil() }), { dann: (p, x) => p.gleich(x.ergebnis.link, 'connected', 'link') });
  const nachricht = harmlos(u, a);
  const erste = await fall('kern.aktualisiert', 'state.updated wird angenommen und nennt die gespeicherte Revision', '04, Abschnitt 9; 03, Abschnitt 5', null, () => u.schickeJws(nachricht), { dann: (p, x) => p.gleich(x.ergebnis.revision, a.revision, 'revision') });
  await fall('kern.wiederholung', 'Eine Wiederholung ergibt dieselbe Quittung, Byte für Byte', '04, Abschnitt 4', null, () => u.schickeJws(nachricht), { dann: (p, x) => p.wahr(x.quittungJws === erste?.quittungJws, 'Die zweite Quittung hat andere Bytes.') });
  await fall('kern.kennung-doppelt', 'Dieselbe Kennung mit anderem Inhalt ergibt conflict', '04, Abschnitt 4', 'conflict', () => u.schickeJws(harmlos(u, a, { id: erste?.nachricht.id, body: { note: 'Anderer Inhalt' } })));
  await fall('kern.kennung-je-staat', 'Kennungen zählen je Absender: Ein anderer Staat darf dieselbe verwenden', '04, Abschnitt 4', null, () => u.schickeJws(harmlos(u, f, { id: erste?.nachricht.id })));
  await b.pruefe('kern.gleichzeitig', '20 gleichzeitige Zustellungen derselben Nachricht ergeben genau eine Quittung', '04, Abschnitte 3 und 4', async (p) => {
    const jws = a.nachricht(an, 'link.request', { address: a.adresse, profile: a.profil() });
    pruefeGleichzeitige(u, p, await Promise.all(Array.from({ length: 20 }, () => u.schickeJws(jws))), await u.schickeJws(jws));
  });

  b.gruppe('Nachrichtentypen und Verträglichkeit');
  await b.pruefe('kern.unbekannter-typ', 'Unbekannte Nachrichtentypen ergeben unsupported', '04, Abschnitt 3, Nr. 16', (p) => erwarteAlle(u, p, ['gibt.es.nicht', 'pruefung.example:eigener.typ', 'link'].map((typ) => [typ, () => u.sende(a, typ, {})]), 'unsupported', { unterschrieben: true }));
  await b.pruefe('kern.unbekannte-felder', 'Unbekannte Felder und Kopffelder, null und eine höhere Version 1.x stören nicht', '01, Abschnitte 6 und 9; 02, Abschnitt 2', (p) => erwarteAlle(u, p, [
    ['unbekannte Felder', () => u.schickeJws(harmlos(u, a, { zukunft: { neu: [1, 2, { x: true }] }, body: { neu: 'x' } }))], ['note: null', () => u.schickeJws(harmlos(u, a, { body: { note: null } }))],
    ['mulink 1.7', () => u.schickeJws(harmlos(u, a, { mulink: '1.7' }))], ['unbekanntes Kopffeld', () => u.schickeJws(harmlos(u, a, { kopf: { neu: 'x', cty: 'json' } }))],
  ], null, { unterschrieben: true }));
  await b.pruefe('kern.tiefe', 'Inhalte mit mehr als 64 Ebenen ergeben invalid_request', '01, Abschnitt 6, Punkt 2', async (p) => {
    let tief = 1;
    for (let n = 0; n < 70; n++) tief = [tief];
    u.erwarte(p, await u.schickeJws(harmlos(u, a, { zukunft: tief })), 'invalid_request');
  });
  await b.pruefe('kern.zeit', 'time darf bis 600 Sekunden in der Zukunft und länger in der Vergangenheit liegen', '01, Abschnitt 5; 04, Abschnitte 3, Nr. 10, und 5', (p) => erwarteAlle(u, p, [
    ['9 Minuten in der Zukunft', () => u.schickeJws(harmlos(u, a, { zeit: jetzt() + 540 }))], ['seit einem Tag unterwegs', () => u.schickeJws(harmlos(u, a, { zeit: jetzt() - TAG }))],
    ['andere Zeitzone und Nachkommastellen', () => u.schickeJws(harmlos(u, a, { time: new Date((jetzt() - 3600) * 1000).toISOString().replace(/\.\d+Z/, '.123456789-01:00') }))],
  ], null, { unterschrieben: true }));
  await b.pruefe('kern.laufzeit', 'expires darf bis 60 Tage nach time liegen und keine Sekunde später', '04, Abschnitte 1 und 3, Nr. 7', async (p) => {
    const mit = (sekunden) => {
      const zeit = jetzt();
      return u.schickeJws(harmlos(u, a, { zeit, ablauf: zeit + sekunden }));
    };
    await erwarteAlle(u, p, [['60 Tage', () => mit(60 * TAG)]], null, { unterschrieben: true });
    await erwarteAlle(u, p, [['60 Tage und 1 Sekunde', () => mit(60 * TAG + 1)], ['ein Jahr', () => mit(365 * TAG)]], 'invalid_request', ohne);
  });

  b.gruppe('Schlüssel und Unterschriften');
  const fremderSchluessel = (o) => u.schickeJws(harmlos(u, a, o));
  await b.pruefe('schluessel.unterschrift', 'Eine Unterschrift, die nicht zu den Bytes passt, ergibt invalid_signature', '02, Abschnitt 3, Punkt 6', (p) => {
    const teile = harmlos(u, a).split('.');
    const anders = harmlos(u, a, { body: { note: 'x' } }).split('.');
    const falsch = schluesselpaar();
    return erwarteAlle(u, p, [
      ['Inhalt ausgetauscht', () => u.schickeJws(`${teile[0]}.${anders[1]}.${teile[2]}`)], ['63 Byte', () => u.schickeJws(`${teile[0]}.${teile[1]}.${base64url(liesBase64url(teile[2]).subarray(0, 63))}`)],
      ['Anderer Schlüssel unter bekanntem Namen', () => u.schickeJws(unterschreibe('mulink-message+jws', JSON.parse(Buffer.from(teile[1], 'base64url')), `${a.id}#${a.kid}`, falsch))],
      ['Fremder Schlüssel im Kopf (jwk)', () => u.schickeJws(unterschreibe('mulink-message+jws', JSON.parse(Buffer.from(teile[1], 'base64url')), `${a.id}#${a.kid}`, falsch, { jwk: { kty: 'OKP', crv: 'Ed25519', x: falsch.text } }))],
    ], 'invalid_signature', ohne);
  });
  await fall('schluessel.grosses-s', 'Eine Unterschrift, deren S nicht kleiner als die Gruppenordnung ist, ergibt invalid_signature', '02, Abschnitt 3; RFC 8032, Abschnitt 5.1.7', 'invalid_signature', () => u.schickeJws(mitGrossemS(harmlos(u, a))), ohne);
  await b.pruefe('schluessel.unbekannt', 'Ein Schlüssel, der nicht in der Akte des Absenders steht, ergibt unknown_key', '02, Abschnitt 3, Punkt 5; 04, Abschnitt 3, Nr. 13', (p) => {
    const inhalt = () => JSON.parse(Buffer.from(harmlos(u, a).split('.')[1], 'base64url'));
    return erwarteAlle(u, p, [
      ['unbekannter Name', () => u.schickeJws(unterschreibe('mulink-message+jws', inhalt(), `${a.id}#k9`, schluesselpaar()))],
      ['Schlüssel eines anderen verbundenen Staates', () => u.schickeJws(unterschreibe('mulink-message+jws', inhalt(), `${f.id}#${f.kid}`, f.paare.get(f.kid)))],
      ['Stammschlüssel', () => u.schickeJws(unterschreibe('mulink-message+jws', inhalt(), `${a.id}#root`, a.stamm))],
    ], 'unknown_key', ohne);
  });
  await b.pruefe('schluessel.zeitraum', 'Ein Schlüssel gilt nur von since bis until, ein widerrufener für neue Nachrichten nie', '02, Abschnitt 5', async (p) => {
    await erwarteAlle(u, p, [
      ['ausgemustert, danach unterschrieben', () => fremderSchluessel({ kid: 'alt' })], ['widerrufen, davor unterschrieben', () => fremderSchluessel({ kid: 'verloren', zeit: jetzt() - 1.5 * TAG })],
      ['widerrufen, danach unterschrieben', () => fremderSchluessel({ kid: 'verloren' })], ['vor since unterschrieben', () => fremderSchluessel({ zeit: jetzt() - 3 * TAG })],
    ], 'unknown_key', ohne);
  });
  await fall('schluessel.ausgemustert', 'Eine Nachricht von vor der Ausmusterung bleibt gültig', '02, Abschnitte 5 und 6', null, () => fremderSchluessel({ kid: 'alt', zeit: jetzt() - 1.5 * TAG }));

  b.gruppe('Größe');
  const grenze = u.ziel.profil.limits?.maxMessageBytes ?? 1048576;
  const aufGroesse = (n) => {
    const jws = harmlos(u, a);
    return u.poste(JSON.stringify({ message: jws }).padEnd(n, ' '), { jws, nachricht: JSON.parse(Buffer.from(jws.split('.')[1], 'base64url')) });
  };
  await fall('groesse.mindestens', 'Eine Anfrage mit 65536 Byte wird angenommen', '04, Abschnitt 8', null, () => aufGroesse(65536));
  await fall('groesse.grenze', `Eine Anfrage mit genau maxMessageBytes (${grenze}) wird angenommen`, '04, Abschnitte 3, Nr. 2, und 8', null, () => aufGroesse(grenze));
  await fall('groesse.darueber', 'Ein Byte mehr ergibt too_large', '04, Abschnitt 3, Nr. 2', 'too_large', () => aufGroesse(grenze + 1), ohne);

  b.gruppe('Profil und Verbindungsnachrichten');
  await b.pruefe('profil.veraltet', 'Ein Profil mit kleinerer Revision wird ohne Fehler übergangen', '03, Abschnitt 2, Prüfung, Punkt 6', async (p) => {
    const alt = a.profil();
    a.revision++;
    const neu = await u.sende(a, 'state.updated', { address: a.adresse, profile: a.profil() });
    u.erwarte(p, neu, null, { unterschrieben: true });
    p.gleich(neu.ergebnis.revision, a.revision, 'revision nach der Änderung');
    const zurueck = await u.sende(a, 'state.updated', { address: a.adresse, profile: alt });
    u.erwarte(p, zurueck, null, { unterschrieben: true });
    p.gleich(zurueck.ergebnis.revision, a.revision, 'revision nach dem alten Profil');
  });
  await b.pruefe('profil.veraltet-adresse', 'Nennt ein veraltetes Profil eine andere Adresse, ruft der Server sie nicht ab', '04, Abschnitt 3, zu Punkt 12, Nr. 4', async (p) => {
    const x = await u.sende(a, 'state.updated', { address: a.adresse, profile: a.profil({ revision: a.revision - 1, address: `${u.eigeneAdresse}/fruehere-adresse` }) });
    u.erwarte(p, x, null, { unterschrieben: true });
    p.gleich(x.ergebnis.revision, a.revision, 'revision');
    p.wahr(!u.gegenstelle.anfragen.some((q) => q.pfad.includes('/fruehere-adresse/')), 'Der Server hat die Adresse aus dem veralteten Profil abgerufen.');
  });
  await b.pruefe('profil.ungueltig', 'Ein unvollständiges Profil wird abgelehnt und ändert nichts', '03, Abschnitt 2, Prüfung, Punkt 4', async (p) => {
    a.revision += 1;
    const kaputt = a.profil({ name: undefined });
    a.revision -= 1;
    const x = await u.sende(a, 'state.updated', { address: a.adresse, profile: kaputt });
    u.erwarte(p, x, 'invalid_data');
    const y = await u.schickeJws(harmlos(u, a));
    p.gleich(y.ergebnis?.revision, a.revision, 'revision danach');
  });
  await fall('verbindung.ablehnung-spaet', 'link.decline eines verbundenen Staates ändert nichts', '03, Abschnitt 4, Tabelle', null, () => u.sende(a, 'link.decline', { note: 'Prüfung' }), {
    dann: async (p) => {
      const x = await u.sende(a, 'link.request', { address: a.adresse, profile: a.profil() });
      p.gleich(x.ergebnis?.link, 'connected', 'link danach');
    },
  });
  await b.pruefe('verbindung.form', 'Eine Notiz, die kein Text oder zu lang ist, ergibt invalid_data', '03, Abschnitt 4; 04, Abschnitt 9', (p) => erwarteAlle(u, p, [
    ['link.request mit 1001 Zeichen', 'link.request', 'x'.repeat(1001)], ['link.request mit einer Zahl', 'link.request', 5], ['link.decline mit 1001 Zeichen', 'link.decline', 'x'.repeat(1001)],
  ].map(([was, typ, note]) => [was, () => u.sende(a, typ, { ...(typ === 'link.request' ? { address: a.adresse, profile: a.profil() } : {}), note })]), 'invalid_data', { unterschrieben: true }));
}

/**
 * Mehrere gleichzeitige Zustellungen: Jede angenommene hat dieselbe Quittung, jede andere ist ein vorübergehender Fehler.
 * @param {object} danach Antwort auf eine weitere Zustellung danach
 */
export function pruefeGleichzeitige(u, p, antworten, danach) {
  const angenommen = antworten.filter((x) => x.code === null);
  const andere = antworten.filter((x) => x.code !== null);
  p.wahr(angenommen.length > 0, `Keine Zustellung wurde angenommen. Erste Antwort: ${antworten[0].code ?? antworten[0].roh.fehler}.`);
  const endgueltig = andere.filter((x) => x.art === 'quittung' || (x.fehler && x.fehler.temporary !== true));
  p.wahr(endgueltig.length === 0, `${endgueltig.length} Zustellungen wurden endgültig abgelehnt, etwa mit ${endgueltig[0]?.code}.`);
  p.gleich(new Set([...angenommen, danach].map((x) => x.quittungJws)).size, 1, 'Zahl der verschiedenen Quittungen');
  if (andere.length > 0) p.hinweis(`${andere.length} Zustellungen bekamen einen vorübergehenden Fehler (${[...new Set(andere.map((x) => x.code ?? x.roh.fehler ?? `HTTP ${x.status}`))].join(', ')}).`);
}
