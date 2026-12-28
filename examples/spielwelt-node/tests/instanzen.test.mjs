// Eigene Instanzen gegeneinander, über echtes HTTP auf dem eigenen Rechner.
import assert from 'node:assert/strict';
import { copyFileSync, cpSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { belegPruefen } from '../lib/beleg.mjs';
import { lesen, TYP } from '../lib/jws.mjs';
import { abruf } from '../lib/netz.mjs';
import { serverStarten } from '../lib/server.mjs';
import { sha256, staatsadresse } from '../lib/werte.mjs';
import { ausgang, code, einwurf, freierPort, letzte, oeffnen, ordner, paar, ruhe, schrittVon, spaeter, verbinden, visum } from './hilfe.mjs';

test('Verbinden, Abos, Post mit Anhang in beide Richtungen, Beleg der Zustellung', async () => {
  const { a, b } = await paar();
  assert.equal(b.staat.speicher.alle("SELECT 1 FROM abos WHERE richtung = 'bei uns'").length, 3);

  const inhalt = Buffer.from('Programm');
  const anhang = { name: 'programm.txt', mediaType: 'text/plain', size: inhalt.length, digest: sha256(inhalt), content: inhalt.toString('base64') };
  const id = await a.staat.post.senden({ von: 'clara', an: [`amt@${b.staat.adresse}`, `milan@${b.staat.adresse}`], betreff: 'Frage', text: 'Guten Tag', anhaenge: [anhang] });
  await ruhe(a.staat);
  const [eingang] = b.staat.post.liste('amt');
  assert.equal(eingang.subject, 'Frage');
  assert.equal(eingang.official, false);

  await b.staat.post.senden({ von: 'amt', durch: 'milan', an: [eingang.from.id], betreff: 'Re: Frage', text: 'Ja.', antwortAuf: id });
  await ruhe(b.staat);
  const [antwort] = a.staat.post.liste('clara');
  assert.deepEqual([antwort.thread, antwort.official, antwort.from.actor.office], [id, true, 'Beamter']);

  for (const [staat, anderer] of [[a.staat, b.staat], [b.staat, a.staat]]) {
    const ergebnis = belegPruefen(JSON.parse(JSON.stringify(staat.vorgaenge.postbeleg(id))), { arten: staat.arten, schemas: staat.schemas, bekannt: (x) => anderer.akteVon(x) });
    assert.deepEqual([ergebnis.probleme, ergebnis.hinweise], [[], []]);
  }
  await assert.rejects(a.staat.post.senden({ von: 'clara', an: [`niemand@${b.staat.adresse}`], betreff: 'x', text: 'x' }), code('not_found'));
});

test('Visum: Rückfrage, Erteilung, Prüfung des Nachweises, Widerruf, Beleg', async () => {
  const { a, b } = await paar();
  const id = await visum(a, b);
  assert.equal(a.staat.vorgaenge.zustand(letzte(a.staat)), '_sending');
  assert.throws(() => a.staat.vorgaenge.handeln(id, 'withdraw'), code('conflict'));
  await ruhe(a.staat);
  b.staat.vorgaenge.handeln(id, 'ask', { durch: 'milan', daten: { question: 'Wo wohnen Sie?' } });
  await ruhe(b.staat);
  a.staat.vorgaenge.handeln(id, 'answer', { daten: { answer: 'Im Hotel.' } });
  await ruhe(a.staat);
  assert.throws(() => a.staat.vorgaenge.handeln(id, 'grant', { daten: {} }), code('not_allowed'));
  assert.throws(() => b.staat.vorgaenge.handeln(id, 'grant', { daten: { validFrom: '2027-02-10' } }), code('invalid_data'));
  b.staat.vorgaenge.handeln(id, 'grant', { durch: 'milan', daten: { validFrom: '2020-01-01', validUntil: '2099-12-31', conditions: 'Keine Arbeit' } });
  await ruhe(b.staat);

  const [nachweis] = a.staat.nachweise.liste('clara');
  assert.deepEqual([nachweis.kind, nachweis.claims, nachweis.case], ['visa', { purpose: 'Besuch', conditions: 'Keine Arbeit' }, id]);
  let pruefung = await a.staat.nachweise.pruefen(nachweis.jws);
  assert.deepEqual([pruefung.echt, pruefung.gueltig, pruefung.aktuell], [true, true, true]);

  b.staat.vorgaenge.handeln(id, 'revoke', { daten: { reason: 'Einladung zurückgezogen' } });
  await ruhe(b.staat);
  assert.equal(a.staat.nachweise.liste('clara')[0].status, 'revoked');
  assert.equal(ausgang(b.staat, 'credential.status')[0].stand, 'zugestellt');
  await b.stopp();
  pruefung = await a.staat.nachweise.pruefen(nachweis.jws);
  assert.deepEqual([pruefung.echt, pruefung.gueltig, pruefung.aktuell], [true, false, false]);

  const beleg = a.staat.vorgaenge.beleg(id);
  const ergebnis = belegPruefen(beleg, { arten: b.staat.arten, schemas: b.staat.schemas, bekannt: (x) => b.staat.akteVon(x) });
  assert.deepEqual([ergebnis.gueltig, ergebnis.stand.zustand], [true, 'revoked']);
});

test('Vertrag: Änderung verwirft Zustimmungen, dritte Partei ohne eigene Verbindung', async () => {
  const { a, b, instanzen: [, , c] } = await paar('Ost');
  const id = await a.staat.vorgaenge.eroeffnen('treaty', { als: 'staat', beteiligte: { party: [b.staat.adresse, c.staat.adresse] }, daten: { name: 'Fischerei', text: 'Alle dürfen fischen.' } });
  await ruhe(a.staat, b.staat, c.staat);
  const alle = [a.staat, b.staat, c.staat];
  const jeder = async (aktion) => { for (const s of alle) { s.vorgaenge.handeln(id, aktion); await ruhe(...alle); } };

  a.staat.vorgaenge.handeln(id, 'agree');
  await ruhe(...alle);
  assert.equal(b.staat.kennt(c.staat.id), false, 'Sued und Ost sind nicht verbunden.');
  c.staat.vorgaenge.handeln(id, 'revise', { daten: { name: 'Fischerei', text: 'Alle dürfen maßvoll fischen.' } });
  await ruhe(...alle);
  assert.deepEqual(a.staat.vorgaenge.vorgang(id).stand.zustimmungen, {});
  assert.deepEqual([b.staat.kennt(c.staat.id), b.staat.vorgaenge.vorgang(id).stand.nr], [true, 3], 'Sued hat den Verfasser über seine Adresse gefunden.');

  await jeder('agree');
  await jeder('sign');
  await jeder('ratify');
  for (const s of alle) assert.equal(s.vorgaenge.vorgang(id).stand.zustand, 'in_force');
  assert.equal(new Set(alle.map((s) => s.vorgaenge.vorgang(id).stand.kopf)).size, 1);
});

test('Bestellung mit Angebot, Teillieferung und Rechnung', async () => {
  const { a, b } = await paar();
  b.staat.teilnehmerAnlegen('werft', 'Werft Sued', 'company');
  const geld = (amount) => ({ amount, currency: 'SUD', issuer: b.staat.id });
  const id = await a.staat.vorgaenge.eroeffnen('trade.order', { als: 'amt', beteiligte: { seller: [`werft@${b.staat.adresse}`] }, daten: { items: [{ name: 'Boot', quantity: '2', unit: 'Stück' }] } });
  await ruhe(a.staat);
  const kauf = async (staat, aktion, daten) => { staat.vorgaenge.handeln(id, aktion, { daten }); await ruhe(a.staat, b.staat); };
  await kauf(b.staat, 'quote', { items: [{ name: 'Boot', quantity: '2', unit: 'Stück', unitPrice: geld('100.00') }], netTotal: geld('200.00') });
  await kauf(a.staat, 'accept');
  await kauf(b.staat, 'ship', { deliveryNote: 'L1', shipped: [{ position: 1, quantity: '1' }] });
  await kauf(b.staat, 'ship', { deliveryNote: 'L2', shipped: [{ position: 1, quantity: '1' }] });
  await kauf(a.staat, 'receive', { deliveryNote: 'L1', received: [{ position: 1, quantity: '1' }] });
  await kauf(a.staat, 'receive', { deliveryNote: 'L1', received: [{ position: 1, quantity: '1' }] }); // doppelt: der Verkäufer lehnt ab
  assert.equal(JSON.parse(ausgang(a.staat, 'case.step').at(-1).fehler).code, 'conflict');
  assert.throws(() => b.staat.vorgaenge.handeln(id, 'ship', { daten: { deliveryNote: 'L3', shipped: [{ position: 1, quantity: '1' }] } }), code('invalid_data'));
  assert.throws(() => b.staat.vorgaenge.handeln(id, 'complete'), code('invalid_transition'));
  await kauf(a.staat, 'receive', { deliveryNote: 'L2', received: [{ position: 1, quantity: '1' }] });

  const rechnung = await b.staat.vorgaenge.eroeffnen('trade.invoice', { als: 'werft', beteiligte: { recipient: [`amt@${a.staat.adresse}`] }, related: id, daten: {
    number: 'R1', order: id, invoiceDate: '2027-01-10', items: [{ position: 1, name: 'Boot', quantity: '2', unit: 'Stück', unitPrice: geld('100.00'), net: geld('200.00') }], netTotal: geld('200.00'), total: geld('200.00') } });
  await ruhe(b.staat);
  assert.deepEqual(a.staat.vorgaenge.rechnungPruefen(rechnung), []);
  a.staat.vorgaenge.handeln(rechnung, 'reportPayment', { daten: { paidAmount: geld('200.00'), method: 'cash' } });
  await ruhe(a.staat);
  b.staat.vorgaenge.handeln(rechnung, 'confirmPayment', { daten: { receivedAmount: geld('200.00') } });
  await kauf(b.staat, 'complete');
  assert.equal(a.staat.vorgaenge.vorgang(id).stand.zustand, 'completed');
  assert.equal(a.staat.vorgaenge.vorgang(rechnung).stand.zustand, 'paid');
  assert.equal(a.staat.vorgaenge.vorgang(rechnung).related, id);
});

test('Schnelle Gegenseite: Die Rechnung kommt vor der Antwort auf die eigene Bestellung', async () => {
  const { a, b, stoerung } = await paar();
  b.staat.teilnehmerAnlegen('werft', 'Werft Sued', 'company');
  const geld = (amount) => ({ amount, currency: 'SUD', issuer: b.staat.id });
  const items = [{ name: 'Boot', quantity: '2', unit: 'Stück', unitPrice: geld('100.00') }];
  const bestellen = () => a.staat.vorgaenge.eroeffnen('trade.order', { als: 'clara', beteiligte: { seller: [`werft@${b.staat.adresse}`] }, daten: { items, netTotal: geld('200.00') } });
  const berechnen = (order, number, preis, summe) => b.staat.vorgaenge.eroeffnen('trade.invoice', { als: 'werft', beteiligte: { recipient: [`clara@${a.staat.adresse}`] }, related: order, daten: {
    number, order, invoiceDate: '2027-01-10', items: [{ position: 1, name: 'Boot', quantity: '2', unit: 'Stück', unitPrice: geld(preis), net: geld(summe) }], netTotal: geld(summe), total: geld(summe) } });
  const maengel = () => a.staat.speicher.alle("SELECT text FROM meldungen WHERE warnung = 1 AND text LIKE '%bevor du zahlst%' ORDER BY nr").map((m) => m.text);

  // Sued bestätigt und berechnet, während die Quittung zu `open` noch unterwegs ist.
  const waehrenddessen = (tun) => {
    stoerung.Nord = async (anfrage, weiter) => {
      const antwort = await weiter();
      const { type, body } = anfrage.methode === 'POST' ? lesen(JSON.parse(anfrage.koerper).message, TYP.nachricht).inhalt : {};
      if (type === 'case.step' && lesen(body.step, TYP.schritt).inhalt.action === 'open') { stoerung.Nord = undefined; await tun(lesen(body.step, TYP.schritt).inhalt.case); await b.staat.versand.zustellen(); }
      return antwort;
    };
  };
  let stand;
  waehrenddessen(async (id) => {
    b.staat.vorgaenge.handeln(id, 'confirm');
    await berechnen(id, 'R1', '100.00', '200.00');
    stand = () => a.staat.vorgaenge.vorgang(id);
    await b.staat.versand.zustellen();
    assert.deepEqual([stand().stand.nr, stand().offen.aktion, letzte(a.staat).art.type], [0, 'open', 'trade.invoice'], 'Die Rechnung ist da, die eigene Bestellung noch unbestätigt.');
  });
  await bestellen();
  await ruhe(a.staat, b.staat);
  assert.deepEqual(maengel(), []);
  assert.deepEqual([stand().stand.zustand, stand().stand.nr, stand().offen], ['confirmed', 2, null]);

  // Gerechnet wird trotzdem: mit dem Preis, den wir selbst unterschrieben haben.
  waehrenddessen((id) => berechnen(id, 'R2', '150.00', '300.00'));
  await bestellen();
  await ruhe(a.staat, b.staat);
  assert.equal(maengel().length, 1);
  assert.match(maengel()[0], /Der Preis ist höher als bestellt/);
  await berechnen(crypto.randomUUID(), 'R3', '100.00', '200.00');
  await ruhe(b.staat, a.staat);
  assert.match(maengel()[1], /Eine passende Bestellung .* gibt es hier nicht/);
});

test('Verlorene Antwort und doppelte Zustellung: genau eine Wirkung', async () => {
  const { a, b, uhr, stoerung } = await paar();
  let verloren = 0;
  stoerung.Nord = async (anfrage, weiter) => {
    const antwort = await weiter();
    if (anfrage.methode === 'POST' && verloren++ < 2) throw new Error('Verbindung abgebrochen');
    return antwort;
  };
  const id = await visum(a, b);
  await a.staat.post.senden({ von: 'clara', an: [`amt@${b.staat.adresse}`], betreff: 'Einmal', text: 'Text' });
  await ruhe(a.staat);
  assert.equal(b.staat.vorgaenge.vorgang(id).stand.nr, 1, 'angekommen');
  assert.equal(a.staat.vorgaenge.vorgang(id).stand.nr, 0, 'aber noch nicht bestätigt');
  uhr.vor(31);
  await ruhe(a.staat);
  assert.equal(a.staat.vorgaenge.vorgang(id).stand.nr, 1);
  assert.equal(b.staat.post.liste('amt').length, 1);

  const [{ jws }] = ausgang(a.staat, 'mail.send');
  const antworten = await Promise.all([1, 2, 3].map(() => abruf(`${b.staat.basis}/mulink/inbox`, { methode: 'POST', koerper: JSON.stringify({ message: jws }), test: true })));
  assert.equal(new Set(antworten.map((x) => x.koerper.toString())).size, 1, 'immer dieselbe Quittung');
  assert.equal(b.staat.post.liste('amt').length, 1);
});

test('Ausfall und Wiederkehr: Wartendes übersteht einen Neustart', async () => {
  const { a, b, uhr } = await paar();
  await a.staat.teilnehmerFinden(`amt@${b.staat.adresse}`);
  const amt = b.staat.eigener('amt').id;
  await b.stopp();
  a.staat.speicher.zusammen(() => a.staat.versand.einreihen(b.staat.id, 'mail.send', { mail: { id: crypto.randomUUID(), from: a.staat.kurzform(a.staat.eigener('clara')), to: [{ id: amt, name: 'Amt' }], subject: 'Später', text: 'Text', sentAt: '2027-01-01T00:00:00Z' }, recipients: [amt] }));
  await ruhe(a.staat);
  assert.equal(ausgang(a.staat, 'mail.send')[0].versuche, 1);
  a.staat.schliessen();
  await a.stopp();
  await a.start();
  await b.start();
  await ruhe(a.staat);
  assert.equal(b.staat.post.liste('amt').length, 0, 'Die Wartezeit läuft noch.');
  uhr.vor(31);
  await ruhe(a.staat);
  assert.equal(b.staat.post.liste('amt')[0].subject, 'Später');
});

test('Rückzug eines Schritts, der nie ankam, und eines Schritts, der schon da ist', async () => {
  const { a, b, uhr, stoerung } = await paar();
  stoerung.Nord = async (anfrage, weiter) => { if (anfrage.methode === 'POST') throw new Error('keine Leitung'); return weiter(); };
  const id = await visum(a, b);
  await ruhe(a.staat);
  const [{ jws: schritt }] = ausgang(a.staat, 'case.step');
  a.staat.vorgaenge.zurueckziehen(id);
  assert.ok(a.staat.vorgaenge.vorgang(id).offen, 'erst nach der Antwort entschieden');
  stoerung.Nord = undefined;
  await ruhe(a.staat);
  uhr.vor(31);
  await ruhe(a.staat);
  assert.equal(a.staat.vorgaenge.zustand(a.staat.vorgaenge.vorgang(id)), '_rejected');
  const spaet = await abruf(`${b.staat.basis}/mulink/inbox`, { methode: 'POST', koerper: JSON.stringify({ message: schritt }), test: true });
  assert.equal(lesen(JSON.parse(spaet.koerper).receipt, TYP.quittung).inhalt.error.code, 'withdrawn');

  let verloren = true;
  stoerung.Nord = async (anfrage, weiter) => { const x = await weiter(); if (anfrage.methode === 'POST' && verloren) { verloren = false; throw new Error('Antwort verloren'); } return x; };
  const zweiter = await visum(a, b);
  await ruhe(a.staat);
  a.staat.vorgaenge.zurueckziehen(zweiter);
  await ruhe(a.staat);
  assert.equal(a.staat.vorgaenge.vorgang(zweiter).stand.zustand, 'submitted', 'Der Schritt war schon aufgenommen.');
});

test('Gleichzeitige Schritte: Der zweite wird abgelehnt und bringt den fehlenden Eintrag mit', async () => {
  const { a, b } = await paar();
  const id = await visum(a, b);
  await ruhe(a.staat);
  b.staat.vorgaenge.handeln(id, 'ask', { daten: { question: 'Warum?' } });
  a.staat.vorgaenge.handeln(id, 'withdraw');
  await ruhe(a.staat);
  const v = a.staat.vorgaenge.vorgang(id);
  assert.deepEqual([v.stand.zustand, v.stand.nr, v.offen], ['question', 2, null]);
});

test('Ein unbeteiligter Partner kann einen Vorgang weder sehen noch anhalten', async () => {
  const { a, b, instanzen: [, , c] } = await paar('Fremd');
  await verbinden(b, c);
  const fremder = c.staat;
  const id = await visum(a, b);
  await ruhe(a.staat, b.staat);
  for (const staat of [a.staat, b.staat]) {
    const { stand } = staat.vorgaenge.vorgang(id);
    assert.equal(stand.zustand, 'submitted');
    const senden = (type, body) => einwurf(fremder, staat, type, body);
    const step = (base, rest) => schrittVon(fremder, { case: id, type: 'visa.application', action: 'withdraw', role: 'applicant', party: `${fremder.id}.state`, base, data: {}, ...rest });
    const entry = (seq, prev, schritt, status) => ({ entry: fremder.unterschreiben(TYP.eintrag, { mulink: '1.0', case: id, type: 'visa.application', version: 1, host: fremder.id, seq, prev, time: lesen(schritt, TYP.schritt).inhalt.time, status, step: schritt }) });
    const kopf = { seq: 1, digest: stand.kopf };
    assert.equal((await senden('case.step', { step: step(kopf) })).error.code, 'not_found');
    assert.deepEqual((await senden('case.sync', { case: id, after: 0 })).result, { known: false, entries: [] });
    const erster = entry(1, null, step(null, { action: 'open', title: 'Visum', parties: stand.beteiligte, data: { purpose: 'Reise', arrival: '2027-02-10' } }), 'submitted');
    const antworten = [];
    for (const body of [erster, entry(2, stand.kopf, step(kopf), 'withdrawn'), entry(9, stand.kopf, step(kopf), 'withdrawn')]) {
      const { error } = await senden('case.entry', body);
      antworten.push([error.code, error.details?.have]);
    }
    assert.deepEqual(antworten, [['conflict', undefined], ['gap', 0], ['gap', 0]], 'Er erfährt nicht, wie weit der Vorgang ist.');
    // Auf eine Lücke folgt immer eine Nachfrage. Bliebe sie hier aus, wüsste der Fremde, dass es den Vorgang gibt.
    const nachfragen = () => ausgang(staat, 'case.sync').filter((z) => z.an === fremder.id).map((z) => lesen(z.jws, TYP.nachricht).inhalt.body);
    assert.deepEqual(nachfragen(), [{ case: id, after: 0 }, { case: id, after: 0 }]);
    // Dasselbe gilt, wenn er den Vorgang in seiner Liste nennt, auch bei einem angehaltenen.
    const unbekannt = crypto.randomUUID();
    const nennt = (vorgang, digest) => {
      const vorher = nachfragen().length;
      staat.vorgaenge.antworten['case.list']({ an: fremder.id, stand: 'zugestellt', result: { cases: [{ case: vorgang, seq: 1, digest, host: fremder.id }] } });
      return nachfragen().slice(vorher);
    };
    for (const digest of ['a'.repeat(64), stand.kopf]) assert.deepEqual(nennt(id, digest), [{ case: id, after: 0 }]);
    staat.speicher.tun("UPDATE vorgaenge SET angehalten = 'Probe' WHERE id = ?", id);
    assert.deepEqual(nennt(id, stand.kopf), [{ case: id, after: 0 }]);
    staat.speicher.tun('UPDATE vorgaenge SET angehalten = NULL WHERE id = ?', id);
    assert.deepEqual(nennt(unbekannt, stand.kopf), [{ case: unbekannt, after: 0 }]);
    assert.deepEqual([staat.vorgaenge.vorgang(id).angehalten, staat.vorgaenge.vorgang(id).stand.nr], [null, 1]);
    const { error } = await senden('case.entry', { entry: fremder.unterschreiben(TYP.eintrag, { ...lesen(entry(9, stand.kopf, step(kopf, { case: unbekannt }), 'withdrawn').entry, TYP.eintrag).inhalt, case: unbekannt }) });
    assert.deepEqual([error.code, error.details.have, nachfragen().at(-1)], ['gap', 0, { case: unbekannt, after: 0 }]);
    // Seine Antwort auf die Nachfrage zählt nicht.
    fremder.empfang['case.sync'] = () => ({ known: true, entries: [erster.entry], head: { seq: 9, digest: stand.kopf } });
    await ruhe(staat);
    assert.deepEqual([nachfragen().length, staat.vorgaenge.vorgang(id).angehalten, staat.vorgaenge.vorgang(id).stand.nr], [7, null, 1]);
    assert.deepEqual(staat.speicher.alle('SELECT text FROM meldungen WHERE warnung = 1 AND text LIKE ?', `%${id}%`), []);
  }
});

test('Schlüsselwechsel und Widerruf: Partner prüfen weiter, Wartendes wird neu verpackt', async () => {
  const { a, b, uhr } = await paar();
  b.staat.schluesselWechseln();
  await ruhe(b.staat);
  assert.equal(a.staat.partner(b.staat.id).profil.keyLog.length, 2);

  await a.stopp();
  uhr.vor(2000);
  b.staat.speicher.zusammen(() => b.staat.versand.einreihen(a.staat.id, 'event.subscribe', { topics: ['news.*'] }));
  const id = await (async () => { // Ein eigener Schritt wartet, während der Schlüssel widerrufen wird.
    const definition = b.staat.arten['information.request'];
    const parties = { requester: [{ state: b.staat.id, ...b.staat.kurzform(b.staat.eigener('amt')) }], respondent: [{ state: a.staat.id, ...a.staat.kurzform(a.staat.eigener('amt')) }] };
    b.staat.teilnehmerFinden = async () => ({ ...parties.respondent[0], status: 'active' });
    const neu = await b.staat.vorgaenge.eroeffnen(definition.type, { als: 'amt', beteiligte: { respondent: ['egal'] }, daten: { subject: 'S', question: 'F', purpose: 'Z' } });
    delete b.staat.teilnehmerFinden;
    return neu;
  })();
  const alt = ausgang(b.staat, 'case.step')[0];
  const [{ jws: altesAbo }] = ausgang(b.staat, 'event.subscribe').slice(-1);
  b.staat.schluesselWechseln({ widerrufen: true });
  const neu = ausgang(b.staat, 'case.step')[0];
  assert.notEqual(neu.id, alt.id);
  assert.equal(b.staat.vorgaenge.vorgang(id).offen.nachricht, neu.id, 'Ein Rückzug hält auch die neue Nachricht an.');
  await a.start();
  await ruhe(b.staat);
  const abgelehnt = await abruf(`${a.staat.basis}/mulink/inbox`, { methode: 'POST', koerper: JSON.stringify({ message: altesAbo }), test: true });
  assert.equal(JSON.parse(abgelehnt.koerper).error.code, 'unknown_key', 'Der widerrufene Schlüssel gilt nicht mehr.');
  assert.equal(b.staat.vorgaenge.vorgang(id).stand.zustand, 'submitted');
  assert.equal(a.staat.partner(b.staat.id).profil.keyLog.length, 3);
});

test('Ereignisse: Abo, Sichtbarkeit, Rückzug, Anerkennung, Nachladen', async () => {
  const { a, b, uhr } = await paar();
  const { ereignisse } = b.staat;
  const erste = ereignisse.veroeffentlichen({ thema: 'news.article', titel: 'Hafen offen' });
  ereignisse.veroeffentlichen({ thema: 'news.article', titel: 'Nur für Partner', sichtbar: 'partners' });
  ereignisse.veroeffentlichen({ thema: 'exchange.listing', titel: 'nicht abonniert' });
  uhr.vor(1);
  ereignisse.veroeffentlichen({ thema: 'news.article', titel: 'Doch nicht', ersetzt: erste });
  ereignisse.veroeffentlichen({ thema: 'diplomacy.recognition', titel: 'Wir erkennen an', daten: { state: a.staat.id, status: 'recognized' } });
  await ruhe(b.staat);
  assert.deepEqual(a.staat.ereignisse.liste().map((e) => [e.inhalt.title, e.zurueckgezogen]).sort(), [['Doch nicht', false], ['Hafen offen', true], ['Nur für Partner', false], ['Wir erkennen an', false]]);
  assert.equal(a.staat.ereignisse.anerkennung(b.staat.id, a.staat.id), 'recognized');

  a.staat.speicher.tun('DELETE FROM ereignisse');
  assert.equal(await a.staat.ereignisse.nachladen(b.staat.id), 3, 'alles Öffentliche außer dem Zurückgezogenen');
  const seite = JSON.parse((await abruf(`${b.staat.basis}/mulink/events?limit=2&topic=news.*`, { test: true })).koerper);
  assert.equal(seite.events.length, 1);
});

test('Nachweis ohne Vorgang: zustellen, wiederholen, widerrufen', async () => {
  const { a, b } = await paar();
  await b.staat.nachweise.ausstellen({ als: 'amt', inhaber: `clara@${a.staat.adresse}`, art: 'certificate', titel: 'Segelschein', angaben: { grade: 'A' } });
  await ruhe(b.staat);
  const [n] = a.staat.nachweise.liste('clara');
  assert.equal(n.title, 'Segelschein');
  b.staat.speicher.zusammen(() => b.staat.nachweise.statusSetzen(b.staat.id, n.id, 'revoked'));
  await ruhe(b.staat);
  assert.equal(a.staat.nachweise.liste('clara')[0].status, 'revoked');
  b.staat.speicher.zusammen(() => b.staat.nachweise.statusSetzen(b.staat.id, n.id, 'valid'));
  assert.equal(b.staat.nachweise.liste()[0].status, 'revoked', 'Ein Widerruf ist endgültig.');
});

test('Rücksicherung: Der Protokollführer wartet auf den Abgleich und holt seine Einträge zurück', async () => {
  const { a, b } = await paar();
  const id = await visum(a, b);
  await ruhe(a.staat);
  b.staat.speicher.tun("INSERT OR REPLACE INTO einstellungen VALUES ('probe', '1')");
  b.staat.schliessen();
  await b.stopp();
  const sicherung = join(b.pfad, 'sicherung');
  copyFileSync(join(b.pfad, 'staat.sqlite'), sicherung);
  await b.start();
  b.staat.vorgaenge.handeln(id, 'ask', { daten: { question: 'Vor dem Absturz' } });
  await ruhe(b.staat);
  b.staat.schliessen();
  await b.stopp();
  copyFileSync(sicherung, join(b.pfad, 'staat.sqlite'));
  await b.start();
  assert.equal(b.staat.vorgaenge.vorgang(id).stand.nr, 1);

  b.staat.vorgaenge.ruecksicherung();
  a.staat.vorgaenge.handeln(id, 'answer', { daten: { answer: 'Darum' } });
  await a.staat.versand.zustellen();
  assert.equal(a.staat.vorgaenge.vorgang(id).stand.nr, 2, 'Der Schritt wartet mit unavailable.');
  await ruhe(b.staat, a.staat);
  assert.equal(b.staat.vorgaenge.vorgang(id).stand.nr, 3);
  assert.equal(a.staat.vorgaenge.vorgang(id).stand.kopf, b.staat.vorgaenge.vorgang(id).stand.kopf);
  assert.equal(a.staat.vorgaenge.vorgang(id).angehalten, null);
});

test('Fristen löst der Protokollführer aus', async () => {
  const { a, b, uhr } = await paar();
  const morgen = new Date(Date.now() + 86400_000).toISOString().slice(0, 10);
  const id = await b.staat.vorgaenge.eroeffnen('document.delivery', { als: 'amt', beteiligte: { recipient: [`clara@${a.staat.adresse}`] }, daten: { kind: 'summons', name: 'Ladung', text: 'Bitte kommen.', replyUntil: morgen } });
  await ruhe(b.staat);
  b.staat.vorgaenge.fristen();
  assert.equal(b.staat.vorgaenge.vorgang(id).stand.zustand, 'served');
  uhr.vor(3 * 86400);
  a.staat.vorgaenge.fristen();
  b.staat.vorgaenge.fristen();
  await ruhe(b.staat);
  assert.equal(a.staat.vorgaenge.vorgang(id).stand.zustand, 'lapsed');
});

test('Eigene Vorgangsart mit Namensraum über cases.generic', async () => {
  const { a, b } = await paar();
  const definition = { type: 'fischerei.example:quota.request', version: 3, title: 'Fangquote', roles: { a: { title: 'Antragsteller' }, b: { title: 'Amt' } }, opener: 'a', host: 'b',
    states: { neu: { title: 'Neu' }, fertig: { title: 'Fertig', final: true } },
    actions: { open: { title: 'Beantragen', to: 'neu', fields: [{ name: 'tonnen', type: 'decimal', title: 'Tonnen', required: true, max: '0.5' }] }, ok: { title: 'Genehmigen', by: ['b'], from: ['neu'], to: 'fertig' } } };
  const auftrag = (tonnen, art = definition) => a.staat.vorgaenge.eroeffnen(definition.type, { als: 'clara', beteiligte: { b: [`amt@${b.staat.adresse}`] }, daten: { tonnen }, definition: art });
  await assert.rejects(auftrag('0.50000001'), code('invalid_data'));
  await assert.rejects(auftrag('0.5', { ...definition, host: 'c' }), code('invalid_data'));
  const id = await auftrag('0.50000000');
  await ruhe(a.staat);
  b.staat.vorgaenge.handeln(id, 'ok');
  await ruhe(b.staat);
  assert.equal(a.staat.vorgaenge.vorgang(id).stand.zustand, 'fertig');
  assert.ok(belegPruefen(a.staat.vorgaenge.beleg(id), { arten: {}, schemas: a.staat.schemas }).gueltig);
});

test('Umzug auf einen neuen Server: Partner folgen, der alte Server handelt nicht mehr', async () => {
  const { a, b } = await paar();
  const id = await visum(a, b);
  await ruhe(a.staat);
  const alt = b.staat.adresse;
  await b.stopp();
  b.staat.schliessen();
  const port = await freierPort();
  const pfad = ordner();
  cpSync(b.pfad, pfad, { recursive: true });
  const neu = oeffnen(pfad, b.umgebung);
  neu.speicher.merken('adresse', `127.0.0.1:${port}`);
  neu.vorgaenge.ruecksicherung();
  const server = await serverStarten(neu, { port });
  spaeter(() => { server.closeAllConnections(); server.close(); });

  const alter = await b.start();
  alter.speicher.zusammen(() => {
    alter.speicher.merken('status', 'moved');
    alter.speicher.merken('nachfolger', neu.adresse);
    alter.profilErneuern();
  });
  assert.throws(() => alter.vorgaenge.handeln(id, 'ask', { daten: { question: 'x' } }), code('not_connected'));

  // Nord weiß noch nichts vom Umzug. Der alte Server antwortet mit unavailable, sein Profil nennt den neuen.
  a.staat.vorgaenge.handeln(id, 'withdraw');
  await a.staat.versand.zustellen();
  assert.equal(a.staat.partner(b.staat.id).profil.address, neu.adresse);
  await ruhe(neu, a.staat);
  assert.equal(a.staat.vorgaenge.vorgang(id).stand.zustand, 'withdrawn');
  assert.equal(neu.vorgaenge.vorgang(id).stand.zustand, 'withdrawn');
  assert.notEqual(alt, neu.adresse);
});

test('Fremde Adresse im eigenen Profil, Sperre, Ende der Verbindung, Schließung', async () => {
  const { a, b, instanzen: [, , c] } = await paar('West');
  c.staat.speicher.merken('adresse', b.staat.adresse); // West schmückt sich mit der Adresse von Sued.
  c.staat.profilErneuern();
  await assert.rejects(a.staat.auffinden(`127.0.0.1:${c.port}`), code('conflict'));
  c.staat.bekanntgeben();
  await ruhe(c.staat);
  assert.equal(JSON.parse(ausgang(c.staat, 'state.updated')[0].fehler).code, 'invalid_signature');

  b.staat.sperren(a.staat.id);
  await a.staat.post.senden({ von: 'clara', an: [`amt@${b.staat.adresse}`], betreff: 'x', text: 'x' });
  await ruhe(a.staat);
  assert.equal(JSON.parse(ausgang(a.staat, 'mail.send')[0].fehler).code, 'blocked');
  b.staat.sperren(a.staat.id, false);
  await a.staat.post.senden({ von: 'clara', an: [`amt@${b.staat.adresse}`], betreff: 'x', text: 'x' });
  await ruhe(a.staat);
  assert.equal(JSON.parse(ausgang(a.staat, 'mail.send')[1].fehler).code, 'not_connected');

  a.staat.trennen(b.staat.id, 'Auf Wiedersehen');
  await ruhe(a.staat);
  await a.staat.verbinden(b.staat.adresse);
  await ruhe(a.staat);
  b.staat.annehmen(a.staat.id);
  await ruhe(b.staat);
  assert.equal(a.staat.partner(b.staat.id).stand, 'connected');

  b.staat.speicher.merken('status', 'closed');
  b.staat.profilErneuern();
  b.staat.bekanntgeben();
  await ruhe(b.staat);
  await assert.rejects(visum(a, b), code('not_connected'));
});

test('HTTP: Köpfe, Methoden, Grenzen, unbekannte Wege', async () => {
  const { b } = await paar();
  const { basis } = b.staat;
  const host = await fetch(`${basis}/.well-known/mulink.json`);
  assert.deepEqual([host.status, host.headers.get('access-control-allow-origin'), host.headers.get('cache-control')], [200, '*', 'public, max-age=60']);
  assert.equal(b.staat.schemas.fehler('host-document', await host.json()), null);
  const fehler = async (antwort) => [antwort.status, (await antwort.json()).error.code];
  assert.deepEqual(await fehler(await fetch(`${basis}/mulink/inbox`)), [400, 'invalid_request']);
  assert.deepEqual(await fehler(await fetch(`${basis}/mulink/inbox`, { method: 'POST', body: '[]' })), [400, 'invalid_request']);
  assert.deepEqual(await fehler(await fetch(`${basis}/mulink/inbox`, { method: 'POST', body: '{"message":' })), [400, 'invalid_request']);
  assert.deepEqual(await fehler(await fetch(`${basis}/mulink/entities?name=niemand`)), [404, 'not_found']);
  assert.deepEqual(await fehler(await fetch(`${basis}/mulink/status?id=5`)), [400, 'invalid_request']);
  const unbekannt = await (await fetch(`${basis}/mulink/status?id=${crypto.randomUUID()}`)).json();
  assert.equal(lesen(unbekannt.status, TYP.status).inhalt.status, 'unknown');
  const gross = await fetch(`${basis}/mulink/inbox`, { method: 'POST', body: 'x'.repeat(4 * 1024 * 1024 + 1) }).catch(() => null);
  if (gross) assert.equal(gross.status, 413);
  assert.equal(staatsadresse(b.staat.adresse), b.staat.adresse);
  assert.match(await (await fetch(basis)).text(), /Amt Sued/);
});
