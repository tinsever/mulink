// Verfälschte Antworten: Der Testserver handelt richtig, antwortet aber falsch.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { Verstoss, schreibZeit, uuid } from '../src/werte.mjs';
import { pruefeAttrappe } from './lauf.mjs';

const quittung = (aendere) => (a) => {
  const alt = a.inhaltQuittung;
  a.inhaltQuittung = (...x) => aendere(alt.apply(a, x), a);
};
const eintrag = (aendere) => (a) => (a.inhaltEintrag = aendere);
/** Der Testserver hat schon eine Anerkennung veröffentlicht. */
const anerkennung = (source) => (a) => {
  const inhalt = { mulink: '1.0', id: uuid(), topic: 'diplomacy.recognition', origin: a.id, source: source(a), time: schreibZeit(a.uhr()), title: 'Anerkennung', visibility: 'public', data: { state: a.id, status: 'recognized' } };
  a.eigeneEreignisse.push({ jws: a.unterschreibe('event', inhalt), inhalt });
};
const antwort = (aendere) => (a) => (a.verfaelsche = (e, was) => aendere(e, was) ?? e);

/** Ein Webserver vor dem Testserver beantwortet Anfragen an den Posteingang selbst. */
const davor = (gilt, status, koerper, koepfe = { 'Content-Type': 'text/plain' }) => (a) => {
  const alt = a.bediene.bind(a);
  a.bediene = (q, r) => (q.url.includes('was=inbox') && gilt(q.method) ? r.writeHead(status, koepfe).end(koerper) : alt(q, r));
};
const nichtPost = (methode) => methode !== 'POST';

describe('Erlaubte Unterschiede fallen nicht auf', { concurrency: 4 }, () => {
  for (const [was, vorher] of [
    ['invalid_data statt invalid_request', antwort((e) => (e.koerper.error?.code === 'invalid_request' ? { status: 422, koerper: { error: { ...e.koerper.error, code: 'invalid_data' } } } : e))],
    ['Status 405 bei der falschen Methode', (a) => {
      const alt = a.empfange.bind(a);
      a.empfange = async (x) => (x.methode === 'POST' ? alt(x) : { ...(await alt(x)), status: 405 });
    }],
    ['Anerkennung des Staates selbst', anerkennung((a) => a.kurzform(a.teilnehmer.get(`${a.id}.state`)))],
    ['Webserver davor lehnt PUT und GET mit Klartext ab', davor(nichtPost, 405, 'Method Not Allowed')],
    ['Webserver davor lehnt mit einer leeren Antwort ab', davor(nichtPost, 501, '')],
    ['Webserver davor lehnt mit eigenem JSON ab', davor(nichtPost, 403, '{"error":{"code":"METHOD","detail":0.5}}', { 'Content-Type': 'application/json' })],
  ]) {
    it(was, async () => assert.deepEqual((await pruefeAttrappe({ stufe: 'kern', vorher })).verfehlt(), []));
  }

  it('Status 405 ist nur bei der falschen Methode erlaubt', async () => {
    const { verfehlt } = await pruefeAttrappe({ stufe: 'kern', vorher: antwort((e) => (e.koerper.error?.code === 'invalid_request' ? { ...e, status: 405 } : e)) });
    assert.ok(verfehlt().includes('gesamt.status'));
  });

  it('eine Drossel für unbekannte Staaten führt zu übersprungenen und nicht zu verfehlten Prüfungen', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({
      stufe: 'kern',
      vorher: (a) => {
        let zahl = 0;
        const alt = a.teilA.bind(a);
        a.teilA = async (...x) => {
          try {
            return await alt(...x);
          } catch (e) {
            if (e.code === 'not_connected' && ++zahl > 3) throw new Verstoss('rate_limited', 'Zu viele Anfragen.');
            throw e;
          }
        };
      },
    });
    assert.deepEqual(verfehlt(), []);
    assert.equal(bericht.pruefungen.find((p) => p.id === 'vorstellung.folgenlos').ergebnis, 'übersprungen');
  });
});

describe('Verfälschte Antworten fallen auf', { concurrency: 4 }, () => {
  for (const [was, stufe, vorher, erwartet] of [
    ['Quittung mit falscher Prüfsumme', 'kern', quittung((q) => ({ ...q, digest: '0'.repeat(64) })), 'gesamt.quittungen'],
    ['Quittung für eine andere Nachricht', 'kern', quittung((q) => ({ ...q, message: '9516014f-6aa8-870b-aa96-6a36d922e127' })), 'gesamt.quittungen'],
    ['Quittung an einen anderen Staat', 'kern', quittung((q, a) => ({ ...q, to: a.id })), 'gesamt.quittungen'],
    ['Quittung mit falscher Uhr', 'kern', quittung((q) => ({ ...q, time: '2027-01-15T10:00:00Z' })), 'gesamt.quittungen'],
    ['Eintrag mit falschem Zustand', 'vorgaenge', eintrag((e) => ({ ...e, status: 'granted' })), 'visum.antrag'],
    ['Eintrag mit falschem prev', 'vorgaenge', eintrag((e) => ({ ...e, prev: e.seq === 1 ? null : '0'.repeat(64) })), 'visum.zurueckziehen'],
    ['Eintrag mit falscher Nummer', 'vorgaenge', eintrag((e) => ({ ...e, seq: e.seq + 1 })), 'visum.antrag'],
    ['Fehlermeldung mit Dateipfad', 'kern', antwort((e) => {
      if (e.koerper.error) e.koerper.error.message = 'Fehler in /var/www/mulink/index.php on line 12';
    }), 'gesamt.verrat'],
    ['HTTP-Status passt nicht zum Kürzel', 'kern', antwort((e) => (e.koerper.error ? { ...e, status: 200 } : e)), 'gesamt.status'],
    ['PUT mit Klartext und Status 200', 'kern', davor(nichtPost, 200, 'Hallo'), 'eingang.methode'],
    ['PUT mit einer Umleitung', 'kern', davor(nichtPost, 302, '', { Location: '/' }), 'eingang.methode'],
    ['PUT mit einem falschen Kürzel', 'kern', davor(nichtPost, 403, '{"error":{"code":"not_connected","message":"Keine Verbindung.","temporary":false}}', { 'Content-Type': 'application/json' }), 'eingang.methode'],
    ['POST mit Status 405 und Klartext', 'kern', davor((m) => m === 'POST', 405, 'Method Not Allowed'), 'gesamt.form'],
    ['falsches temporary', 'kern', antwort((e) => {
      if (e.koerper.error) e.koerper.error.temporary = !e.koerper.error.temporary;
    }), 'gesamt.status'],
    ['Kommazahl in der Antwort', 'kern', antwort((e) => ({ ...e, koerper: { ...e.koerper, dauer: 0.5 } })), 'gesamt.json'],
    ['Fehler ohne code', 'kern', antwort((e) => {
      if (e.koerper.error) delete e.koerper.error.code;
    }), 'gesamt.form'],
    ['Anerkennung im Namen eines Amts', 'kern', anerkennung((a) => a.kurzform(a.amt)), 'ereignisse.anerkennung'],
    ['Profil mit veränderter Unterschrift', 'kern', (a) => (a.verfaelscheHost = (d) => ({ ...d, states: d.states.map((s) => ({ ...s, profile: `${s.profile.slice(0, -86)}${'A'.repeat(86)}` })) })), 'profil.gueltig'],
  ]) {
    it(was, async () => {
      const { verfehlt } = await pruefeAttrappe({ stufe, vorher });
      assert.ok(verfehlt().includes(erwartet), `Nicht bestanden waren nur: ${verfehlt().join(', ') || 'keine'}`);
    });
  }
});
