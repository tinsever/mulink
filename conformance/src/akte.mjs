// Schlüsselakte nach Kapitel 02, Abschnitt 4.
import { Verstoss, istVereinbar, liesBase64url, liesZeit, staatskennung } from './werte.mjs';
import { unterschreibe, unterschriftStimmt, zerlege } from './jws.mjs';

const schluesselAusText = (text) => {
  const bytes = liesBase64url(text);
  return bytes !== null && bytes.length === 32 ? bytes : null;
};

/** Prüft die ganze Akte. Jeder Verstoß macht sie ungültig: invalid_signature. */
export function pruefeAkte(liste, staat) {
  const falsch = (n, text) => {
    throw new Verstoss('invalid_signature', `Schlüsselakte${n === null ? '' : `, Eintrag ${n}`}: ${text}`);
  };
  if (!Array.isArray(liste) || liste.length < 1 || liste.length > 500) falsch(null, 'Sie hat 1 bis 500 Einträge.');
  let stamm = null;
  let vorige = null;
  let digest = null;
  const eintraege = [];
  for (const [n, jws] of liste.entries()) {
    let teile;
    try {
      teile = zerlege(jws, 'mulink-keys+jws');
    } catch (e) {
      falsch(n, e.message);
    }
    const e = teile.inhalt;
    const root = schluesselAusText(e.root);
    if (root === null) falsch(n, 'root ist kein Schlüssel.');
    if (n === 0) {
      if (staatskennung(root) !== staat) falsch(n, 'Der Stammschlüssel gehört zu einer anderen Kennung.');
      stamm = root;
    }
    if (!istVereinbar(e.mulink)) falsch(n, 'Die Version ist nicht vereinbar.');
    if (e.state !== staat) falsch(n, 'state nennt einen anderen Staat.');
    if (e.seq !== n) falsch(n, `seq ist ${e.seq}.`);
    if ((e.prev ?? null) !== digest) falsch(n, 'prev ist nicht die Prüfsumme des vorigen Eintrags.');
    if (liesZeit(e.time) === null) falsch(n, 'time ist kein Zeitpunkt.');
    if (teile.kopf.kid !== `${staat}#root`) falsch(n, 'kid nennt nicht den Stammschlüssel.');
    if (!unterschriftStimmt(teile, stamm)) falsch(n, 'Die Unterschrift stammt nicht vom gültigen Stammschlüssel.');
    if (!Array.isArray(e.keys)) falsch(n, 'keys ist keine Liste.');
    const schluessel = new Map();
    for (const k of e.keys) {
      if (typeof k !== 'object' || k === null || typeof k.kid !== 'string' || !/^[a-z0-9][a-z0-9_-]{0,31}$/.test(k.kid) || k.kid === 'root') falsch(n, 'Ein Schlüssel hat keinen gültigen Namen.');
      if (schluessel.has(k.kid)) falsch(n, `${k.kid} kommt doppelt vor.`);
      const oeffentlich = schluesselAusText(k.public);
      const von = liesZeit(k.since);
      const bis = (k.until ?? null) === null ? null : liesZeit(k.until);
      if (oeffentlich === null || von === null) falsch(n, `${k.kid} ist unvollständig.`);
      if (!['active', 'retired', 'revoked'].includes(k.status)) falsch(n, `${k.kid} hat einen unbekannten Status.`);
      if ((k.status === 'active') !== ((k.until ?? null) === null) || (k.status !== 'active' && bis === null)) falsch(n, `until von ${k.kid} passt nicht zum Status.`);
      // Der Widerruf ist der Zeitpunkt des Eintrags, der ihn zum ersten Mal nennt. until liegt früher, wenn der Schlüssel schon ausgemustert war (Abschnitt 5).
      const widerruf = k.status === 'revoked' ? vorige?.get(k.kid)?.widerruf ?? liesZeit(e.time) : null;
      schluessel.set(k.kid, { kid: k.kid, public: k.public, oeffentlich, status: k.status, since: k.since, until: k.until ?? null, von, bis, widerruf });
    }
    for (const [kid, alt] of vorige ?? []) {
      const neu = schluessel.get(kid);
      if (!neu) falsch(n, `${kid} ist verschwunden.`);
      if (neu.public !== alt.public || neu.since !== alt.since) falsch(n, `${kid} hat sich geändert.`);
      const stufe = { active: 0, retired: 1, revoked: 2 };
      if (stufe[neu.status] < stufe[alt.status]) falsch(n, `${kid} geht von ${alt.status} zurück auf ${neu.status}.`);
      if (alt.until !== null && neu.until !== alt.until) falsch(n, `until von ${kid} hat sich geändert.`);
    }
    vorige = schluessel;
    digest = teile.digest;
    stamm = root;
    eintraege.push(e);
  }
  return { staat, liste, eintraege, schluessel: vorige, stamm };
}

/** Vergleicht eine neue Akte mit der bekannten: gleich, laenger, veraltet oder widerspruch. */
export function vergleicheAkten(bekannt, neu) {
  const n = Math.min(bekannt.length, neu.length);
  for (let i = 0; i < n; i++) if (bekannt[i] !== neu[i]) return 'widerspruch';
  return neu.length === bekannt.length ? 'gleich' : neu.length > bekannt.length ? 'laenger' : 'veraltet';
}

/** Schreibt den nächsten Eintrag einer Akte. */
export function verlaengere(liste, { staat, zeit, stamm, neuerStamm = stamm, schluessel, digest }) {
  const eintrag = { mulink: '1.0', state: staat, seq: liste.length, time: zeit, prev: digest ?? null, root: neuerStamm.text, keys: schluessel };
  return [...liste, unterschreibe('mulink-keys+jws', eintrag, `${staat}#root`, stamm)];
}
