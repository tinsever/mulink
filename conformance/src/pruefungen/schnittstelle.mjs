// Nachweise, gelesen über die Schnittstelle für eigene Programme (Kapitel 10).
// Eine Quittung zeigt nur, dass der geprüfte Staat eine Nachricht annimmt. Was er daraus macht, ist erst hier zu sehen.
import { gleich, pruefsumme, schreibDatum, uuid } from '../werte.mjs';
import { ohneNull } from '../json.mjs';
import { zerlege } from '../jws.mjs';
import { ZUGANG, pruefeZugang, rufeFuer } from './anwendung.mjs';
import { gleicheAb, pruefeEintrag, schickeSchritt, vorgangVon } from './akte.mjs';
import { protokollwerkzeug, URKUNDE } from './protokoll.mjs';
import { bietetAn, mitUnbekanntemSchluessel } from './vorgaenge.mjs';

const GUT = { unterschrieben: true };

const MEHRDEUTIG = ['schnittstelle.nummer-mehrdeutig', 'Haben zwei Aussteller dieselbe Nummer vergeben, ergibt sie allein conflict. Mit issuer und mit dem Prüfcode ist die Anfrage eindeutig', '10, Abschnitt 3; 07, Abschnitt 5, Punkt 4'];
const GRUND = ['schnittstelle.widerruf-grund', 'Ein Widerruf gilt auch dann, wenn sein Grund unbrauchbar ist', '07, Abschnitt 6'];
const ERSETZT = ['schnittstelle.nachweis-ersetzt', 'Ein richtig unterschriebener Nachweis steht an der Stelle des ungeprüften, ein bekannter Widerruf bleibt', '07, Abschnitt 5, Punkt 4; 05, Abschnitt 12'];
const LEER = ['schnittstelle.leere-angaben', 'Ein Nachweis ohne Angaben behält claims als leeres Objekt', '07, Abschnitt 4'];
const AUSSTELLEN = ['schnittstelle.ausstellen-ohne-angaben', 'Stellt die geprüfte Seite einen Nachweis ohne Angaben aus, ist claims ein leeres Objekt', '07, Abschnitt 4; 05, Abschnitt 12'];

/** Hier führt der Staat des Ausstellers das Protokoll. issues nennt keine Angaben, claims bleibt also leer. */
const BESCHEINIGUNG = {
  type: 'pruefung.example:bescheinigung', version: 1, title: 'Bescheinigung', category: 'test', roles: { antragsteller: { title: 'Antragsteller' }, aussteller: { title: 'Aussteller' } }, opener: 'antragsteller', host: 'aussteller',
  states: { offen: { title: 'Offen' }, erledigt: { title: 'Erledigt', final: true } },
  actions: {
    open: { title: 'Beantragen', to: 'offen' }, ausstellen: { title: 'Ausstellen', by: ['aussteller'], from: ['offen'], to: 'erledigt', issues: { kind: 'certificate', title: 'Bescheinigung', subject: 'antragsteller' } },
    schliessen: { title: 'Schließen', by: ['antragsteller', 'aussteller'], from: ['offen'], to: 'erledigt' },
  },
};

export async function pruefeSchnittstelle(u) {
  const { bericht: b } = u;
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  b.gruppe('Nachweise über die Schnittstelle für eigene Programme');
  if (!u.optionen.schnittstelle) return b.lasseAus([ZUGANG, MEHRDEUTIG, GRUND, ERSETZT, LEER, AUSSTELLEN], 'Kapitel 10 ist freiwillig. Bietet dein Server die Schnittstelle an, nenne sie mit --schnittstelle.');
  const rufe = rufeFuer(u);

  // Er ist ein Teilnehmer, für den die Anwendung handelt. So darf sie die Nachweise auf jeden Fall lesen.
  const inhaber = await pruefeZugang(u);
  if (!inhaber) return b.lasseAus([MEHRDEUTIG, GRUND, ERSETZT, LEER, AUSSTELLEN], 'Ohne Zugang zur Schnittstelle geht es nicht weiter.');

  const { kind: _kind, ...subjekt } = inhaber;
  const heute = schreibDatum(Date.now() / 1000);
  const stelleAus = (von, zusatz = {}) => von.stelleAus({ art: 'certificate', titel: 'Bescheinigung der Prüfung', aussteller: von.amt, inhaber: subjekt, angaben: { zweck: 'Prüfung' }, von: heute, ...zusatz });
  const stelleZu = async (p, von, jws, was) => u.erwarte(p, await u.sende(von, 'credential.issue', { credential: jws }), null, { ...GUT, was });
  /** Widerruft einen Nachweis des Fremdstaats mit einer Nachricht. Danach gibt dessen Endpunkt keine Auskunft mehr, es zählt nur der gespeicherte Stand. */
  const widerrufe = async (p, id, was, zusatz = {}) => {
    u.ohneAuskunft.add(id);
    Object.assign(f.ausgestellt.get(id), { status: 'revoked', geaendert: Math.floor(Date.now() / 1000) });
    const x = await u.sende(f, 'credential.status', { status: f.statusauskunft(id), ...zusatz });
    u.erwarte(p, x, null, { ...GUT, was });
    p.gleich(x.ergebnis.known, true, `${was}: known`);
  };
  const lies = async (p, nummer, was, parameter) => {
    const x = await rufe(`credentials/${nummer}`, { parameter });
    p.wahr(x.status === 200, `${was}: erwartet Status 200, erhalten ${x.beschreibung}.`);
    const { credential } = x.wert;
    // Ob hier das JWS oder sein Inhalt steht, sagt der Text nicht.
    const inhalt = typeof credential === 'string' ? zerlege(credential).inhalt : credential;
    p.wahr(typeof inhalt === 'object' && inhalt !== null, `${was}: credential fehlt in der Antwort.`);
    return { ...x.wert, inhalt };
  };

  await b.pruefe(...MEHRDEUTIG, async (p) => {
    const id = uuid();
    const beide = [[a, 'Vom Prüfstaat'], [f, 'Vom Fremdstaat']].map(([von, titel]) => ({ von, titel, jws: stelleAus(von, { id, titel }) }));
    for (const { von, titel, jws } of beide) await stelleZu(p, von, jws, titel);
    const x = await rufe(`credentials/${id}`);
    p.wahr(x.status === 409 && x.wert?.error?.code === 'conflict', `Die Nummer allein: erwartet Status 409 mit conflict, erhalten ${x.beschreibung}.`);
    p.leer(u.spez.schemata.pruefe('responses#error', ohneNull(x.wert)), 'Form des Fehlers');
    for (const { von, titel, jws } of beide) {
      for (const [was, nummer, parameter] of [[`${titel}, mit issuer`, id, { issuer: von.id }], [`${titel}, mit Prüfcode`, jws]]) {
        const y = await lies(p, nummer, was, parameter);
        p.gleich(y.inhalt.issuer?.state, von.id, `${was}: issuer.state`);
        p.gleich(y.inhalt.title, titel, `${was}: title`);
        p.gleich(y.authentic, true, `${was}: authentic`);
        p.gleich(y.status, 'valid', `${was}: status`);
      }
    }
  });

  await b.pruefe(...GRUND, async (p) => {
    const falsch = [];
    for (const [was, zusatz] of [['ohne Grund', {}], ['1001 Zeichen', { reason: 'x'.repeat(1001) }], ['Zahl statt Text', { reason: 5 }], ['Liste statt Text', { reason: ['Falsche Angaben'] }], ['Objekt statt Text', { reason: { text: 'Falsche Angaben' } }]]) {
      const jws = stelleAus(f);
      const { id } = zerlege(jws).inhalt;
      await stelleZu(p, f, jws, `${was}, Nachweis`);
      await widerrufe(p, id, was, zusatz);
      const { status } = await lies(p, id, was);
      if (status !== 'revoked') falsch.push(`${was}: Der Status ist danach ${JSON.stringify(status)}.`);
    }
    p.leer(falsch, 'Der Widerruf ging verloren');
  });

  const werkzeug = protokollwerkzeug(u);
  await b.pruefe(...ERSETZT, async (p) => {
    if (!werkzeug || !bietetAn(u, 'cases.generic')) p.auslassen('Der Staat nennt die Fähigkeit cases.generic nicht. Ein ungeprüfter Nachweis kann nur aus einem Vorgang stammen.');
    const { eintrag, sende } = werkzeug;
    const [vorgang, id] = [uuid(), uuid()];
    const teil = { vorgang, typ: URKUNDE.type, rolle: 'aussteller', fuer: f.amt };
    const parties = { aussteller: [f.beteiligter(f.amt)], inhaber: [{ state: u.ziel.id, ...inhaber }] };
    const e1 = eintrag(f, f.schritt({ ...teil, aktion: 'open', title: 'Urkunde der Prüfung', parties, definition: URKUNDE }), { status: 'offen' });
    u.erwarte(p, await sende(e1, f), null, { ...GUT, was: 'erster Eintrag' });
    const ungeprueft = mitUnbekanntemSchluessel(f, stelleAus(f, { id, titel: 'Ungeprüft', vorgang }));
    const basis = { seq: 1, digest: pruefsumme(e1) };
    u.erwarte(p, await sende(eintrag(f, f.schritt({ ...teil, aktion: 'ausstellen', daten: { credential: ungeprueft }, basis }), { seq: 2, prev: basis.digest, status: 'erledigt' }), f), null, { ...GUT, was: 'Eintrag mit unbekanntem Schlüssel' });
    await widerrufe(p, id, 'Widerruf des ungeprüften');
    p.wahr((await lies(p, id, 'vor dem Ersatz')).authentic !== true, 'Der Nachweis gilt als echt, obwohl sich seine Unterschrift nicht prüfen lässt.');
    await stelleZu(p, f, stelleAus(f, { id, titel: 'Richtig unterschrieben' }), 'richtig unterschriebener Nachweis');
    const danach = await lies(p, id, 'nach dem Ersatz');
    p.gleich(danach.inhalt.title, 'Richtig unterschrieben', 'title danach');
    p.gleich(danach.authentic, true, 'authentic danach');
    p.gleich(danach.status, 'revoked', 'status danach');
  });

  await b.pruefe(...LEER, async (p) => {
    const jws = stelleAus(f, { angaben: {} });
    await stelleZu(p, f, jws, 'Nachweis ohne Angaben');
    const { inhalt } = await lies(p, zerlege(jws).inhalt.id, 'Nachweis ohne Angaben');
    p.wahr(gleich(inhalt.claims, {}), `claims: erwartet {}, erhalten ${JSON.stringify(inhalt.claims)}.`);
  });

  await b.pruefe(...AUSSTELLEN, async (p) => {
    if (!bietetAn(u, 'cases.generic')) p.auslassen('Der Staat nennt die Fähigkeit cases.generic nicht.');
    const s = f.schritt({
      vorgang: uuid(), typ: BESCHEINIGUNG.type, aktion: 'open', rolle: 'antragsteller', fuer: f.person, title: 'Bescheinigung der Prüfung',
      parties: { antragsteller: [f.beteiligter(f.person)], aussteller: [{ state: u.ziel.id, ...inhaber }] }, definition: BESCHEINIGUNG,
    });
    const vorgang = vorgangVon(s);
    const e1 = await schickeSchritt(u, f, s);
    u.erwarte(p, e1, null, { ...GUT, was: 'Antrag' });
    pruefeEintrag(p, e1, { seq: 1, status: 'offen' });
    const x = await rufe(`cases/${vorgang}/actions`, { daten: { action: 'ausstellen', data: {}, seq: 1, step: uuid() } });
    if (x.wert?.error?.code === 'not_allowed') p.auslassen(`Der Anwendung fehlt eine Befugnis: ${x.beschreibung}. Sie braucht ${BESCHEINIGUNG.type}.ausstellen und credential.issue.`);
    p.wahr(x.status === 201, `Ausstellen: erwartet Status 201, erhalten ${x.beschreibung}.`);
    // Der Eintrag kann schon zugestellt sein. Deshalb fragt der Fremdstaat ausdrücklich ab Nummer 1.
    const abgleich = await gleicheAb(u, f, vorgang, { nach: 1 });
    const letzter = abgleich.ergebnis?.entries?.at(-1);
    p.wahr(letzter !== undefined, 'case.sync liefert keinen Eintrag mit dem Nachweis.');
    const { data } = zerlege(zerlege(letzter).inhalt.step).inhalt;
    const { claims } = zerlege(data.credential).inhalt;
    p.wahr(gleich(claims, {}), `claims: erwartet {}, erhalten ${JSON.stringify(claims)}.`);
    p.wahr(abgleich.eintragsfehler === undefined, `Beim Nachrechnen fällt der Eintrag durch: ${abgleich.eintragsfehler}`);
  });
}
