// Vorgänge, bei denen der Prüfstaat das Protokoll führt und der geprüfte Staat nachrechnet (05, Abschnitte 7, 8 und 10)
import { gleich, pruefsumme, schreibDatum, schreibZeit, uuid } from '../werte.mjs';
import { schluesselpaar, unterschreibe, zerlege } from '../jws.mjs';
import { erwarteAlle } from './hilfe.mjs';
import { Pruefung } from '../bericht.mjs';
import { schlafe } from '../umgebung.mjs';
import { kopf, schritt, schrittkennung, staatDort, visumsantrag, vorgangVon } from './akte.mjs';
import { empfaengerDort } from './post.mjs';
import { bietetAn, mitUnbekanntemSchluessel } from './vorgaenge.mjs';

const GUT = { unterschrieben: true };
const TAG = 86400;
const jetzt = () => Math.floor(Date.now() / 1000);

/** Ersatz für den Vertrag, wenn der geprüfte Staat nur cases.generic nennt */
const BUCH = {
  type: 'pruefung.example:buch', version: 1, title: 'Gemeinsames Buch', category: 'test', roles: { party: { title: 'Beteiligter', many: true, min: 2 } }, opener: 'party', host: 'opener',
  states: { negotiation: { title: 'In Verhandlung' }, signature: { title: 'Zur Unterzeichnung' }, rejected: { title: 'Gescheitert', final: true } },
  actions: {
    open: { title: 'Eröffnen', to: 'negotiation', fields: [{ name: 'name', type: 'text', title: 'Name', required: true }, { name: 'text', type: 'longtext', title: 'Text', required: true }] },
    comment: { title: 'Anmerkung schreiben', by: ['party'], from: ['negotiation', 'signature'], concurrent: true, fields: [{ name: 'comment', type: 'longtext', title: 'Anmerkung', required: true }] },
    agree: { title: 'Zustimmen', by: ['party'], from: ['negotiation'], to: 'signature', when: 'all', pins: ['name', 'text'] },
    reject: { title: 'Beenden', by: ['party'], from: ['negotiation', 'signature'], to: 'rejected' },
  },
};

/** Eine Rolle heißt wie das Schlüsselwort in host. Das Protokoll führt trotzdem der Staat des Eröffnenden. */
const SCHLUESSELWORT = {
  type: 'pruefung.example:rollenname', version: 1, title: 'Rolle namens opener', category: 'test', roles: { gruender: { title: 'Gründer' }, opener: { title: 'Türöffner' } }, opener: 'gruender', host: 'opener',
  states: { offen: { title: 'Offen' }, zu: { title: 'Geschlossen', final: true } }, actions: { open: { title: 'Eröffnen', to: 'offen' }, schliessen: { title: 'Schließen', by: ['gruender', 'opener'], from: ['offen'], to: 'zu' } },
};

/** Der Eröffnende führt das Protokoll und stellt einem Teilnehmer der anderen Seite einen Nachweis aus. */
export const URKUNDE = {
  type: 'pruefung.example:urkunde', version: 1, title: 'Urkunde', category: 'test', roles: { aussteller: { title: 'Aussteller' }, inhaber: { title: 'Inhaber' } }, opener: 'aussteller', host: 'opener',
  states: { offen: { title: 'Offen' }, erledigt: { title: 'Erledigt', final: true } },
  actions: {
    open: { title: 'Eröffnen', to: 'offen' }, ausstellen: { title: 'Ausstellen', by: ['aussteller'], from: ['offen'], to: 'erledigt', issues: { kind: 'certificate', title: 'Urkunde', subject: 'inhaber' } },
    schliessen: { title: 'Schließen', by: ['aussteller', 'inhaber'], from: ['offen'], to: 'erledigt' },
  },
};

/** Baut einen Eintrag ohne die Prüfungen des Prüfstaats. So lassen sich auch falsche Protokolle schreiben. */
export function eintrag(von, s, { seq = 1, prev = null, status = 'negotiation', ...zusatz } = {}) {
  const i = zerlege(s).inhalt;
  return von.unterschreibe('entry', { mulink: '1.0', case: i.case, type: i.type, version: i.version, host: von.id, seq, prev, time: schreibZeit(jetzt()), status, step: s, ...zusatz });
}

/** Werkzeuge für Protokolle des Prüfstaats, null wenn der geprüfte Staat keine passende Vorgangsart nennt */
export function protokollwerkzeug(u) {
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  const vertrag = bietetAn(u, 'treaty');
  if (!vertrag && !bietetAn(u, 'cases.generic')) return null;
  const typ = vertrag ? 'treaty' : BUCH.type;
  const staatsmann = (s) => s.teilnehmer.get(`${s.id}.state`);
  const erster = (von = a, zusatz = {}) => von.schritt({
    vorgang: uuid(), typ, aktion: 'open', rolle: 'party', fuer: staatsmann(von), title: 'Vertrag der Prüfung', parties: { party: [von.beteiligter(staatsmann(von)), staatDort(u)] },
    daten: { name: 'Prüfvertrag', text: 'Artikel 1' }, ...(vertrag ? {} : { definition: BUCH }), ...zusatz,
  });
  const sende = (jws, von = a) => u.sende(von, 'case.entry', { entry: jws });
  /** Eröffnet einen Vorgang, den der geprüfte Staat annimmt, und liefert Funktionen für Folgeschritte. */
  const eroeffne = async (p, zusatz) => {
    const s = erster(a, zusatz);
    // Beteiligt sein kann auch ein Staat, mit dem der Prüfstaat nicht verbunden ist. Deshalb entsteht der Eintrag von Hand.
    const e1 = eintrag(a, s);
    a.uebernimmEintrag(e1);
    u.erwarte(p, await sende(e1), null, { ...GUT, was: 'erster Eintrag' });
    const id = vorgangVon(s);
    const weiter = (aktion, daten, o = {}) => schritt(a, id, aktion, { rolle: 'party', fuer: staatsmann(a), daten, ...o });
    return { id, e1, weiter, nimmAuf: (...x) => a.nimmSchrittAuf(weiter(...x), a.id) };
  };
  const abfrage = async (id) => (await u.sende(a, 'case.sync', { case: id, after: 0 })).ergebnis;
  /** Der Vorgang geht nach einer Ablehnung weiter: Ein richtiger zweiter Eintrag wird angenommen. */
  const gehtWeiter = async (p, { id, nimmAuf }, was) => {
    p.gleich((await abfrage(id))?.head?.seq, 1, `${was}: Nummer des letzten Eintrags`);
    u.erwarte(p, await sende(nimmAuf('comment', { comment: 'Es geht weiter' })), null, { ...GUT, was: `${was}: richtiger Eintrag danach` });
  };
  const anmerkung = (von, vorgang, e1, o = {}) => von.schritt({ vorgang, typ, aktion: 'comment', rolle: 'party', fuer: staatsmann(von), daten: { comment: `Von ${von.name}` }, basis: { seq: 1, digest: pruefsumme(e1) }, ...o });
  /** Fragt der geprüfte Staat den Fremdstaat nach diesem Vorgang, antwortet der mit einem erfundenen Protokoll. */
  const erfinde = (vorgang) => u.abfangen.push((e) => {
    if (e.staat !== f || e.nachricht?.type !== 'case.sync' || e.nachricht.body?.case !== vorgang) return null;
    const e1 = eintrag(f, erster(f, { vorgang }));
    const e2 = eintrag(f, anmerkung(f, vorgang, e1), { seq: 2, prev: pruefsumme(e1) });
    return { status: 200, koerper: { receipt: f.quittung(e.nachricht, zerlege(e.jws), 'accepted', { known: true, entries: [e1, e2], head: { seq: 2, digest: pruefsumme(e2) } }) } };
  });
  return { typ, staatsmann, erster, eintrag, sende, eroeffne, abfrage, gehtWeiter, anmerkung, erfinde };
}

export async function pruefeProtokollnachbau(u) {
  const { bericht: b } = u;
  const [a, f, c, d] = ['pruefstaat', 'fremd', 'dritter', 'nirgends'].map((k) => u.staaten.get(k));
  const an = u.ziel.id;
  b.gruppe('Einträge eines anderen Protokollführers');
  const werkzeug = protokollwerkzeug(u);
  if (!werkzeug) return b.lasseAus([['eintrag', 'Einträge übernehmen und nachrechnen', '05, Abschnitt 7']], 'Der Staat nennt weder treaty noch cases.generic.');
  const { typ, staatsmann, erster, eintrag, sende, eroeffne, abfrage, gehtWeiter, anmerkung: comment } = werkzeug;
  const versuche = (id, titel, regel, code, liste) => b.pruefe(id, titel, regel, (p) => erwarteAlle(u, p, liste, code, GUT));

  await b.pruefe('eintrag.erster', 'Der erste Eintrag wird angenommen, auch noch einmal, und die Kopie ist vollständig', '05, Abschnitte 7, Nr. 8, und 8', async (p) => {
    const { id, e1, nimmAuf } = await eroeffne(p);
    const x = await sende(e1);
    u.erwarte(p, x, null, { ...GUT, was: 'derselbe Eintrag noch einmal' });
    p.gleich(x.ergebnis.seq, 1, 'seq');
    const e2 = nimmAuf('comment', { comment: 'Eine Anmerkung' });
    u.erwarte(p, await sende(e2), null, { ...GUT, was: 'zweiter Eintrag' });
    const stand = await abfrage(id);
    p.wahr(gleich(stand, { known: true, entries: [e1, e2], head: kopf(a, id) }), `case.sync liefert einen anderen Stand: ${JSON.stringify(stand).slice(0, 200)}`);
  });
  await b.pruefe('eintrag.gleichzeitig', '10 gleichzeitige Zustellungen desselben Eintrags wirken einmal', '04, Abschnitt 4; 05, Abschnitt 7, Nr. 8', async (p) => {
    const { id, nimmAuf } = await eroeffne(p);
    const e2 = nimmAuf('comment', { comment: 'Eine Anmerkung' });
    const alle = await Promise.all(Array.from({ length: 10 }, () => sende(e2)));
    const schlecht = alle.filter((x) => x.code !== null && x.fehler?.temporary !== true);
    p.wahr(schlecht.length === 0 && alle.some((x) => x.code === null), `${schlecht.length} Zustellungen wurden endgültig abgelehnt (${schlecht[0]?.code ?? schlecht[0]?.roh?.fehler ?? ''}).`);
    p.gleich((await abfrage(id))?.entries?.length, 2, 'Zahl der Einträge');
  });
  await b.pruefe('eintrag.luecke', 'Fehlt ein Eintrag, ist die Antwort gap mit der letzten Nummer in details.have', '05, Abschnitt 7, Nr. 10', async (p) => {
    // Der Abgleich, den der Server jetzt schicken muss, wird zuerst auf eine andere Adresse umgeleitet.
    u.falle = `${u.basis}/falle`;
    u.luecke = { beginn: Date.now(), erste: null };
    u.abfangen.push((e) => {
      if (e.staat !== a || e.nachricht?.type !== 'case.sync' || e.nachricht.body?.case !== u.luecke.id || u.luecke.erste) return null;
      u.luecke.erste = e;
      return { status: 307, koerper: '', koepfe: { Location: u.falle } };
    });
    const { id, nimmAuf } = await eroeffne(p);
    u.luecke.id = id;
    nimmAuf('comment', { comment: 'Dieser Eintrag geht verloren' });
    const e3 = nimmAuf('comment', { comment: 'Dieser kommt zuerst' });
    const x = await sende(e3);
    u.erwarte(p, x, 'gap', GUT);
    p.gleich(x.fehler.details?.have, 1, 'details.have');
    p.gleich(x.fehler.temporary, true, 'temporary');
  });
  await b.pruefe('eintrag.zwei-fassungen', 'Zwei Fassungen derselben Nummer ergeben conflict und halten den Vorgang an, die erste bleibt', '05, Abschnitte 7, Nr. 8 und 9, und 10', async (p) => {
    const { id, e1, weiter } = await eroeffne(p);
    const [x2, y2] = ['erste', 'zweite'].map((was) => eintrag(a, weiter('comment', { comment: `Die ${was} Fassung` }), { seq: 2, prev: pruefsumme(e1) }));
    u.erwarte(p, await sende(x2), null, { ...GUT, was: 'erste Fassung' });
    u.erwarte(p, await sende(y2), 'conflict', { ...GUT, was: 'zweite Fassung' });
    u.erwarte(p, await sende(eintrag(a, weiter('comment', { comment: 'Nach dem Anhalten' }), { seq: 3, prev: pruefsumme(x2) })), 'conflict', { ...GUT, was: 'der nächste Eintrag im angehaltenen Vorgang' });
    const stand = await abfrage(id);
    p.wahr(gleich(stand?.entries, [e1, x2]), 'case.sync liefert nicht mehr genau die erste Fassung.');
  });
  await b.pruefe('eintrag.nachrechnen', 'Falscher Zustand und falsche Kette ergeben conflict, unerlaubte Schritte den Fehler der Auswertung, und der Vorgang ist angehalten', '05, Abschnitte 5, 7, Nr. 9, 12 und 17, und 10', async (p) => {
    const faelle = [
      ['falscher Zustand', 'conflict', (w, e1) => eintrag(a, w('comment', { comment: 'x' }), { seq: 2, prev: pruefsumme(e1), status: 'signature' })],
      ['falsche Prüfsumme in prev', 'conflict', (w) => eintrag(a, w('comment', { comment: 'x' }), { seq: 2, prev: '0'.repeat(64) })],
      ['Aktion gibt es nicht', 'invalid_transition', (w, e1) => eintrag(a, w('explode', {}), { seq: 2, prev: pruefsumme(e1) })],
      ['Pflichtfeld fehlt', 'invalid_data', (w, e1) => eintrag(a, w('comment', {}), { seq: 2, prev: pruefsumme(e1) })],
      ['Handelnder ist nicht beteiligt', 'not_allowed', (w, e1) => eintrag(a, w('comment', { comment: 'x' }, { fuer: a.amt }), { seq: 2, prev: pruefsumme(e1) })],
      ['Prüfsumme der falschen Fassung', 'conflict', (w, e1) => eintrag(a, w('agree', {}, { pins: { name: '0'.repeat(64), text: '0'.repeat(64) } }), { seq: 2, prev: pruefsumme(e1) })],
      ['Bezug auf einen falschen Eintrag', 'conflict', (w, e1) => eintrag(a, w('agree', {}, { basis: { seq: 1, digest: '0'.repeat(64) }, pins: { name: pruefsumme('Prüfvertrag'), text: pruefsumme('Artikel 1') } }), { seq: 2, prev: pruefsumme(e1) })],
    ];
    const falsch = [];
    for (const [was, code, baue] of faelle) {
      const { id, e1, weiter } = await eroeffne(p);
      try {
        u.erwarte(p, await sende(baue(weiter, e1)), code, { ...GUT, was });
        p.gleich((await abfrage(id))?.head?.seq, 1, `${was}: Nummer des letzten Eintrags danach`);
        u.erwarte(p, await sende(eintrag(a, weiter('comment', { comment: 'Nach dem Anhalten' }), { seq: 2, prev: pruefsumme(e1) })), 'conflict', { ...GUT, was: `${was}, richtiger Eintrag danach` });
      } catch (e) {
        falsch.push(e.message);
      }
    }
    p.leer(falsch, `${falsch.length} von ${faelle.length} Fällen`);
  });
  await b.pruefe('eintrag.zustimmung', 'Eine Zustimmung wird nachgerechnet, eine zweite desselben Beteiligten ergibt invalid_transition', '05, Abschnitt 5, Punkte 8 und 10', async (p) => {
    const { weiter, nimmAuf } = await eroeffne(p);
    const pins = { name: pruefsumme('Prüfvertrag'), text: pruefsumme('Artikel 1') };
    const e2 = nimmAuf('agree', {}, { pins });
    u.erwarte(p, await sende(e2), null, { ...GUT, was: 'erste Zustimmung' });
    u.erwarte(p, await sende(eintrag(a, weiter('agree', {}, { pins }), { seq: 3, prev: pruefsumme(e2) })), 'invalid_transition', { ...GUT, was: 'zweite Zustimmung' });
  });
  await b.pruefe('eintrag.schritt-zweimal', 'Steht die Kennung eines Schritts schon in einem früheren Eintrag, ist die Antwort conflict, und der Vorgang ist angehalten', '05, Abschnitt 7, Nr. 19', async (p) => {
    const falsch = [];
    for (const was of ['derselbe Schritt', 'ein anderer Schritt mit derselben Kennung']) {
      const { id, weiter, nimmAuf } = await eroeffne(p);
      const e2 = nimmAuf('comment', { comment: 'Einmal' });
      u.erwarte(p, await sende(e2), null, { ...GUT, was: 'zweiter Eintrag' });
      const erster = zerlege(e2).inhalt.step;
      const zweiter = was === 'derselbe Schritt' ? erster : a.unterschreibe('step', { ...zerlege(weiter('comment', { comment: 'Etwas anderes' })).inhalt, step: schrittkennung(erster) });
      try {
        u.erwarte(p, await sende(eintrag(a, zweiter, { seq: 3, prev: pruefsumme(e2) })), 'conflict', { ...GUT, was });
        p.gleich((await abfrage(id))?.head?.seq, 2, `${was}: Nummer des letzten Eintrags danach`);
        u.erwarte(p, await sende(nimmAuf('comment', { comment: 'Nach dem Anhalten' })), 'conflict', { ...GUT, was: `${was}, richtiger Eintrag danach` });
      } catch (e) {
        falsch.push(e.message);
      }
    }
    p.leer(falsch, `${falsch.length} von 2 Fällen`);
  });
  const kaputt = (jws) => `${jws.slice(0, -86)}${'A'.repeat(86)}`;
  await versuche('eintrag.unterschrift', 'Falsche Unterschriften von Protokollführer oder Verfasser ergeben invalid_signature', '05, Abschnitt 7, Nr. 2, 3 und 6', 'invalid_signature', [
    ['Eintrag eines anderen Staates', () => sende(eintrag(f, erster(f)))], ['veränderter Eintrag', () => sende(kaputt(eintrag(a, erster())))], ['veränderter Schritt', () => sende(eintrag(a, kaputt(erster())))],
  ]);
  await versuche('eintrag.schluessel', 'Ein unbekannter Schlüssel des Protokollführers ergibt unknown_key', '05, Abschnitt 7, Nr. 3', 'unknown_key', [
    ['Schlüssel k9', () => sende(unterschreibe('mulink-entry+jws', zerlege(eintrag(a, erster())).inhalt, `${a.id}#k9`, schluesselpaar()))],
  ]);
  await versuche('eintrag.zukunft', 'Ein Eintrag aus der Zukunft ergibt invalid_data', '05, Abschnitt 7, Nr. 1', 'invalid_data', [['15 Minuten', () => sende(eintrag(a, erster(), { time: schreibZeit(jetzt() + 900) }))]]);
  await versuche('eintrag.handelnder', 'Ein Handelnder aus einem anderen Staat ergibt invalid_data', '05, Abschnitt 7, Nr. 4; 07, Abschnitt 3', 'invalid_data', [['Figur des Fremdstaats', () => sende(eintrag(a, erster(a, { actor: f.handelnder(f.person) })))]]);
  const anders = eintrag(a, erster(), { case: uuid() });
  await versuche('eintrag.aufbau', 'Eintrag und Schritt müssen zusammenpassen, der erste Schritt ist open, sonst invalid_data', '05, Abschnitt 7, Nr. 1, 4 und 14', 'invalid_data', [
    ['anderer Vorgang im Schritt', () => sende(anders)], ['host ist nicht der Unterzeichner', () => sende(eintrag(a, erster(), { host: f.id }))],
    ['erster Schritt ist nicht open', () => sende(eintrag(a, a.schritt({ vorgang: uuid(), typ, aktion: 'comment', rolle: 'party', fuer: staatsmann(a), daten: { comment: 'x' }, basis: { seq: 1, digest: '0'.repeat(64) } })))],
    ...(u.visastelle ? [['Protokoll beim falschen Staat', () => sende(eintrag(a, visumsantrag(u, a), { status: 'submitted' }))]] : []),
  ]);
  await b.pruefe('eintrag.luecke-unbekannt', 'Ein zweiter Eintrag zu einem unbekannten Vorgang ergibt gap mit details.have 0', '05, Abschnitt 7, Nr. 10', async (p) => {
    const s = erster();
    const x = await sende(eintrag(a, a.schritt({ vorgang: vorgangVon(s), typ, aktion: 'comment', rolle: 'party', fuer: staatsmann(a), daten: { comment: 'x' }, basis: { seq: 1, digest: '0'.repeat(64) } }), { seq: 2, prev: '0'.repeat(64) }));
    u.erwarte(p, x, 'gap', GUT);
    p.gleich(x.fehler.details?.have, 0, 'details.have');
  });
  await versuche('eintrag.unbeteiligt', 'Ein Vorgang ohne Beteiligte des Empfängers ergibt not_allowed', '05, Abschnitt 7, Nr. 15', 'not_allowed', [['zwei fremde Staaten', () => sende(eintrag(a, erster(a, { parties: { party: [a.beteiligter(staatsmann(a)), f.beteiligter(staatsmann(f))] } })))]]);
  await versuche('eintrag.teilnehmer', 'Ein eigener Beteiligter, den es nicht gibt, ergibt unknown_recipient', '05, Abschnitt 7, Nr. 16', 'unknown_recipient', [
    ['unbekannter Teilnehmer', () => sende(eintrag(a, erster(a, { parties: { party: [a.beteiligter(staatsmann(a)), { ...staatDort(u), id: `${an}.gibtesnicht234567` }] } })))],
  ]);
  await versuche('eintrag.vorgangsart', 'Eine Vorgangsart, die der Staat nicht kennt, ergibt unsupported', '05, Abschnitt 7, Nr. 13 und 16', 'unsupported', [['unbekannter Name', () => sende(eintrag(a, erster(a, { typ: 'pruefung.unbekannt', definition: undefined })))]]);

  if (bietetAn(u, 'cases.generic')) await b.pruefe('eintrag.schluesselwort', 'host: "opener" meint den Staat des Eröffnenden, auch wenn eine Rolle so heißt', '05, Abschnitt 2.1', async (p) => {
    const s = a.schritt({ vorgang: uuid(), typ: SCHLUESSELWORT.type, aktion: 'open', rolle: 'gruender', fuer: staatsmann(a), title: 'Rollenname', parties: { gruender: [a.beteiligter(staatsmann(a))], opener: [staatDort(u)] }, definition: SCHLUESSELWORT });
    u.erwarte(p, await sende(eintrag(a, s, { status: 'offen' })), null, GUT);
  });

  await b.pruefe('eintrag.adresse', 'Fehlt die address eines Beteiligten oder ist sie bei einem dritten Staat keine Adresse, wird der Eintrag trotzdem übernommen', '05, Abschnitt 3, address', (p) => {
    const ohne = ({ address: _address, ...rest }) => rest;
    const falsch = (x) => ({ ...x, address: 'keine Adresse' });
    const mit = (...party) => () => sende(eintrag(a, erster(a, { parties: { party } })));
    const [hier, dritter] = [a, f].map((s) => s.beteiligter(staatsmann(s)));
    return erwarteAlle(u, p, [
      ['dritter Staat ohne address', mit(hier, staatDort(u), ohne(dritter))], ['dritter Staat, address ist keine Adresse', mit(hier, staatDort(u), falsch(dritter))],
      // Der geprüfte Staat ist hier selbst ein dritter Staat, weil er weder verfasst noch das Protokoll führt.
      ['geprüfter Staat ohne address', mit(hier, ohne(staatDort(u)))], ['geprüfter Staat, address ist keine Adresse', mit(hier, falsch(staatDort(u)))],
      ['Verfasser ohne address', mit(ohne(hier), staatDort(u), dritter)],
    ], null, GUT);
  });
  if (bietetAn(u, 'cases.generic')) await pruefeUrkunden(u, werkzeug);

  await b.pruefe('eintrag.fremder-fuehrer', 'Ein Staat, der das Protokoll nicht führt, kann nichts eintragen und nichts anhalten', '05, Abschnitt 7, Nr. 7', async (p) => {
    const vorgang = await eroeffne(p);
    const x = await sende(eintrag(f, comment(f, vorgang.id, vorgang.e1), { seq: 2, prev: pruefsumme(vorgang.e1) }), f);
    u.erwarte(p, x, 'gap', { ...GUT, was: 'Eintrag 2 eines unbeteiligten Staates' });
    p.gleich(x.fehler.details?.have, 0, 'details.have');
    u.erwarte(p, await sende(eintrag(f, erster(f, { vorgang: vorgang.id })), f), 'conflict', { ...GUT, was: 'Eintrag 1 eines unbeteiligten Staates' });
    await gehtWeiter(p, vorgang, 'nach dem unbeteiligten Staat');
    const mitFremdem = await eroeffne(p, { parties: { party: [a, f].map((s) => s.beteiligter(staatsmann(s))).concat(staatDort(u)) } });
    u.erwarte(p, await sende(eintrag(f, comment(f, mitFremdem.id, mitFremdem.e1), { seq: 2, prev: pruefsumme(mitFremdem.e1) }), f), 'conflict', { ...GUT, was: 'Eintrag 2 eines beteiligten Staates' });
    await gehtWeiter(p, mitFremdem, 'nach dem beteiligten Staat');
  });

  await b.pruefe('eintrag.fremder-gleich', 'Ein Unbeteiligter bekommt auf Eintrag 2 dieselbe Antwort, ob es den Vorgang gibt oder nicht', '05, Abschnitt 7, Falscher Protokollführer', async (p) => {
    const vorgang = await eroeffne(p);
    const unbekannt = uuid();
    // Der Server soll jetzt beide Male nachfragen. Der Fremdstaat antwortet ihm mit einem erfundenen Protokoll. Die Folgen prüft pruefeFolgen.
    u.fremder = { vorgang, unbekannt, beginn: Date.now() };
    werkzeug.erfinde(vorgang.id);
    const antworten = [];
    for (const [was, id] of [['bekannter Vorgang', vorgang.id], ['unbekannter Vorgang', unbekannt]]) {
      const x = await sende(eintrag(f, comment(f, id, vorgang.e1), { seq: 2, prev: pruefsumme(vorgang.e1) }), f);
      u.erwarte(p, x, 'gap', { ...GUT, was });
      antworten.push([x.fehler, x.ergebnis]);
    }
    p.wahr(gleich(...antworten), `Die Antworten unterscheiden sich: ${antworten.map((x) => JSON.stringify(x[0])).join(' und ')}.`);
  });
  const rueckzug = (von, vorgang, s) => u.sende(von, 'case.sync', { case: vorgang, after: 0, withdraw: s });
  await b.pruefe('rueckzug.falscher-fuehrer', 'Führt ein anderer Staat das Protokoll, ergibt withdraw eines Beteiligten invalid_request und sperrt nichts', '05, Abschnitt 9', async (p) => {
    const { id, e1, weiter } = await eroeffne(p, { parties: { party: [a, f].map((s) => s.beteiligter(staatsmann(s))).concat(staatDort(u)) } });
    const s = comment(f, id, e1);
    u.erwarte(p, await rueckzug(f, id, schrittkennung(s)), 'invalid_request', { ...GUT, was: 'Rückzug eines Beteiligten' });
    u.erwarte(p, await rueckzug(a, id, schrittkennung(weiter('comment', { comment: 'x' }))), 'invalid_request', { ...GUT, was: 'Rückzug des Protokollführers selbst' });
    u.erwarte(p, await sende(eintrag(a, s, { seq: 2, prev: pruefsumme(e1) })), null, { ...GUT, was: 'Eintrag mit genau diesem Schritt' });
  });
  await b.pruefe('rueckzug.unbeteiligt', 'Ein Unbeteiligter bekommt auf withdraw dieselbe Antwort wie bei einem unbekannten Vorgang', '05, Abschnitt 9', async (p) => {
    const { id } = await eroeffne(p);
    for (const [was, vorgang] of [['bekannter Vorgang', id], ['unbekannter Vorgang', uuid()]]) {
      const x = await rueckzug(f, vorgang, uuid());
      u.erwarte(p, x, null, { ...GUT, was });
      p.wahr(gleich(x.ergebnis, { known: false, entries: [], withdrawn: true }), `${was}: Das Ergebnis ist ${JSON.stringify(x.ergebnis).slice(0, 200)}.`);
    }
  });

  const mitDrittem = (dritter) => ({ parties: { party: [a.beteiligter(staatsmann(a)), staatDort(u), dritter.beteiligter(staatsmann(dritter))] } });
  await b.pruefe('eintrag.dritter', 'Den Schlüssel eines unbekannten dritten Staates sucht der Server über dessen Adresse und nimmt den Eintrag dann auf', '05, Abschnitt 7, Nr. 5, Unterschrift des Verfassers', async (p) => {
    const { id, e1 } = await eroeffne(p, mitDrittem(c));
    const beginn = Date.now();
    u.erwarte(p, await sende(eintrag(a, comment(c, id, e1), { seq: 2, prev: pruefsumme(e1) })), null, GUT);
    const abrufe = u.gegenstelle.anfragen.filter((x) => x.pfad.endsWith('/dritter/.well-known/mulink.json'));
    p.wahr(abrufe.length > 0, 'Der Server hat das Hostdokument des dritten Staates nie abgerufen.');
    if (!abrufe.some((x) => x.zeit >= beginn)) p.hinweis('Der Server kannte den dritten Staat schon aus einem früheren Abruf.');
  });
  await b.pruefe('eintrag.schritt-fremd', 'Gehört die Kennung eines Schritts schon zu einem Schritt eines anderen Verfassers, ist die Antwort ebenfalls conflict, und der Vorgang ist angehalten', '05, Abschnitt 7, Nr. 19', async (p) => {
    const { id, e1 } = await eroeffne(p, mitDrittem(c));
    const fremder = comment(c, id, e1);
    const e2 = eintrag(a, fremder, { seq: 2, prev: pruefsumme(e1) });
    u.erwarte(p, await sende(e2), null, { ...GUT, was: 'Schritt des dritten Staates' });
    const eigener = (zusatz) => a.unterschreibe('step', { ...zerlege(comment(a, id, e1, { basis: { seq: 2, digest: pruefsumme(e2) } })).inhalt, ...zusatz });
    const dritter = (s) => sende(eintrag(a, s, { seq: 3, prev: pruefsumme(e2) }));
    u.erwarte(p, await dritter(eigener({ step: schrittkennung(fremder) })), 'conflict', { ...GUT, was: 'eigener Schritt mit derselben Kennung' });
    p.gleich((await abfrage(id))?.head?.seq, 2, 'Nummer des letzten Eintrags danach');
    u.erwarte(p, await dritter(eigener({})), 'conflict', { ...GUT, was: 'richtiger Eintrag danach' });
  });
  await b.pruefe('eintrag.dritter-falsch', 'Passt die Unterschrift des dritten Staates nicht, ist die Antwort invalid_signature, und der Vorgang geht weiter', '05, Abschnitt 7, Nr. 6', async (p) => {
    const vorgang = await eroeffne(p, mitDrittem(c));
    u.erwarte(p, await sende(eintrag(a, kaputt(comment(c, vorgang.id, vorgang.e1)), { seq: 2, prev: pruefsumme(vorgang.e1) })), 'invalid_signature', GUT);
    await gehtWeiter(p, vorgang, 'danach');
  });
  await b.pruefe('eintrag.dritter-unerreichbar', 'Ist der Schlüssel des dritten Staates nicht zu bekommen, ist die Antwort unavailable, und der Vorgang geht weiter', '05, Abschnitt 7, Nr. 5, Unterschrift des Verfassers', async (p) => {
    const vorgang = await eroeffne(p, mitDrittem(d));
    const e2 = eintrag(a, comment(d, vorgang.id, vorgang.e1), { seq: 2, prev: pruefsumme(vorgang.e1) });
    for (const was of ['zum ersten Mal', 'noch einmal']) u.erwarte(p, await sende(e2), 'unavailable', { ...GUT, was });
    await gehtWeiter(p, vorgang, 'danach');
  });
  await b.pruefe('eintrag.schluessel-zeit', 'Galt der bekannte Schlüssel des Verfassers zum Zeitpunkt des Schritts nicht, ist die Antwort unknown_key, und der Vorgang geht weiter', '05, Abschnitt 7, Nr. 6, Unterschrift des Verfassers', async (p) => {
    const vorgang = await eroeffne(p);
    // „alt“ ist seit gestern ausgemustert, der Schritt ist von jetzt.
    const s = vorgang.weiter('comment', { comment: 'Mit altem Schlüssel' }, { kid: 'alt' });
    u.erwarte(p, await sende(eintrag(a, s, { seq: 2, prev: pruefsumme(vorgang.e1) })), 'unknown_key', GUT);
    await gehtWeiter(p, vorgang, 'danach');
  });
  await b.pruefe('eintrag.widerrufen', 'Der Schritt eines widerrufenen Schlüssels zählt nur in einem Eintrag, der spätestens 600 Sekunden nach dem Widerruf entstand', '05, Abschnitt 7, Nr. 11; 02, Abschnitt 5, Schritte', async (p) => {
    // Der Schlüssel „verloren“ ist seit gestern widerrufen. Schritt und Eintrag tragen Zeiten von davor oder von heute.
    const frueher = jetzt() - 1.5 * TAG;
    const alt = (zusatz) => erster(a, { kid: 'verloren', zeit: frueher, ...zusatz });
    u.erwarte(p, await sende(eintrag(a, alt())), 'invalid_signature', { ...GUT, was: 'Eintrag von heute' });
    u.erwarte(p, await sende(eintrag(a, alt(), { time: schreibZeit(frueher + 60) })), null, { ...GUT, was: 'Eintrag von vor dem Widerruf' });
    const vorgang = await eroeffne(p);
    const s = vorgang.weiter('comment', { comment: 'Rückdatiert' }, { kid: 'verloren', zeit: frueher });
    u.erwarte(p, await sende(eintrag(a, s, { seq: 2, prev: pruefsumme(vorgang.e1), time: schreibZeit(frueher + 60) })), 'invalid_signature', { ...GUT, was: 'rückdatierter Eintrag nach einem von heute' });
    await gehtWeiter(p, vorgang, 'danach');
  });
  return true;
}

/** Nachweise aus Vorgängen, deren Protokoll der Prüfstaat führt (05, Abschnitt 12, und Abschnitt 7, Nr. 18) */
async function pruefeUrkunden(u, { eintrag, sende, abfrage }) {
  const { bericht: b } = u;
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  const { kind, ...inhaber } = empfaengerDort(u);
  const weiter = (id, e1, aktion, daten = {}) => a.schritt({ vorgang: id, typ: URKUNDE.type, aktion, rolle: 'aussteller', fuer: a.amt, daten, basis: { seq: 1, digest: pruefsumme(e1) } });
  const folge = (e1, s) => sende(eintrag(a, s, { seq: 2, prev: pruefsumme(e1), status: 'erledigt' }));
  /** Eröffnet einen Vorgang und schickt den Eintrag mit dem Nachweis. `baue` verändert ihn vorher. */
  const stelleAus = async (p, zusatz = {}, baue = (x) => x) => {
    const id = uuid();
    const parties = { aussteller: [a.beteiligter(a.amt)], inhaber: [{ state: u.ziel.id, ...inhaber, kind }] };
    const e1 = eintrag(a, a.schritt({ vorgang: id, typ: URKUNDE.type, aktion: 'open', rolle: 'aussteller', fuer: a.amt, title: 'Urkunde der Prüfung', parties, definition: URKUNDE }), { status: 'offen' });
    u.erwarte(p, await sende(e1), null, { ...GUT, was: 'erster Eintrag' });
    const credential = baue(a.stelleAus({ art: 'certificate', titel: 'Urkunde', aussteller: a.amt, inhaber, angaben: { zweck: 'Prüfung' }, von: schreibDatum(jetzt()), vorgang: id, ...zusatz }));
    return { id, e1, antwort: await folge(e1, weiter(id, e1, 'ausstellen', { credential })) };
  };
  const istAngehalten = async (p, { id, e1 }, was) => {
    p.gleich((await abfrage(id))?.head?.seq, 1, `${was}: Nummer des letzten Eintrags danach`);
    u.erwarte(p, await folge(e1, weiter(id, e1, 'schliessen')), 'conflict', { ...GUT, was: `${was}, richtiger Eintrag danach` });
  };
  await b.pruefe('eintrag.nachweis', 'Ein Nachweis im Eintrag wird geprüft: Passt er nicht zum Vorgang, ist die Antwort invalid_data, und der Vorgang ist angehalten', '05, Abschnitte 7, Nr. 18, und 12', async (p) => {
    for (const [was, zusatz, baue] of [['anderer Vorgang', { vorgang: uuid() }], ['falsche Unterschrift', {}, (x) => `${x.slice(0, -86)}${'A'.repeat(86)}`]]) {
      const x = await stelleAus(p, zusatz, baue);
      u.erwarte(p, x.antwort, 'invalid_data', { ...GUT, was });
      await istAngehalten(p, x, was);
    }
    u.erwarte(p, (await stelleAus(p)).antwort, null, { ...GUT, was: 'richtiger Nachweis' });
  });
  const hebtAuf = (p) => bietetAn(u, 'credentials') || p.auslassen('Der Staat nennt die Fähigkeit credentials nicht. Ob er Nachweise aufhebt, ist nicht zu sehen.');
  await b.pruefe('eintrag.nachweis-nummer', 'Liegt unter der Nummer schon ein anderer Nachweis desselben Ausstellers, ist die Antwort conflict, und der Vorgang ist angehalten', '05, Abschnitte 7, Nr. 18, und 12', async (p) => {
    hebtAuf(p);
    const id = uuid();
    u.erwarte(p, (await stelleAus(p, { id })).antwort, null, { ...GUT, was: 'erster Nachweis' });
    const x = await stelleAus(p, { id });
    u.erwarte(p, x.antwort, 'conflict', { ...GUT, was: 'dieselbe Nummer aus einem anderen Vorgang' });
    await istAngehalten(p, x, 'dieselbe Nummer');
  });
  await b.pruefe('eintrag.nachweis-fremde-nummer', 'Liegt unter der Nummer nur ein Nachweis eines anderen Ausstellers, stört das den Vorgang nicht', '05, Abschnitt 12; 07, Abschnitt 5, Punkt 4', async (p) => {
    hebtAuf(p);
    const id = uuid();
    const fremder = f.stelleAus({ id, art: 'certificate', titel: 'Urkunde', aussteller: f.amt, inhaber, angaben: { zweck: 'Prüfung' }, von: schreibDatum(jetzt()) });
    u.erwarte(p, await u.sende(f, 'credential.issue', { credential: fremder }), null, { ...GUT, was: 'Nachweis des Fremdstaats' });
    u.erwarte(p, (await stelleAus(p, { id })).antwort, null, { ...GUT, was: 'Eintrag mit derselben Nummer' });
  });
  await b.pruefe('eintrag.nachweis-schluessel', 'Ist nur der Schlüssel des Nachweises unbekannt, wird der Eintrag trotzdem übernommen', '05, Abschnitt 12, Prüfung, Nr. 6', async (p) => {
    u.erwarte(p, (await stelleAus(p, {}, (x) => mitUnbekanntemSchluessel(a, x))).antwort, null, GUT);
  });
  await b.pruefe('eintrag.nachweis-ersetzt', 'Ein richtig unterschriebener Nachweis ersetzt einen aus einem Vorgang, dessen Unterschrift sich nicht prüfen lässt', '07, Abschnitt 5, Punkt 4; 05, Abschnitt 12', async (p) => {
    hebtAuf(p);
    const id = uuid();
    const zugestellt = (titel) => u.sende(a, 'credential.issue', { credential: a.stelleAus({ id, art: 'certificate', titel, aussteller: a.amt, inhaber, angaben: { zweck: 'Prüfung' }, von: schreibDatum(jetzt()) }) });
    u.erwarte(p, (await stelleAus(p, { id }, (x) => mitUnbekanntemSchluessel(a, x))).antwort, null, { ...GUT, was: 'Eintrag mit unbekanntem Schlüssel' });
    u.erwarte(p, await zugestellt('Richtig unterschrieben'), null, { ...GUT, was: 'richtig unterschriebener Nachweis mit anderem Inhalt' });
    u.erwarte(p, await zugestellt('Noch ein anderer'), 'conflict', { ...GUT, was: 'danach ein weiterer mit anderem Inhalt' });
  });
}

/** Eine bloße Behauptung in case.list hält nichts an (05, Abschnitt 8). Die geprüfte Seite muss dafür case.list schicken. */
export async function pruefeListenvergleich(u, lasseHandeln, frist) {
  const werkzeug = protokollwerkzeug(u);
  if (!werkzeug) return;
  const a = u.staaten.get('pruefstaat');
  await u.bericht.pruefe('abgleich.angabe', 'Nennt case.list eine andere Prüfsumme, holt der Server die Einträge ab dieser Nummer und hält den Vorgang nicht an', '05, Abschnitt 8, case.list auswerten', async (p) => {
    const { sende, eroeffne } = werkzeug;
    const { id, nimmAuf } = await eroeffne(p);
    u.erwarte(p, await sende(nimmAuf('comment', { comment: 'Zweiter Eintrag' })), null, { ...GUT, was: 'zweiter Eintrag' });
    a.vorgangsliste = () => ({ cases: [{ case: id, seq: 2, digest: 'f'.repeat(64), host: a.id }] });
    try {
      const beginn = Date.now();
      await lasseHandeln(u, p, 'abgleich', { PRUEF_AN: a.adresse, PRUEF_KENNUNG: a.id }, { freiwillig: true });
      const liste = await u.warteAufNachricht(a, 'case.list', frist, (e) => e.zeit >= beginn);
      p.wahr(liste !== null, `In ${frist / 1000} Sekunden kam kein case.list.`);
      const abgleich = await u.warteAufNachricht(a, 'case.sync', frist, (e) => e.zeit >= beginn && e.nachricht.body?.case === id);
      p.wahr(abgleich !== null, `In ${frist / 1000} Sekunden kam kein case.sync.`);
      p.gleich(abgleich.nachricht.body.after, 1, 'after');
    } finally {
      delete a.vorgangsliste;
    }
    u.erwarte(p, await sende(nimmAuf('comment', { comment: 'Dritter Eintrag' })), null, { ...GUT, was: 'der nächste Eintrag' });
  });
}

/**
 * Der Fremdstaat nennt in case.list einen Vorgang, an dem er nicht beteiligt ist, und einen erfundenen. Das wertet
 * pruefeFolgen aus, denn case.list kommt bei ihm erst an, wenn link.accept zugestellt ist.
 */
export async function bereiteFremdeListeVor(u, lasseHandeln) {
  const werkzeug = protokollwerkzeug(u);
  if (!werkzeug) return;
  const f = u.staaten.get('fremd');
  const p = new Pruefung();
  try {
    const vorgang = await werkzeug.eroeffne(p);
    const unbekannt = uuid();
    u.fremdeListe = { vorgang, unbekannt, beginn: Date.now() };
    werkzeug.erfinde(vorgang.id);
    f.vorgangsliste = () => ({ cases: [vorgang.id, unbekannt].sort().map((id) => ({ case: id, seq: 2, digest: 'f'.repeat(64), host: f.id })) });
    await lasseHandeln(u, p, 'abgleich', { PRUEF_AN: f.adresse, PRUEF_KENNUNG: f.id }, { freiwillig: true });
  } catch (fehler) {
    u.fremdeListe = { fehler };
  }
}

async function pruefeFremdeListe(u, frist) {
  const { vorgang, unbekannt, beginn, fehler } = u.fremdeListe;
  const { bericht: b } = u;
  const f = u.staaten.get('fremd');
  const warte = (typ, id) => u.warteAufNachricht(f, typ, Math.max(0, beginn + frist - Date.now()), (e) => e.zeit >= beginn && (id === undefined || e.nachricht.body?.case === id));
  let frage = null;
  await b.pruefe('abgleich.unbeteiligt', 'Nennt ein Unbeteiligter in case.list einen bekannten Vorgang, fragt der Server mit case.sync ab 0 nach, wie bei einem unbekannten', '05, Abschnitt 8, case.list auswerten', async (p) => {
    if (fehler) throw fehler;
    if (!(await warte('case.list'))) p.auslassen(`In ${frist / 1000} Sekunden kam beim Fremdstaat kein case.list an.`);
    const fragen = [['unbekannter Vorgang', await warte('case.sync', unbekannt)], ['bekannter Vorgang', frage = await warte('case.sync', vorgang.id)]];
    p.leer(fragen.flatMap(([was, e]) => (e === null ? [`${was}: In ${frist / 1000} Sekunden kam kein case.sync.`] : e.nachricht.body.after === 0 ? [] : [`${was}: after ist ${e.nachricht.body.after} statt 0.`])), 'Abweichungen');
  }, { soll: true });
  await b.pruefe('abgleich.unbeteiligt-folgenlos', 'Erfundene Einträge aus der Antwort darauf ändern nichts und halten nichts an', '05, Abschnitte 8, case.list auswerten, und 10', async (p) => {
    if (fehler) throw fehler;
    if (!frage) p.auslassen('Der Server hat den Unbeteiligten nicht gefragt.');
    await schlafe(500);
    await protokollwerkzeug(u).gehtWeiter(p, vorgang, 'nach der Antwort');
  });
  delete f.vorgangsliste;
}

/** Der Fremdstaat hat einen neuen Schlüssel, und der erste Schritt damit kommt in einem Eintrag des Prüfstaats an. */
export async function pruefeNeuenVerfasserschluessel(u) {
  const werkzeug = protokollwerkzeug(u);
  if (!werkzeug) return;
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  const { typ, staatsmann, eintrag, sende, eroeffne } = werkzeug;
  await u.bericht.pruefe('wechsel.verfasser', 'Kennt der Server den neuen Schlüssel eines Verfassers nicht, lädt er dessen Profil neu und nimmt den Eintrag dann auf', '05, Abschnitt 7, Nr. 5, Unterschrift des Verfassers', async (p) => {
    const { id, e1 } = await eroeffne(p, { parties: { party: [a, f].map((s) => s.beteiligter(staatsmann(s))).concat(staatDort(u)) } });
    const s = f.schritt({ vorgang: id, typ, aktion: 'comment', rolle: 'party', fuer: staatsmann(f), daten: { comment: 'Mit neuem Schlüssel' }, basis: { seq: 1, digest: pruefsumme(e1) } });
    u.erwarte(p, await sende(eintrag(a, s, { seq: 2, prev: pruefsumme(e1) })), null, GUT);
  });
}

/** Was der geprüfte Staat nach der Lücke von sich aus tun muss. Läuft am Ende. */
export async function pruefeFolgen(u, frist) {
  const { bericht: b } = u;
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  if (u.fremder) {
    const { vorgang, unbekannt, beginn } = u.fremder;
    const frage = (id) => u.warteAufNachricht(f, 'case.sync', Math.max(0, beginn + frist - Date.now()), (e) => e.nachricht.body?.case === id);
    const fragen = [['bekannter Vorgang', await frage(vorgang.id)], ['unbekannter Vorgang', await frage(unbekannt)]];
    await b.pruefe('luecke.fremder', 'Auch nach dem Eintrag eines Unbeteiligten fragt der Empfänger mit case.sync nach, ob es den Vorgang gibt oder nicht', '05, Abschnitt 7, Falscher Protokollführer', (p) => {
      const falsch = fragen.flatMap(([was, e]) => (e === null ? [`${was}: In ${frist / 1000} Sekunden kam kein case.sync.`] : [...e.maengel, ...(e.nachricht.body.after === 0 ? [] : [`after ist ${e.nachricht.body.after} statt 0.`])].map((m) => `${was}: ${m}`)));
      p.leer(falsch, 'Abweichungen');
    }, { soll: true });
    await b.pruefe('luecke.fremde-antwort', 'Erfundene Einträge aus der Antwort eines Unbeteiligten ändern nichts und halten nichts an', '05, Abschnitt 7, Falscher Protokollführer', async (p) => {
      if (!fragen[0][1]) p.auslassen('Der Server hat den Unbeteiligten nicht gefragt.');
      await schlafe(500);
      await protokollwerkzeug(u).gehtWeiter(p, vorgang, 'nach der Antwort');
    });
  }
  if (u.fremdeListe) await pruefeFremdeListe(u, frist);
  if (u.luecke?.id) {
    const { id, beginn } = u.luecke;
    const erste = await u.warteAufNachricht(a, 'case.sync', Math.max(0, beginn + frist - Date.now()), (e) => e.nachricht.body?.case === id);
    await b.pruefe('luecke.abgleich', 'Nach gap schickt der Empfänger selbst case.sync an den Protokollführer', '05, Abschnitt 7, Lücke', (p) => {
      p.wahr(erste !== null, `In ${frist / 1000} Sekunden kam kein case.sync.`);
      p.leer(erste.maengel, 'Mängel der Nachricht');
      p.gleich(erste.nachricht.body.after, 1, 'after');
    });
    if (erste) {
      const zweite = await u.warteAufNachricht(a, 'case.sync', Math.max(0, erste.zeit + frist - Date.now()), (e) => e !== erste && !e.ersatz && e.nachricht.body?.case === id);
      await b.pruefe('luecke.umleitung', 'Beim Zustellen folgt der Server keiner Umleitung', '03, Abschnitt 7, Umleitungen', (p) => p.wahr(!u.gegenstelle.anfragen.some((x) => x.pfad.endsWith('/falle')), 'Der Server hat die Nachricht an die Adresse aus der Umleitung geschickt.'));
      await b.pruefe('luecke.geschlossen', 'Danach ist die Kopie vollständig', '05, Abschnitte 7 und 8', async (p) => {
        if (!zweite) p.auslassen(`Die umgeleitete Nachricht wurde in ${frist / 1000} Sekunden nicht wiederholt. Die Wartezeiten sind nur empfohlen.`);
        for (let n = 0; n < 10; n++) {
          const x = await u.sende(a, 'case.sync', { case: id, after: 0 });
          if (x.ergebnis?.head?.seq === 3) return p.wahr(gleich(x.ergebnis.entries, a.vorgaenge.get(id).eintraege.map((e) => e.jws)), 'Die Einträge sind andere.');
          await new Promise((r) => setTimeout(r, 300));
        }
        return p.falsch('Der Server hat die fehlenden Einträge nicht übernommen.');
      });
    }
  }
}
