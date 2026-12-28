// Gegenproben zu Kapitel 08. Jede Liste nennt genau die Prüfungen, die ohne die Regel durchfallen.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { ARTEN } from './attrappe-wirtschaft.mjs';
import { pruefeAttrappe } from './lauf.mjs';

const ZAHLUNG = ['zahlung.betrag', 'zahlung.konto', 'zahlung.ohne-freigabe', 'ausgleich.forderung'];

const FAELLE = [
  ['bestellung-menge', 'bestellung.menge'], ['bestellung-summe', 'bestellung.summe'], ['gleitkomma', 'bestellung.summe'], ['bestellung-decimals', 'bestellung.summe'], ['bestellung-preis-fehlt', 'bestellung.summe'],
  ['bestellung-waehrung', 'bestellung.waehrung'], ['bestellung-herausgeber', 'bestellung.waehrung'], ['angebot-frist', 'angebot.frist'], ['angebot-tag', 'angebot.frist'],
  ['versand-null', 'versand.menge', 'versand.fremd'], ['versand-position', 'versand.menge', 'versand.fremd'], ['lieferschein-doppelt', 'versand.menge', 'versand.fremd'],
  ['versand-offen', 'versand.menge', 'bestellung.mehrfach', 'versand.offen', 'reklamation.letzte', 'versand.fremd'], ['versand-teil', 'versand.vollstaendig'],
  ['eingang-unbekannt', 'eingang.lieferschein'], ['eingang-doppelt', 'eingang.lieferschein'], ['eingang-menge', 'eingang.menge', 'bestellung.mehrfach'], ['eingang-null', 'eingang.menge'], ['mehrfach', 'bestellung.mehrfach'],
  ['reklamation-menge', 'bestellung.mehrfach', 'reklamation.menge'], ['offen-gefehlt', 'versand.offen'], ['offen-ersatz', 'versand.offen'], ['letzte-menge', 'reklamation.letzte'], ['letzte-akte', 'reklamation.letzte'],
  ['abschluss', 'abschluss.unbestaetigt'], ['rechnung-fremd', 'rechnung.fremd'], ['rechnung-zeilen', 'rechnung.summe'], ['rechnung-steuer', 'rechnung.summe'], ['rechnung-total', 'rechnung.summe'], ['rechnung-waehrung', 'rechnung.waehrung'], ['rechnung-herausgeber', 'rechnung.waehrung'],
  ['rechnung-nummer', 'rechnung.nummer'], ['nummer-storniert', 'rechnung.nummer'], ['zahlung-null', 'rechnung.zahlung'], ['zahlung-waehrung', 'rechnung.zahlung'], ['zahlung-herausgeber', 'rechnung.zahlung'], ['zahlung-voll', 'rechnung.zahlung'], ['zahlung-teil', 'rechnung.zahlung'],
  ['zahlung-teile', 'rechnung.zahlung'], ['ueberweisung-einmal', 'rechnung.ueberweisung', 'rechnung.gezaehlt'], ['ueberweisung-anderswo', 'rechnung.ueberweisung', 'rechnung.gezaehlt'], ['ueberweisung-meldung', 'rechnung.ueberweisung'], ['ueberweisung-feld', 'rechnung.ueberweisung', 'schnittstelle.kuerzel'],
  ['ueberweisung-gemeldet', 'rechnung.gezaehlt'], ['ueberweisung-ohne-nennung', 'rechnung.gezaehlt'], ['ueberweisung-fremd', 'rechnung.gezaehlt'], ['schnittstelle-kuerzel', 'schnittstelle.kuerzel'], ['angebot-verkaeufer', 'angebot.verkaeufer'],
  ['ueberweisung-null', 'zahlung.betrag'], ['konto-kuerzel', 'zahlung.konto'], ['ohne-freigabe', 'zahlung.ohne-freigabe'], ['ausgleich-kuerzel', 'ausgleich.forderung'], ['plan-verspaetet', 'kredit.plan'], ['plan-rechtzeitig', 'kredit.plan'],
  ['plan-zukunft', 'kredit.plan'], ['plan-nullzeile', 'kredit.plan'], ['aufteilung-haelt-an', 'kredit.aufteilung'],
  ['fachlich-ohne-anhalten', 'versand.fremd', 'zahlung.ohne-freigabe', 'kredit.plan'],
];

const WIRTSCHAFT = { stufe: 'wirtschaft' };
const von = (bericht, id) => bericht.pruefungen.find((p) => p.id === id);

describe('Wirtschaft', { concurrency: 8 }, () => {
  it('ein richtiger Server besteht alles', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe(WIRTSCHAFT);
    assert.deepEqual(verfehlt(), []);
    const offen = bericht.pruefungen.filter((p) => p.gruppe === 'Wirtschaft' && p.ergebnis !== 'bestanden').map((p) => p.id);
    assert.deepEqual(offen, []);
  });

  for (const [regel, ...erwartet] of FAELLE) {
    it(`ohne „${regel}“ fällt durch: ${erwartet.join(', ')}`, async (t) => {
      const { bericht, verfehlt } = await pruefeAttrappe({ ...WIRTSCHAFT, ausnahmen: [regel] });
      // Auch was unerwartet durchfällt, nennt seinen Grund.
      new Set([...erwartet, ...verfehlt()]).forEach((id) => t.diagnostic(`${regel}: ${id}: ${von(bericht, id).grund}`));
      assert.deepEqual(verfehlt(), erwartet);
    });
  }

  it('ohne Kontobuch sind unbekannte Konten und fremde Ausgleiche erlaubt und stehen als Hinweis da', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ ...WIRTSCHAFT, ausnahmen: ['kein-kontobuch'] });
    assert.deepEqual(verfehlt(), []);
    for (const id of ['zahlung.konto', 'ausgleich.forderung']) assert.match(von(bericht, id).hinweise.join(' '), /kein Kontobuch/);
  });

  it('nennt der Staat eine Bank in seinen Leistungen, richtet sich die Prüfung an sie', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ ...WIRTSCHAFT, ausnahmen: ['kein-kontobuch', 'nennt-bank'] });
    assert.deepEqual(verfehlt(), []);
    for (const id of ['zahlung.konto', 'ausgleich.forderung']) assert.deepEqual(von(bericht, id).hinweise ?? [], []);
  });

  it('berichtigt der Server falsche Rechnungen, ist das ein Hinweis, denn im Protokoll steht keine falsche', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ ...WIRTSCHAFT, ausnahmen: ['rechnung-berichtigt'] });
    assert.deepEqual(verfehlt(), []);
    assert.match(von(bericht, 'rechnung.summe').hinweise.join(' '), /berichtigt 8 falsche Rechnungen still/);
  });

  it('übernimmt ein Beteiligter alles, bleiben Versand und Kreditplan offen, eine Gutschrift ohne Freigabe nicht', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ ...WIRTSCHAFT, ausnahmen: ['beteiligter-prueft-nicht'] });
    assert.deepEqual(verfehlt(), ['zahlung.ohne-freigabe']);
    for (const id of ['versand.fremd', 'kredit.plan']) assert.equal(von(bericht, id).ergebnis, 'übersprungen');
  });

  it('nennt der Staat eine Vorgangsart nicht, sagt das Programm das', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ ...WIRTSCHAFT, vorher: (a) => (a.faehigkeiten = a.faehigkeiten.filter((x) => !ARTEN.includes(x.id) || x.id === 'trade.invoice')) });
    assert.deepEqual(verfehlt(), []);
    assert.equal(von(bericht, 'bestellung.summe').grund, 'Der Staat nennt die Vorgangsart trade.order nicht.');
    assert.equal(von(bericht, 'rechnung.summe').ergebnis, 'bestanden');
  });

  it('ohne Schnittstelle bleibt, was der Prüfstaat allein auslösen kann', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ ...WIRTSCHAFT, optionen: { schnittstelle: undefined } });
    assert.deepEqual(verfehlt(), []);
    const bestanden = bericht.pruefungen.filter((p) => p.gruppe === 'Wirtschaft' && p.ergebnis === 'bestanden').map((p) => p.id);
    assert.deepEqual(bestanden, ['bestellung.menge', 'bestellung.summe', 'bestellung.waehrung', 'rechnung.fremd', 'zahlung.betrag', 'zahlung.konto', 'zahlung.ohne-freigabe', 'ausgleich.forderung']);
    assert.match(von(bericht, 'eingang.menge').grund, /--schnittstelle/);
  });
});

describe('Nur Zahlungsverkehr', { concurrency: 8 }, () => {
  const nur = (arten) => (a) => (a.faehigkeiten = a.faehigkeiten.filter((x) => !ARTEN.includes(x.id) || arten.includes(x.id)));
  const wirtschaft = (bericht) => bericht.pruefungen.filter((p) => /^(bestellung|angebot|versand|reklamation|abschluss|rechnung|kredit|zahlung|ausgleich)\./.test(p.id));

  it('wer keinen Handel anbietet, besteht, und vom Handel ist keine Rede', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ stufe: 'zahlung', vorher: nur(['payment.transfer', 'payment.settlement']) });
    assert.deepEqual(verfehlt(), []);
    assert.deepEqual(wirtschaft(bericht).map((p) => [p.id, p.ergebnis]), ZAHLUNG.map((id) => [id, 'bestanden']));
    assert.ok(bericht.pruefungen.some((p) => p.id.startsWith('schluessel')), 'Der Kern läuft mit.');
  });

  it('Fehler im Handel zählen hier nicht', async () => {
    const { verfehlt } = await pruefeAttrappe({ stufe: 'zahlung', ausnahmen: ['bestellung-menge', 'rechnung-summe', 'aufteilung-haelt-an'] });
    assert.deepEqual(verfehlt(), []);
  });

  for (const [regel, erwartet] of [['ueberweisung-null', 'zahlung.betrag'], ['konto-kuerzel', 'zahlung.konto'], ['ohne-freigabe', 'zahlung.ohne-freigabe'], ['ausgleich-kuerzel', 'ausgleich.forderung']]) {
    it(`ohne „${regel}“ fällt durch: ${erwartet}`, async () => assert.deepEqual((await pruefeAttrappe({ stufe: 'zahlung', ausnahmen: [regel] })).verfehlt(), [erwartet]));
  }

  it('wer nur Überweisungen anbietet, bekommt den Ausgleich als übersprungen gemeldet', async () => {
    const { bericht, verfehlt } = await pruefeAttrappe({ stufe: 'zahlung', vorher: nur(['payment.transfer']) });
    assert.deepEqual(verfehlt(), []);
    assert.equal(von(bericht, 'ausgleich.forderung').grund, 'Der Staat nennt die Vorgangsart payment.settlement nicht.');
  });

  it('zusammen mit wirtschaft läuft jede Prüfung nur einmal', async () => {
    const { bericht } = await pruefeAttrappe({ stufe: 'wirtschaft,zahlung', optionen: { schnittstelle: undefined } });
    for (const id of ZAHLUNG) assert.equal(bericht.pruefungen.filter((p) => p.id === id).length, 1);
  });
});
