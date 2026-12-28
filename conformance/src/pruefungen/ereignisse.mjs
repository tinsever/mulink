// Ereignisse und Abos (06, Abschnitte 3 bis 6)
import { schreibZeit, uuid } from '../werte.mjs';
import { schluesselpaar, unterschreibe, zerlege } from '../jws.mjs';
import { themaPasst } from '../staat.mjs';
import { erwarteAlle, fallFuer } from './hilfe.mjs';
import { schlafe } from '../umgebung.mjs';
import { lasseHandeln } from './gegenseite.mjs';

const TAG = 86400;
const jetzt = () => Math.floor(Date.now() / 1000);

/** Inhalt eines Ereignisses des Prüfstaats. „selected“ kommt auch ohne Abo an. */
export function meldung(von, zusatz = {}) {
  return {
    mulink: '1.0', id: uuid(), topic: 'pruefung.meldung', origin: von.id, source: { id: `${von.id}.state`, name: von.name, address: `staat@${von.adresse}`, kind: 'state' }, time: schreibZeit(jetzt()),
    title: 'Automatische Prüfung', summary: 'Dieses Ereignis schickt ein Prüfprogramm.', visibility: 'selected', data: {}, ...zusatz,
  };
}

/** Wartet, bis der Fremdstaat das Abo des geprüften Servers beantwortet hat, und liefert die abgelehnten Muster. null, wenn keines kam. */
async function abgelehnteMuster(u, f, frist) {
  // Sein Abo bekommt der Fremdstaat erst, wenn link.accept bei ihm angekommen ist.
  const beantwortet = (e) => e.ergebnis?.koerper.receipt !== undefined;
  if (!(await u.warteAufNachricht(f, 'event.subscribe', Math.min(frist, 10000), beantwortet))) return null;
  // Der Server braucht einen Augenblick, um die Quittung zu verarbeiten.
  await schlafe(500);
  const quittungen = u.eingang.filter((e) => e.staat === f && e.nachricht?.type === 'event.subscribe' && beantwortet(e)).map((e) => zerlege(e.ergebnis.koerper.receipt).inhalt);
  return [...new Set(quittungen.flatMap((q) => q.result?.denied ?? []))];
}

/** Ein Thema, auf das ein Muster passt */
const themaZu = (muster) => (muster === '*' ? 'pruefung.meldung' : muster.replace(/\*$/, 'pruefung'));

/** Ein Muster aus denied gilt auf beiden Seiten nicht als abonniert (06, Abschnitt 4). Läuft am Ende, weil Abo und Ereignisse unterwegs sein können. */
export async function pruefeAbgelehnteAbos(u, frist) {
  const { bericht: b } = u;
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  await b.pruefe('abo.abgelehnt', 'Lehnt ein Herausgeber ein Muster mit denied ab, gilt es beim geprüften Server nicht als abonniert: Themen daraus ergeben rejected_by_policy', '06, Abschnitte 3, Punkt 3, und 4', async (p) => {
    const denied = await abgelehnteMuster(u, f, frist);
    if (denied === null) p.auslassen('Der Server hat beim Fremdstaat nichts abonniert.');
    const gilt = (thema) => [...f.partner.get(u.ziel.id).abos].some((m) => themaPasst(m, thema));
    const themen = [...new Set([...denied.map(themaZu), ...(denied.some((m) => themaPasst(m, 'diplomacy.recognition')) ? ['diplomacy.recognition'] : [])])].filter((t) => !gilt(t));
    if (themen.length === 0) p.auslassen('Der Server verlangt vom Fremdstaat kein Muster, das dieser ablehnt.');
    const sende = (topic, zusatz) => () => u.sende(f, 'event.publish', { event: f.unterschreibe('event', meldung(f, { topic, visibility: 'public', ...(topic === 'diplomacy.recognition' ? { data: { state: a.id, status: 'recognized' } } : {}), ...zusatz })) });
    await erwarteAlle(u, p, [
      ...themen.flatMap((t) => [[`${t}, public`, sende(t)], [`${t}, partners`, sende(t, { visibility: 'partners' })]]),
      ...(gilt('news.article') ? [['news.article aus einem erlaubten Muster derselben Liste', sende('news.article'), null]] : []),
    ], 'rejected_by_policy', { unterschrieben: true });
  });
  if (u.optionen['handlungs-befehl'] && a.abgelehnt?.length === 0) await b.pruefe('abo.sperre', 'Beendet der Herausgeber ein Abo von sich aus, nennt er danach jedes Muster in denied, das sich damit überschneidet', '06, Abschnitt 4, Ein Abo sperren', async (p) => {
    await lasseHandeln(u, p, 'abosperre', { PRUEF_KENNUNG: a.id, PRUEF_MUSTER: 'news.*' }, { freiwillig: true });
    a.gesperrtAb = u.eingang.length;
    const topics = ['news.*', 'news.article', '*', 'state.*'];
    const x = await u.sende(a, 'event.subscribe', { topics });
    u.erwarte(p, x, null, { unterschrieben: true });
    // Was die Sperre betrifft, darf nicht mehr kommen, auch wenn der Server sie nicht nennt.
    a.abgelehnt = topics.slice(0, 3);
    a.abgelehnt.forEach((t) => a.partner.get(u.ziel.id).meineAbos.delete(t));
    p.gleich([...x.ergebnis.denied].sort().join(', '), [...a.abgelehnt].sort().join(', '), 'denied nach dem Ende von news.*');
  });
  await b.pruefe('abo.abgelehnt-herausgeber', 'Nennt der geprüfte Server ein Muster in denied, verschickt er dazu nichts', '06, Abschnitt 4', async (p) => {
    if (a.abgelehnt === undefined || a.abgelehnt.length === 0) p.auslassen('Der Server erlaubt dem Prüfstaat alle Muster.');
    const { meineAbos } = a.partner.get(u.ziel.id);
    const betrifftUns = (e) => e.topic === 'diplomacy.recognition' && e.data?.state === a.id;
    if (a.gesperrtAb !== undefined) {
      await lasseHandeln(u, p, 'ereignis', { PRUEF_SICHTBARKEIT: 'partners' });
      // Eine Anerkennung kommt auch ohne Abo. Sie geht nach dem Ereignis hinaus. Ist sie da, wäre auch das Ereignis da.
      if (u.handlungen?.anerkennung) {
        await lasseHandeln(u, p, 'anerkennung', { PRUEF_KENNUNG: a.id });
        const da = await u.warteAufNachricht(a, 'event.publish', frist, (e) => u.eingang.indexOf(e) >= a.gesperrtAb && betrifftUns(zerlege(e.nachricht.body.event).inhalt));
        p.wahr(da !== null, `In ${frist / 1000} Sekunden kam die Anerkennung nicht an, die nach dem Ereignis losging.`);
        await schlafe(500);
      } else await schlafe(Math.min(frist, 10000));
    }
    const kamen = u.eingang.slice(a.gesperrtAb ?? 0).filter((e) => e.staat === a && e.nachricht?.type === 'event.publish').map((e) => zerlege(e.nachricht.body.event).inhalt);
    p.leer(kamen.filter((e) => e.visibility !== 'selected' && !betrifftUns(e) && ![...meineAbos].some((m) => themaPasst(m, e.topic))).map((e) => `${e.topic} („${e.title}“) kam trotzdem an.`), `Abgelehnt waren ${a.abgelehnt.join(', ')}`);
    if (!u.handlungen?.ereignisse) p.auslassen('Es kam nichts an, der Server hat aber auch nichts veröffentlicht. Mit --handlungs-befehl geht das automatisch.');
  });
}

/**
 * Die Ausnahme für Anerkennungen ohne Abo. Der Gaststaat bietet events nicht an, deshalb abonniert dort niemand etwas.
 * Ist er nicht verbunden, spricht der Fremdstaat. Er lehnt jedes Muster ab, das Anerkennungen einschließt.
 */
export async function pruefeOhneAbo(u, frist) {
  const [a, f, gast] = ['pruefstaat', 'fremd', 'gast'].map((k) => u.staaten.get(k));
  const von = u.verbundene.has(gast.id) ? gast : f;
  await u.bericht.pruefe('ereignis.anerkennung-ohne-abo', 'Ohne Abo kommt nur eine Anerkennung an, bei der der Staat selbst spricht und die den Empfänger betrifft, sonst ist die Antwort rejected_by_policy', '06, Abschnitte 3, Punkt 3, und 6, Regel 1', async (p) => {
    const anerkennung = (zusatz) => u.sende(von, 'event.publish', { event: von.unterschreibe('event', meldung(von, { topic: 'diplomacy.recognition', visibility: 'public', title: 'Anerkennung', data: { state: u.ziel.id, status: 'recognized' }, ...zusatz })) });
    const andere = () => anerkennung({ data: { state: a.id, status: 'recognized' } });
    if (von === f) {
      if (u.eingang.some((e) => e.staat === a && e.nachricht?.type === 'event.subscribe') && (await abgelehnteMuster(u, f, frist)) === null) p.auslassen('Das Abo ist beim Fremdstaat noch nicht angekommen. Solange ist offen, ob es gilt.');
      // Der Verstoß steht schon bei „abo.abgelehnt“. Hier geht es um die Ausnahme ohne Abo.
      if ((await andere()).code === null) p.auslassen('Der Server hält das Thema trotz denied für abonniert. Mit --handlungs-befehl geht es ohne Abo.');
    }
    await erwarteAlle(u, p, [
      ['Der Staat selbst erkennt den Empfänger an', () => anerkennung({}), null], ['Ein Amt erkennt den Empfänger an', () => anerkennung({ source: von.kurzform(von.amt) }), 'rejected_by_policy'],
      ['Der Staat selbst erkennt einen anderen an', andere, 'rejected_by_policy'],
    ], undefined, { unterschrieben: true });
  });
}

export async function pruefeEreignisse(u) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  const f = u.staaten.get('fremd');
  const an = u.ziel.id;
  const fall = fallFuer(u);
  const gut = { unterschrieben: true };
  const sende = (inhalt, { von = a, kid, jws } = {}) => u.sende(von, 'event.publish', { event: jws ?? von.unterschreibe('event', inhalt, kid) });
  b.gruppe('Abos');
  await fall('abo.beginnen', 'event.subscribe nennt abgelehnte Muster in denied', '06, Abschnitt 4', null, () => u.sende(a, 'event.subscribe', { topics: ['news.*', 'diplomacy.*', 'state.*', '*'] }), {
    dann: (p, x) => {
      a.abgelehnt = x.ergebnis.denied;
      p.wahr(a.abgelehnt.every((m) => ['news.*', 'diplomacy.*', 'state.*', '*'].includes(m)), 'denied nennt Muster, die niemand verlangt hat.');
    },
  });
  ['news.*', 'diplomacy.*', 'state.*'].filter((t) => !a.abgelehnt?.includes(t)).forEach((t) => a.partner.get(an).meineAbos.add(t));
  await fall('abo.wiederholen', 'Noch einmal abonnieren schadet nicht', '06, Abschnitt 4', null, () => u.sende(a, 'event.subscribe', { topics: ['news.*'] }));
  await b.pruefe('abo.form', 'Ungültige Muster und Listen ergeben invalid_data', '06, Abschnitt 4', (p) => erwarteAlle(u, p, [
    ['leere Liste', []], ['51 Muster', Array.from({ length: 51 }, (_, n) => `thema.t${n}`)], ['Großbuchstaben', ['News.*']], ['Stern ohne Punkt', ['news*']], ['Leerzeichen', ['news article']], ['Zeilenumbruch am Ende', ['news.*\n']], ['kein Text', [5]],
  ].map(([was, topics]) => [was, () => u.sende(a, 'event.subscribe', { topics })]), 'invalid_data', gut));
  await fall('abo.beenden', 'Ein Muster zu beenden, das es nicht gibt, ist kein Fehler', '06, Abschnitt 4', null, () => u.sende(a, 'event.unsubscribe', { topics: ['gibt.es.nicht', '*'] }));
  const abos = a.partner.get(an).abos;
  for (let n = 0; n < 20 && abos.size === 0; n++) await schlafe(250);
  await b.pruefe('abo.von-selbst', 'Der Server abonniert nach der Verbindung news.*, diplomacy.* und state.*', '06, Abschnitt 4', (p) => {
    const fehlt = ['news.x', 'diplomacy.x', 'state.x'].filter((t) => ![...abos].some((m) => themaPasst(m, t)));
    p.wahr(fehlt.length === 0, `Bisher abonniert: ${[...abos].join(', ') || 'nichts'}.`);
  }, { soll: true });
  const abonniert = (thema) => [...abos].some((m) => themaPasst(m, thema));

  b.gruppe('Ereignisse');
  if (abonniert('news.article')) await fall('ereignis.oeffentlich', 'Ein öffentliches Ereignis zu einem abonnierten Thema wird angenommen', '06, Abschnitt 3', null, () => sende(meldung(a, { topic: 'news.article', visibility: 'public', body: 'Text mit **Auszeichnung** und <b>ohne HTML</b>.', expires: '2099-12-31' })));
  else b.lasseAus([['ereignis.oeffentlich', 'Ein öffentliches Ereignis zu einem abonnierten Thema wird angenommen', '06, Abschnitt 3']], 'Der Server hat news.* nicht abonniert.');
  if (abonniert('pruefung.meldung')) b.lasseAus([['ereignis.ohne-abo', 'Ein nicht abonniertes Thema ergibt rejected_by_policy', '06, Abschnitt 3, Punkt 3']], 'Der Server hat alle Themen abonniert.');
  else await b.pruefe('ereignis.ohne-abo', 'Ein nicht abonniertes Thema ergibt rejected_by_policy', '06, Abschnitt 3, Punkt 3', (p) => erwarteAlle(u, p, ['public', 'partners'].map((v) => [v, () => sende(meldung(a, { visibility: v }))]), 'rejected_by_policy', gut));
  const erstes = meldung(a);
  const jws = a.unterschreibe('event', erstes);
  await b.pruefe('ereignis.ausgewaehlt', 'selected kommt auch ohne Abo an, und dasselbe Ereignis darf noch einmal kommen', '06, Abschnitt 3, Punkte 3 und 5', (p) => erwarteAlle(u, p, [['zum ersten Mal', () => sende(null, { jws })], ['noch einmal', () => sende(null, { jws })]], null, gut));
  await fall('ereignis.kennung-doppelt', 'Ein anderes Ereignis mit derselben id ergibt conflict', '06, Abschnitt 3, Punkt 5', 'conflict', () => sende({ ...erstes, title: 'Andere Fassung' }));
  await fall('ereignis.kennung-je-staat', 'Ein anderer Staat darf dieselbe id verwenden', '06, Abschnitt 3, Punkt 5', null, () => sende(meldung(f, { id: erstes.id }), { von: f }));
  await fall('ereignis.anerkennung', 'Eine Anerkennung, die den Empfänger betrifft, kommt auch ohne Abo an', '06, Abschnitte 3, Punkt 3, und 6', null, async () => {
    // Der Fremdstaat bekommt vorher keine Gelegenheit, abonniert zu sein. Deshalb zählt hier nur das Ergebnis.
    return sende(meldung(f, { topic: 'diplomacy.recognition', visibility: 'public', title: 'Anerkennung', data: { state: an, status: 'recognized' } }), { von: f });
  });
  await fall('ereignis.anerkennung-amt', 'Nennt eine Anerkennung nicht den Staat selbst als source, ist sie nur eine Nachricht und wird mit selected angenommen', '06, Abschnitte 3 und 6, Regel 1', null, () => sende(meldung(f, { topic: 'diplomacy.recognition', source: f.kurzform(f.amt), title: 'Anerkennung durch ein Amt', data: { state: an, status: 'none' } }), { von: f }), {
    dann: (p) => p.hinweis(`${f.name} muss auf der geprüften Seite weiter als anerkennend gelten. Von außen ist das nicht zu sehen.`),
  });
  // Wer keine Börse hat, darf ihre Kurse mit unsupported ablehnen (Punkt 4). Der Inhalt ist auch dann kein Grund.
  await b.pruefe('ereignis.data', 'Unpassende data sind kein Grund zur Ablehnung', '06, Abschnitt 3', (p) => erwarteAlle(u, p, [
    ['Kursliste ohne Felder', () => sende(meldung(a, { topic: 'exchange.prices', data: { quatsch: true } })), [null, 'unsupported']], ['Nachricht mit unbekannten Angaben', () => sende(meldung(a, { data: { quatsch: true } }))], ['Anerkennung mit unbekanntem status', () => sende(meldung(a, { topic: 'diplomacy.recognition', data: { state: an, status: 'vielleicht' } }))],
  ], null, gut));
  await b.pruefe('ereignis.rueckzug', 'Ein Ersatz mit replaces darf vor dem Original ankommen', '06, Abschnitt 5, Punkt 3', (p) => {
    const altes = meldung(a, { title: 'Wird zurückgezogen' });
    return erwarteAlle(u, p, [['Ersatz', () => sende(meldung(a, { title: 'Rückzug', replaces: altes.id }))], ['Original', () => sende(altes)]], null, gut);
  });
  await b.pruefe('ereignis.herkunft', 'Falsche Herkunft ergibt invalid_data', '06, Abschnitt 3, Punkt 1', (p) => erwarteAlle(u, p, [
    ['Ereignis eines anderen Staates weitergereicht', () => sende(null, { jws: f.unterschreibe('event', meldung(f)) })], ['origin ist ein anderer Staat', () => sende(meldung(a, { origin: f.id }))],
    ['source gehört einem anderen Staat', () => sende(meldung(a, { source: f.kurzform(f.person) }))],
  ], 'invalid_data', gut));
  await b.pruefe('ereignis.amtlich', 'Amtliches von einer Figur ergibt invalid_data, von einer Behörde wird es angenommen', '06, Abschnitt 3, Wer spricht und Punkt 1', (p) => erwarteAlle(u, p, [
    ...['news.announcement', 'diplomacy.treaty', 'state.office', 'economy.statistics', 'trade.sanction'].map((topic) => [`${topic} von einer Figur`, () => sende(meldung(a, { topic, source: a.kurzform(a.person) }))]),
    ...(abonniert('news.announcement') ? [['news.announcement von einer Behörde', () => sende(meldung(a, { topic: 'news.announcement', source: a.kurzform(a.amt) })), null]] : []),
  ], 'invalid_data', gut));
  await b.pruefe('ereignis.amtlich-rueckzug', 'Hat der Empfänger das frühere Ereignis, darf derselbe Herausgeber es zurückziehen, auch wenn er keine Behörde ist, sonst ergibt es invalid_data', '06, Abschnitt 3, Punkt 1', (p) => {
    const { kind, ...ohneArt } = a.kurzform(a.person);
    const altes = meldung(a, { topic: 'state.office', source: ohneArt });
    const rueckzug = (replaces, zusatz) => () => sende(meldung(a, { topic: 'state.office', title: 'Rückzug', source: { ...ohneArt, kind }, replaces, ...zusatz }));
    return erwarteAlle(u, p, [
      ['Amtliches ohne Angabe der Art', () => sende(altes), null], ['Rückzug eines unbekannten Ereignisses', rueckzug(uuid())], ['Rückzug mit einem anderen amtlichen Thema', rueckzug(altes.id, { topic: 'news.announcement' })], ['Rückzug', rueckzug(altes.id), null],
    ], 'invalid_data', gut);
  });
  // Die Nachricht ist als JWS im JWS etwa 1,8-mal so groß wie der Inhalt des Ereignisses.
  if ((u.ziel.profil.limits?.maxMessageBytes ?? 1048576) < 2097152) b.lasseAus([['ereignis.gross', 'Ein Ereignis über 1048576 Byte ergibt too_large', '06, Abschnitt 3, Größe und Punkt 1']], 'Der Server nimmt keine Nachrichten in dieser Größe an.');
  else await b.pruefe('ereignis.gross', 'Ein Ereignis bis 1048576 Byte wird angenommen, ein größeres ergibt too_large', '06, Abschnitt 3, Größe und Punkt 1', (p) => erwarteAlle(u, p, [
    ['knapp darunter', () => sende(meldung(a, { data: { text: 'x'.repeat(780000) } })), null], ['darüber', () => sende(meldung(a, { data: { text: 'x'.repeat(790000) } }))],
  ], 'too_large', gut));
  await b.pruefe('ereignis.handelnder', 'Ein Handelnder aus einem anderen Staat ergibt invalid_data', '06, Abschnitt 3, source; 07, Abschnitt 3', async (p) => {
    const mit = (actor) => sende(meldung(a, { source: { ...a.kurzform(a.amt), actor } }));
    await erwarteAlle(u, p, [['Figur des Fremdstaats', () => mit(f.handelnder(f.person))]], 'invalid_data', gut);
    await erwarteAlle(u, p, [['eigene Figur', () => mit(a.handelnder(a.person))]], null, gut);
  });
  await b.pruefe('ereignis.ungueltig', 'Falscher Aufbau ergibt invalid_data', '06, Abschnitt 3, Punkt 1', (p) => erwarteAlle(u, p, [
    ['ohne title', { title: undefined }], ['Thema mit einem Teil', { topic: 'news' }], ['unbekannte visibility', { visibility: 'internal' }], ['ohne data', { data: undefined }], ['time ohne Zeitzone', { time: '2027-01-15T10:00:00' }], ['summary mit 2001 Zeichen', { summary: 'x'.repeat(2001) }],
  ].map(([was, zusatz]) => [was, () => sende(meldung(a, zusatz))]), 'invalid_data', gut));
  await b.pruefe('ereignis.schluessel', 'Der Schlüssel muss zum Zeitpunkt des Ereignisses gegolten haben', '06, Abschnitt 3, Punkt 2; 02, Abschnitt 5', async (p) => {
    await erwarteAlle(u, p, [['unbekannter Schlüssel', () => sende(null, { jws: unterschreibe('mulink-event+jws', meldung(a), `${a.id}#k9`, schluesselpaar()) })], ['nach dem Widerruf', () => sende(meldung(a), { kid: 'verloren' })]], 'unknown_key', gut);
    await erwarteAlle(u, p, [['veränderter Inhalt', () => sende(null, { jws: `${a.unterschreibe('event', meldung(a)).slice(0, -86)}${'A'.repeat(86)}` })]], 'invalid_signature', gut);
    await erwarteAlle(u, p, [['vor dem Widerruf', () => sende(meldung(a, { time: schreibZeit(jetzt() - 1.5 * TAG) }), { kid: 'verloren' })]], null, gut);
  });
}
