// Die Befehle datei und beispiele samt Rückgabewert, mit veränderten Belegen als Gegenprobe
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { after, describe, it } from 'node:test';

const pfad = (p) => fileURLToPath(new URL(p, import.meta.url));
const BELEG = pfad('../../spec/examples/beleg-visum.json');
const ordner = mkdtempSync(join(tmpdir(), 'mulink-test-'));
after(() => rmSync(ordner, { recursive: true }));
const starte = (...argumente) => {
  const r = spawnSync(process.execPath, [pfad('../pruefen.mjs'), ...argumente], { encoding: 'utf8' });
  return { code: r.status, ausgabe: r.stdout + r.stderr };
};
const veraendert = (name, aendere) => {
  const beleg = JSON.parse(readFileSync(BELEG, 'utf8'));
  const neu = aendere(beleg) ?? beleg;
  const datei = join(ordner, `${name}.json`);
  writeFileSync(datei, typeof neu === 'string' ? neu : JSON.stringify(neu));
  return datei;
};
/** Tauscht ein Zeichen in der Mitte des Inhalts eines JWS. */
const verfaelscht = (jws) => {
  const [k, i, s] = jws.split('.');
  const inhalt = Buffer.from(i, 'base64url').toString('utf8');
  return [k, Buffer.from(inhalt.replace(/"time":"20(\d\d)/, (_, j) => `"time":"20${Number(j) + 1}`)).toString('base64url'), s].join('.');
};

describe('Befehle', () => {
  it('beispiele besteht und schreibt JSON', () => {
    const datei = join(ordner, 'beispiele-ergebnis.json');
    const r = starte('beispiele', '--json', datei);
    assert.equal(r.code, 0, r.ausgabe);
    assert.equal(JSON.parse(readFileSync(datei, 'utf8')).ergebnis, 'bestanden');
  });
  it('datei nimmt den gültigen Beleg an', () => assert.equal(starte('datei', BELEG).code, 0));
  it('falsche Aufrufe ergeben 2', () => {
    for (const a of [['gibtesnicht'], ['datei'], ['datei', join(ordner, 'fehlt.json')], ['server', 'kein host'], ['server', '127.0.0.1:1', '--stufe', 'x'], ['server', '127.0.0.1:1', '--schnittstelle', 'http://127.0.0.1:1/api'], ['--unbekannt']]) assert.equal(starte(...a).code, 2, a.join(' '));
    assert.equal(starte('--hilfe').code, 0);
  });
});

describe('Veränderte Belege fallen auf', () => {
  for (const [name, aendere] of [
    ['kein-json', () => 'Das ist kein Beleg.'],
    ['eintrag-veraendert', (b) => void (b.entries[2] = verfaelscht(b.entries[2]))],
    ['eintrag-fehlt', (b) => void b.entries.splice(2, 1)],
    ['reihenfolge', (b) => void b.entries.reverse()],
    ['erster-fehlt', (b) => void b.entries.shift()],
    ['akte-fehlt', (b) => void delete b.keyLogs[Object.keys(b.keyLogs)[0]]],
    ['akten-vertauscht', (b) => {
      const [x, y] = Object.keys(b.keyLogs);
      [b.keyLogs[x], b.keyLogs[y]] = [b.keyLogs[y], b.keyLogs[x]];
    }],
    ['anderer-vorgang', (b) => void (b.case = '9516014f-6aa8-870b-aa96-6a36d922e128')],
    ['quittung-veraendert', (b) => void (b.receipts[0].receipt = verfaelscht(b.receipts[0].receipt))],
    ['ohne-eintraege', (b) => void (b.entries = [])],
  ]) it(name, () => {
    const r = starte('datei', veraendert(name, aendere));
    assert.equal(r.code, 1, r.ausgabe);
  });
  it('ein gekürzter Beleg ist gültig, der Vergleich nennt keinen Widerspruch', () => {
    const kurz = veraendert('kurz', (b) => {
      b.entries.pop();
      b.receipts = [];
    });
    const r = starte('datei', BELEG, '--vergleich', kurz);
    assert.equal(r.code, 0, r.ausgabe);
  });
});
