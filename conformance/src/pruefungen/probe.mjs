// Eigene Vorgangsarten des Prüfprogramms. Mit ihnen lässt sich über cases.generic die ganze Auswertung prüfen.
import { pruefsumme } from '../werte.mjs';

/** Verfahren mit gemeinsamer Zustimmung, Prüfsummen, Verfall, Nachweis und Frist. Das Protokoll führt der geprüfte Staat. */
export const PROBE = {
  type: 'pruefung.example:verfahren', version: 1, title: 'Prüfverfahren', description: 'Ein Prüfprogramm testet damit die Auswertung von Vorgängen.', category: 'test', subject: 'betreff',
  roles: {
    antragsteller: { title: 'Antragsteller', kinds: ['person'] },
    amt: { title: 'Amt' },
    zeuge: { title: 'Zeuge', kinds: ['person'], optional: true, many: true },
  },
  opener: 'antragsteller', host: 'amt',
  states: {
    offen: { title: 'Offen', tone: 'info' }, vereinbart: { title: 'Vereinbart', tone: 'success' }, erledigt: { title: 'Erledigt', final: true },
    befristet: { title: 'Befristet', tone: 'warning', deadline: { field: 'bis', action: 'ablauf' } }, abgelaufen: { title: 'Abgelaufen', final: true },
  },
  actions: {
    open: {
      title: 'Verfahren eröffnen', to: 'offen',
      fields: [{ name: 'betreff', type: 'text', title: 'Betreff', required: true, max: 200 }, { name: 'text', type: 'longtext', title: 'Text' }, { name: 'anlagen', type: 'files', title: 'Anlagen' }],
    },
    aendern: {
      title: 'Text ändern', by: ['antragsteller', 'zeuge'], from: ['offen', 'vereinbart'], to: 'offen', resets: ['zustimmen'], clears: ['bemerkung'],
      fields: [{ name: 'text', type: 'longtext', title: 'Text', required: true }, { name: 'bemerkung', type: 'text', title: 'Bemerkung' }, { name: 'anlagen', type: 'files', title: 'Anlagen' }],
    },
    bemerken: { title: 'Bemerkung schreiben', by: ['antragsteller', 'zeuge'], from: ['offen', 'vereinbart'], concurrent: true, fields: [{ name: 'bemerkung', type: 'text', title: 'Bemerkung', required: true }] },
    zustimmen: { title: 'Zustimmen', by: ['antragsteller', 'zeuge'], from: ['offen'], to: 'vereinbart', when: 'all', pins: ['betreff', 'text', 'bemerkung'], style: 'primary' },
    ausstellen: {
      title: 'Zeugnis ausstellen', by: ['antragsteller'], from: ['vereinbart'], to: 'erledigt',
      fields: [{ name: 'beginn', type: 'date', title: 'Beginn' }], issues: { kind: 'certificate', title: 'Zeugnis', subject: 'antragsteller', validFrom: 'beginn', claims: ['betreff'] },
    },
    befristen: { title: 'Frist setzen', by: ['antragsteller'], from: ['offen'], to: 'befristet', fields: [{ name: 'bis', type: 'datetime', title: 'Bis', required: true }] },
    ablauf: { title: 'Frist abgelaufen', by: ['amt'], from: ['befristet'], to: 'abgelaufen', internal: true },
    entscheiden: { title: 'Entscheiden', by: ['amt'], from: ['offen', 'vereinbart'], to: 'erledigt', style: 'primary' },
  },
};

const MN = 'mn_kkvaddcmckutgw5wcq6x64vd563dljq7';
const DATEI = { name: 'a.txt', mediaType: 'text/plain', size: 1, digest: pruefsumme('a'), content: 'YQ==' };

/** Zusätzlich zu den Werten aus examples/werte.json: [Feld, gültige Werte, ungültige Werte] */
const WERTE = [
  [{ type: 'text' }, ['x'.repeat(250), '🙂'.repeat(250)], ['x'.repeat(251), true]],
  [{ type: 'longtext', max: 10 }, ['Zeile\nzwei'], ['x'.repeat(11), ['a']]],
  [{ type: 'integer' }, [-9007199254740991, 0], ['5', true]],
  [{ type: 'integer', max: 10 }, [10, -10], [11]],
  [{ type: 'decimal', min: '0.5' }, ['0.5', '0.50000000', '7'], ['0.49999999', '-1', 5]],
  [{ type: 'decimal', min: 0 }, ['0', '-0'], ['-0.00000001', '1.123456789', '1\n', ' 1', '1234567890123456']],
  [{ type: 'boolean' }, [true, false], ['true', 1]],
  [{ type: 'date' }, ['2027-12-31'], ['2027-13-01', '2027-12-31\n', '31.12.2027', '2027-12-31T00:00:00Z']],
  [{ type: 'datetime' }, ['2027-01-15T10:00:00Z', '2027-01-15T10:00:00.5+02:00'], ['2027-01-15', '2027-01-15T10:00:00', '2027-01-15T10:00:60Z', '2027-02-29T10:00:00Z', '2027-01-15 10:00:00Z', '2027-01-15T25:00:00Z', '2027-01-15T10:00:00Z\n']],
  [{ type: 'money' }, [{ amount: '0', currency: 'A1', issuer: MN }], [{ amount: '1.00000', currency: 'NAV', issuer: MN }, { amount: 1, currency: 'NAV', issuer: MN }, { amount: '1', currency: 'NAV' }, { amount: '01', currency: 'NAV', issuer: MN }, '1 NAV']],
  [{ type: 'entity' }, [{ id: `${MN}.k3v7q2m5x8c4b9da`, name: 'Clara Degen' }, { id: `${MN}.k3v7q2m5x8c4b9da`, name: 'Clara Degen', address: 'keine Adresse' }], [{ id: MN, name: 'Clara Degen' }, { id: `${MN}.k3v7q2m5x8c4b9da` }, `${MN}.k3v7q2m5x8c4b9da`]],
  [{ type: 'reference' }, ['9516014f-6aa8-870b-aa96-6a36d922e127'], ['9516014F-6AA8-870B-AA96-6A36D922E127', '9516014f-6aa8-970b-aa96-6a36d922e127', '17']],
  [{ type: 'files' }, [[DATEI]], [[{ ...DATEI, digest: '0'.repeat(64) }], [{ ...DATEI, name: 'a/b.txt' }], [{ name: 'fehlt.txt', digest: '1'.repeat(64) }], Array(21).fill(DATEI), DATEI]],
  [{ type: 'list', max: 2, fields: [{ name: 'ware', type: 'text', title: 'Ware', required: true, max: 5 }, { name: 'preis', type: 'decimal', title: 'Preis', min: 0 }] },
    [[{ ware: 'Brot', preis: '1.20' }, { ware: 'Salz' }], [{ ware: 'Brot', unbekannt: 5 }]], [[{ preis: '1' }], [{ ware: 'Brot', preis: '-1' }], [{ ware: 'a' }, { ware: 'b' }, { ware: 'c' }], [{ ware: 'zu lang' }], ['Brot'], { ware: 'Brot' }]],
  // Fehlende Werte: null, leerer Text und leere Liste (05, Abschnitt 5)
  [{ type: 'text', required: true }, ['x'], [null, '', undefined]], [{ type: 'files', required: true }, [[DATEI]], [[]]], [{ type: 'integer', required: true }, [0], [null]], [{ type: 'boolean', required: true }, [false], []],
  [{ type: 'text' }, [null, ''], []], [{ type: 'files' }, [[]], []],
];

/**
 * Vorgangsart mit einem Feld je Prüfwert-Gruppe und die Liste aller Prüfwerte.
 * @returns {{ art: object, werte: { feld: object, wert: any, gueltig: boolean }[] }}
 */
export function feldprobe(spez) {
  const gruppen = new Map();
  const merke = (feld, wert, gueltig) => {
    const { name: _n, title: _t, ...rest } = feld;
    const schluessel = JSON.stringify(rest);
    if (!gruppen.has(schluessel)) gruppen.set(schluessel, { feld: { name: `feld${gruppen.size + 1}`, title: `Feld ${gruppen.size + 1}`, ...rest }, werte: [] });
    gruppen.get(schluessel).werte.push([wert, gueltig]);
  };
  for (const { field, value, valid } of spez.beispiel('werte').fields) merke(field, value, valid);
  for (const [feld, gute, schlechte] of WERTE) {
    gute.forEach((w) => merke(feld, w, true));
    schlechte.forEach((w) => merke(feld, w, false));
  }
  const felder = [...gruppen.values()];
  const aktion = (g) => ({ title: `Prüfwert ${g.feld.title}`, by: ['antragsteller'], from: ['offen'], concurrent: true, fields: [g.feld] });
  return {
    art: {
      type: 'pruefung.example:felder', version: 1, title: 'Prüfwerte', category: 'test', opener: 'antragsteller', host: 'amt',
      roles: { antragsteller: { title: 'Antragsteller' }, amt: { title: 'Amt' } }, states: { offen: { title: 'Offen' }, zu: { title: 'Geschlossen', final: true } },
      actions: { open: { title: 'Eröffnen', to: 'offen' }, ...Object.fromEntries(felder.map((g) => [g.feld.name, aktion(g)])), schliessen: { title: 'Schließen', by: ['antragsteller', 'amt'], from: ['offen'], to: 'zu' } },
    },
    werte: felder.flatMap((g) => g.werte.map(([wert, gueltig]) => ({ feld: g.feld, wert, gueltig }))),
  };
}

/** Ungültige Beschreibungen (05, Abschnitt 2.6): [Bezeichnung, Änderung an einer Kopie von PROBE] */
export const UNGUELTIG = [
  ['opener ist keine Rolle', (d) => (d.opener = 'niemand')],
  ['host ist keine Rolle', (d) => (d.host = 'niemand')],
  ['by nennt eine unbekannte Rolle', (d) => d.actions.bemerken.by.push('niemand')],
  ['from nennt einen unbekannten Zustand', (d) => d.actions.bemerken.from.push('nirgends')],
  ['to nennt einen unbekannten Zustand', (d) => (d.actions.entscheiden.to = 'nirgends')],
  ['resets nennt eine unbekannte Aktion', (d) => d.actions.aendern.resets.push('nichts')],
  ['issues.subject ist keine Rolle', (d) => (d.actions.ausstellen.issues.subject = 'niemand')],
  ['deadline.action ist keine Aktion', (d) => (d.states.befristet.deadline.action = 'nichts')],
  ['ein Feldname mit zwei Typen', (d) => (d.actions.aendern.fields[0].type = 'text')],
  ['subject nennt ein unbekanntes Feld', (d) => (d.subject = 'nichts')],
  ['pins nennt ein unbekanntes Feld', (d) => d.actions.zustimmen.pins.push('nichts')],
  ['clears nennt ein unbekanntes Feld', (d) => d.actions.aendern.clears.push('nichts')],
  ['pins nennt ein Feld vom Typ files', (d) => d.actions.zustimmen.pins.push('anlagen')],
  ['deadline.field ist ein Text', (d) => (d.states.befristet.deadline.field = 'betreff')],
  ['issues.validFrom ist kein Datum', (d) => (d.actions.ausstellen.issues.validFrom = 'betreff')],
  ['issues.claims nennt ein unbekanntes Feld', (d) => d.actions.ausstellen.issues.claims.push('nichts')],
  ['unbekannter Feldtyp', (d) => (d.actions.bemerken.fields[0].type = 'farbe')],
  ['max passt nicht zum Typ', (d) => (d.actions.open.fields[0].max = '200')],
  ['choice ohne options', (d) => d.actions.open.fields.push({ name: 'wahl', type: 'choice', title: 'Wahl' })],
  ['Liste in einer Liste', (d) => d.actions.open.fields.push({ name: 'liste', type: 'list', title: 'Liste', fields: [{ name: 'innen', type: 'list', title: 'Innen', fields: [{ name: 'x', type: 'text', title: 'X' }] }] })],
  ['open ohne to', (d) => delete d.actions.open.to],
  ['Aktion ohne from', (d) => delete d.actions.bemerken.from],
  ['Aktion ohne by', (d) => delete d.actions.bemerken.by],
  ['ohne open', (d) => delete d.actions.open],
  ['Zustand ohne title', (d) => delete d.states.offen.title],
  ['Name einer Rolle in falscher Form', (d) => (d.roles['Amt 2'] = { title: 'Amt 2', optional: true })],
  ['ein Wahrheitswert als Text', (d) => (d.actions.bemerken.concurrent = 'true')],
  ['unbekannter tone', (d) => (d.states.offen.tone = 'bunt')],
  ['unbekannter style', (d) => (d.actions.zustimmen.style = 'riesig')],
  ['description mit 3001 Zeichen', (d) => (d.description = 'x'.repeat(3001))],
  ['help mit 501 Zeichen', (d) => (d.actions.open.fields[0].help = 'x'.repeat(501))],
  ['scope mit 101 Zeichen', (d) => (d.actions.entscheiden.scope = 'x'.repeat(101))],
  ['category mit 61 Zeichen', (d) => (d.category = 'x'.repeat(61))],
  ['kinds ist leer', (d) => (d.roles.zeuge.kinds = [])],
  ['default ist eine Liste', (d) => (d.actions.open.fields[0].default = ['x'])],
  ['61 Felder in einer Aktion', (d) => (d.actions.open.fields = Array.from({ length: 61 }, (_, n) => ({ name: n === 0 ? 'betreff' : `f${n}`, type: 'text', title: 'Feld' })))],
];
