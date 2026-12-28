// Kapitel 02: Unterschriften, Schlüsselakte und die Frage, ob ein Schlüssel gilt.
import { createPrivateKey, createPublicKey, generateKeyPairSync, sign, verify } from 'node:crypto';
import { Fehler } from './fehler.mjs';
import { ausBase64url, ausJson, istObjekt, sha256, staatskennung, TOLERANZ, VERSION, zeit } from './werte.mjs';

export const TYP = {
  akte: 'mulink-keys+jws',
  profil: 'mulink-profile+jws',
  teilnehmer: 'mulink-entity+jws',
  nachricht: 'mulink-message+jws',
  quittung: 'mulink-receipt+jws',
  status: 'mulink-status+jws',
  schritt: 'mulink-step+jws',
  eintrag: 'mulink-entry+jws',
  ereignis: 'mulink-event+jws',
  nachweis: 'mulink-credential+jws',
};

/** So viele Byte hat ein JWS höchstens (Kapitel 04, Abschnitt 8). Für alle anderen gilt die Grenze der Nachricht. */
const GROESSTES = { [TYP.profil]: 131072, [TYP.ereignis]: 1048576, [TYP.nachweis]: 131072, [TYP.status]: 16384 };

// ---- Schlüssel ----

const PKCS8 = Buffer.from('302e020100300506032b657004220420', 'hex');

/** Macht aus 32 geheimen Byte (RFC 8032) einen Schlüssel. Ohne Angabe entsteht ein neuer. */
export function schluesselpaar(saat) {
  const geheim = saat
    ? createPrivateKey({ key: Buffer.concat([PKCS8, saat]), format: 'der', type: 'pkcs8' })
    : generateKeyPairSync('ed25519').privateKey;
  const { d, x } = geheim.export({ format: 'jwk' });
  return { geheim, saat: Buffer.from(d, 'base64url'), oeffentlich: x };
}

const oeffentlicherSchluessel = (x) => createPublicKey({ key: { kty: 'OKP', crv: 'Ed25519', x }, format: 'jwk' });

// ---- Unterschreiben und Lesen ----

const kodiert = (objekt) => Buffer.from(JSON.stringify(objekt)).toString('base64url');

export function unterschreiben(typ, kid, geheim, inhalt) {
  const text = kodiert({ alg: 'EdDSA', kid, typ }) + '.' + kodiert(inhalt);
  return text + '.' + sign(null, Buffer.from(text), geheim).toString('base64url');
}

/** Punkte 1 bis 4 der Prüfung aus Abschnitt 3. Die Unterschrift ist danach noch ungeprüft. */
export function lesen(jws, typ) {
  const teile = typeof jws === 'string' ? jws.split('.') : [];
  const [kopfBytes, inhaltBytes, unterschrift] = teile.map(ausBase64url);
  if (teile.length !== 3 || !kopfBytes || !inhaltBytes || !unterschrift) {
    throw new Fehler('invalid_request', 'Erwartet wurde ein JWS in Kompaktform.');
  }
  if (jws.length > GROESSTES[typ]) throw new Fehler('too_large', `Ein JWS vom Typ ${typ} hat höchstens ${GROESSTES[typ]} Byte.`);
  let kopf, inhalt;
  try {
    kopf = ausJson(kopfBytes);
    inhalt = ausJson(inhaltBytes);
  } catch (fehler) {
    if (fehler instanceof Fehler) throw fehler;
    throw new Fehler('invalid_request', 'Kopf oder Inhalt des JWS ist kein gültiges JSON.');
  }
  if (!istObjekt(kopf) || !istObjekt(inhalt)) {
    throw new Fehler('invalid_request', 'Kopf und Inhalt des JWS müssen Objekte sein.');
  }
  if (kopf.alg !== 'EdDSA' || Object.hasOwn(kopf, 'crit') || typeof kopf.kid !== 'string') {
    throw new Fehler('invalid_signature', 'Der Kopf des JWS ist nicht zugelassen.');
  }
  if (kopf.typ !== typ) throw new Fehler('invalid_request', `Erwartet wurde ein JWS vom Typ ${typ}.`);
  const trenner = kopf.kid.indexOf('#');
  return {
    jws,
    inhalt,
    unterschrift,
    staat: kopf.kid.slice(0, Math.max(0, trenner)),
    schluessel: kopf.kid.slice(trenner + 1),
    digest: sha256(jws),
  };
}

const stimmt = (gelesen, x) =>
  gelesen.unterschrift.length === 64 &&
  verify(null, Buffer.from(gelesen.jws.slice(0, gelesen.jws.lastIndexOf('.'))), oeffentlicherSchluessel(x), gelesen.unterschrift);

/**
 * Punkte 5 bis 7 aus Abschnitt 3 und die Regeln aus Abschnitt 5.
 * `frisch` steht für Objekte, die mit einem widerrufenen Schlüssel immer ungültig sind.
 * Liefert den Zeitpunkt des Widerrufs, wenn es einen gab, sonst null. Bei einem Widerruf ist ein Hinweis nötig.
 * Er kann später liegen als `until`, wenn der Schlüssel vorher schon ausgemustert war.
 */
export function pruefen(gelesen, { staat, schluessel }, zeitpunkt, frisch) {
  const eintrag = gelesen.staat === staat && schluessel.find((s) => s.kid === gelesen.schluessel);
  if (!eintrag) throw new Fehler('unknown_key', 'Der verwendete Schlüssel steht nicht in der Schlüsselakte.');
  if (!stimmt(gelesen, eintrag.public)) throw new Fehler('invalid_signature', 'Die Unterschrift stimmt nicht.');
  const wann = zeit(zeitpunkt);
  const zuFrueh = wann < zeit(eintrag.since) - TOLERANZ;
  const zuSpaet = eintrag.until !== undefined && wann > zeit(eintrag.until) + TOLERANZ;
  if (wann === null || zuFrueh || zuSpaet) {
    throw new Fehler('unknown_key', 'Der Schlüssel war zu diesem Zeitpunkt nicht gültig.');
  }
  if (frisch && eintrag.status === 'revoked') throw new Fehler('unknown_key', 'Der Schlüssel ist widerrufen.');
  return eintrag.widerrufen ?? null;
}

// ---- Schlüsselakte ----

const REIHENFOLGE = ['active', 'retired', 'revoked'];

/** Prüft eine ganze Akte nach Abschnitt 4. Jeder Verstoß macht sie ungültig. */
export function aktePruefen(akte, staat, schemas) {
  const pruefe = (bedingung, text) => {
    if (!bedingung) throw new Fehler('invalid_signature', 'Die Schlüsselakte ist ungültig: ' + text);
  };
  pruefe(Array.isArray(akte) && akte.length >= 1 && akte.length <= 500, 'Sie braucht 1 bis 500 Einträge.');
  let stamm;
  let vorher = null;
  akte.forEach((jws, nummer) => {
    let gelesen;
    try {
      gelesen = lesen(jws, TYP.akte);
    } catch (fehler) {
      pruefe(false, fehler.message);
    }
    const e = gelesen.inhalt;
    pruefe(VERSION.test(e.mulink) && !schemas.fehler('key-entry', e), 'Ein Eintrag ist unvollständig.');
    if (nummer === 0) {
      pruefe(staatskennung(ausBase64url(e.root) ?? '') === staat, 'Sie gehört zu einer anderen Kennung.');
      stamm = e.root;
    }
    pruefe(e.state === staat && e.seq === nummer && e.prev === (vorher?.digest ?? null), 'Die Kette ist unterbrochen.');
    pruefe(zeit(e.time) !== null, 'Ein Zeitpunkt ist ungültig.');
    pruefe(gelesen.staat === staat && gelesen.schluessel === 'root' && stimmt(gelesen, stamm), 'Eine Unterschrift stimmt nicht.');
    pruefe(new Set(e.keys.map((k) => k.kid)).size === e.keys.length, 'Ein Schlüssel steht doppelt darin.');
    for (const alt of vorher?.keys ?? []) {
      const neu = e.keys.find((k) => k.kid === alt.kid);
      pruefe(neu && neu.public === alt.public && neu.since === alt.since, 'Ein alter Schlüssel fehlt oder wurde geändert.');
      pruefe(REIHENFOLGE.indexOf(neu.status) >= REIHENFOLGE.indexOf(alt.status), 'Ein Status ändert sich rückwärts.');
      pruefe(alt.until === undefined || alt.until === neu.until, 'Das Ende eines Schlüssels wurde geändert.');
    }
    stamm = e.root;
    vorher = { digest: gelesen.digest, keys: e.keys };
  });
  return schluesselAus(akte, staat);
}

/**
 * Liest die Schlüssel aus einer Akte, die schon geprüft und gespeichert ist. `widerrufen` ist der Zeitpunkt
 * des Akteneintrags, in dem ein Schlüssel zum ersten Mal `revoked` ist (Abschnitt 5).
 */
export function schluesselAus(akte, staat) {
  const { keys } = lesen(akte.at(-1), TYP.akte).inhalt;
  if (!keys.some((k) => k.status === 'revoked')) return { staat, schluessel: keys };
  const widerrufen = new Map();
  for (const jws of akte) {
    const e = lesen(jws, TYP.akte).inhalt;
    for (const k of e.keys) if (k.status === 'revoked' && !widerrufen.has(k.kid)) widerrufen.set(k.kid, zeit(e.time));
  }
  return { staat, schluessel: keys.map((k) => ({ ...k, widerrufen: widerrufen.get(k.kid) })) };
}

/** Vergleicht eine neue Akte mit der bekannten: 'neu', 'veraltet' oder Fehler `conflict`. */
export function fortsetzung(bekannt, neu) {
  const gemeinsam = Math.min(bekannt.length, neu.length);
  for (let i = 0; i < gemeinsam; i++) {
    if (bekannt[i] !== neu[i]) throw new Fehler('conflict', 'Die Schlüsselakte widerspricht der bekannten.');
  }
  return neu.length >= bekannt.length ? 'neu' : 'veraltet';
}
