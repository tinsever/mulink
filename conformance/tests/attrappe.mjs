// Ein kleiner, vollständiger µLink-Server für die Tests des Prüfprogramms. Er baut auf src/staat.mjs auf und
// kann über `ausnahmen` einzelne Regeln absichtlich verletzen. Keine Vorlage für den Betrieb: Alles liegt im Speicher.
import http from 'node:http';
import { Verstoss, schreibDatum, schreibZeit, liesZeit, uuid } from '../src/werte.mjs';
import { ohneNull } from '../src/json.mjs';
import { zerlege } from '../src/jws.mjs';
import { alsHttps, findeStaat } from '../src/auffinden.mjs';
import { einzeln, hole } from '../src/http.mjs';
import { Staat, themaPasst } from '../src/staat.mjs';
import { ARTEN, Vorgangsschnittstelle, pruefeWirtschaft } from './attrappe-wirtschaft.mjs';

/** Lehnt ein Beteiligter einen Eintrag so ab, hält der Protokollführer den Vorgang an (05, Abschnitt 10). */
const ABLEHNUNG_HAELT_AN = ['conflict', 'invalid_transition', 'invalid_data', 'invalid_request', 'invalid_signature', 'unknown_key', 'not_allowed'];
const ENDPUNKTE = ['inbox', 'entities', 'status', 'events', 'definitions', 'services'];

export class Attrappe extends Staat {
  /**
   * @param {object} o
   * @param {string[]} [o.ausnahmen] Regeln, die der Server verletzt
   * @param {number[]} [o.wartezeiten] Millisekunden bis zur ersten, zweiten … Wiederholung
   * @param {'selbst'|'steuerung'} [o.annahme] ob er Anfragen von selbst nach kurzer Zeit annimmt
   */
  static async starte({ spez, ausnahmen = [], wartezeiten = [300, 600, 1200], annahme = 'selbst', faehigkeiten } = {}) {
    let attrappe;
    const server = http.createServer((q, a) => attrappe.bediene(q, a));
    await new Promise((r) => {
      server.listen(0, '127.0.0.1', r);
    });
    const adresse = `127.0.0.1:${server.address().port}`;
    const url = (was) => `http://${adresse}/index?was=${was}`;
    attrappe = new Attrappe({
      spez, name: 'Attrappe', adresse, ausnahmen: new Set(ausnahmen), vorbereiten: alsHttps,
      faehigkeiten: faehigkeiten ?? [...['mail', 'events', 'credentials', 'cases.generic'].map((id) => ({ id, versions: [1] })), ...['visa.application', 'treaty', ...ARTEN].map((id) => ({ id, versions: [1] }))],
      endpunkte: Object.fromEntries(ENDPUNKTE.map((n) => [n, url(n)])),
      aufloesen: (gesucht) => findeStaat(gesucht, (ort) => this.hole(`http://${ort}/.well-known/mulink.json`, attrappe), { schemata: spez.schemata, vorbereiten: alsHttps }).catch((e) => {
        throw attrappe.ausnahmen.has('ohne-staat-endgueltig') && /führt dort keinen Staat/.test(e.message) ? new Verstoss('invalid_signature', e.message) : e;
      }),
    });
    Object.assign(attrappe, { server, wartezeiten, annahmeart: annahme, uhren: new Set(), laeuft: true });
    attrappe.amt = attrappe.neuerTeilnehmer({ name: 'Einwanderungsamt', adresse: 'einwanderungsamt', art: 'institution' });
    attrappe.figur = attrappe.neuerTeilnehmer({ name: 'Clara Degen', adresse: 'clara.degen' });
    attrappe.neuerTeilnehmer({ name: 'Heimliche Figur', adresse: 'heimlich', listed: false });
    attrappe.schnittstelle = `http://${adresse}/anwendung?x=1`;
    attrappe.zugangsschluessel = `mulink_${uuid().replaceAll('-', '')}`;
    attrappe.takt = setInterval(() => attrappe.pruefeFristen(), 100);
    return attrappe;
  }

  /** Mit der Ausnahme „umleitungen“ folgt der Server beliebig vielen Umleitungen. */
  static async hole(url, attrappe) {
    if (!attrappe.ausnahmen.has('umleitungen')) return hole(url);
    let ziel = url;
    for (let n = 0; n < 20; n++) {
      const a = await einzeln(ziel);
      if (!a.koepfe.location) return a;
      ziel = new URL(a.koepfe.location, ziel).href;
    }
    return null;
  }

  async beende() {
    this.laeuft = false;
    clearInterval(this.takt);
    this.uhren.forEach(clearTimeout);
    this.server.closeAllConnections();
    await new Promise((r) => {
      this.server.close(r);
    });
  }

  spaeter(ms, tu) {
    const uhr = setTimeout(() => {
      this.uhren.delete(uhr);
      if (this.laeuft) tu();
    }, ms);
    this.uhren.add(uhr);
  }

  async bediene(anfrage, antwort) {
    const teile = [];
    for await (const t of anfrage) teile.push(t);
    const bytes = Buffer.concat(teile);
    const url = new URL(anfrage.url, 'http://attrappe');
    let koepfe = { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' };
    let ergebnis;
    if (url.pathname === '/.well-known/mulink.json') {
      koepfe = { 'Content-Type': 'application/json', 'Access-Control-Allow-Origin': '*', 'Cache-Control': 'public, max-age=60' };
      ergebnis = { status: 200, koerper: this.verfaelscheHost({ mulink: '1.0', states: [this.hosteintrag({ default: true })] }) };
    } else if (url.pathname === '/steuerung') {
      try {
        ergebnis = { status: 200, koerper: (await this.steuere(JSON.parse(bytes.toString('utf8')))) ?? {} };
      } catch (e) {
        ergebnis = { status: 500, koerper: { fehler: e.message } };
      }
    } else if (url.pathname === '/anwendung') ergebnis = await this.bedieneAnwendung(anfrage, url.searchParams, bytes);
    else if (url.searchParams.get('was') === 'inbox') ergebnis = await this.empfange({ methode: anfrage.method, bytes });
    else if (url.searchParams.get('was') === 'services') {
      ergebnis = { status: 200, koerper: { services: [{ type: 'visa.application', title: 'Visum', institution: this.kurzform(this.amt) }, ...(this.ausnahmen.has('nennt-bank') ? [{ type: 'bank.account', title: 'Konto', institution: this.kurzform(this.amt) }] : [])] } };
    } else ergebnis = this.lies(url.searchParams.get('was'), url.searchParams);
    ergebnis = this.verfaelsche(ergebnis, url.searchParams.get('was'));
    if (ergebnis.status === 401 && !this.ausnahmen.has('kopf-401')) koepfe['WWW-Authenticate'] = 'MuLink';
    if (ergebnis.koerper.error?.temporary && !this.ausnahmen.has('kopf-retry-after')) koepfe['Retry-After'] = '30';
    if (this.ausnahmen.has('kopf-no-store')) delete koepfe['Cache-Control'];
    if (!antwort.destroyed) antwort.writeHead(ergebnis.status, koepfe).end(JSON.stringify(ergebnis.koerper));
  }

  /** Stellen für Gegenproben: verändern eine fertige Antwort. */
  verfaelsche = (ergebnis) => ergebnis;
  verfaelscheHost = (dokument) => dokument;

  // Zustellen

  aussenden(an, typ, body) {
    if (this.ausnahmen.has(`stumm-${typ}`)) return;
    const partner = this.partner.get(an);
    // Solange link.* unterwegs ist, warten alle anderen Nachrichten an denselben Staat (03, Abschnitt 4).
    if (typ.startsWith('link.')) partner.wartend ??= [];
    else if (partner?.wartend && !this.ausnahmen.has('link-ueberholen')) return void partner.wartend.push([typ, body]);
    const jws = this.nachricht(an, typ, body, this.ausnahmen.has('eigene-laufzeit') ? { ablauf: this.uhr() + 90 * 86400 } : {});
    this.spaeter(0, () => this.stelleZu({ an, typ, body, jws, versuch: 0 }));
  }

  /** Eine Zustellung ist gelungen oder endgültig gescheitert. */
  erledigt(m) {
    const partner = this.partner.get(m.an);
    if (!m.typ.startsWith('link.') || !partner.wartend) return;
    const wartend = partner.wartend;
    delete partner.wartend;
    wartend.forEach(([typ, body]) => this.aussenden(m.an, typ, body));
  }

  async stelleZu(m) {
    const profil = this.partner.get(m.an)?.profil;
    if (!profil) return;
    let ziel = profil.endpoints.inbox;
    if (this.ausnahmen.has('parameter')) ziel = ziel.split('&')[0];
    let a = await einzeln(ziel, { methode: 'POST', koepfe: { 'Content-Type': 'application/json' }, koerper: Buffer.from(JSON.stringify({ message: m.jws })) });
    if (a.status === 307 && this.ausnahmen.has('umleitungen')) a = await einzeln(a.koepfe.location, { methode: 'POST', koerper: Buffer.from(JSON.stringify({ message: m.jws })) });
    let koerper = {};
    try {
      koerper = JSON.parse(a.bytes.toString('utf8'));
    } catch {
      // Keine Antwort von µLink. Das gilt als vorübergehend.
    }
    const q = koerper.receipt ? zerlege(koerper.receipt).inhalt : null;
    if (q?.status === 'accepted') await this.nachZustellung(m, q.result);
    else if (this.istVoruebergehend(q, koerper.error)) return this.wiederhole(m, Number(a.koepfe['retry-after'] ?? 0));
    else if (q && m.typ === 'case.entry' && (ABLEHNUNG_HAELT_AN.includes(q.error.code) || this.ausnahmen.has('ablehnung-immer')) && !this.ausnahmen.has('ablehnung-egal') && !this.ausnahmen.has(`ablehnung-${q.error.code}`)) this.vorgaenge.get(zerlege(m.body.entry).inhalt.case).angehalten = q.error.message;
    return this.erledigt(m);
  }

  /** 04, Abschnitte 6 und 7: unknown_key ist nur in der einfachen Antwort nicht gleich endgültig. */
  istVoruebergehend(quittung, einfach) {
    const fehler = quittung?.error ?? einfach;
    if (!fehler || fehler.temporary) return true;
    return fehler.code === 'unknown_key' && (quittung ? this.ausnahmen.has('unknown-key-wiederholen') : !this.ausnahmen.has('unknown-key-sofort'));
  }

  wiederhole(m, mindestens) {
    if (m.versuch >= this.wartezeiten.length) return void this.erledigt(m);
    // Die Tests kürzen die Wartezeiten. Retry-After wird deshalb im selben Verhältnis gekürzt, außer der Test prüft es.
    const warte = this.ausnahmen.has('ohne-retry-after') ? this.wartezeiten[m.versuch] : Math.max(this.wartezeiten[m.versuch], mindestens * 1000);
    const jws = this.ausnahmen.has('neue-bytes') ? this.nachricht(m.an, m.typ, m.body) : m.jws;
    this.spaeter(warte, () => this.stelleZu({ ...m, jws, versuch: m.versuch + 1 }));
  }

  async nachZustellung(m, ergebnis) {
    if (m.typ === 'case.list') this.vergleicheListe(m.an, ergebnis.cases);
    if (m.typ === 'event.subscribe' && !this.ausnahmen.has('abo-trotz-ablehnung')) ergebnis.denied.forEach((t) => this.partner.get(m.an).meineAbos.delete(t));
    if (m.typ !== 'case.sync') return;
    const vorgang = this.vorgaenge.get(m.body.case);
    if (this.ausnahmen.has('fremde-antwort-wirkt') && vorgang && !this.istBeteiligt(vorgang, m.an) && ergebnis.known) vorgang.angehalten = 'Ein anderer Staat behauptet etwas anderes.';
    if (vorgang && !this.istBeteiligt(vorgang, m.an)) return;
    for (const jws of ergebnis.entries ?? []) {
      try {
        this.uebernimmEintrag(jws);
      } catch {
        return;
      }
    }
  }

  /** case.list auswerten (05, Abschnitt 8) */
  vergleicheListe(an, liste) {
    for (const c of liste) {
      const v = this.vorgaenge.get(c.case);
      if (v && !this.istBeteiligt(v, an)) {
        // Sonst verriete das Schweigen, dass es den Vorgang gibt. Die Antwort übergeht nachZustellung.
        if (!this.ausnahmen.has('fremde-liste-schweigt')) this.aussenden(an, 'case.sync', { case: c.case, after: this.ausnahmen.has('fremde-liste-stand') ? v.stand.kopf.seq : 0 });
        continue;
      }
      const eigen = v?.eintraege.find((e) => e.seq === c.seq);
      if (eigen && eigen.digest === c.digest) continue;
      if (eigen && this.ausnahmen.has('angabe-haelt-an')) v.angehalten = 'Die Prüfsummen sind verschieden.';
      else if (eigen && this.ausnahmen.has('angabe-egal')) continue;
      else if (eigen || c.seq > (v?.stand.kopf.seq ?? 0)) this.aussenden(an, 'case.sync', { case: c.case, after: eigen ? c.seq - 1 : v?.stand.kopf.seq ?? 0 });
    }
  }

  pruefeFachlich(schritt, vorgang, neu) {
    if (this.ausnahmen.has('beteiligter-prueft-nicht') && vorgang && vorgang.host !== this.id) return;
    const haeltAn = !this.ausnahmen.has('fachlich-ohne-anhalten');
    try {
      pruefeWirtschaft(this, schritt, vorgang, neu);
    } catch (e) {
      // Bei einem fremden Protokoll hält uebernimmEintrag den Vorgang an.
      if (!haeltAn && vorgang && vorgang.host !== this.id) throw Object.assign(e, { ohneAnhalten: true });
      throw e;
    }
  }

  halteAn(vorgang, code, text, fehler) {
    super.halteAn(fehler?.ohneAnhalten ? undefined : vorgang, code, text);
  }

  // Weitere Stellen für Gegenproben

  async teilB(n, teile, partner) {
    const jetzt = Date.now();
    partner.zeiten = (partner.zeiten ?? []).filter((z) => z > jetzt - 60000).concat(jetzt);
    if (partner.zeiten.length > 600) throw new Verstoss('rate_limited', 'Zu viele Nachrichten.');
    if (this.ausnahmen.has('notiz-wirkt') && n.type === 'link.end') this.ende(n.body, partner);
    return super.teilB(n, teile, partner);
  }

  statusAnnehmen(body, partner) {
    const unbrauchbar = body.reason !== undefined && (typeof body.reason !== 'string' || [...body.reason].length > 1000);
    if (this.ausnahmen.has('grund-still') && unbrauchbar) return { known: true };
    if (this.ausnahmen.has('grund-bytes') && typeof body.reason === 'string' && Buffer.byteLength(body.reason) > 1000) throw new Verstoss('invalid_data', 'reason ist zu lang.');
    return super.statusAnnehmen(body, partner);
  }

  abonnieren(body, partner) {
    const beruehrt = (x, y) => themaPasst(x, y.replace(/\*$/, 'x.y')) || themaPasst(y, x.replace(/\*$/, 'x.y'));
    this.verweigert = this.gesperrt ? (t) => this.gesperrt.an === partner.id && (this.ausnahmen.has('sperre-genau') ? t === this.gesperrt.muster : beruehrt(t, this.gesperrt.muster)) : this.verweigert;
    if (this.ausnahmen.has('abgelehnt-sendet')) body.topics.forEach((t) => partner.abos.add(t));
    return super.abonnieren(body, partner);
  }

  nachweisAnnehmen(body, partner) {
    const c = ohneNull(zerlege(body.credential).inhalt);
    if (this.ausnahmen.has('ersetzt-still') && this.findeNachweis(partner.id, c.id)?.geprueft === false) return {};
    return super.nachweisAnnehmen(body, partner);
  }

  merkeNachweis(aussteller, jws, inhalt, geprueft) {
    super.merkeNachweis(aussteller, jws, inhalt, geprueft);
    if (this.ausnahmen.has('ersetzt-ohne-status')) delete this.findeNachweis(aussteller, inhalt.id).status;
  }

  pruefeNachweis(...angaben) {
    if (!this.ausnahmen.has('ausgestellt-angaben-liste')) super.pruefeNachweis(...angaben);
  }

  async pruefeVorstellung(n) {
    const neu = !this.partner.has(n.from);
    await super.pruefeVorstellung(n);
    if (!neu || !this.ausnahmen.has('adresse-ist-staat')) return;
    const partner = this.partner.get(n.from);
    const voriger = [...this.partner.values()].find((p) => p !== partner && p.profil.address === partner.profil.address);
    if (voriger) partner.stand = voriger.stand;
  }

  // Was der Betreiber und die Behörde tun

  verbindungsanfrage(body, partner) {
    const ergebnis = super.verbindungsanfrage(body, partner);
    if (partner.stand === 'invited' && this.annahmeart === 'selbst') this.spaeter(400, () => partner.stand === 'invited' && this.nimmAn(partner.id));
    return ergebnis;
  }

  nimmAn(id) {
    super.nimmAn(id);
    this.abonniere(id);
  }

  abonniere(id) {
    const partner = this.partner.get(id);
    if (!partner.profil.capabilities.some((f) => f.id === 'events')) return;
    ['news.*', 'diplomacy.*', 'state.*'].forEach((t) => partner.meineAbos.add(t));
    this.aussenden(id, 'event.subscribe', { topics: ['news.*', 'diplomacy.*', 'state.*'] });
  }

  eigenerSchritt(vorgang, aktion, daten, zusatz = {}) {
    const v = this.vorgaenge.get(vorgang);
    const rolle = v.art.actions[aktion].by.find((r) => v.stand.beteiligte[r]?.[0]?.state === this.id);
    const fuer = this.teilnehmer.get(v.stand.beteiligte[rolle][0].id);
    return this.schritt({ vorgang, typ: v.type, version: v.version, aktion, rolle, fuer, daten, basis: v.stand.kopf, ...zusatz });
  }

  handle(...angaben) {
    return this.nimmSchrittAuf(this.eigenerSchritt(...angaben), this.id);
  }

  async steuere({ PRUEF_HANDLUNG: was, PRUEF_VORGANG: vorgang, PRUEF_KENNUNG: kennung, PRUEF_AN: an, PRUEF_SICHTBARKEIT: visibility, PRUEF_MUSTER: muster }) {
    if (was === undefined) return this.nimmAn(kennung);
    if (was === 'rueckfrage') return void this.handle(vorgang, 'ask', { question: 'Wozu?' });
    if (was === 'erteilen') {
      const v = this.vorgaenge.get(vorgang);
      const [inhaber] = v.stand.beteiligte.applicant;
      const daten = { validFrom: '2099-02-10', validUntil: '2099-02-20' };
      const { purpose } = v.stand.akte;
      const credential = this.stelleAus({ art: 'visa', titel: 'Visum', aussteller: this.teilnehmer.get(v.stand.beteiligte.authority[0].id), inhaber: { id: inhaber.id, name: inhaber.name }, angaben: { purpose }, von: daten.validFrom, bis: daten.validUntil, vorgang, statusUrl: `https://${this.adresse}/status` });
      return void this.handle(vorgang, 'grant', { ...daten, credential });
    }
    if (was === 'widerrufen') {
      const v = this.vorgaenge.get(vorgang);
      this.handle(vorgang, 'revoke', { reason: 'Prüfung' });
      if (this.ausnahmen.has('widerruf-ohne-status')) this.ausgestellt.get(v.nachweis).status = 'valid';
      this.ausgestellt.get(v.nachweis).grund = 'Prüfung';
      return void this.aussenden(v.stand.beteiligte.applicant[0].state, 'credential.status', { status: this.statusauskunft(v.nachweis), reason: 'Prüfung' });
    }
    if (was === 'ereignis') {
      const e = { mulink: '1.0', id: uuid(), topic: 'news.article', origin: this.id, source: this.kurzform(this.amt), time: schreibZeit(this.uhr()), title: 'Meldung', visibility, data: {} };
      const jws = this.unterschreibe('event', e);
      this.eigeneEreignisse.push({ jws, inhalt: e });
      for (const p of this.partner.values()) if (p.stand === 'connected' && (this.ausnahmen.has('ereignis-an-alle') || [...p.abos].some((m) => themaPasst(m, e.topic)))) this.aussenden(p.id, 'event.publish', { event: jws });
      return { id: e.id };
    }
    if (was === 'anerkennung') {
      const e = { mulink: '1.0', id: uuid(), topic: 'diplomacy.recognition', origin: this.id, source: this.kurzform(this.teilnehmer.get(`${this.id}.state`)), time: schreibZeit(this.uhr()), title: 'Anerkennung', visibility: 'public', data: { state: kennung, status: 'recognized' } };
      const jws = this.unterschreibe('event', e);
      this.eigeneEreignisse.push({ jws, inhalt: e });
      for (const p of this.partner.values()) if (p.stand === 'connected' && ((p.id === kennung && !this.ausnahmen.has('anerkennung-nur-abo')) || [...p.abos].some((m) => themaPasst(m, e.topic)))) this.aussenden(p.id, 'event.publish', { event: jws });
      return;
    }
    if (was === 'abosperre') {
      this.gesperrt = { an: kennung, muster };
      return void this.partner.get(kennung).abos.delete(muster);
    }
    if (was === 'post') {
      const partner = [...this.partner.values()].find((p) => an.endsWith(`@${p.profil.address}`));
      const ort = `${partner.profil.endpoints.entities}&name=${an.split('@')[0]}`;
      const t = ohneNull(zerlege(JSON.parse((await hole(ort)).bytes.toString('utf8')).entity).inhalt);
      const id = uuid();
      return void this.aussenden(partner.id, 'mail.send', { mail: { id, thread: id, from: this.kurzform(this.amt), to: [{ id: t.id, name: t.name, address: t.address, kind: t.kind }], subject: 'Guten Tag', text: 'Post der Attrappe', official: true, sentAt: schreibZeit(this.uhr()) }, recipients: [t.id] });
    }
    if (was === 'abgleich') return void this.aussenden([...this.partner.values()].find((p) => p.profil.address === an).id, 'case.list', {});
    if (was === 'anfrage') {
      const neu = await this.aufloesen(an);
      this.partner.set(neu.profil.id, { id: neu.profil.id, stand: 'requested', abos: new Set(), meineAbos: new Set(), ...neu });
      return void this.aussenden(neu.profil.id, 'link.request', { address: this.adresse, profile: this.profil() });
    }
    throw new Error(`Unbekannte Handlung ${was}`);
  }

  /** Je Verkäufer zählt die neueste Liste (08, Abschnitt 10.1). */
  angebote(staat) {
    const listen = new Map();
    for (const { inhalt: e } of this.ereignisse.values()) {
      if (e.topic !== 'trade.offer' || (staat && e.origin !== staat) || (e.data.seller?.id !== e.source.id && !this.ausnahmen.has('angebot-verkaeufer'))) continue;
      listen.set(e.source.id, e.data.offers.map((o) => ({ ...o, seller: e.source })));
    }
    return [...listen.values()].flat();
  }

  // Schnittstelle für eigene Programme (Kapitel 10), nur die Aufrufe des Prüfprogramms

  async bedieneAnwendung(anfrage, parameter, bytes) {
    try {
      if (anfrage.headers.authorization !== `Bearer ${this.zugangsschluessel}`) return { ...this.einfacherFehler(new Verstoss('invalid_signature', 'Der Zugangsschlüssel ist falsch.')), status: 401 };
      const [was, kennung, handlung] = parameter.get('path').split('/');
      if (was === 'me') return { status: 200, koerper: { state: { id: this.id, name: this.name }, app: { id: 'pruefung', name: 'Prüfung', scopes: ['*'], topics: ['*'] }, actsFor: [this.amt, this.figur].map((t) => this.kurzform(t)) } };
      if (was === 'credentials') return { status: 200, koerper: await this.zeigeNachweis(kennung, parameter.get('issuer')) };
      if (was === 'wisim' && kennung === 'offers') return { status: 200, koerper: { offers: this.angebote(parameter.get('state')) } };
      const vorgaenge = new Vorgangsschnittstelle(this);
      if (was === 'cases' && kennung === undefined && bytes.length > 0) return await vorgaenge.eroeffne(JSON.parse(bytes.toString('utf8')));
      if (was === 'cases' && handlung === undefined) {
        if (!this.vorgaenge.has(kennung)) throw new Verstoss('not_found', 'Diesen Vorgang gibt es hier nicht.');
        return { status: 200, koerper: vorgaenge.zeige(this.vorgaenge.get(kennung)) };
      }
      if (was === 'cases' && handlung === 'actions') {
        const { action, data, seq, step } = JSON.parse(bytes.toString('utf8'));
        const v = this.vorgaenge.get(kennung);
        if (v.stand.kopf.seq !== seq) throw new Verstoss('conflict', 'Der Vorgang ist inzwischen weiter.');
        const { issues, by } = v.art.actions[action];
        const person = (rolle) => v.stand.beteiligte[rolle][0];
        const { id, name } = issues ? person(issues.subject) : {};
        const angaben = this.ausnahmen.has('ausgestellt-angaben-liste') ? [] : {};
        const credential = issues ? { credential: this.stelleAus({ art: issues.kind, titel: issues.title, aussteller: this.teilnehmer.get(person(by[0]).id), inhaber: { id, name }, angaben, von: schreibDatum(this.uhr()), vorgang: kennung }) } : {};
        await vorgaenge.schicke(v.host, this.eigenerSchritt(kennung, action, { ...data, ...credential }, { step }));
        return { status: 201, koerper: vorgaenge.zeige(v) };
      }
      throw new Verstoss('not_found', 'Diesen Pfad gibt es nicht.');
    } catch (e) {
      if (this.ausnahmen.has('schnittstelle-kuerzel') && ['conflict', 'invalid_transition'].includes(e.code) && parameter.get('path').startsWith('cases')) e.code = 'invalid_data';
      return this.einfacherFehler(e instanceof Verstoss ? e : new Verstoss('internal', e.message));
    }
  }

  /** @param {string} gesucht Nummer oder Prüfcode, also das JWS selbst */
  async zeigeNachweis(gesucht, aussteller) {
    if (this.ausnahmen.has('nummer-issuer-egal')) aussteller = null;
    const treffer = [...this.nachweise.values()].filter((c) => c.jws === gesucht || (c.inhalt.id === gesucht && (aussteller === null || c.inhalt.issuer.state === aussteller)));
    if (treffer.length === 0) throw new Verstoss('not_found', 'Diesen Nachweis gibt es hier nicht.');
    if (treffer.length > 1 && !this.ausnahmen.has('nummer-erster')) throw new Verstoss('conflict', 'Diese Nummer haben mehrere Aussteller vergeben.');
    const [c] = treffer;
    const { id, issuer } = c.inhalt;
    const auskunft = await einzeln(`${this.partner.get(issuer.state).profil.endpoints.status}&id=${id}`);
    if (auskunft.status === 200 && c.status?.status !== 'revoked') c.status = ohneNull(zerlege(JSON.parse(auskunft.bytes.toString('utf8')).status).inhalt);
    const angaben = this.ausnahmen.has('angaben-liste') && Object.keys(c.inhalt.claims).length === 0 ? [] : c.inhalt.claims;
    return { authentic: c.geprueft || this.ausnahmen.has('ungeprueft-echt'), status: c.status?.status ?? 'unknown', live: auskunft.status === 200, credential: { ...c.inhalt, claims: angaben }, issuer: issuer.state, notes: [] };
  }

  pruefeFristen() {
    for (const v of this.vorgaenge.values()) {
      const frist = v.art.states[v.stand.zustand]?.deadline;
      // Bei fremden Vorgangsarten entscheidet ein Mensch (05, Abschnitt 11).
      if (v.type.includes(':') && !this.ausnahmen.has('fremde-frist')) continue;
      if (v.host !== this.id || !frist || !(liesZeit(v.stand.akte[frist.field]) < this.uhr())) continue;
      this.handle(v.case, frist.action, {}, { actor: { name: 'Fristablauf', automated: true } });
    }
  }
}
