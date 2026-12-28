// Schlüsselwechsel, Umzug und Ende der Verbindung (02, Abschnitte 4 bis 8; 03, Abschnitte 4 bis 6 und 8)
import { pruefsumme, schreibZeit, uuid } from '../werte.mjs';
import { schluesselpaar, zerlege } from '../jws.mjs';
import { verlaengere } from '../akte.mjs';
import { erwarteAlle, fallFuer } from './hilfe.mjs';
import { harmlos } from './kern.mjs';
import { visumsantrag } from './akte.mjs';
import { protokollwerkzeug, pruefeNeuenVerfasserschluessel } from './protokoll.mjs';

const jetzt = () => Math.floor(Date.now() / 1000);
const TAG = 86400;
const GUT = { unterschrieben: true };
const OHNE = { unterschrieben: false };

/** Eine Nachricht, die kein Profil mitbringt und sonst nichts bewirkt */
function ohneProfil(u) {
  const kann = (id) => u.ziel.profil.capabilities.some((f) => f.id === id);
  if (kann('events')) return ['event.unsubscribe', { topics: ['gibt.es.nicht'] }];
  if (kann('cases.generic') || u.ziel.profil.capabilities.some((f) => u.spez.arten.has(`${f.id}@1`))) return ['case.sync', { case: uuid(), after: 0 }];
  return null;
}

export async function pruefeSchluesselwechsel(u, stufen) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  const f = u.staaten.get('fremd');
  const an = u.ziel.id;
  const fall = fallFuer(u);
  const aktualisiere = (profil, o) => u.sende(a, 'state.updated', { address: a.adresse, profile: profil ?? a.profil() }, o);
  const nachricht = ohneProfil(u);
  b.gruppe('Schlüsselwechsel während der Verbindung');

  /** Der Fremdstaat mustert seinen Schlüssel aus und verwendet einen neuen, ohne es dem Server zu sagen. */
  const wechsleHeimlich = (kid) => {
    f.paare.set(kid, schluesselpaar());
    f.akte = f.verlaengerteAkte((alle, zeit) => [...alle.map((k) => (k.status === 'active' ? { ...k, status: 'retired', until: zeit } : k)), { kid, public: f.paare.get(kid).text, status: 'active', since: zeit }]);
    f.kid = kid;
    f.revision++;
  };
  if (nachricht) {
    wechsleHeimlich('neu');
    await fall('wechsel.nachladen', 'Bei einem unbekannten Schlüssel lädt der Server das Profil neu und prüft noch einmal', '02, Abschnitt 5, Unbekannter Schlüssel', null, () => u.sende(f, ...nachricht), { soll: true });
  } else b.lasseAus([['wechsel.nachladen', 'Bei einem unbekannten Schlüssel lädt der Server das Profil neu', '02, Abschnitt 5', 'SOLL']], 'Der Staat bietet keine Fähigkeit, mit der sich das prüfen lässt.');

  if (stufen.has('vorgaenge')) {
    wechsleHeimlich('neu2');
    await pruefeNeuenVerfasserschluessel(u);
  }

  await fall('wechsel.akte-formen', 'Ein neuer Schlüssel darf gleich als retired oder revoked erscheinen, und time darf zurückliegen', '02, Abschnitt 4', null, () => {
    const vorTagen = (tage) => schreibZeit(jetzt() - tage * TAG);
    const { keys } = zerlege(a.akte.at(-1)).inhalt;
    const frueher = (kid, status, von, bis) => {
      a.paare.set(kid, schluesselpaar());
      return { kid, public: a.paare.get(kid).text, status, since: vorTagen(von), until: vorTagen(bis) };
    };
    a.akte = verlaengere(a.akte, {
      staat: a.id, zeit: vorTagen(2), stamm: a.stamm, digest: pruefsumme(a.akte.at(-1)),
      schluessel: [...keys, frueher('damals', 'retired', 30, 2), frueher('gestohlen', 'revoked', 30, 2), frueher('uralt', 'retired', 200, 90)],
    });
    a.revision++;
    return aktualisiere();
  }, { dann: (p, x) => p.gleich(x.ergebnis.revision, a.revision, 'revision') });
  await b.pruefe('wechsel.alter-schluessel', 'Mit einem längst ausgemusterten Schlüssel und zurückdatiertem time kommt keine Nachricht mehr an', '04, Abschnitt 3, Nr. 7 und zu Punkt 7; 02, Abschnitt 5', async (p) => {
    const mit = (kid, vor, dauer) => () => u.schickeJws(harmlos(u, a, { kid, zeit: jetzt() - vor * TAG, ablauf: jetzt() - vor * TAG + dauer * TAG }));
    await erwarteAlle(u, p, [['time vor 91 Tagen, expires morgen', mit('uralt', 91, 92), 'invalid_request'], ['time vor 91 Tagen, expires nach 60 Tagen', mit('uralt', 91, 60), 'expired'], ['time von heute', mit('uralt', 0, 30), 'unknown_key']], undefined, OHNE);
    await erwarteAlle(u, p, [['vor 2 Tagen ausgemustert, time von davor', mit('damals', 3, 30)]], null, GUT);
  });

  const vorher = a.akte;
  const altesProfil = a.profil();
  const alteNachricht = harmlos(u, a);
  await u.schickeJws(alteNachricht);
  a.paare.set('neu', schluesselpaar());
  a.akte = a.verlaengerteAkte((alle, zeit) => [...alle.map((k) => (k.kid === 'haupt' ? { ...k, status: 'revoked', until: zeit } : k)), { kid: 'neu', public: a.paare.get('neu').text, status: 'active', since: zeit }]);
  const widerruf = jetzt();
  a.kid = 'neu';
  a.revision++;
  await fall('wechsel.bekanntgeben', 'state.updated mit verlängerter Akte, unterschrieben mit dem neuen Schlüssel, wird angenommen', '02, Abschnitte 4 und 6; 03, Abschnitt 5', null, () => aktualisiere(), { dann: (p, x) => p.gleich(x.ergebnis.revision, a.revision, 'revision') });
  await b.pruefe('wechsel.widerrufen', 'Der widerrufene Schlüssel gilt sofort nicht mehr, auch nicht für die Wiederholung einer alten Nachricht', '02, Abschnitt 5; 04, Abschnitte 3 und 4', (p) => erwarteAlle(u, p, [
    ['neue Nachricht', () => u.schickeJws(harmlos(u, a, { kid: 'haupt' }))], ['alte Nachricht noch einmal', () => u.schickeJws(alteNachricht)], ...(nachricht ? [['Nachricht ohne Profil', () => u.sende(a, ...nachricht, { kid: 'haupt', zeit: widerruf - 60 })]] : []),
  ], 'unknown_key', OHNE));
  if (u.visastelle) await fall('wechsel.alter-schritt', 'Ein Schritt von vor dem Widerruf ergibt auch in einer neuen Nachricht unknown_key', '02, Abschnitt 5, Schritte; 05, Abschnitt 6, Nr. 2', 'unknown_key', () => u.sende(a, 'case.step', { step: visumsantrag(u, a, { kid: 'haupt', zeit: widerruf - 60 }) }));
  const werkzeug = stufen.has('vorgaenge') ? protokollwerkzeug(u) : null;
  if (werkzeug) await fall('wechsel.alter-eintrag', 'Steht ein Schritt von vor dem Widerruf schon in einem Eintrag, gilt er bis 600 Sekunden nach dem Widerruf', '02, Abschnitt 5, Schritte; 05, Abschnitt 7, Nr. 11', null, () => werkzeug.sende(werkzeug.eintrag(a, werkzeug.erster(a, { kid: 'haupt', zeit: widerruf - 60 }))));
  a.akte = a.verlaengerteAkte((alle) => alle.map((k) => (k.kid === 'alt' ? { ...k, status: 'revoked' } : k)));
  a.revision++;
  await b.pruefe('wechsel.nachtraeglich', 'Auch ein ausgemusterter Schlüssel lässt sich widerrufen, until bleibt dabei gleich, und neue Nachrichten mit ihm ergeben unknown_key', '02, Abschnitte 4, Prüfung, Punkte 7 und 8, 5 und 7', async (p) => {
    const x = await aktualisiere();
    u.erwarte(p, x, null, { ...GUT, was: 'state.updated' });
    p.gleich(x.ergebnis.revision, a.revision, 'revision');
    u.erwarte(p, await u.schickeJws(harmlos(u, a, { kid: 'alt', zeit: jetzt() - 1.5 * TAG })), 'unknown_key', { ...OHNE, was: 'Nachricht aus der Zeit vor der Ausmusterung' });
  });
  // Nach until gerechnet käme dieser Eintrag einen Tag zu spät. Es zählt aber der Akteneintrag mit dem Widerruf, und der ist von eben.
  if (werkzeug) await fall('wechsel.eintrag-ausgemustert', 'Der Widerruf zählt ab dem Akteneintrag und nicht ab until: Ein vorher aufgenommener Schritt eines ausgemusterten Schlüssels bleibt gültig', '02, Abschnitt 5, Schritte; 05, Abschnitt 7, Nr. 11', null, () => werkzeug.sende(werkzeug.eintrag(a, werkzeug.erster(a, { kid: 'alt', zeit: jetzt() - 1.5 * TAG }))));
  await fall('wechsel.veraltet', 'Ein altes Profil mit kürzerer Akte wird ohne Fehler übergangen', '02, Abschnitt 4, Fortsetzung', null, () => aktualisiere(altesProfil), { dann: (p, x) => p.gleich(x.ergebnis.revision, a.revision, 'revision') });
  await fall('wechsel.widerspruch', 'Eine Akte, die der bekannten widerspricht, ergibt conflict', '02, Abschnitt 4, Fortsetzung; 04, Abschnitt 3, zu Punkt 12', 'conflict', () => {
    const echt = a.akte;
    a.akte = vorher;
    const fork = a.verlaengerteAkte((alle, zeit) => [...alle, { kid: 'dieb', public: schluesselpaar().text, status: 'active', since: zeit }]);
    a.akte = echt;
    return aktualisiere(a.profil({ keyLog: fork, revision: a.revision + 5 }, { kid: 'haupt' }));
  }, { ...OHNE, dann: async (p) => u.erwarte(p, await u.schickeJws(harmlos(u, a)), null, { ...GUT, was: 'Der bekannte Schlüssel danach' }) });
  await b.pruefe('wechsel.stamm', 'Ein neuer Stammschlüssel wird mit dem alten eingeführt und gilt ab dem nächsten Eintrag', '02, Abschnitt 8', async (p) => {
    const neuerStamm = schluesselpaar();
    const schluessel = (alle) => alle;
    // Falsch: Der neue Stammschlüssel unterschreibt schon den Eintrag, der ihn einführt.
    const letzter = zerlege(a.akte.at(-1)).inhalt;
    const zuFrueh = verlaengere(a.akte, { staat: a.id, zeit: schreibZeit(jetzt()), stamm: neuerStamm, schluessel: letzter.keys, digest: pruefsumme(a.akte.at(-1)) });
    u.erwarte(p, await aktualisiere(a.profil({ keyLog: zuFrueh, revision: a.revision + 1 })), 'invalid_signature', { ...OHNE, was: 'mit dem falschen Stammschlüssel unterschrieben' });
    a.akte = a.verlaengerteAkte(schluessel, { neuerStamm });
    a.stamm = neuerStamm;
    a.revision++;
    u.erwarte(p, await aktualisiere(), null, { ...GUT, was: 'neuer Stammschlüssel' });
    a.akte = a.verlaengerteAkte(schluessel);
    a.revision++;
    const x = await aktualisiere();
    u.erwarte(p, x, null, { ...GUT, was: 'nächster Eintrag' });
    p.gleich(x.ergebnis.revision, a.revision, 'revision');
  });

  b.gruppe('Umzug auf eine neue Adresse');
  a.revision++;
  await fall('umzug.fremd', 'Eine neue Adresse, unter der sich ein anderer Staat meldet, ergibt invalid_signature', '04, Abschnitt 3, zu Punkt 12, Nr. 3', 'invalid_signature', () => aktualisiere(a.profil({ address: f.adresse })), OHNE);
  await fall('umzug.unerreichbar', 'Eine neue Adresse, die nicht erreichbar ist, ergibt unavailable', '04, Abschnitt 3, zu Punkt 12, Nr. 3', 'unavailable', () => aktualisiere(a.profil({ address: 'umzug.pruefstaat.invalid' })), OHNE);
  await b.pruefe('umzug.gelungen', 'Der Server ruft die neue Adresse ab und übernimmt sie', '03, Abschnitte 5 und 6', async (p) => {
    a.adresse = `${u.eigeneAdresse}/umgezogen`;
    const beginn = u.gegenstelle.anfragen.length;
    const x = await aktualisiere();
    u.erwarte(p, x, null, GUT);
    p.gleich(x.ergebnis.revision, a.revision, 'revision');
    p.wahr(u.gegenstelle.anfragen.slice(beginn).some((q) => q.pfad.endsWith('/umgezogen/.well-known/mulink.json')), 'Die neue Adresse wurde nicht abgerufen.');
  });
  await b.pruefe('status.ankuendigung', 'Mit dem Status closing läuft alles weiter', '03, Abschnitt 8', async (p) => {
    a.status = 'closing';
    a.revision++;
    u.erwarte(p, await aktualisiere(), null, { ...GUT, was: 'state.updated' });
    if (nachricht) u.erwarte(p, await u.sende(a, ...nachricht), null, { ...GUT, was: 'weitere Nachricht' });
    a.status = 'active';
    a.revision++;
    u.erwarte(p, await aktualisiere(), null, { ...GUT, was: 'zurück zu active' });
  });
  u.verbindePruefstaaten(a, f);
}

/** Ein anderer Staat bezieht die Adresse des Fremdstaats. Er ist ein neuer Staat, und dessen Verbindung geht ihn nichts an. */
export async function pruefeNeuenBesitzer(u) {
  const f = u.staaten.get('fremd');
  u.orte.set(f, 'nirgends');
  const erbe = u.neuerStaat('erbe', 'Neuer Besitzer', { adresse: f.adresse });
  const nachricht = ohneProfil(u);
  await u.bericht.pruefe('umzug.neuer-besitzer', 'Zieht ein anderer Staat unter eine bekannte Adresse, erbt er weder Verbindung noch Kennung des Vorgängers', '03, Abschnitt 6, letzter Absatz', async (p) => {
    if (nachricht) u.erwarte(p, await u.sende(erbe, ...nachricht), 'not_connected', { ...OHNE, was: 'Nachricht vor der Anfrage' });
    const x = await u.sende(erbe, 'link.request', { address: erbe.adresse, profile: erbe.profil(), note: 'Diese Anfrage gehört zur Prüfung. Du kannst sie ablehnen.' });
    u.erwarte(p, x, null, { ...GUT, was: 'link.request des neuen Besitzers' });
    p.wahr(x.ergebnis.link !== 'connected' || u.ohneRueckfrage, 'Der neue Besitzer ist sofort verbunden, ohne dass ein Mensch zustimmte.');
    if (nachricht && x.ergebnis.link === 'pending') u.erwarte(p, await u.sende(erbe, ...nachricht), 'not_connected', { ...GUT, was: 'Nachricht vor der Annahme' });
    if (nachricht) u.erwarte(p, await u.sende(f, ...nachricht), null, { ...GUT, was: 'Nachricht des Vorgängers' });
  });
  await u.sende(erbe, 'link.end', {});
}

export async function pruefeEnde(u) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  const f = u.staaten.get('fremd');
  const fall = fallFuer(u);
  const nachricht = ohneProfil(u);
  b.gruppe('Ende der Verbindung');
  await b.pruefe('ende.notiz', 'link.end mit einer ungültigen Notiz ergibt invalid_data und beendet nichts', '03, Abschnitt 4, Ablehnen und Trennen', async (p) => {
    await erwarteAlle(u, p, [['1001 Zeichen', 'x'.repeat(1001)], ['kein Text', ['x']]].map(([was, note]) => [was, () => u.sende(a, 'link.end', { note })]), 'invalid_data', GUT);
    p.gleich((await u.sende(a, 'link.request', { address: a.adresse, profile: a.profil() })).ergebnis?.link, 'connected', 'link danach');
  });
  await fall('ende.beenden', 'link.end wird angenommen, auch noch einmal', '03, Abschnitt 4, Tabelle', null, async () => {
    await u.sende(a, 'link.end', { note: 'Die Prüfung ist zu Ende.' });
    u.verbundene.delete(a.id);
    return u.sende(a, 'link.end', {});
  });
  if (nachricht) await fall('ende.danach', 'Danach ergeben Nachrichten not_connected mit Unterschrift', '03, Abschnitt 4, Nach dem Ende', 'not_connected', () => u.sende(a, ...nachricht));
  await fall('ende.accept', 'link.accept ohne neue Anfrage ergibt invalid_transition', '03, Abschnitt 4, Tabelle', 'invalid_transition', () => u.sende(a, 'link.accept', { address: a.adresse, profile: a.profil() }));
  if (u.liesStatus) await b.pruefe('ende.status', 'Der Statusendpunkt antwortet weiter', '03, Abschnitt 4, Nach dem Ende', async (p) => p.gleich((await u.liesStatus(u.handlungen?.widerruf?.nachweis ?? uuid())).status, u.handlungen?.widerruf ? 'revoked' : 'unknown', 'status'));
  await fall('ende.neue-anfrage', 'Eine neue Verbindung beginnt wieder mit link.request', '03, Abschnitt 4', null, () => u.sende(a, 'link.request', { address: a.adresse, profile: a.profil(), note: 'Diese Anfrage gehört zur Prüfung. Du kannst sie ablehnen.' }), {
    dann: (p, x) => p.wahr(['pending', 'connected'].includes(x.ergebnis.link), `link ist ${x.ergebnis.link}.`),
  });
  if (nachricht) await fall('ende.andere', 'Die Verbindung zum zweiten Prüfstaat besteht weiter', '03, Abschnitt 4', null, () => u.sende(f, ...nachricht));
  await u.sende(a, 'link.end', {});
  await u.sende(f, 'link.end', {});
  const gast = u.staaten.get('gast');
  if (gast.partner.size > 0) await u.sende(gast, 'link.end', {});
}

/** Was für jede Antwort und jede Nachricht der geprüften Seite gilt, die in diesem Lauf vorkam */
export async function pruefeAlleAntworten(u) {
  const { bericht: b, maengel } = u;
  const einmal = (liste) => [...new Set(liste)];
  const quittungen = u.antworten.filter((x) => x.art === 'quittung').length;
  b.gruppe('Alle Antworten und Nachrichten dieses Laufs');
  await b.pruefe('gesamt.quittungen', `${quittungen} Quittungen: Unterschrift, message, digest, from, to, time und Form des Ergebnisses`, '04, Abschnitte 2 und 6', (p) => p.leer(einmal(maengel.quittungen), 'Verstöße'));
  await b.pruefe('gesamt.form', `${u.antworten.length} Antworten haben die Form einer Quittung oder eines Fehlers`, '04, Abschnitt 2', (p) => p.leer(einmal(maengel.form), 'Verstöße'));
  await b.pruefe('gesamt.status', 'HTTP-Status und temporary passen zum Kürzel', '04, Abschnitte 2 und 7', (p) => p.leer(einmal([...maengel.zuordnung, ...maengel.temporaer]), 'Verstöße'));
  await b.pruefe('gesamt.koepfe', 'Antworten tragen Content-Type: application/json, Cache-Control: no-store und bei 401 WWW-Authenticate', '03, Abschnitt 7', (p) => p.leer(einmal(maengel.koepfe), 'Verstöße'));
  await b.pruefe('gesamt.json', 'Das JSON des Servers hat keine doppelten Schlüssel, Kommazahlen oder zu tiefe Inhalte', '01, Abschnitt 6', (p) => p.leer(einmal(maengel.json), 'Verstöße'));
  await b.pruefe('gesamt.verrat', 'Fehlermeldungen verraten keine Pfade, Abfragen oder Programmzeilen', '07, Abschnitt 2; 11, Abschnitt 3, Nr. 4', (p) => p.leer(einmal(maengel.verrat), 'Verdächtige Meldungen'));
  await b.pruefe('gesamt.retry-after', 'Vorübergehende Fehler ohne Quittung nennen Retry-After', '04, Abschnitt 7', (p) => p.leer(einmal(maengel.retry), 'Verstöße'), { soll: true });
  const eigene = u.eingang.filter((e) => !e.ersatz);
  await b.pruefe('gesamt.eingang', `${u.eingang.length} Nachrichten des Servers: Umschlag, Unterschrift, Aufbau und Inhalt`, '04, Abschnitte 1 und 9', (p) => {
    if (u.eingang.length === 0) p.auslassen('Es kam keine Nachricht an.');
    p.leer(einmal(u.eingang.flatMap((e) => e.maengel.map((m) => `${e.nachricht?.type ?? 'unlesbar'}: ${m}`))), 'Verstöße');
    const unlesbar = eigene.filter((e) => e.nachricht === null).length;
    p.gleich(unlesbar, 0, 'Zahl der unlesbaren Nachrichten');
  });
  await b.pruefe('gesamt.ablauf', 'expires liegt 30 Tage nach time', '04, Abschnitt 1', (p) => {
    const lesbar = u.eingang.filter((e) => e.nachricht);
    if (lesbar.length === 0) p.auslassen('Es kam keine Nachricht an.');
    const falsch = lesbar.filter((e) => Math.abs((Date.parse(e.nachricht.expires) - Date.parse(e.nachricht.time)) / 86400000 - 30) > 1);
    p.leer(einmal(falsch.map((e) => `${e.nachricht.type}: ${e.nachricht.time} bis ${e.nachricht.expires}.`)), 'Abweichungen');
  }, { soll: true });
}
