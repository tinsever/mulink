// Die Rechenteile des Prüfprogramms gegen feste, nicht aus dem eigenen Code stammende Werte
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { base32, gleich, istUuid, istVereinbar, laenge, liesBase64url, liesDatum, liesZeit, pruefsumme, schreibZeit, staatsadresse, uuid } from '../src/werte.mjs';
import { liesJson, liesUtf8, ohneNull } from '../src/json.mjs';
import { ORDNUNG, pruefeMitAkte, schluesselpaar, unterschreibe, unterschreibeBytes, unterschriftStimmt, zerlege } from '../src/jws.mjs';
import { pruefeAkte } from '../src/akte.mjs';
import { findeStaat } from '../src/auffinden.mjs';
import { pruefeBeleg } from '../src/beleg.mjs';
import { pruefeBeschreibung, pruefeWert } from '../src/vorgang.mjs';
import { Staat } from '../src/staat.mjs';
import { PROBE, UNGUELTIG } from '../src/pruefungen/probe.mjs';
import { alsText, dezimal, linearerPlan, minus, monateSpaeter, rechneSummen, runde, vergleiche } from '../src/rechnen.mjs';
import { spez } from './lauf.mjs';

const code = (kuerzel) => (e) => e.code === kuerzel;

describe('Werte', () => {
  it('Base32 und Prüfsummen stimmen mit bekannten Werten überein', () => {
    assert.equal(base32(Buffer.from('foobar')), 'mzxw6ytboi'); // RFC 4648, Abschnitt 10
    assert.equal(pruefsumme('abc'), 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad'); // FIPS 180-2
  });
  it('Base64url ohne Auffüllzeichen, fremde Zeichen und überzählige Bits', () => {
    assert.equal(liesBase64url('Zm9v').toString(), 'foo');
    for (const falsch of ['Zg==', 'Zh', 'Zm9v\n', 'Zm+v', 'Z']) assert.ok(!liesBase64url(falsch), falsch);
  });
  it('Zeitpunkte nach dem Kalender und mit Zone', () => {
    assert.equal(liesZeit('2027-01-15T12:00:00+02:00'), liesZeit('2027-01-15T10:00:00Z'));
    for (const falsch of ['2027-02-29T10:00:00Z', '2027-01-15T10:00:60Z', '2027-01-15T10:00:00', '2027-01-15t10:00:00Z', '2027-01-15T10:00:00Z\n']) assert.equal(liesZeit(falsch), null, falsch);
    assert.notEqual(liesDatum('2028-02-29'), null);
    assert.equal(liesDatum('2027-02-29'), null);
  });
  it('Muster gelten für die ganze Zeichenkette, auch vor einem Zeilenumbruch', () => {
    assert.ok(istVereinbar('1.17') && !istVereinbar('1.0\n') && !istVereinbar('2.0'));
    const u = uuid();
    assert.ok(istUuid(u) && !istUuid(`${u}\n`) && !istUuid(u.toUpperCase()));
  });
  it('Längen zählen Codepunkte, Vergleiche achten nicht auf die Reihenfolge der Schlüssel', () => {
    assert.equal(laenge('ä🙂'), 2);
    assert.ok(gleich({ a: 1, b: [1, 2] }, { b: [1, 2], a: 1 }) && !gleich([1, 2], [2, 1]));
    assert.equal(staatsadresse('kein host'), null);
  });
});

describe('JSON', () => {
  it('meldet doppelte Schlüssel und Kommazahlen', () => {
    assert.equal(liesJson('{"a":1,"a":2}').wert.a, 2);
    assert.equal(liesJson('{"a":1,"a":2}').maengel.length, 1);
    assert.equal(liesJson('{"a":1.5}').maengel.length, 1);
    assert.deepEqual(liesJson('{"a":[1,"x",null,true]}'), { wert: { a: [1, 'x', null, true] }, maengel: [], tiefe: 2 });
  });
  it('lehnt kaputtes JSON und falsches UTF-8 ab', () => {
    for (const falsch of ['{"a":1,}', '{a:1}', '01', '[1', '"\n"', '{} x', '']) assert.throws(() => liesJson(falsch), SyntaxError, falsch);
    assert.throws(() => liesUtf8(Buffer.from([0xff])));
  });
  it('null gilt als fehlend, außer bei base und prev', () => assert.deepEqual(ohneNull({ a: null, base: null, c: { d: null } }), { base: null, c: {} }));
});

describe('Unterschriften', () => {
  // RFC 8032, Abschnitt 7.1, Test 1
  const paar = schluesselpaar(Buffer.from('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60', 'hex'));
  it('stimmt mit dem Prüfwert aus RFC 8032 überein', () => assert.equal(
    unterschreibeBytes('', paar).toString('hex'),
    'e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e065224901555fb8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b',
  ));
  it('lehnt Unterschriften mit zu großem S ab', () => {
    const jws = unterschreibe('mulink-event+jws', { a: 1 }, 'x#1', paar);
    const teile = zerlege(jws, 'mulink-event+jws');
    assert.ok(unterschriftStimmt(teile, paar.oeffentlich));
    const s = Buffer.from(jws.split('.')[2], 'base64url');
    let zahl = BigInt(`0x${Buffer.from(s.subarray(32)).reverse().toString('hex')}`) + ORDNUNG;
    for (let i = 32; i < 64; i++, zahl >>= 8n) s[i] = Number(zahl & 255n);
    assert.ok(!unterschriftStimmt(zerlege(`${jws.split('.').slice(0, 2).join('.')}.${s.toString('base64url')}`), paar.oeffentlich));
  });
  it('unterscheidet kaputte Form, falschen Typ und falsches Verfahren', () => {
    const jws = unterschreibe('mulink-event+jws', { a: 1 }, 'x#1', paar);
    assert.throws(() => zerlege(jws, 'mulink-step+jws'), code('invalid_request'));
    assert.throws(() => zerlege('a.b'), code('invalid_request'));
    assert.throws(() => zerlege(unterschreibe('mulink-event+jws', { a: 1 }, 'x#1', paar, { alg: 'none' })), code('invalid_signature'));
  });
});

describe('Schlüsselakte', () => {
  const staat = new Staat({ spez, name: 'Test', adresse: 'test.example' });
  it('eine eigene Akte ist gültig, eine veränderte oder fremde nicht', () => {
    assert.equal(pruefeAkte(staat.akte, staat.id).liste.length, staat.akte.length);
    assert.throws(() => pruefeAkte([], staat.id));
    assert.throws(() => pruefeAkte(staat.akte, new Staat({ spez, name: 'Fremd', adresse: 'fremd.example' }).id));
    const [k, i, s] = staat.akte[0].split('.');
    const inhalt = { ...JSON.parse(Buffer.from(i, 'base64url')), seq: 2 };
    assert.throws(() => pruefeAkte([[k, Buffer.from(JSON.stringify(inhalt)).toString('base64url'), s].join('.')], staat.id));
  });
  it('unbekannte Schlüssel ergeben unknown_key', () => {
    const jws = unterschreibe('mulink-event+jws', { a: 1 }, `${staat.id}#fehlt`, schluesselpaar());
    assert.throws(() => pruefeMitAkte(zerlege(jws), pruefeAkte(staat.akte, staat.id), Date.now() / 1000, true), code('unknown_key'));
  });
});

describe('Vorgangsarten und Felder', () => {
  it('alle Beschreibungen des Standards und die eigene Probe sind gültig', () => {
    for (const art of [...spez.arten.values(), PROBE]) assert.deepEqual(pruefeBeschreibung(art, spez.schemata), [], art.type);
  });
  for (const [was, aendere] of UNGUELTIG) {
    it(`ungültig: ${was}`, () => {
      const d = structuredClone(PROBE);
      aendere(d);
      assert.notDeepEqual(pruefeBeschreibung(d, spez.schemata), []);
    });
  }
  it('Geldbeträge und Zahlen haben Grenzen', () => {
    assert.equal(pruefeWert({ type: 'decimal', min: '0.5' }, '0.50'), null);
    assert.notEqual(pruefeWert({ type: 'decimal', min: '0.5' }, '0.49999999'), null);
    assert.notEqual(pruefeWert({ type: 'integer' }, 1.5), null);
  });
});

describe('Beleg nach einem Widerruf', () => {
  const jetzt = Math.floor(Date.now() / 1000);
  const staat = new Staat({ spez, name: 'Test', adresse: 'test.example', uhr: () => jetzt, schluessel: ['k1', 'k2'], faehigkeiten: [{ id: 'document.delivery', versions: [1] }] });
  const [amt, person] = [staat.neuerTeilnehmer({ name: 'Amt', adresse: 'amt', art: 'institution' }), staat.neuerTeilnehmer({ name: 'Person', adresse: 'person' })];
  // Der Schritt ist zwei Stunden alt, der Eintrag entsteht jetzt.
  const schritt = staat.schritt({
    vorgang: uuid(), typ: 'document.delivery', aktion: 'open', rolle: 'sender', fuer: amt, kid: 'k2', zeit: jetzt - 7200, title: 'Bescheid',
    parties: { sender: [staat.beteiligter(amt)], recipient: [staat.beteiligter(person)] }, daten: { kind: 'decision', name: 'Bescheid', text: 'Text' },
  });
  const eintrag = staat.nimmSchrittAuf(schritt, staat.id);
  const akteMit = (widerruf, until = widerruf) => staat.verlaengerteAkte((alle) => alle.map((k) => (k.kid === 'k2' ? { ...k, status: 'revoked', until: schreibZeit(until) } : k)), { zeit: widerruf });
  const pruefe = (akte, eigene) => {
    return pruefeBeleg(JSON.stringify({ mulink: '1.0', kind: 'evidence', case: zerlege(schritt).inhalt.case, type: 'document.delivery', title: 'Beleg', exportedAt: schreibZeit(jetzt), entries: [eintrag], keyLogs: { [staat.id]: akte }, receipts: [] }), spez, eigene ? { bekannt: new Map([[staat.id, eigene]]) } : {});
  };
  const beleg = (...zeiten) => pruefe(akteMit(...zeiten));
  const probleme = (b) => b.schritte.flatMap((s) => s.probleme);
  const hinweise = (b) => b.schritte.flatMap((s) => s.hinweise).join(' ');
  it('gilt mit einem Hinweis, wenn der Eintrag vor dem Widerruf entstand', () => {
    const b = beleg(jetzt - 60);
    assert.deepEqual(b.schritte.flatMap((s) => s.probleme), []);
    assert.ok(b.schritte.some((s) => s.hinweise.some((h) => /widerrufen/.test(h))));
  });
  it('gilt nicht, wenn der Eintrag mehr als 600 Sekunden danach entstand', () => assert.match(beleg(jetzt - 3600).schritte.flatMap((s) => s.probleme).join(' '), /nach dem Widerruf/));
  it('zählt den Widerruf ab dem Akteneintrag, auch wenn until früher liegt', () => assert.deepEqual(beleg(jetzt - 60, jetzt - 3600).schritte.flatMap((s) => s.probleme), []));
  it('zählt auch den Widerruf, der nur in der eigenen Akte steht', () => {
    assert.deepEqual(probleme(pruefe(staat.akte)), []);
    assert.match(probleme(pruefe(staat.akte, akteMit(jetzt - 3600))).join(' '), /nach dem Widerruf/);
    const rechtzeitig = pruefe(staat.akte, akteMit(jetzt - 60));
    assert.deepEqual(probleme(rechtzeitig), []);
    assert.match(hinweise(rechtzeitig), /widerrufen/);
  });
  it('zählt den Widerruf aus der Datei, auch wenn die eigene Akte älter ist', () => assert.match(probleme(pruefe(akteMit(jetzt - 3600), staat.akte)).join(' '), /nach dem Widerruf/));
  it('der Widerruf bleibt der erste, auch wenn die Akte danach wächst', () => {
    const erster = new Staat({ spez, name: 'Akte', adresse: 'akte.example', uhr: () => jetzt, schluessel: ['k1', 'k2'] });
    const widerrufe = [['retired', 3], ['revoked', 2], ['revoked', 1]].map(([status, stunden]) => {
      erster.akte = erster.verlaengerteAkte((alle, zeit) => alle.map((k) => (k.kid === 'k2' ? { ...k, status, until: k.until ?? zeit } : k)), { zeit: jetzt - stunden * 3600 });
      return pruefeAkte(erster.akte, erster.id).schluessel.get('k2').widerruf;
    });
    assert.deepEqual(widerrufe, [null, jetzt - 7200, jetzt - 7200]);
  });
});

describe('Adresse eines dritten Staates', () => {
  const jetzt = Math.floor(Date.now() / 1000);
  // Nur mit diesen Ausnahmen nimmt ein Protokollführer so einen Schritt auf.
  const fuehrer = new Staat({ spez, name: 'Führer', adresse: 'fuehrer.example', uhr: () => jetzt, ausnahmen: new Set(['dritte', 'dritter-ohne-adresse']), faehigkeiten: [{ id: 'document.delivery', versions: [1] }] });
  const dritter = new Staat({ spez, name: 'Dritter', adresse: 'dritter.example', uhr: () => jetzt });
  const [amt, person] = [fuehrer.neuerTeilnehmer({ name: 'Amt', adresse: 'amt', art: 'institution' }), dritter.neuerTeilnehmer({ name: 'Person', adresse: 'person' })];
  const oeffne = (address) => fuehrer.schritt({
    vorgang: uuid(), typ: 'document.delivery', aktion: 'open', rolle: 'sender', fuer: amt, title: 'Bescheid',
    parties: { sender: [fuehrer.beteiligter(amt)], recipient: [{ ...dritter.beteiligter(person), address }] }, daten: { kind: 'decision', name: 'Bescheid', text: 'Text' },
  });
  it('ein Beleg gilt auch, wenn sie fehlt oder keine Adresse ist', () => {
    for (const address of [undefined, 'keine Adresse', person.adresse]) {
      const eintrag = fuehrer.nimmSchrittAuf(oeffne(address), fuehrer.id);
      const b = pruefeBeleg(JSON.stringify({ mulink: '1.0', kind: 'evidence', case: zerlege(eintrag).inhalt.case, type: 'document.delivery', title: 'Beleg', exportedAt: schreibZeit(jetzt), entries: [eintrag], keyLogs: { [fuehrer.id]: fuehrer.akte }, receipts: [] }), spez);
      assert.deepEqual(b.schritte.flatMap((s) => s.probleme), [], address);
    }
  });
  it('beim Verfasser selbst muss eine angegebene Adresse stimmen', () => {
    const schritt = { ...zerlege(oeffne(person.adresse)).inhalt };
    schritt.parties.sender[0].address = 'keine Adresse';
    assert.ok(fuehrer.formSchritt(schritt, fuehrer.id).length > 0);
  });
});

describe('Adressen', () => {
  it('höchstens 200 Zeichen ohne den Schrägstrich nach dem Host', () => {
    const adresse = (n) => `staat.example/${'a'.repeat(n - 'staat.example'.length)}`;
    assert.equal(staatsadresse(adresse(200)), adresse(200));
    assert.equal(staatsadresse(adresse(201)), null);
    assert.equal(staatsadresse(`staat.example:8443/${'a'.repeat(200 - 'staat.example:8443'.length + 1)}`), null);
  });
});

describe('Auffinden: Die Adresse aus dem Profil ist eine andere (03, Abschnitt 3, Schritt 4)', () => {
  const staat = (name, adresse) => new Staat({ spez, name, adresse });
  const a = staat('A', 'neu.example');
  const dokument = (s) => ({ status: 200, bytes: Buffer.from(JSON.stringify({ mulink: '1.0', states: [s.hosteintrag({ address: s.adresse, default: true })] })) });
  const suche = (orte) => findeStaat('alt.example', async (ort) => orte[ort] ?? null, { schemata: spez.schemata });
  it('derselbe Staat unter der neuen Adresse wird gefunden', async () => assert.equal((await suche({ 'alt.example': dokument(a), 'neu.example': dokument(a) })).profil.id, a.id));
  it('niemand oder kein lesbares Hostdokument ergibt unavailable', async () => {
    for (const dort of [undefined, { status: 404, bytes: Buffer.alloc(0) }, { status: 200, bytes: Buffer.from('<h1>Hallo</h1>') }]) await assert.rejects(suche({ 'alt.example': dokument(a), 'neu.example': dort }), { code: 'unavailable' });
  });
  it('ein anderer Staat ergibt conflict, auch wenn er selbst eine andere Adresse nennt', async () => {
    for (const adresse of ['neu.example', 'dritter.example']) await assert.rejects(suche({ 'alt.example': dokument(a), 'neu.example': dokument(staat('B', adresse)) }), { code: 'conflict' });
  });
});

describe('Schemas', () => {
  it('melden Pflichtfelder, falsche Typen und unbekannte Schlüsselwörter', () => {
    assert.notDeepEqual(spez.schemata.pruefe('credential-status', {}), []);
    assert.notDeepEqual(spez.schemata.pruefe('host-document', { mulink: '1.0', states: 'keine' }), []);
  });
});

describe('Rechnen mit Geld', () => {
  const zeile = (quantity, amount, taxRate) => ({ quantity, unitPrice: { amount }, taxRate });

  it('rundet ab 5 vom Nullpunkt weg und ohne Gleitkomma', () => {
    for (const [text, stellen, soll] of [['1.005', 2, '1.01'], ['-1.005', 2, '-1.01'], ['1.0049', 2, '1.00'], ['2.5', 0, '3'], ['0', 2, '0.00']]) assert.equal(alsText(runde(dezimal(text), stellen)), soll);
    assert.equal(alsText(minus(dezimal('0.3'), dezimal('0.1'))), '0.2');
    assert.equal(vergleiche(dezimal('10'), dezimal('10.000')), 0);
  });
  it('kommt auf die Beträge der Rechnung aus Kapitel 08, Abschnitt 4', () => {
    const r = rechneSummen([zeile('500', '2.40', '19'), zeile('12.5', '3.33', '7')], 2);
    assert.deepEqual([...r.netto, r.netTotal, ...r.steuern.map((x) => x.amount), r.taxTotal, r.total].map(alsText), ['1200.00', '41.63', '1241.63', '228.00', '2.91', '230.91', '1472.54']);
  });
  it('fasst gleiche Steuersätze zusammen, bevor es rundet', () => {
    const r = rechneSummen([zeile('1', '0.03', '19'), zeile('1', '0.03', '19.0')], 2);
    assert.deepEqual([r.steuern.length, alsText(r.taxTotal)], [1, '0.01']);
  });
  it('zählt Monate immer vom ersten Tag aus', () => {
    assert.deepEqual([1, 2, 3, 13].map((n) => monateSpaeter('2027-01-31', n)), ['2027-02-28', '2027-03-31', '2027-04-30', '2028-02-29']);
  });
  it('rechnet den Plan mit gleicher Tilgung, auch wenn die Schuld früher getilgt ist', () => {
    // Von Hand gerechnet: 1200 mal 6 Prozent durch 12 sind 6, danach sinken die Zinsen je Rate um 1.
    const plan = linearerPlan({ betrag: '1200.00', satz: '6', raten: 6, erste: '2027-01-31', stellen: 2 });
    assert.deepEqual(plan.map((z) => z.interest), ['6.00', '5.00', '4.00', '3.00', '2.00', '1.00']);
    assert.deepEqual(plan[1], { number: 2, due: '2027-02-28', payment: '205.00', interest: '5.00', principal: '200.00', balance: '800.00' });
    // 0,11 durch 7 sind gerundet 0,02. Nach fünf Raten bleibt 0,01.
    const kurz = linearerPlan({ betrag: '0.11', satz: '6', raten: 7, erste: '2027-01-31', stellen: 2 });
    assert.deepEqual(kurz.map((z) => z.principal), ['0.02', '0.02', '0.02', '0.02', '0.02', '0.01']);
  });
});
