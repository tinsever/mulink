// Alles, was die Prüfungen eines laufenden Servers gemeinsam brauchen: Prüfstaaten, Zustellung und Auswertung der Antworten.
import { spawn } from 'node:child_process';
import { Verstoss, liesZeit, pruefsumme } from './werte.mjs';
import { liesJson, liesUtf8, ohneNull } from './json.mjs';
import { pruefeMitAkte, zerlege } from './jws.mjs';
import { alsHttps, felderAlsHttps, findeStaat, pruefeProfil } from './auffinden.mjs';
import { KUERZEL } from './spezifikation.mjs';
import { HOECHSTE_LAUFZEIT, Staat } from './staat.mjs';
import { Gegenstelle, einzeln, hole } from './http.mjs';

export const schlafe = (ms) => new Promise((r) => setTimeout(r, ms));

/** Hosts, bei denen die Prüfung ohne --lokal im örtlichen Modus läuft */
export const istOertlich = (adresse) => /^(localhost|127\.\d+\.\d+\.\d+|\[::1\])(:|\/|$)/.test(adresse);

/** Eine Anerkennung spricht für den Staat. source ist deshalb der Teilnehmer state (06, Abschnitt 6, Regel 1). */
export const pruefeAnerkennung = (e) => (e.topic === 'diplomacy.recognition' && e.source?.id !== `${e.origin}.state` ? [`source der Anerkennung „${e.title}“ ist nicht der Staat selbst (06, Abschnitt 6, Regel 1).`] : []);

/** Für eine falsche Angabe sind beide Kürzel erlaubt (04, Abschnitt 7). */
const FORM_ODER_INHALT = ['invalid_request', 'invalid_data'];

/** Verräterische Stellen in Fehlertexten: Pfade, Datenbankfehler, Aufrufketten (11, Abschnitt 3, Nr. 4) */
const VERRAT = /(\/(var|home|srv|usr|tmp|private|Users)\/|[A-Z]:\\|\.php\b|\.py\b|\.rb\b|\.js:\d|SQLSTATE|stack trace|#\d+ \{main\}|Traceback|on line \d+|Exception\b)/i;

export class Umgebung {
  constructor({ spez, bericht, adresse, lokal, port, eigeneAdresse, lauschen, optionen }) {
    this.spez = spez;
    this.bericht = bericht;
    this.adresse = adresse;
    this.lokal = lokal;
    this.optionen = optionen;
    this.schema = lokal ? 'http' : 'https';
    this.gegenstelle = new Gegenstelle({ port, lauschen, antworte: (a) => this.#antworte(a) });
    this.eigeneAdresse = eigeneAdresse;
    this.staaten = new Map();
    this.orte = new Map();
    this.abfangen = [];
    this.wiederholungen = [];
    this.antworten = [];
    this.eingang = [];
    this.maengel = { quittungen: [], form: [], koepfe: [], zuordnung: [], temporaer: [], verrat: [], json: [], retry: [] };
    this.ziel = null;
    // Teilnehmer aus --behoerde, --empfaenger und --bank
    this.genannte = {};
    // Ein Server soll 600 Nachrichten je Partner und Minute annehmen (04, Abschnitt 8). Darunter bleibt jeder Prüfstaat.
    this.drossel = { zahl: 580, fenster: 60000, zeiten: new Map() };
    // Kennungen der Prüfstaaten, die gerade mit dem geprüften Staat verbunden sind
    this.verbundene = new Set();
    // Nachweise, zu denen der Endpunkt status keine Auskunft gibt. Dann gilt beim geprüften Staat der letzte bekannte Stand (07, Abschnitt 6.1, Nr. 8).
    this.ohneAuskunft = new Set();
  }

  async starte() {
    await this.gegenstelle.starte();
    this.eigeneAdresse ??= `127.0.0.1:${this.gegenstelle.port}`;
    this.basis = `${this.schema}://${this.eigeneAdresse}`;
    this.pfadvorsatz = this.eigeneAdresse.includes('/') ? this.eigeneAdresse.slice(this.eigeneAdresse.indexOf('/')) : '';
  }

  beende() {
    return this.gegenstelle.beende();
  }

  // Prüfstaaten

  /**
   * Legt einen Prüfstaat an. `kurz` ist sein Kürzel in den Adressen.
   * @param {'normal'|'umleitung'|'unlesbar'|'andere'|'keiner'|'nirgends'} ort was unter seiner Adresse liegt. Bei „andere“ und
   *   „keiner“ führt das Hostdokument nur andere Staaten oder gar keinen, bei „nirgends“ kommt Status 404.
   */
  neuerStaat(kurz, name, { ort = 'normal', adresse = `${this.eigeneAdresse}/${kurz}`, schluessel, faehigkeiten = this.faehigkeiten() } = {}) {
    const marke = Math.random().toString(36).slice(2, 8);
    const endpunkt = (was) => `${this.basis}/${was}?staat=${kurz}&marke=${marke}`;
    const staat = new Staat({
      spez: this.spez, name, adresse, schluessel, faehigkeiten, vorbereiten: this.vorbereiten, vorbereitenNachweis: this.vorbereitenNachweis,
      endpunkte: { inbox: endpunkt('eingang'), entities: endpunkt('teilnehmer'), status: endpunkt('status'), events: endpunkt('ereignisse') },
      aufloesen: (gesucht) => this.finde(gesucht),
    });
    staat.kurz = kurz;
    staat.marke = marke;
    Object.assign(staat, {
      person: staat.neuerTeilnehmer({ name: 'Petra Prüfer', adresse: 'petra.pruefer' }), person2: staat.neuerTeilnehmer({ name: 'Paul Probe', adresse: 'paul.probe' }),
      amt: staat.neuerTeilnehmer({ name: 'Prüfamt', adresse: 'pruefamt', art: 'institution' }),
    });
    if (this.ziel) this.macheBekannt(staat);
    this.staaten.set(kurz, staat);
    this.orte.set(staat, ort);
    return staat;
  }

  /** Vorgangsarten der Wirtschaft nennt nur der Staat, der sie auch prüft. */
  faehigkeiten({ wirtschaft = false } = {}) {
    const ohne = wirtschaft ? /^securities\./ : /^(bank|payment|trade|securities)\./;
    return [...['mail', 'events', 'credentials', 'cases.generic'].map((id) => ({ id, versions: [1] })), ...[...this.spez.arten.values()].filter((a) => !ohne.test(a.type)).map((a) => ({ id: a.type, versions: [a.version], title: a.title }))];
  }

  macheBekannt(staat) {
    staat.partner.set(this.ziel.id, { id: this.ziel.id, stand: 'requested', abos: new Set(), meineAbos: new Set(), jws: this.ziel.jws, profil: this.ziel.profil, akte: this.ziel.akte });
  }

  /** Zwei Prüfstaaten kennen sich mit ihren jetzigen Profilen, ohne Nachrichten auszutauschen. */
  verbindePruefstaaten(a, b) {
    for (const [x, y] of [[a, b], [b, a]]) {
      const { profil, akte, jws } = pruefeProfil(y.profil(), { schemata: this.spez.schemata, vorbereiten: this.vorbereiten });
      x.partner.set(y.id, { id: y.id, stand: 'connected', abos: new Set(), meineAbos: new Set(['*']), jws, profil, akte });
    }
  }

  /** Örtlich gelten auch http-Adressen. */
  vorbereiten = (profil) => (this.lokal ? alsHttps(profil) : profil);

  vorbereitenNachweis = (inhalt) => (this.lokal ? felderAlsHttps(inhalt) : inhalt);

  finde(adresse, optionen = {}) {
    return findeStaat(adresse, (ort) => hole(`${this.schema}://${ort}/.well-known/mulink.json`), { schemata: this.spez.schemata, vorbereiten: this.vorbereiten, ...optionen });
  }

  einzeln(url, optionen) {
    return einzeln(url, optionen);
  }

  // Der eigene Server

  async #antworte(anfrage) {
    const pfad = anfrage.pfad.startsWith(this.pfadvorsatz) ? anfrage.pfad.slice(this.pfadvorsatz.length) : anfrage.pfad;
    if (pfad.endsWith('/.well-known/mulink.json')) return this.#hostdokument(pfad.slice(0, -'/.well-known/mulink.json'.length));
    if (pfad === '/umleitung') {
      const n = Number(anfrage.parameter.get('n'));
      const wer = `staat=${anfrage.parameter.get('staat')}`;
      return { status: 302, koerper: '', koepfe: { Location: n < 5 ? `${this.basis}/umleitung?${wer}&n=${n + 1}` : `${this.basis}/ziel?${wer}` } };
    }
    if (pfad === '/dienst') {
      return { status: 200, koerper: { client_id: `${this.basis}/dienst`, client_name: 'Prüfprogramm', redirect_uris: [`${this.basis}/dienst/zurueck`], grant_types: ['authorization_code'], response_types: ['code'], token_endpoint_auth_method: 'none' } };
    }
    const staat = this.staaten.get(anfrage.parameter.get('staat'));
    if (!staat) return null;
    anfrage.staat = staat;
    if (pfad === '/ziel') return { status: 200, koerper: this.#dokument([staat]) };
    if (pfad === '/eingang') return this.#eingang(anfrage, staat);
    if (pfad === '/status' && this.ohneAuskunft.has(anfrage.parameter.get('id'))) return { status: 503, koerper: { error: { code: 'unavailable', message: 'Zu diesem Nachweis gibt es gerade keine Auskunft.', temporary: true } }, koepfe: { 'Retry-After': '30' } };
    const endpunkt = { '/teilnehmer': 'entities', '/status': 'status', '/ereignisse': 'events' }[pfad];
    return endpunkt ? staat.lies(endpunkt, anfrage.parameter) : null;
  }

  #dokument = (staaten) => ({ mulink: '1.0', software: { name: 'Prüfprogramm', version: '1.0' }, states: staaten.map((s) => s.hosteintrag(s.adresse === this.eigeneAdresse ? { default: true } : {})) });

  /** Welches Hostdokument an einem Ort liegt, folgt aus den Adressen der Prüfstaaten. */
  #hostdokument(ort) {
    const koepfe = { 'Cache-Control': 'public, max-age=1', 'Access-Control-Allow-Origin': '*' };
    const hier = [...this.staaten.values()].filter((s) => s.adresse === `${this.eigeneAdresse}${ort}` && this.orte.get(s) !== 'nirgends');
    if (hier.length === 0) return null;
    if (this.orte.get(hier[0]) === 'unlesbar') return { status: 200, koerper: '<h1>Hier entsteht eine Webseite</h1>', koepfe: { 'Content-Type': 'text/html' } };
    // Zwei Staaten mit eigenen Adressen, keiner ist als default gekennzeichnet. Damit gehört keiner von ihnen hierher.
    if (this.orte.get(hier[0]) === 'andere') return { status: 200, koerper: this.#dokument(['fremd', 'dritter'].map((k) => this.staaten.get(k))), koepfe };
    if (this.orte.get(hier[0]) === 'keiner') return { status: 200, koerper: this.#dokument([]), koepfe };
    if (this.orte.get(hier[0]) === 'umleitung') return { status: 302, koerper: '', koepfe: { Location: `${this.basis}/umleitung?staat=${hier[0].kurz}&n=1` } };
    return { status: 200, koerper: this.#dokument(hier), koepfe };
  }

  async #eingang(anfrage, staat) {
    const eintrag = { anfrage, staat, zeit: anfrage.zeit, maengel: [], nachricht: null, jws: null };
    this.eingang.push(eintrag);
    this.#pruefeEingang(eintrag);
    for (const fang of [...this.abfangen]) {
      const ersatz = fang(eintrag);
      if (ersatz) {
        eintrag.ersatz = ersatz;
        return ersatz;
      }
    }
    const antwort = await staat.empfange({ methode: anfrage.methode, bytes: anfrage.bytes });
    eintrag.ergebnis = antwort;
    if (antwort.koerper.error) eintrag.maengel.push(`Der Prüfstaat lehnt die Nachricht ab: ${antwort.koerper.error.code}, ${antwort.koerper.error.message}`);
    else {
      const q = zerlege(antwort.koerper.receipt).inhalt;
      eintrag.code = q.error?.code ?? null;
      // Einträge dürfen sich überholen. Dann ist gap die richtige Antwort und kein Mangel.
      // Ein Ereignis aus einem abgelehnten Muster hat eine eigene Prüfung (abo.abgelehnt-herausgeber).
      const ohneAbo = q.error?.code === 'rejected_by_policy' && eintrag.nachricht?.type === 'event.publish' && staat.abgelehnt?.length > 0;
      if (q.status === 'rejected' && q.error.code !== 'gap' && !ohneAbo) eintrag.maengel.push(`Der Prüfstaat lehnt ${eintrag.nachricht?.type} ab: ${q.error.code}, ${q.error.message}`);
    }
    return antwort;
  }

  /** Umschlag und Zustellung einer Nachricht des geprüften Staates (04, Abschnitte 1 und 5) */
  #pruefeEingang(eintrag) {
    const { anfrage, staat, maengel } = eintrag;
    if (anfrage.methode !== 'POST') maengel.push(`Die Methode ist ${anfrage.methode}.`);
    if (anfrage.parameter.get('marke') !== staat.marke) maengel.push('Ein Parameter des Endpunkts inbox fehlt (03, Abschnitt 2).');
    if (!/^application\/json\b/.test(anfrage.koepfe['content-type'] ?? '')) maengel.push(`Content-Type ist ${anfrage.koepfe['content-type']} (03, Abschnitt 7).`);
    try {
      const koerper = liesJson(liesUtf8(anfrage.bytes)).wert;
      eintrag.jws = koerper.message;
      const teile = zerlege(koerper.message, 'mulink-message+jws');
      eintrag.nachricht = teile.inhalt;
      maengel.push(...teile.maengel, ...this.spez.schemata.pruefe('message', ohneNull(teile.inhalt)));
      if (liesZeit(teile.inhalt.expires) - liesZeit(teile.inhalt.time) > HOECHSTE_LAUFZEIT) maengel.push('expires liegt mehr als 60 Tage nach time (04, Abschnitt 1).');
      if (teile.inhalt.type === 'event.publish') maengel.push(...pruefeAnerkennung(ohneNull(zerlege(teile.inhalt.body.event).inhalt)));
      for (const verstoss of this.jsonMaengel(teile.inhalt.body)) maengel.push(verstoss);
    } catch (e) {
      maengel.push(e.message);
    }
  }

  /** Verstöße in ineinander steckenden JWS */
  jsonMaengel(wert, pfad = '') {
    if (typeof wert === 'string' && /^eyJ[\w-]*\.[\w-]+\.[\w-]+$/.test(wert)) {
      try {
        const teile = zerlege(wert);
        return [...teile.maengel.map((m) => `${pfad}: ${m}`), ...this.jsonMaengel(teile.inhalt, pfad)];
      } catch {
        return [];
      }
    }
    return typeof wert === 'object' && wert !== null ? Object.entries(wert).flatMap(([k, w]) => this.jsonMaengel(w, pfad === '' ? k : `${pfad}.${k}`)) : [];
  }

  /** Lässt die erste Zustellung eines Nachrichtentyps an einen Prüfstaat mit Absicht scheitern. */
  lasseScheitern(staat, typ, art, ersatz, { frueh = 0, still = false } = {}) {
    const w = { staat, typ, art, frueh, still, erste: null };
    this.wiederholungen.push(w);
    this.abfangen.push((e) => {
      if (e.staat !== staat || e.nachricht?.type !== typ || w.erste) return null;
      w.erste = e;
      return ersatz;
    });
  }

  async warteAufNachricht(staat, typ, frist, bedingung = () => true) {
    const ende = Date.now() + frist;
    for (;;) {
      const da = this.eingang.find((e) => e.staat === staat && e.nachricht?.type === typ && bedingung(e));
      if (da) return da;
      const rest = ende - Date.now();
      if (rest <= 0) return null;
      await this.gegenstelle.naechste(Math.min(rest, 500));
    }
  }

  // Nachrichten an den geprüften Staat

  /** Wartet, bis der Absender innerhalb seiner Grenze eine weitere Nachricht schicken darf. */
  async #warteAufDrossel(von) {
    const { zahl, fenster, zeiten } = this.drossel;
    if (!zeiten.has(von)) zeiten.set(von, []);
    const liste = zeiten.get(von);
    for (;;) {
      while (liste[0] <= Date.now() - fenster) liste.shift();
      if (liste.length < zahl) return void liste.push(Date.now());
      await schlafe(liste[0] + fenster - Date.now() + 1);
    }
  }

  /** Schickt rohe Bytes an den Posteingang und wertet die Antwort aus. */
  async poste(bytes, { methode = 'POST', koepfe = { 'Content-Type': 'application/json' }, nachricht = null, jws = null } = {}) {
    if (nachricht?.from) await this.#warteAufDrossel(nachricht.from);
    const roh = await einzeln(this.ziel.profil.endpoints.inbox, { methode, koepfe, koerper: bytes === null ? null : Buffer.from(bytes) });
    return this.#werteAus(roh, { nachricht, jws, methode });
  }

  /** Schickt ein fertiges JWS. */
  schickeJws(jws, optionen = {}) {
    let nachricht = null;
    try {
      nachricht = zerlege(jws).inhalt;
    } catch {
      // Absichtlich kaputte Nachrichten lassen sich nicht lesen.
    }
    return this.poste(JSON.stringify({ message: jws }), { nachricht, jws, ...optionen });
  }

  /** Baut und schickt eine Nachricht eines Prüfstaats. */
  sende(von, typ, body, optionen = {}) {
    return this.schickeJws(von.nachricht(optionen.an ?? this.ziel.id, typ, body, optionen));
  }

  /** Ob eine Antwort von einer Umsetzung des Standards stammt: eine Quittung oder ein Fehler mit bekanntem Kürzel */
  #istAntwort(roh) {
    try {
      const { wert } = liesJson(liesUtf8(roh.bytes));
      return typeof wert?.receipt === 'string' || Object.hasOwn(KUERZEL, wert?.error?.code ?? '');
    } catch {
      return false;
    }
  }

  #werteAus(roh, { nachricht, jws, methode }) {
    const a = { roh, methode, status: roh.status, art: 'keine', code: undefined, ergebnis: undefined, fehler: undefined, quittung: undefined, jws, nachricht };
    const wo = nachricht ? `${nachricht.type}, HTTP ${roh.status}` : `HTTP ${roh.status}`;
    this.antworten.push(a);
    let koerper;
    if (roh.status === 0) return a;
    if (methode !== 'POST' && roh.status >= 400 && !this.#istAntwort(roh)) {
      // Hier lehnte ein Webserver davor ab. Status ab 400 genügt, der Inhalt ist beliebig (04, Abschnitt 1).
      return Object.assign(a, { art: 'einfach', code: 'invalid_request' });
    }
    try {
      const gelesen = liesJson(liesUtf8(roh.bytes));
      koerper = gelesen.wert;
      this.maengel.json.push(...gelesen.maengel.map((m) => `${wo}: ${m}`));
    } catch {
      a.art = 'fremd';
      // 04, Abschnitt 6: Status 413 gilt auch ohne µLink-Antwort als too_large.
      if (roh.status === 413) Object.assign(a, { art: 'einfach', code: 'too_large' });
      else this.maengel.form.push(`${wo}: Der Körper ist kein JSON: ${roh.bytes.toString('utf8').slice(0, 80)}`);
      return a;
    }
    if (!/^application\/json\b/.test(roh.koepfe['content-type'] ?? '')) this.maengel.koepfe.push(`${wo}: Content-Type ist ${roh.koepfe['content-type']}`);
    if (!/\bno-store\b/.test(roh.koepfe['cache-control'] ?? '')) this.maengel.koepfe.push(`${wo}: Cache-Control ist ${roh.koepfe['cache-control'] ?? 'nicht gesetzt'}`);
    if (roh.status === 401 && !roh.koepfe['www-authenticate']) this.maengel.koepfe.push(`${wo}: WWW-Authenticate fehlt`);
    if (typeof koerper?.receipt === 'string') {
      a.art = 'quittung';
      a.quittungJws = koerper.receipt;
      const probleme = this.#pruefeQuittung(a, koerper);
      this.maengel.quittungen.push(...probleme.map((x) => `${wo}: ${x}`));
      if (probleme.length > 0) a.probleme = probleme;
    } else if (koerper?.error !== undefined) {
      a.art = 'einfach';
      a.fehler = koerper.error;
      a.code = koerper.error?.code;
      this.maengel.form.push(...this.spez.schemata.pruefe('responses#error', ohneNull(koerper)).map((x) => `${wo}: ${x}`));
    } else {
      a.art = 'fremd';
      this.maengel.form.push(`${wo}: Die Antwort enthält weder receipt noch error.`);
    }
    if (a.fehler) this.#pruefeFehler(a, wo);
    else if (a.art === 'quittung' && roh.status !== 200) this.maengel.zuordnung.push(`${wo}: Eine angenommene Nachricht hat den Status 200.`);
    return a;
  }

  /** 04, Abschnitt 6 */
  #pruefeQuittung(a, koerper) {
    let teile;
    try {
      teile = zerlege(koerper.receipt, 'mulink-receipt+jws');
    } catch (e) {
      return [e.message];
    }
    const q = ohneNull(teile.inhalt);
    a.quittung = q;
    a.ergebnis = q.result;
    a.fehler = q.error;
    a.code = q.status === 'accepted' ? null : q.error?.code;
    const probleme = [...teile.maengel, ...this.jsonMaengel(q.result), ...this.spez.schemata.pruefe('receipt', q)];
    if (a.nachricht) {
      if (q.message !== a.nachricht.id) probleme.push('message ist nicht die Kennung der Nachricht.');
      if (q.to !== a.nachricht.from) probleme.push('to ist nicht der Absender der Nachricht.');
      const schema = q.status === 'accepted' ? `receipt#${a.nachricht.type}` : null;
      if (schema && this.spez.schemata.kennt(schema)) probleme.push(...this.spez.schemata.pruefe(schema, q.result).map((x) => `result: ${x}`));
    }
    if (a.jws && q.digest !== pruefsumme(a.jws)) probleme.push('digest ist nicht die Prüfsumme der Nachricht.');
    if (q.from !== this.ziel.id) probleme.push('from ist nicht der geprüfte Staat.');
    try {
      pruefeMitAkte(teile, this.ziel.akte, liesZeit(q.time), true);
    } catch (e) {
      probleme.push(e.message);
    }
    const abstand = Math.abs((liesZeit(q.time) ?? 0) - Date.now() / 1000);
    // Bei Wiederholungen ist die Quittung älter. Die Prüfung läuft kürzer als die Toleranz.
    if (abstand > 600) probleme.push(`time weicht ${Math.round(abstand)} Sekunden von der Uhr des Prüfprogramms ab.`);
    return probleme;
  }

  #pruefeFehler(a, wo) {
    const [status, temporaer] = KUERZEL[a.code] ?? [];
    // Bei der falschen Methode KANN der Status auch 405 sein.
    const erlaubt = a.methode !== 'POST' && a.code === 'invalid_request' ? [status, 405] : [status];
    if (status !== undefined && !erlaubt.includes(a.status)) this.maengel.zuordnung.push(`${wo}: ${a.code} hat laut Tabelle den Status ${status}.`);
    if (temporaer !== null && temporaer !== undefined && typeof a.fehler.temporary === 'boolean' && a.fehler.temporary !== temporaer) this.maengel.temporaer.push(`${wo}: temporary ist bei ${a.code} ${a.fehler.temporary}.`);
    if (temporaer === true && a.art === 'einfach' && a.roh.koepfe['retry-after'] === undefined) this.maengel.retry.push(`${wo}: ${a.code} ohne Retry-After.`);
    const text = JSON.stringify([a.fehler.message, a.fehler.details]);
    if (VERRAT.test(text)) this.maengel.verrat.push(`${wo}: ${text.slice(0, 200)}`);
  }

  /** Vergleicht eine Antwort mit der erwarteten: Kürzel (null heißt angenommen) und Art. Statt invalid_request gilt immer auch invalid_data und umgekehrt. */
  erwarte(p, a, code, { unterschrieben, was = '' } = {}) {
    // Von Unbekannten braucht ein Server nur wenige Nachrichten anzunehmen (04, Abschnitt 8).
    const fremd = a.nachricht ? !this.verbundene.has(a.nachricht.from) : this.verbundene.size === 0;
    if (a.code === 'rate_limited' && fremd) p.auslassen('Der Server drosselt Anfragen unbekannter Staaten. Setze die Grenze für den Test höher.');
    const genannt = [code].flat();
    const codes = genannt.some((c) => FORM_ODER_INHALT.includes(c)) ? [...new Set([...genannt, ...FORM_ODER_INHALT])] : genannt;
    const beschreibe = (c, u) => `${c === null ? 'angenommen' : c}${u === undefined ? '' : u ? ', unterschrieben' : ', ohne Unterschrift'}`;
    const ist = a.art === 'keine' ? a.roh.fehler : a.art === 'fremd' ? `HTTP ${a.status} ohne µLink-Antwort` : `${beschreibe(a.code, a.art === 'quittung')}${a.fehler?.message ? ` („${String(a.fehler.message).slice(0, 160)}“)` : ''}`;
    const passt = (a.art === 'quittung' || a.art === 'einfach') && codes.includes(a.code) && (unterschrieben === undefined || (a.art === 'quittung') === unterschrieben);
    p.wahr(passt, `${was === '' ? '' : `${was}: `}erwartet ${genannt.map((c) => beschreibe(c, unterschrieben)).join(' oder ')}, erhalten ${ist}.`);
    return a;
  }

  // Leseendpunkte

  /** Ruft einen Leseendpunkt ab und liest das JSON. */
  async lies(url, optionen) {
    const roh = await hole(url, optionen);
    let wert;
    try {
      const gelesen = liesJson(liesUtf8(roh.bytes));
      wert = gelesen.wert;
      this.maengel.json.push(...gelesen.maengel.map((m) => `${url}: ${m}`));
    } catch {
      wert = undefined;
    }
    const text = wert?.error ? JSON.stringify(wert.error) : '';
    if (VERRAT.test(text)) this.maengel.verrat.push(`${url}: ${text.slice(0, 200)}`);
    return { ...roh, wert };
  }

  /** Öffnet ein JWS des geprüften Staates: Typ, Schema, Unterschrift, Zuständigkeit. Wirft bei einem Verstoß. */
  oeffne(jws, art, { zeitfeld = 'time', frisch = true, urheber, akte = this.ziel.akte } = {}) {
    const teile = zerlege(jws, `mulink-${art}+jws`);
    const inhalt = ohneNull(teile.inhalt);
    const name = art === 'status' ? 'credential-status' : art;
    const verstoesse = [...teile.maengel, ...this.spez.schemata.pruefe(name, this.vorbereitenNachweis(inhalt))];
    if (urheber !== undefined && inhalt[urheber] !== teile.staat) verstoesse.push(`${urheber} ist nicht der Unterzeichner.`);
    if (verstoesse.length > 0) throw new Verstoss('invalid_data', verstoesse.join(' '));
    pruefeMitAkte(teile, akte, liesZeit(inhalt[zeitfeld]), frisch);
    return { inhalt, teile };
  }

  /**
   * Führt einen Befehl der Bedienerseite aus.
   * @returns {Promise<{status: number, ausgabe: string}>}
   */
  fuehreAus(befehl, werte) {
    return new Promise((fertig) => {
      const prozess = spawn('/bin/sh', ['-c', befehl], { env: { ...process.env, ...werte }, stdio: ['ignore', 'pipe', 'pipe'] });
      let ausgabe = '';
      const uhr = setTimeout(() => prozess.kill('SIGTERM'), 60000);
      for (const strom of [prozess.stdout, prozess.stderr]) strom.on('data', (t) => (ausgabe = (ausgabe + t).slice(-2000)));
      prozess.on('error', (e) => {
        clearTimeout(uhr);
        fertig({ status: 127, ausgabe: e.message });
      });
      prozess.on('close', (status) => {
        clearTimeout(uhr);
        fertig({ status: status ?? 1, ausgabe: ausgabe.trim() });
      });
    });
  }
}
