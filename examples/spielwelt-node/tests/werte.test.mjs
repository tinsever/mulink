// Prüfwerte aus spec/examples: Kennungen, Adressen, Zeiten, Felder, Unterschriften, Schlüsselakten, Schemas.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { beschreibungPruefen, felderPruefen } from '../lib/auswertung.mjs';
import { aktePruefen, fortsetzung, lesen, pruefen, schluesselpaar, TYP, unterschreiben } from '../lib/jws.mjs';
import { abruf, istOeffentlich, mitParametern } from '../lib/netz.mjs';
import { Schemas } from '../lib/schema.mjs';
import { SPEZIFIKATION } from '../lib/staat.mjs';
import * as werte from '../lib/werte.mjs';
import { beispiel } from './hilfe.mjs';

const schemas = new Schemas(join(SPEZIFIKATION, 'schemas'));
const streng = new Schemas(join(SPEZIFIKATION, 'schemas'), { streng: true });
const code = (erwartet) => (fehler) => fehler.code === erwartet || assert.fail(`${fehler.code ?? fehler} statt ${erwartet}`);

test('werte.json', () => {
  const w = beispiel('werte');
  assert.equal(werte.staatskennung(Buffer.from(w.stateId.rootPublicHex, 'hex')), w.stateId.stateId);
  for (const { ascii, result } of w.base32) assert.equal(werte.base32(Buffer.from(ascii)), result);
  assert.equal(werte.fingerabdruck(w.fingerprint.stateId), w.fingerprint.fingerprint);
  for (const { input, result } of w.stateAddresses) assert.equal(werte.staatsadresse(input), result, input);
  const pfad = (n) => '/' + 'a'.repeat(n);
  // Host, Doppelpunkt, Port und Pfad zählen zu den 200 Zeichen, der Schrägstrich nicht. Port 443 steht nicht in der Normalform.
  const lang = ['a.example:8443' + pfad(186), 'a.example:8443' + pfad(187), 'a.example:443' + pfad(191), 'a.example:443' + pfad(192)].map((x) => werte.staatsadresse(x)?.length ?? null);
  assert.deepEqual(lang, [201, null, 201, null]);
  for (const { input, result } of w.entityAddresses) {
    const a = werte.teilnehmeradresse(input);
    assert.equal(a && `${a.lokal}@${a.adresse}`, result, input);
  }
  for (const { input, result } of w.times) assert.equal(werte.zeit(input), result, input);
  for (const { field, value, valid } of w.fields) {
    const pruefung = () => felderPruefen([field], { [field.name]: value });
    if (valid) pruefung();
    else assert.throws(pruefung, code('invalid_data'), JSON.stringify({ field, value }));
  }
});

test('jws.json: Byte für Byte dieselbe Unterschrift', () => {
  const schritte = Object.fromEntries(beispiel('jws').steps.map((s) => [s.step, s.value]));
  const { geheim } = schluesselpaar(Buffer.from(schritte[6], 'hex'));
  const kopf = JSON.parse(schritte[1]);
  const jws = unterschreiben(kopf.typ, kopf.kid, geheim, JSON.parse(schritte[3]));
  assert.equal(jws, schritte[9]);
  assert.equal(werte.sha256(jws), schritte[10]);
});

test('schluesselwechsel.json: gültige und ungültige Akten, Zeitpunkte, Widerruf', () => {
  const b = beispiel('schluesselwechsel');
  const akte = aktePruefen(b.keyLog, b.state, schemas);
  for (const { why, time, fresh, jws, result } of b.checks) {
    const { typ } = JSON.parse(Buffer.from(jws.split('.')[0], 'base64url'));
    const pruefung = () => pruefen(lesen(jws, typ), akte, time, fresh);
    if (result === 'ok') pruefung();
    else assert.throws(pruefung, code(result), why);
  }
  for (const { why, state, keyLog, result } of b.invalidKeyLogs) assert.throws(() => aktePruefen(keyLog, state, schemas), code(result), why);

  assert.equal(fortsetzung(b.keyLog.slice(0, 2), b.keyLog), 'neu');
  assert.equal(fortsetzung(b.keyLog, b.keyLog.slice(0, 2)), 'veraltet');
  assert.throws(() => fortsetzung(b.keyLog, [b.keyLog[0], b.keyLog[2]]), code('conflict'));
});

test('Base64url: überzählige Bits, Auffüllzeichen und Umbrüche werden abgelehnt', () => {
  assert.deepEqual(werte.ausBase64url('_w'), Buffer.from([255]));
  for (const falsch of ['_x', '_w==', '_w\n', '/w', 'A']) assert.equal(werte.ausBase64url(falsch), null, falsch);
});

test('JSON: null fehlt, doppelte Schlüssel, zu tiefe Inhalte', () => {
  assert.deepEqual(werte.ausJson('{"a":null,"prev":null,"b":1,"b":2}'), { prev: null, b: 2 });
  assert.throws(() => werte.ausJson('['.repeat(65) + ']'.repeat(65)));
  werte.ausJson('['.repeat(64) + ']'.repeat(64));
});

test('Netz: interne Adressen sind gesperrt, vorhandene Parameter bleiben', async () => {
  for (const ip of ['127.0.0.1', '10.1.2.3', '100.64.0.1', '169.254.169.254', '172.31.0.1', '192.168.1.1', '224.0.0.1', '255.255.255.255',
    '::1', '::', '::ffff:8.8.8.8', '64:ff9b::1', '2001::1', '2001:1ff::1', '2002::1', 'fd00::1', 'fe80::1', 'ff02::1', 'kein.ip']) assert.equal(istOeffentlich(ip), false, ip);
  for (const ip of ['8.8.8.8', '172.32.0.1', '2001:200::1', '2606:4700::1111']) assert.equal(istOeffentlich(ip), true, ip);
  await assert.rejects(abruf('https://navaria.example./'), /Punkt/);
  assert.equal(mitParametern('https://a.example/i.php?mulink/entities', { name: 'a b' }), 'https://a.example/i.php?mulink/entities&name=a+b');
});

test('Alle Vorgangsarten aus spec/types sind gültige Beschreibungen', () => {
  for (const datei of readdirSync(join(SPEZIFIKATION, 'types'))) {
    beschreibungPruefen(JSON.parse(readFileSync(join(SPEZIFIKATION, 'types', datei), 'utf8')), streng);
  }
});

test('Alle JWS der Beispiele passen zu den unveränderten Schemas und zu unserer Prüfung', () => {
  const schemaZu = { [TYP.akte]: 'key-entry', [TYP.profil]: 'profile', [TYP.teilnehmer]: 'entity', [TYP.nachricht]: 'message', [TYP.quittung]: 'receipt',
    [TYP.schritt]: 'step', [TYP.eintrag]: 'entry', [TYP.ereignis]: 'event', [TYP.nachweis]: 'credential', [TYP.status]: 'credential-status', JWT: 'id-token' };
  const akten = Object.fromEntries(Object.values(beispiel('schluessel').states).map((s) => [s.id, aktePruefen(s.keyLog, s.id, schemas)]));
  let zahl = 0;
  const besuchen = (wert) => {
    if (typeof wert === 'string') {
      if (wert.startsWith('{')) { try { besuchen(JSON.parse(wert)); } catch { /* kein JSON */ } }
      if (!/^eyJ[\w-]+\.[\w-]+\.[\w-]{86}$/.test(wert)) return;
      const { typ } = JSON.parse(Buffer.from(wert.split('.')[0], 'base64url'));
      const g = lesen(wert, typ);
      assert.equal(streng.fehler(schemaZu[typ], g.inhalt), null, typ);
      if (typ !== TYP.akte) pruefen(g, akten[g.staat], g.inhalt.time ?? g.inhalt.issuedAt ?? g.inhalt.checkedAt ?? werte.zeittext(g.inhalt.iat), true);
      zahl++;
      besuchen(g.inhalt);
    } else if (typeof wert === 'object' && wert) Object.values(wert).forEach(besuchen);
  };
  for (const name of ['verbindung', 'visum', 'vertrag', 'wertpapierauftrag', 'post', 'ereignis', 'anmeldung', 'beleg-visum', 'beleg-post']) besuchen(beispiel(name));
  assert.ok(zahl > 200, `nur ${zahl} JWS gefunden`);
});
