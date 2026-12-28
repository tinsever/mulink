// Kapitel 08: Zahlenbeispiele und die Regeln, ohne Netz. Betrügende Partner prüft betrug.test.mjs.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { gezaehlteUeberweisungen, handelPruefen, lieferstand, rechnungPruefen, rechnungRechnen } from '../lib/handel.mjs';
import { kredit, kreditMaengel, spaeter, tilgungsplan } from '../lib/kredit.mjs';
import { SPEZIFIKATION } from '../lib/staat.mjs';

const KAPITEL = readFileSync(join(SPEZIFIKATION, '08-wirtschaft.md'), 'utf8');
const beispiele = [...KAPITEL.matchAll(/```json\n(.*?)```/gs)].map(([, text]) => JSON.parse(text));
const schritt = (type, action) => beispiele.find((b) => b.type === type && b.action === action);
const kopie = (wert, aendern) => { const neu = structuredClone(wert); aendern(neu); return neu; };
const wirft = (code, tun) => assert.throws(tun, (f) => f.code === code || assert.fail(f.stack));
const JETZT = Date.parse('2027-01-20T12:00:00Z') / 1000;

/** Führt eine Bestellung oder Rechnung Schritt für Schritt wie der Protokollführer. */
function lauf(type) {
  const schritte = [];
  const akte = {};
  return {
    schritte, akte,
    tun(action, data = {}, eingetragen = '2027-01-20T12:00:00Z') {
      const neu = { ...akte, ...data };
      handelPruefen(type, { action, data, case: 'x', party: 'p' }, neu, { protokoll: true, schritte, jetzt: JETZT, beteiligte: {}, zustand: null,
        rechnungen: () => [], gezaehlt: (u) => gezaehlteUeberweisungen(schritte).includes(u), angebot: () => undefined });
      Object.assign(akte, neu);
      schritte.push({ action, data, eingetragen });
    },
  };
}

test('Rechnung: das Beispiel stimmt, jede Abweichung fällt auf', () => {
  const { data } = schritt('trade.invoice', 'open');
  rechnungRechnen(data);
  for (const aendern of [
    (d) => (d.items[1].net.amount = '41.62'), (d) => (d.netTotal.amount = '1241.64'), (d) => (d.taxes[1].amount.amount = '2.92'), (d) => d.taxes.pop(),
    (d) => (d.taxTotal.amount = '0'), (d) => (d.total.amount = '1472.53'), (d) => (d.items[0].unitPrice.issuer = 'mn_kkvaddcmckutgw5wcq6x64vd563dljq7'),
    (d) => (d.items[0].quantity = '0'), (d) => (d.decimals = 1), (d) => delete d.taxTotal,
  ]) wirft('invalid_data', () => rechnungRechnen(kopie(data, aendern)));
  rechnungRechnen(kopie(data, (d) => { d.total.amount = '1472.5400'; d.items[0].quantity = '500.00000000'; delete d.decimals; }));
});

test('Rechnung: Teilzahlungen, Überzahlung, doppelte Überweisung', () => {
  const r = lauf('trade.invoice');
  const { data } = schritt('trade.invoice', 'open');
  const geld = (amount) => ({ ...data.total, amount });
  r.tun('open', data);
  wirft('invalid_data', () => r.tun('confirmPayment', { receivedAmount: geld('1472.53') }));
  wirft('invalid_data', () => r.tun('confirmPartial', { receivedAmount: geld('1472.54') }));
  wirft('invalid_data', () => r.tun('confirmPartial', { receivedAmount: { ...geld('10'), currency: 'NVK' } }));
  r.tun('confirmPartial', { receivedAmount: geld('1000'), payment: 'u1' });
  wirft('conflict', () => r.tun('confirmPayment', { receivedAmount: geld('472.54'), payment: 'u1' }));
  r.tun('confirmPayment', { receivedAmount: geld('500'), payment: 'u2' });
});

test('Bestellung: das Beispiel mit 202 offenen Kisten, Ersatz und Abschluss', () => {
  const b = lauf('trade.order');
  const offen = () => Number(lieferstand(b.schritte).zeilen[0].offen / 100000000n);
  wirft('invalid_data', () => b.tun('open', kopie(schritt('trade.order', 'open').data, (d) => (d.netTotal.amount = '1200.01'))));
  b.tun('open', schritt('trade.order', 'open').data);
  wirft('invalid_data', () => b.tun('ship', { deliveryNote: 'zu viel', shipped: [{ position: 1, quantity: '501' }] }));
  wirft('invalid_data', () => b.tun('ship', { deliveryNote: 'geteilt', shipped: [{ position: 1, quantity: '300' }, { position: 1, quantity: '300' }] }));
  wirft('invalid_data', () => b.tun('ship', { deliveryNote: 'falsch', shipped: [{ position: 2, quantity: '1' }] }));
  b.tun('ship', schritt('trade.order', 'ship').data);
  wirft('conflict', () => b.tun('ship', schritt('trade.order', 'ship').data));
  wirft('invalid_transition', () => b.tun('complete'));
  wirft('invalid_data', () => b.tun('receive', { deliveryNote: 'LS-00099', received: [] }));
  wirft('invalid_data', () => b.tun('receive', { deliveryNote: 'LS-00017', received: [{ position: 1, quantity: '301' }] }));
  b.tun('receive', schritt('trade.order', 'receive').data);
  wirft('conflict', () => b.tun('receive', schritt('trade.order', 'receive').data));
  assert.equal(offen(), 202);
  wirft('invalid_data', () => b.tun('claim', { claimReason: 'x', claimed: [{ position: 1, quantity: '299' }] }));
  b.tun('claim', { claimReason: 'sauer', claimed: [{ position: 1, quantity: '10' }] });
  b.tun('resolve', { resolution: 'replacement' });
  assert.equal(offen(), 212);
  b.tun('claim', { claimReason: 'warm', claimed: [{ position: 1, quantity: '5' }] });
  b.tun('resolve', { resolution: 'refund' });
  assert.equal(offen(), 212);
  b.tun('claim', { claimReason: 'Etikett fehlt' }); // Nur die Angaben der letzten Reklamation zählen, hier also keine Menge.
  b.tun('resolve', { resolution: 'replacement' });
  assert.equal(offen(), 212);
  wirft('invalid_data', () => b.tun('claim', { claimReason: 'x', claimed: [{ position: 1, quantity: '200' }, { position: 1, quantity: '99' }] }));
  wirft('invalid_data', () => b.tun('claim', { claimReason: 'x', claimed: [{ position: 1, quantity: '-1' }] }));
  b.tun('claim', { claimReason: 'doch nichts', claimed: [{ position: 1, quantity: '0' }] });
  b.tun('resolve', { resolution: 'rejected' });
  b.tun('ship', { deliveryNote: 'alt', shipped: [{ position: 1, quantity: '12' }] }, '2027-01-01T12:00:00Z');
  b.tun('complete');
});

test('Bestellung: keine Teillieferung, abgelaufenes Angebot', () => {
  const ganz = lauf('trade.order');
  ganz.tun('open', kopie(schritt('trade.order', 'open').data, (d) => (d.partialDelivery = false)));
  wirft('invalid_data', () => ganz.tun('ship', { deliveryNote: '1', shipped: [{ position: 1, quantity: '499' }] }));
  ganz.tun('ship', { deliveryNote: '1', shipped: [{ position: 1, quantity: '500' }] });
  const alt = lauf('trade.order');
  alt.tun('open', { items: [{ name: 'Bier', quantity: '1', unit: 'Kiste' }] });
  alt.akte.validUntil = '2027-01-19';
  wirft('invalid_transition', () => alt.tun('accept'));
  alt.akte.validUntil = '2027-01-20';
  alt.tun('accept');
});

test('Rechnung gegen die Bestellung prüfen', () => {
  const auftrag = { stand: { akte: schritt('trade.order', 'open').data, beteiligte: { buyer: [{ id: 'k' }], seller: [{ id: 'v' }] } } };
  const wer = { recipient: [{ id: 'k' }], issuer: [{ id: 'v' }] };
  const { data } = schritt('trade.invoice', 'open');
  assert.match(rechnungPruefen(data, wer, auftrag).join(), /Hopfensaft: Diese Position/);
  const nurBier = kopie(data, (d) => { d.items.pop(); d.taxes.pop(); d.netTotal.amount = '1200.00'; d.taxTotal.amount = '228.00'; d.total.amount = '1428.00'; });
  assert.deepEqual(rechnungPruefen(nurBier, wer, auftrag), []);
  assert.match(rechnungPruefen(nurBier, wer, auftrag, [nurBier]).join(), /mehr als bestellt/);
  assert.match(rechnungPruefen(nurBier, wer, undefined).join(), /passende Bestellung/);
  assert.match(rechnungPruefen(nurBier, wer, auftrag, [], true).join(), /RE-2027-00042 hat dieser Aussteller schon/);
});

test('Bestellung: gleiche Position mehrfach zählt als Summe, 0 ist beim Eingang erlaubt', () => {
  const b = lauf('trade.order');
  const zeile = { unit: 'Kiste', quantity: '10' };
  b.tun('open', { items: [{ ...zeile, name: 'Bier' }, { ...zeile, name: 'Saft' }] });
  b.tun('ship', { deliveryNote: '1', shipped: [{ position: 1, quantity: '4' }, { position: 1, quantity: '6' }, { position: 2, quantity: '5' }] });
  wirft('invalid_data', () => b.tun('ship', { deliveryNote: '2', shipped: [{ position: 1, quantity: '0.1' }] }));
  wirft('invalid_data', () => b.tun('ship', { deliveryNote: '2', shipped: [{ position: 2, quantity: '0' }] }));
  wirft('invalid_data', () => b.tun('receive', { deliveryNote: '1', received: [{ position: 1, quantity: '6' }, { position: 1, quantity: '5' }] }));
  b.tun('receive', { deliveryNote: '1', received: [{ position: 1, quantity: '3' }, { position: 1, quantity: '6' }, { position: 2, quantity: '0' }] });
  assert.deepEqual(lieferstand(b.schritte).zeilen.map((z) => [Number(z.eingegangen) / 1e8, Number(z.offen) / 1e8]), [[9, 1], [0, 10]]);
});

test('Rechnung: Eine gemeldete Überweisung zählt mit, auch wenn die Bestätigung sie nicht nennt', () => {
  const melden = (payment) => ({ action: 'reportPayment', data: { payment } });
  const bestaetigen = (payment) => ({ action: 'confirmPartial', data: { payment } });
  assert.deepEqual(gezaehlteUeberweisungen([melden('a'), bestaetigen(), bestaetigen(), bestaetigen('b')]), ['a', 'b']);
  assert.deepEqual(gezaehlteUeberweisungen([melden('a'), { action: 'rejectPayment', data: {} }, bestaetigen()]), []);
  assert.deepEqual(gezaehlteUeberweisungen([melden('a'), bestaetigen('c')]), ['c']);
});

test('Überweisung: Die Bank eines dritten Staats muss freigeben', () => {
  const beteiligte = { payer: [{ state: 'a' }], payerBank: [{ state: 'b' }], payeeBank: [{ state: 'c' }] };
  const credit = (zustand, umfeld = { protokoll: true }, b = beteiligte) => handelPruefen('payment.transfer', { action: 'credit', data: {} }, {}, { beteiligte: b, zustand, ...umfeld });
  wirft('invalid_transition', () => credit('submitted'));
  credit('authorized');
  credit('submitted', undefined, { ...beteiligte, payer: [{ state: 'b' }] });
  wirft('invalid_transition', () => credit('submitted', { eigener: 'b' }));
  credit('submitted', { eigener: 'a' }); // Der Staat des Zahlers hat die Zahlung selbst gewollt.
  credit('submitted', { eigener: 'c' });
  wirft('invalid_data', () => handelPruefen('payment.transfer', { action: 'open', data: { amount: { amount: '0.00' } } }, {}, { protokoll: true, beteiligte }));
});

test('Beteiligte prüfen nur, was Geld, Ware oder Schulden bewegt', () => {
  const umfeld = { schritte: [], jetzt: JETZT, beteiligte: {}, zustand: 'in_delivery' };
  const alt = { validUntil: '2027-01-01' };
  handelPruefen('trade.order', { action: 'accept', data: {} }, alt, umfeld);
  wirft('invalid_transition', () => handelPruefen('trade.order', { action: 'accept', data: {} }, alt, { ...umfeld, protokoll: true }));
  handelPruefen('trade.invoice', { action: 'open', data: kopie(schritt('trade.invoice', 'open').data, (d) => (d.total.amount = '1')) }, {}, umfeld);
  wirft('invalid_data', () => handelPruefen('trade.order', { action: 'ship', data: { deliveryNote: '1', shipped: [{ position: 1, quantity: '1' }] } }, {}, umfeld));
  handelPruefen('visa.application', { action: 'grant', data: {} }, {}, { ...umfeld, protokoll: true });
});

// ---- Kredit (Abschnitt 8) ----

const angebot = schritt('bank.loan', 'offer').data;
const alsText = (plan) => plan.map((r) => Object.fromEntries(Object.entries(r).map(([k, w]) => [k, typeof w === 'bigint' ? (Number(w) / 1e8).toFixed(2) : w])));

test('Kredit: Der Plan aus dem Beispiel entsteht aus seinen Bedingungen', () => {
  assert.deepEqual(alsText(tilgungsplan(angebot, angebot.firstDue)), angebot.schedule);
  assert.deepEqual(kreditMaengel({ action: 'offer', data: angebot }, {}, []), []);
  for (const aendern of [(d) => (d.schedule[2].interest = '4.03'), (d) => d.schedule.pop(), (d) => (d.schedule[1].due = '2027-03-01'), (d) => (d.annualRate = '6.5'), (d) => (d.schedule[5].payment = '203.51')]) {
    assert.match(kreditMaengel({ action: 'offer', data: kopie(angebot, aendern) }, {}, []).join(), /Tilgungsplan/);
  }
  assert.match(kreditMaengel({ action: 'offer', data: kopie(angebot, (d) => (d.totalInterest.amount = '21.09')) }, {}, []).join(), /Summe der Zinsen/);
});

test('Kredit: Tilgungsarten, Zinssatz 0, Rundung ohne Nachkommastellen', () => {
  const plan = (wahl) => alsText(tilgungsplan({ principal: { amount: '1000' }, decimals: 2, annualRate: '12', installments: 3, interval: 'month', repayment: 'annuity', ...wahl }, '2027-01-31')).map((r) => [r.payment, r.interest, r.balance].map(Number));
  assert.deepEqual(plan({ repayment: 'linear' }), [[343.33, 10, 666.67], [340, 6.67, 333.34], [336.67, 3.33, 0]]);
  assert.deepEqual(plan({ repayment: 'bullet' }), [[10, 10, 1000], [10, 10, 1000], [1010, 10, 0]]);
  assert.deepEqual(plan({ annualRate: '0' }), [[333.33, 0, 666.67], [333.33, 0, 333.34], [333.34, 0, 0]]);
  assert.deepEqual(plan({ decimals: 0 }), [[340, 10, 670], [340, 7, 337], [340, 3, 0]]);
  assert.deepEqual(plan({ interval: 'day', annualRate: '36.5', installments: 1 }), [[1001, 1, 0]]);
});

test('Kredit: Ist die Schuld vor der letzten Rate getilgt, endet der Plan. Zeilen mit lauter Nullen sind falsch', () => {
  const klein = { principal: { ...angebot.principal, amount: '0.13' }, decimals: 2, annualRate: '6', installments: 24, interval: 'month', repayment: 'linear', firstDue: '2027-01-31' };
  const ganz = alsText(tilgungsplan(klein, '2027-02-28'));
  assert.deepEqual([ganz[12].balance, ganz[12].payment, ganz.length], ['0.00', '0.01', 13]);
  const null14 = { number: 14, due: '2028-03-28', payment: '0.00', interest: '0.00', principal: '0.00', balance: '0.00' };
  const auszahlen = (schedule) => kredit({ action: 'disburse', case: 'k', time: '2027-01-31T10:00:00Z', data: { disbursedOn: '2027-01-31', firstDue: '2027-02-28', schedule } }, {}, { vorher: klein });
  assert.doesNotThrow(() => auszahlen(ganz));
  for (const falsch of [ganz.slice(0, 12), [], [...ganz, null14], ganz.with(12, { ...ganz[12], payment: '0.02' })]) {
    assert.throws(() => auszahlen(falsch), { code: 'invalid_data' });
  }
});

test('Kredit: Fälligkeiten rechnen immer von der ersten Rate aus', () => {
  const tage = (abstand, erste, anzahl) => Array.from({ length: anzahl }, (_, n) => spaeter(erste, abstand, n));
  assert.deepEqual(tage('month', '2027-12-31', 4), ['2027-12-31', '2028-01-31', '2028-02-29', '2028-03-31']);
  assert.deepEqual(tage('quarter', '2027-11-30', 3), ['2027-11-30', '2028-02-29', '2028-05-30']);
  assert.deepEqual(tage('year', '2028-02-29', 5).slice(1), ['2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29']);
  assert.deepEqual([...tage('week', '2027-02-25', 2), ...tage('day', '2028-02-28', 3)], ['2027-02-25', '2027-03-04', '2028-02-28', '2028-02-29', '2028-03-01']);
});

test('Kredit: Der Kunde rechnet festgehaltene Zahlungen und Gebühren nach', () => {
  const zahlung = schritt('bank.loan', 'recordPayment');
  const pruefe = (data, action = 'recordPayment', schritte = []) => kreditMaengel({ action, data }, angebot, schritte).join();
  assert.equal(pruefe(zahlung.data), '');
  assert.match(pruefe({ ...zahlung.data, interestPart: '7.00' }), /ergeben nicht den eingegangenen Betrag/);
  assert.match(pruefe(kopie(zahlung.data, (d) => (d.outstanding.amount = '806.00'))), /Restschuld/);
  assert.match(pruefe(zahlung.data, 'recordPayment', [zahlung]), /Restschuld/);
  assert.equal(pruefe({ reminderFee: '5.00' }, 'remind'), '');
  assert.match(pruefe({ reminderFee: '5.01' }, 'remind'), /Mahngebühr/);
});

test('Kredit: Die Verteilung geht der Reihe nach: Gebühren, fällige Raten, laufende Rate, Sondertilgung', () => {
  const zahlung = schritt('bank.loan', 'recordPayment');
  const bis = [{ action: 'offer', data: angebot }, { action: 'disburse', data: { disbursedOn: '2027-01-05' } }];
  const pruefe = (data, schritte = bis) => kreditMaengel({ action: 'recordPayment', data }, angebot, schritte).join();
  const teile = (betrag, tag, feePart, interestPart, principalPart, rest) => ({ received: { ...angebot.principal, amount: betrag }, receivedOn: tag, feePart, interestPart, principalPart, outstanding: { ...angebot.principal, amount: rest } });
  assert.equal(pruefe(zahlung.data), '', 'das Beispiel aus Abschnitt 8.5');
  assert.match(pruefe(teile('500.00', '2027-01-20', '0.00', '0.00', '500.00', '700.00')), /falsch auf Gebühren/);

  // Nach der Sondertilgung gilt der neue Plan: Die zweite Rate hat nur noch 3,53 Zinsen.
  const danach = [...bis, zahlung];
  assert.equal(pruefe(teile('203.51', '2027-02-20', '0.00', '3.53', '199.98', '506.02'), danach), '');
  assert.match(pruefe(teile('203.51', '2027-02-20', '0.00', '5.01', '198.50', '507.50'), danach), /falsch auf Gebühren/);

  // Zwei Raten sind überfällig, dazu kommt eine Mahngebühr: 5,00, dann 6,00 und 197,51, dann 5,01 und der Rest.
  const gemahnt = [...bis, { action: 'remind', data: { reminderFee: '5.00' } }];
  assert.equal(pruefe(teile('300.00', '2027-03-05', '5.00', '11.01', '283.99', '916.01'), gemahnt), '');
  assert.match(pruefe(teile('300.00', '2027-03-05', '0.00', '11.01', '288.99', '911.01'), gemahnt), /falsch auf Gebühren/);
});
