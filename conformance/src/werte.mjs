// Kennungen, Prüfsummen, Zeiten und Adressen nach Kapitel 01.
import { createHash, randomBytes, randomUUID } from 'node:crypto';
import { domainToASCII } from 'node:url';

export const TOLERANZ = 600;

/** Ein Regelverstoß mit dem Kürzel aus Kapitel 04, Abschnitt 7. */
export class Verstoss extends Error {
  constructor(code, text, { details, ergebnis } = {}) {
    super(text);
    this.code = code;
    this.details = details;
    this.ergebnis = ergebnis;
  }
}

export const sha256 = (daten) => createHash('sha256').update(daten).digest();
export const pruefsumme = (text) => sha256(Buffer.from(text, 'utf8')).toString('hex');
export const uuid = () => randomUUID();

const BASE32 = 'abcdefghijklmnopqrstuvwxyz234567';

export function base32(bytes) {
  let bits = 0;
  let wert = 0;
  let aus = '';
  for (const byte of bytes) {
    wert = (wert << 8) | byte;
    bits += 8;
    while (bits >= 5) {
      aus += BASE32[(wert >> (bits - 5)) & 31];
      bits -= 5;
    }
    wert &= (1 << bits) - 1;
  }
  return bits > 0 ? aus + BASE32[(wert << (5 - bits)) & 31] : aus;
}

/** 01, Abschnitt 3: 16 Zeichen Base32 sind 80 Bit Zufall. */
export const lokalerTeil = () => base32(randomBytes(10));

export const staatskennung = (stamm) => `mn_${base32(sha256(stamm).subarray(0, 20))}`;
export const istStaatskennung = (w) => typeof w === 'string' && /^mn_[a-z2-7]{32}$/.test(w);
export const istTeilnehmerkennung = (w) => typeof w === 'string' && /^mn_[a-z2-7]{32}\.[a-z0-9]{1,40}$/.test(w);
export const staatVon = (kennung) => String(kennung).split('.')[0];
export const istUuid = (w) =>
  typeof w === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(w);
export const istPruefsumme = (w) => typeof w === 'string' && /^[0-9a-f]{64}$/.test(w);
export const istVereinbar = (w) => typeof w === 'string' && /^1\.[0-9]+$/.test(w);

/** 02, Abschnitt 10 */
export function fingerabdruck(kennung) {
  const summe = sha256(`mulink-fingerprint:${kennung}`);
  const gruppen = [];
  for (let i = 0; i < 12; i += 2) gruppen.push(String(summe.readUInt16BE(i) % 10000).padStart(4, '0'));
  return gruppen.join(' ');
}

export const base64url = (bytes) => Buffer.from(bytes).toString('base64url');

/** 01, Abschnitt 7: fremde Zeichen und überzählige Bits sind ungültig. */
export function liesBase64url(text) {
  if (typeof text !== 'string' || !/^[A-Za-z0-9_-]*$/.test(text)) return null;
  const bytes = Buffer.from(text, 'base64url');
  return bytes.toString('base64url') === text ? bytes : null;
}

export function liesBase64(text) {
  if (typeof text !== 'string' || !/^[A-Za-z0-9+/]*={0,2}$/.test(text)) return null;
  const bytes = Buffer.from(text, 'base64');
  return bytes.toString('base64') === text ? bytes : null;
}

/** Länge in Unicode-Codepunkten (01, Abschnitt 6, Punkt 8) */
export const laenge = (text) => {
  let n = 0;
  for (const _ of text) n++;
  return n;
};

function kalendertag(jahr, monat, tag) {
  const d = new Date(0);
  d.setUTCFullYear(jahr, monat - 1, tag);
  return d.getUTCFullYear() === jahr && d.getUTCMonth() === monat - 1 && d.getUTCDate() === tag ? d.getTime() / 1000 : null;
}

export function liesDatum(text) {
  const m = typeof text === 'string' ? /^(\d{4})-(\d\d)-(\d\d)$/.exec(text) : null;
  return m ? kalendertag(+m[1], +m[2], +m[3]) : null;
}

/** Zeitpunkt in Sekunden oder null (01, Abschnitt 5) */
export function liesZeit(text) {
  const m = typeof text === 'string'
    ? /^(\d{4})-(\d\d)-(\d\d)T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.\d{1,9})?(?:Z|([+-])([01]\d|2[0-3]):([0-5]\d))$/.exec(text)
    : null;
  if (!m) return null;
  const tag = kalendertag(+m[1], +m[2], +m[3]);
  if (tag === null) return null;
  const abstand = m[7] ? (m[7] === '-' ? -1 : 1) * (+m[8] * 3600 + +m[9] * 60) : 0;
  return tag + +m[4] * 3600 + +m[5] * 60 + +m[6] - abstand;
}

export const schreibZeit = (sekunden) => new Date(sekunden * 1000).toISOString().replace(/\.\d+Z$/, 'Z');
export const schreibDatum = (sekunden) => schreibZeit(sekunden).slice(0, 10);

const NAMENSTEIL = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;

/** Bringt eine Eingabe in die Normalform einer Staatsadresse, sonst null (01, Abschnitt 4.1). */
export function staatsadresse(eingabe) {
  if (typeof eingabe !== 'string') return null;
  let text = eingabe.trim().replace(/^https?:\/\//i, '').replace(/[?#].*$/s, '');
  for (let vorher = null; vorher !== text;) {
    vorher = text;
    text = text.replace(/\/+$/, '').replace(/\/index\.php$/, '').replace(/\/\.well-known\/mulink\.json$/, '');
  }
  const schnitt = text.indexOf('/');
  let host = schnitt < 0 ? text : text.slice(0, schnitt);
  const pfad = schnitt < 0 ? '' : text.slice(schnitt);
  let port = '';
  const m = /^(.*):(\d{1,5})$/.exec(host);
  if (m && !(m[1].includes(':') && !m[1].endsWith(']'))) [, host, port] = m;
  host = host.toLowerCase();
  if (/[^\x00-\x7f]/.test(host)) host = domainToASCII(host);
  if (port !== '' && (+port < 1 || +port > 65535)) return null;
  if (+port === 443) port = '';
  const ipv6 = /^\[[0-9a-f:]+\]$/.test(host);
  if (!ipv6 && !(host !== '' && host.split('.').every((teil) => NAMENSTEIL.test(teil)))) return null;
  if (pfad !== '' && !pfad.slice(1).split('/').every((teil) => /^[A-Za-z0-9._~-]+$/.test(teil) && teil !== '.' && teil !== '..')) return null;
  const ort = host + (port === '' ? '' : `:${+port}`);
  // Der Schrägstrich zwischen Host und Pfad zählt nicht mit.
  if (ort.length + Math.max(0, pfad.length - 1) > 200) return null;
  return ort + pfad;
}

export const istStaatsadresse = (w) => typeof w === 'string' && w !== '' && staatsadresse(w) === w;

/** Normalform einer Teilnehmeradresse, sonst null (01, Abschnitt 4.2) */
export function teilnehmeradresse(eingabe) {
  if (typeof eingabe !== 'string') return null;
  const text = eingabe.trim().replace(/^@/, '');
  const schnitt = text.indexOf('@');
  if (schnitt < 0) return null;
  const name = text.slice(0, schnitt).toLowerCase();
  const staat = staatsadresse(text.slice(schnitt + 1));
  return staat !== null && /^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/.test(name) ? `${name}@${staat}` : null;
}

export const istTeilnehmeradresse = (w) => typeof w === 'string' && teilnehmeradresse(w) === w;

/** Inhaltlicher Vergleich zweier JSON-Werte. Die Reihenfolge der Schlüssel zählt nicht. */
export function gleich(a, b) {
  if (a === b) return true;
  if (typeof a !== 'object' || typeof b !== 'object' || a === null || b === null || Array.isArray(a) !== Array.isArray(b)) return false;
  if (Array.isArray(a)) return a.length === b.length && a.every((w, i) => gleich(w, b[i]));
  const ka = Object.keys(a);
  return ka.length === Object.keys(b).length && ka.every((k) => Object.hasOwn(b, k) && gleich(a[k], b[k]));
}

/** Beschreibt den ersten Unterschied zweier JSON-Werte, null bei Gleichheit. */
export function unterschied(ist, soll, pfad = '') {
  if (gleich(ist, soll)) return null;
  const kurz = (w) => {
    const text = JSON.stringify(w) ?? 'nichts';
    return text.length > 160 ? `${text.slice(0, 157)}…` : text;
  };
  if (typeof ist === 'object' && typeof soll === 'object' && ist !== null && soll !== null && Array.isArray(ist) === Array.isArray(soll)) {
    for (const k of new Set([...Object.keys(soll), ...Object.keys(ist)])) {
      const innen = unterschied(ist[k], soll[k], pfad === '' ? k : `${pfad}.${k}`);
      if (innen !== null) return innen;
    }
  }
  return `${pfad || 'Wert'} ist ${kurz(ist)} statt ${kurz(soll)}`;
}
