// Unterschriften nach Kapitel 02, Abschnitte 2, 3 und 5.
import { createPrivateKey, createPublicKey, sign, verify, randomBytes } from 'node:crypto';
import { TOLERANZ, Verstoss, base64url, liesBase64url, pruefsumme } from './werte.mjs';
import { MAX_TIEFE, liesJson, liesUtf8 } from './json.mjs';

const PRIVAT = Buffer.from('302e020100300506032b657004220420', 'hex');
const OEFFENTLICH = Buffer.from('302a300506032b6570032100', 'hex');
/** Ordnung der Gruppe von Ed25519 (RFC 8032) */
export const ORDNUNG = 2n ** 252n + 27742317777372353535851937790883648493n;

const KEINE = new Set();
export const TYPEN = ['keys', 'profile', 'entity', 'message', 'receipt', 'step', 'entry', 'event', 'credential', 'status'].map((t) => `mulink-${t}+jws`).concat('JWT');

export function schluesselpaar(geheim = randomBytes(32)) {
  const privat = createPrivateKey({ key: Buffer.concat([PRIVAT, geheim]), format: 'der', type: 'pkcs8' });
  const oeffentlich = createPublicKey(privat).export({ format: 'der', type: 'spki' }).subarray(-32);
  return { geheim, privat, oeffentlich, text: base64url(oeffentlich) };
}

export const unterschreibeBytes = (daten, paar) => sign(null, Buffer.from(daten, 'ascii'), paar.privat);

/** Unterschreibt Inhalt mit einem Kopf. Zusätzliche Kopffelder sind für Prüffälle gedacht. */
export function unterschreibe(typ, inhalt, kid, paar, zusatz = {}) {
  const kopf = { alg: 'EdDSA', kid, typ, ...zusatz };
  const text = typeof inhalt === 'string' ? inhalt : JSON.stringify(inhalt);
  const daten = `${base64url(JSON.stringify(kopf))}.${base64url(text)}`;
  return `${daten}.${base64url(unterschreibeBytes(daten, paar))}`;
}

/**
 * Schritte 1 bis 4 der Prüfung. Die Unterschrift ist danach noch ungeprüft.
 * @param {Set<string>} ohne Regeln, die nicht gelten sollen. Nur für Gegenproben in den Tests.
 */
export function zerlege(jws, typ, ohne = KEINE) {
  if (typeof jws !== 'string') throw new Verstoss('invalid_request', 'Das JWS ist keine Zeichenkette.');
  const teile = jws.split('.');
  if (teile.length !== 3) throw new Verstoss('invalid_request', 'Ein JWS hat genau zwei Punkte.');
  const bytes = teile.map(liesBase64url);
  if (bytes.includes(null) && ohne.has('base64url')) bytes.splice(0, 3, ...teile.map((t) => Buffer.from(t, 'base64url')));
  if (bytes.includes(null)) throw new Verstoss('invalid_request', 'Ein Teil des JWS ist kein gültiges Base64url.');
  const [kopf, inhalt] = [0, 1].map((n) => {
    let gelesen;
    try {
      gelesen = liesJson(liesUtf8(bytes[n]));
    } catch {
      throw new Verstoss('invalid_request', `${n === 0 ? 'Der Kopf' : 'Der Inhalt'} des JWS ist kein JSON.`);
    }
    if (typeof gelesen.wert !== 'object' || gelesen.wert === null || Array.isArray(gelesen.wert)) {
      throw new Verstoss('invalid_request', `${n === 0 ? 'Der Kopf' : 'Der Inhalt'} des JWS ist kein Objekt.`);
    }
    if (gelesen.tiefe > MAX_TIEFE && !ohne.has('tiefe')) throw new Verstoss('invalid_request', 'Das JWS ist zu tief verschachtelt.');
    return gelesen;
  });
  const k = kopf.wert;
  if (k.alg !== 'EdDSA' && !ohne.has('alg')) throw new Verstoss('invalid_signature', `alg ist ${JSON.stringify(k.alg)} statt EdDSA.`);
  if ('crit' in k && !ohne.has('crit')) throw new Verstoss('invalid_signature', 'Der Kopf enthält crit.');
  if (typeof k.kid !== 'string') throw new Verstoss('invalid_signature', 'kid fehlt.');
  if (typ !== undefined && k.typ !== typ && !ohne.has('typ')) throw new Verstoss('invalid_request', `typ ist ${JSON.stringify(k.typ)} statt ${typ}.`);
  const raute = k.kid.indexOf('#');
  return {
    jws, kopf: k, inhalt: inhalt.wert, maengel: [...kopf.maengel, ...inhalt.maengel],
    staat: raute < 0 ? '' : k.kid.slice(0, raute), schluessel: raute < 0 ? '' : k.kid.slice(raute + 1),
    daten: `${teile[0]}.${teile[1]}`, unterschrift: bytes[2], digest: pruefsumme(jws),
  };
}

/** Schritt 6. Das S der Unterschrift MUSS kleiner als die Gruppenordnung sein. */
export function unterschriftStimmt(teile, oeffentlich) {
  if (teile.unterschrift.length !== 64 || oeffentlich.length !== 32) return false;
  const s = BigInt(`0x${Buffer.from(teile.unterschrift.subarray(32)).reverse().toString('hex')}`);
  if (s >= ORDNUNG) return false;
  try {
    const schluessel = createPublicKey({ key: Buffer.concat([OEFFENTLICH, oeffentlich]), format: 'der', type: 'spki' });
    return verify(null, Buffer.from(teile.daten, 'ascii'), schluessel, teile.unterschrift);
  } catch {
    return false;
  }
}

/**
 * Schritte 5 bis 7 mit einer geprüften Akte.
 * @returns {{ widerrufen: boolean }} ob der Schlüssel später widerrufen wurde
 */
export function pruefeMitAkte(teile, akte, zeit, frisch) {
  const schluessel = teile.staat === akte.staat ? akte.schluessel.get(teile.schluessel) : undefined;
  if (!schluessel) throw new Verstoss('unknown_key', `Der Schlüssel ${teile.kopf.kid} steht nicht in der Schlüsselakte von ${akte.staat}.`);
  if (!unterschriftStimmt(teile, schluessel.oeffentlich)) throw new Verstoss('invalid_signature', 'Die Unterschrift passt nicht zu den Bytes.');
  if (zeit === null) throw new Verstoss('invalid_request', 'Der maßgebliche Zeitpunkt ist ungültig.');
  if (frisch && schluessel.status === 'revoked') throw new Verstoss('unknown_key', `Der Schlüssel ${teile.schluessel} ist widerrufen.`);
  if (zeit < schluessel.von - TOLERANZ || (schluessel.bis !== null && zeit > schluessel.bis + TOLERANZ)) {
    throw new Verstoss('unknown_key', `Der Schlüssel ${teile.schluessel} galt zu diesem Zeitpunkt nicht.`);
  }
  return { widerrufen: schluessel.status === 'revoked' };
}
