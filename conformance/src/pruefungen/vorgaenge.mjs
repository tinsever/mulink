// Vorgänge, bei denen der geprüfte Staat das Protokoll führt (05, Abschnitte 5, 6, 8, 9, 12 und 13)
import { gleich, pruefsumme, schreibDatum, schreibZeit, uuid } from '../werte.mjs';
import { schluesselpaar, unterschreibe, zerlege } from '../jws.mjs';
import { erwarteAlle, fallFuer } from './hilfe.mjs';
import { behoerdeDort, gleicheAb, handle, kopf, pruefeEintrag, schickeSchritt, schritt, schrittkennung, staatDort, visumsantrag, vorgangVon } from './akte.mjs';
import { datei, empfaengerDort } from './post.mjs';
import { pruefeGleichzeitige } from './kern.mjs';
import { schlafe } from '../umgebung.mjs';
import { PROBE, UNGUELTIG, feldprobe } from './probe.mjs';
import { KUERZEL } from '../spezifikation.mjs';

const TAG = 86400;
const jetzt = () => Math.floor(Date.now() / 1000);
const GUT = { unterschrieben: true };
/** Ein Vorgang mit einem einzigen Schritt: Die Stelle gibt dem Inhaber einen Nachweis. */
const AUSGABE = { type: 'pruefung.example:ausgabe', version: 1, title: 'Ausgabe', category: 'test', roles: { stelle: { title: 'Stelle' }, inhaber: { title: 'Inhaber' } }, opener: 'stelle', host: 'inhaber', states: { fertig: { title: 'Ausgegeben', final: true } } };
const ausgabe = (art) => ({ ...AUSGABE, type: `${AUSGABE.type}-${art}`, actions: { open: { title: 'Ausgeben', to: 'fertig', issues: { kind: art, title: 'Ausweis', subject: 'inhaber' } } } });
export const bietetAn = (u, id, version = 1) => u.ziel.profil.capabilities.some((f) => f.id === id && f.versions.includes(version));

/** Ein Antrag auf ein Visum: Aufnahme, Wiederholung, Regeln, Fremde, Abgleich, Rückzug */
export async function pruefeVisum(u) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  const f = u.staaten.get('fremd');
  const an = u.ziel.id;
  const fall = fallFuer(u);
  b.gruppe('Visumsantrag: Aufnahme und Wiederholung');
  if (!bietetAn(u, 'visa.application')) return b.lasseAus([['visum', 'Vorgangsart visa.application', '05; 12']], 'Der Staat nennt die Vorgangsart nicht.');
  u.visastelle = behoerdeDort(u, 'visa.application');
  if (!u.visastelle) return b.lasseAus([['visum', 'Vorgangsart visa.application', '05; 12']], `Die Behörde ${u.optionen.behoerde} war nicht nachzuschlagen, siehe Teilnehmer.`);
  const antrag = (staat = a, zusatz = {}) => visumsantrag(u, staat, zusatz);

  const jws = antrag();
  const v = vorgangVon(jws);
  const umschlag = a.nachricht(an, 'case.step', { step: jws });
  const erster = await fall('visum.antrag', `Ein Antrag bei ${u.visastelle.name} wird aufgenommen und ergibt Eintrag 1 im Zustand submitted`, '05, Abschnitte 5 und 6', null, async () => {
    const x = await u.schickeJws(umschlag);
    x.schritt = jws;
    if (x.ergebnis?.entry) {
      x.eintrag = zerlege(x.ergebnis.entry).inhalt;
      try {
        a.uebernimmEintrag(x.ergebnis.entry);
      } catch (e) {
        x.eintragsfehler = e.message;
      }
    }
    return x;
  }, { dann: (p, x) => pruefeEintrag(p, x, { seq: 1, status: 'submitted' }) });
  if (!erster) return b.lasseAus([['visum.weiter', 'Weitere Prüfungen am Visumsantrag', '05']], 'Schon der erste Antrag wurde nicht aufgenommen. Mit --behoerde nennst du eine Visastelle.');
  await b.pruefe('visum.umschlag-gleichzeitig', '20 gleichzeitige Wiederholungen des Antrags ergeben dieselbe Quittung', '04, Abschnitt 4', async (p) => {
    const alle = await Promise.all(Array.from({ length: 20 }, () => u.schickeJws(umschlag)));
    pruefeGleichzeitige(u, p, alle, erster);
  });
  const dasselbe = (p, x) => p.wahr(x.ergebnis.entry === erster.ergebnis.entry, 'Der Server nennt nicht den vorhandenen Eintrag.');
  await fall('visum.schritt-doppelt', 'Derselbe Schritt in einem neuen Umschlag ergibt den vorhandenen Eintrag', '05, Abschnitt 6, Nr. 5', null, () => u.sende(a, 'case.step', { step: jws }), { dann: dasselbe });
  const inhalt = zerlege(jws).inhalt;
  await fall('visum.neu-unterschrieben', 'Derselbe Schritt mit anderer time und neuer Unterschrift ergibt ebenfalls den vorhandenen Eintrag', '05, Abschnitt 6, Schon bekannte Schritte', null, () => u.sende(a, 'case.step', { step: a.unterschreibe('step', { ...inhalt, time: schreibZeit(jetzt() - 60) }) }), { dann: dasselbe });
  await b.pruefe('visum.schritt-anders', 'Dieselbe Schrittkennung mit anderem Inhalt ergibt conflict', '05, Abschnitt 6, Nr. 5', (p) => erwarteAlle(u, p, [
    ['andere Daten', { data: { ...inhalt.data, purpose: 'Etwas anderes' } }], ['zusätzliches Feld', { related: uuid() }], ['andere Aktion', { action: 'withdraw', base: kopf(a, v) }],
  ].map(([was, zusatz]) => [was, () => u.sende(a, 'case.step', { step: a.unterschreibe('step', { ...inhalt, ...zusatz }) })]), 'conflict', GUT));
  await b.pruefe('visum.schritt-gleichzeitig', '10 gleichzeitige Zustellungen desselben Schritts in verschiedenen Umschlägen ergeben genau einen Eintrag', '04, Abschnitt 4; 05, Abschnitt 6, Nr. 5', async (p) => {
    const s = antrag();
    const alle = await Promise.all(Array.from({ length: 10 }, () => u.sende(a, 'case.step', { step: s })));
    const gut = alle.filter((x) => x.code === null);
    const endgueltig = alle.filter((x) => x.code !== null && x.fehler?.temporary !== true);
    p.wahr(gut.length > 0 && endgueltig.length === 0, `${gut.length} angenommen, ${endgueltig.length} endgültig abgelehnt (${endgueltig[0]?.code ?? endgueltig[0]?.roh?.fehler ?? ''}).`);
    p.gleich(new Set(gut.map((x) => x.ergebnis.entry)).size, 1, 'Zahl der verschiedenen Einträge');
    const stand = await gleicheAb(u, a, vorgangVon(s));
    p.gleich(stand.ergebnis?.entries?.length, 1, 'Einträge im Protokoll');
  });
  await fall('visum.zweites-open', 'Ein zweites open zu derselben Vorgangskennung ergibt conflict', '05, Abschnitt 6, Nr. 11', 'conflict', () => u.sende(a, 'case.step', { step: antrag(a, { vorgang: v }) }));

  b.gruppe('Visumsantrag: Regeln der Auswertung');
  const versuche = (id, titel, regel, code, liste, o = {}) => b.pruefe(id, titel, regel, (p) => erwarteAlle(u, p, liste.map(([was, s]) => [was, () => u.sende(a, 'case.step', { step: typeof s === 'function' ? s() : s })]), code, { ...GUT, ...o }));
  await versuche('visum.rolle', 'Aktionen einer fremden Rolle ergeben not_allowed', '05, Abschnitt 5, Punkte 3 und 4', 'not_allowed', [
    ['Antragsteller erteilt sich das Visum', () => schritt(a, v, 'grant', { rolle: 'applicant', daten: { validFrom: '2099-01-01', validUntil: '2099-01-31' } })],
    ['Antragsteller tritt als Visastelle auf', () => schritt(a, v, 'refuse', { rolle: 'authority', daten: { reason: 'x' } })],
    ['party ist nicht beteiligt', () => schritt(a, v, 'withdraw', { rolle: 'applicant', fuer: a.person2 })],
  ]);
  await versuche('visum.zustand', 'Unbekannte Aktionen und solche, die im jetzigen Zustand nicht gehen, ergeben invalid_transition', '05, Abschnitt 5, Punkte 1 und 6', 'invalid_transition', [
    ['Antwort ohne Rückfrage', () => schritt(a, v, 'answer', { rolle: 'applicant', daten: { answer: 'x' } })], ['unbekannte Aktion', () => schritt(a, v, 'explode', { rolle: 'applicant' })], ['Name aus der Programmiersprache', () => schritt(a, v, 'constructor', { rolle: 'applicant' })],
  ]);
  const daten = (zusatz) => ({ daten: { purpose: 'Prüfung', arrival: '2099-02-01', ...zusatz } });
  await versuche('visum.felder', 'Fehlende oder falsche Felder ergeben invalid_data', '05, Abschnitt 5, Punkt 7', 'invalid_data', [
    ['ohne arrival', () => antrag(a, daten({ arrival: undefined }))], ['arrival ist null', () => antrag(a, daten({ arrival: null }))], ['Zweck leer', () => antrag(a, daten({ purpose: '' }))], ['Tag gibt es nicht', () => antrag(a, daten({ arrival: '2099-02-30' }))],
    ['Zweck zu lang', () => antrag(a, daten({ purpose: 'ä'.repeat(201) }))], ['falsche Prüfsumme einer Datei', () => antrag(a, daten({ documents: [datei('a.txt', 'a', { digest: '0'.repeat(64) })] }))],
  ]);
  await b.pruefe('visum.feldname', 'invalid_data nennt das Feld in details.field', '04, Abschnitt 2; 05, Abschnitt 5', async (p) => {
    const x = await u.sende(a, 'case.step', { step: antrag(a, daten({ arrival: undefined })) });
    p.gleich(x.fehler?.details?.field, 'arrival', 'details.field');
  }, { soll: true });
  await fall('visum.unbekanntes-feld', 'Felder, die nicht in der Beschreibung stehen, stören nicht', '05, Abschnitt 5; 01, Abschnitt 6', null, () => schickeSchritt(u, a, antrag(a, daten({ hobby: 'Segeln' }))), { dann: (p, x) => pruefeEintrag(p, x, { seq: 1, status: 'submitted' }) });
  const amt = u.visastelle;
  const person = a.beteiligter(a.person);
  await versuche('visum.beteiligte', 'Falsche Beteiligte ergeben invalid_data', '05, Abschnitt 5, Punkt 2', 'invalid_data', [
    ['unbekannte Rolle', { applicant: [person], authority: [amt], guest: [a.beteiligter(a.person2)] }], ['zwei Antragsteller', { applicant: [person, a.beteiligter(a.person2)], authority: [amt] }],
    ['Antragsteller fehlt', { authority: [amt] }], ['Behörde fehlt', { applicant: [person] }], ['Behörde als Antragsteller', { applicant: [a.beteiligter(a.amt)], authority: [amt] }], ['state passt nicht zu id', { applicant: [{ ...person, state: an }], authority: [amt] }],
  ].map(([was, parties]) => [was, () => antrag(a, { parties, ...(parties.applicant?.[0].kind === 'institution' ? { fuer: a.amt } : {}) })]));
  await versuche('visum.empfaenger', 'Eine Behörde, die es nicht gibt, ergibt unknown_recipient', '05, Abschnitt 6, Nr. 16', 'unknown_recipient', [['unbekannte Behörde', () => antrag(a, { parties: { applicant: [person], authority: [{ ...amt, id: `${an}.gibtesnicht234567` }] } })]]);
  await versuche('visum.protokollfuehrer', 'Ein Antrag, dessen Protokoll ein anderer Staat führt, ergibt invalid_request', '05, Abschnitt 6, Nr. 14', 'invalid_request', [['Visastelle beim Prüfstaat', () => antrag(a, { parties: { applicant: [person], authority: [a.beteiligter(a.amt)] } })]]);
  await versuche('visum.vorgangsart', 'Unbekannte Vorgangsarten und Versionen ergeben unsupported, auch mit mitgeschickter Beschreibung', '05, Abschnitte 6, Nr. 10, und 13', 'unsupported', [
    ['unbekannter Name', () => antrag(a, { typ: 'visum.antrag' })], ['Version 99', () => antrag(a, { version: 99 })],
    ['Name des Standards mit eigener Beschreibung', () => antrag(a, { typ: 'pruefung.verfahren', definition: { ...u.spez.arten.get('visa.application@1'), type: 'pruefung.verfahren' } })],
  ]);

  await fall('visum.fremde-beschreibung', 'Eine mitgeschickte Beschreibung zu einer Vorgangsart des Standards wird ignoriert', '05, Abschnitt 13', null, () => {
    const definition = structuredClone(u.spez.arten.get('visa.application@1'));
    definition.actions.open.to = 'granted';
    return schickeSchritt(u, a, antrag(a, { definition }));
  }, { dann: (p, x) => pruefeEintrag(p, x, { seq: 1, status: 'submitted' }) });

  b.gruppe('Visumsantrag: Unterschriften und Zeit');
  await b.pruefe('visum.unterzeichner', 'Nur der Absender der Nachricht darf den Schritt unterschrieben haben', '05, Abschnitt 6, Nr. 1 bis 3', async (p) => {
    await erwarteAlle(u, p, [['Schritt eines anderen Staates', () => u.sende(a, 'case.step', { step: antrag(f) })], ['veränderter Inhalt', () => u.sende(a, 'case.step', { step: `${antrag().slice(0, -86)}${'A'.repeat(86)}` })]], 'invalid_signature', GUT);
    await erwarteAlle(u, p, [['author ist ein anderer Staat', () => u.sende(a, 'case.step', { step: a.unterschreibe('step', { ...zerlege(antrag()).inhalt, author: f.id }) })]], 'invalid_data', GUT);
  });
  await versuche('visum.schluessel', 'Ein Schlüssel, der nicht galt, ergibt unknown_key', '05, Abschnitt 6, Nr. 2; 02, Abschnitt 5', 'unknown_key', [
    ['unbekannter Schlüssel', () => unterschreibe('mulink-step+jws', zerlege(antrag()).inhalt, `${a.id}#k9`, schluesselpaar())], ['nach dem Widerruf', () => antrag(a, { kid: 'verloren' })],
  ]);
  await versuche('visum.vor-widerruf', 'Ein neuer Schritt mit einem widerrufenen Schlüssel ergibt unknown_key, auch wenn er von vor dem Widerruf stammt', '05, Abschnitt 6, Nr. 2; 02, Abschnitt 5, Schritte', 'unknown_key', [['vor dem Widerruf', () => antrag(a, { kid: 'verloren', zeit: jetzt() - 1.5 * TAG })]]);
  await fall('visum.vor-ausmusterung', 'Ein Schritt von vor der Ausmusterung seines Schlüssels bleibt gültig', '05, Abschnitt 6, Nr. 2; 02, Abschnitt 5', null, () => schickeSchritt(u, a, antrag(a, { kid: 'alt', zeit: jetzt() - 1.5 * TAG })), { dann: (p, x) => pruefeEintrag(p, x, { seq: 1, status: 'submitted' }) });
  await versuche('visum.handelnder', 'Ein Handelnder aus einem anderen Staat ergibt invalid_data', '07, Abschnitt 3', 'invalid_data', [['Figur des Fremdstaats', () => antrag(a, { actor: f.handelnder(f.person) })]]);
  await versuche('visum.vorgangsart-wechsel', 'Nennt ein Schritt eine andere Vorgangsart als der Vorgang, ist die Antwort conflict', '05, Abschnitt 6, Nr. 9', 'conflict', [
    ['anderer Name', () => schritt(a, v, 'withdraw', { rolle: 'applicant', typ: 'treaty' })], ['andere Version', () => schritt(a, v, 'withdraw', { rolle: 'applicant', version: 2 })],
  ]);
  await versuche('visum.zukunft', 'Ein Schritt aus der Zukunft ergibt invalid_request', '05, Abschnitt 6, Nr. 7', 'invalid_request', [['15 Minuten', () => antrag(a, { zeit: jetzt() + 900 })]]);
  await versuche('visum.aufbau', 'Ein Schritt ohne Pflichtangaben ergibt invalid_data', '05, Abschnitte 3 und 6, Nr. 3', 'invalid_data', ['title', 'parties', 'actor', 'data', 'role'].map((feld) => [`ohne ${feld}`, () => a.unterschreibe('step', { ...zerlege(antrag()).inhalt, [feld]: undefined })]));

  b.gruppe('Fremde erfahren nichts');
  const fremderSchritt = (vorgang, zusatz = {}) => f.schritt({ vorgang, typ: 'visa.application', aktion: 'withdraw', rolle: 'applicant', fuer: f.person, basis: kopf(a, v), ...zusatz });
  await b.pruefe('fremde.schritt', 'Ein Schritt zu einem fremden Vorgang ergibt not_found, genau wie zu einem unbekannten', '05, Abschnitt 6, Nr. 4 und 8; 11, Abschnitt 2', async (p) => {
    const bekannt = await u.sende(f, 'case.step', { step: fremderSchritt(v) });
    u.erwarte(p, bekannt, 'not_found', { ...GUT, was: 'fremder Vorgang' });
    const unbekannt = await u.sende(f, 'case.step', { step: fremderSchritt(uuid()) });
    u.erwarte(p, unbekannt, 'not_found', { ...GUT, was: 'unbekannter Vorgang' });
    p.wahr(gleich(bekannt.fehler, unbekannt.fehler), `Die Antworten unterscheiden sich: ${JSON.stringify(bekannt.fehler)} und ${JSON.stringify(unbekannt.fehler)}.`);
    p.wahr(gleich(bekannt.ergebnis, unbekannt.ergebnis), 'result unterscheidet sich.');
    u.erwarte(p, await u.sende(f, 'case.step', { step: fremderSchritt(v, { aktion: 'explode' }) }), 'not_found', { ...GUT, was: 'fremder Vorgang mit unbekannter Aktion' });
  });
  await b.pruefe('fremde.abgleich', 'case.sync verrät Fremden nicht, dass es den Vorgang gibt', '05, Abschnitt 8, Punkt 1', async (p) => {
    const [bekannt, unbekannt] = [await u.sende(f, 'case.sync', { case: v, after: 0 }), await u.sende(f, 'case.sync', { case: uuid(), after: 0 })];
    for (const [was, x] of [['fremder Vorgang', bekannt], ['unbekannter Vorgang', unbekannt]]) {
      u.erwarte(p, x, null, { ...GUT, was });
      p.wahr(gleich(x.ergebnis, { known: false, entries: [] }), `${was}: Das Ergebnis ist ${JSON.stringify(x.ergebnis).slice(0, 200)}.`);
    }
  });
  await fall('fremde.liste', 'case.list nennt nur Vorgänge, an denen der Fragende beteiligt ist', '04, Abschnitt 9, case.list', null, () => u.sende(f, 'case.list', {}), {
    dann: (p, x) => p.wahr(!x.ergebnis.cases.some((c) => a.vorgaenge.has(c.case) && !a.istBeteiligt(a.vorgaenge.get(c.case), f.id)), 'Die Liste enthält Vorgänge des anderen Prüfstaats.'),
  });
  const meiner = schritt(a, v, 'withdraw', { rolle: 'applicant' });
  await fall('fremde.rueckzug', 'Der Rückzug eines anderen Staates sperrt fremde Schritte nicht', '05, Abschnitt 9', null, () => u.sende(f, 'case.sync', { case: v, after: 0, withdraw: schrittkennung(meiner) }), {
    dann: (p, x) => p.wahr(gleich(x.ergebnis, { known: false, entries: [], withdrawn: true }), `Das Ergebnis ist ${JSON.stringify(x.ergebnis).slice(0, 200)}.`),
  });

  b.gruppe('Abgleich, veralteter Stand und Rückzug');
  const alterKopf = kopf(a, v);
  await fall('visum.zurueckziehen', 'Der Antragsteller zieht den Antrag zurück: Eintrag 2 im Zustand withdrawn', '05, Abschnitte 5 und 9; 12', null, () => schickeSchritt(u, a, meiner), { dann: (p, x) => pruefeEintrag(p, x, { seq: 2, status: 'withdrawn' }) });
  await b.pruefe('visum.veraltet', 'Ein Schritt auf altem Stand ergibt conflict mit den fehlenden Einträgen und dem Kopf', '05, Abschnitt 6, Nr. 19', async (p) => {
    const x = await u.sende(a, 'case.step', { step: schritt(a, v, 'withdraw', { rolle: 'applicant', basis: alterKopf }) });
    u.erwarte(p, x, 'conflict', GUT);
    const soll = { entries: [a.vorgaenge.get(v).eintraege[1]?.jws], head: kopf(a, v) };
    p.wahr(gleich(x.ergebnis, soll), `result enthält nicht genau Eintrag 2 und den Kopf: ${JSON.stringify(x.ergebnis).slice(0, 200)}`);
  });
  await b.pruefe('visum.falscher-bezug', 'Ein Bezug mit anderer Prüfsumme ergibt conflict, und die Einträge beginnen schon mit dieser Nummer', '05, Abschnitt 6, Veralteter Stand', async (p) => {
    const alle = a.vorgaenge.get(v).eintraege.map((e) => e.jws);
    for (const seq of [1, 2]) {
      const x = await u.sende(a, 'case.step', { step: schritt(a, v, 'withdraw', { rolle: 'applicant', basis: { seq, digest: '0'.repeat(64) } }) });
      u.erwarte(p, x, 'conflict', { ...GUT, was: `Bezug auf Nummer ${seq}` });
      p.wahr(gleich(x.ergebnis, { entries: alle.slice(seq - 1), head: kopf(a, v) }), `Bezug auf Nummer ${seq}: result enthält nicht genau die Einträge ab ${seq} und den Kopf: ${JSON.stringify(x.ergebnis).slice(0, 200)}`);
    }
  });
  await versuche('visum.abgeschlossen', 'Nach dem Ende geht nichts mehr', '05, Abschnitt 5, Punkt 6', 'invalid_transition', [['noch einmal zurückziehen', () => schritt(a, v, 'withdraw', { rolle: 'applicant' })]]);
  await b.pruefe('abgleich.vollstaendig', 'case.sync liefert die Einträge nach after in der richtigen Reihenfolge und den Kopf', '05, Abschnitt 8, Punkt 2', async (p) => {
    const eigene = a.vorgaenge.get(v).eintraege.map((e) => e.jws);
    for (const nach of [0, 1, 2]) {
      const x = await u.sende(a, 'case.sync', { case: v, after: nach });
      u.erwarte(p, x, null, GUT);
      p.wahr(gleich(x.ergebnis, { known: true, entries: eigene.slice(nach), head: kopf(a, v) }), `after ${nach}: Das Ergebnis ist ein anderes: ${JSON.stringify(x.ergebnis).slice(0, 200)}`);
    }
  });
  await b.pruefe('abgleich.form', 'case.sync mit falschen Angaben ergibt invalid_data', '04, Abschnitt 9, case.sync', (p) => erwarteAlle(u, p, [
    ['ohne case', { case: undefined }], ['case ist keine UUID', { case: '17' }], ['ohne after', { after: undefined }], ['after ist negativ', { after: -1 }], ['after ist ein Text', { after: '0' }], ['withdraw ist keine UUID', { withdraw: '17' }],
  ].map(([was, zusatz]) => [was, () => u.sende(a, 'case.sync', { case: v, after: 0, ...zusatz })]), 'invalid_data', GUT));
  await b.pruefe('abgleich.liste', 'case.list nennt alle gemeinsamen Vorgänge, sortiert, mit Nummer, Prüfsumme und Protokollführer', '04, Abschnitt 9, case.list; 05, Abschnitt 8', async (p) => {
    const x = await u.sende(a, 'case.list', {});
    u.erwarte(p, x, null, GUT);
    const { cases } = x.ergebnis;
    p.wahr(cases.every((c, n) => n === 0 || cases[n - 1].case < c.case), 'Die Liste ist nicht nach Kennung sortiert.');
    for (const [id, w] of a.vorgaenge) {
      const c = cases.find((e) => e.case === id);
      p.wahr(c !== undefined, `Der Vorgang ${id} fehlt.`);
      p.wahr(gleich(c, { case: id, seq: w.stand.kopf.seq, digest: w.stand.kopf.digest, host: w.host }), `Zum Vorgang ${id} steht dort ${JSON.stringify(c)}.`);
    }
    const nach = await u.sende(a, 'case.list', { after: cases[0].case });
    p.wahr(!nach.ergebnis?.cases.some((c) => c.case <= cases[0].case), 'after wirkt nicht.');
  });

  const s = antrag();
  const w = vorgangVon(s);
  await b.pruefe('rueckzug.nie-angekommen', 'Ein Rückzug sperrt einen Schritt, der nie ankam, auch bei unbekanntem Vorgang', '05, Abschnitt 9', async (p) => {
    for (const was of ['zum ersten Mal', 'wiederholt']) {
      const x = await u.sende(a, 'case.sync', { case: w, after: 0, withdraw: schrittkennung(s) });
      u.erwarte(p, x, null, { ...GUT, was });
      p.wahr(gleich(x.ergebnis, { known: false, entries: [], withdrawn: true }), `${was}: Das Ergebnis ist ${JSON.stringify(x.ergebnis).slice(0, 200)}.`);
    }
    u.erwarte(p, await u.sende(a, 'case.step', { step: s }), 'withdrawn', { ...GUT, was: 'der Schritt danach' });
  });
  await fall('rueckzug.zu-spaet', 'Ein aufgenommener Schritt lässt sich nicht zurückziehen', '05, Abschnitt 9', null, () => u.sende(a, 'case.sync', { case: v, after: 0, withdraw: schrittkennung(meiner) }), {
    dann: (p, x) => {
      p.gleich(x.ergebnis.withdrawn, false, 'withdrawn');
      p.gleich(x.ergebnis.entries.length, 2, 'Zahl der Einträge');
    },
  });
  return true;
}

const beteiligteDesVerfahrens = (u) => {
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  return { antragsteller: [a.beteiligter(a.person)], amt: [staatDort(u)], zeuge: [f.beteiligter(f.person)] };
};

/** Erster Schritt des Prüfverfahrens. Das Protokoll führt der geprüfte Staat, beide Prüfstaaten sind beteiligt. */
function eroeffnungDesVerfahrens(u, zusatz = {}) {
  const a = u.staaten.get('pruefstaat');
  return a.schritt({ vorgang: uuid(), typ: PROBE.type, aktion: 'open', rolle: 'antragsteller', fuer: a.person, title: 'Prüfverfahren', parties: beteiligteDesVerfahrens(u), daten: { betreff: 'Prüfung', text: 'Erste Fassung' }, definition: PROBE, ...zusatz });
}

/** Diese endgültigen Ablehnungen eines Eintrags halten den Vorgang beim Protokollführer an (05, Abschnitt 10). */
const HAELT_AN = ['conflict', 'invalid_transition', 'invalid_data', 'invalid_request', 'invalid_signature', 'unknown_key', 'not_allowed'];

/** Eröffnet je Kürzel einen Vorgang, dessen zweiten Eintrag der Fremdstaat damit ablehnt. Die Zustellung läuft im Hintergrund, `pruefeAnhalten` wertet am Ende aus. */
export async function bereiteAnhaltenVor(u) {
  if (!bietetAn(u, 'cases.generic')) return;
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  u.ablehnungen = [...HAELT_AN, 'too_large'].map((code) => ({ code, schritt: eroeffnungDesVerfahrens(u), abgelehnt: false }));
  u.abfangen.push((e) => {
    const eintrag = e.staat === f && e.nachricht?.type === 'case.entry' ? zerlege(e.nachricht.body.entry).inhalt : null;
    const x = eintrag?.seq === 2 && u.ablehnungen.find((y) => vorgangVon(y.schritt) === eintrag.case);
    if (!x) return null;
    x.abgelehnt = true;
    return { status: KUERZEL[x.code][0], koerper: { receipt: f.quittung(e.nachricht, zerlege(e.jws), 'rejected', {}, { code: x.code, message: 'Absichtliche Ablehnung des Prüfprogramms.', temporary: false }) } };
  });
  for (const x of u.ablehnungen) {
    x.antworten = [await schickeSchritt(u, a, x.schritt)];
    if (x.antworten[0].code === null) x.antworten.push(await handle(u, a, vorgangVon(x.schritt), 'bemerken', { rolle: 'antragsteller', daten: { bemerkung: `Diesen Eintrag lehnt der Fremdstaat mit ${x.code} ab` } }));
  }
}

/** Lehnt ein Beteiligter einen Eintrag mit Unterschrift ab, hält der Protokollführer den Vorgang an. Braucht eine freie Leitung zum Fremdstaat. */
export async function pruefeAnhalten(u, frist) {
  if (!u.ablehnungen) return;
  const a = u.staaten.get('pruefstaat');
  const ende = Date.now() + frist;
  await u.bericht.pruefe('anhalten.ablehnung', `Lehnt ein Beteiligter einen Eintrag mit ${HAELT_AN.slice(0, -1).join(', ')} oder ${HAELT_AN.at(-1)} ab, hält der Protokollführer den Vorgang an und gleicht weiter ab`, '05, Abschnitt 10', async (p) => {
    const falsch = await Promise.all(u.ablehnungen.filter((x) => x.code !== 'too_large').map(async (fall) => {
      const { code, antworten } = fall;
      const v = vorgangVon(fall.schritt);
      try {
        for (const x of antworten) u.erwarte(p, x, null, { ...GUT, was: 'Vorbereitung' });
        while (!fall.abgelehnt && Date.now() < ende) await schlafe(200);
        p.wahr(fall.abgelehnt, `In ${frist / 1000} Sekunden kam der Eintrag nicht beim Fremdstaat an.`);
        // Dieser Schritt ist ungültig und ändert nichts. Angehalten (Nr. 18) kommt vor der Auswertung (Nr. 20).
        const probe = () => u.sende(a, 'case.step', { step: schritt(a, v, 'bemerken', { rolle: 'antragsteller', daten: {} }) });
        let x = await probe();
        for (let n = 0; n < 10 && x.code !== 'conflict'; n++) {
          await schlafe(500);
          x = await probe();
        }
        u.erwarte(p, x, 'conflict', { ...GUT, was: 'nächster Schritt' });
        p.gleich((await u.sende(a, 'case.sync', { case: v, after: 0 })).ergebnis?.head?.seq, 2, 'Kopf nach case.sync');
        return null;
      } catch (e) {
        return `Ablehnung mit ${code}: ${e.message}`;
      }
    }));
    p.leer(falsch.filter((x) => x !== null), 'Nicht richtig angehalten');
  });
  await u.bericht.pruefe('anhalten.zu-gross', 'Lehnt ein Beteiligter einen Eintrag mit too_large ab, hält der Protokollführer den Vorgang nicht an', '05, Abschnitt 10', async (p) => {
    const fall = u.ablehnungen.find((x) => x.code === 'too_large');
    for (const x of fall.antworten) u.erwarte(p, x, null, { ...GUT, was: 'Vorbereitung' });
    while (!fall.abgelehnt && Date.now() < ende) await schlafe(200);
    p.wahr(fall.abgelehnt, `In ${frist / 1000} Sekunden kam der Eintrag nicht beim Fremdstaat an.`);
    // Der Server braucht einen Augenblick, um die Quittung zu verarbeiten.
    await schlafe(1500);
    const s = schritt(a, vorgangVon(fall.schritt), 'bemerken', { rolle: 'antragsteller', daten: { bemerkung: 'Es geht weiter' } });
    u.erwarte(p, await schickeSchritt(u, a, s), null, { ...GUT, was: 'nächster Schritt' });
  });
}

/**
 * Der Prüfstaat lehnt zwei Einträge mit unknown_key ab, den einen mit unterschriebener Quittung, den anderen einfach.
 * pruefeUnbekanntenSchluessel sieht am Ende nach, welcher noch einmal kam.
 */
export async function bereiteUnbekanntenSchluesselVor(u) {
  if (!bietetAn(u, 'cases.generic')) return;
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  u.unbekannterSchluessel = ['quittung', 'einfach'].map((art) => ({ art, schritt: eroeffnungDesVerfahrens(u), erste: null }));
  // Vor allen anderen: Der absichtliche Status 500 aus pruefeVerbinden soll einen anderen Eintrag treffen.
  u.abfangen.unshift((e) => {
    const eintrag = e.staat === a && e.nachricht?.type === 'case.entry' ? zerlege(e.nachricht.body.entry).inhalt : null;
    const x = eintrag?.seq === 2 && u.unbekannterSchluessel.find((y) => vorgangVon(y.schritt) === eintrag.case);
    if (!x || (x.erste && x.art === 'einfach')) return null;
    x.erste ??= e;
    const error = { code: 'unknown_key', message: 'Absichtliche Ablehnung des Prüfprogramms.', temporary: false };
    return { status: 401, koepfe: { 'WWW-Authenticate': 'MuLink' }, koerper: x.art === 'einfach' ? { error } : { receipt: a.quittung(e.nachricht, zerlege(e.jws), 'rejected', {}, error) } };
  });
  for (const x of u.unbekannterSchluessel) {
    const v = vorgangVon(x.schritt);
    x.antworten = [await schickeSchritt(u, a, x.schritt)];
    if (x.antworten[0].code !== null) continue;
    // Der Fremdstaat verfasst den zweiten Schritt. Deshalb schickt der Server den Eintrag an den Prüfstaat.
    const s = f.schritt({ vorgang: v, typ: PROBE.type, aktion: 'bemerken', rolle: 'zeuge', fuer: f.person, daten: { bemerkung: 'Diesen Eintrag lehnt der Prüfstaat mit unknown_key ab' }, basis: kopf(a, v) });
    const antwort = await u.sende(f, 'case.step', { step: s });
    x.antworten.push(antwort);
    if (antwort.code !== null) continue;
    try {
      a.uebernimmEintrag(antwort.ergebnis.entry);
    } catch (e) {
      antwort.eintragsfehler = `${e.code ?? 'Fehler'}: ${e.message}`;
    }
  }
}

/** Steht unknown_key in einer Quittung, ist die Zustellung zu Ende. Nur eine einfache Antwort kann an einem alten Profil liegen (04, Abschnitt 7). */
export async function pruefeUnbekanntenSchluessel(u, frist) {
  if (!u.unbekannterSchluessel) return;
  const a = u.staaten.get('pruefstaat');
  const [quittung, einfach] = u.unbekannterSchluessel;
  const regel = '04, Abschnitt 7, unknown_key';
  /** Wartet bis zur Zeit `bis` nach der ersten Zustellung auf eine zweite. */
  const zweite = async (p, x, bis) => {
    for (const antwort of x.antworten) {
      u.erwarte(p, antwort, null, { ...GUT, was: 'Vorbereitung' });
      p.wahr(antwort.eintragsfehler === undefined, `Beim Nachrechnen fällt der Eintrag durch: ${antwort.eintragsfehler}`);
    }
    if (!x.erste) p.auslassen('Der Server hat den Eintrag nicht an den Prüfstaat geschickt.');
    return u.warteAufNachricht(a, 'case.entry', Math.max(0, x.erste.zeit + bis - Date.now()), (e) => e !== x.erste && e.nachricht.id === x.erste.nachricht.id);
  };
  await u.bericht.pruefe('zustellung.unknown-key-einfach', 'Nach einer einfachen Antwort mit unknown_key versucht es der Server noch einmal', regel, async (p) => {
    const e = await zweite(p, einfach, frist);
    p.wahr(e !== null, `In ${frist / 1000} Sekunden kam keine Wiederholung.`);
    p.hinweis(`Die Wiederholung kam nach ${Math.round((e.zeit - einfach.erste.zeit) / 1000)} Sekunden.`);
  }, { soll: true });
  await u.bericht.pruefe('zustellung.unknown-key-quittung', 'Steht unknown_key in einer unterschriebenen Quittung, kommt dieselbe Nachricht nicht noch einmal', regel, async (p) => {
    const e = await zweite(p, quittung, u.nachfrist * 1000);
    p.wahr(e === null, `Sie kam nach ${Math.round((e?.zeit - quittung.erste.zeit) / 1000)} Sekunden noch einmal.`);
    p.hinweis(`Beobachtet ab der Ablehnung: ${Math.round((Date.now() - quittung.erste.zeit) / 1000)} Sekunden.`);
  });
}

/** Eigene Vorgangsart über cases.generic: die ganze Auswertung */
export async function pruefeEigeneVorgangsart(u) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  const f = u.staaten.get('fremd');
  const amt = staatDort(u);
  const beide = beteiligteDesVerfahrens(u);
  const oeffne = (zusatz) => eroeffnungDesVerfahrens(u, zusatz);
  b.gruppe('Eigene Vorgangsarten');
  if (!bietetAn(u, 'cases.generic')) {
    await b.pruefe('eigene.nicht-angeboten', 'Ohne cases.generic ergibt eine fremde Vorgangsart unsupported', '05, Abschnitt 13', async (p) => u.erwarte(p, await u.sende(a, 'case.step', { step: oeffne() }), 'unsupported', GUT));
    return b.lasseAus([['eigene', 'Auswertung eigener Vorgangsarten', '05, Abschnitt 13']], 'Der Staat nennt cases.generic nicht.');
  }
  const eins = oeffne({ daten: { betreff: 'Prüfung', text: 'Erste Fassung', anlagen: [datei('anlage.txt', 'Anlage')] } });
  const v = vorgangVon(eins);
  const offen = await b.pruefe('eigene.eroeffnen', 'Ein Vorgang mit mitgebrachter Beschreibung und zwei fremden Staaten wird aufgenommen', '05, Abschnitte 6 und 13', async (p) => {
    const x = await schickeSchritt(u, a, eins);
    u.erwarte(p, x, null, GUT);
    pruefeEintrag(p, x, { seq: 1, status: 'offen' });
    return true;
  });
  await b.pruefe('eigene.unbekannte-schluessel', 'Unbekannte Schlüssel in der Beschreibung werden ignoriert, null gilt als nicht vorhanden', '05, Abschnitt 2.6', async (p) => {
    const d = structuredClone(PROBE);
    Object.assign(d, { neu: { x: 1 }, subject: null });
    d.states.offen.tone = null;
    d.actions.bemerken.neu = true;
    d.actions.bemerken.style = null;
    d.actions.open.fields[0].neu = 'x';
    const x = await schickeSchritt(u, a, oeffne({ definition: d }));
    u.erwarte(p, x, null, GUT);
    pruefeEintrag(p, x, { seq: 1, status: 'offen' });
  });
  await b.pruefe('eigene.ungueltig', `${UNGUELTIG.length} ungültige Beschreibungen ergeben invalid_data`, '05, Abschnitt 2.6', (p) => erwarteAlle(u, p, UNGUELTIG.map(([was, aendere]) => [was, () => {
    const d = structuredClone(PROBE);
    aendere(d);
    return u.sende(a, 'case.step', { step: oeffne({ definition: d }) });
  }]), 'invalid_data', GUT));
  await b.pruefe('eigene.gross', 'Eine Beschreibung bis 100000 Byte wird angenommen, eine größere ergibt too_large', '05, Abschnitte 2.6, Regel 9, und 6, Nr. 10; 01, Abschnitt 6', (p) => {
    const rest = Buffer.byteLength(JSON.stringify({ ...PROBE, neu: '' }));
    const mit = (laenge) => () => u.sende(a, 'case.step', { step: oeffne({ definition: { ...PROBE, neu: 'x'.repeat(laenge - rest) } }) });
    return erwarteAlle(u, p, [['99900 Byte', mit(99900), null], ['101000 Byte', mit(101000)]], 'too_large', GUT);
  });
  await b.pruefe('eigene.ohne-beschreibung', 'Ohne definition ergibt eine unbekannte Vorgangsart mit Namensraum unsupported', '05, Abschnitt 6, Aufbau', async (p) => u.erwarte(p, await u.sende(a, 'case.step', { step: oeffne({ definition: undefined }) }), 'unsupported', GUT));
  await b.pruefe('eigene.andere-beschreibung', 'Eine definition mit anderem Namen oder anderer Version ergibt invalid_data oder unsupported', '05, Abschnitt 6, Aufbau', (p) => erwarteAlle(u, p, [
    ['anderer Name', { type: 'pruefung.example:anderes' }], ['andere Version', { version: 2 }],
  ].map(([was, zusatz]) => [was, () => u.sende(a, 'case.step', { step: oeffne({ definition: { ...PROBE, ...zusatz } }) })]), ['invalid_data', 'unsupported'], GUT));
  const ohne = ({ address: _address, ...rest }) => rest;
  await b.pruefe('eigene.dritte', 'Ist ein beteiligter Staat nicht verbunden, ist die Antwort not_connected, auch wenn seine address fehlt', '05, Abschnitt 6, Nr. 15 vor 16', (p) => {
    const c = u.staaten.get('dritter');
    const mit = (zeuge) => () => u.sende(a, 'case.step', { step: oeffne({ parties: { ...beide, zeuge: [zeuge] } }) });
    return erwarteAlle(u, p, [['mit address', mit(c.beteiligter(c.person))], ['ohne address', mit(ohne(c.beteiligter(c.person)))]], 'not_connected', GUT);
  });
  await b.pruefe('eigene.adresse', 'Beteiligte eines dritten Staates brauchen eine address, die eine Adresse ist, sonst invalid_data. Bei Verfasser und Protokollführer darf sie fehlen', '05, Abschnitte 3 und 6, Nr. 16', (p) => {
    const mit = (parties) => () => u.sende(a, 'case.step', { step: oeffne({ parties }) });
    return erwarteAlle(u, p, [
      ['dritter Staat ohne address', mit({ ...beide, zeuge: beide.zeuge.map(ohne) }), 'invalid_data'],
      ['dritter Staat, address ist keine Adresse', mit({ ...beide, zeuge: beide.zeuge.map((x) => ({ ...x, address: 'keine Adresse' })) }), 'invalid_data'],
      ['Verfasser und Protokollführer ohne address', mit({ antragsteller: beide.antragsteller.map(ohne), amt: beide.amt.map(ohne), zeuge: beide.zeuge }), null],
    ], undefined, GUT);
  });
  if (!offen) return b.lasseAus([['eigene.weiter', 'Zustimmungen, Prüfsummen und Nachweise', '05, Abschnitt 5']], 'Der Vorgang wurde nicht eröffnet.');

  b.gruppe('Auswertung: Zustimmung, Prüfsummen, Verfall');
  u.gemeinsam = v;
  const gleicheF = () => gleicheAb(u, f, v);
  const pins = (staat) => Object.fromEntries(PROBE.actions.zustimmen.pins.map((feld) => [feld, pruefsumme(staat.vorgaenge.get(v).stand.akte[feld] ?? '')]));
  const geht = async (p, staat, aktion, status, o = {}) => {
    const seq = kopf(a, v).seq + 1;
    const x = await handle(u, staat, v, aktion, { rolle: staat === a ? 'antragsteller' : 'zeuge', ...o });
    u.erwarte(p, x, null, { ...GUT, was: aktion });
    pruefeEintrag(p, x, { seq, status });
    // Beide Prüfstaaten bekommen den neuen Eintrag sofort, ohne auf case.entry zu warten.
    for (const s of [a, f]) if (s !== staat) s.uebernimmEintrag(x.ergebnis.entry);
    return x;
  };
  const gehtNicht = async (p, staat, aktion, code, was, o = {}) => u.erwarte(p, await u.sende(staat, 'case.step', { step: schritt(staat, v, aktion, { rolle: staat === a ? 'antragsteller' : 'zeuge', ...o }) }), code, { ...GUT, was });
  const ablauf = (id, titel, regel, tu) => b.pruefe(id, titel, regel, tu);
  await ablauf('auswertung.abgleich-dritter', 'Der dritte beteiligte Staat holt den Vorgang mit case.sync', '05, Abschnitt 8', async (p) => {
    const x = await gleicheF();
    u.erwarte(p, x, null, GUT);
    p.wahr(x.eintragsfehler === undefined, x.eintragsfehler);
    p.gleich(kopf(f, v)?.digest, kopf(a, v).digest, 'Prüfsumme des Kopfes');
  });
  if (!f.vorgaenge.has(v)) return b.lasseAus([['auswertung.weiter', 'Zustimmungen, Prüfsummen und Nachweise', '05, Abschnitt 5']], 'Der zweite Prüfstaat hat den Vorgang nicht bekommen.');
  await ablauf('auswertung.alle', 'Bei when: all wechselt der Zustand erst mit der letzten Zustimmung', '05, Abschnitt 5, Punkt 10', async (p) => {
    await geht(p, a, 'zustimmen', 'offen', { pins: pins(a) });
    await gehtNicht(p, a, 'zustimmen', 'invalid_transition', 'zweite Zustimmung desselben Beteiligten', { pins: pins(a) });
    await geht(p, f, 'zustimmen', 'vereinbart', { pins: pins(f) });
  });
  await ablauf('auswertung.verfall', 'resets löscht frühere Zustimmungen, clears leert Felder der Akte', '05, Abschnitt 5, Punkte 9 und 12', async (p) => {
    await geht(p, a, 'bemerken', 'vereinbart', { daten: { bemerkung: 'Bitte ändern' } });
    const alte = pins(a);
    await geht(p, f, 'aendern', 'offen', { daten: { text: 'Zweite Fassung' } });
    await gehtNicht(p, a, 'zustimmen', 'conflict', 'Prüfsumme der alten Fassung', { pins: alte });
    // Die Bemerkung ist jetzt leer. Ihre Prüfsumme ist die der leeren Zeichenkette.
    await geht(p, a, 'zustimmen', 'offen', { pins: pins(a) });
  });
  await ablauf('auswertung.pins', 'Falsche und fehlende Prüfsummen in pins ergeben conflict', '05, Abschnitte 5, Punkt 8, und 6, Aufbau', async (p) => {
    await gehtNicht(p, f, 'zustimmen', 'conflict', 'falsche Prüfsumme', { pins: { ...pins(f), text: '0'.repeat(64) } });
    const { text: _text, ...ohne } = pins(f);
    await gehtNicht(p, f, 'zustimmen', 'conflict', 'eine Prüfsumme fehlt', { pins: ohne });
    await gehtNicht(p, f, 'zustimmen', 'conflict', 'pins fehlt', {});
  });
  await ablauf('auswertung.gleichzeitig', 'Ein Schritt mit concurrent darf sich auf einen alten Eintrag beziehen', '05, Abschnitte 5, Punkt 5, und 6, Nr. 19', (p) => geht(p, f, 'bemerken', 'offen', { daten: { bemerkung: 'Von einem alten Stand' }, basis: { seq: 1, digest: f.vorgaenge.get(v).eintraege[0].digest } }));
  await ablauf('auswertung.datei', 'Eine Datei aus einem früheren Eintrag braucht keinen Inhalt mehr', '05, Abschnitt 2.5', (p) => geht(p, a, 'aendern', 'offen', { daten: { text: 'Dritte Fassung', anlagen: [datei('anlage.txt', 'Anlage', { content: undefined })] } }));
  // Eigener Vorgang: Ein angenommener fehlerhafter Schritt soll die folgenden Prüfungen nicht stören.
  await b.pruefe('auswertung.datei-unbekannt', 'Eine Datei ohne Inhalt, die in keinem früheren Eintrag steht, ergibt invalid_data', '05, Abschnitte 2.5 und 5, Prüfung der Felder', async (p) => {
    const s = oeffne({ parties: { ...beide, zeuge: [a.beteiligter(a.person2)] } });
    u.erwarte(p, await schickeSchritt(u, a, s), null, { ...GUT, was: 'open' });
    const x = await handle(u, a, vorgangVon(s), 'aendern', { rolle: 'antragsteller', daten: { text: 'Zweite Fassung', anlagen: [datei('neu.txt', 'neu', { content: undefined })] } });
    u.erwarte(p, x, 'invalid_data', GUT);
  });
  await b.pruefe('auswertung.fremde-kennung', 'Gehört die Kennung eines Schritts schon zu einem Schritt eines anderen Verfassers, ist die Antwort conflict', '05, Abschnitt 6, Schon bekannte Schritte', async (p) => {
    const s = oeffne();
    const id = vorgangVon(s);
    u.erwarte(p, await schickeSchritt(u, a, s), null, { ...GUT, was: 'open' });
    await gleicheAb(u, f, id);
    const zweiter = zerlege(schritt(f, id, 'bemerken', { rolle: 'zeuge', daten: { bemerkung: 'Der zweite Verfasser' } })).inhalt;
    u.erwarte(p, await u.sende(f, 'case.step', { step: f.unterschreibe('step', { ...zweiter, step: schrittkennung(s) }) }), 'conflict', { ...GUT, was: 'Kennung des anderen Verfassers' });
    u.erwarte(p, await u.sende(f, 'case.step', { step: f.unterschreibe('step', zweiter) }), null, { ...GUT, was: 'derselbe Schritt mit eigener Kennung' });
  });
  await b.pruefe('auswertung.datei-schritt', 'Steht der Inhalt einer Datei nur an einer zweiten Stelle im selben Schritt, ist die Antwort invalid_data', '05, Abschnitt 2.5', async (p) => {
    const anlagen = [datei('eins.txt', 'Doppelt'), datei('zwei.txt', 'Doppelt', { content: undefined })];
    u.erwarte(p, await u.sende(a, 'case.step', { step: oeffne({ daten: { betreff: 'Prüfung', text: 'Erste Fassung', anlagen } }) }), 'invalid_data', GUT);
  });
  await ablauf('auswertung.doppelrolle', 'Wer mehrere Rollen hat, zählt bei when: all einmal', '05, Abschnitt 5, Punkt 10', async (p) => {
    const s = oeffne({ parties: { ...beide, zeuge: [a.beteiligter(a.person)] } });
    u.erwarte(p, await schickeSchritt(u, a, s), null, { ...GUT, was: 'open' });
    const id = vorgangVon(s);
    const x = await handle(u, a, id, 'zustimmen', { rolle: 'antragsteller', pins: { betreff: pruefsumme('Prüfung'), text: pruefsumme('Erste Fassung'), bemerkung: pruefsumme('') } });
    u.erwarte(p, x, null, { ...GUT, was: 'zustimmen' });
    pruefeEintrag(p, x, { seq: 2, status: 'vereinbart' });
  });

  b.gruppe('Nachweise aus Vorgängen');
  await ablauf('nachweis.vorgang', 'Ein Nachweis im Schritt muss zu Vorgang, Aussteller, Inhaber und Art passen, Gültigkeit und Angaben vergleicht niemand', '05, Abschnitt 12', async (p) => {
    await geht(p, a, 'zustimmen', 'offen', { pins: pins(a) });
    await geht(p, f, 'zustimmen', 'vereinbart', { pins: pins(f) });
    const inhaber = { id: a.person.id, name: a.person.name, address: a.person.adresse };
    const zeugnis = (zusatz = {}, von = a) => von.stelleAus({ art: 'certificate', titel: 'Zeugnis', aussteller: a.person, inhaber, angaben: { betreff: 'Prüfung' }, von: schreibDatum(jetzt()), vorgang: v, ...zusatz });
    const falsch = [
      ['credential fehlt', undefined], ['kein JWS', 'abc'], ['andere Art', zeugnis({ art: 'visa' })], ['anderer Vorgang', zeugnis({ vorgang: uuid() })], ['ohne Vorgang', zeugnis({ vorgang: undefined })], ['anderer Inhaber', zeugnis({ inhaber: { id: f.person.id, name: f.person.name } })],
      ['anderer Aussteller', zeugnis({ aussteller: a.amt })], ['von einem anderen Staat unterschrieben', zeugnis({}, f)], ['falsche Unterschrift', `${zeugnis().slice(0, -86)}${'A'.repeat(86)}`],
    ];
    for (const [was, credential] of falsch) await gehtNicht(p, a, 'ausstellen', 'invalid_data', was, { daten: { credential } });
    // Beginn und Angaben weichen vom Schritt ab. Das ist erlaubt, es gilt der Nachweis.
    await geht(p, a, 'ausstellen', 'erledigt', { daten: { beginn: '2099-01-01', credential: zeugnis({ angaben: { betreff: 'Anders als im Vorgang' } }) } });
  });
  /** Ein kurzer eigener Vorgang, in dessen drittem Schritt ein Zeugnis steht. `baue` verändert es vorher. */
  const stelleZeugnisAus = async (p, zusatz = {}, baue = (x) => x) => {
    const t = oeffne({ parties: { antragsteller: beide.antragsteller, amt: beide.amt } });
    const id = vorgangVon(t);
    u.erwarte(p, await schickeSchritt(u, a, t), null, { ...GUT, was: 'open' });
    u.erwarte(p, await handle(u, a, id, 'zustimmen', { rolle: 'antragsteller', pins: { betreff: pruefsumme('Prüfung'), text: pruefsumme('Erste Fassung'), bemerkung: pruefsumme('') } }), null, { ...GUT, was: 'zustimmen' });
    const nachweis = a.stelleAus({ art: 'certificate', titel: 'Zeugnis', aussteller: a.person, inhaber: { id: a.person.id, name: a.person.name }, angaben: { betreff: 'Prüfung' }, von: schreibDatum(jetzt()), vorgang: id, ...zusatz });
    const x = await handle(u, a, id, 'ausstellen', { rolle: 'antragsteller', daten: { credential: baue(nachweis) } });
    u.erwarte(p, x, null, { ...GUT, was: 'ausstellen' });
    pruefeEintrag(p, x, { seq: 3, status: 'erledigt' });
  };
  await b.pruefe('nachweis.schluessel-unbekannt', 'Ist nur der Schlüssel des Nachweises unbekannt, nimmt der Protokollführer den Schritt trotzdem auf', '05, Abschnitt 12, Prüfung, Nr. 6', (p) => stelleZeugnisAus(p, {}, (x) => mitUnbekanntemSchluessel(a, x)));
  await b.pruefe('nachweis.vorgang-amtlich', 'Auch eine eigene Vorgangsart lässt eine Firma keinen Ausweis ausstellen, eine Bescheinigung schon', '05, Abschnitt 12, Prüfung, Nr. 7; 07, Abschnitt 4, Amtliche Arten', (p) => {
    const { kind: _kind, ...inhaber } = empfaengerDort(u);
    const gibAus = (art, kind) => () => {
      const vorgang = uuid();
      const credential = f.stelleAus({ art, titel: 'Ausweis', aussteller: f.amt, inhaber, von: schreibDatum(jetzt()), vorgang, issuer: { state: f.id, id: f.amt.id, name: f.amt.name, kind } });
      const parties = { stelle: [f.beteiligter(f.amt)], inhaber: [{ state: u.ziel.id, ...empfaengerDort(u) }] };
      return u.sende(f, 'case.step', { step: f.schritt({ vorgang, typ: `${AUSGABE.type}-${art}`, aktion: 'open', rolle: 'stelle', fuer: f.amt, title: 'Ausgabe der Prüfung', parties, definition: ausgabe(art), daten: { credential } }) });
    };
    return erwarteAlle(u, p, [
      ['Pass von einer Firma', gibAus('passport', 'company')], ['Akkreditierung von einer Firma', gibAus('accreditation', 'company')],
      ['Bescheinigung von einer Firma', gibAus('certificate', 'company'), null], ['Pass von einer Behörde', gibAus('passport', 'institution'), null],
    ], 'invalid_data', GUT);
  });
  await b.pruefe('nachweis.fremde-nummer', 'Liegt unter der Nummer nur ein Nachweis eines anderen Ausstellers, nimmt der Protokollführer den Schritt auf', '05, Abschnitt 12; 07, Abschnitt 5, Punkt 4', async (p) => {
    if (!bietetAn(u, 'credentials')) p.auslassen('Der Staat nennt die Fähigkeit credentials nicht.');
    const id = uuid();
    const { kind: _kind, ...inhaber } = empfaengerDort(u);
    const fremder = f.stelleAus({ id, art: 'certificate', titel: 'Bescheinigung', aussteller: f.amt, inhaber, angaben: { zweck: 'Prüfung' }, von: schreibDatum(jetzt()) });
    u.erwarte(p, await u.sende(f, 'credential.issue', { credential: fremder }), null, { ...GUT, was: 'Nachweis des Fremdstaats' });
    await stelleZeugnisAus(p, { id });
  });

  b.gruppe('Feldwerte');
  const probe = feldprobe(u.spez);
  // Das sind viele Nachrichten. Der Fremdstaat schickt sie, damit keiner der beiden an eine Drossel stößt (04, Abschnitt 8).
  const s = f.schritt({ vorgang: uuid(), typ: probe.art.type, aktion: 'open', rolle: 'antragsteller', fuer: f.person, title: 'Prüfwerte', parties: { antragsteller: [f.beteiligter(f.person)], amt: [amt] }, definition: probe.art });
  const w = vorgangVon(s);
  const da = await b.pruefe('felder.eroeffnen', 'Eine Vorgangsart mit allen Feldtypen wird angenommen', '05, Abschnitt 2.5', async (p) => {
    const x = await schickeSchritt(u, f, s);
    u.erwarte(p, x, null, GUT);
    pruefeEintrag(p, x, { seq: 1, status: 'offen' });
    return true;
  });
  const pruefeWerte = (gueltig, id, titel) => {
    const liste = probe.werte.filter((x) => x.gueltig === gueltig);
    return b.pruefe(id, `${liste.length} ${titel}`, '05, Abschnitte 2.5 und 5, Prüfung der Felder; 01, Abschnitte 5 bis 7', async (p) => {
      if (!da) p.auslassen('Der Vorgang wurde nicht eröffnet.');
      await erwarteAlle(u, p, liste.map(({ feld, wert }) => [`${feld.type} ${beschreibeWert(wert)}`, () => handle(u, f, w, feld.name, { rolle: 'antragsteller', daten: { [feld.name]: wert } })]), gueltig ? null : 'invalid_data', GUT);
    });
  };
  await pruefeWerte(true, 'felder.gueltig', 'gültige Feldwerte werden angenommen');
  await b.pruefe('felder.abgleich', 'Der Prüfstaat rechnet das ganze Protokoll nach und kommt auf denselben Kopf', '05, Abschnitte 5 und 8', async (p) => {
    if (!da) p.auslassen('Der Vorgang wurde nicht eröffnet.');
    const x = await u.sende(f, 'case.sync', { case: w, after: 0 });
    u.erwarte(p, x, null, GUT);
    p.wahr(gleich(x.ergebnis.head, kopf(f, w)), 'Der Kopf ist ein anderer.');
  });
  await pruefeWerte(false, 'felder.ungueltig', 'ungültige Feldwerte ergeben invalid_data');

  // Die Frist läuft gleich ab. Weil die Vorgangsart fremd ist, darf daraus kein Eintrag entstehen (frist.fremd).
  await b.pruefe('frist.setzen', 'Ein Zustand mit Frist wird angenommen', '05, Abschnitt 11', async (p) => {
    const t = oeffne();
    u.erwarte(p, await schickeSchritt(u, a, t), null, { ...GUT, was: 'open' });
    const bis = jetzt() + 1;
    const x = await handle(u, a, vorgangVon(t), 'befristen', { rolle: 'antragsteller', daten: { bis: schreibZeit(bis) } });
    u.erwarte(p, x, null, { ...GUT, was: 'befristen' });
    pruefeEintrag(p, x, { seq: 2, status: 'befristet' });
    u.frist = { vorgang: vorgangVon(t), seit: bis * 1000 };
  });
  return true;
}

/** Derselbe Nachweis, unterschrieben mit einem Schlüssel, der nicht in der Akte steht */
export const mitUnbekanntemSchluessel = (staat, nachweis) => unterschreibe('mulink-credential+jws', zerlege(nachweis).inhalt, `${staat.id}#k9`, schluesselpaar());

/** Kurze Fassung eines Feldwerts für die Ausgabe */
function beschreibeWert(wert) {
  const text = JSON.stringify(wert, (k, w) => (typeof w === 'string' && w.length > 20 ? `${w.slice(0, 12)}…` : w)) ?? 'fehlt';
  return text.length > 160 ? `${text.slice(0, 160)}…` : text;
}
