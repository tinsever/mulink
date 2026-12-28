// Kapitel 01: Kennungen, Adressen, Zeiten, JSON. Dazu der Fingerabdruck aus Kapitel 02, Abschnitt 10.
import { createHash } from 'node:crypto';
import { domainToASCII } from 'node:url';
import { Fehler } from './fehler.mjs';

export const TOLERANZ = 600;
export const STAAT = /^mn_[a-z2-7]{32}$/;
export const TEILNEHMER = /^mn_[a-z2-7]{32}\.[a-z0-9]{1,40}$/;
export const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
export const VERSION = /^1\.[0-9]+$/;

export const sha256 = (daten, form = 'hex') => createHash('sha256').update(daten).digest(form);
export const istObjekt = (wert) => typeof wert === 'object' && wert !== null && !Array.isArray(wert);
export const laenge = (text) => [...text].length;

/** Nur eigene Schlüssel zählen. `daten['constructor']` wäre sonst immer vorhanden. */
export const feld = (objekt, name) => (objekt && Object.hasOwn(objekt, name) ? objekt[name] : undefined);

// ---- Kennungen ----

export function base32(bytes) {
  const zeichen = 'abcdefghijklmnopqrstuvwxyz234567';
  let bits = '';
  for (const byte of bytes) bits += byte.toString(2).padStart(8, '0');
  return (bits.match(/.{1,5}/g) ?? []).map((teil) => zeichen[parseInt(teil.padEnd(5, '0'), 2)]).join('');
}

export const staatskennung = (stammschluessel) => 'mn_' + base32(sha256(stammschluessel, null).subarray(0, 20));
export const heimat = (teilnehmer) => String(teilnehmer).split('.')[0];

export function fingerabdruck(staat) {
  const summe = sha256('mulink-fingerprint:' + staat, null);
  return [0, 2, 4, 6, 8, 10].map((i) => String(summe.readUInt16BE(i) % 10000).padStart(4, '0')).join(' ');
}

// ---- Base64 ----
// Buffer.from ist nachsichtig. Erst der Vergleich mit der eigenen Kodierung deckt falsche Zeichen,
// Zeilenumbrüche und überzählige Bits auf.

export function ausBase64url(text) {
  const bytes = Buffer.from(String(text), 'base64url');
  return bytes.toString('base64url') === text ? bytes : null;
}

export function ausBase64(text) {
  const bytes = Buffer.from(String(text), 'base64');
  return bytes.toString('base64') === text ? bytes : null;
}

// ---- Adressen ----

const NAMENSTEIL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
const HOST = new RegExp(`^(?:${NAMENSTEIL}(?:\\.${NAMENSTEIL})*|\\[[0-9a-f:]+\\])$`);
const PFAD = /^(?:\/(?!\.{1,2}(?:\/|$))[A-Za-z0-9._~-]+)*$/;

/** Bringt eine Eingabe in die Normalform oder liefert null (Kapitel 01, Abschnitt 4.1). */
export function staatsadresse(eingabe) {
  let text = String(eingabe).trim().replace(/^https?:\/\//i, '').replace(/[?#].*$/s, '');
  for (let vorher; vorher !== text; ) {
    vorher = text;
    text = text.replace(/\/+$/, '').replace(/\/\.well-known\/mulink\.json$/, '').replace(/\/index\.php$/, '');
  }
  const [, host, , port, pfad] = text.match(/^(\[[^\]]*\]|[^/:]*)(:([0-9]{1,5}))?(\/.*)?$/s) ?? [];
  if (!host) return null;
  const ascii = host.startsWith('[') ? host.toLowerCase() : domainToASCII(host);
  if (!HOST.test(ascii) || !PFAD.test(pfad ?? '')) return null;
  if (port !== undefined && (Number(port) < 1 || Number(port) > 65535)) return null;
  const server = ascii + (port && Number(port) !== 443 ? ':' + Number(port) : '');
  if (server.length + Math.max(0, (pfad ?? '').length - 1) > 200) return null;
  return server + (pfad ?? '');
}

/** Amtliches geben nur ein Staat und seine Behörden heraus (Kapitel 06, Abschnitt 3, und 07, Abschnitt 4). */
export const istBehoerde = (art) => art === 'state' || art === 'institution';

/** Teilt eine Teilnehmeradresse in lokalen Namen und Staatsadresse oder liefert null. */
export function teilnehmeradresse(eingabe) {
  const text = String(eingabe).trim().replace(/^@/, '');
  const trenner = text.indexOf('@');
  if (trenner < 0) return null;
  const lokal = text.slice(0, trenner).toLowerCase();
  const adresse = staatsadresse(text.slice(trenner + 1));
  return LOKALER_NAME.test(lokal) && adresse ? { lokal, adresse } : null;
}
export const LOKALER_NAME = /^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/;

// ---- Zeit ----

export function istDatum(text) {
  const [, jahr, monat, tag] = /^(\d{4})-(\d\d)-(\d\d)$/.exec(text) ?? [];
  if (!jahr) return false;
  const zeit = new Date(Date.UTC(jahr, monat - 1, tag));
  return zeit.getUTCMonth() === monat - 1 && zeit.getUTCDate() === Number(tag);
}

/** Liest einen Zeitpunkt nach Kapitel 01, Abschnitt 5, als Unixzeit in Sekunden oder liefert null. */
export function zeit(text) {
  const muster = /^(\d{4}-\d\d-\d\d)T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.\d{1,9})?(?:Z|([+-])([01]\d|2[0-3]):([0-5]\d))$/;
  const [, tag, h, m, s, vorzeichen, zh = 0, zm = 0] = muster.exec(text) ?? [];
  if (!tag || !istDatum(tag)) return null;
  const abstand = (Number(zh) * 3600 + Number(zm) * 60) * (vorzeichen === '-' ? -1 : 1);
  return Date.parse(tag + 'T00:00:00Z') / 1000 + Number(h) * 3600 + Number(m) * 60 + Number(s) - abstand;
}

/** Ein Datum gilt als Beginn ab 00:00:00 und als Ende bis 23:59:59 UTC. */
export const beginn = (wert) => (istDatum(wert) ? zeit(wert + 'T00:00:00Z') : zeit(wert));
export const ende = (wert) => (istDatum(wert) ? zeit(wert + 'T23:59:59Z') : zeit(wert));
export const zeittext = (sekunden) => new Date(sekunden * 1000).toISOString().replace('.000', '');

// ---- JSON ----

export const TEILE = 50000; // Objekte und Listen in einem Dokument

/** Zählt Ebenen sowie Objekte und Listen. Hört auf, sobald eine Grenze überschritten ist. */
export function umfang(wert) {
  let ebene = [wert];
  let tiefe = 0;
  let teile = 0;
  while ((ebene = ebene.filter((x) => typeof x === 'object' && x !== null)).length) {
    tiefe++;
    teile += ebene.length;
    if (tiefe > 64 || teile > 2 * TEILE) break;
    ebene = ebene.flatMap((x) => Object.values(x));
  }
  return { tiefe, teile };
}

/**
 * Liest JSON nach Kapitel 01, Abschnitt 6. Ein Feld mit null gilt als nicht vorhanden,
 * nur `base` und `prev` behalten den Wert.
 */
export function ausJson(bytes) {
  const text = typeof bytes === 'string' ? bytes : new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(bytes);
  const wert = JSON.parse(text, (name, x) => (x === null && name !== 'base' && name !== 'prev' ? undefined : x));
  const { tiefe, teile } = umfang(wert);
  if (tiefe > 64) throw new SyntaxError('Der Inhalt ist zu tief verschachtelt.');
  if (teile > TEILE) throw new Fehler('too_large', 'Der Inhalt besteht aus zu vielen einzelnen Teilen.');
  return wert;
}

/** Vergleicht zwei JSON-Werte. Die Reihenfolge der Schlüssel ist egal. */
export function gleich(a, b) {
  if (a === b) return true;
  if (typeof a !== 'object' || typeof b !== 'object' || !a || !b || Array.isArray(a) !== Array.isArray(b)) return false;
  const namen = Object.keys(a);
  return namen.length === Object.keys(b).length && namen.every((n) => Object.hasOwn(b, n) && gleich(a[n], b[n]));
}

export const ohne = (objekt, ...namen) => Object.fromEntries(Object.entries(objekt).filter(([n]) => !namen.includes(n)));
