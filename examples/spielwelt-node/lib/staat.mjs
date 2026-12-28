// Der eigene Staat: Schlüssel, Profil, Teilnehmer und die Verbindungen zu anderen (Kapitel 02, 03 und 07).
import { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto';
import { chmodSync, existsSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { Ereignisse } from './ereignisse.mjs';
import { Fehler } from './fehler.mjs';
import { aktePruefen, fortsetzung, lesen, pruefen, schluesselAus, schluesselpaar, TYP, unterschreiben } from './jws.mjs';
import { Nachweise } from './nachweise.mjs';
import { abruf, auffinden, mitParametern, MIB, webadresse } from './netz.mjs';
import { GRENZE, Posteingang } from './posteingang.mjs';
import { Post } from './post.mjs';
import { Schemas } from './schema.mjs';
import { Speicher } from './speicher.mjs';
import { ausJson, base32, feld, heimat, LOKALER_NAME, sha256, staatsadresse, staatskennung, STAAT, TEILNEHMER, teilnehmeradresse, VERSION, zeittext } from './werte.mjs';
import { Versand } from './versand.mjs';
import { Vorgaenge } from './vorgaenge.mjs';

export const SPEZIFIKATION = process.env.SPIELWELT_SPEC ?? fileURLToPath(new URL('../../../spec', import.meta.url));

export class Staat {
  // ---- Anlegen und Öffnen ----

  static anlegen(ordner, { name, adresse, port = 8170, test = false, automatisch = false, beschreibung }, umgebung) {
    if (existsSync(join(ordner, 'staat.sqlite'))) throw new Error(`In ${ordner} gibt es schon einen Staat.`);
    const normal = staatsadresse(adresse ?? '');
    if (!name || !normal) throw new Error('Name und gültige Adresse sind nötig.');
    mkdirSync(ordner, { recursive: true, mode: 0o700 });
    writeFileSync(join(ordner, 'tresor.schluessel'), randomBytes(32), { mode: 0o600 });
    const staat = new Staat(ordner, umgebung);
    staat.test = test;
    chmodSync(join(ordner, 'staat.sqlite'), 0o600);
    staat.speicher.zusammen(() => {
      const stamm = schluesselpaar();
      const { speicher } = staat;
      staat.id = staatskennung(Buffer.from(stamm.oeffentlich, 'base64url'));
      for (const [k, w] of Object.entries({ id: staat.id, name, adresse: normal, port, test, automatisch, beschreibung, status: 'active' })) speicher.merken(k, w);
      staat.#geheimhalten('root', stamm.saat);
      staat.#akteFortsetzen([], stamm);
      staat.#teilnehmerEintragen('state', 'staat', 'state', name);
      staat.profilErneuern();
    });
    staat.schliessen();
    return new Staat(ordner, umgebung);
  }

  constructor(ordner, { uhr = () => Math.floor(Date.now() / 1000), holen, spec = SPEZIFIKATION, ausgabe = () => {} } = {}) {
    this.ordner = ordner;
    this.uhr = uhr;
    this.ausgabe = ausgabe;
    this.speicher = new Speicher(join(ordner, 'staat.sqlite'));
    this.id = this.speicher.einstellung('id');
    this.test = this.speicher.einstellung('test') === true;
    this.schemas = new Schemas(join(spec, 'schemas'), { test: this.test });
    this.arten = Object.fromEntries(
      readdirSync(join(spec, 'types')).map((datei) => JSON.parse(readFileSync(join(spec, 'types', datei), 'utf8'))).map((art) => [art.type, art]),
    );
    this.holen = holen ?? ((url, wahl) => abruf(url, { ...wahl, test: this.test }));
    this.versand = new Versand(this);
    this.posteingang = new Posteingang(this);
    this.vorgaenge = new Vorgaenge(this);
    this.nachweise = new Nachweise(this);
    this.post = new Post(this);
    this.ereignisse = new Ereignisse(this);
    const teile = [this.vorgaenge, this.nachweise, this.post, this.ereignisse];
    /** Nachrichtentyp zu Verarbeitung. Jede bekommt Absender und Körper und liefert `result`. */
    this.empfang = Object.assign({}, this.#verbindungsnachrichten(), ...teile.map((t) => t.empfang));
    /** Nachrichtentyp zu Auswertung der Antwort auf eine eigene Nachricht. */
    this.antworten = Object.assign({}, this.#verbindungsantworten(), ...teile.map((t) => t.antworten));
  }

  schliessen() {
    this.speicher.schliessen();
  }

  get name() { return this.speicher.einstellung('name'); }
  get adresse() { return this.speicher.einstellung('adresse'); }
  get status() { return this.speicher.einstellung('status'); }
  get profil() { return this.speicher.einstellung('profil'); }
  get akte() { return this.speicher.einstellung('akte'); }
  get basis() { return webadresse(this.adresse, this.test); }

  /** Nach einem Umzug handelt nur noch der neue Server (Kapitel 03, Abschnitt 6). */
  handlungsfaehig() {
    if (this.status === 'moved') throw new Fehler('not_connected', 'Dieser Staat ist umgezogen. Hier werden nur noch alte Adressen beantwortet.');
  }

  #nebenbei = new Set();
  /** Startet eine Arbeit, auf die niemand wartet. `fertig` wartet vor dem Schließen auf alle. */
  nebenbei(arbeit) {
    const lauf = arbeit().catch((fehler) => console.error(fehler)).finally(() => this.#nebenbei.delete(lauf));
    this.#nebenbei.add(lauf);
  }
  async fertig() {
    while (this.#nebenbei.size) await Promise.all(this.#nebenbei);
  }

  /** Eine Meldung für den Betreiber. Warnungen bleiben sichtbar, bis er sie erledigt. Mit `einmal` entfallen Wiederholungen bis dahin. */
  melden(text, { warnung = false, beweis, einmal = false } = {}) {
    if (einmal && this.speicher.eine('SELECT 1 FROM meldungen WHERE text = ? AND erledigt = 0', text)) return;
    this.speicher.tun('INSERT INTO meldungen (zeit, warnung, text, beweis) VALUES (?, ?, ?, ?)', this.uhr(), warnung ? 1 : 0, text, beweis ? JSON.stringify(beweis) : null);
    this.ausgabe((warnung ? 'WARNUNG: ' : '') + text);
  }

  #zaehler = new Map();
  /** Einfache Drosselung im Speicher: höchstens `grenze` Aufrufe je Fenster. */
  drossel(wer, grenze, fenster = 60) {
    const abschnitt = Math.floor(this.uhr() / fenster);
    const stand = this.#zaehler.get(wer);
    const zahl = stand?.abschnitt === abschnitt ? stand.zahl + 1 : 1;
    if (this.#zaehler.size > 10000) this.#zaehler.clear();
    this.#zaehler.set(wer, { abschnitt, zahl });
    if (zahl > grenze) throw new Fehler('rate_limited', 'Zu viele Anfragen. Versuche es später erneut.');
  }

  // ---- Eigene Schlüssel (Kapitel 02) ----

  // Geheime Schlüssel liegen verschlüsselt in der Datenbank, der Schlüssel dazu in einer eigenen Datei.
  #geheimhalten(kid, saat) {
    const iv = randomBytes(12);
    const chiffre = createCipheriv('aes-256-gcm', readFileSync(join(this.ordner, 'tresor.schluessel')), iv).setAAD(Buffer.from(kid));
    const inhalt = Buffer.concat([chiffre.update(saat), chiffre.final()]);
    this.speicher.tun('INSERT OR REPLACE INTO schluessel VALUES (?, ?)', kid, Buffer.concat([iv, chiffre.getAuthTag(), inhalt]));
  }

  #geheimnis(kid) {
    const zeile = this.speicher.eine('SELECT geheim FROM schluessel WHERE kid = ?', kid);
    if (!zeile) throw new Error(`Der geheime Schlüssel ${kid} liegt nicht auf diesem Server.`);
    const b = Buffer.from(zeile.geheim);
    const chiffre = createDecipheriv('aes-256-gcm', readFileSync(join(this.ordner, 'tresor.schluessel')), b.subarray(0, 12))
      .setAAD(Buffer.from(kid)).setAuthTag(b.subarray(12, 28));
    return schluesselpaar(Buffer.concat([chiffre.update(b.subarray(28)), chiffre.final()]));
  }

  /** Ersetzt geheime Schlüssel, etwa beim Umzug von einer anderen Software. Die Akte muss dazu passen. */
  geheimnisseErsetzen(saaten) {
    for (const [kid, saat] of Object.entries(saaten)) this.#geheimhalten(kid, saat);
    this.#aktiv = undefined;
  }

  /**
   * Hängt einen Eintrag mit neuem Betriebsschlüssel an die Akte. `altStatus` ist 'retired' oder 'revoked'.
   * Mit `fruehere` gelten auch alle schon ausgemusterten Schlüssel als widerrufen. Ihr `until` bleibt.
   */
  #akteFortsetzen(akte, stamm, altStatus, fruehere = false) {
    const jetzt = zeittext(this.uhr());
    const alte = akte.length ? lesen(akte.at(-1), TYP.akte).inhalt.keys : [];
    const kid = 'k' + (alte.length + 1);
    const paar = schluesselpaar();
    this.#geheimhalten(kid, paar.saat);
    const keys = alte.map((k) => (k.status === 'active' ? { ...k, status: altStatus, until: jetzt } : fruehere ? { ...k, status: 'revoked' } : k));
    keys.push({ kid, public: paar.oeffentlich, status: 'active', since: jetzt });
    const eintrag = {
      mulink: '1.0', state: this.id, seq: akte.length, time: jetzt,
      prev: akte.length ? sha256(akte.at(-1)) : null, root: stamm.oeffentlich, keys,
    };
    this.speicher.merken('akte', [...akte, unterschreiben(TYP.akte, `${this.id}#root`, stamm.geheim, eintrag)]);
    this.#aktiv = undefined;
  }

  /** Wechselt den Betriebsschlüssel. `widerrufen` gilt bei Verdacht auf Missbrauch, `fruehere` nach dem Verlust einer alten Sicherung (Abschnitt 7). */
  schluesselWechseln({ widerrufen = false, fruehere = false } = {}) {
    this.speicher.zusammen(() => {
      this.#akteFortsetzen(this.akte, this.#geheimnis('root'), widerrufen ? 'revoked' : 'retired', widerrufen && fruehere);
      this.profilErneuern();
      if (widerrufen) this.versand.neuVerpacken();
      this.bekanntgeben();
    });
  }

  /** Die Datei zum Aufheben nach Kapitel 02, Abschnitt 9. */
  wiederherstellungsdatei() {
    const stamm = this.#geheimnis('root');
    const rootSecret = Buffer.concat([stamm.saat, Buffer.from(stamm.oeffentlich, 'base64url')]).toString('base64');
    return { mulink: '1.0', kind: 'recovery', state: this.id, name: this.name, address: this.adresse, rootSecret, keyLog: this.akte };
  }

  #aktiv;
  unterschreiben(typ, inhalt) {
    const akte = this.akte;
    if (this.#aktiv?.stand !== akte.length) {
      const { kid } = schluesselAus(akte, this.id).schluessel.findLast((s) => s.status === 'active');
      this.#aktiv = { stand: akte.length, kid: `${this.id}#${kid}`, geheim: this.#geheimnis(kid).geheim };
    }
    return unterschreiben(typ, this.#aktiv.kid, this.#aktiv.geheim, inhalt);
  }

  /** Prüft die Unterschrift eines gelesenen JWS mit der gespeicherten Akte des Unterzeichners. */
  pruefen(gelesen, zeitpunkt, frisch) {
    const akte = this.akteVon(gelesen.staat);
    if (!akte) throw new Fehler('unknown_key', 'Der Unterzeichner ist hier nicht bekannt.');
    return pruefen(gelesen, schluesselAus(akte, gelesen.staat), zeitpunkt, frisch);
  }

  akteVon(staat) {
    if (staat === this.id) return this.akte;
    return this.kennt(staat) ? this.partner(staat).profil.keyLog : undefined;
  }

  // ---- Eigenes Profil (Kapitel 03, Abschnitt 2) ----

  /**
   * Vorgangsarten, die dieser Staat anbietet. Ohne Einstellung alle aus spec/types außer denen,
   * die ein Kontobuch oder eine Börse brauchen. Überweisungen entscheidet hier ein Mensch (Kapitel 08, Abschnitt 5.1).
   */
  get angeboten() {
    return this.speicher.einstellung('angebot') ?? Object.keys(this.arten).filter((art) => art === 'payment.transfer' || !/^(bank|payment|securities)\./.test(art));
  }

  /** Schreibt das Profil neu. Nach einer Rücksicherung zählt die Revision ab der Unixzeit weiter. */
  profilErneuern({ rueckgesichert = false } = {}) {
    const revision = (this.speicher.einstellung('revision') ?? 0) + 1;
    const neu = rueckgesichert ? Math.max(revision, this.uhr()) : revision;
    const beschreibung = this.speicher.einstellung('beschreibung');
    const nachfolger = this.speicher.einstellung('nachfolger');
    const basis = this.basis;
    const inhalt = {
      mulink: '1.0', id: this.id, revision: neu, time: zeittext(this.uhr()), status: this.status, address: this.adresse, name: this.name,
      ...(beschreibung && { description: beschreibung }),
      language: 'de',
      endpoints: Object.fromEntries(['inbox', 'entities', 'events', 'status', 'definitions'].map((n) => [n, `${basis}/mulink/${n}`])),
      capabilities: [
        ...['mail', 'events', 'credentials', 'cases.generic'].map((id) => ({ id, versions: [1] })),
        ...this.angeboten.map((id) => ({ id, versions: [this.arten[id].version], title: this.arten[id].title })),
      ],
      limits: { maxMessageBytes: GRENZE },
      ...(nachfolger && { successor: nachfolger }),
      keyLog: this.akte,
    };
    this.speicher.merken('revision', neu);
    this.speicher.merken('profil', this.unterschreiben(TYP.profil, inhalt));
  }

  /** Schickt allen Partnern das neue Profil. */
  bekanntgeben() {
    for (const { id } of this.partnerliste('connected')) this.versand.einreihen(id, 'state.updated', this.#vorstellung());
  }

  #vorstellung() {
    return { address: this.adresse, profile: this.profil };
  }

  hostdokument() {
    return {
      mulink: '1.0',
      software: { name: 'Spielwelt in Node.js', version: '1.0' },
      states: [{ id: this.id, address: this.adresse, handle: this.adresse.split(/[/.:]/)[0], name: this.name, default: true, profile: this.profil }],
    };
  }

  // ---- Fremde Profile ----

  /** Punkte 1 bis 4 der Profilprüfung. */
  profilPruefen(jws) {
    const g = lesen(jws, TYP.profil);
    const profil = g.inhalt;
    if (!VERSION.test(profil.mulink)) throw new Fehler('unsupported', 'Diese Protokollversion wird nicht unterstützt.');
    if (!STAAT.test(profil.id) || !Array.isArray(profil.keyLog)) throw new Fehler('invalid_data', 'Im Profil fehlen id oder keyLog.');
    const akte = aktePruefen(profil.keyLog, profil.id, this.schemas);
    pruefen(g, akte, profil.time, true);
    const verstoss = this.schemas.fehler('profile', profil);
    if (verstoss) throw new Fehler('invalid_data', `Das Profil ist ungültig: ${verstoss.feld} ${verstoss.text}.`, { details: { field: verstoss.feld } });
    return { jws, profil };
  }

  /** Punkte 5 und 6: Widerspricht die Akte der bekannten, oder ist das Profil veraltet? */
  istVeraltet({ profil }, bekannt) {
    try {
      const alt = bekannt.profil;
      return fortsetzung(alt.keyLog, profil.keyLog) === 'veraltet' || (profil.revision < alt.revision && profil.keyLog.length === alt.keyLog.length);
    } catch (fehler) {
      this.speicher.zusammen(() => this.melden(`${bekannt.profil.name} (${bekannt.id}) zeigt eine widersprüchliche Schlüsselakte. Die bekannte gilt weiter.`, { warnung: true, einmal: true, beweis: { keyLog: profil.keyLog } }));
      throw fehler;
    }
  }

  /** Speichert ein geprüftes Profil, wenn es nicht veraltet ist. Liefert den jetzt gültigen Stand. */
  profilSpeichern({ jws, profil }) {
    if (profil.id === this.id) throw new Fehler('invalid_request', 'Das ist der eigene Staat.');
    const bekannt = this.kennt(profil.id) && this.partner(profil.id);
    if (!bekannt || !this.istVeraltet({ profil }, bekannt)) {
      this.speicher.tun(
        `INSERT INTO staaten (id, profil, geladen) VALUES (?, ?, ?) ON CONFLICT (id) DO UPDATE SET profil = excluded.profil, geladen = excluded.geladen`,
        profil.id, jws, this.uhr());
    }
    return this.partner(profil.id);
  }

  kennt(id) {
    return this.speicher.eine('SELECT 1 FROM staaten WHERE id = ?', id) !== undefined;
  }

  partner(id) {
    const zeile = this.speicher.eine('SELECT * FROM staaten WHERE id = ?', id);
    if (!zeile) throw new Fehler('not_connected', `Der Staat ${id} ist hier nicht bekannt.`);
    return { ...zeile, profil: lesen(zeile.profil, TYP.profil).inhalt };
  }

  partnerliste(stand) {
    return this.speicher.alle('SELECT id FROM staaten WHERE stand IS NOT NULL AND (? IS NULL OR stand = ?)', stand ?? null, stand ?? null).map(({ id }) => this.partner(id));
  }

  #bestaetigt = new Map(); // Staat zu { adresse, zeit } der letzten erfolgreichen Prüfung. Nach einem Neustart wird neu geprüft.

  async auffinden(adresse) {
    const fund = await auffinden(adresse, { holen: this.holen, pruefe: (jws) => this.#pruefenMitBekanntem(jws), test: this.test });
    this.#bestaetigt.set(fund.profil.id, { adresse: fund.profil.address, zeit: this.uhr() });
    return fund;
  }

  /** Ein Abruf, den eine fremde Nachricht auslöst. Davon gibt es höchstens 30 in 10 Minuten (Kapitel 04, Abschnitt 3). */
  auffindenFuerFremde(adresse) {
    this.drossel('abrufe', 30, 600);
    return this.auffinden(adresse);
  }

  /**
   * Eine Domain kann den Besitzer wechseln. Vor dem Versand darf die letzte erfolgreiche Prüfung höchstens
   * eine Stunde alt sein (Kapitel 03, Abschnitt 3). Wirft `unavailable`, solange der Partner dort nicht zu finden ist.
   */
  async adressePruefen(id) {
    const { profil } = this.partner(id);
    const letzte = this.#bestaetigt.get(id);
    if (letzte?.adresse === profil.address && this.uhr() - letzte.zeit <= 3600) return;
    const fund = await this.auffinden(profil.address).catch((fehler) => {
      if (fehler.code === 'conflict') return null;
      throw fehler;
    });
    if (fund?.profil.id === id) return void this.profilSpeichern(fund);
    this.melden(`Unter ${profil.address} meldet sich nicht mehr ${profil.name}. Nachrichten bleiben liegen, bis der Staat wieder gefunden ist.`, { warnung: true, einmal: true });
    throw new Fehler('unavailable', `Unter ${profil.address} meldet sich ein anderer Staat.`);
  }

  #pruefenMitBekanntem(jws) {
    const geprueft = this.profilPruefen(jws);
    if (this.kennt(geprueft.profil.id)) this.istVeraltet(geprueft, this.partner(geprueft.profil.id)); // wirft bei Widerspruch
    return geprueft;
  }

  /** Lädt ein bekanntes Profil neu. Schlägt das fehl, bleibt der alte Stand gültig. */
  async profilNachladen(id) {
    try {
      this.drossel('profil:' + id, 5, 600);
      const fund = await this.auffinden(this.partner(id).profil.address);
      if (fund.profil.id !== id) return false;
      this.profilSpeichern(fund);
      return true;
    } catch (fehler) {
      if (!(fehler instanceof Fehler)) throw fehler;
      return false;
    }
  }

  schluesselBekannt(gelesen) {
    const akte = this.akteVon(gelesen.staat);
    return akte !== undefined && schluesselAus(akte, gelesen.staat).schluessel.some((s) => s.kid === gelesen.schluessel);
  }

  /** Sucht den Schlüssel zu einer Unterschrift: Profil neu laden oder den Staat über eine genannte Adresse finden. */
  async schluesselSuchen(gelesen, adresse) {
    const { staat } = gelesen;
    if (staat === this.id || this.schluesselBekannt(gelesen)) return;
    if (this.kennt(staat)) return void (await this.profilNachladen(staat));
    try {
      if (!adresse) return;
      this.drossel('profil:' + staat, 5, 600);
      const fund = await this.auffindenFuerFremde(adresse);
      if (fund.profil.id === staat) this.profilSpeichern(fund);
    } catch (fehler) {
      if (!(fehler instanceof Fehler)) throw fehler; // Was unbekannt bleibt, meldet die Prüfung.
    }
  }

  /** Führt eine Prüfung aus. Bei `unknown_key` ist vielleicht nur das eigene Bild veraltet (Kapitel 02, Abschnitt 5). */
  async mitNachladen(id, pruefung) {
    try {
      return pruefung();
    } catch (fehler) {
      if (fehler.code !== 'unknown_key' || !(await this.profilNachladen(id))) throw fehler;
      return pruefung();
    }
  }

  /** Kann der Partner eine Fähigkeit in dieser Version? */
  kann(partner, faehigkeit, version = 1) {
    const hat = (name, v) => partner.profil.capabilities.some((c) => c.id === name && c.versions.includes(v));
    return hat(faehigkeit, version) || (faehigkeit.includes(':') && hat('cases.generic', 1));
  }

  // ---- Verbinden (Kapitel 03, Abschnitt 4) ----

  #standSetzen(id, stand, notiz) {
    this.speicher.tun('UPDATE staaten SET stand = ?, notiz = ? WHERE id = ?', stand, notiz ?? null, id);
  }

  async verbinden(adresse, notiz) {
    const normal = staatsadresse(adresse);
    if (!normal) throw new Fehler('invalid_data', 'Diese Adresse ist ungültig.');
    const fund = await this.auffinden(normal);
    return this.speicher.zusammen(() => {
      const { id, stand, profil } = this.profilSpeichern(fund);
      if (stand === 'blocked') throw new Fehler('blocked', 'Dieser Staat ist gesperrt. Hebe die Sperre zuerst auf.');
      if (stand === 'invited') this.annehmen(id);
      else if (stand !== 'connected') {
        if (profil.status === 'closed') throw new Fehler('not_connected', 'Dieser Staat ist geschlossen.');
        this.#standSetzen(id, 'requested');
        this.versand.einreihen(id, 'link.request', { ...this.#vorstellung(), ...(notiz && { note: notiz }) });
      }
      return this.partner(id);
    });
  }

  annehmen(id) {
    this.speicher.zusammen(() => {
      if (this.partner(id).stand !== 'invited') throw new Fehler('invalid_transition', 'Von diesem Staat liegt keine Anfrage vor.');
      this.#verbunden(id);
      this.versand.einreihen(id, 'link.accept', this.#vorstellung());
    });
  }

  ablehnen(id, notiz) {
    this.#beenden(id, 'invited', 'declined', 'link.decline', notiz);
  }

  trennen(id, notiz) {
    this.#beenden(id, 'connected', 'ended', 'link.end', notiz);
  }

  #beenden(id, von, nach, typ, notiz) {
    this.speicher.zusammen(() => {
      if (this.partner(id).stand !== von) throw new Fehler('invalid_transition', 'Das ist beim jetzigen Stand der Verbindung nicht möglich.');
      this.#standSetzen(id, nach);
      this.versand.einreihen(id, typ, notiz ? { note: notiz } : {});
    });
  }

  sperren(id, sperren = true) {
    this.partner(id);
    this.#standSetzen(id, sperren ? 'blocked' : 'ended');
  }

  #verbunden(id) {
    const war = this.partner(id).stand;
    this.#standSetzen(id, 'connected');
    if (war !== 'connected') {
      this.melden(`Mit ${this.partner(id).profil.name} besteht jetzt eine Verbindung.`);
      this.ereignisse.nachVerbindung(id);
    }
  }

  #verbindungsnachrichten() {
    const notizPruefen = (typ, body) => {
      const verstoss = this.schemas.fehler('message#' + typ, body);
      if (verstoss) throw new Fehler('invalid_data', `${verstoss.feld} ${verstoss.text}.`, { details: { field: verstoss.feld } });
    };
    return {
      'link.request': (von, body) => {
        notizPruefen('link.request', body);
        const { stand, profil } = this.partner(von);
        if (stand === 'connected') return { link: 'connected' };
        if (stand === 'requested' || this.speicher.einstellung('automatisch')) {
          this.#verbunden(von);
          this.versand.einreihen(von, 'link.accept', this.#vorstellung());
          return { link: 'connected' };
        }
        this.#standSetzen(von, 'invited', body.note);
        this.melden(`${profil.name} (${profil.address}) möchte sich verbinden.${body.note ? ' Notiz: ' + body.note : ''}`);
        return { link: 'pending' };
      },
      'link.accept': (von) => {
        if (!['requested', 'connected'].includes(this.partner(von).stand)) throw new Fehler('invalid_transition', 'Hier liegt keine offene Anfrage vor.');
        this.#verbunden(von);
        return { link: 'connected' };
      },
      'link.decline': (von, body) => {
        notizPruefen('link.decline', body);
        if (this.partner(von).stand === 'requested') {
          this.#standSetzen(von, 'declined', body.note);
          this.melden(`${this.partner(von).profil.name} hat die Verbindung abgelehnt.${body.note ? ' Notiz: ' + body.note : ''}`);
        }
      },
      'link.end': (von, body) => {
        notizPruefen('link.end', body);
        if (['connected', 'requested', 'invited'].includes(this.partner(von).stand)) {
          this.#standSetzen(von, 'ended', body.note);
          this.melden(`${this.partner(von).profil.name} hat die Verbindung beendet.${body.note ? ' Notiz: ' + body.note : ''}`);
        }
      },
      'state.updated': (von) => {
        const { status, name, revision, successor } = this.partner(von).profil;
        if (['closing', 'closed'].includes(status)) this.melden(`${name} schließt (${status}).${successor ? ' Nachfolger: ' + successor : ''} Sichere deine Belege.`, { warnung: true });
        return { revision };
      },
    };
  }

  #verbindungsantworten() {
    return {
      'link.request': ({ an, stand, fehler }) => {
        if (stand === 'zugestellt' || this.partner(an).stand !== 'requested') return;
        this.#standSetzen(an, 'declined', fehler.message);
        this.melden(`Die Anfrage an ${this.partner(an).profil.name} blieb ohne Erfolg: ${fehler.message}`);
      },
    };
  }

  // ---- Teilnehmer (Kapitel 07, Abschnitte 1 und 3) ----

  #teilnehmerEintragen(teil, lokal, art, name, beschreibung) {
    const id = `${this.id}.${teil}`;
    this.speicher.tun('INSERT INTO teilnehmer (id, lokal, art, name, beschreibung) VALUES (?, ?, ?, ?, ?)', id, lokal, art, name, beschreibung ?? null);
    return id;
  }

  teilnehmerAnlegen(lokal, name, art = 'person', beschreibung) {
    if (!LOKALER_NAME.test(lokal)) throw new Fehler('invalid_data', 'Der lokale Name hat eine falsche Form.');
    if (!['person', 'institution', 'company', 'bank', 'organization', 'player'].includes(art)) throw new Fehler('invalid_data', 'Diese Art von Teilnehmer gibt es nicht.');
    if (this.speicher.eine('SELECT 1 FROM teilnehmer WHERE lokal = ?', lokal)) throw new Fehler('conflict', 'Dieser Name ist schon vergeben.');
    return this.#teilnehmerEintragen(base32(randomBytes(10)), lokal, art, name, beschreibung);
  }

  amtVergeben(person, stelle, titel) {
    this.speicher.tun('INSERT OR REPLACE INTO aemter VALUES (?, ?, ?, ?)', this.eigener(person).id, this.eigener(stelle).id, titel, zeittext(this.uhr()));
  }

  /** Findet einen eigenen Teilnehmer über Kennung, lokalen Namen oder Adresse. */
  eigener(wer) {
    const a = teilnehmeradresse(wer);
    const lokal = a ? a.adresse === this.adresse && a.lokal : wer;
    return this.speicher.eine('SELECT * FROM teilnehmer WHERE id = ? OR lokal = ?', wer, lokal || '');
  }

  /** Ein eigener Teilnehmer, der handeln darf. */
  handelnder(wer) {
    const t = this.eigener(wer);
    if (t?.status !== 'active') throw new Fehler('unknown_recipient', `Den aktiven Teilnehmer ${wer} gibt es hier nicht.`);
    return t;
  }

  kurzform(t) {
    return { id: t.id, name: t.name, address: `${t.lokal}@${this.adresse}`, kind: t.art };
  }

  /** Wer handelt für den Teilnehmer? Ohne Person handelt das Programm selbst. */
  actor(teilnehmer, durch) {
    if (!durch && teilnehmer.art !== 'person') return { name: 'Spielwelt', automated: true };
    const person = durch ? this.handelnder(durch) : teilnehmer;
    const { id, name, address } = this.kurzform(person);
    if (person.id === teilnehmer.id) return { id, name, address };
    const amt = this.speicher.eine('SELECT titel FROM aemter WHERE person = ? AND stelle = ?', person.id, teilnehmer.id);
    if (!amt) throw new Fehler('not_allowed', `${name} hat dort kein Amt.`);
    return { id, name, address, office: amt.titel };
  }

  teilnehmerprofil(t) {
    const aemter = this.speicher.alle('SELECT a.titel, a.seit, t.id, t.name FROM aemter a JOIN teilnehmer t ON t.id = a.stelle WHERE a.person = ?', t.id);
    return this.unterschreiben(TYP.teilnehmer, {
      mulink: '1.0', id: t.id, state: this.id, address: `${t.lokal}@${this.adresse}`, kind: t.art, name: t.name,
      status: t.status, listed: t.gelistet === 1, time: zeittext(this.uhr()),
      ...(t.beschreibung && { profile: { description: t.beschreibung } }),
      ...(aemter.length && { offices: aemter.map((a) => ({ institution: { id: a.id, name: a.name }, title: a.titel, since: a.seit })) }),
    });
  }

  /** Löst eine Adresse oder Kennung zu einem Teilnehmer auf, auch bei fremden Staaten. */
  async teilnehmerFinden(wer) {
    const hier = this.eigener(wer);
    if (hier) return { ...this.kurzform(hier), state: this.id, status: hier.status };
    const adresse = teilnehmeradresse(wer);
    if (!adresse && TEILNEHMER.test(wer)) return this.#fremder(this.partner(heimat(wer)), { id: wer });
    const ziel = adresse?.adresse ?? staatsadresse(wer);
    if (!ziel || ziel === this.adresse) throw new Fehler('unknown_recipient', `${wer} gibt es nicht.`);
    const partner = this.partnerliste().find((p) => p.profil.address === ziel) ?? this.profilSpeichern(await this.auffinden(ziel));
    return this.#fremder(partner, adresse ? { name: adresse.lokal } : { id: `${partner.id}.state` });
  }

  async #fremder(partner, frage) {
    const { entities } = partner.profil.endpoints;
    if (!entities) throw new Fehler('unsupported', `${partner.profil.name} nennt keine Teilnehmer.`);
    const antwort = await this.holen(mitParametern(entities, frage), { grenze: MIB });
    const inhalt = ausJson(antwort.koerper);
    if (!inhalt?.entity) throw new Fehler(inhalt?.error?.code ?? 'unavailable', inhalt?.error?.message ?? 'Die Antwort war unlesbar.');
    const g = lesen(inhalt.entity, TYP.teilnehmer);
    const t = g.inhalt;
    if (g.staat !== partner.id || t.state !== partner.id || heimat(t.id) !== partner.id || this.schemas.fehler('entity', t)) throw new Fehler('invalid_data', 'Das Teilnehmerprofil ist ungültig.');
    await this.mitNachladen(partner.id, () => this.pruefen(g, t.time, true));
    const lokal = teilnehmeradresse(t.address)?.lokal;
    if ((frage.id && t.id !== frage.id) || (frage.name && lokal !== frage.name)) throw new Fehler('invalid_data', 'Die Antwort nennt einen anderen Teilnehmer.');
    return { id: t.id, name: t.name, address: `${lokal}@${partner.profil.address}`, kind: t.kind, state: partner.id, status: t.status };
  }

  /** Ein Name für die Anzeige, immer mit der geprüften Adresse des Heimatstaats. */
  anzeige({ id, name, address }) {
    const staat = heimat(id);
    const adresse = staat === this.id ? this.adresse : this.kennt(staat) ? this.partner(staat).profil.address : null;
    const lokal = teilnehmeradresse(address)?.lokal;
    return `${name} (${lokal ? lokal + '@' : ''}${adresse ?? staat}${adresse ? '' : ', unbestätigt'})`;
  }

  // ---- Regelmäßige Arbeit ----

  async arbeiten() {
    if (this.status === 'moved') return;
    await this.versand.zustellen();
    await this.vorgaenge.klaeren();
    this.vorgaenge.fristen();
    const gestern = this.uhr() - 86400;
    for (const { id, geladen } of this.partnerliste('connected')) {
      if (geladen < gestern) await this.profilNachladen(id);
      if ((feld(this.speicher.einstellung('abgeglichen') ?? {}, id) ?? 0) < gestern) this.vorgaenge.abgleichen(id);
    }
    await this.versand.zustellen();
  }
}
