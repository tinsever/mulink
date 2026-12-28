// Regeln der Wirtschaft (Kapitel 08), soweit sie ohne Blick in Konten und Lager zu sehen sind.
// Der Fremdstaat ist der schlampige oder betrügerische Partner. Mit der Schnittstelle aus Kapitel 10 handelt auch die geprüfte Seite.
import { schreibDatum, uuid } from '../werte.mjs';
import { alsText, dezimal, gleichViel, linearerPlan, monateSpaeter, rechneSummen, summe } from '../rechnen.mjs';
import { rufeFuer, pruefeZugang } from './anwendung.mjs';
import { behoerdeDort, gleicheAb, handle, kopf, pruefeEintrag, schickeSchritt, staatDort, vorgangVon } from './akte.mjs';
import { erwarteAlle } from './hilfe.mjs';
import { empfaengerDort } from './post.mjs';
import { eintrag } from './protokoll.mjs';
import { bietetAn } from './vorgaenge.mjs';
import { meldung } from './ereignisse.mjs';
import { schlafe } from '../umgebung.mjs';

const GUT = { unterschrieben: true };
const heute = (tage = 0) => schreibDatum(Date.now() / 1000 + tage * 86400);

const OHNE = {
  'trade.order': [
    ['bestellung.menge', 'Eine Position mit der Menge 0 ergibt invalid_data', '08, Abschnitt 3.1'],
    ['bestellung.summe', 'netTotal ist die Summe der einzeln und kaufmännisch gerundeten Zeilen, sonst invalid_data', '08, Abschnitte 2.2, 2.3 und 3.1'],
    ['bestellung.waehrung', 'Alle Preise haben dieselbe Währung, also dasselbe Kürzel und denselben Herausgeber', '08, Abschnitte 2.1 und 2.3'],
  ],
  'trade.invoice': [['rechnung.fremd', 'Eine falsche Rechnung des Partners hält den Vorgang nicht an', '08, Abschnitt 1.3']],
  'payment.transfer': [
    ['zahlung.betrag', 'Eine Überweisung über 0 ergibt invalid_data', '08, Abschnitt 5.1'],
    ['zahlung.konto', 'Ein unbekanntes Konto ergibt unknown_recipient', '08, Abschnitt 5.1'],
    ['zahlung.ohne-freigabe', 'Eine Gutschrift ohne authorize der Bank des Zahlers ergibt invalid_transition und hält den Vorgang an', '08, Abschnitte 1.3 und 5.3'],
  ],
  'payment.settlement': [['ausgleich.forderung', 'Ein Ausgleich über mehr als die Forderung ergibt conflict', '08, Abschnitt 6']],
};
const MIT = {
  'trade.order': [
    ['angebot.frist', 'Ein Angebot lässt sich am letzten Tag annehmen, danach ergibt accept invalid_transition', '08, Abschnitt 3.2'],
    ['versand.menge', 'ship: Menge 0, unbekannte Position und mehr als offen ergeben invalid_data, ein doppelter Lieferschein conflict', '08, Abschnitt 3.3'],
    ['versand.vollstaendig', 'Ohne Teillieferungen enthält die erste Lieferung alle offenen Mengen, sonst invalid_data', '08, Abschnitt 3.3, Nr. 4'],
    ['eingang.lieferschein', 'receive: Ein unbekannter Lieferschein ergibt invalid_data, ein schon bestätigter conflict', '08, Abschnitt 3.4'],
    ['eingang.menge', 'received ist nie größer als shipped, sonst invalid_data. Die Menge 0 ist erlaubt', '08, Abschnitt 3.4'],
    ['bestellung.mehrfach', 'Steht eine Position mehrmals in shipped, received oder claimed, zählt die Summe', '08, Abschnitt 3.1'],
    ['reklamation.menge', 'claimed ist höchstens so viel, wie insgesamt einging, sonst invalid_data', '08, Abschnitt 3.6'],
    ['versand.offen', 'Gefehlte und zum Ersatz zugesagte Mengen sind wieder offen, mehr nicht', '08, Abschnitt 3.5'],
    ['reklamation.letzte', 'Nur die Angaben des letzten claim zählen, auch wenn claimed dort fehlt', '08, Abschnitt 3.6; 05, Abschnitt 5'],
    ['abschluss.unbestaetigt', 'complete ergibt invalid_transition, solange ein neuer Lieferschein nicht bestätigt ist', '08, Abschnitt 3.7'],
    ['versand.fremd', 'Einen unzulässigen Versand des Verkäufers lehnt der Käufer ab und hält den Vorgang an', '08, Abschnitte 1.3 und 3.3'],
  ],
  'trade.invoice': [
    ['rechnung.summe', 'Zeilen, Steuer und Summen einer Rechnung stimmen, sonst invalid_data', '08, Abschnitte 2.3 und 4'],
    ['rechnung.waehrung', 'Alle Beträge einer Rechnung haben dieselbe Währung, sonst invalid_data', '08, Abschnitte 2.1 und 4'],
    ['rechnung.nummer', 'Eine schon vergebene Rechnungsnummer ergibt conflict, auch nach einem Storno', '08, Abschnitt 4'],
    ['rechnung.zahlung', 'Ein Zahlungseingang ist größer als 0, in der Währung der Rechnung und passt zur Aktion, sonst invalid_data', '08, Abschnitt 4.2'],
    ['rechnung.ueberweisung', 'Dieselbe Überweisung zählt nur einmal, sonst conflict mit details.field payment', '08, Abschnitt 4.2'],
    ['rechnung.gezaehlt', 'Eine Überweisung ist gezählt, wenn ein Eintrag im eigenen Protokoll den Eingang bestätigt. Meldungen und Protokolle anderer Staaten zählen nicht', '08, Abschnitt 4.2'],
  ],
  'bank.loan': [
    ['kredit.plan', 'Einen falschen Plan und einen falschen Tag bei der Auszahlung lehnt der Kunde mit invalid_data ab und hält den Vorgang an', '08, Abschnitte 1.3, 8.2 und 8.3'],
    ['kredit.aufteilung', 'Verteilt die Bank eine Zahlung falsch, übernimmt der Kunde den Eintrag trotzdem', '08, Abschnitt 8.5'],
  ],
};

const ANGEBOT = ['angebot.verkaeufer', 'Eine Preisliste mit einem anderen seller als source übergeht der Empfänger', '06, Abschnitt 3, Wer spricht; 08, Abschnitt 10.1'];
const KUERZEL = ['schnittstelle.kuerzel', 'Lehnt die geprüfte Seite ihren eigenen Schritt ab, nennt die Schnittstelle das Kürzel der Regel', '08, Abschnitte 3 und 4; 10, Abschnitte 1 und 4'];
/** Mit diesen Kürzeln ist ein Schritt endgültig abgelehnt. */
const ABGELEHNT = ['conflict', 'invalid_data', 'invalid_request', 'invalid_transition'];

/** Nur Überweisung und Ausgleich. Von Handel und Krediten ist dann auch in den übersprungenen Prüfungen keine Rede. */
export async function pruefeZahlungsverkehr(u) {
  const { bericht: b } = u;
  b.gruppe('Zahlungsverkehr');
  const w = werkzeug(u);
  for (const art of ['payment.transfer', 'payment.settlement']) {
    if (!bietetAn(u, art)) b.lasseAus(OHNE[art], `Der Staat nennt die Vorgangsart ${art} nicht.`);
    else for (const [id, titel, regel] of OHNE[art]) await b.pruefe(id, titel, regel, (p) => PRUEFUNGEN[id](p, w));
  }
}

export async function pruefeWirtschaft(u) {
  const { bericht: b } = u;
  b.gruppe('Wirtschaft');
  const arten = new Set([...Object.keys(OHNE), ...Object.keys(MIT)]);
  const inhaber = u.optionen.schnittstelle && [...arten].some((art) => bietetAn(u, art)) ? await pruefeZugang(u) : undefined;
  const w = werkzeug(u, inhaber);
  for (const art of arten) {
    const [ohne, mit] = [OHNE[art] ?? [], MIT[art] ?? []];
    if (!bietetAn(u, art)) {
      b.lasseAus([...ohne, ...mit], `Der Staat nennt die Vorgangsart ${art} nicht.`);
      continue;
    }
    for (const [id, titel, regel] of ohne) await b.pruefe(id, titel, regel, (p) => PRUEFUNGEN[id](p, w));
    if (!inhaber) b.lasseAus(mit, u.optionen.schnittstelle ? 'Ohne Zugang zur Schnittstelle geht es nicht weiter.' : 'Dafür muss die geprüfte Seite handeln. Nenne ihre Schnittstelle mit --schnittstelle.');
    else for (const [id, titel, regel] of mit) await b.pruefe(id, titel, regel, (p) => PRUEFUNGEN[id](p, w));
  }
  if (!inhaber) b.lasseAus([ANGEBOT], 'Was der Server aus einer Preisliste macht, zeigt nur seine Schnittstelle. Nenne sie mit --schnittstelle.');
  else await b.pruefe(...ANGEBOT, (p) => pruefePreisliste(p, w));
  if (w.ablehnungen.length > 0) await b.pruefe(...KUERZEL, (p) => {
    const falsch = w.ablehnungen.filter((x) => !x.passt).map((x) => `${x.was}: erwartet ${x.code}${x.feld ? ` mit details.field ${x.feld}` : ''}, erhalten ${x.beschreibung}.`);
    p.leer(falsch, `${falsch.length} von ${w.ablehnungen.length} Ablehnungen`);
  });
}

/** Zwei Verkäufer desselben Staates. Der zweite gibt sich in data als der erste aus. */
async function pruefePreisliste(p, { u, f, rufe, geld }) {
  const liste = async () => {
    const x = await rufe('wisim/offers', { parameter: { state: f.id } });
    if (x.status !== 200 || !Array.isArray(x.wert?.offers)) p.auslassen(`GET wisim/offers zeigt keine Angebote: ${x.beschreibung}.`);
    return x.wert.offers.map((o) => o.offer);
  };
  await liste();
  const sende = async (was, source, seller, offers) => {
    const event = f.unterschreibe('event', meldung(f, { topic: 'trade.offer', title: 'Preisliste der Prüfung', source: f.kurzform(source), data: { seller: { id: seller.id, name: seller.name }, offers } }));
    const x = await u.sende(f, 'event.publish', { event });
    if (x.code === 'unsupported') p.auslassen('Der Server verwendet das Thema trade.offer nicht.');
    u.erwarte(p, x, null, { ...GUT, was });
  };
  const angebot = (offer) => ({ offer, name: `Ware ${offer}`, unit: 'Stück', unitPrice: geld('2.50'), decimals: 2 });
  const [echt, falsch] = [`pruefung-${uuid()}`, `pruefung-${uuid()}`];
  await sende('richtige Preisliste', f.amt, f.amt, [angebot(echt)]);
  for (let n = 0; n < 20 && !(await liste()).includes(echt); n++) await schlafe(250);
  p.wahr((await liste()).includes(echt), 'Das Angebot aus der richtigen Preisliste steht nach 5 Sekunden nicht in GET wisim/offers.');
  await sende('Preisliste mit fremdem seller', f.person, f.amt, [angebot(falsch)]);
  await schlafe(1000);
  const danach = await liste();
  p.wahr(!danach.includes(falsch), 'Das Angebot aus der Liste mit falschem seller steht in GET wisim/offers.');
  p.wahr(danach.includes(echt), 'Die Liste mit falschem seller hat das echte Angebot verdrängt.');
  await sende('leere Preisliste', f.amt, f.amt, []);
}

/** Alles, was die Prüfungen gemeinsam brauchen. `inhaber` fehlt ohne Schnittstelle. */
function werkzeug(u, inhaber) {
  const f = u.staaten.get('fremd');
  const rufe = rufeFuer(u);
  const geld = (amount, zusatz = {}) => ({ amount, currency: 'PRF', issuer: f.id, ...zusatz });
  const dort = inhaber ? { state: u.ziel.id, ...inhaber } : behoerdeDort(u, 'trade.order') ?? staatDort(u);
  const w = { u, f, rufe, geld, dort, ablehnungen: [] };

  /** Erster Schritt des Fremdstaats. `rolle` ist seine Rolle. */
  w.oeffnet = (typ, rolle, fuer, parties, daten, titel) => f.schritt({ vorgang: uuid(), typ, aktion: 'open', rolle, fuer, title: titel, parties, daten });
  w.sende = (s) => schickeSchritt(u, f, s);
  /** Folgeschritt des Fremdstaats */
  w.schritt = async (vorgang, aktion, rolle, daten = {}) => handle(u, f, vorgang, aktion, { rolle, fuer: f.amt, daten });

  /**
   * Prüft einen Aufruf der Schnittstelle. `code` ist null, wenn er gelingen soll. Bei einer Ablehnung zählt hier nur, dass es
   * eine ist. Ob das Kürzel stimmt, sammelt `ablehnungen` für eine eigene Prüfung.
   */
  w.pruefeAufruf = (p, x, code, was, feld) => {
    const { code: ist, details } = x.wert?.error ?? {};
    // Fehlt der Anwendung eine Befugnis, ist die Prüfung offen.
    if (ist === 'not_allowed') p.auslassen(`Der Anwendung fehlt eine Befugnis: ${x.beschreibung}.`);
    const erhalten = `${x.beschreibung}${x.wert?.status === '_rejected' ? ', Zustand _rejected' : ''}`;
    p.wahr(code === null ? x.status === 201 && x.wert?.status !== '_rejected' : ABGELEHNT.includes(ist), `${was}: erwartet ${code ?? 'Status 201'}, erhalten ${erhalten}.`);
    if (code !== null) w.ablehnungen.push({ was, code, feld, beschreibung: erhalten, passt: (ist === code || (code === 'invalid_data' && ist === 'invalid_request')) && (feld === undefined || details?.field === feld) });
    return x;
  };
  w.eroeffneDort = (typ, parties, data, zusatz = {}) => rufe('cases', { daten: { type: typ, party: dort.id, parties, data, step: uuid(), ...zusatz } });
  /** Die geprüfte Seite handelt. Danach holt der Fremdstaat den neuen Eintrag, falls er noch nicht zugestellt ist. */
  w.handleDort = async (vorgang, action, data = {}) => {
    const { wert } = await rufe(`cases/${vorgang}`);
    const x = await rufe(`cases/${vorgang}/actions`, { daten: { action, data, seq: wert?.seq, party: dort.id, step: uuid() } });
    if (x.status === 201 && f.vorgaenge.get(vorgang)?.host !== f.id) await gleicheAb(u, f, vorgang);
    return x;
  };
  /** Prüft mehrere Aufrufe hintereinander. Jeder ist [Bezeichnung, Kürzel oder null, Aktion, Daten]. */
  w.folge = async (p, vorgang, aufrufe) => {
    for (const [was, code, aktion, daten] of aufrufe) w.pruefeAufruf(p, await w.handleDort(vorgang, aktion, daten), code, was);
  };
  /** Dasselbe für Schritte des Fremdstaats. Jeder ist [Bezeichnung, Kürzel oder null, Aktion, Daten]. */
  w.folgeVon = async (p, vorgang, rolle, schritte) => {
    for (const [was, code, aktion, daten] of schritte) u.erwarte(p, await w.schritt(vorgang, aktion, rolle, daten), code, { ...GUT, was });
  };

  // Bestellung: zwei Dienste, damit niemand ein Lager braucht
  const position = (name, quantity, preis) => ({ name, quantity, unit: 'Stück', service: true, category: 'services', ...(preis === undefined ? {} : { unitPrice: geld(preis) }) });
  w.position = position;
  w.bestellung = (daten) => w.oeffnet('trade.order', 'buyer', f.amt, { buyer: [f.beteiligter(f.amt)], seller: [dort] }, daten, 'Bestellung der Prüfung');
  w.positionen = [position('Prüfstunden', '10', '2.40'), position('Gutachten', '5', '3.33')];
  w.daten = { items: w.positionen, decimals: 2, netTotal: geld('40.65') };
  /** Eröffnet eine Bestellung beim geprüften Staat und liefert die Kennung. Danach ist sie bestätigt. */
  w.bestelle = async (p, zusatz = {}) => {
    const s = w.bestellung({ ...w.daten, ...zusatz });
    const x = await w.sende(s);
    u.erwarte(p, x, null, { ...GUT, was: 'Bestellung' });
    pruefeEintrag(p, x, { seq: 1, status: 'submitted' });
    const id = vorgangVon(s);
    w.pruefeAufruf(p, await w.handleDort(id, 'confirm'), null, 'confirm');
    return id;
  };

  /**
   * Schickt einen unzulässigen Eintrag des Fremdstaats als Protokollführer. Er bleibt aus dessen eigener Kopie.
   * @returns {Promise<boolean>} ob der geprüfte Staat ihn übernommen hat
   */
  w.betruege = async (p, vorgang, { aktion, rolle, daten, status, richtig, code, was }) => {
    const basis = kopf(f, vorgang);
    const baue = (d, name = aktion, zustand = status) => eintrag(f, f.schritt({ vorgang, typ: f.vorgaenge.get(vorgang).type, aktion: name, rolle, fuer: f.amt, daten: d, basis }), { seq: basis.seq + 1, prev: basis.digest, status: zustand });
    const falsch = baue(daten);
    const x = await u.sende(f, 'case.entry', { entry: falsch });
    if (x.code === null) {
      // Ohne eigene Bücher ist das erlaubt. Beide Kopien bleiben so gleich.
      f.uebernimmEintrag(falsch);
      return true;
    }
    u.erwarte(p, x, code, { ...GUT, was });
    u.erwarte(p, await u.sende(f, 'case.entry', { entry: baue(...richtig) }), 'conflict', { ...GUT, was: `${was}, richtiger Eintrag nach dem Anhalten` });
    return false;
  };
  /** Wertet mehrere Betrugsversuche aus. Übernimmt der Staat alle, führt er vielleicht keine Bücher. */
  w.betrugsfolgen = (p, uebernommen, was) => {
    const angenommen = uebernommen.filter(([, ja]) => ja).map(([name]) => name);
    if (angenommen.length === uebernommen.length) p.auslassen(`Der Server übernimmt ${was}. Erlaubt ist das nur, wenn er dafür nichts in eigenen Büchern festhält. Von außen ist das nicht zu sehen.`);
    p.leer(angenommen.map((name) => `${name}.`), 'Der Server prüft, übernimmt aber');
  };

  // Rechnung aus dem Beispiel in Abschnitt 4
  w.rechnung = (aendere) => {
    const d = {
      number: `RE-${uuid().slice(0, 13)}`, invoiceDate: heute(), decimals: 2,
      items: [
        { name: 'Bier', quantity: '500', unit: 'Kiste', unitPrice: geld('2.40'), net: geld('1200.00'), taxRate: '19' },
        { name: 'Hopfensaft', quantity: '12.5', unit: 'Liter', unitPrice: geld('3.33'), net: geld('41.63'), taxRate: '7' },
      ],
      netTotal: geld('1241.63'), taxes: [{ rate: '19', base: geld('1200.00'), amount: geld('228.00') }, { rate: '7', base: geld('41.63'), amount: geld('2.91') }], taxTotal: geld('230.91'), total: geld('1472.54'),
    };
    aendere?.(d);
    return d;
  };
  w.stelleRechnung = (daten) => w.eroeffneDort('trade.invoice', { recipient: [f.amt.adresse] }, daten);
  w.rechne = async (p, was = 'Rechnung') => w.pruefeAufruf(p, await w.stelleRechnung(w.rechnung()), null, was).wert.id;
  return w;
}

const menge = (...zeilen) => zeilen.map(([position, quantity]) => ({ position, quantity }));
const versand = (deliveryNote, ...zeilen) => ({ deliveryNote, shipped: menge(...zeilen) });
const empfang = (deliveryNote, ...zeilen) => ({ deliveryNote, received: menge(...zeilen) });
const reklamation = (...zeilen) => ({ claimReason: 'Prüfung', ...(zeilen.length > 0 ? { claimed: menge(...zeilen) } : {}) });

/** Eröffnet die Vorgänge nacheinander. Jeder Fall ist [Bezeichnung, Daten, abweichendes Kürzel]. */
const oeffneAlle = (p, { u, sende }, baue, faelle) => erwarteAlle(u, p, faelle.map(([was, daten, ...code]) => [was, () => sende(baue(daten)), ...code]), 'invalid_data', GUT);

/** Was an einer Rechnung nach Abschnitt 2.3 nicht stimmt */
function fehlerDerRechnung(d) {
  const betraege = [...d.items.flatMap((x) => [x.unitPrice, x.net]), d.netTotal, ...(d.taxes ?? []).flatMap((x) => [x.base, x.amount]), ...(d.taxTotal ? [d.taxTotal] : []), d.total];
  if (new Set(betraege.map((g) => `${g.currency}|${g.issuer}`)).size > 1) return ['verschiedene Währungen'];
  const r = rechneSummen(d.items, d.decimals ?? 2);
  const ist = (g, soll) => gleichViel(dezimal(g?.amount ?? '0'), soll);
  return [
    ['net', d.items.every((x, n) => ist(x.net, r.netto[n]))], ['netTotal', ist(d.netTotal, r.netTotal)], ['taxTotal', ist(d.taxTotal, r.taxTotal)], ['total', ist(d.total, r.total)],
    ['taxes', r.steuern.every((x) => (d.taxes ?? []).some((y) => gleichViel(dezimal(y.rate), x.rate) && ist(y.base, x.base) && ist(y.amount, x.amount)))],
  ].filter(([, gut]) => !gut).map(([feld]) => feld);
}

/** Die geprüfte Seite soll falsche Rechnungen stellen. Entscheidend ist, ob eine davon im Protokoll steht. */
async function stelleFalsche(p, w, faelle) {
  const falsch = [];
  let berichtigt = 0;
  for (const [was, aendere] of faelle) {
    const x = await w.stelleRechnung(w.rechnung(aendere));
    if (x.status !== 201) {
      w.pruefeAufruf(p, x, 'invalid_data', was);
      continue;
    }
    const { id } = x.wert;
    await gleicheAb(w.u, w.f, id);
    const akte = w.f.vorgaenge.get(id)?.stand.akte;
    p.wahr(akte !== undefined, `${was}: Status 201, aber der Empfänger bekommt keinen Eintrag.`);
    const felder = fehlerDerRechnung(akte);
    if (felder.length > 0) falsch.push(`${was}: erwartet invalid_data, eingetragen mit falschen Angaben (${felder.join(', ')}).`);
    else berichtigt++;
  }
  if (berichtigt > 0) p.hinweis(`Der Server berichtigt ${berichtigt} falsche Rechnungen still und trägt die richtigen Beträge ein, statt sie abzulehnen.`);
  p.leer(falsch, `${falsch.length} von ${faelle.length} Fällen`);
}

const PRUEFUNGEN = {
  // Bestellung: Der Fremdstaat kauft, die geprüfte Seite führt das Protokoll.

  'bestellung.menge': (p, w) => oeffneAlle(p, w, w.bestellung, [
    ['Menge 0', { items: [w.positionen[0], w.position('Nichts', '0', '1.00')], netTotal: w.geld('24.00') }],
    ['Menge 0.00 ohne Preis', { items: [w.position('Nichts', '0.00')] }],
  ]),

  'bestellung.summe': (p, w) => {
    const zeile = (menge, preis) => [w.position('Prüfstunden', menge, preis)];
    return oeffneAlle(p, w, w.bestellung, [
      ['Summe zu klein', { ...w.daten, netTotal: w.geld('40.64') }],
      ['12,5 mal 3,33 als 41,62', { items: zeile('12.5', '3.33'), netTotal: w.geld('41.62') }],
      ['12,5 mal 3,33 als 41,63 ohne decimals', { items: zeile('12.5', '3.33'), netTotal: w.geld('41.63') }, null],
      ['1 mal 1,005 als 1,00', { items: zeile('1', '1.005'), netTotal: w.geld('1.00') }],
      ['1 mal 1,005 als 1,01', { items: zeile('1', '1.005'), netTotal: w.geld('1.01') }, null],
      ['3 mal 0,5 mit decimals 0 als 1,5', { items: zeile('3', '0.5'), decimals: 0, netTotal: w.geld('1.5') }],
      ['3 mal 0,5 mit decimals 0 als 2', { items: zeile('3', '0.5'), decimals: 0, netTotal: w.geld('2') }, null],
      ['Summe, obwohl ein Preis fehlt', { items: [w.positionen[0], w.position('Gutachten', '5')], netTotal: w.geld('24.00') }],
      ['Anfrage ohne Preise', { items: [w.position('Gutachten', '5')] }, null],
    ]);
  },

  'bestellung.waehrung': (p, w) => {
    const mit = (preis, summe = w.geld('5.40')) => ({ items: [w.position('Prüfstunden', '1', '2.40'), { ...w.position('Gutachten', '1'), unitPrice: preis }], netTotal: summe });
    return oeffneAlle(p, w, w.bestellung, [
      ['zwei Kürzel', mit(w.geld('3.00', { currency: 'ANDERE' }))],
      ['gleiches Kürzel, zwei Herausgeber', mit(w.geld('3.00', { issuer: w.u.ziel.id }))],
      ['Summe in einer anderen Währung', mit(w.geld('3.00'), w.geld('5.40', { currency: 'ANDERE' }))],
      ['eine Währung', mit(w.geld('3.00')), null],
    ]);
  },

  'angebot.frist': async (p, w) => {
    const tag = heute();
    for (const [was, validUntil, code] of [['gestern abgelaufen', heute(-1), 'invalid_transition'], ['heute letzter Tag', tag, null]]) {
      const s = w.bestellung({ items: [w.position('Gutachten', '5')] });
      w.u.erwarte(p, await w.sende(s), null, { ...GUT, was: 'Anfrage' });
      const id = vorgangVon(s);
      const x = await w.handleDort(id, 'quote', { items: [w.position('Gutachten', '5', '3.33')], netTotal: w.geld('16.65'), decimals: 2, validUntil });
      if (code !== null && x.status !== 201) {
        p.hinweis(`Ein abgelaufenes Angebot macht der Server gar nicht erst: ${x.beschreibung}.`);
        continue;
      }
      w.pruefeAufruf(p, x, null, `quote, ${was}`);
      const a = await w.schritt(id, 'accept', 'buyer');
      if (heute() !== tag) p.auslassen('Während der Prüfung begann ein neuer Tag.');
      w.u.erwarte(p, a, code, { ...GUT, was });
    }
  },

  'versand.menge': async (p, w) => {
    const id = await w.bestelle(p);
    await w.folge(p, id, [
      ['Menge 0', 'invalid_data', 'ship', versand('LS-1', [1, '0'])],
      ['unbekannte Position', 'invalid_data', 'ship', versand('LS-1', [1, '1'], [9, '1'])],
      ['mehr als bestellt', 'invalid_data', 'ship', versand('LS-1', [1, '10.5'])],
      ['Teillieferung', null, 'ship', versand('LS-1', [1, '4'])],
      ['doppelter Lieferschein', 'conflict', 'ship', versand('LS-1', [1, '1'])],
      ['mehr als noch offen', 'invalid_data', 'ship', versand('LS-2', [1, '7'])],
      ['der Rest', null, 'ship', versand('LS-2', [1, '6.0'], [2, '5'])],
    ]);
  },

  'versand.vollstaendig': async (p, w) => {
    const id = await w.bestelle(p, { partialDelivery: false });
    await w.folge(p, id, [
      ['nur eine Position', 'invalid_data', 'ship', versand('LS-1', [1, '10'])],
      ['zu kleine Menge', 'invalid_data', 'ship', versand('LS-1', [1, '9'], [2, '5'])],
      ['alles', null, 'ship', versand('LS-1', [1, '10'], [2, '5'])],
    ]);
  },

  'eingang.lieferschein': async (p, w) => {
    const id = await w.bestelle(p);
    await w.folge(p, id, [['Versand', null, 'ship', versand('LS-1', [1, '4'])]]);
    await w.folgeVon(p, id, 'buyer', [
      ['unbekannter Lieferschein', 'invalid_data', 'receive', empfang('LS-9', [1, '4'])],
      ['unbekannter Lieferschein, Menge 0', 'invalid_data', 'receive', empfang('LS-9', [1, '0'])],
      ['Eingang', null, 'receive', empfang('LS-1', [1, '4'])],
      ['derselbe Lieferschein noch einmal', 'conflict', 'receive', empfang('LS-1', [1, '4'])],
    ]);
  },

  'eingang.menge': async (p, w) => {
    const id = await w.bestelle(p);
    await w.folge(p, id, [['Versand', null, 'ship', versand('LS-1', [1, '4'], [2, '3'])]]);
    await w.folgeVon(p, id, 'buyer', [
      ['mehr als versandt', 'invalid_data', 'receive', empfang('LS-1', [1, '4.5'], [2, '3'])],
      ['nicht versandte Position', 'invalid_data', 'receive', empfang('LS-1', [1, '4'], [3, '1'])],
      ['negative Menge', 'invalid_data', 'receive', empfang('LS-1', [1, '-1'])],
      ['Menge 0', null, 'receive', empfang('LS-1', [1, '4'], [2, '0'])],
    ]);
  },

  'bestellung.mehrfach': async (p, w) => {
    const id = await w.bestelle(p);
    await w.folge(p, id, [
      ['shipped 6 und 5 von 10', 'invalid_data', 'ship', versand('LS-1', [1, '6'], [1, '5'])],
      ['shipped 3 und 3', null, 'ship', versand('LS-1', [1, '3'], [1, '3'])],
    ]);
    await w.folgeVon(p, id, 'buyer', [
      ['received 4 und 3 von 6', 'invalid_data', 'receive', empfang('LS-1', [1, '4'], [1, '3'])],
      ['received 3 und 2', null, 'receive', empfang('LS-1', [1, '3'], [1, '2'])],
      ['claimed 3 und 3 von 5', 'invalid_data', 'claim', reklamation([1, '3'], [1, '3'])],
      ['claimed 3 und 2', null, 'claim', reklamation([1, '3'], [1, '2'])],
    ]);
  },

  'reklamation.menge': async (p, w) => {
    const id = await w.bestelle(p);
    await w.folge(p, id, [['Versand', null, 'ship', versand('LS-1', [1, '4'])]]);
    await w.folgeVon(p, id, 'buyer', [
      ['Eingang', null, 'receive', empfang('LS-1', [1, '3'])],
      ['mehr als eingegangen', 'invalid_data', 'claim', reklamation([1, '4'])],
      ['nichts eingegangen', 'invalid_data', 'claim', reklamation([2, '1'])],
      ['negative Menge', 'invalid_data', 'claim', reklamation([1, '-1'])],
      ['alles, was einging', null, 'claim', reklamation([1, '3'])],
    ]);
  },

  'versand.offen': async (p, w) => {
    const id = await w.bestelle(p);
    await w.folge(p, id, [['Versand', null, 'ship', versand('LS-1', [1, '10'], [2, '5'])]]);
    // Position 2 fehlt im Eingang und zählt deshalb als 0.
    await w.folgeVon(p, id, 'buyer', [['Eingang', null, 'receive', empfang('LS-1', [1, '8'])], ['Reklamation', null, 'claim', reklamation([1, '3'])]]);
    await w.folge(p, id, [
      ['Ersatz', null, 'resolve', { resolution: 'replacement' }],
      ['Position 1: mehr als 2 gefehlte und 3 zu ersetzende', 'invalid_data', 'ship', versand('LS-2', [1, '6'])],
      ['Position 2: mehr als 5 gefehlte', 'invalid_data', 'ship', versand('LS-2', [2, '6'])],
      ['genau die offene Menge', null, 'ship', versand('LS-2', [1, '5'], [2, '5'])],
    ]);
  },

  'reklamation.letzte': async (p, w) => {
    const id = await w.bestelle(p);
    await w.folge(p, id, [['Versand', null, 'ship', versand('LS-1', [1, '10'])]]);
    await w.folgeVon(p, id, 'buyer', [['Eingang', null, 'receive', empfang('LS-1', [1, '10'])], ['erste Reklamation mit Menge', null, 'claim', reklamation([1, '3'])]]);
    await w.folge(p, id, [['erste Antwort', null, 'resolve', { resolution: 'rejected' }]]);
    await w.folgeVon(p, id, 'buyer', [['zweite Reklamation ohne Menge', null, 'claim', reklamation()]]);
    const { wert } = await w.rufe(`cases/${id}`);
    p.wahr(wert?.data !== undefined, 'GET cases liefert keine Akte.');
    p.wahr((wert.data.claimed ?? []).length === 0, `Nach der zweiten Reklamation steht claimed noch in der Akte: ${JSON.stringify(wert.data.claimed)}.`);
    await w.folge(p, id, [
      ['zweite Antwort', null, 'resolve', { resolution: 'replacement' }],
      ['Ersatz, obwohl keine Menge genannt ist', 'invalid_data', 'ship', versand('LS-2', [1, '1'])],
    ]);
  },

  'abschluss.unbestaetigt': async (p, w) => {
    const id = await w.bestelle(p);
    await w.folge(p, id, [['Versand', null, 'ship', versand('LS-1', [1, '4'])], ['Abschluss durch den Verkäufer', 'invalid_transition', 'complete']]);
    await w.folgeVon(p, id, 'buyer', [
      ['Abschluss durch den Käufer', 'invalid_transition', 'complete'],
      ['Eingang', null, 'receive', empfang('LS-1', [1, '4'])],
      ['Abschluss nach dem Eingang', null, 'complete'],
    ]);
  },

  /** Hier kauft die geprüfte Seite, und der Fremdstaat führt das Protokoll. */
  'versand.fremd': async (p, w) => {
    const uebernommen = [];
    for (const [was, code, vorher, ...zeilen] of [['Menge 0', 'invalid_data', [], [1, '0']], ['unbekannte Position', 'invalid_data', [], [9, '1']], ['mehr als bestellt', 'invalid_data', [], [1, '11']], ['doppelter Lieferschein', 'conflict', [[1, '4']], [1, '1']]]) {
      const id = w.pruefeAufruf(p, await w.eroeffneDort('trade.order', { seller: [w.f.amt.adresse] }, w.daten), null, 'Bestellung der geprüften Seite').wert.id;
      p.wahr(w.f.vorgaenge.has(id), 'Die Bestellung kam beim Fremdstaat nicht an.');
      const nimmAuf = async (aktion, daten) => w.u.erwarte(p, await w.u.sende(w.f, 'case.entry', { entry: w.f.nimmSchrittAuf(w.f.schritt({ vorgang: id, typ: 'trade.order', aktion, rolle: 'seller', fuer: w.f.amt, daten, basis: kopf(w.f, id) }), w.f.id) }), null, { ...GUT, was: aktion });
      await nimmAuf('confirm', {});
      if (vorher.length > 0) await nimmAuf('ship', versand('LS-1', ...vorher));
      uebernommen.push([was, await w.betruege(p, id, { aktion: 'ship', rolle: 'seller', daten: versand('LS-1', ...zeilen), status: 'in_delivery', richtig: [versand('LS-2', [1, '1'])], code, was })]);
    }
    w.betrugsfolgen(p, uebernommen, 'jeden unzulässigen Versand');
  },

  // Rechnung

  'rechnung.fremd': async (p, w) => {
    const s = w.oeffnet('trade.invoice', 'issuer', w.f.amt, { issuer: [w.f.beteiligter(w.f.amt)], recipient: [w.dort] }, w.rechnung((d) => (d.total = w.geld('9999.99'))), 'Rechnung der Prüfung');
    const e1 = w.f.nimmSchrittAuf(s, w.f.id);
    w.u.erwarte(p, await w.u.sende(w.f, 'case.entry', { entry: e1 }), null, { ...GUT, was: 'Rechnung mit falscher Summe' });
    const storno = w.f.nimmSchrittAuf(w.f.schritt({ vorgang: vorgangVon(s), typ: 'trade.invoice', aktion: 'cancel', rolle: 'issuer', fuer: w.f.amt, daten: { reason: 'Die Summe war falsch.' }, basis: kopf(w.f, vorgangVon(s)) }), w.f.id);
    w.u.erwarte(p, await w.u.sende(w.f, 'case.entry', { entry: storno }), null, { ...GUT, was: 'Storno danach' });
  },

  'rechnung.summe': async (p, w) => {
    await stelleFalsche(p, w, [
      ['Zeile falsch gerundet, sonst stimmig', (d) => {
        d.items[1].net = w.geld('41.62');
        d.netTotal = w.geld('1241.62');
        d.taxes[1].base = w.geld('41.62');
        d.total = w.geld('1472.53');
      }],
      ['Zeile falsch gerundet, Summen richtig', (d) => (d.items[1].net = w.geld('41.62'))],
      ['netTotal falsch', (d) => (d.netTotal = w.geld('1241.62'))],
      ['Steuerbetrag falsch', (d) => (d.taxes[0].amount = w.geld('227.00'))],
      ['Bemessungsgrundlage falsch', (d) => (d.taxes[1].base = w.geld('41.00'))],
      ['taxTotal falsch', (d) => (d.taxTotal = w.geld('230.90'))],
      ['total falsch', (d) => (d.total = w.geld('1472.55'))],
      ['ein Steuersatz fehlt', (d) => {
        d.taxes.pop();
        d.taxTotal = w.geld('228.00');
        d.total = w.geld('1469.63');
      }],
    ]);
    const id = await w.rechne(p, 'Rechnung aus dem Beispiel');
    await gleicheAb(w.u, w.f, id);
    p.leer(fehlerDerRechnung(w.f.vorgaenge.get(id).stand.akte), 'In der richtigen Rechnung ist danach falsch');
  },

  'rechnung.waehrung': (p, w) => {
    const andere = { currency: 'ANDERE' };
    return stelleFalsche(p, w, [
      ['Zeile in einer anderen Währung', (d) => Object.assign(d.items[1], { unitPrice: w.geld('3.33', andere), net: w.geld('41.63', andere) })],
      ['gleiches Kürzel, anderer Herausgeber', (d) => (d.items[1].unitPrice = w.geld('3.33', { issuer: w.u.ziel.id }))],
      ['Steuer in einer anderen Währung', (d) => (d.taxes[0].amount = w.geld('228.00', andere))],
      ['total in einer anderen Währung', (d) => (d.total = w.geld('1472.54', andere))],
    ]);
  },

  'rechnung.nummer': async (p, w) => {
    const daten = w.rechnung();
    const noch = (zusatz = {}) => w.stelleRechnung({ ...w.rechnung(), number: daten.number, ...zusatz });
    const erste = w.pruefeAufruf(p, await w.stelleRechnung(daten), null, 'erste Rechnung').wert.id;
    w.pruefeAufruf(p, await noch(), 'conflict', 'dieselbe Nummer noch einmal');
    await w.folge(p, erste, [['Storno', null, 'cancel', { reason: 'Prüfung' }]]);
    w.pruefeAufruf(p, await noch(), 'conflict', 'die Nummer der stornierten Rechnung');
  },

  'rechnung.zahlung': async (p, w) => {
    const id = await w.rechne(p);
    const betrag = (amount, zusatz) => ({ receivedAmount: w.geld(amount, zusatz) });
    await w.folge(p, id, [
      ['confirmPayment über 0', 'invalid_data', 'confirmPayment', betrag('0')],
      ['confirmPartial über 0', 'invalid_data', 'confirmPartial', betrag('0.00')],
      ['confirmPayment über zu wenig', 'invalid_data', 'confirmPayment', betrag('1472.53')],
      ['confirmPartial über alles', 'invalid_data', 'confirmPartial', betrag('1472.54')],
      ['confirmPayment in einer anderen Währung', 'invalid_data', 'confirmPayment', betrag('1472.54', { currency: 'ANDERE' })],
      ['confirmPartial mit anderem Herausgeber', 'invalid_data', 'confirmPartial', betrag('10', { issuer: w.u.ziel.id })],
      ['Teilzahlung', null, 'confirmPartial', betrag('1000')],
      ['confirmPayment über weniger als den Rest', 'invalid_data', 'confirmPayment', betrag('472.53')],
      ['confirmPartial über den ganzen Rest', 'invalid_data', 'confirmPartial', betrag('472.54')],
      ['confirmPayment über den Rest', null, 'confirmPayment', betrag('472.54')],
    ]);
  },

  'rechnung.ueberweisung': async (p, w) => {
    const [erste, zweite] = [await w.rechne(p, 'erste Rechnung'), await w.rechne(p, 'zweite Rechnung')];
    const payment = uuid();
    const teil = { receivedAmount: w.geld('100'), payment };
    const x = await w.handleDort(erste, 'confirmPartial', teil);
    // Ob es die genannte Überweisung geben muss, sagt der Text nicht.
    if (x.status !== 201) p.auslassen(`Der Server nimmt eine Überweisung nicht an, die er nicht kennt: ${x.beschreibung}.`);
    for (const [was, id] of [['Überweisung noch einmal für dieselbe Rechnung', erste], ['Überweisung für eine andere Rechnung', zweite]]) w.pruefeAufruf(p, await w.handleDort(id, 'confirmPartial', teil), 'conflict', was, 'payment');
    // Auch der Fremdstaat versucht es: Er meldet die gezählte Überweisung für die andere Rechnung.
    await gleicheAb(w.u, w.f, zweite);
    const gemeldet = await w.schritt(zweite, 'reportPayment', 'recipient', { paidAmount: w.geld('100'), method: 'transfer', payment });
    w.u.erwarte(p, gemeldet, 'conflict', { ...GUT, was: 'Meldung des Empfängers' });
    p.gleich(gemeldet.fehler.details?.field, 'payment', 'Meldung des Empfängers: details.field');
    await w.folge(p, zweite, [['andere Überweisung', null, 'confirmPartial', { ...teil, payment: uuid() }]]);
  },

  /** Gezählt ist eine Überweisung erst mit der Bestätigung in einem Protokoll, das der geprüfte Staat selbst führt. */
  'rechnung.gezaehlt': async (p, w) => {
    const { u, f } = w;
    const [erste, zweite] = [await w.rechne(p, 'erste Rechnung'), await w.rechne(p, 'zweite Rechnung')];
    const betrag = { receivedAmount: w.geld('100') };
    const [gemeldete, fremde] = [uuid(), uuid()];
    for (const [was, id] of [['erste Meldung', erste], ['dieselbe Überweisung für die andere Rechnung gemeldet, noch nichts bestätigt', zweite]]) {
      await gleicheAb(u, f, id);
      u.erwarte(p, await w.schritt(id, 'reportPayment', 'recipient', { paidAmount: w.geld('100'), method: 'transfer', payment: gemeldete }), null, { ...GUT, was });
    }
    await w.folge(p, erste, [['Bestätigung ohne payment nach der Meldung', null, 'confirmPartial', betrag]]);
    w.pruefeAufruf(p, await w.handleDort(zweite, 'confirmPartial', { ...betrag, payment: gemeldete }), 'conflict', 'die so bestätigte Überweisung für die andere Rechnung', 'payment');
    // Der Fremdstaat bestätigt eine Überweisung in seinem eigenen Protokoll und will sie damit verbrauchen.
    const s = w.oeffnet('trade.invoice', 'issuer', f.amt, { issuer: [f.beteiligter(f.amt)], recipient: [w.dort] }, w.rechnung(), 'Rechnung der Prüfung');
    const eigene = (aktion, daten) => f.schritt({ vorgang: vorgangVon(s), typ: 'trade.invoice', aktion, rolle: 'issuer', fuer: f.amt, daten, basis: kopf(f, vorgangVon(s)) });
    for (const [was, baue] of [['Rechnung des Fremdstaats', () => s], ['Bestätigung des Fremdstaats', () => eigene('confirmPartial', { ...betrag, payment: fremde })]]) {
      u.erwarte(p, await u.sende(f, 'case.entry', { entry: f.nimmSchrittAuf(baue(), f.id) }), null, { ...GUT, was });
    }
    const x = await w.handleDort(zweite, 'confirmPartial', { ...betrag, payment: fremde });
    w.pruefeAufruf(p, x, null, 'Überweisung, die nur in einem fremden Protokoll bestätigt ist');
  },

  // Überweisung und Ausgleich

  'zahlung.betrag': (p, w) => oeffneAlle(p, w, ueberweisung(w), [['Betrag 0', { amount: w.geld('0') }], ['Betrag 0.00', { amount: w.geld('0.00') }]]),

  'zahlung.konto': async (p, w) => {
    const x = await w.sende(ueberweisung(w)({ amount: w.geld('1.00') }));
    w.u.erwarte(p, x, ['unknown_recipient', null], GUT);
    if (x.code === null) p.hinweis('Der Server nimmt die Überweisung an ein erfundenes Konto an. Erlaubt ist das nur, wenn die Bank kein Kontobuch führt.');
  },

  /** Der Fremdstaat führt als Bank des Empfängers das Protokoll und belastet ein Konto beim geprüften Staat. */
  'zahlung.ohne-freigabe': async (p, w) => {
    const { u, f } = w;
    const s = w.oeffnet('payment.transfer', 'payer', f.person, { payer: [f.beteiligter(f.person)], payerBank: [staatDort(u)], payee: [f.beteiligter(f.person2)], payeeBank: [f.beteiligter(f.amt)] }, { amount: w.geld('5.00'), payerAccount: 'PRUEF 1', payeeAccount: 'PRUEF 2', purpose: 'Prüfung' }, 'Überweisung der Prüfung');
    u.erwarte(p, await u.sende(f, 'case.entry', { entry: f.nimmSchrittAuf(s, f.id) }), null, { ...GUT, was: 'Auftrag' });
    const angenommen = await w.betruege(p, vorgangVon(s), { aktion: 'credit', rolle: 'payeeBank', daten: {}, status: 'completed', richtig: [{ reason: 'Prüfung' }, 'reject', 'rejected'], code: 'invalid_transition', was: 'credit ohne authorize' });
    p.wahr(!angenommen, 'Der Server übernimmt credit, obwohl die Bank des Zahlers nichts freigegeben hat.');
  },

  'ausgleich.forderung': async (p, w) => {
    const { u, f } = w;
    const x = await w.sende(w.oeffnet('payment.settlement', 'debtorBank', f.amt, { debtorBank: [f.beteiligter(f.amt)], creditorBank: [bankDort(u)] }, { amount: w.geld('1000000'), method: 'waiver' }, 'Ausgleich der Prüfung'));
    u.erwarte(p, x, ['conflict', null], GUT);
    if (x.code === null) p.hinweis('Der Server nimmt den Ausgleich einer Schuld an, die es nicht gibt. Erlaubt ist das nur, wenn die Bank kein Kontobuch führt.');
  },

  /** Der Fremdstaat ist die Bank. Er zahlt aus und nennt einen falschen Plan. */
  'kredit.plan': async (p, w) => {
    const [tag, erste] = [heute(), monateSpaeter(heute(), 1)];
    const richtig = linearerPlan({ ...KREDIT, erste });
    const cent = richtig.map((z, n) => (n === 0 ? { ...z, interest: '6.01', payment: '206.01' } : z));
    const auszahlung = (disbursedOn, plan) => ({ disbursedOn, payoutMethod: 'other', payoutNote: 'Prüfung', ...plan });
    const plan = (schedule, firstDue = erste) => auszahlung(tag, { firstDue, schedule });
    const [faellig, spaeter] = [heute(-1), heute(20)];
    // 0,11 in 7 Raten zu 0,02: Nach der sechsten Rate ist nichts mehr offen.
    const klein = { ...KREDIT, betrag: '0.11', raten: 7 };
    const kurz = linearerPlan({ ...klein, erste });
    const nullzeile = { number: 7, due: monateSpaeter(erste, 6), payment: '0.00', interest: '0.00', principal: '0.00', balance: '0.00' };
    const [weit, danach] = [heute(40), monateSpaeter(heute(40), 1)];
    const faelle = [
      ['verspätet, ohne neuen Plan', faellig, auszahlung(tag)], ['verspätet, ein Cent zu viel Zinsen', faellig, plan(cent)],
      ['verspätet, erste Rate einen Tag zu früh', faellig, plan(linearerPlan({ ...KREDIT, erste: heute(20) }), heute(20))], ['rechtzeitig, trotzdem mit Plan', spaeter, plan(richtig)],
      ['verspätet, am Ende eine Zeile mit lauter Nullen', faellig, plan([...kurz, nullzeile]), false, klein],
      ['Auszahlung erst übermorgen', spaeter, auszahlung(heute(2))], ['Auszahlung in 40 Tagen mit passendem Plan', spaeter, auszahlung(weit, { firstDue: danach, schedule: linearerPlan({ ...KREDIT, erste: danach }) })],
      ['verspätet, richtiger Plan', faellig, plan(richtig), true], ['verspätet, Schuld durch Runden früher getilgt', faellig, plan(kurz), true, klein],
      ['rechtzeitig, ohne Plan', spaeter, auszahlung(tag), true], ['Auszahlung morgen', spaeter, auszahlung(heute(1)), true],
    ];
    const uebernommen = [];
    for (const [was, firstDue, daten, gut, angebot = KREDIT] of faelle) {
      const { id, nimmAuf } = await kreditvertrag(p, w, angebot, firstDue);
      if (gut) await nimmAuf('disburse', daten, was);
      else uebernommen.push([was, await w.betruege(p, id, { aktion: 'disburse', rolle: 'bank', daten, status: 'active', richtig: [firstDue === faellig ? plan(angebot === klein ? kurz : richtig) : auszahlung(tag)], code: 'invalid_data', was })]);
    }
    if (heute() !== tag) p.auslassen('Während der Prüfung begann ein neuer Tag.');
    w.betrugsfolgen(p, uebernommen, 'jeden falschen Plan');
  },

  /** Von 100 entfallen auf die erste Rate 6,00 Zinsen. Die Bank rechnet erst falsch auf und nennt dann eine falsche Restschuld. */
  'kredit.aufteilung': async (p, w) => {
    const { nimmAuf } = await kreditvertrag(p, w, KREDIT, heute(20));
    await nimmAuf('disburse', { disbursedOn: heute(), payoutMethod: 'other', payoutNote: 'Prüfung' }, 'Auszahlung');
    const zahlung = (interestPart, principalPart, rest) => ({ received: w.geld('100.00'), receivedOn: heute(), feePart: '0.00', interestPart, principalPart, outstanding: w.geld(rest) });
    await nimmAuf('recordPayment', zahlung('0.00', '100.00', '1100.00'), 'Zahlung ohne die fälligen Zinsen');
    await nimmAuf('recordPayment', zahlung('6.00', '94.00', '1200.00'), 'Zahlung mit falscher Restschuld');
  },
};

const KREDIT = { betrag: '1200.00', satz: '6', raten: 6, stellen: 2 };

/** Die geprüfte Seite beantragt beim Fremdstaat einen Kredit und nimmt dessen Angebot an. */
async function kreditvertrag(p, w, angebot, firstDue) {
  const { u, f } = w;
  const antrag = await w.eroeffneDort('bank.loan', { bank: [f.amt.adresse] }, { amount: w.geld(angebot.betrag), purpose: 'Prüfung' });
  const id = w.pruefeAufruf(p, antrag, null, 'Kreditantrag der geprüften Seite').wert.id;
  p.wahr(f.vorgaenge.has(id), 'Der Kreditantrag kam beim Fremdstaat nicht an.');
  const nimmAuf = async (aktion, daten, was = aktion) => u.erwarte(p, await u.sende(f, 'case.entry', { entry: f.nimmSchrittAuf(f.schritt({ vorgang: id, typ: 'bank.loan', aktion, rolle: 'bank', fuer: f.amt, daten, basis: kopf(f, id) }), f.id) }), null, { ...GUT, was });
  const schedule = linearerPlan({ ...angebot, erste: firstDue });
  await nimmAuf('offer', {
    principal: w.geld(angebot.betrag), decimals: angebot.stellen, annualRate: angebot.satz, installments: angebot.raten, interval: 'month', repayment: 'linear', firstDue, extraEffect: 'shorter',
    schedule, totalInterest: w.geld(alsText(summe(schedule.map((z) => dezimal(z.interest))))),
  }, 'Angebot');
  w.pruefeAufruf(p, await w.handleDort(id, 'accept'), null, 'Annahme durch die geprüfte Seite');
  return { id, nimmAuf };
}

/** Die Bank aus --bank, sonst eine aus den Leistungen des geprüften Staates, sonst der Staat selbst. Der führt vielleicht kein Kontobuch. */
function bankDort(u) {
  const bank = u.genannte.bank?.teilnehmer ?? (u.leistungen ?? []).find((l) => ['bank.account', 'bank.loan', 'payment.transfer'].includes(l.type))?.institution;
  return bank ? { state: u.ziel.id, id: bank.id, name: bank.name, address: bank.address, kind: bank.kind } : staatDort(u);
}

/** Überweisung an ein erfundenes Konto beim geprüften Staat, der als Bank des Empfängers das Protokoll führt */
const ueberweisung = ({ u, f, oeffnet }) => (daten) => oeffnet('payment.transfer', 'payer', f.person, {
  payer: [f.beteiligter(f.person)], payerBank: [f.beteiligter(f.amt)], payee: [{ state: u.ziel.id, ...empfaengerDort(u) }], payeeBank: [bankDort(u)],
}, { payerAccount: 'PRUEF 1', payeeAccount: `PRUEF ${uuid().slice(0, 8)}`, purpose: 'Prüfung', ...daten }, 'Überweisung der Prüfung');
