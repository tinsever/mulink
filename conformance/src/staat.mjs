// Ein Staat im Speicher, gebaut nur nach der Spezifikation. Er dient als Prüfstaat gegenüber dem geprüften Server,
// als Empfänger beim Nachstellen der Beispiele und in den Tests als Gegenstelle.
import {
  TOLERANZ, Verstoss, gleich, istStaatskennung, istTeilnehmeradresse, istUuid, istVereinbar, liesDatum, liesZeit, lokalerTeil, schreibZeit, staatVon, staatskennung, uuid,
} from './werte.mjs';
import { liesJson, liesUtf8, ohneNull } from './json.mjs';
import { pruefeMitAkte, schluesselpaar, unterschreibe, zerlege } from './jws.mjs';
import { pruefeAkte, verlaengere } from './akte.mjs';
import { fortsetzung, pruefeProfil } from './auffinden.mjs';
import { neuerStand, ohneFremdeAdressen, protokollfuehrer, pruefeAufbauNachweis, pruefeAufbauSchritt, pruefeBeschreibung, pruefeDateien, pruefeFremdeAdressen, pruefeNachweisImSchritt, werteAus } from './vorgang.mjs';
import { KUERZEL } from './spezifikation.mjs';
import { pruefsumme } from './werte.mjs';

const TYPFORM = /^([a-z0-9-]+(\.[a-z0-9-]+)+:)?[a-z][a-z0-9_.-]*$/;
const VORSTELLUNG = ['link.request', 'link.accept', 'state.updated'];
/** expires liegt höchstens so viele Sekunden nach time (Kapitel 04, Abschnitt 1). */
export const HOECHSTE_LAUFZEIT = 60 * 86400;
const istObjekt = (w) => typeof w === 'object' && w !== null && !Array.isArray(w);

export const themaPasst = (muster, thema) => muster === '*' || muster === thema || (muster.endsWith('.*') && thema.startsWith(muster.slice(0, -1)));

/** Eine amtliche Art, ausgestellt von jemandem, der keine Behörde ist (07, Abschnitt 4) */
const istAngemasst = (c) => ['visa', 'passport', 'identity', 'citizenship', 'accreditation'].includes(c.kind) && !['state', 'institution', undefined].includes(c.issuer.kind);

export class Staat {
  /**
   * @param {object} o
   * @param {Set<string>} [o.ausnahmen] Regeln, die dieser Staat absichtlich nicht befolgt. Nur für Gegenproben.
   * @param {(adresse: string) => Promise<object>} [o.aufloesen] findet einen fremden Staat
   */
  constructor(o) {
    this.spez = o.spez;
    this.schemata = o.spez.schemata;
    this.uhr = o.uhr ?? (() => Math.floor(Date.now() / 1000));
    this.name = o.name;
    this.adresse = o.adresse;
    this.endpunkte = o.endpunkte ?? { inbox: `https://${o.adresse}/mulink/inbox` };
    this.maxBytes = o.maxBytes ?? 4194304;
    this.ausnahmen = o.ausnahmen ?? new Set();
    this.aufloesen = o.aufloesen ?? (async () => {
      throw new Verstoss('unavailable', 'Nicht erreichbar.');
    });
    this.vorbereiten = o.vorbereiten ?? ((w) => w);
    this.vorbereitenNachweis = o.vorbereitenNachweis ?? ((w) => w);
    this.stamm = o.stamm ?? schluesselpaar();
    this.id = staatskennung(this.stamm.oeffentlich);
    this.paare = new Map();
    this.status = 'active';
    this.revision = o.revision ?? 1;
    this.faehigkeiten = o.faehigkeiten ?? [];
    this.partner = new Map();
    // Schlüsselakten von Staaten, mit denen keine Verbindung besteht. Sie stehen als Verfasser in Einträgen.
    this.bekannte = new Map();
    this.nachrichten = new Map();
    this.teilnehmer = new Map();
    this.vorgaenge = new Map();
    this.zurueckgezogen = new Set();
    this.post = new Map();
    this.ereignisse = new Map();
    this.eigeneEreignisse = [];
    // Schlüssel ist Aussteller und Nummer, erst beide zusammen sind eindeutig (07, Abschnitt 5).
    this.nachweise = new Map();
    this.ausgestellt = new Map();
    this.warteschlange = Promise.resolve();
    if (o.akte) {
      this.akte = o.akte;
      for (const [kid, paar] of Object.entries(o.paare)) this.paare.set(kid, paar);
      this.kid = Object.keys(o.paare)[0];
    } else {
      this.akte = [];
      this.stelleSchluesselAuf(o.schluessel ?? ['k1']);
    }
    this.neuerTeilnehmer({ lokal: 'state', name: o.name, adresse: 'staat', art: 'state' });
  }

  // Schlüssel und Profil

  /** Schreibt den ersten Eintrag der Akte. Alle Schlüssel gelten seit zwei Tagen. */
  stelleSchluesselAuf(namen) {
    const seit = schreibZeit(this.uhr() - 2 * 86400);
    const eintraege = namen.map((kid) => {
      this.paare.set(kid, schluesselpaar());
      return { kid, public: this.paare.get(kid).text, status: 'active', since: seit };
    });
    this.kid = namen[0];
    this.akte = verlaengere([], { staat: this.id, zeit: seit, stamm: this.stamm, schluessel: eintraege });
  }

  /** Nächster Eintrag der Akte. `aendern` bekommt eine Kopie der Schlüsselliste und liefert die neue. */
  verlaengerteAkte(aendern, { neuerStamm, zeit = this.uhr() } = {}) {
    const letzter = zerlege(this.akte.at(-1)).inhalt;
    const jetzt = schreibZeit(zeit);
    return verlaengere(this.akte, { staat: this.id, zeit: jetzt, stamm: this.stamm, neuerStamm, schluessel: aendern(structuredClone(letzter.keys), jetzt), digest: pruefsumme(this.akte.at(-1)) });
  }

  inhaltProfil(zusatz = {}) {
    return {
      mulink: '1.0', id: this.id, revision: this.revision, time: schreibZeit(this.uhr()), status: this.status, address: this.adresse, name: this.name, language: 'de',
      endpoints: this.endpunkte, capabilities: this.faehigkeiten, limits: { maxMessageBytes: this.maxBytes }, peers: [], keyLog: this.akte, ...zusatz,
    };
  }

  profil(zusatz = {}, { kid = this.kid } = {}) {
    return this.unterschreibe('profile', this.inhaltProfil(zusatz), kid);
  }

  hosteintrag(zusatz = {}) {
    return { id: this.id, address: this.adresse, name: this.name, profile: this.profil(), ...zusatz };
  }

  unterschreibe(typ, inhalt, kid = this.kid, zusatz = {}) {
    return unterschreibe(typ === 'JWT' ? typ : `mulink-${typ}+jws`, inhalt, `${this.id}#${kid}`, this.paare.get(kid), zusatz);
  }

  // Teilnehmer

  neuerTeilnehmer({ lokal = lokalerTeil(), name, adresse, art = 'person', status = 'active', listed = true, id = `${this.id}.${lokal}`, ...rest }) {
    const t = { id, name, adresse: `${adresse}@${this.adresse}`, art, status, listed, ...rest };
    this.teilnehmer.set(t.id, t);
    return t;
  }

  kurzform = (t) => ({ id: t.id, name: t.name, address: t.adresse, kind: t.art });
  beteiligter = (t) => ({ state: staatVon(t.id), id: t.id, name: t.name, address: t.adresse, kind: t.art });
  handelnder = (t) => ({ id: t.id, name: t.name, address: t.adresse });

  teilnehmerprofil(t) {
    return this.unterschreibe('entity', { mulink: '1.0', id: t.id, state: this.id, address: t.adresse, kind: t.art, name: t.name, status: t.status, listed: t.listed, time: schreibZeit(this.uhr()) });
  }

  // Nachrichten schreiben

  nachricht(an, typ, body, { id = uuid(), zeit = this.uhr(), ablauf = zeit + 30 * 86400, kid = this.kid, kopf = {}, ...felder } = {}) {
    return this.unterschreibe('message', { mulink: '1.0', id, type: typ, from: this.id, to: an, time: schreibZeit(zeit), expires: schreibZeit(ablauf), body, ...felder }, kid, kopf);
  }

  /** Wird für jede Nachricht gerufen, die dieser Staat von sich aus verschickt. Unterklassen stellen sie zu. */
  aussenden() {}

  // Nachrichten annehmen

  regel(name, erfuellt, code, text, extra) {
    if (!erfuellt && !this.ausnahmen.has(name)) throw new Verstoss(code, text, extra);
  }

  /** Verarbeitet eine Anfrage an den Posteingang (Kapitel 04, Abschnitt 3). */
  empfange(anfrage) {
    const ergebnis = this.warteschlange.then(() => this.verarbeiteAnfrage(anfrage));
    this.warteschlange = ergebnis.catch(() => {});
    return ergebnis;
  }

  async verarbeiteAnfrage({ methode = 'POST', bytes }) {
    let kontext;
    try {
      kontext = await this.teilA(methode, bytes);
    } catch (e) {
      return this.einfacherFehler(e instanceof Verstoss ? e : new Verstoss('internal', 'Fehler beim Verarbeiten.'));
    }
    const { nachricht, teile, partner } = kontext;
    try {
      const { ergebnis, jws } = await this.teilB(nachricht, teile, partner);
      return { status: 200, koerper: { receipt: jws ?? this.quittung(nachricht, teile, 'accepted', ergebnis) } };
    } catch (e) {
      if (!(e instanceof Verstoss)) return this.einfacherFehler(new Verstoss('internal', 'Fehler beim Verarbeiten.'));
      const fehler = this.fehlerobjekt(e);
      return { status: KUERZEL[e.code]?.[0] ?? 422, koerper: { receipt: this.quittung(nachricht, teile, 'rejected', e.ergebnis ?? {}, fehler) } };
    }
  }

  fehlerobjekt(e) {
    return { code: e.code, message: e.message, temporary: KUERZEL[e.code]?.[1] ?? false, ...(e.details ? { details: e.details } : {}) };
  }

  einfacherFehler(e) {
    return { status: KUERZEL[e.code]?.[0] ?? 400, koerper: { error: this.fehlerobjekt(e) } };
  }

  inhaltQuittung(nachricht, teile, status, result, error) {
    return { mulink: '1.0', message: nachricht.id, digest: teile.digest, from: this.id, to: nachricht.from, time: schreibZeit(this.uhr()), status, result, ...(error ? { error } : {}) };
  }

  quittung(nachricht, teile, status, result, error) {
    const jws = this.unterschreibe('receipt', this.inhaltQuittung(nachricht, teile, status, result, error));
    if (status === 'accepted') this.nachrichten.set(`${nachricht.from}|${nachricht.id}`, { digest: teile.digest, jws });
    return jws;
  }

  async teilA(methode, bytes) {
    const jetzt = this.uhr();
    this.regel('methode', methode === 'POST', 'invalid_request', 'Der Posteingang nimmt nur POST an.');
    this.regel('groesse', bytes.length <= this.maxBytes, 'too_large', 'Die Anfrage ist zu groß.');
    let koerper;
    try {
      koerper = liesJson(liesUtf8(bytes)).wert;
    } catch {
      throw new Verstoss('invalid_request', 'Der Körper ist kein JSON.');
    }
    if (!istObjekt(koerper) || !('message' in koerper)) throw new Verstoss('invalid_request', 'message fehlt.');
    const teile = zerlege(koerper.message, 'mulink-message+jws', this.ausnahmen);
    const n = ohneNull(teile.inhalt);
    this.regel('version', istVereinbar(n.mulink), 'unsupported', 'Diese Protokollversion ist nicht vereinbar.');
    this.regel('form', istUuid(n.id) && istStaatskennung(n.from) && typeof n.type === 'string' && n.type.length <= 100 && TYPFORM.test(n.type), 'invalid_request', 'id, from oder type hat nicht die richtige Form.');
    const zeit = liesZeit(n.time);
    const ablauf = liesZeit(n.expires);
    this.regel('zeitform', zeit !== null && ablauf !== null, 'invalid_request', 'time oder expires ist kein Zeitpunkt.');
    this.regel('koerperform', istObjekt(n.body), 'invalid_request', 'body ist kein Objekt.');
    this.regel('laufzeit', zeit === null || ablauf === null || ablauf - zeit <= HOECHSTE_LAUFZEIT, 'invalid_request', 'expires liegt mehr als 60 Tage nach time.');
    this.regel('empfaenger', n.to === this.id, 'unknown_recipient', 'Diesen Staat gibt es hier nicht.');
    if (this.status === 'closed') throw new Verstoss('not_connected', 'Dieser Staat ist geschlossen.');
    if (this.status === 'moved') throw new Verstoss('unavailable', 'Dieser Staat ist umgezogen.');
    this.regel('zukunft', zeit === null || zeit <= jetzt + TOLERANZ, 'invalid_request', 'time liegt in der Zukunft.');
    this.regel('ablauf', ablauf === null || ablauf >= jetzt, 'expired', 'Die Nachricht ist abgelaufen.');
    if (!istObjekt(n.body)) n.body = {};
    if (VORSTELLUNG.includes(n.type)) await this.pruefeVorstellung(n);
    const partner = this.partner.get(n.from);
    if (!partner) throw new Verstoss('not_connected', 'Es besteht keine Verbindung.');
    try {
      pruefeMitAkte(teile, partner.akte, zeit ?? jetzt, !this.ausnahmen.has('widerruf'));
    } catch (e) {
      if (e.code === 'unknown_key' && !this.ausnahmen.has('nachladen') && (partner.abrufe ?? 0) < 5) {
        await this.ladeNeu(partner);
        pruefeMitAkte(teile, partner.akte, zeit ?? jetzt, true);
      } else if (!this.ausnahmen.has(e.code === 'unknown_key' ? 'schluessel' : 'unterschrift')) throw e;
    }
    return { nachricht: n, teile, partner };
  }

  /** Lädt das Profil eines bekannten Staates neu, höchstens fünfmal. Ein Fehler ändert nichts. */
  async ladeNeu(partner) {
    partner.abrufe = (partner.abrufe ?? 0) + 1;
    try {
      this.uebernimmProfil(partner, await this.aufloesen(partner.profil.address));
    } catch {
      // Es bleibt beim alten Stand (03, Abschnitt 3, Auffrischen).
    }
  }

  uebernimmProfil(partner, neu) {
    if (this.ausnahmen.has('akte-fortsetzung')) Object.assign(partner, neu);
    else Object.assign(partner, fortsetzung(partner, neu));
  }

  async pruefeVorstellung(n) {
    if (this.ausnahmen.has('profil-spaet') && n.type !== 'link.request' && !this.partner.has(n.from)) throw new Verstoss('not_connected', 'Es besteht keine Verbindung.');
    // Fehlt das Profil, ergibt schon das Lesen invalid_request.
    const neu = pruefeProfil(n.body.profile, { schemata: this.schemata, vorbereiten: this.vorbereiten });
    if (neu.profil.id !== n.from) throw new Verstoss('invalid_signature', 'Das Profil gehört einem anderen Staat.');
    let partner = this.partner.get(n.from);
    if (!partner && n.type !== 'link.request') throw new Verstoss('not_connected', 'Es besteht keine Verbindung.');
    // Ein veraltetes Profil ändert nichts. Auch eine andere Adresse darin wird nicht abgerufen.
    if (partner && !this.ausnahmen.has('akte-fortsetzung') && fortsetzung(partner, neu) !== neu && !this.ausnahmen.has('veraltetes-abrufen')) return;
    if ((!partner || partner.profil.address !== neu.profil.address) && !this.ausnahmen.has('adresse')) {
      const dort = await this.aufloesen(neu.profil.address).catch((e) => {
        throw e.code === 'unavailable' && this.ausnahmen.has('nichts-endgueltig') ? new Verstoss('not_found', e.message) : e;
      });
      if (dort.profil.id !== n.from) throw new Verstoss('invalid_signature', 'Unter dieser Adresse meldet sich ein anderer Staat.');
    }
    if (!partner) {
      partner = { id: n.from, stand: null, abos: new Set(), meineAbos: new Set(), ...neu };
      this.partner.set(n.from, partner);
    }
    this.uebernimmProfil(partner, neu);
  }

  async teilB(n, teile, partner) {
    this.regel('gesperrt', partner.stand !== 'blocked', 'blocked', 'Der Absender ist gesperrt.');
    const bekannt = Object.hasOwn(BEHANDLUNG, n.type) && (BEHANDLUNG[n.type][0] === null || this.kann(BEHANDLUNG[n.type][0]));
    this.regel('nachrichtentyp', bekannt, 'unsupported', 'Diesen Nachrichtentyp gibt es hier nicht.');
    if (!bekannt) return { ergebnis: {} };
    if (!n.type.startsWith('link.') && n.type !== 'state.updated') this.regel('verbindung', partner.stand === 'connected', 'not_connected', 'Es besteht keine Verbindung.');
    const frueher = this.nachrichten.get(`${n.from}|${n.id}`);
    if (frueher && !this.ausnahmen.has('wiederholung')) {
      if (frueher.digest === teile.digest) return { jws: frueher.jws };
      this.regel('kennung-doppelt', false, 'conflict', 'Diese Kennung gehört schon zu einer anderen Nachricht.');
    }
    // Ein unbrauchbarer thread zählt wie ein fehlender (Kapitel 06, Abschnitt 1).
    if (n.type === 'mail.send' && istObjekt(n.body.mail) && !istUuid(n.body.mail.thread)) delete n.body.mail.thread;
    if (this.schemata.kennt(`message#${n.type}`)) {
      // Ein unbrauchbarer Grund hält eine Auskunft nicht auf (07, Abschnitt 6). Das Schema beschreibt nur, was ein Sender schreibt.
      const { reason: _grund, ...ohneGrund } = n.body;
      const uebergehtGrund = n.type === 'credential.status' && !this.ausnahmen.has('grund-streng');
      const verstoesse = this.schemata.pruefe(`message#${n.type}`, uebergehtGrund ? ohneGrund : n.body);
      this.regel('koerper', verstoesse.length === 0, 'invalid_data', verstoesse.join(' '), { details: { field: /^(\S+)/.exec(verstoesse[0] ?? '')?.[1] } });
    }
    const tu = BEHANDLUNG[n.type][1];
    return { ergebnis: await (typeof tu === 'string' ? this[tu] : tu).call(this, n.body, partner, n) };
  }

  kann(faehigkeit) {
    if (faehigkeit === 'vorgang') return this.faehigkeiten.some((f) => f.id === 'cases.generic' || this.spez.arten.has(`${f.id}@1`));
    return this.faehigkeiten.some((f) => f.id === faehigkeit);
  }

  // Verbinden (Kapitel 03, Abschnitt 4)

  verbindungsanfrage(_body, partner) {
    if (partner.stand === 'connected') return { link: 'connected' };
    if (partner.stand === 'requested') {
      partner.stand = 'connected';
      this.aussenden(partner.id, 'link.accept', { address: this.adresse, profile: this.profil() });
      return { link: 'connected' };
    }
    partner.stand = 'invited';
    return { link: 'pending' };
  }

  nimmAn(id) {
    const partner = this.partner.get(id);
    partner.stand = 'connected';
    this.aussenden(id, 'link.accept', { address: this.adresse, profile: this.profil() });
  }

  annahme(_body, partner) {
    this.regel('annahme', ['requested', 'connected'].includes(partner.stand), 'invalid_transition', 'Es gibt keine offene Anfrage.');
    partner.stand = 'connected';
    return { link: 'connected' };
  }

  ablehnung(_body, partner) {
    if (partner.stand === 'requested') partner.stand = 'declined';
    return {};
  }

  ende(_body, partner) {
    if (['connected', 'requested', 'invited'].includes(partner.stand)) partner.stand = 'ended';
    return {};
  }

  /** Der Handelnde gehört zum Staat, der unterschreibt (Kapitel 07, Abschnitt 3). */
  pruefeHandelnden(handelnder, staat) {
    this.regel('handelnder', handelnder?.id === undefined || staatVon(handelnder.id) === staat, 'invalid_data', 'actor gehört zu einem anderen Staat.', { details: { field: 'actor' } });
  }

  // Post (Kapitel 06, Abschnitt 1)

  postAnnehmen(body, partner) {
    const { mail, recipients } = body;
    this.pruefeHandelnden(mail.from.actor, partner.id);
    this.regel('post-absender', staatVon(mail.from.id) === partner.id, 'not_allowed', 'Der Absender gehört nicht zu diesem Staat.');
    const anhang = mail.attachments === undefined ? null : pruefeDateien(mail.attachments, new Map(), true);
    this.regel('anhang', anhang === null, 'invalid_data', 'Ein Anhang ist ungültig.', { details: { field: `attachments${anhang}` } });
    this.regel('zeitform', liesZeit(mail.sentAt) !== null, 'invalid_data', 'sentAt ist kein Zeitpunkt.', { details: { field: 'sentAt' } });
    const da = recipients.filter((id) => this.teilnehmer.get(id)?.status === 'active');
    this.regel('post-empfaenger', da.length > 0, 'unknown_recipient', 'Keiner der Empfänger ist hier bekannt.');
    const schluessel = `${partner.id}|${mail.id}`;
    const bisher = this.post.get(schluessel);
    if (!bisher) this.post.set(schluessel, { mail, an: da });
    else bisher.an = [...new Set([...bisher.an, ...da])];
    if (bisher && this.ausnahmen.has('post-neue-empfaenger')) return { delivered: bisher.an.slice(0, 1) };
    const unbekannt = recipients.filter((id) => !da.includes(id));
    return { delivered: da, ...(unbekannt.length > 0 ? { unknown: unbekannt } : {}) };
  }

  // Ereignisse (Kapitel 06, Abschnitte 3 bis 6)

  ereignisAnnehmen(body, partner) {
    this.regel('ereignis-gross', body.event.length <= 1048576, 'too_large', 'Das Ereignis ist zu groß.');
    const teile = zerlege(body.event, 'mulink-event+jws');
    const e = ohneNull(teile.inhalt);
    // data darf bei bekannten Themen falsch sein. Deshalb prüft das Schema hier nur den Rahmen.
    const verstoesse = this.schemata.pruefe('event', { ...e, data: istObjekt(e.data) ? {} : e.data, replaces: e.replaces ?? uuid() });
    if (liesZeit(e.time) === null) verstoesse.push('time ist kein Zeitpunkt.');
    this.regel('ereignis-form', verstoesse.length === 0, 'invalid_data', verstoesse.join(' '));
    this.regel('ereignis-herkunft', e.origin === teile.staat && e.origin === partner.id && staatVon(e.source.id) === e.origin, 'invalid_data', 'Herkunft und Unterzeichner passen nicht zusammen.');
    const amtlich = ['news.announcement', 'diplomacy.treaty', 'state.office', 'economy.statistics', 'trade.sanction'].includes(e.topic);
    const eigenerRueckzug = this.ausnahmen.has('amtlich-rueckzug') ? undefined : this.ereignisse.get(`${e.origin}|${e.replaces}`)?.inhalt;
    this.regel('ereignis-amtlich', !amtlich || ['state', 'institution', undefined].includes(e.source.kind) || (eigenerRueckzug?.topic === e.topic && eigenerRueckzug.source.id === e.source.id), 'invalid_data', 'Amtliches geben nur der Staat und seine Behörden heraus.');
    this.pruefeHandelnden(e.source.actor, partner.id);
    // Für den Staat spricht bei einer Anerkennung nur er selbst. Andere Erklärungen sind Nachrichten und werden trotzdem angenommen (Abschnitt 6).
    if (this.ausnahmen.has('anerkennung-ablehnen') && e.topic === 'diplomacy.recognition' && e.source.id !== `${partner.id}.state`) throw new Verstoss('invalid_data', 'source ist nicht der Staat.');
    pruefeMitAkte(teile, partner.akte, liesZeit(e.time), false);
    const sprichtSelbst = e.source.id === `${partner.id}.state` || this.ausnahmen.has('anerkennung-jeder');
    const betrifftUns = e.topic === 'diplomacy.recognition' && sprichtSelbst && e.data.state === this.id;
    this.regel('abo', e.visibility === 'selected' || betrifftUns || [...partner.meineAbos].some((m) => themaPasst(m, e.topic)), 'rejected_by_policy', 'Dieses Thema ist nicht abonniert.');
    const schluessel = `${e.origin}|${e.id}`;
    const frueher = this.ereignisse.get(schluessel);
    this.regel('ereignis-doppelt', !frueher || frueher.jws === body.event, 'conflict', 'Unter dieser Kennung liegt ein anderes Ereignis.');
    this.ereignisse.set(schluessel, { jws: body.event, inhalt: e });
    return {};
  }

  /** Muster, die dieser Staat niemandem erlaubt. Prüfstaaten setzen hier ihre eigene Regel ein. */
  verweigert = () => false;

  abonnieren(body, partner) {
    const denied = body.topics.filter((t) => this.verweigert(t));
    body.topics.filter((t) => !denied.includes(t)).forEach((t) => partner.abos.add(t));
    return { denied };
  }

  abbestellen(body, partner) {
    body.topics.forEach((t) => partner.abos.delete(t));
    return {};
  }

  // Nachweise (Kapitel 07, Abschnitte 5 und 6)

  findeNachweis(aussteller, id) {
    if (this.ausnahmen.has('nachweis-nur-nummer')) return [...this.nachweise.values()].find((c) => c.inhalt.id === id);
    return this.nachweise.get(`${aussteller}|${id}`);
  }

  merkeNachweis(aussteller, jws, inhalt, geprueft = true) {
    this.nachweise.set(`${aussteller}|${inhalt.id}`, { jws, inhalt, geprueft, status: this.nachweise.get(`${aussteller}|${inhalt.id}`)?.status });
  }

  nachweisAnnehmen(body, partner) {
    this.regel('nachweis-gross', body.credential.length <= 131072, 'too_large', 'Der Nachweis ist zu groß.');
    const teile = zerlege(body.credential, 'mulink-credential+jws');
    const c = ohneNull(teile.inhalt);
    const verstoesse = pruefeAufbauNachweis(this.vorbereitenNachweis(c), this.schemata);
    this.regel('nachweis-form', verstoesse.length === 0, 'invalid_data', verstoesse.join(' '));
    this.regel('nachweis-herkunft', teile.staat === partner.id && c.issuer.state === partner.id && staatVon(c.issuer.id) === partner.id, 'invalid_data', 'Aussteller und Unterzeichner passen nicht zusammen.');
    this.regel('nachweis-amtlich', !istAngemasst(c), 'invalid_data', 'Diese Art stellen nur der Staat und seine Behörden aus.');
    pruefeMitAkte(teile, partner.akte, liesZeit(c.issuedAt), false);
    this.regel('nachweis-inhaber', this.teilnehmer.has(c.subject.id), 'unknown_recipient', 'Den Inhaber gibt es hier nicht.');
    const frueher = this.findeNachweis(partner.id, c.id);
    // Ein ungeprüfter aus einem Vorgang weicht dem richtig unterschriebenen, sein Status bleibt.
    const ersetzt = frueher?.geprueft === false && !this.ausnahmen.has('nachweis-ungeprueft-bleibt');
    this.regel('nachweis-anders', !frueher || ersetzt || gleich(frueher.inhalt, c), 'conflict', 'Unter dieser Nummer liegt ein Nachweis mit anderem Inhalt.');
    if (this.ausnahmen.has('nachweis-reihenfolge') && frueher && JSON.stringify(frueher.inhalt) !== JSON.stringify(c)) throw new Verstoss('conflict', 'Unter dieser Nummer liegt ein anderer Nachweis.');
    if (this.ausnahmen.has('nachweis-nur-bytes') && frueher && frueher.jws !== body.credential) throw new Verstoss('conflict', 'Unter dieser Nummer liegt ein anderer Nachweis.');
    if (!frueher || ersetzt) this.merkeNachweis(partner.id, body.credential, c);
    return {};
  }

  statusAnnehmen(body, partner) {
    this.regel('status-gross', body.status.length <= 16384, 'too_large', 'Die Auskunft ist zu groß.');
    const teile = zerlege(body.status, 'mulink-status+jws');
    const s = ohneNull(teile.inhalt);
    this.regel('status-herkunft', teile.staat === partner.id, 'invalid_signature', 'Die Auskunft hat ein anderer Staat unterschrieben.');
    pruefeMitAkte(teile, teile.staat === partner.id ? partner.akte : this.partner.get(teile.staat).akte, liesZeit(s.checkedAt), true);
    this.regel('status-aussteller', s.issuer === partner.id, 'invalid_data', 'issuer ist ein anderer Staat.');
    const verstoesse = this.schemata.pruefe('credential-status', s);
    this.regel('status-form', verstoesse.length === 0, 'invalid_data', verstoesse.join(' '));
    const c = this.findeNachweis(partner.id, s.credential);
    if (!c) return { known: this.ausnahmen.has('status-unbekannt') };
    if (c.status?.status !== 'revoked' && !(liesZeit(c.status?.checkedAt) > liesZeit(s.checkedAt))) c.status = s;
    return { known: true };
  }

  statusauskunft(id) {
    const c = this.ausgestellt.get(id);
    const abgelaufen = c?.status === 'valid' && c.bis !== null && this.uhr() > c.bis;
    return this.unterschreibe('status', {
      mulink: '1.0', credential: id, issuer: this.id, status: c ? (abgelaufen ? 'expired' : c.status) : 'unknown', checkedAt: schreibZeit(this.uhr()), ...(c ? { changedAt: schreibZeit(c.geaendert) } : {}),
      ...(c?.grund && this.ausnahmen.has('status-grund') ? { reason: c.grund } : {}),
    });
  }

  stelleAus({ id = uuid(), art, titel, aussteller, inhaber, angaben = {}, von, bis, vorgang, ...zusatz }) {
    const jws = this.unterschreibe('credential', {
      mulink: '1.0', id, kind: art, title: titel, issuer: { state: this.id, id: aussteller.id, name: aussteller.name, kind: aussteller.art }, subject: inhaber, claims: angaben, validFrom: von,
      ...(bis ? { validUntil: bis } : {}), issuedAt: schreibZeit(this.uhr()), ...(this.endpunkte.status?.startsWith('https://') ? { statusUrl: this.endpunkte.status } : {}), ...(vorgang ? { case: vorgang } : {}), ...zusatz,
    });
    this.merkeAusgestellt(ohneNull(zerlege(jws).inhalt), vorgang);
    return jws;
  }

  merkeAusgestellt(c, vorgang) {
    const bis = c.validUntil === undefined ? null : liesZeit(c.validUntil) ?? liesDatum(c.validUntil) + 86399;
    this.ausgestellt.set(c.id, { status: 'valid', geaendert: liesZeit(c.issuedAt), bis, vorgang });
  }

  // Vorgänge (Kapitel 05)

  /** Beschreibung für einen neuen Vorgang: Punkt 10 in Abschnitt 6, Punkt 13 in Abschnitt 7 */
  beschreibungFuer(schritt) {
    const eigene = this.spez.arten.get(`${schritt.type}@${schritt.version}`);
    if (!schritt.type.includes(':')) {
      this.regel('vorgangsart', eigene !== undefined, 'unsupported', 'Diese Vorgangsart gibt es hier nicht.');
      if (this.ausnahmen.has('fremde-beschreibung') && schritt.definition) return schritt.definition;
      return eigene ?? [...this.spez.arten.values()][0];
    }
    if (!this.kann('cases.generic')) throw new Verstoss('unsupported', 'Diese Vorgangsart gibt es hier nicht.');
    const d = schritt.definition;
    if (d === undefined) throw new Verstoss('unsupported', 'definition fehlt.');
    const { $schema: _schema, ...gezaehlt } = d;
    this.regel('beschreibung-gross', Buffer.byteLength(JSON.stringify(gezaehlt)) <= 100000, 'too_large', 'Die Beschreibung ist zu groß.', { details: { field: 'definition' } });
    const probleme = pruefeBeschreibung(d, this.schemata);
    if ((d.type !== schritt.type || d.version !== schritt.version)) probleme.push('Die Beschreibung gehört zu einer anderen Vorgangsart.');
    this.regel('beschreibung', probleme.length === 0, 'invalid_data', probleme.join(' '), { details: { field: 'definition' } });
    return d;
  }

  bietetAn(typ) {
    return this.faehigkeiten.some((f) => f.id === typ) || (typ.includes(':') && this.kann('cases.generic'));
  }

  istBeteiligt = (vorgang, staat) => Object.values(vorgang.stand.beteiligte).flat().some((b) => b.state === staat);
  staatenVon = (beteiligte) => [...new Set(Object.values(beteiligte).flat().map((b) => b.state))];

  liesSchritt(jws) {
    const teile = zerlege(jws, 'mulink-step+jws');
    return { teile, schritt: ohneNull(teile.inhalt) };
  }

  /** Verstöße gegen das Schema. definition wird getrennt geprüft, weil sie bei Vorgangsarten des Standards nichts bedeutet. */
  formSchritt({ definition: _definition, ...schritt }, host) {
    return this.schemata.pruefe('step', ohneFremdeAdressen(schritt, host));
  }

  /** Nimmt einen Schritt als Protokollführer auf (Abschnitt 6). Liefert den Eintrag als JWS. */
  nimmSchrittAuf(jws, von) {
    const jetzt = this.uhr();
    const { teile, schritt: s } = this.liesSchritt(jws);
    this.regel('schritt-unterzeichner', teile.staat === von, 'invalid_signature', 'Den Schritt hat ein anderer Staat unterschrieben.');
    const akte = von === this.id ? pruefeAkte(this.akte, this.id) : this.partner.get(von).akte;
    // Ein Schritt ist frisch, bis er im Protokoll steht (Kapitel 02, Abschnitt 5).
    pruefeMitAkte(teile, akte, liesZeit(s.time), !this.ausnahmen.has('schritt-widerrufen'));
    if (!istVereinbar(s.mulink)) throw new Verstoss('unsupported', 'Die Version ist nicht vereinbar.');
    const verstoesse = this.formSchritt(s, this.id);
    if (verstoesse.length > 0) throw new Verstoss('invalid_data', verstoesse.join(' '));
    const aufbau = pruefeAufbauSchritt(s);
    if (aufbau !== null) throw new Verstoss('invalid_data', aufbau);
    this.regel('schritt-verfasser', s.author === teile.staat, 'invalid_data', 'author ist nicht der Unterzeichner.');
    this.pruefeHandelnden(s.actor, teile.staat);
    const vorgang = this.vorgaenge.get(s.case);
    if (vorgang && s.action !== 'open') this.regel('fremder-schritt', this.istBeteiligt(vorgang, von), 'not_found', 'Diesen Vorgang gibt es hier nicht.');
    const vorhanden = vorgang?.eintraege.find((e) => e.schritt.step === s.step && (e.schritt.author === s.author || !this.ausnahmen.has('schritt-verfasserwechsel')));
    if (vorhanden && !this.ausnahmen.has('schritt-doppelt')) {
      const { time: _a, ...x } = vorhanden.schritt;
      const { time: _b, ...y } = s;
      this.regel('schritt-anders', gleich(x, y), 'conflict', 'Diese Schrittkennung gehört schon zu einem anderen Schritt.');
      return vorhanden.jws;
    }
    this.regel('zurueckgezogen', !this.zurueckgezogen.has(`${s.author}|${s.step}`), 'withdrawn', 'Der Schritt wurde zurückgezogen.');
    this.regel('schritt-zukunft', liesZeit(s.time) <= jetzt + TOLERANZ, 'invalid_request', 'time liegt in der Zukunft.');
    this.regel('vorgang-unbekannt', vorgang !== undefined || s.action === 'open', 'not_found', 'Diesen Vorgang gibt es hier nicht.');
    if (vorgang) this.regel('vorgangsart-wechsel', vorgang.type === s.type && vorgang.version === s.version, 'conflict', 'Der Vorgang hat eine andere Vorgangsart.');
    const art = vorgang?.art ?? this.beschreibungFuer(s);
    this.regel('vorgang-doppelt', vorgang === undefined || s.action !== 'open', 'conflict', 'Diesen Vorgang gibt es schon.');
    if (!vorgang) {
      this.regel('vorgangsart', this.bietetAn(s.type), 'unsupported', 'Diese Vorgangsart gibt es hier nicht.');
      const fuehrt = this.fuehrtProtokoll(art, s);
      if (fuehrt === undefined) throw new Verstoss('invalid_data', 'Die Rolle, deren Staat das Protokoll führt, fehlt.');
      this.regel('protokollfuehrer', fuehrt === this.id, 'invalid_request', 'Dieser Staat führt das Protokoll nicht.');
      const staaten = this.staatenVon(s.parties);
      this.regel('dritte', staaten.every((id) => id === this.id || this.partner.get(id)?.stand === 'connected'), 'not_connected', 'Ein beteiligter Staat ist nicht verbunden.');
      const eigene = Object.values(s.parties).flat().filter((b) => b.state === this.id);
      this.regel('eigene-beteiligte', eigene.every((b) => this.teilnehmer.get(b.id)?.status === 'active'), 'unknown_recipient', 'Diesen Beteiligten gibt es hier nicht.');
      const ohneAdresse = pruefeFremdeAdressen(s, this.id);
      this.regel('dritter-ohne-adresse', ohneAdresse === null, 'invalid_data', ohneAdresse, { details: { field: 'parties' } });
    } else if (vorgang.host !== this.id) throw new Verstoss('invalid_request', 'Dieser Staat führt das Protokoll nicht.');
    const aktion = Object.hasOwn(art.actions, s.action) ? art.actions[s.action] : undefined;
    if (!aktion) throw new Verstoss('invalid_transition', `Die Aktion ${s.action} gibt es nicht.`);
    this.regel('angehalten', !vorgang?.angehalten, 'conflict', 'Der Vorgang ist angehalten.');
    const stand = vorgang?.stand ?? neuerStand();
    let basisFehlt = false;
    if (vorgang && aktion.concurrent !== true && !(s.base.seq === stand.kopf.seq && s.base.digest === stand.kopf.digest)) {
      if (this.ausnahmen.has('stand')) basisFehlt = true;
      else throw new Verstoss('conflict', 'Der Schritt bezieht sich auf einen alten Stand.', { ergebnis: this.ausnahmen.has('stand-ergebnis') ? {} : { entries: this.seitDem(vorgang, s.base), head: stand.kopf } });
    }
    const bekannt = this.ausnahmen.has('datei-im-schritt') ? { ...stand, dateien: new Map([...stand.dateien, ...(s.data.anlagen ?? []).filter((d) => d.content).map((d) => [d.digest, d.content])]) } : stand;
    const neu = werteAus(bekannt, this.gelockert(art), basisFehlt ? { ...s, base: stand.kopf } : s);
    if (aktion.issues) this.pruefeNachweis(aktion, s, neu.beteiligte, akte);
    this.pruefeFachlich(s, vorgang, neu);
    const seq = (stand.kopf?.seq ?? 0) + 1;
    const eintrag = this.inhaltEintrag({ mulink: '1.0', case: s.case, type: s.type, version: s.version, host: this.id, seq, prev: stand.kopf?.digest ?? null, time: schreibZeit(jetzt), status: neu.zustand, step: jws });
    const eintragJws = this.unterschreibe('entry', eintrag);
    this.lege({ case: s.case, type: s.type, version: s.version, host: this.id, art }, { jws: eintragJws, seq, digest: pruefsumme(eintragJws), eintrag, schritt: s }, neu);
    for (const staat of this.staatenVon(neu.beteiligte)) if (staat !== this.id && staat !== von) this.aussenden(staat, 'case.entry', { entry: eintragJws });
    return eintragJws;
  }

  /** Einträge nach dem Bezug eines Schritts. Kennt der Verfasser dort eine andere Fassung, beginnt die Liste schon mit dieser Nummer. */
  seitDem(vorgang, { seq, digest }) {
    const andereFassung = vorgang.eintraege.some((e) => e.seq === seq && e.digest !== digest) && !this.ausnahmen.has('stand-fassung');
    return vorgang.eintraege.filter((e) => e.seq > (andereFassung ? seq - 1 : seq)).slice(0, 100).map((e) => e.jws);
  }

  /** Regeln einer Vorgangsart, die über Kapitel 05 hinausgehen. Die Prüfstaaten kennen keine, damit sie auch betrügen können. */
  pruefeFachlich(_schritt, _vorgang, _neu) {}

  /** Stelle für Gegenproben: verändert den Eintrag vor dem Unterschreiben. */
  inhaltEintrag = (eintrag) => eintrag;

  /** Stelle für Gegenproben: eine Vorgangsart mit ausgeschalteten Regeln. */
  gelockert(art) {
    if (![...this.ausnahmen].some((a) => a.startsWith('auswertung-'))) return art;
    const kopie = structuredClone(art);
    for (const a of Object.values(kopie.actions)) {
      if (this.ausnahmen.has('auswertung-rolle') && a.by) a.by = Object.keys(kopie.roles);
      if (this.ausnahmen.has('auswertung-zustand') && a.from) a.from = Object.keys(kopie.states);
      if (this.ausnahmen.has('auswertung-pflichtfeld')) a.fields?.forEach((f) => delete f.required);
      if (this.ausnahmen.has('auswertung-grenzen')) a.fields?.forEach((f) => ['min', 'max'].forEach((g) => delete f[g]));
      if (this.ausnahmen.has('auswertung-pins')) delete a.pins;
      if (this.ausnahmen.has('auswertung-when')) delete a.when;
      if (this.ausnahmen.has('auswertung-resets')) delete a.resets;
    }
    return kopie;
  }

  /** Abschnitt 12, Prüfung */
  pruefeNachweis(aktion, s, beteiligte, akte) {
    let c;
    try {
      const teile = zerlege(s.data.credential, 'mulink-credential+jws');
      c = ohneNull(teile.inhalt);
      const verstoesse = [...pruefeAufbauNachweis(this.vorbereitenNachweis(c), this.schemata), ...pruefeNachweisImSchritt(aktion, s, c, beteiligte)];
      if (teile.staat !== s.author) verstoesse.push('Der Unterzeichner ist nicht der Verfasser.');
      if (verstoesse.length > 0 && !this.ausnahmen.has('nachweis-ungeprueft')) throw new Error(verstoesse.join(' '));
      // Steht der Schlüssel noch nicht in der Akte, hält das den Eintrag nicht auf.
      if (akte && (akte.schluessel.has(teile.schluessel) || this.ausnahmen.has('nachweis-schluessel'))) pruefeMitAkte(teile, akte, liesZeit(c.issuedAt), false);
    } catch (e) {
      throw new Verstoss('invalid_data', `Nachweis: ${e.message}`, { details: { field: 'credential' } });
    }
    this.regel('nachweis-vorgang-amtlich', s.type === 'accreditation' || !istAngemasst(c), 'invalid_data', 'Diese Art stellen nur der Staat und seine Behörden aus.', { details: { field: 'credential' } });
    const da = this.findeNachweis(s.author, c.id);
    this.regel('nachweis-vorgang-doppelt', !da || gleich(da.inhalt, c), 'conflict', 'Unter dieser Nummer liegt ein anderer Nachweis.', { details: { field: 'credential' } });
  }

  lege(kopf, eintrag, stand) {
    const vorgang = this.vorgaenge.get(kopf.case) ?? { ...kopf, eintraege: [], angehalten: null };
    vorgang.eintraege.push(eintrag);
    vorgang.stand = { ...stand, kopf: { seq: eintrag.seq, digest: eintrag.digest } };
    this.vorgaenge.set(kopf.case, vorgang);
    const aktion = vorgang.art.actions[eintrag.schritt.action];
    if (aktion?.issues) {
      const teile = zerlege(eintrag.schritt.data.credential);
      const c = ohneNull(teile.inhalt);
      vorgang.nachweis = c.id;
      if (c.issuer.state === this.id && !this.ausgestellt.has(c.id)) this.merkeAusgestellt(c, vorgang.case);
      if (staatVon(c.subject.id) === this.id && !this.findeNachweis(c.issuer.state, c.id)) this.merkeNachweis(c.issuer.state, eintrag.schritt.data.credential, c, this.akteVon(teile.staat)?.schluessel.has(teile.schluessel) === true);
    }
    if (aktion?.credentialStatus && vorgang.nachweis) {
      const eigener = this.ausgestellt.get(vorgang.nachweis);
      if (eigener) Object.assign(eigener, { status: aktion.credentialStatus, geaendert: this.uhr() });
    }
    return vorgang;
  }

  halteAn(vorgang, code, text) {
    if (vorgang) vorgang.angehalten = text;
    throw new Verstoss(code, text);
  }

  akteVon(staat) {
    return staat === this.id ? pruefeAkte(this.akte, this.id) : this.partner.get(staat)?.akte ?? this.bekannte.get(staat);
  }

  /** Punkte 1 bis 4 aus Abschnitt 7: Eintrag, Unterschrift des Protokollführers, Aufbau des Schritts */
  liesEintrag(jws, absender) {
    const teile = zerlege(jws, 'mulink-entry+jws');
    const e = ohneNull(teile.inhalt);
    if (!istVereinbar(e.mulink)) throw new Verstoss('unsupported', 'Die Version ist nicht vereinbar.');
    const verstoesse = this.schemata.pruefe('entry', e);
    if (liesZeit(e.time) === null) verstoesse.push('time ist kein Zeitpunkt.');
    if (e.host !== teile.staat) verstoesse.push('host ist nicht der Unterzeichner.');
    if (verstoesse.length > 0) throw new Verstoss('invalid_data', verstoesse.join(' '));
    this.regel('eintrag-zukunft', liesZeit(e.time) <= this.uhr() + TOLERANZ, 'invalid_data', 'time liegt in der Zukunft.');
    if (absender !== null) this.regel('eintrag-absender', teile.staat === absender, 'invalid_signature', 'Den Eintrag hat ein anderer Staat unterschrieben.');
    const akte = this.akteVon(teile.staat);
    if (!akte) throw new Verstoss('unknown_key', 'Den Protokollführer kennt dieser Staat nicht.');
    pruefeMitAkte(teile, akte, liesZeit(e.time), false);
    const { teile: st, schritt: s } = this.liesSchritt(e.step);
    const form = this.formSchritt(s, e.host);
    const fehler = form.length > 0 ? form : [pruefeAufbauSchritt(s)].filter((v) => v !== null);
    // Eine fehlende Adresse eines dritten Staates ist hier kein Fehler mehr. Sie prüft nur der Protokollführer (Abschnitt 3).
    if (this.ausnahmen.has('eintrag-adresse') && pruefeFremdeAdressen(s, e.host) !== null) fehler.push(pruefeFremdeAdressen(s, e.host));
    if (s.case !== e.case || s.type !== e.type || s.version !== e.version) fehler.push('Schritt und Eintrag passen nicht zusammen.');
    if (fehler.length > 0) throw new Verstoss('invalid_data', fehler.join(' '));
    this.pruefeHandelnden(s.actor, s.author);
    return { teile, e, st, s };
  }

  /** Punkte 5 und 6. Liefert den Schlüssel des Verfassers, undefined nur in Gegenproben. */
  pruefeVerfasser(st, s) {
    const akte = this.akteVon(s.author);
    this.regel('verfasser', st.staat === s.author, 'invalid_signature', 'Den Schritt hat nicht der Verfasser unterschrieben.');
    const schluessel = akte?.schluessel.get(st.schluessel);
    this.regel('verfasser-ungeklaert', schluessel !== undefined, 'unavailable', 'Der Schlüssel des Verfassers ist hier nicht bekannt.');
    try {
      if (akte) pruefeMitAkte(st, akte, liesZeit(s.time), this.ausnahmen.has('eintrag-frisch'));
    } catch (f) {
      if (this.ausnahmen.has('verfasser-zeit') && f.code === 'unknown_key') throw new Verstoss('unavailable', f.message);
      this.regel('verfasser', this.ausnahmen.has('verfasser-ungeklaert') && f.code === 'unknown_key', f.code, f.message);
    }
    return schluessel;
  }

  /**
   * Übernimmt einen Eintrag (Abschnitt 7).
   * @param {string|null} absender Absender von case.entry, null bei Einträgen aus Quittungen und case.sync
   */
  uebernimmEintrag(jws, absender = null) {
    const { teile, e, st, s } = this.liesEintrag(jws, absender);
    const vorgang = this.vorgaenge.get(e.case);
    let schluessel;
    try {
      schluessel = this.pruefeVerfasser(st, s);
    } catch (f) {
      if (vorgang && this.ausnahmen.has('verfasser-haelt-an')) vorgang.angehalten = f.message;
      throw f;
    }
    const kopf = vorgang?.stand.kopf ?? null;
    // 7. Protokollführer. Ein Fremder erfährt nichts und kann nichts anhalten.
    if (vorgang && vorgang.host !== e.host) {
      if (this.ausnahmen.has('fremder-haelt-an')) this.halteAn(vorgang, 'conflict', 'Diesen Vorgang führt ein anderer Staat.');
      if (e.seq > 1 && !this.istBeteiligt(vorgang, e.host) && !this.ausnahmen.has('fremder-protokollfuehrer')) {
        // Er fragt wie bei einer Lücke nach. Sonst verriete das Schweigen, dass es den Vorgang gibt. Einträge aus der Antwort lösen nichts mehr aus.
        if (absender !== null && !this.ausnahmen.has('fremder-ohne-abgleich')) this.aussenden(e.host, 'case.sync', { case: e.case, after: this.ausnahmen.has('fremder-abgleich-stand') ? kopf.seq : 0 });
        throw new Verstoss('gap', 'Es fehlen frühere Einträge.', { details: { have: 0 } });
      }
      throw new Verstoss('conflict', 'Diesen Vorgang führt ein anderer Staat.');
    }
    // 8. Dieselbe Nummer
    const da = vorgang?.eintraege.find((x) => x.seq === e.seq);
    if (da) {
      if (da.digest === teile.digest || this.ausnahmen.has('zwei-fassungen')) return { seq: e.seq, vorgang };
      this.halteAn(vorgang, 'conflict', `Zu Nummer ${e.seq} gibt es zwei Fassungen.`);
    }
    // 9 und 10. Angehalten, Lücke
    this.regel('angehalten', !vorgang?.angehalten, 'conflict', 'Der Vorgang ist angehalten.');
    if (e.seq !== (kopf?.seq ?? 0) + 1 && !this.ausnahmen.has('luecke')) {
      this.aussenden(teile.staat, 'case.sync', { case: e.case, after: kopf?.seq ?? 0 });
      throw new Verstoss('gap', 'Es fehlen frühere Einträge.', { details: { have: kopf?.seq ?? 0 } });
    }
    // 11. Widerrufener Schlüssel des Verfassers
    if (schluessel?.status === 'revoked') {
      const zeit = liesZeit(e.time);
      const ende = this.ausnahmen.has('widerruf-until') ? schluessel.bis : schluessel.widerruf;
      this.regel('eintrag-nach-widerruf', zeit <= ende + TOLERANZ, 'invalid_signature', 'Der Schlüssel des Verfassers war bei der Aufnahme schon widerrufen.');
      this.regel('eintrag-rueckdatiert', !vorgang || zeit >= liesZeit(vorgang.eintraege.at(-1).eintrag.time) - TOLERANZ, 'invalid_signature', 'Der Eintrag ist älter als der vorige.');
    }
    // 12 bis 16. Kette, Vorgangsart, erster Eintrag
    if (e.prev !== (kopf?.digest ?? null) && !this.ausnahmen.has('kette')) this.halteAn(vorgang, 'conflict', 'Der Eintrag schließt nicht an die Kette an.');
    if (vorgang && (vorgang.type !== e.type || vorgang.version !== e.version)) throw new Verstoss('conflict', 'Der Vorgang hat eine andere Vorgangsart.');
    const art = vorgang?.art ?? this.beschreibungFuer(s);
    if (!vorgang) {
      this.regel('erster-eintrag', s.action === 'open' && this.fuehrtProtokoll(art, s) === e.host, 'invalid_data', 'Der erste Eintrag ist kein gültiger Anfang.');
      this.regel('nicht-beteiligt', this.staatenVon(s.parties ?? {}).includes(this.id), 'not_allowed', 'Dieser Staat ist nicht beteiligt.');
      if (s.author !== this.id) {
        this.regel('vorgangsart', this.bietetAn(s.type), 'unsupported', 'Diese Vorgangsart gibt es hier nicht.');
        const eigene = Object.values(s.parties ?? {}).flat().filter((b) => b.state === this.id);
        this.regel('eigene-beteiligte', eigene.every((b) => this.teilnehmer.get(b.id)?.status === 'active'), 'unknown_recipient', 'Diesen Beteiligten gibt es hier nicht.');
      }
    }
    // 17 bis 20. Auswertung, Nachweis, derselbe Schritt zweimal, fachliche Regeln
    let neu;
    try {
      neu = werteAus(vorgang?.stand ?? neuerStand(), this.gelockert(art), s);
      this.regel('nachrechnen', neu.zustand === e.status, 'conflict', `Der Zustand ist ${neu.zustand} und nicht ${e.status}.`);
      const aktion = art.actions[s.action];
      if (aktion.issues) this.pruefeNachweis(aktion, s, neu.beteiligte, this.akteVon(s.author));
      this.regel('schritt-zweimal', !vorgang?.eintraege.some((x) => x.schritt.step === s.step && (!this.ausnahmen.has('schritt-je-verfasser') || x.schritt.author === s.author)), 'conflict', 'Dieser Schritt steht schon in einem früheren Eintrag.');
      this.pruefeFachlich(s, vorgang, neu);
    } catch (f) {
      this.halteAn(vorgang, f.code ?? 'invalid_data', f.message, f);
    }
    return { seq: e.seq, vorgang: this.lege({ case: e.case, type: e.type, version: e.version, host: e.host, art }, { jws, seq: e.seq, digest: teile.digest, eintrag: e, schritt: s }, neu) };
  }

  /** Stelle für Gegenproben: liest host: "opener" als Rolle, wenn es eine mit diesem Namen gibt. */
  fuehrtProtokoll(art, schritt) {
    return this.ausnahmen.has('opener-als-rolle') && art.roles.opener ? schritt.parties.opener?.[0]?.state : protokollfuehrer(art, schritt);
  }

  /** case.entry: Ist der Schlüssel des Verfassers unbekannt, sucht der Staat ihn einmal und prüft dann noch einmal. */
  async eintragAnnehmen(body, partner) {
    try {
      return { seq: this.uebernimmEintrag(body.entry, partner.id).seq };
    } catch (e) {
      if (e.code !== 'unavailable' || this.ausnahmen.has('verfasser-nicht-suchen')) throw e;
    }
    await this.sucheVerfasser(this.liesSchritt(zerlege(body.entry).inhalt.step).schritt);
    return { seq: this.uebernimmEintrag(body.entry, partner.id).seq };
  }

  /** Lädt das Profil des Verfassers neu oder findet ihn über seine Adresse in parties. */
  async sucheVerfasser(schritt) {
    const partner = this.partner.get(schritt.author);
    if (partner) {
      if ((partner.abrufe ?? 0) < 5) await this.ladeNeu(partner);
      return;
    }
    const beteiligte = schritt.parties ?? this.vorgaenge.get(schritt.case)?.stand.beteiligte ?? {};
    const adresse = Object.values(beteiligte).flat().find((b) => b.state === schritt.author)?.address;
    const gefunden = istTeilnehmeradresse(adresse) && await this.aufloesen(adresse.split('@')[1]).catch(() => null);
    if (gefunden && gefunden.profil.id === schritt.author) this.bekannte.set(schritt.author, gefunden.akte);
  }

  abgleich(body, partner) {
    const vorgang = this.vorgaenge.get(body.case);
    const antwort = {};
    // Rückzug beim falschen Staat (Abschnitt 9). Ein Unbeteiligter erfährt davon nichts.
    if (body.withdraw !== undefined && vorgang && vorgang.host !== this.id && (this.istBeteiligt(vorgang, partner.id) || this.ausnahmen.has('rueckzug-verraet'))) {
      this.regel('rueckzug-fuehrer', false, 'invalid_request', 'Dieser Staat führt das Protokoll nicht.');
    }
    if (body.withdraw !== undefined) {
      const drin = vorgang?.eintraege.some((e) => e.schritt.author === partner.id && e.schritt.step === body.withdraw) ?? false;
      if (!drin && !this.ausnahmen.has('rueckzug')) this.zurueckgezogen.add(`${partner.id}|${body.withdraw}`);
      antwort.withdrawn = !drin;
    }
    if (!vorgang || (!this.istBeteiligt(vorgang, partner.id) && !this.ausnahmen.has('abgleich-fremder'))) return { known: false, entries: [], ...antwort };
    return { known: true, entries: vorgang.eintraege.filter((e) => e.seq > body.after).slice(0, 100).map((e) => e.jws), head: vorgang.stand.kopf, ...antwort };
  }

  vorgangsliste(body, partner) {
    const alle = [...this.vorgaenge.values()].filter((v) => this.istBeteiligt(v, partner.id) || this.ausnahmen.has('liste-fremder')).sort((a, b) => (a.case < b.case ? -1 : 1))
      .filter((v) => body.after === undefined || v.case > body.after);
    const seite = alle.slice(0, 500);
    return { cases: seite.map((v) => ({ case: v.case, seq: v.stand.kopf.seq, digest: v.stand.kopf.digest, host: v.host })), ...(alle.length > 500 ? { next: seite.at(-1).case } : {}) };
  }

  /** Baut einen eigenen Schritt. `fuer` ist der eigene Beteiligte. */
  schritt({ vorgang, typ, version = 1, aktion, rolle, fuer, daten = {}, kid = this.kid, zeit = this.uhr(), step = uuid(), basis, ...zusatz }) {
    return this.unterschreibe('step', {
      mulink: '1.0', case: vorgang, step, type: typ, version, action: aktion, author: this.id, role: rolle, party: fuer.id, actor: this.handelnder(fuer), time: schreibZeit(zeit), base: basis ?? null, data: daten, ...zusatz,
    }, kid);
  }

  // Leseendpunkte

  lies(endpunkt, parameter) {
    const antwort = (koerper) => ({ status: 200, koerper });
    try {
      if (endpunkt === 'entities') {
        const id = parameter.get('id');
        const name = parameter.get('name');
        if (id !== null || name !== null) {
          const t = [...this.teilnehmer.values()].find((x) => (id !== null ? x.id === id : x.adresse === `${name}@${this.adresse}`));
          if (!t) throw new Verstoss('not_found', 'Diesen Teilnehmer gibt es hier nicht.');
          return antwort({ entity: this.teilnehmerprofil(t) });
        }
        const q = (parameter.get('q') ?? '').toLowerCase();
        const alle = [...this.teilnehmer.values()].filter((t) => (this.ausnahmen.has('verzeichnis') || (t.listed && t.status === 'active')) && t.name.toLowerCase().includes(q)).sort((a, b) => (a.id < b.id ? -1 : 1))
          .filter((t) => t.id > (parameter.get('after') ?? ''));
        return antwort({ entities: alle.slice(0, 50).map((t) => this.teilnehmerprofil(t)), ...(alle.length > 50 ? { next: alle[49].id } : {}) });
      }
      if (endpunkt === 'status') {
        const id = parameter.get('id');
        this.regel('status-uuid', istUuid(id), 'invalid_request', 'id ist keine UUID.');
        return antwort({ status: this.statusauskunft(id) });
      }
      if (endpunkt === 'events') {
        const muster = parameter.get('topic') ?? '*';
        const grenze = Math.min(100, Math.max(1, Number(parameter.get('limit') ?? 30) || 30));
        const zurueck = new Set(this.eigeneEreignisse.map((e) => e.inhalt.replaces));
        const alle = this.eigeneEreignisse.filter((e) => (e.inhalt.visibility === 'public' || this.ausnahmen.has('sichtbarkeit')) && !zurueck.has(e.inhalt.id) && themaPasst(muster, e.inhalt.topic)).reverse();
        return antwort({ events: alle.slice(0, grenze).map((e) => e.jws) });
      }
      if (endpunkt === 'jwks') {
        const akte = pruefeAkte(this.akte, this.id);
        return antwort({ keys: [...akte.schluessel.values()].filter((k) => k.status !== 'revoked').map((k) => ({ kty: 'OKP', crv: 'Ed25519', alg: 'EdDSA', use: 'sig', kid: `${this.id}#${k.kid}`, x: k.public })) });
      }
      if (endpunkt === 'definitions') {
        const typ = parameter.get('type');
        const eigene = this.faehigkeiten.map((f) => this.spez.arten.get(`${f.id}@1`)).filter((a) => a !== undefined);
        if (typ === null) return antwort({ definitions: eigene });
        const art = eigene.find((a) => a.type === typ);
        if (!art) throw new Verstoss('not_found', 'Diese Vorgangsart gibt es hier nicht.');
        return antwort(art);
      }
      throw new Verstoss('not_found', 'Diesen Endpunkt gibt es nicht.');
    } catch (e) {
      return this.einfacherFehler(e instanceof Verstoss ? e : new Verstoss('internal', 'Fehler beim Verarbeiten.'));
    }
  }
}

/** Nachrichtentyp, nötige Fähigkeit und Behandlung (Kapitel 04, Abschnitt 9) */
// Namen statt Funktionen, damit abgeleitete Klassen die Methoden überschreiben können.
const BEHANDLUNG = {
  'link.request': [null, 'verbindungsanfrage'],
  'link.accept': [null, 'annahme'],
  'link.decline': [null, 'ablehnung'],
  'link.end': [null, 'ende'],
  'state.updated': [null, (_b, partner) => ({ revision: partner.profil.revision })],
  'case.step': ['vorgang', function (body, partner) { return { entry: this.nimmSchrittAuf(body.step, partner.id) }; }],
  'case.entry': ['vorgang', 'eintragAnnehmen'],
  'case.sync': ['vorgang', 'abgleich'],
  'case.list': ['vorgang', 'vorgangsliste'],
  'mail.send': ['mail', 'postAnnehmen'],
  'event.publish': ['events', 'ereignisAnnehmen'],
  'event.subscribe': ['events', 'abonnieren'],
  'event.unsubscribe': ['events', 'abbestellen'],
  'credential.issue': ['credentials', 'nachweisAnnehmen'],
  'credential.status': ['credentials', 'statusAnnehmen'],
};
