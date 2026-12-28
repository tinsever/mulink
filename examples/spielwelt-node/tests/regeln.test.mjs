// Regeln gegen Fehler und Missbrauch: Jede Prüfung schickt etwas, das ein ehrlicher Staat nie schicken würde.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { aktePasst, ANFANG, auswerten, beschreibungPruefen } from '../lib/auswertung.mjs';
import { belegPruefen } from '../lib/beleg.mjs';
import { Fehler } from '../lib/fehler.mjs';
import { lesen, schluesselpaar, TYP, unterschreiben } from '../lib/jws.mjs';
import { ohne, sha256, zeittext } from '../lib/werte.mjs';
import { antwort, ausgang, code, einwurf, instanz, letzte, paar, ruhe, schrittVon, verbinden, visum } from './hilfe.mjs';

const TAG = 86400;
const warnungen = (staat, muster) => staat.speicher.alle('SELECT text FROM meldungen WHERE warnung = 1').filter(({ text }) => muster.test(text)).length;
const abgelehnt = async (quittung, erwartet, feld) => {
  const { error } = await quittung;
  assert.equal(error?.code, erwartet, JSON.stringify(error));
  if (feld) assert.equal(error.details.field, feld);
};

/** Ein Visumantrag von Clara bei Sued. Dazu die Bausteine, um Schritte und Einträge von Hand zu schreiben. */
async function antrag() {
  const p = await paar();
  p.uhr.vor(2000);
  const id = await visum(p.a, p.b);
  await ruhe(p.a.staat);
  const { stand } = p.a.staat.vorgaenge.vorgang(id);
  const { state: _, ...clara } = stand.beteiligte.applicant[0];
  const schritt = (rest) => schrittVon(p.a.staat, { case: id, type: 'visa.application', action: 'withdraw', role: 'applicant', party: clara.id, base: { seq: 1, digest: stand.kopf }, data: {}, ...rest });
  const eintrag = (step, rest) => p.b.staat.unterschreiben(TYP.eintrag, { mulink: '1.0', case: id, type: 'visa.application', version: 1, host: p.b.staat.id, seq: 2, prev: stand.kopf, time: zeittext(p.b.staat.uhr()), status: 'withdrawn', step, ...rest });
  return { ...p, id, stand, clara, schritt, eintrag };
}

test('Posteingang: Die Form zählt vor dem Empfänger, ohne Profil geht nichts', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  await abgelehnt(einwurf(a, b, 'mail.send', {}, { to: a.id, time: 'gestern' }), 'invalid_request');
  await abgelehnt(einwurf(a, b, 'mail.send', [], { to: a.id }), 'invalid_request');
  await abgelehnt(einwurf(a, b, 'mail.send', {}, { to: a.id }), 'unknown_recipient');
  await abgelehnt(einwurf(a, b, 'state.updated', {}), 'invalid_request');
});

test('Posteingang: Eine Nachricht läuft höchstens 60 Tage', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const frist = (sekunden, rest) => einwurf(a, b, 'case.list', {}, { time: zeittext(a.uhr() - 5), expires: zeittext(a.uhr() - 5 + sekunden), ...rest });
  assert.equal((await frist(60 * TAG)).status, 'accepted');
  await abgelehnt(frist(60 * TAG + 1), 'invalid_request');
  await abgelehnt(frist(60 * TAG + 1, { to: a.id }), 'invalid_request');
  a.speicher.zusammen(() => a.versand.einreihen(b.id, 'case.list', {}));
  const { time, expires } = lesen(ausgang(a, 'case.list').at(-1).jws, TYP.nachricht).inhalt;
  assert.equal((Date.parse(expires) - Date.parse(time)) / 1000, 30 * TAG);
});

test('Drosselung: Unverbundene haben eine eigene, kleine Grenze', async () => {
  const { a: { staat: a }, b: { staat: b }, uhr } = await paar();
  uhr.vor(600 - (a.uhr() % 600)); // Beginn eines neuen Fensters. Die Anfrage zur Verbindung zählt nicht mehr mit.
  for (let i = 0; i < 40; i++) assert.equal((await einwurf(a, b, 'case.list', {})).status, 'accepted');
  b.trennen(a.id);
  const codes = [];
  for (let i = 0; i < 31; i++) codes.push((await einwurf(a, b, 'case.list', {})).error.code);
  assert.deepEqual([codes[0], codes[29], codes[30]], ['not_connected', 'not_connected', 'rate_limited']);
  assert.equal(b.speicher.eine("SELECT count(*) AS n FROM eingang WHERE typ = 'case.list'").n, 40, 'Abgelehntes wird nicht gespeichert.');
  b.sperren(a.id);
  await abgelehnt(einwurf(a, b, 'case.list', {}), 'rate_limited');
  uhr.vor(600);
  await abgelehnt(einwurf(a, b, 'case.list', {}), 'blocked');
});

test('Versand: Ein Lebenszeichen weckt Wartendes, außer nach rate_limited', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  for (const [grund, stand] of [['unavailable', 'zugestellt'], ['rate_limited', 'wartet']]) {
    const id = a.speicher.zusammen(() => a.versand.einreihen(b.id, 'case.list', {}));
    a.speicher.tun("UPDATE ausgang SET versuche = 1, naechster = naechster + 600, fehler = ? WHERE id = ?", JSON.stringify({ code: grund }), id);
    await einwurf(b, a, 'case.list', {});
    await a.versand.zustellen();
    assert.equal(a.speicher.eine('SELECT stand FROM ausgang WHERE id = ?', id).stand, stand, grund);
  }
});

test('Unter der Adresse des Partners meldet sich ein anderer Staat: Es geht nichts hinaus', async () => {
  const { a, b, uhr, stoerung } = await paar();
  await b.stopp();
  const dieb = await instanz('Dieb', { port: b.port, umgebung: b.umgebung });
  let verschickt = 0;
  stoerung.Nord = (anfrage, weiter) => { if (anfrage.methode === 'POST') verschickt++; return weiter(); };
  uhr.vor(3601);
  for (const titel of ['Geheim', 'Auch geheim']) a.staat.ereignisse.veroeffentlichen({ thema: 'news.article', titel });
  await ruhe(a.staat);
  uhr.vor(31);
  await ruhe(a.staat);
  assert.equal(verschickt, 0);
  assert.deepEqual(ausgang(a.staat, 'event.publish').map((z) => [z.stand, z.versuche]), [['wartet', 2], ['wartet', 2]]);
  assert.equal(warnungen(a.staat, /meldet sich nicht mehr Sued/), 1, 'eine Warnung, nicht eine je Versuch');

  await dieb.stopp();
  await b.start();
  uhr.vor(121);
  await ruhe(a.staat);
  assert.deepEqual(b.staat.ereignisse.liste().map((e) => e.inhalt.title).sort(), ['Auch geheim', 'Geheim']);
});

test('Widerrufener Schlüssel: Neue Schritte zählen nicht mehr, auch nicht rückdatiert', async () => {
  const { a, b, uhr, schritt, eintrag, id } = await antrag();
  const alt = schritt();
  a.staat.schluesselWechseln({ widerrufen: true });
  await ruhe(a.staat);
  assert.equal(b.staat.partner(a.staat.id).profil.keyLog.length, 2);
  await abgelehnt(einwurf(a.staat, b.staat, 'case.step', { step: alt }), 'unknown_key');

  // Der Protokollführer nimmt den gestohlenen Schritt trotzdem auf, zu spät oder rückdatiert.
  const zeitpunkt = b.staat.uhr();
  await abgelehnt(einwurf(b.staat, a.staat, 'case.entry', { entry: eintrag(alt, { time: zeittext(zeitpunkt - 700) }) }), 'invalid_signature');
  uhr.vor(700);
  const spaet = eintrag(alt);
  await abgelehnt(einwurf(b.staat, a.staat, 'case.entry', { entry: spaet }), 'invalid_signature');
  assert.deepEqual([a.staat.vorgaenge.vorgang(id).angehalten, a.staat.vorgaenge.vorgang(id).stand.nr], [null, 1]);
  const beleg = { ...a.staat.vorgaenge.beleg(id), entries: [a.staat.vorgaenge.eintraege(id)[0].jws, spaet], keyLogs: { [a.staat.id]: a.staat.akte, [b.staat.id]: b.staat.akte } };
  const pruefen = (datei) => belegPruefen(datei, { arten: a.staat.arten, schemas: a.staat.schemas });
  assert.match(pruefen(beleg).probleme.join(), /nach dem Widerruf/);

  // Ein Eintrag aus der Zeit vor dem Widerruf gilt weiter.
  const rechtzeitig = eintrag(alt, { time: zeittext(zeitpunkt) });
  assert.equal((await einwurf(b.staat, a.staat, 'case.entry', { entry: rechtzeitig })).status, 'accepted');
  assert.deepEqual(pruefen({ ...beleg, entries: [beleg.entries[0], rechtzeitig] }).probleme, []);
});

test('Ausgemusterter Schlüssel, später widerrufen: Rechtzeitig aufgenommene Schritte bleiben gültig', async () => {
  const { a, b, uhr, stand, schritt, eintrag, id } = await antrag();
  const alt = schritt();
  const beginn = a.staat.uhr();
  a.staat.schluesselWechseln();
  uhr.vor(5000);
  a.staat.schluesselWechseln({ widerrufen: true, fruehere: true });
  const [k1, k2, k3] = lesen(a.staat.akte.at(-1), TYP.akte).inhalt.keys;
  assert.deepEqual([k1.status, k1.until, k2.status, k3.status], ['revoked', zeittext(beginn), 'revoked', 'active'], 'Das Ende des alten Schlüssels bleibt stehen.');
  await ruhe(a.staat);
  assert.equal(b.staat.partner(a.staat.id).profil.keyLog.length, 3);
  await abgelehnt(einwurf(a.staat, b.staat, 'case.step', { step: alt }), 'unknown_key');

  // Entscheidend ist, wann der Widerruf in die Akte kam, nicht das Ende des Schlüssels.
  const kurzVorher = zeittext(beginn + 2000);
  uhr.vor(700);
  const [zuSpaet, rechtzeitig] = [eintrag(alt), eintrag(alt, { time: kurzVorher })];
  await abgelehnt(einwurf(b.staat, a.staat, 'case.entry', { entry: zuSpaet }), 'invalid_signature');
  const beleg = (entry, akte = a.staat.akte) => ({ ...a.staat.vorgaenge.beleg(id), entries: [a.staat.vorgaenge.eintraege(id)[0].jws, entry], keyLogs: { [a.staat.id]: akte, [b.staat.id]: b.staat.akte } });
  assert.equal((await einwurf(b.staat, a.staat, 'case.entry', { entry: rechtzeitig })).status, 'accepted');
  assert.equal(stand.nr + 1, a.staat.vorgaenge.vorgang(id).stand.nr);

  const pruefen = (datei, bekannt) => belegPruefen(datei, { arten: a.staat.arten, schemas: a.staat.schemas, bekannt });
  assert.deepEqual(pruefen(beleg(rechtzeitig)).probleme, []);
  assert.match(pruefen(beleg(zuSpaet)).probleme.join(), /nach dem Widerruf/);
  // Kennt die Datei den Widerruf nicht, zählt die eigene, längere Akte.
  const kurz = a.staat.akte.slice(0, 2);
  assert.deepEqual(pruefen(beleg(zuSpaet, kurz)).probleme, []);
  assert.match(pruefen(beleg(zuSpaet, kurz), (staat) => staat === a.staat.id && a.staat.akte).probleme.join(), /nach dem Widerruf/);
  const { probleme, hinweise } = pruefen(beleg(rechtzeitig, kurz), (staat) => staat === a.staat.id && a.staat.akte);
  assert.deepEqual([probleme.length, hinweise.some((h) => /später widerrufen/.test(h))], [0, true]);
});

test('Schlüssel des Verfassers bekannt, aber zum Zeitpunkt des Schritts nicht gültig: Warten hilft nicht', async () => {
  const { a: { staat: a }, b: { staat: b }, id, schritt, eintrag } = await antrag();
  await abgelehnt(einwurf(b, a, 'case.entry', { entry: eintrag(schritt({ time: zeittext(a.uhr() - 3000) })) }), 'unknown_key');
  assert.deepEqual([a.vorgaenge.vorgang(id).stand.nr, a.vorgaenge.vorgang(id).angehalten], [1, null]);
});

test('Protokollführer: Welche Ablehnung eines Eintrags den Vorgang anhält', async () => {
  const { a: { staat: a }, b: { staat: b }, uhr, id } = await antrag();
  const ablehnen = (code, stand = 'abgelehnt') => b.speicher.zusammen(() => {
    b.speicher.tun('UPDATE vorgaenge SET angehalten = NULL');
    b.vorgaenge.antworten['case.entry']({ an: a.id, stand, fehler: { code, message: 'Probe' }, bezug: { vorgang: id, nr: 1 } });
    return b.vorgaenge.vorgang(id).angehalten !== null;
  });
  for (const code of ['conflict', 'invalid_transition', 'invalid_data', 'invalid_request', 'invalid_signature', 'unknown_key', 'not_allowed']) {
    assert.deepEqual([code, ablehnen(code), ablehnen(code, 'aufgegeben')], [code, true, false], 'Nur eine unterschriebene Ablehnung zählt.');
  }
  for (const code of ['unsupported', 'rejected_by_policy', 'unknown_recipient', 'not_connected', 'too_large']) assert.deepEqual([code, ablehnen(code)], [code, false]);

  // Über die Leitung: Ein unterschriebenes unknown_key zählt sofort. Ohne Unterschrift ist vielleicht nur das Profil veraltet.
  ablehnen('unsupported');
  a.empfang['case.entry'] = () => { throw new Fehler('unknown_key', 'Probe'); };
  b.vorgaenge.handeln(id, 'ask', { daten: { question: 'Warum?' } });
  await ruhe(b);
  assert.deepEqual([ausgang(b, 'case.entry').at(-1).stand, b.vorgaenge.vorgang(id).angehalten !== null], ['abgelehnt', true]);
  a.posteingang.annehmen = async () => ({ status: 401, koerper: { error: { code: 'unknown_key', message: 'Probe', temporary: false } } });
  b.speicher.zusammen(() => b.versand.einreihen(a.id, 'case.list', {}));
  await ruhe(b);
  assert.deepEqual([ausgang(b, 'case.list').at(-1).stand, ausgang(b, 'case.list').at(-1).versuche], ['wartet', 1]);
  for (let i = 0; i < 6; i++) {
    uhr.vor(1801);
    await ruhe(b);
  }
  assert.deepEqual([ausgang(b, 'case.list').at(-1).stand, ausgang(b, 'case.list').at(-1).versuche], ['aufgegeben', 4], 'Der fünfte Versuch ist der letzte.');
});

test('Unbekannter Verfasser: Der Eintrag wartet, bis seine Unterschrift geprüft ist', async () => {
  const { a, b, uhr, stoerung, instanzen: [, , c] } = await paar('Ost');
  const id = await a.staat.vorgaenge.eroeffnen('treaty', { als: 'staat', beteiligte: { party: [b.staat.adresse, c.staat.adresse] }, daten: { name: 'Fischerei', text: 'Alle dürfen fischen.' } });
  await ruhe(a.staat);
  stoerung.Sued = (anfrage, weiter) => { if (anfrage.url.includes(c.staat.adresse)) throw new Error('nicht erreichbar'); return weiter(); };
  c.staat.vorgaenge.handeln(id, 'agree');
  await ruhe(c.staat, a.staat);
  const stand = () => { const v = b.staat.vorgaenge.vorgang(id); return [v.stand.nr, v.angehalten]; };
  assert.deepEqual(stand(), [1, null]);
  assert.equal(JSON.parse(ausgang(a.staat, 'case.entry').at(-1).fehler).code, 'unavailable');

  // Fragt Sued selbst nach, fehlt der Schlüssel genauso. Sued versucht es später noch einmal.
  a.staat.speicher.tun("UPDATE ausgang SET stand = 'eingestellt' WHERE stand = 'wartet'");
  b.staat.speicher.zusammen(() => b.staat.vorgaenge.nachfragen(id, a.staat.id));
  await ruhe(b.staat);
  assert.deepEqual(stand(), [1, null]);
  assert.deepEqual(ausgang(b.staat, 'case.sync').map((z) => z.stand), ['zugestellt', 'wartet']);
  stoerung.Sued = undefined;
  uhr.vor(601);
  await ruhe(b.staat);
  assert.deepEqual(stand(), [2, null]);

  // Die Abstände wachsen, bleiben aber bei höchstens einem Tag. Wer einen Dritten nennt, nennt auch seine Adresse.
  const abstand = (versuch) => b.staat.speicher.zusammen(() => {
    b.staat.speicher.tun("UPDATE ausgang SET stand = 'eingestellt' WHERE stand = 'wartet'");
    b.staat.vorgaenge.nachfragen(id, a.staat.id, { versuch });
    return ausgang(b.staat, 'case.sync').at(-1).naechster - b.staat.uhr();
  });
  assert.deepEqual([1, 2, 3, 8, 9, 40].map(abstand), [600, 1200, 2400, 76800, TAG, TAG]);
  assert.deepEqual(b.staat.vorgaenge.vorgang(id).stand.beteiligte.party.map((x) => x.address), [a, b, c].map(({ staat }) => `staat@${staat.adresse}`));
});

test('Protokollführer: anderer Stand beim Absender, fehlende Rolle, fremder Handelnder', async () => {
  const { a: { staat: a }, b: { staat: b }, id, stand, clara, schritt, eintrag } = await antrag();
  const { result, error } = await einwurf(a, b, 'case.step', { step: schritt({ base: { seq: 1, digest: 'a'.repeat(64) } }) });
  assert.deepEqual([error.code, result.entries.map((jws) => sha256(jws))], ['conflict', [stand.kopf]], 'Er schickt seine Fassung von Eintrag 1 mit.');

  const oeffnen = { case: crypto.randomUUID(), action: 'open', base: null, title: 'Visum', data: { purpose: 'Reise', arrival: '2027-02-10' } };
  await abgelehnt(einwurf(a, b, 'case.step', { step: schritt({ ...oeffnen, parties: { applicant: stand.beteiligte.applicant } }) }), 'invalid_data', 'parties');
  const fremder = { id: `${b.id}.state`, name: 'Sued' };
  await abgelehnt(einwurf(a, b, 'case.step', { step: schritt({ actor: fremder }) }), 'invalid_data', 'actor.id');
  await abgelehnt(einwurf(b, a, 'case.entry', { entry: eintrag(schritt({ actor: fremder })) }), 'invalid_data', 'actor.id');

  const mail = (von, actor) => ({ mail: { id: crypto.randomUUID(), from: { id: von, name: 'Clara', ...(actor && { actor }) }, to: [fremder], subject: 'S', text: 'T', sentAt: zeittext(a.uhr()) }, recipients: [fremder.id] });
  await abgelehnt(einwurf(a, b, 'mail.send', mail(clara.id, fremder)), 'invalid_data', 'mail.from.actor.id');
  await abgelehnt(einwurf(a, b, 'mail.send', mail(fremder.id)), 'not_allowed');
  const event = a.unterschreiben(TYP.ereignis, { mulink: '1.0', id: crypto.randomUUID(), topic: 'news.article', origin: a.id, source: { id: `${a.id}.state`, name: 'Nord', actor: fremder }, time: zeittext(a.uhr()), title: 'T', visibility: 'public', data: {} });
  await abgelehnt(einwurf(a, b, 'event.publish', { event }), 'invalid_data', 'source.actor.id');
  assert.equal(b.vorgaenge.vorgang(id).stand.nr, 1);
});

test('Adresse eines Dritten: Der Protokollführer verlangt sie, ein Beteiligter nicht', async () => {
  const { a: { staat: a }, b: { staat: b }, instanzen: [, , { staat: c }] } = await paar('Ost');
  await verbinden({ staat: b }, { staat: c });
  const definition = { type: 'fischerei.example:quota.shared', version: 1, title: 'Geteilte Quote', roles: { a: { title: 'Antragsteller' }, b: { title: 'Amt' }, c: { title: 'Nachbar' } }, opener: 'a', host: 'b',
    states: { neu: { title: 'Neu', final: true } }, actions: { open: { title: 'Beantragen', to: 'neu' } } };
  const glied = (staat, name, address) => ({ ...ohne(staat.kurzform(staat.eigener(name)), 'address'), state: staat.id, ...(address !== undefined && { address }) });
  const antrag = (dritter, amt = `amt@${b.adresse}`, eigene = `clara@${a.adresse}`) => schrittVon(a, { case: crypto.randomUUID(), type: definition.type, action: 'open', role: 'a', party: a.eigener('clara').id, base: null, title: 'Quote', data: {}, definition,
    parties: { a: [glied(a, 'clara', eigene)], b: [glied(b, 'amt', amt)], c: [glied(c, 'staat', dritter)] } });
  for (const falsch of [undefined, 'Ost', 5, `staat@${c.adresse}/..`, `staat@${'x'.repeat(201)}`]) {
    await abgelehnt(einwurf(a, b, 'case.step', { step: antrag(falsch) }), 'invalid_data', 'parties');
    // Hat ein anderer Protokollführer ihn aufgenommen, nimmt ein Beteiligter den Eintrag trotzdem an.
    const step = antrag(falsch);
    const { case: id } = lesen(step, TYP.schritt).inhalt;
    const entry = b.unterschreiben(TYP.eintrag, { mulink: '1.0', case: id, type: definition.type, version: 1, host: b.id, seq: 1, prev: null, time: zeittext(b.uhr()), status: 'neu', step });
    assert.equal((await einwurf(b, c, 'case.entry', { entry })).status, 'accepted');
    assert.equal(c.anzeige(c.vorgaenge.vorgang(id).stand.beteiligte.c[0]), `Ost (${c.adresse})`);
    assert.equal(belegPruefen(c.vorgaenge.beleg(id), { arten: c.arten, schemas: c.schemas }).gueltig, true);
  }
  assert.equal(b.vorgaenge.liste().length, 0);
  // Beim Staat des Verfassers und beim Protokollführer hängt nichts davon ab.
  for (const adresse of [undefined, 'Quatsch']) assert.equal((await einwurf(a, b, 'case.step', { step: antrag(`staat@${c.adresse}`, adresse, adresse) })).status, 'accepted');
  await ruhe(b);
  assert.equal(c.vorgaenge.liste().length, 7);
});

test('Neue Adresse im Profil: Dort liegt ein Hostdokument, aber ohne Staat unter dieser Adresse', async () => {
  const { a: { staat: a }, b: { staat: b }, stoerung } = await paar();
  const { staat: neu } = await instanz('Neu');
  const dokument = (states) => { stoerung.Sued = (anfrage, weiter) => (new URL(anfrage.url).pathname === '/.well-known/mulink.json' ? antwort(200, { mulink: '1.0', software: { name: 'x', version: '1' }, states }) : weiter()); };
  const [eintrag] = a.hostdokument().states;
  const anfragen = async (staat, typ, address) => {
    const profile = staat.unterschreiben(TYP.profil, { ...lesen(staat.profil, TYP.profil).inhalt, revision: 9000, address });
    return (await einwurf(staat, b, typ, { address, profile })).error;
  };
  for (const [staat, typ] of [[neu, 'link.request'], [a, 'state.updated']]) {
    dokument([]);
    assert.deepEqual([(await anfragen(staat, typ, 'leer.example')).code, (await anfragen(staat, typ, 'leer.example')).temporary], ['unavailable', true]);
    dokument(['eins', 'zwei'].map((name) => ({ ...eintrag, address: `host.example/${name}`, default: false })));
    assert.equal((await anfragen(staat, typ, 'host.example')).code, 'unavailable', 'mehrere Staaten, keiner ist der Standard');
    dokument([eintrag]);
    assert.equal((await anfragen(staat, typ, 'host.example/drei')).code, 'unavailable', 'nur ein anderer Pfad');
    dokument([{ ...b.hostdokument().states[0], address: 'host.example/drei' }]);
    assert.equal((await anfragen(staat, typ, 'host.example/drei')).code, 'invalid_signature', 'dort meldet sich ein anderer');
  }
  assert.equal(b.partner(a.id).profil.address, a.adresse);
  assert.equal(b.kennt(neu.id), false);
});

test('Eintrag aus der Zukunft und zwei Fassungen: Nur der zweite Eintrag des Protokollführers hält an', async () => {
  const { a: { staat: a }, b: { staat: b }, id, schritt, eintrag } = await antrag();
  await abgelehnt(einwurf(b, a, 'case.entry', { entry: eintrag(schritt(), { time: zeittext(b.uhr() + 700) }) }), 'invalid_request');
  const liste = (digest) => a.vorgaenge.antworten['case.list']({ an: b.id, stand: 'zugestellt', result: { cases: [{ case: id, seq: 1, digest, host: b.id }] } });
  a.speicher.zusammen(() => liste('a'.repeat(64)));
  assert.equal(lesen(ausgang(a, 'case.sync').at(-1).jws, TYP.nachricht).inhalt.body.after, 0, 'fragt ab der strittigen Nummer');
  await ruhe(a);
  assert.equal(a.vorgaenge.vorgang(id).angehalten, null, 'Die Behauptung allein genügt nicht.');

  // Jetzt hat Sued wirklich eine zweite Fassung von Eintrag 1 unterschrieben.
  const erster = b.vorgaenge.eintraege(id)[0];
  const zweite = b.unterschreiben(TYP.eintrag, { ...lesen(erster.jws, TYP.eintrag).inhalt, time: zeittext(b.uhr() + 1) });
  b.speicher.tun('UPDATE eintraege SET jws = ?, digest = ? WHERE vorgang = ?', zweite, sha256(zweite), id);
  a.speicher.zusammen(() => liste(sha256(zweite)));
  await ruhe(a);
  assert.match(a.vorgaenge.vorgang(id).angehalten, /zwei unterschriebene Fassungen/);
  assert.equal(a.vorgaenge.eintraege(id)[0].digest, erster.digest, 'Der erste bleibt.');
  await abgelehnt(einwurf(b, a, 'case.entry', { entry: eintrag(schritt()) }), 'conflict');
});

test('Rückzug: Nur der Protokollführer kann ihn bestätigen', async () => {
  const { a, stoerung, b, instanzen: [, , c] } = await paar('Ost');
  stoerung.Nord = async (anfrage, weiter) => { if (anfrage.methode === 'POST') throw new Error('keine Leitung'); return weiter(); };
  const id = await visum(a, b);
  const { offen } = a.staat.vorgaenge.vorgang(id);
  const antwort = (an) => a.staat.speicher.zusammen(() => a.staat.vorgaenge.antworten['case.sync']({ an, stand: 'zugestellt', result: { known: false, entries: [], withdrawn: true }, bezug: { vorgang: id, withdraw: offen.schritt, after: 0 } }));
  antwort(c.staat.id);
  assert.ok(a.staat.vorgaenge.vorgang(id).offen);
  antwort(b.staat.id);
  assert.equal(a.staat.vorgaenge.vorgang(id).offen, null);
});

test('Eigener Antrag ohne Bestätigung: Wer darin genannt ist, darf die Einträge bringen, ein Fremder nicht', async () => {
  const { a: { staat: a }, b: { staat: b }, instanzen: [, , { staat: c }, { staat: d }], stoerung } = await paar('Ost', 'West');
  await verbinden({ staat: b }, { staat: c });
  const definition = { type: 'fischerei.example:quota.shared', version: 1, title: 'Geteilte Quote', roles: { a: { title: 'Antragsteller' }, b: { title: 'Amt' }, c: { title: 'Nachbar' } }, opener: 'a', host: 'b',
    states: { neu: { title: 'Neu', final: true } }, actions: { open: { title: 'Beantragen', to: 'neu' } } };
  // Die Antwort des Protokollführers geht verloren. Der Nachbar hat den Eintrag schon.
  stoerung.Nord = async (anfrage, weiter) => { const r = await weiter(); if (anfrage.methode === 'POST') throw new Error('Antwort verloren'); return r; };
  const id = await a.vorgaenge.eroeffnen(definition.type, { als: 'clara', beteiligte: { b: [`amt@${b.adresse}`], c: [c.adresse] }, definition });
  await ruhe(a, b);
  stoerung.Nord = undefined;
  assert.deepEqual([a.vorgaenge.vorgang(id).stand.nr, c.vorgaenge.vorgang(id).stand.nr], [0, 1]);
  const { jws, digest } = c.vorgaenge.eintraege(id)[0];
  d.empfang['case.sync'] = () => ({ known: true, entries: [jws], head: { seq: 1, digest } });
  for (const [staat, nr] of [[d, 0], [c, 1]]) {
    a.speicher.zusammen(() => a.vorgaenge.antworten['case.list']({ an: staat.id, stand: 'zugestellt', result: { cases: [{ case: id, seq: 1, digest, host: b.id }] } }));
    assert.deepEqual(lesen(ausgang(a, 'case.sync').at(-1).jws, TYP.nachricht).inhalt.body, { case: id, after: 0 });
    await ruhe(a);
    assert.equal(a.vorgaenge.vorgang(id).stand.nr, nr, staat.name);
  }
  assert.equal(a.vorgaenge.vorgang(id).offen, null);
});

test('Rückzug beim falschen Staat: Beteiligte bekommen einen Fehler, Unbeteiligte erfahren nichts', async () => {
  const { a: { staat: a }, b: { staat: b }, instanzen: [, , { staat: c }] } = await paar('Ost');
  const id = await visum({ staat: a }, { staat: b });
  await ruhe(a);
  const rueckzug = (von, vorgang, withdraw = crypto.randomUUID()) => einwurf(von, a, 'case.sync', { case: vorgang, after: 0, withdraw });
  await abgelehnt(rueckzug(b, id), 'invalid_request');
  assert.equal(a.speicher.eine('SELECT count(*) AS n FROM zurueckgezogen').n, 0, 'Es wird nichts gesperrt.');
  const [bekannt, unbekannt] = [await rueckzug(c, id), await rueckzug(c, crypto.randomUUID())];
  assert.deepEqual(bekannt.result, { known: false, entries: [], withdrawn: true });
  assert.deepEqual([bekannt.status, bekannt.result], [unbekannt.status, unbekannt.result]);
});

test('Unsinn in einer Quittung hält den Versand nicht an', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  b.empfang['case.list'] = () => ({ cases: 'viele' });
  b.empfang['case.sync'] = () => ({ known: true, entries: [7], head: { seq: 1, digest: 'x' } });
  a.speicher.zusammen(() => { a.vorgaenge.abgleichen(b.id); a.vorgaenge.nachfragen(crypto.randomUUID(), b.id); });
  await a.post.senden({ von: 'clara', an: [`amt@${b.adresse}`], betreff: 'Danach', text: 'Text' });
  await ruhe(a);
  assert.equal(b.post.liste('amt')[0].subject, 'Danach');
  assert.equal(warnungen(a, /ließ sich nicht übernehmen/), 2);
});

test('Post: Weitere Empfänger bekommen dieselbe Post nach', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const [amt, milan] = ['amt', 'milan'].map((n) => b.kurzform(b.eigener(n)));
  const mail = { id: crypto.randomUUID(), from: { ...a.kurzform(a.eigener('clara')), address: `clara@${b.adresse}` }, to: [amt, milan], subject: 'Rundbrief', text: 'T', sentAt: zeittext(a.uhr()) };
  const senden = async (...recipients) => (await einwurf(a, b, 'mail.send', { mail, recipients })).result;
  assert.deepEqual(await senden(amt.id), { delivered: [amt.id] });
  assert.equal(b.post.liste('milan').length, 0);
  assert.deepEqual(await senden(amt.id, milan.id), { delivered: [amt.id, milan.id] });
  assert.deepEqual([b.post.liste('amt').length, b.post.liste('milan').length, b.post.liste().length], [1, 1, 1]);
  assert.equal(b.anzeige(b.post.liste('amt')[0].from), `Clara Nord (clara@${a.adresse})`, 'Angezeigt wird die geprüfte Adresse, nicht die behauptete.');
});

test('Nachweis: Eindeutig ist er durch Aussteller und Nummer zusammen', async () => {
  const { a: { staat: a }, b: { staat: b }, instanzen: [, , { staat: c }], uhr } = await paar('Ost');
  const nachweis = (staat, rest) => staat.unterschreiben(TYP.nachweis, { mulink: '1.0', id: '5d3c2f6e-7a51-4f0e-9a42-3f1b7c9d2e10', kind: 'certificate', title: 'Segelschein', issuer: { state: staat.id, id: `${staat.id}.state`, name: staat.name },
    subject: { id: a.eigener('clara').id, name: 'Clara Nord' }, claims: {}, validFrom: '2027-01-01', issuedAt: zeittext(jetzt), ...rest });
  const jetzt = b.uhr();
  const senden = (von, rest) => einwurf(von, a, 'credential.issue', { credential: nachweis(von, rest) });
  assert.equal((await senden(b)).status, 'accepted');
  const [erster] = a.nachweise.liste('clara');
  b.schluesselWechseln();
  await ruhe(b);
  uhr.vor(5);
  assert.equal((await senden(b)).status, 'accepted', 'derselbe Inhalt, neue Unterschrift');
  await abgelehnt(senden(b, { title: 'Kapitänspatent' }), 'conflict');
  assert.deepEqual(a.nachweise.liste('clara').map((n) => n.jws), [erster.jws], 'Es gilt der erste.');
  assert.equal((await senden(c)).status, 'accepted', 'dieselbe Nummer, anderer Aussteller');
  await abgelehnt(senden(c, { title: 'Kapitänspatent' }), 'conflict');
  const lage = () => Object.fromEntries(a.nachweise.liste('clara').map((n) => [n.issuer.name, `${n.id === erster.id} ${n.status}`]));
  assert.deepEqual(lage(), { Sued: 'true valid', Ost: 'true valid' });

  const auskunft = (staat, issuer) => staat.unterschreiben(TYP.status, { mulink: '1.0', credential: erster.id, issuer, status: 'revoked', checkedAt: zeittext(staat.uhr()) });
  await abgelehnt(einwurf(c, a, 'credential.status', { status: auskunft(b, b.id) }), 'invalid_signature');
  await abgelehnt(einwurf(c, a, 'credential.status', { status: auskunft(c, b.id) }), 'invalid_data');
  assert.deepEqual(lage(), { Sued: 'true valid', Ost: 'true valid' });
  assert.deepEqual((await einwurf(c, a, 'credential.status', { status: auskunft(c, c.id) })).result, { known: true });
  assert.deepEqual(lage(), { Sued: 'true valid', Ost: 'true revoked' }, 'Ein Widerruf trifft nur den eigenen Nachweis.');
});

test('Widerruf mit Grund: Ihn sieht nur der Inhaber', async () => {
  const { a: { staat: a }, b: { staat: b }, uhr } = await paar();
  const jws = await b.nachweise.ausstellen({ als: 'amt', inhaber: `clara@${a.adresse}`, art: 'certificate', titel: 'Segelschein' });
  await ruhe(b);
  const { id } = a.nachweise.liste('clara')[0];
  const grund = 'Falsche Angaben im Antrag';
  assert.throws(() => b.nachweise.statusSetzen(b.id, id, 'revoked', 'x'.repeat(1001)), code('invalid_data'));
  b.speicher.zusammen(() => b.nachweise.statusSetzen(b.id, id, 'revoked', grund));
  b.schluesselWechseln({ widerrufen: true }); // Die wartende Nachricht kommt in einen neuen Umschlag. Der Grund bleibt dabei.
  await ruhe(b);
  assert.deepEqual([a.nachweise.liste('clara')[0].status, a.nachweise.liste('clara')[0].grund], ['revoked', grund]);
  const andere = [a.nachweise.liste(), await a.nachweise.pruefen(jws), b.nachweise.liste(), a.speicher.alle('SELECT text FROM meldungen'), lesen(b.nachweise.auskunft(id), TYP.status).inhalt];
  assert.ok(!JSON.stringify(andere).includes(grund), 'Weder Übersicht noch Prüfung, Meldungen oder Statusauskunft nennen ihn.');

  // Der Inhaber kann auch im eigenen Staat wohnen.
  const eigener = lesen(await b.nachweise.ausstellen({ als: 'amt', inhaber: 'milan', art: 'certificate', titel: 'Bootsschein' }), TYP.nachweis).inhalt;
  b.speicher.zusammen(() => b.nachweise.statusSetzen(b.id, eigener.id, 'revoked', grund));
  assert.deepEqual(b.nachweise.liste('milan').map((n) => [n.status, n.grund]), [['revoked', grund]]);
  assert.ok(!JSON.stringify(b.nachweise.liste()).includes(grund));

  // Von Hand: Ohne Grund bleibt der bisherige, solange sich der Status nicht ändert. Ein unbrauchbarer zählt wie keiner.
  const { id: zweiter } = lesen(await b.nachweise.ausstellen({ als: 'amt', inhaber: `clara@${a.adresse}`, art: 'certificate', titel: 'Angelschein' }), TYP.nachweis).inhalt;
  await ruhe(b);
  const melden = (status, rest) => {
    uhr.vor(1);
    return einwurf(b, a, 'credential.status', { status: b.unterschreiben(TYP.status, { mulink: '1.0', credential: zweiter, issuer: b.id, status, checkedAt: zeittext(b.uhr()) }), ...rest });
  };
  const jetzt = () => { const n = a.nachweise.liste('clara').find((x) => x.id === zweiter); return [n.status, n.grund]; };
  for (const reason of ['x'.repeat(1001), 5]) {
    assert.equal((await melden('suspended', { reason })).status, 'accepted');
    assert.deepEqual(jetzt(), ['suspended', undefined], 'Der neue Status gilt trotzdem.');
  }
  assert.equal((await melden('suspended', { reason: 'ä'.repeat(1000) })).status, 'accepted');
  assert.equal((await melden('suspended')).status, 'accepted');
  assert.deepEqual(jetzt(), ['suspended', 'ä'.repeat(1000)]);
  assert.equal((await melden('valid')).status, 'accepted');
  assert.deepEqual(jetzt(), ['valid', undefined], 'Der alte Grund passt nicht zum neuen Status.');
});

/** Nord eröffnet und führt das Protokoll, das Amt in Sued stellt Clara einen Schein aus. Dazu die Bausteine für Hand geschriebene Nachweise. */
async function schein(kind = 'licence') {
  const p = await paar();
  const { a: { staat: a }, b: { staat: b } } = p;
  const definition = { type: 'fischerei.example:licence', version: 1, title: 'Angelschein', roles: { a: { title: 'Antragsteller' }, b: { title: 'Amt' } }, opener: 'a', host: 'opener',
    states: { neu: { title: 'Neu' }, fertig: { title: 'Fertig', final: true } },
    actions: { open: { title: 'Beantragen', to: 'neu' }, ok: { title: 'Erteilen', by: ['b'], from: ['neu'], to: 'fertig', issues: { kind, subject: 'a' } } } };
  const id = await a.vorgaenge.eroeffnen(definition.type, { als: 'clara', beteiligte: { b: [`amt@${b.adresse}`] }, definition });
  await ruhe(a);
  const amt = b.eigener('amt');
  const inhalt = (rest) => ({ mulink: '1.0', id: crypto.randomUUID(), kind: 'licence', title: 'Angelschein', issuer: { state: b.id, id: amt.id, name: amt.name }, subject: { id: a.eigener('clara').id, name: 'Clara Nord' },
    claims: {}, validFrom: '2027-01-01', issuedAt: zeittext(b.uhr()), case: id, ...rest });
  const erteilen = (credential) => {
    const { stand } = b.vorgaenge.vorgang(id);
    return einwurf(b, a, 'case.step', { step: schrittVon(b, { case: id, type: definition.type, action: 'ok', role: 'b', party: amt.id, base: { seq: stand.nr, digest: stand.kopf }, data: { credential } }) });
  };
  return { ...p, a, b, id, inhalt, erteilen };
}

test('Nachweis aus einem Vorgang: Unter seiner Nummer liegt schon ein anderer', async () => {
  // Beim Protokollführer: Er nimmt den Schritt nicht auf.
  const { a, b, id, inhalt, erteilen } = await schein();
  const erster = inhalt({ case: undefined });
  const zustellen = (n) => einwurf(b, a, 'credential.issue', { credential: b.unterschreiben(TYP.nachweis, n) });
  assert.equal((await zustellen(erster)).status, 'accepted');
  await abgelehnt(erteilen(b.unterschreiben(TYP.nachweis, inhalt({ id: erster.id }))), 'conflict');
  assert.deepEqual([a.vorgaenge.vorgang(id).stand.nr, a.vorgaenge.vorgang(id).angehalten], [1, null]);
  // Derselbe Nachweis noch einmal ist in Ordnung.
  const zweiter = inhalt();
  assert.equal((await zustellen(zweiter)).status, 'accepted');
  assert.equal((await erteilen(b.unterschreiben(TYP.nachweis, zweiter))).status, 'accepted');
  assert.deepEqual(a.nachweise.liste('clara').map((n) => n.id).sort(), [erster.id, zweiter.id].sort());

  // Beim Beteiligten: Er hält den Vorgang an, und der erste Nachweis bleibt.
  const p = await antrag();
  const amt = p.b.staat.eigener('amt');
  const nachweis = (rest) => p.b.staat.unterschreiben(TYP.nachweis, { ...erster, issuer: { state: p.b.staat.id, id: amt.id, name: amt.name }, subject: { id: p.clara.id, name: 'Clara Nord' }, kind: 'visa', issuedAt: zeittext(p.b.staat.uhr()), ...rest });
  assert.equal((await einwurf(p.b.staat, p.a.staat, 'credential.issue', { credential: nachweis() })).status, 'accepted');
  const step = schrittVon(p.b.staat, { case: p.id, type: 'visa.application', action: 'grant', role: 'authority', party: amt.id, base: { seq: 1, digest: p.stand.kopf }, data: { validFrom: '2027-01-01', validUntil: '2027-12-31', credential: nachweis({ case: p.id }) } });
  await abgelehnt(einwurf(p.b.staat, p.a.staat, 'case.entry', { entry: p.eintrag(step, { status: 'granted' }) }), 'conflict');
  assert.match(p.a.staat.vorgaenge.vorgang(p.id).angehalten, /anderer Nachweis/);
  assert.deepEqual(p.a.staat.nachweise.liste('clara').map((n) => n.case), [undefined]);
});

test('Nachweis aus einem Vorgang: Eine Firma stellt nichts Amtliches aus', async () => {
  const senden = async (kind, art) => {
    const { b, inhalt, erteilen } = await schein(kind);
    const amt = b.eigener('amt');
    return erteilen(b.unterschreiben(TYP.nachweis, inhalt({ kind, issuer: { state: b.id, id: amt.id, name: amt.name, kind: art } })));
  };
  await abgelehnt(senden('passport', 'company'), 'invalid_data');
  await abgelehnt(senden('accreditation', 'organization'), 'invalid_data');
  assert.equal((await senden('passport', 'institution')).status, 'accepted');
  assert.equal((await senden('licence', 'company')).status, 'accepted');
});

test('Nachweis aus einem Vorgang: Ein Fremder kann seine Nummer nicht vorab belegen', async () => {
  const { a: { staat: a }, b: { staat: b }, instanzen: [, , { staat: c }] } = await paar('Ost');
  const id = await visum({ staat: a }, { staat: b });
  await ruhe(a);
  // Ost kennt Nummer und Vorgang und ist schneller.
  b.speicher.tun("UPDATE staaten SET stand = 'ended' WHERE id = ?", a.id); // Der Eintrag wartet noch bei Sued.
  b.vorgaenge.handeln(id, 'grant', { daten: { validFrom: '2020-01-01', validUntil: '2099-12-31' } });
  const echt = b.nachweise.liste()[0];
  const falsch = c.unterschreiben(TYP.nachweis, { ...ohne(echt, 'status', 'echt', 'jws'), title: 'Fälschung', issuer: { state: c.id, id: `${c.id}.state`, name: 'Ost' } });
  assert.equal((await einwurf(c, a, 'credential.issue', { credential: falsch })).status, 'accepted');
  await ruhe(b);
  const stand = () => { const v = a.vorgaenge.vorgang(id); return [v.stand.zustand, v.angehalten]; };
  const status = () => a.nachweise.liste('clara').map((n) => `${n.title} ${n.status}`).sort();
  assert.deepEqual(stand(), ['granted', null]);
  assert.deepEqual(status(), ['Fälschung valid', 'Visum valid']);
  b.vorgaenge.handeln(id, 'revoke', { daten: { reason: 'Probe' } });
  await ruhe(b);
  assert.deepEqual([stand(), status()], [['revoked', null], ['Fälschung valid', 'Visum revoked']], 'Der Vorgang ändert nur, was er selbst ausgestellt hat.');
});

test('Nachweis mit noch unbekanntem Schlüssel: Der Vorgang läuft weiter, echt ist er erst nach der Prüfung', async () => {
  for (const richtig of [true, false]) {
    const { a, b, uhr, id, inhalt, erteilen } = await schein();
    const [neu, falsch] = [schluesselpaar(), schluesselpaar()];
    const angaben = inhalt();
    const credential = unterschreiben(TYP.nachweis, `${b.id}#k2`, (richtig ? neu : falsch).geheim, angaben);
    assert.equal((await erteilen(credential)).status, 'accepted');
    const lage = () => [a.vorgaenge.vorgang(id).stand.nr, a.vorgaenge.vorgang(id).angehalten !== null, a.nachweise.liste('clara')[0].echt];
    assert.deepEqual(lage(), [2, false, false]);
    await assert.rejects(a.nachweise.pruefen(credential), code('unknown_key'));

    uhr.vor(3601);
    await a.vorgaenge.klaeren();
    assert.deepEqual(lage(), [2, false, false], 'Der Schlüssel fehlt noch immer.');

    // Sued trägt den Schlüssel in seine Akte ein.
    const wurzel = schluesselpaar(Buffer.from(b.wiederherstellungsdatei().rootSecret, 'base64').subarray(0, 32));
    const { keys, ...letzter } = lesen(b.akte.at(-1), TYP.akte).inhalt;
    const [zeit, seit] = [zeittext(b.uhr()), keys[0].since];
    b.speicher.merken('akte', [...b.akte, unterschreiben(TYP.akte, `${b.id}#root`, wurzel.geheim, { ...letzter, seq: 1, time: zeit, prev: sha256(b.akte.at(-1)),
      keys: [{ ...keys[0], status: 'retired', until: zeit }, { kid: 'k2', public: neu.oeffentlich, status: 'active', since: seit }] })]);
    b.geheimnisseErsetzen({ k2: neu.saat });
    b.speicher.zusammen(() => b.profilErneuern());
    uhr.vor(TAG + 1);
    await a.vorgaenge.klaeren();
    assert.deepEqual(lage(), [2, !richtig, richtig], 'Eine falsche Unterschrift hält den Vorgang an.');
    assert.equal(a.speicher.eine('SELECT count(*) AS n FROM ungeklaert').n, 0);

    // Derselbe Inhalt mit gültiger Unterschrift: Er ersetzt den ersten nur, wenn dessen Unterschrift nicht stimmt.
    const nachgereicht = b.unterschreiben(TYP.nachweis, { ...angaben, claims: {} });
    a.profilSpeichern(a.profilPruefen(b.profil));
    assert.equal((await einwurf(b, a, 'credential.issue', { credential: nachgereicht })).status, 'accepted');
    const [liegt, ...weitere] = a.nachweise.liste('clara');
    assert.deepEqual([liegt.echt, weitere.length, liegt.jws === (richtig ? credential : nachgereicht)], [true, 0, true]);
  }
});

test('Anerkennung: Für den Staat spricht nur der Staat selbst', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const ereignis = (quelle, status, rest) => ({ event: b.unterschreiben(TYP.ereignis, { mulink: '1.0', id: crypto.randomUUID(), topic: 'diplomacy.recognition', origin: b.id, source: b.kurzform(b.eigener(quelle)), time: zeittext(b.uhr()),
    title: `Erklärung ${quelle}`, visibility: 'public', data: { state: a.id, status }, ...rest }) });
  assert.equal((await einwurf(b, a, 'event.publish', ereignis('amt', 'recognized'))).status, 'accepted', 'Als Nachricht kommt sie an.');
  assert.equal(a.ereignisse.anerkennung(b.id, a.id), 'none');
  assert.equal((await einwurf(b, a, 'event.publish', ereignis('staat', 'recognized'))).status, 'accepted');
  assert.equal((await einwurf(b, a, 'event.publish', ereignis('amt', 'none', { time: zeittext(b.uhr() + 60) }))).status, 'accepted');
  assert.equal(a.ereignisse.anerkennung(b.id, a.id), 'recognized');

  // Ohne Abo kommt nur eine echte Anerkennung durch.
  a.ereignisse.abbestellen(b.id, ['news.*', 'diplomacy.*', 'state.*']);
  await abgelehnt(einwurf(b, a, 'event.publish', ereignis('amt', 'none')), 'rejected_by_policy');
  assert.equal((await einwurf(b, a, 'event.publish', ereignis('staat', 'suspended', { time: zeittext(b.uhr() + 60) }))).status, 'accepted');
  assert.equal(a.ereignisse.anerkennung(b.id, a.id), 'suspended');
  assert.throws(() => b.ereignisse.veroeffentlichen({ von: 'amt', thema: 'diplomacy.recognition', titel: 'x', daten: { state: a.id, status: 'none' } }), code('not_allowed'));
});

test('Beschreibungen: subject nennt ein vorhandenes Feld', async () => {
  const { a: { staat: a } } = await paar();
  for (const art of Object.values(a.arten)) beschreibungPruefen(art, a.schemas);
  const { $schema: _, ...visumsart } = a.arten['visa.application'];
  assert.throws(() => beschreibungPruefen({ ...visumsart, subject: 'gibtEsNicht' }, a.schemas), (f) => f.code === 'invalid_data' && f.details.field === 'definition.subject');
  beschreibungPruefen({ ...visumsart, subject: null }, a.schemas);
});

test('Fremde Vorgangsart: Eine abgelaufene Frist löst nichts aus', async () => {
  const { a, b, uhr } = await paar();
  const definition = { type: 'fischerei.example:quota.request', version: 1, title: 'Fangquote', roles: { a: { title: 'Antragsteller' }, b: { title: 'Amt' } }, opener: 'a', host: 'b',
    states: { neu: { title: 'Neu', deadline: { field: 'bis', action: 'ende' } }, fertig: { title: 'Fertig', final: true } },
    actions: { open: { title: 'Beantragen', to: 'neu', fields: [{ name: 'bis', type: 'date', title: 'Bis' }] }, ende: { title: 'Verfallen', by: ['b'], from: ['neu'], to: 'fertig' } } };
  const id = await a.staat.vorgaenge.eroeffnen(definition.type, { als: 'clara', beteiligte: { b: [`amt@${b.staat.adresse}`] }, daten: { bis: zeittext(b.staat.uhr()).slice(0, 10) }, definition });
  await ruhe(a.staat);
  uhr.vor(2 * TAG);
  b.staat.vorgaenge.fristen();
  b.staat.vorgaenge.fristen();
  assert.equal(letzte(b.staat).stand.zustand, 'neu');
  assert.equal(b.staat.speicher.alle("SELECT 1 FROM meldungen WHERE text LIKE '%Frist ist vorbei%'").length, 1);
  b.staat.vorgaenge.handeln(id, 'ende');
  assert.equal(letzte(b.staat).stand.zustand, 'fertig', 'Von Hand geht es weiter.');
});

test('Datei ohne Inhalt: nur, wenn ein früherer Eintrag sie enthält', () => {
  const felder = [{ name: 'akten', type: 'files', title: 'Akten' }, { name: 'teile', type: 'list', title: 'Teile', fields: [{ name: 'bild', type: 'files', title: 'Bild' }] }];
  const art = { roles: { a: { title: 'A' } }, opener: 'a', host: 'opener', states: { neu: { title: 'Neu' } }, actions: { open: { title: 'O', to: 'neu', fields: felder }, mehr: { title: 'M', by: ['a'], from: ['neu'], fields: felder } } };
  const party = `mn_${'a'.repeat(32)}.state`;
  const schritt = (action, data, stand) => ({ action, role: 'a', party, author: party.slice(0, 35), base: stand && { seq: stand.nr, digest: stand.kopf }, parties: { a: [{ state: party.slice(0, 35), id: party }] }, data });
  const datei = (text, mitInhalt) => ({ name: 'x.txt', digest: sha256(text), ...(mitInhalt && { content: Buffer.from(text).toString('base64') }) });
  const erster = auswerten(art, ANFANG, schritt('open', { teile: [{ bild: [datei('eins', true)] }] }));
  const zweiter = auswerten(art, erster, schritt('mehr', { akten: [datei('eins')] }, erster));
  assert.deepEqual(zweiter.akte.akten, [datei('eins')]);
  for (const daten of [{ akten: [datei('zwei')] }, { teile: [{ bild: [datei('zwei')] }] }, { akten: [datei('zwei', true), datei('zwei')] }]) {
    assert.throws(() => auswerten(art, erster, schritt('mehr', daten, erster)), code('invalid_data'));
  }
});

// ---- Schrittkennungen (Kapitel 05, Abschnitte 6 und 7) ----

test('Schrittkennung: Sie kommt in einem Vorgang nur einmal vor, auch bei verschiedenen Verfassern', async () => {
  const { a: { staat: a }, b: { staat: b }, id, stand, eintrag } = await antrag();
  const { step: seine } = lesen(lesen(b.vorgaenge.eintraege(id)[0].jws, TYP.eintrag).inhalt.step, TYP.schritt).inhalt; // Claras Antrag
  // Der Protokollführer Sued verwendet Claras Kennung für einen eigenen Schritt.
  const amt = stand.beteiligte.authority[0].id;
  const frage = schrittVon(b, { case: id, type: 'visa.application', action: 'ask', role: 'authority', party: amt, base: { seq: 1, digest: stand.kopf }, data: { question: 'Warum?' }, step: seine });
  assert.throws(() => b.vorgaenge.aufnehmen(frage, b.id), code('conflict'));
  await abgelehnt(einwurf(b, a, 'case.entry', { entry: eintrag(frage, { status: 'question' }) }).then((q) => { assert.match(q.error.message, /früheren Eintrag/); return q; }), 'conflict');
  const v = a.vorgaenge.vorgang(id);
  assert.deepEqual([v.stand.nr, v.angehalten !== null], [1, true]);

  // Und umgekehrt: Clara verwendet die Kennung eines Schritts von Sued.
  const zweiter = await antrag();
  const { a: { staat: c }, b: { staat: d } } = zweiter;
  d.vorgaenge.handeln(zweiter.id, 'ask', { daten: { question: 'Warum?' } });
  await ruhe(d);
  const { stand: jetzt } = c.vorgaenge.vorgang(zweiter.id);
  const { step: ihre } = lesen(lesen(d.vorgaenge.eintraege(zweiter.id)[1].jws, TYP.eintrag).inhalt.step, TYP.schritt).inhalt;
  await abgelehnt(einwurf(c, d, 'case.step', { step: zweiter.schritt({ step: ihre, base: { seq: 2, digest: jetzt.kopf } }) }), 'conflict');
  assert.equal(d.vorgaenge.vorgang(zweiter.id).stand.nr, 2);
});

// ---- Größen (Kapitel 04, Abschnitt 8) ----

test('Größen: Zu viele Teile, zu große Ereignisse, Nachweise und Auskünfte ergeben too_large', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const viele = Array.from({ length: 50001 }, () => []);
  const ereignis = (rest) => b.unterschreiben(TYP.ereignis, { mulink: '1.0', id: crypto.randomUUID(), topic: 'news.article', origin: b.id, source: b.kurzform(b.eigener('staat')), time: zeittext(b.uhr()), title: 'Probe', visibility: 'public', data: {}, ...rest });
  await abgelehnt(einwurf(b, a, 'event.publish', { event: ereignis({ data: { viele } }) }), 'too_large');
  await abgelehnt(einwurf(b, a, 'event.publish', { event: ereignis({ data: { text: 'x'.repeat(1048576) } }) }), 'too_large');
  await abgelehnt(einwurf(b, a, 'case.list', { viele }), 'too_large');
  const nachweis = b.unterschreiben(TYP.nachweis, { mulink: '1.0', id: crypto.randomUUID(), kind: 'certificate', title: 'Lang', issuer: { state: b.id, id: `${b.id}.state`, name: 'Sued' }, subject: { id: a.eigener('clara').id, name: 'Clara Nord' },
    claims: { text: 'x'.repeat(131072) }, validFrom: '2027-01-01', issuedAt: zeittext(b.uhr()) });
  await abgelehnt(einwurf(b, a, 'credential.issue', { credential: nachweis }), 'too_large');
  await assert.rejects(a.nachweise.pruefen(nachweis), code('too_large'));
  const auskunft = b.unterschreiben(TYP.status, { mulink: '1.0', credential: crypto.randomUUID(), issuer: b.id, status: 'valid', checkedAt: zeittext(b.uhr()), anhang: 'x'.repeat(16384) });
  await abgelehnt(einwurf(b, a, 'credential.status', { status: auskunft }), 'too_large');
});

const NOTIZEN = {
  type: 'probe.example:notizen', version: 1, title: 'Notizen', roles: { autor: { title: 'Autor' }, leser: { title: 'Leser' } }, opener: 'autor', host: 'leser', states: { offen: { title: 'Offen' } },
  actions: {
    open: { title: 'Anlegen', to: 'offen' },
    ...Object.fromEntries(Array.from({ length: 30 }, (_, n) => [`text${n}`, { title: `Text ${n}`, by: ['autor', 'leser'], from: ['offen'], fields: [{ name: `text${n}`, type: 'longtext', title: 'Text' }] }])),
  },
};

test('Zu große Beschreibung und zu große Akte: too_large, aber niemand hält deswegen an', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const beschreibung = { ...NOTIZEN, extra: 'x'.repeat(100000) };
  assert.throws(() => beschreibungPruefen(beschreibung, a.schemas), code('too_large'));
  assert.doesNotThrow(() => beschreibungPruefen({ ...NOTIZEN, $schema: 'x'.repeat(100000) }, a.schemas));

  const id = await a.vorgaenge.eroeffnen(NOTIZEN.type, { als: 'clara', beteiligte: { leser: [`amt@${b.adresse}`] }, definition: NOTIZEN });
  await ruhe(a);
  const fuellen = (n) => { b.vorgaenge.handeln(id, `text${n}`, { daten: { [`text${n}`]: 'ä'.repeat(100000) } }); };
  for (let n = 0; n < 20; n++) fuellen(n); // je 200000 Byte
  await ruhe(b);
  assert.deepEqual([b.vorgaenge.vorgang(id).stand.nr, a.vorgaenge.vorgang(id).stand.nr], [21, 21]);
  assert.throws(() => fuellen(20), code('too_large'));
  // Der Protokollführer lehnt auch einen Schritt des Partners ab. Der Vorgang läuft danach weiter.
  a.vorgaenge.handeln(id, 'text21', { daten: { text21: 'ä'.repeat(100000) } });
  await ruhe(a, b);
  assert.equal(JSON.parse(ausgang(a, 'case.step').at(-1).fehler).code, 'too_large');
  a.vorgaenge.handeln(id, 'text22', { daten: { text22: 'kurz' } });
  await ruhe(a, b);
  assert.deepEqual([a, b].map((x) => [x.vorgaenge.vorgang(id).stand.nr, x.vorgaenge.vorgang(id).angehalten]), [[22, null], [22, null]]);

  // Ein Partner kann nicht mehr folgen: Der Protokollführer hält nicht an, sagt es aber seinen Leuten.
  a.empfang['case.entry'] = () => { throw new Fehler('too_large', 'Probe'); };
  b.vorgaenge.handeln(id, 'text22', { daten: { text22: 'neu' } });
  await ruhe(b);
  assert.equal(b.vorgaenge.vorgang(id).angehalten, null);
  assert.equal(warnungen(b, /Für Nord ist Eintrag 23 zu groß. Dieser Staat kann dem Vorgang von jetzt an nicht mehr folgen/), 1);
});

test('Größe der Akte: Beteiligte geben bis zum Anderthalbfachen nach, der Inhalt von Dateien zählt nicht', () => {
  const mit = (byte) => ({ text: 'x'.repeat(byte - '{"text":""}'.length) });
  assert.deepEqual([mit(4194304), mit(4194305)].map((akte) => aktePasst(akte)), [true, false]);
  assert.deepEqual([mit(6291456), mit(6291457)].map((akte) => aktePasst(akte, 1.5)), [true, false]);
  assert.ok(aktePasst({ dateien: [{ name: 'a', digest: 'x', content: 'x'.repeat(5000000) }] }));
  const teile = (zahl) => ({ liste: Array.from({ length: zahl - 2 }, () => ({})) });
  assert.deepEqual([aktePasst(teile(50000)), aktePasst(teile(50001)), aktePasst(teile(75000), 1.5), aktePasst(teile(75001), 1.5)], [true, false, true, false]);
});

// ---- Wer spricht? (Kapitel 06, Abschnitt 3, und 07, Abschnitt 4) ----

test('Amtliche Themen: Nur der Staat und seine Behörden geben sie heraus, zurückziehen darf jeder das eigene', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  const bau = (topic, quelle, rest) => b.unterschreiben(TYP.ereignis, { mulink: '1.0', id: crypto.randomUUID(), topic, origin: b.id, source: b.kurzform(b.eigener(quelle)), time: zeittext(b.uhr()), title: 'Probe', visibility: 'selected', data: {}, ...rest });
  const senden = (event) => einwurf(b, a, 'event.publish', { event });
  for (const thema of ['news.announcement', 'diplomacy.treaty', 'state.office', 'economy.statistics', 'trade.sanction']) {
    await abgelehnt(senden(bau(thema, 'milan')), 'invalid_data', 'source.kind');
    assert.equal((await senden(bau(thema, 'amt'))).status, 'accepted', thema);
    assert.throws(() => b.ereignisse.veroeffentlichen({ von: 'milan', thema, titel: 'x' }), code('not_allowed'));
  }
  assert.equal((await senden(bau('news.article', 'milan'))).status, 'accepted');

  // Ohne Art ist nichts zu beanstanden. So kann ein früheres Ereignis hier liegen, das heute nicht mehr ginge.
  const { kind: _, ...milan } = b.kurzform(b.eigener('milan'));
  const altes = bau('state.office', 'milan', { source: milan });
  assert.equal((await senden(altes)).status, 'accepted');
  const { id } = lesen(altes, TYP.ereignis).inhalt;
  await abgelehnt(senden(bau('news.announcement', 'milan', { replaces: id })), 'invalid_data'); // anderes Thema
  await abgelehnt(senden(bau('state.office', 'milan', { replaces: crypto.randomUUID() })), 'invalid_data'); // unbekannt
  const { id: vomAmt } = lesen(bau('state.office', 'amt'), TYP.ereignis).inhalt;
  await senden(bau('state.office', 'amt', { id: vomAmt }));
  await abgelehnt(senden(bau('state.office', 'milan', { replaces: vomAmt })), 'invalid_data'); // anderer Herausgeber
  assert.equal((await senden(bau('state.office', 'milan', { replaces: id }))).status, 'accepted');
  assert.equal(a.ereignisse.liste({ herkunft: b.id }).find((e) => e.id === id).zurueckgezogen, true);
});

test('Abgeschaltete Themen: unsupported, auch bei selected. Ein weiteres Abo nimmt an und übergeht', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  a.speicher.merken('abgeschaltet', ['economy.*', 'trade.offer']);
  const senden = (topic, visibility = 'public') => einwurf(b, a, 'event.publish', { event: b.unterschreiben(TYP.ereignis, { mulink: '1.0', id: crypto.randomUUID(), topic, origin: b.id, source: b.kurzform(b.eigener('staat')), time: zeittext(b.uhr()), title: 'Probe', visibility, data: {} }) });
  const zahl = () => a.ereignisse.liste({ herkunft: b.id }).length;
  await abgelehnt(senden('economy.rate'), 'rejected_by_policy'); // Das Abo kommt zuerst (Punkt 3).
  await abgelehnt(senden('economy.rate', 'selected'), 'unsupported');
  a.ereignisse.abonnieren(b.id, ['economy.rate', 'trade.offer']);
  await abgelehnt(senden('economy.rate'), 'unsupported');
  a.ereignisse.abonnieren(b.id, ['trade.*']);
  assert.equal((await senden('trade.offer')).status, 'accepted');
  await abgelehnt(senden('economy.rate'), 'unsupported');
  assert.equal(zahl(), 0);
  a.ereignisse.abonnieren(b.id, ['*']);
  assert.equal((await senden('economy.rate')).status, 'accepted');
  assert.equal(zahl(), 0, 'angenommen und übergangen');
  assert.equal((await senden('trade.sanction')).status, 'accepted');
  assert.equal(zahl(), 1);
});

test('Amtliche Nachweise: Eine Firma stellt keinen Ausweis aus, beim Prüfen steht dabei, wer keine Behörde ist', async () => {
  const { a: { staat: a }, b: { staat: b } } = await paar();
  b.teilnehmerAnlegen('werft', 'Werft Sued', 'company');
  b.teilnehmerAnlegen('bund', 'Bund Sued', 'organization');
  const clara = `clara@${a.adresse}`;
  const bau = (art, quelle, kind) => {
    const { id, name } = b.eigener(quelle);
    return b.unterschreiben(TYP.nachweis, { mulink: '1.0', id: crypto.randomUUID(), kind: art, title: 'Probe', issuer: { state: b.id, id, name, ...(kind && { kind }) }, subject: { id: a.eigener('clara').id, name: 'Clara Nord' }, claims: {}, validFrom: '2026-01-01', issuedAt: zeittext(b.uhr()) });
  };
  const senden = (credential) => einwurf(b, a, 'credential.issue', { credential });
  for (const art of ['visa', 'passport', 'identity', 'citizenship', 'accreditation']) {
    await abgelehnt(senden(bau(art, 'werft', 'company')), 'invalid_data', 'issuer.kind');
    await assert.rejects(b.nachweise.ausstellen({ als: 'werft', inhaber: clara, art, titel: 'Probe' }), code('not_allowed'));
    assert.equal((await senden(bau(art, 'amt', 'institution'))).status, 'accepted');
  }
  assert.equal(lesen(await b.nachweise.ausstellen({ als: 'amt', inhaber: clara, art: 'passport', titel: 'Pass' }), TYP.nachweis).inhalt.issuer.kind, 'institution');

  const hinweis = async (jws) => (await a.nachweise.pruefen(jws)).hinweise.filter((h) => /keine Behörde/.test(h)).length;
  assert.equal(await hinweis(await b.nachweise.ausstellen({ als: 'werft', inhaber: clara, art: 'certificate', titel: 'Gesellenbrief' })), 1);
  assert.equal(await hinweis(bau('certificate', 'amt', 'institution')), 0);
  // Fehlt die Art, hilft das Profil des Ausstellers.
  assert.deepEqual([await hinweis(bau('passport', 'werft')), await hinweis(bau('passport', 'amt'))], [1, 0]);

  // Ausnahme: Im Vorgang `accreditation` empfängt auch eine Organisation Gesandte.
  const id = await a.vorgaenge.eroeffnen('accreditation', { als: 'staat', beteiligte: { envoy: ['clara'], receiver: [`bund@${b.adresse}`] }, daten: { rank: 'special', mission: 'Bund Sued' } });
  await ruhe(a);
  b.vorgaenge.handeln(id, 'agree');
  b.vorgaenge.handeln(id, 'accredit', { daten: { validFrom: '2027-01-01' } });
  await ruhe(b);
  assert.equal(a.nachweise.liste('clara').find((n) => n.case === id)?.kind, 'accreditation');
});
