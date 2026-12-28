// Vorgangsarten und Auswertung nach Kapitel 05, Abschnitte 2, 5 und 12.
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { Verstoss, gleich, istPruefsumme, istStaatskennung, istTeilnehmeradresse, istTeilnehmerkennung, istUuid, laenge, liesBase64, liesDatum, liesZeit, pruefsumme, sha256, staatVon } from './werte.mjs';

const FELDTYPEN = ['text', 'longtext', 'integer', 'decimal', 'boolean', 'date', 'datetime', 'choice', 'money', 'entity', 'reference', 'files', 'list'];
const MIT_PRUEFSUMME = ['text', 'longtext', 'decimal', 'date', 'datetime', 'choice', 'reference'];
const istDezimal = (w) => typeof w === 'string' && /^-?(0|[1-9][0-9]{0,14})(\.[0-9]{1,8})?$/.test(w);
const istGrenze = (w) => istDezimal(w) || Number.isSafeInteger(w);

/** Dezimalzahl als ganze Zahl in Hundertmillionsteln, damit der Vergleich exakt ist */
function dezimal(w) {
  const [, minus, ganz, bruch = ''] = /^(-?)([0-9]+)(?:\.([0-9]+))?$/.exec(String(w));
  const n = BigInt(ganz + bruch.padEnd(8, '0'));
  return minus === '' ? n : -n;
}

export function ladeVorgangsarten(ordner) {
  const arten = new Map();
  for (const datei of readdirSync(ordner).filter((n) => n.endsWith('.json'))) {
    const art = JSON.parse(readFileSync(join(ordner, datei), 'utf8'));
    arten.set(`${art.type}@${art.version}`, art);
  }
  return arten;
}

/** Prüft eine Beschreibung nach Abschnitt 2.6. Liefert die Verstöße als Sätze. */
export function pruefeBeschreibung(art, schemata) {
  const probleme = schemata.pruefe('case-type', art);
  if (probleme.length > 0) return probleme;
  const typen = new Map();
  const melde = (text) => probleme.push(text);
  const rolle = (name, wo) => Object.hasOwn(art.roles, name) || melde(`${wo} nennt die unbekannte Rolle ${name}.`);
  const aktion = (name, wo) => Object.hasOwn(art.actions, name) || melde(`${wo} nennt die unbekannte Aktion ${name}.`);
  const zustand = (name, wo) => Object.hasOwn(art.states, name) || melde(`${wo} nennt den unbekannten Zustand ${name}.`);
  rolle(art.opener, 'opener');
  if (art.host !== 'opener') rolle(art.host, 'host');
  for (const a of Object.values(art.actions)) {
    for (const f of a.fields ?? []) {
      if (!FELDTYPEN.includes(f.type)) melde(`Das Feld ${f.name} hat einen unbekannten Typ.`);
      if (typen.has(f.name) && typen.get(f.name) !== f.type) melde(`Das Feld ${f.name} hat verschiedene Typen.`);
      typen.set(f.name, f.type);
    }
  }
  if ((art.subject ?? null) !== null && !typen.has(art.subject)) melde(`subject nennt das unbekannte Feld ${art.subject}.`);
  for (const [name, a] of Object.entries(art.actions)) {
    a.by?.forEach((r) => rolle(r, name));
    a.from?.forEach((z) => zustand(z, name));
    if (a.to !== undefined) zustand(a.to, name);
    a.resets?.forEach((r) => aktion(r, `resets von ${name}`));
    for (const f of [...(a.pins ?? []), ...(a.clears ?? [])]) if (!typen.has(f)) melde(`${name} nennt das unbekannte Feld ${f}.`);
    for (const f of a.pins ?? []) if (typen.has(f) && !MIT_PRUEFSUMME.includes(typen.get(f))) melde(`pins von ${name} nennt ${f} vom Typ ${typen.get(f)}.`);
    if (a.issues) {
      rolle(a.issues.subject, `issues von ${name}`);
      for (const f of [a.issues.validFrom, a.issues.validUntil]) if (f !== undefined && typen.get(f) !== 'date') melde(`issues von ${name}: ${f} ist kein Datumsfeld.`);
      for (const f of a.issues.claims ?? []) if (!typen.has(f)) melde(`issues von ${name} nennt das unbekannte Feld ${f}.`);
    }
  }
  for (const [name, z] of Object.entries(art.states)) {
    if (!z.deadline) continue;
    aktion(z.deadline.action, `Die Frist von ${name}`);
    if (!['date', 'datetime'].includes(typen.get(z.deadline.field))) melde(`Die Frist von ${name} braucht ein Datumsfeld.`);
  }
  return probleme;
}

const fehlt = (w) => w === undefined || w === null || w === '' || (Array.isArray(w) && w.length === 0);
const istObjekt = (w) => typeof w === 'object' && w !== null && !Array.isArray(w);

/**
 * Prüft einen vorhandenen Wert.
 * @param {Map<string, Buffer>} dateien Dateien aus früheren Einträgen, damit content fehlen darf
 * @returns {string|null} Pfad des Verstoßes innerhalb des Feldes ('' für das Feld selbst) oder null
 */
export function pruefeWert(feld, wert, dateien = new Map()) {
  const wenn = (ok) => (ok ? null : '');
  switch (feld.type) {
    case 'text':
      return wenn(typeof wert === 'string' && laenge(wert) <= (feld.max ?? 250));
    case 'longtext':
      return wenn(typeof wert === 'string' && laenge(wert) <= (feld.max ?? 200000));
    case 'integer':
      return wenn(Number.isSafeInteger(wert) && wert >= (feld.min ?? -Infinity) && wert <= (feld.max ?? Infinity));
    case 'decimal':
      return wenn(istDezimal(wert) && (!istGrenze(feld.min) || dezimal(wert) >= dezimal(feld.min)) && (!istGrenze(feld.max) || dezimal(wert) <= dezimal(feld.max)));
    case 'boolean':
      return wenn(typeof wert === 'boolean');
    case 'date':
      return wenn(liesDatum(wert) !== null);
    case 'datetime':
      return wenn(liesZeit(wert) !== null);
    case 'choice':
      return wenn(typeof wert === 'string' && feld.options.some((o) => o.value === wert));
    case 'money':
      return wenn(istObjekt(wert) && typeof wert.amount === 'string' && /^(0|[1-9][0-9]{0,14})(\.[0-9]{1,4})?$/.test(wert.amount)
        && typeof wert.currency === 'string' && /^[A-Z][A-Z0-9]{1,7}$/.test(wert.currency) && istStaatskennung(wert.issuer));
    case 'entity':
      // Eine unbrauchbare address ist kein Verstoß (Abschnitt 2.5).
      return wenn(istObjekt(wert) && istTeilnehmerkennung(wert.id) && typeof wert.name === 'string' && wert.name !== '' && laenge(wert.name) <= 120);
    case 'reference':
      return wenn(istUuid(wert));
    case 'files':
      return pruefeDateien(wert, dateien);
    case 'list': {
      if (!Array.isArray(wert) || wert.length > (feld.max ?? 200)) return '';
      for (const [n, zeile] of wert.entries()) {
        if (!istObjekt(zeile)) return `.${n}`;
        const verstoss = pruefeFelder(feld.fields, zeile, dateien);
        if (verstoss !== null) return `.${n}.${verstoss}`;
      }
      return null;
    }
    default:
      return '';
  }
}

export function pruefeDateien(wert, dateien = new Map(), inhaltPflicht = false) {
  if (!Array.isArray(wert) || wert.length > 20) return '';
  for (const [n, d] of wert.entries()) {
    if (!istObjekt(d)) return `.${n}`;
    if (typeof d.name !== 'string' || !/^[^/\\\x00-\x1f]{1,200}$/u.test(d.name)) return `.${n}.name`;
    if (!istPruefsumme(d.digest)) return `.${n}.digest`;
    if ((d.content ?? null) === null) {
      if (inhaltPflicht || !dateien.has(d.digest)) return `.${n}.content`;
      continue;
    }
    const inhalt = liesBase64(d.content);
    if (inhalt === null) return `.${n}.content`;
    if (sha256(inhalt).toString('hex') !== d.digest) return `.${n}.digest`;
  }
  return null;
}

/** @returns {string|null} Name des ersten Feldes mit einem Verstoß, in Listen mit Zeilennummer */
export function pruefeFelder(felder, daten, dateien) {
  for (const f of felder) {
    const wert = Object.hasOwn(daten, f.name) ? daten[f.name] : undefined;
    if (fehlt(wert)) {
      if (f.required === true) return f.name;
      continue;
    }
    const pfad = pruefeWert(f, wert, dateien);
    if (pfad !== null) return f.name + pfad;
  }
  return null;
}

export const neuerStand = () => ({ zustand: null, beteiligte: {}, kopf: null, akte: {}, zustimmungen: {}, dateien: new Map() });

/** Wertet einen Schritt aus. Der übergebene Stand bleibt unverändert (Abschnitt 5, Punkte 1 bis 12). */
export function werteAus(stand, art, schritt) {
  const oeffnet = schritt.action === 'open';
  // 1. Aktion
  if (!Object.hasOwn(art.actions, schritt.action)) throw new Verstoss('invalid_transition', `Die Aktion ${schritt.action} gibt es nicht.`);
  const aktion = art.actions[schritt.action];
  // 2. Beteiligte
  let beteiligte = stand.beteiligte;
  if (oeffnet) {
    beteiligte = schritt.parties ?? {};
    const falsch = (text, feld) => {
      throw new Verstoss('invalid_data', text, { details: { field: `parties.${feld}` } });
    };
    for (const name of Object.keys(beteiligte)) if (!Object.hasOwn(art.roles, name)) falsch(`Die Rolle ${name} gibt es nicht.`, name);
    for (const [name, rolle] of Object.entries(art.roles)) {
      const liste = beteiligte[name] ?? [];
      if (liste.length === 0 && rolle.optional !== true) falsch(`Die Rolle ${name} ist leer.`, name);
      if (liste.length > (rolle.many === true ? 50 : 1)) falsch(`Die Rolle ${name} hat zu viele Beteiligte.`, name);
      if (liste.length < (rolle.min ?? 0)) falsch(`Die Rolle ${name} hat zu wenige Beteiligte.`, name);
      if (rolle.kinds && !liste.every((b) => rolle.kinds.includes(b.kind))) falsch(`Diese Art ist in der Rolle ${name} nicht erlaubt.`, name);
      if (new Set(liste.map((b) => b.id)).size !== liste.length) falsch(`In der Rolle ${name} kommt jemand doppelt vor.`, name);
    }
  }
  // 3. Rolle
  if (oeffnet ? schritt.role !== art.opener : !aktion.by.includes(schritt.role)) throw new Verstoss('not_allowed', `Die Rolle ${schritt.role} darf ${schritt.action} nicht ausführen.`);
  // 4. Zugehörigkeit
  if (!(beteiligte[schritt.role] ?? []).some((b) => b.id === schritt.party && b.state === schritt.author)) throw new Verstoss('not_allowed', 'Der Handelnde gehört nicht zu dieser Rolle.');
  // 5. Bezug
  if (!oeffnet && aktion.concurrent !== true && !(schritt.base?.seq === stand.kopf?.seq && schritt.base?.digest === stand.kopf?.digest)) throw new Verstoss('conflict', 'Der Schritt bezieht sich nicht auf den neuesten Eintrag.');
  // 6. Zustand
  if (!oeffnet && !aktion.from.includes(stand.zustand)) throw new Verstoss('invalid_transition', `${schritt.action} geht nicht im Zustand ${stand.zustand}.`);
  // 7. Felder
  const verstoss = pruefeFelder(aktion.fields ?? [], schritt.data, stand.dateien);
  if (verstoss !== null) throw new Verstoss('invalid_data', `Das Feld ${verstoss} fehlt oder ist ungültig.`, { details: { field: verstoss } });
  // 8. Bestätigte Fassung
  for (const f of aktion.pins ?? []) {
    if ((schritt.pins ?? {})[f] !== pruefsumme(stand.akte[f] ?? '')) throw new Verstoss('conflict', `Die Prüfsumme von ${f} passt nicht zur Akte.`);
  }
  // 9. Zustimmungen verfallen
  const zustimmungen = { ...stand.zustimmungen };
  for (const name of aktion.resets ?? []) delete zustimmungen[name];
  // 10 und 11. Neuer Zustand
  let zustand = stand.zustand;
  if (aktion.when === 'all') {
    const bisher = zustimmungen[schritt.action] ?? [];
    if (bisher.includes(schritt.party)) throw new Verstoss('invalid_transition', 'Dieser Beteiligte hat schon zugestimmt.');
    zustimmungen[schritt.action] = [...bisher, schritt.party];
    const alle = new Set((oeffnet ? [schritt.role] : aktion.by).flatMap((r) => (beteiligte[r] ?? []).map((b) => b.id)));
    if ([...alle].every((id) => zustimmungen[schritt.action].includes(id))) zustand = aktion.to ?? zustand;
  } else {
    zustand = aktion.to ?? zustand;
  }
  // 12. Akte
  const akte = { ...stand.akte };
  for (const f of aktion.clears ?? []) delete akte[f];
  const dateien = new Map(stand.dateien);
  const merkeDateien = (liste) => liste.forEach((d) => (d.content ?? null) !== null && dateien.set(d.digest, d.content));
  for (const f of aktion.fields ?? []) {
    const wert = schritt.data[f.name];
    if (fehlt(wert)) continue;
    akte[f.name] = wert;
    if (f.type === 'files') merkeDateien(wert);
    if (f.type === 'list') for (const zeile of wert) for (const s of f.fields) if (s.type === 'files' && !fehlt(zeile[s.name])) merkeDateien(zeile[s.name]);
  }
  return { zustand, beteiligte, kopf: stand.kopf, akte, zustimmungen, dateien };
}

/** Staat, der das Protokoll führt (Abschnitt 4) */
export function protokollfuehrer(art, ersterSchritt) {
  return art.host === 'opener' ? ersterSchritt.author : ersterSchritt.parties[art.host]?.[0]?.state;
}

/** Prüfungen am Aufbau eines Schritts, die über das Schema hinausgehen */
export function pruefeAufbauSchritt(schritt) {
  if (liesZeit(schritt.time) === null) return 'time ist kein gültiger Zeitpunkt.';
  if (schritt.action !== 'open') return null;
  return Object.values(schritt.parties).flat().every((b) => b.state === staatVon(b.id)) ? null : 'state eines Beteiligten passt nicht zu seiner Kennung.';
}

/** Dritter Staat: weder der des Verfassers noch der des Protokollführers (Abschnitt 3) */
const ausDrittemStaat = (b, schritt, host) => b.state !== schritt.author && b.state !== host;

/** Beteiligte dritter Staaten brauchen eine Adresse. Das prüft nur der Protokollführer (Abschnitte 3 und 6, Nr. 16). */
export function pruefeFremdeAdressen(schritt, host) {
  const ohne = Object.values(schritt.parties ?? {}).flat().find((b) => ausDrittemStaat(b, schritt, host) && !istTeilnehmeradresse(b.address));
  return ohne ? `${ohne.name} gehört zu einem dritten Staat, address fehlt oder ist keine Adresse.` : null;
}

/** Der Schritt ohne diese Adressen. Das Schema verlangt sonst auch dort eine gültige, wo der Text eine ungültige zulässt. */
export function ohneFremdeAdressen(schritt, host) {
  if (!istObjekt(schritt.parties)) return schritt;
  const kuerze = (b) => {
    if (!istObjekt(b) || !ausDrittemStaat(b, schritt, host)) return b;
    const { address: _address, ...rest } = b;
    return rest;
  };
  return { ...schritt, parties: Object.fromEntries(Object.entries(schritt.parties).map(([rolle, liste]) => [rolle, Array.isArray(liste) ? liste.map(kuerze) : liste])) };
}

/** Aufbau eines Nachweises: Schema und Zeitangaben, die es im Kalender gibt (07, Abschnitt 4; 01, Abschnitt 5) */
export function pruefeAufbauNachweis(c, schemata) {
  const gibtEs = (w) => w === undefined || liesDatum(w) !== null || liesZeit(w) !== null;
  return [...schemata.pruefe('credential', c), ...['validFrom', 'validUntil'].filter((f) => !gibtEs(c[f])).map((f) => `${f} ist kein Datum und kein Zeitpunkt.`), ...(liesZeit(c.issuedAt) === null ? ['issuedAt ist kein Zeitpunkt.'] : [])];
}

/** Punkte 2 bis 5 aus Abschnitt 12 zu einem Nachweis im Schritt. Die Unterschrift prüft der Aufrufer. */
export function pruefeNachweisImSchritt(aktion, schritt, nachweis, beteiligte) {
  const erwartet = [
    ['issuer.state', nachweis.issuer?.state, schritt.author],
    ['issuer.id', nachweis.issuer?.id, schritt.party],
    ['kind', nachweis.kind, aktion.issues.kind],
    ['subject.id', nachweis.subject?.id, beteiligte[aktion.issues.subject]?.[0]?.id],
    ['case', nachweis.case, schritt.case],
  ];
  return erwartet.filter(([, ist, soll]) => ist !== soll).map(([feld, ist, soll]) => `${feld} ist ${ist}, erwartet ${soll}.`);
}

/** Vergleicht zwei Fassungen einer Beschreibung. $schema zählt nicht mit (Abschnitt 13). */
export const gleicheBeschreibung = (a, b) => {
  const { $schema: _a, ...x } = a;
  const { $schema: _b, ...y } = b;
  return gleich(x, y);
};
