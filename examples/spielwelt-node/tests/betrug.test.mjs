// Kapitel 08, Abschnitt 1.3: Jeder prüft für seine eigenen Bücher. Hier führt der Partner das Protokoll und betrügt.
// Er unterschreibt Einträge, die sein eigenes Programm nie zulassen würde.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { auswerten } from '../lib/auswertung.mjs';
import { lesen, TYP } from '../lib/jws.mjs';
import { spaeter, tilgungsplan } from '../lib/kredit.mjs';
import { zeit, zeittext } from '../lib/werte.mjs';
import { ausgang, einwurf, paar, ruhe, schrittVon, verbinden } from './hilfe.mjs';

const geld = (staat, amount, currency = 'TAL') => ({ amount, currency, issuer: staat.id });
const warnungen = (staat, muster) => staat.speicher.alle('SELECT text FROM meldungen WHERE warnung = 1').filter(({ text }) => muster.test(text)).length;
const fehler = async (quittung, code, feld) => {
  const q = await quittung;
  assert.equal(q.error?.code ?? q.status, code, JSON.stringify(q.error));
  if (feld) assert.equal(q.error.details.field, feld);
};

/** Ein Eintrag, den `host` von Hand unterschreibt. `step` gibt einen fertigen Schritt vor. */
function eintrag(host, id, action, { role, data = {}, step }) {
  const { art, stand } = host.vorgaenge.vorgang(id);
  const wer = role && stand.beteiligte[role][0].id;
  step ??= schrittVon(host, { case: id, type: art.type, action, role, party: wer, base: { seq: stand.nr, digest: stand.kopf }, data });
  const status = auswerten(art, stand, lesen(step, TYP.schritt).inhalt).zustand;
  return host.unterschreiben(TYP.eintrag, { mulink: '1.0', case: id, type: art.type, version: 1, host: host.id, seq: stand.nr + 1, prev: stand.kopf, time: zeittext(host.uhr()), status, step });
}
const einwerfen = (host, an, entry) => einwurf(host, an, 'case.entry', { entry });

/** Der Eintrag ist abgelehnt, nichts davon ist übernommen, und der Vorgang ist angehalten. */
async function haeltAn(host, an, id, entry, code, feld) {
  const { nr } = an.vorgaenge.vorgang(id).stand;
  await fehler(einwerfen(host, an, entry), code, feld);
  const v = an.vorgaenge.vorgang(id);
  assert.equal(v.stand.nr, nr, 'Vom unzulässigen Eintrag ist nichts übernommen.');
  assert.ok(v.angehalten, 'Der Vorgang ist angehalten.');
  assert.ok(warnungen(an, new RegExp(`Vorgang ${id} ist angehalten`)), 'Der Betreiber erfährt es.');
}

/** Clara aus Nord bestellt bei Milan in Sued. Zehn Kisten sind bestätigt. */
async function auftrag(a, b) {
  const id = await a.vorgaenge.eroeffnen('trade.order', { als: 'clara', beteiligte: { seller: [`milan@${b.adresse}`] }, daten: { items: [{ name: 'Bier', quantity: '10', unit: 'Kiste' }] } });
  await ruhe(a);
  b.vorgaenge.handeln(id, 'confirm');
  await ruhe(b);
  return id;
}
const liefern = async (b, id, deliveryNote, quantity) => { b.vorgaenge.handeln(id, 'ship', { daten: { deliveryNote, shipped: [{ position: 1, quantity }] } }); await ruhe(b); };

test('Betrug beim Versand: zu viel, zweimal derselbe Lieferschein, unbekannte Position', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const versand = (id, deliveryNote, ...shipped) => eintrag(b, id, 'ship', { role: 'seller', data: { deliveryNote, shipped: shipped.map(([position, quantity]) => ({ position, quantity })) } });
  let id = await auftrag(a, b);
  await haeltAn(b, a, id, versand(id, 'L1', [1, '6'], [1, '5']), 'invalid_data', 'shipped');
  id = await auftrag(a, b);
  await haeltAn(b, a, id, versand(id, 'L1', [2, '1']), 'invalid_data', 'shipped');
  id = await auftrag(a, b);
  await liefern(b, id, 'L1', '4');
  await haeltAn(b, a, id, versand(id, 'L1', [1, '4']), 'conflict', 'deliveryNote');
});

test('Betrug beim Eingang: Der Verkäufer trägt eine Bestätigung des Käufers ein zweites Mal ein', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const id = await auftrag(a, b);
  await liefern(b, id, 'L1', '4');
  a.vorgaenge.handeln(id, 'receive', { daten: { deliveryNote: 'L1', received: [{ position: 1, quantity: '3' }] } });
  await ruhe(a);
  const step = lesen(b.vorgaenge.eintraege(id).at(-1).jws, TYP.eintrag).inhalt.step;
  await haeltAn(b, a, id, eintrag(b, id, 'receive', { step }), 'conflict');
});

test('Kein Grund zum Anhalten: früher Abschluss, falsche Rechnung, doppelte Rechnungsnummer', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const id = await auftrag(a, b);
  await liefern(b, id, 'L1', '4');
  assert.throws(() => b.vorgaenge.handeln(id, 'complete'), { code: 'invalid_transition' });
  await fehler(einwerfen(b, a, eintrag(b, id, 'complete', { role: 'seller' })), 'accepted');

  const wer = a.vorgaenge.vorgang(id).stand.beteiligte;
  const rechnung = (number, total) => {
    const kopf = { mulink: '1.0', case: crypto.randomUUID(), type: 'trade.invoice', version: 1 };
    const betrag = geld(b, '10');
    const step = schrittVon(b, { ...kopf, action: 'open', role: 'issuer', party: wer.seller[0].id, base: null, title: 'Rechnung', parties: { issuer: wer.seller, recipient: wer.buyer },
      data: { number, invoiceDate: '2027-01-10', items: [{ name: 'Bier', quantity: '1', unitPrice: betrag, net: betrag }], netTotal: betrag, total: geld(b, total) } });
    return [kopf.case, b.unterschreiben(TYP.eintrag, { ...kopf, host: b.id, seq: 1, prev: null, time: zeittext(b.uhr()), status: 'issued', step })];
  };
  const [falsch, eins] = rechnung('R1', '11');
  await fehler(einwerfen(b, a, eins), 'accepted');
  assert.deepEqual([a.vorgaenge.vorgang(falsch).angehalten, warnungen(a, /Der Gesamtbetrag stimmt nicht/)], [null, 1]);
  const [doppelt, zwei] = rechnung('R1', '10');
  await fehler(einwerfen(b, a, zwei), 'accepted');
  assert.match(a.vorgaenge.rechnungPruefen(doppelt).join(), /R1 hat dieser Aussteller schon verwendet/);
});

test('Rechnungsnummer: Der Protokollführer vergibt sie nur einmal, auch nach einem Storno', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const stellen = (als, number) => a.vorgaenge.eroeffnen('trade.invoice', { als, beteiligte: { recipient: [`milan@${b.adresse}`] }, daten: {
    number, invoiceDate: '2027-01-10', items: [{ name: 'Tau', quantity: '1', unitPrice: geld(a, '5'), net: geld(a, '5') }], netTotal: geld(a, '5'), total: geld(a, '5') } });
  a.vorgaenge.handeln(await stellen('clara', 'R1'), 'cancel', { daten: { reason: 'Irrtum' } });
  await assert.rejects(stellen('clara', 'R1'), { code: 'conflict', details: { field: 'number' } });
  await stellen('amt', 'R1');
});

test('Eine Überweisung zählt einmal, über alle Rechnungen hinweg', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const stellen = async (von, an, als, wem, number) => {
    const id = await von.vorgaenge.eroeffnen('trade.invoice', { als, beteiligte: { recipient: [`${wem}@${an.adresse}`] }, daten: {
      number, invoiceDate: '2027-01-10', items: [{ name: 'Tau', quantity: '1', unitPrice: geld(a, '5'), net: geld(a, '5') }], netTotal: geld(a, '5'), total: geld(a, '5') } });
    await ruhe(von);
    return id;
  };
  const [eins, zwei, drei] = [await stellen(a, b, 'clara', 'milan', 'R1'), await stellen(a, b, 'clara', 'milan', 'R2'), await stellen(a, b, 'clara', 'milan', 'R3')];
  const ueberweisung = await b.vorgaenge.eroeffnen('payment.transfer', { als: 'milan', beteiligte: { payerBank: ['amt'], payee: [`clara@${a.adresse}`], payeeBank: [`amt@${a.adresse}`] },
    daten: { amount: geld(a, '5'), payeeAccount: 'NORD 1', purpose: 'R1', invoice: eins } });
  await ruhe(b);
  a.vorgaenge.handeln(ueberweisung, 'credit');
  await ruhe(a);

  // Milan nennt dieselbe Überweisung vorab in einer eigenen Rechnung. Das verbraucht sie bei Clara nicht.
  const seine = await stellen(b, a, 'milan', 'clara', 'M1');
  b.vorgaenge.handeln(seine, 'confirmPartial', { daten: { receivedAmount: geld(a, '1'), payment: ueberweisung } });
  await ruhe(b);
  assert.equal(a.vorgaenge.vorgang(seine).stand.akte.payment, ueberweisung);

  const melden = (id, payment) => { b.vorgaenge.handeln(id, 'reportPayment', { daten: { paidAmount: geld(a, '5'), method: 'transfer', payment } }); return ruhe(b); };
  const ablehnung = () => JSON.parse(ausgang(b, 'case.step').at(-1).fehler);
  await melden(eins, ueberweisung);
  a.vorgaenge.handeln(eins, 'confirmPayment', { daten: { receivedAmount: geld(a, '5') } }); // ohne `payment`, es zählt die gemeldete
  await ruhe(a);
  await melden(zwei, ueberweisung);
  assert.deepEqual([ablehnung().code, ablehnung().details.field], ['conflict', 'payment']);
  assert.equal(a.vorgaenge.vorgang(zwei).stand.zustand, 'issued');
  assert.throws(() => a.vorgaenge.handeln(drei, 'confirmPayment', { daten: { receivedAmount: geld(a, '5'), payment: ueberweisung } }), { code: 'conflict' });
});

test('Gutschrift ohne Freigabe: Die Bank des Zahlers in einem dritten Staat hält an, der Staat des Zahlers nicht', async () => {
  const { a, b, instanzen: [, , c] } = await paar('West');
  c.staat.teilnehmerAnlegen('kasse', 'Kasse West', 'bank');
  await verbinden(b, c);
  const beauftragen = async () => {
    const id = await a.staat.vorgaenge.eroeffnen('payment.transfer', { als: 'clara', beteiligte: { payerBank: [`kasse@${c.staat.adresse}`], payee: [`milan@${b.staat.adresse}`], payeeBank: [`amt@${b.staat.adresse}`] },
      daten: { amount: geld(b.staat, '5'), payeeAccount: 'SUED 1', payerAccount: 'WEST 1', purpose: 'Probe' } });
    await ruhe(a.staat, b.staat);
    assert.equal(c.staat.vorgaenge.vorgang(id)?.stand.zustand, 'submitted');
    return id;
  };
  let id = await beauftragen();
  assert.throws(() => b.staat.vorgaenge.handeln(id, 'credit'), { code: 'invalid_transition' });
  const gutschrift = eintrag(b.staat, id, 'credit', { role: 'payeeBank' });
  await haeltAn(b.staat, c.staat, id, gutschrift, 'invalid_transition');
  await fehler(einwerfen(b.staat, a.staat, gutschrift), 'accepted');

  id = await beauftragen();
  c.staat.vorgaenge.handeln(id, 'authorize');
  await ruhe(c.staat, b.staat);
  b.staat.vorgaenge.handeln(id, 'credit');
  await ruhe(b.staat);
  for (const x of [a, c]) assert.deepEqual([x.staat.vorgaenge.vorgang(id).stand.zustand, x.staat.vorgaenge.vorgang(id).angehalten], ['completed', null]);
});

// ---- Kredit: Sued spielt die Bank, Clara ist die Kundin ----

const BEDINGUNGEN = { decimals: 2, annualRate: '6', installments: 6, interval: 'month', repayment: 'annuity', extraEffect: 'shorter' };
const text = (wert) => { const t = String(wert).padStart(9, '0'); return `${t.slice(0, -8)}.${t.slice(-8, -6)}`; };
const plan = (principal, erste) => tilgungsplan({ ...BEDINGUNGEN, principal }, erste).map((r) => Object.fromEntries(Object.entries(r).map(([k, w]) => [k, typeof w === 'bigint' ? text(w) : w])));

async function kreditwelt() {
  const { a: { staat: a }, b: { staat: b }, uhr } = await paar();
  uhr.vor(zeit('2027-01-31T12:00:00Z') - a.uhr());
  b.speicher.merken('angebot', [...b.angeboten, 'bank.loan']);
  b.speicher.zusammen(() => { b.profilErneuern(); b.bekanntgeben(); });
  await ruhe(b);
  const summe = geld(b, '1200.00');
  /** Beantragt, angeboten, angenommen. `aendern` verfälscht das Angebot. */
  const angenommen = async (firstDue, aendern = () => {}) => {
    const id = await a.vorgaenge.eroeffnen('bank.loan', { als: 'clara', beteiligte: { bank: [`amt@${b.adresse}`] }, daten: { amount: summe, purpose: 'Boot' } });
    await ruhe(a);
    const schedule = plan(summe, firstDue);
    const zinsen = schedule.reduce((s, z) => s + BigInt(z.interest.replace('.', '')), 0n);
    const daten = { ...BEDINGUNGEN, principal: summe, firstDue, schedule, totalInterest: geld(b, text(zinsen * 1000000n)) };
    aendern(daten);
    b.vorgaenge.handeln(id, 'offer', { daten });
    await ruhe(b);
    a.vorgaenge.handeln(id, 'accept');
    await ruhe(a);
    return id;
  };
  const auszahlung = (id, data) => eintrag(b, id, 'disburse', { role: 'bank', data: { disbursedOn: '2027-01-05', payoutMethod: 'cash', ...data } });
  return { a, b, uhr, summe, angenommen, auszahlung };
}

test('Kredit rechtzeitig ausgezahlt: Ein neuer Plan ist unzulässig', async () => {
  const { a, b, summe, angenommen, auszahlung } = await kreditwelt();
  let id = await angenommen('2027-01-31');
  await haeltAn(b, a, id, auszahlung(id, { schedule: plan(summe, '2027-01-31') }), 'invalid_data', 'schedule');
  id = await angenommen('2027-01-31');
  await haeltAn(b, a, id, auszahlung(id, { firstDue: '2027-01-15' }), 'invalid_data', 'firstDue');
  id = await angenommen('2027-01-31');
  await fehler(einwerfen(b, a, auszahlung(id, {})), 'accepted');
  assert.equal(warnungen(a, /Tilgungsplan|Zinsen/), 0);
});

test('Kredit verspätet ausgezahlt: Der Kunde rechnet den neuen Plan nach', async () => {
  const { a, b, summe, angenommen, auszahlung } = await kreditwelt();
  const [tag, erste] = ['2027-01-31', spaeter('2027-01-31', 'month', 1)];
  assert.equal(erste, '2027-02-28');
  const richtig = { disbursedOn: tag, firstDue: erste, schedule: plan(summe, erste) };
  const mit = (aendern) => { const d = structuredClone(richtig); aendern(d); return d; };
  for (const [feld, aendern] of [
    ['schedule', (d) => (d.schedule[3].interest = '3.03')], ['schedule', (d) => delete d.schedule], ['schedule', (d) => d.schedule.push({ ...d.schedule[5], number: 7 })],
    ['firstDue', (d) => { d.firstDue = '2027-02-01'; d.schedule = plan(summe, '2027-02-01'); }], ['firstDue', (d) => { delete d.firstDue; delete d.schedule; }],
  ]) {
    const id = await angenommen('2027-01-31');
    await haeltAn(b, a, id, auszahlung(id, mit(aendern)), 'invalid_data', feld);
  }
  const id = await angenommen('2027-01-31');
  await fehler(einwerfen(b, a, auszahlung(id, mit((d) => (d.schedule[0].payment += '00')))), 'accepted'); // 203.5100 ist dieselbe Zahl
  assert.equal(a.vorgaenge.vorgang(id).stand.akte.firstDue, erste);
});

test('Kredit: Die Auszahlung liegt höchstens einen Tag nach dem Schritt, gerechnet in UTC', async () => {
  const { a, b, summe, angenommen, auszahlung } = await kreditwelt(); // Heute ist der 31. Januar.
  let id = await angenommen('2027-02-15');
  await haeltAn(b, a, id, auszahlung(id, { disbursedOn: '2027-02-02' }), 'invalid_data', 'disbursedOn');
  id = await angenommen('2027-02-15');
  const [tag, erste] = ['2027-03-10', '2027-04-10'];
  await haeltAn(b, a, id, auszahlung(id, { disbursedOn: tag, firstDue: erste, schedule: plan(summe, erste) }), 'invalid_data', 'disbursedOn');
  id = await angenommen('2027-02-15');
  await fehler(einwerfen(b, a, auszahlung(id, { disbursedOn: '2027-02-01' })), 'accepted');
});

test('Kredit per Überweisung ausgezahlt: Sie muss da sein, von der Bank kommen und zum Kredit gehören', async () => {
  const { a, b, summe, angenommen, auszahlung } = await kreditwelt();
  const ueberweisen = async (loan, amount = summe, als = 'amt') => {
    const id = await b.vorgaenge.eroeffnen('payment.transfer', { als, beteiligte: { payerBank: ['amt'], payee: [`clara@${a.adresse}`], payeeBank: [`amt@${a.adresse}`] }, daten: { amount, payeeAccount: 'NORD 1', purpose: 'Kredit', loan } });
    await ruhe(b);
    return id;
  };
  const id = await angenommen('2027-01-31');
  const mit = (payoutPayment, vorgang = id) => auszahlung(vorgang, { payoutMethod: 'transfer', payoutPayment });
  const wartet = async (entry) => { await fehler(einwerfen(b, a, entry), 'unavailable', 'payoutPayment'); assert.equal(a.vorgaenge.vorgang(id).angehalten, null); };
  await wartet(mit(crypto.randomUUID()));
  const ueberweisung = await ueberweisen(id);
  const entry = mit(ueberweisung);
  await wartet(entry); // beauftragt, noch nicht gutgeschrieben
  a.vorgaenge.handeln(ueberweisung, 'credit');
  await ruhe(a);
  await fehler(einwerfen(b, a, entry), 'accepted');

  for (const [loan, amount, als] of [[id], ['selbst', geld(b, '1199.99')], ['selbst', geld(b, '1200.00', 'XYZ')], ['selbst', summe, 'milan']]) {
    const zweiter = await angenommen('2027-01-31');
    const falsch = await ueberweisen(loan === 'selbst' ? zweiter : loan, amount, als);
    a.vorgaenge.handeln(falsch, 'credit');
    await ruhe(a);
    await haeltAn(b, a, zweiter, mit(falsch, zweiter), 'invalid_data', 'payoutPayment');
  }
  const dritter = await angenommen('2027-01-31');
  const abgelehnt = await ueberweisen(dritter);
  a.vorgaenge.handeln(abgelehnt, 'reject', { daten: { reason: 'Konto unbekannt' } });
  await ruhe(a);
  await haeltAn(b, a, dritter, mit(abgelehnt, dritter), 'invalid_data', 'payoutPayment');
});

test('Fehler im Kreditangebot: Der Kunde wird gewarnt, der Vorgang läuft weiter', async () => {
  const { a, angenommen } = await kreditwelt();
  const id = await angenommen('2027-01-31', (d) => { d.schedule[0].interest = '60.00'; d.schedule[0].payment = '257.51'; });
  assert.deepEqual([a.vorgaenge.vorgang(id).stand.zustand, a.vorgaenge.vorgang(id).angehalten], ['accepted', null]);
  assert.equal(warnungen(a, /Der Tilgungsplan passt nicht/), 1);
});

test('Fähigkeiten: Konten, Kredite, Bankenausgleich und Wertpapiere stehen nicht im Profil, Anträge darauf scheitern', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const genannt = lesen(b.profil, TYP.profil).inhalt.capabilities.map((c) => c.id);
  for (const ja of ['trade.order', 'trade.invoice', 'payment.transfer']) assert.ok(genannt.includes(ja));
  for (const nein of ['bank.account', 'bank.loan', 'payment.settlement', 'securities.order', 'wisim', 'bank.accounts', 'exchange']) assert.ok(!genannt.includes(nein), nein);
  await assert.rejects(a.vorgaenge.eroeffnen('bank.loan', { als: 'clara', beteiligte: { bank: [`amt@${b.adresse}`] }, daten: { amount: geld(b, '5'), purpose: 'x' } }), { code: 'unsupported' });
  const amt = await a.teilnehmerFinden(`amt@${b.adresse}`);
  const clara = a.kurzform(a.eigener('clara'));
  const step = schrittVon(a, { case: crypto.randomUUID(), type: 'bank.loan', action: 'open', role: 'customer', party: clara.id, base: null, title: 'Kredit',
    parties: { customer: [{ ...clara, state: a.id }], bank: [{ id: amt.id, name: amt.name, address: amt.address, kind: amt.kind, state: b.id }] }, data: { amount: geld(b, '5'), purpose: 'x' } });
  await fehler(einwurf(a, b, 'case.step', { step }), 'unsupported');
});

test('Eigene Daten gehen vor: Der Käufer nennt zu einem Angebot eine andere Ware', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const milan = b.eigener('milan').id;
  const liste = (...offers) => b.ereignisse.veroeffentlichen({ von: 'milan', thema: 'trade.offer', titel: 'Preisliste', daten: { seller: { id: milan, name: 'Milan' }, offers } });
  const bier = { offer: 'o1', product: 'bier', origin: b.id, name: 'Bier', unit: 'Kiste', unitPrice: geld(b, '2.4') };
  liste(bier);
  const bestellen = async (rest) => {
    const id = await a.vorgaenge.eroeffnen('trade.order', { als: 'clara', beteiligte: { seller: [`milan@${b.adresse}`] }, daten: { items: [{ name: 'Bier', quantity: '1', unit: 'Kiste', offer: 'o1', ...rest }] } });
    await ruhe(a);
    const { stand, fehler: grund } = ausgang(a, 'case.step').at(-1);
    return stand === 'zugestellt' ? a.vorgaenge.vorgang(id).stand.zustand : [JSON.parse(grund).code, JSON.parse(grund).details.field];
  };
  assert.equal(await bestellen({ product: 'bier', origin: b.id }), 'submitted');
  assert.deepEqual(await bestellen({ product: 'kanone' }), ['invalid_data', 'items.0.product']);
  assert.deepEqual(await bestellen({ product: 'bier', origin: a.id }), ['invalid_data', 'items.0.origin']);
  assert.equal(await bestellen({ offer: 'unbekannt', product: 'kanone' }), 'submitted');
  assert.throws(() => b.ereignisse.veroeffentlichen({ von: 'milan', thema: 'trade.offer', titel: 'Preisliste', daten: { seller: { id: b.eigener('amt').id, name: 'Amt' }, offers: [] } }), { code: 'invalid_data', details: { field: 'data.seller' } });
  liste({ ...bier, product: 'saft' });
  assert.deepEqual(await bestellen({ product: 'bier' }), ['invalid_data', 'items.0.product']);
});

test('Verweigertes Abo: Das Muster gilt nicht als abonniert, andere bleiben', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  b.empfang['event.subscribe'] = () => ({ denied: ['trade.*', 'news.*'] });
  a.ereignisse.abonnieren(b.id, ['trade.*', 'economy.*', 'news.*']);
  await ruhe(a);
  const abos = a.speicher.alle("SELECT muster FROM abos WHERE staat = ? AND richtung = 'von uns' ORDER BY muster", b.id).map((z) => z.muster);
  assert.deepEqual(abos, ['diplomacy.*', 'economy.*', 'state.*']); // `news.*` galt seit der Verbindung und ist jetzt weg.
  const schicken = (topic) => einwurf(b, a, 'event.publish', { event: b.unterschreiben(TYP.ereignis, { mulink: '1.0', id: crypto.randomUUID(), topic, origin: b.id, source: b.kurzform(b.eigener('staat')), time: zeittext(b.uhr()), title: 'Probe', visibility: 'public', data: {} }) });
  await fehler(schicken('trade.offer'), 'rejected_by_policy');
  await fehler(schicken('news.article'), 'rejected_by_policy');
  await fehler(schicken('economy.rate'), 'accepted');
});
