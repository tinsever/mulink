// Kapitel 05, Abschnitte 2 und 5: Beschreibungen prüfen und Schritte auswerten.
// Alles hier ist reine Rechnung ohne Uhr, Datenbank und Netz. Nur so kommen alle Staaten zum selben Ergebnis.
import { Fehler } from './fehler.mjs';
import { ausBase64, feld, istDatum, istObjekt, laenge, ohne, sha256, STAAT, TEILE, TEILNEHMER, umfang, UUID, zeit } from './werte.mjs';

const ungueltig = (name, text) => new Fehler('invalid_data', `${name}: ${text}`, { details: { field: name } });

// ---- Felder ----

const DEZIMAL = /^-?(0|[1-9][0-9]{0,14})(\.[0-9]{1,8})?$/;
const BETRAG = /^(0|[1-9][0-9]{0,14})(\.[0-9]{1,4})?$/;

/** Eine Dezimalzahl als ganze Zahl mit 8 Nachkommastellen, damit der Vergleich exakt ist. */
export function dezimal(text) {
  const [ganz, rest = ''] = String(text).replace('-', '').split('.');
  const wert = BigInt(ganz + rest.padEnd(8, '0'));
  return String(text).startsWith('-') ? -wert : wert;
}

export const fehlt = (wert) => wert === undefined || wert === null || wert === '' || (Array.isArray(wert) && wert.length === 0);

const text = (wert, grenze) => typeof wert === 'string' && laenge(wert) <= grenze;

function istDatei(d) {
  if (!istObjekt(d) || !text(d.name, 200) || !/^[^/\\\x00-\x1f]+$/.test(d.name) || !/^[0-9a-f]{64}$/.test(d.digest)) return false;
  if (d.content === undefined) return true; // Ob die Datei schon bekannt ist, prüft felderPruefen.
  const inhalt = ausBase64(d.content);
  return inhalt !== null && sha256(inhalt) === d.digest;
}

const PRUEFUNG = {
  text: (w, f) => text(w, f.max ?? 250),
  longtext: (w, f) => text(w, f.max ?? 200000),
  integer: (w, f) => Number.isSafeInteger(w) && w >= (f.min ?? -Infinity) && w <= (f.max ?? Infinity),
  decimal: (w, f) =>
    typeof w === 'string' && DEZIMAL.test(w) &&
    (f.min === undefined || dezimal(w) >= dezimal(f.min)) && (f.max === undefined || dezimal(w) <= dezimal(f.max)),
  boolean: (w) => typeof w === 'boolean',
  date: istDatum,
  datetime: (w) => zeit(w) !== null,
  choice: (w, f) => f.options.some((o) => o.value === w),
  money: (w) => istObjekt(w) && BETRAG.test(w.amount) && typeof w.amount === 'string' && /^[A-Z][A-Z0-9]{1,7}$/.test(w.currency) && STAAT.test(w.issuer),
  entity: (w) => istObjekt(w) && TEILNEHMER.test(w.id) && text(w.name, 120) && w.name !== '',
  reference: (w) => typeof w === 'string' && UUID.test(w),
  files: (w) => Array.isArray(w) && w.length <= 20 && w.every(istDatei),
};

/**
 * Prüft die Felder eines Schritts und liefert nur die bekannten, vorhandenen.
 * `dateien` nennt die Prüfsummen der Dateien, deren Inhalt schon in einem früheren Eintrag steht.
 */
export function felderPruefen(felder, daten, dateien = [], vor = '') {
  const ergebnis = {};
  for (const f of felder ?? []) {
    const wert = feld(daten, f.name);
    const name = vor + f.name;
    if (fehlt(wert)) {
      if (f.required) throw ungueltig(name, 'Das Pflichtfeld fehlt.');
    } else if (f.type === 'list') {
      if (!Array.isArray(wert) || wert.length > (f.max ?? 200)) throw ungueltig(name, 'Erwartet wird eine Liste in den erlaubten Grenzen.');
      ergebnis[f.name] = wert.map((zeile, i) => {
        if (!istObjekt(zeile)) throw ungueltig(`${name}.${i}`, 'Erwartet wird ein Objekt.');
        return felderPruefen(f.fields, zeile, dateien, `${name}.${i}.`);
      });
    } else {
      if (!PRUEFUNG[f.type](wert, f)) throw ungueltig(name, 'Der Wert passt nicht zum Feld.');
      if (f.type === 'files' && !wert.every((d) => d.content !== undefined || dateien.includes(d.digest))) throw ungueltig(name, 'Einer Datei fehlt der Inhalt.');
      ergebnis[f.name] = wert;
    }
  }
  return ergebnis;
}

/** Prüfsummen aller Dateien, die mit Inhalt in geprüften Feldern stehen. */
const dateienMitInhalt = (felder, werte) => (felder ?? []).flatMap((f) => {
  const wert = feld(werte, f.name) ?? [];
  if (f.type === 'list') return wert.flatMap((zeile) => dateienMitInhalt(f.fields, zeile));
  return f.type === 'files' ? wert.filter((d) => d.content !== undefined).map((d) => d.digest) : [];
});

// ---- Beschreibungen ----

const ZEICHENKETTEN = ['text', 'longtext', 'decimal', 'date', 'datetime', 'choice', 'reference'];

/** Ein Schlüssel mit dem Wert null gilt in einer Beschreibung als nicht vorhanden. */
const ohneNull = (wert) => {
  if (Array.isArray(wert)) return wert.map(ohneNull);
  return istObjekt(wert) ? Object.fromEntries(Object.entries(wert).filter(([, w]) => w !== null).map(([k, w]) => [k, ohneNull(w)])) : wert;
};

/** Prüft eine Beschreibung nach Abschnitt 2.6. Liefert die Fassung, mit der gerechnet wird. */
export function beschreibungPruefen(beschreibung, schemas) {
  const art = ohneNull(beschreibung);
  const pruefe = (bedingung, name, grund) => {
    if (!bedingung) throw ungueltig('definition.' + name, grund);
  };
  if (byte(ohne(art, '$schema')) > 100000) throw new Fehler('too_large', 'Die Beschreibung der Vorgangsart ist zu groß.');
  const verstoss = schemas.fehler('case-type', art);
  if (verstoss) throw ungueltig('definition.' + verstoss.feld, 'Das Feld ' + verstoss.text + '.');

  const typen = new Map();
  for (const [name, aktion] of Object.entries(art.actions)) {
    for (const f of aktion.fields ?? []) {
      pruefe(!typen.has(f.name) || typen.get(f.name) === f.type, name, `Das Feld ${f.name} hat verschiedene Typen.`);
      typen.set(f.name, f.type);
    }
  }
  const rolle = (r) => Object.hasOwn(art.roles, r);
  const zustand = (z) => Object.hasOwn(art.states, z);
  const aktion = (a) => Object.hasOwn(art.actions, a);
  const vom = (f, ...erlaubt) => typen.has(f) && (!erlaubt.length || erlaubt.includes(typen.get(f)));

  pruefe(rolle(art.opener), 'opener', 'Diese Rolle gibt es nicht.');
  pruefe(art.host === 'opener' || rolle(art.host), 'host', 'Diese Rolle gibt es nicht.');
  pruefe(art.subject === undefined || vom(art.subject), 'subject', 'Dieses Feld gibt es nicht.');
  for (const [name, z] of Object.entries(art.states)) {
    if (!z.deadline) continue;
    pruefe(vom(z.deadline.field, 'date', 'datetime') && aktion(z.deadline.action), 'states.' + name, 'Die Frist nennt Unbekanntes.');
  }
  for (const [name, a] of Object.entries(art.actions)) {
    const ort = 'actions.' + name;
    pruefe(name === 'open' ? a.to : a.by && a.from, ort, name === 'open' ? 'Es fehlt to.' : 'Es fehlen by oder from.');
    pruefe((a.by ?? []).every(rolle), ort, 'by nennt eine unbekannte Rolle.');
    pruefe([...(a.from ?? []), ...(a.to ? [a.to] : [])].every(zustand), ort, 'from oder to nennt einen unbekannten Zustand.');
    pruefe((a.resets ?? []).every(aktion), ort, 'resets nennt eine unbekannte Aktion.');
    pruefe((a.pins ?? []).every((f) => vom(f, ...ZEICHENKETTEN)), ort, 'pins nennt ein ungeeignetes Feld.');
    pruefe((a.clears ?? []).every((f) => vom(f)), ort, 'clears nennt ein unbekanntes Feld.');
    if (a.issues) {
      const { subject, validFrom, validUntil, claims } = a.issues;
      pruefe(rolle(subject), ort, 'issues.subject nennt eine unbekannte Rolle.');
      pruefe([validFrom, validUntil].every((f) => f === undefined || vom(f, 'date')), ort, 'issues braucht Felder vom Typ date.');
      pruefe((claims ?? []).every((f) => vom(f)), ort, 'issues.claims nennt ein unbekanntes Feld.');
    }
  }
  return art;
}

// ---- Auswertung ----

export const ANFANG = { zustand: null, beteiligte: {}, nr: 0, kopf: null, akte: {}, zustimmungen: {}, dateien: [] };

/** Prüfsummen der Felder, die eine Aktion mit `pins` bestätigt. */
export const bestaetigungen = (aktion, akte) =>
  Object.fromEntries((aktion.pins ?? []).map((name) => [name, sha256(feld(akte, name) ?? '')]));

export function protokollfuehrer(art, schritt) {
  if (art.host === 'opener') return schritt.author;
  return feld(schritt.parties, art.host)?.[0]?.state;
}

/** Wertet einen Schritt nach Abschnitt 5 aus und liefert den neuen Stand. Nummer und Kopf setzt der Aufrufer. */
export function auswerten(art, stand, schritt) {
  const eroeffnung = schritt.action === 'open';
  const aktion = feld(art.actions, schritt.action);
  if (!aktion) throw new Fehler('invalid_transition', 'Diese Aktion gibt es nicht.'); // 1
  const beteiligte = eroeffnung ? schritt.parties : stand.beteiligte;
  if (eroeffnung) beteiligtePruefen(art, beteiligte); // 2

  if (eroeffnung ? schritt.role !== art.opener : !aktion.by.includes(schritt.role)) { // 3
    throw new Fehler('not_allowed', 'Diese Rolle darf die Aktion nicht ausführen.');
  }
  if (!(feld(beteiligte, schritt.role) ?? []).some((b) => b.id === schritt.party && b.state === schritt.author)) { // 4
    throw new Fehler('not_allowed', 'Der Handelnde ist in dieser Rolle nicht beteiligt.');
  }
  if (!eroeffnung && !aktion.concurrent && !aufKopf(stand, schritt)) { // 5
    throw new Fehler('conflict', 'Der Schritt bezieht sich nicht auf den letzten Eintrag.');
  }
  if (!eroeffnung && !aktion.from.includes(stand.zustand)) { // 6
    throw new Fehler('invalid_transition', 'Diese Aktion ist beim jetzigen Zustand nicht möglich.');
  }
  const werte = felderPruefen(aktion.fields, schritt.data, stand.dateien); // 7
  for (const [name, summe] of Object.entries(bestaetigungen(aktion, stand.akte))) { // 8
    if (feld(schritt.pins, name) !== summe) throw new Fehler('conflict', `Bestätigt wurde eine andere Fassung von ${name}.`);
  }

  const neu = structuredClone({ ...stand, beteiligte });
  for (const name of aktion.resets ?? []) delete neu.zustimmungen[name]; // 9
  if (aktion.when === 'all') { // 10
    const bisher = neu.zustimmungen[schritt.action] ?? [];
    if (bisher.includes(schritt.party)) throw new Fehler('invalid_transition', 'Dieser Beteiligte hat schon zugestimmt.');
    neu.zustimmungen[schritt.action] = [...bisher, schritt.party];
    const alle = aktion.by.flatMap((rolle) => feld(beteiligte, rolle) ?? []);
    if (alle.every((b) => neu.zustimmungen[schritt.action].includes(b.id))) neu.zustand = aktion.to ?? neu.zustand;
  } else {
    neu.zustand = aktion.to ?? neu.zustand; // 11
  }
  for (const name of aktion.clears ?? []) delete neu.akte[name]; // 12
  Object.assign(neu.akte, werte);
  neu.dateien = [...new Set([...(neu.dateien ?? []), ...dateienMitInhalt(aktion.fields, werte)])];
  return neu;
}

const byte = (wert, ersetzen) => Buffer.byteLength(JSON.stringify(wert, ersetzen));

/**
 * Passt die Akte in ihre Grenzen? Der Inhalt von Dateien zählt nicht mit. Der Protokollführer hält die Grenze genau ein,
 * Beteiligte geben mit `spielraum` 1.5 nach, denn nicht jede Umsetzung zählt auf das Byte gleich.
 */
export function aktePasst(akte, spielraum = 1) {
  const ohneInhalt = (name, wert) => (istObjekt(wert) && Object.hasOwn(wert, 'digest') ? ohne(wert, 'content') : wert);
  return byte(akte, ohneInhalt) <= 4194304 * spielraum && umfang(akte).teile <= TEILE * spielraum;
}

export const aufKopf = (stand, schritt) => schritt.base?.seq === stand.nr && schritt.base?.digest === stand.kopf;

function beteiligtePruefen(art, beteiligte) {
  const pruefe = (bedingung, rolle, grund) => {
    if (!bedingung) throw ungueltig('parties.' + rolle, grund);
  };
  for (const rolle of Object.keys(beteiligte)) pruefe(Object.hasOwn(art.roles, rolle), rolle, 'Diese Rolle gibt es nicht.');
  for (const [name, rolle] of Object.entries(art.roles)) {
    const liste = feld(beteiligte, name) ?? [];
    pruefe(liste.length > 0 || rolle.optional, name, 'Diese Rolle ist nicht besetzt.');
    pruefe(liste.length <= 1 || rolle.many, name, 'Nur ein Beteiligter ist erlaubt.');
    pruefe(liste.length >= (rolle.min ?? 0), name, 'Es sind zu wenige Beteiligte.');
    pruefe(!rolle.kinds || liste.every((b) => rolle.kinds.includes(b.kind)), name, 'Diese Art von Teilnehmer ist nicht erlaubt.');
    pruefe(new Set(liste.map((b) => b.id)).size === liste.length, name, 'Ein Beteiligter steht doppelt darin.');
  }
}

export const staatenIn = (beteiligte) => [...new Set(Object.values(beteiligte).flat().map((b) => b.state))];
