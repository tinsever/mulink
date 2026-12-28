// Kapitel 06, Abschnitte 3 bis 6: Ereignisse abonnieren, veröffentlichen, empfangen und nachladen.
import { randomUUID } from 'node:crypto';
import { Fehler } from './fehler.mjs';
import { lesen, TYP } from './jws.mjs';
import { mitParametern, MIB } from './netz.mjs';
import { ausJson, heimat, istBehoerde, istObjekt, STAAT, VERSION, zeit, zeittext } from './werte.mjs';

const MUSTER = /^(\*|[a-z0-9:._-]{1,95}(\.\*)?)$/;
const VON_ANFANG_AN = ['news.*', 'diplomacy.*', 'state.*'];

export const passt = (muster, thema) => muster === '*' || muster === thema || (muster.endsWith('.*') && thema.startsWith(muster.slice(0, -1)));

/** Diese Themen sind amtlich. Es sprechen nur der Staat und seine Behörden (Abschnitt 3, „Wer spricht“). */
const AMTLICH = ['news.announcement', 'diplomacy.treaty', 'state.office', 'economy.statistics', 'trade.sanction'];
/** In `data` dieser Themen steht der Herausgeber noch einmal. Weicht er ab, zählt `data` nicht. */
const HERAUSGEBER = { 'trade.offer': 'seller', 'exchange.prices': 'exchange', 'exchange.listing': 'exchange' };
const nenntAnderen = (thema, quelle, daten) => Object.hasOwn(HERAUSGEBER, thema) && istObjekt(daten[HERAUSGEBER[thema]]) && daten[HERAUSGEBER[thema]].id !== quelle;

/** Eine Anerkennung spricht nur der Staat selbst aus. Mit einer anderen Quelle ist sie nur eine Nachricht (Abschnitt 6, Regel 1). */
const istAnerkennung = (e) => e.topic === 'diplomacy.recognition' && e.source.id === `${e.origin}.state`;

export class Ereignisse {
  constructor(staat) {
    this.staat = staat;
    this.empfang = {
      'event.publish': (von, body) => this.#empfangen(von, body.event),
      'event.subscribe': (von, body) => {
        for (const muster of this.#muster(body)) staat.speicher.tun("INSERT OR IGNORE INTO abos VALUES (?, 'bei uns', ?)", von, muster);
        return { denied: [] };
      },
      'event.unsubscribe': (von, body) => {
        for (const muster of this.#muster(body)) staat.speicher.tun("DELETE FROM abos WHERE staat = ? AND richtung = 'bei uns' AND muster = ?", von, muster);
      },
    };
    this.antworten = {
      'event.subscribe': ({ an, stand, result, fehler, body }) => {
        // Was der Herausgeber verweigert, gilt auf beiden Seiten nicht als abonniert (Abschnitt 4).
        const verweigert = stand === 'zugestellt' ? [result.denied ?? []].flat() : body.topics;
        for (const muster of verweigert) staat.speicher.tun("DELETE FROM abos WHERE staat = ? AND richtung = 'von uns' AND muster = ?", an, muster);
        if (fehler) staat.melden(`Das Abo bei ${staat.partner(an).profil.name} kam nicht zustande: ${fehler.message}`);
        else staat.nebenbei(() => this.nachladen(an).catch((grund) => staat.melden(`Frühere Ereignisse ließen sich nicht laden: ${grund.message}`)));
      },
    };
  }

  #muster({ topics }) {
    if (!Array.isArray(topics) || topics.length < 1 || topics.length > 50 || !topics.every((t) => typeof t === 'string' && MUSTER.test(t))) {
      throw new Fehler('invalid_data', 'Erwartet werden 1 bis 50 Themenmuster.', { details: { field: 'topics' } });
    }
    return topics;
  }

  // ---- Abos ----

  nachVerbindung(id) {
    if (this.staat.kann(this.staat.partner(id), 'events')) this.abonnieren(id, VON_ANFANG_AN);
  }

  abonnieren(id, topics) {
    const { staat } = this;
    if (!staat.kann(staat.partner(id), 'events')) throw new Fehler('unsupported', 'Dieser Staat veröffentlicht keine Ereignisse.');
    staat.speicher.zusammen(() => {
      for (const muster of this.#muster({ topics })) staat.speicher.tun("INSERT OR IGNORE INTO abos VALUES (?, 'von uns', ?)", id, muster);
      staat.versand.einreihen(id, 'event.subscribe', { topics });
    });
  }

  abbestellen(id, topics) {
    const { staat } = this;
    staat.speicher.zusammen(() => {
      for (const muster of this.#muster({ topics })) staat.speicher.tun("DELETE FROM abos WHERE staat = ? AND richtung = 'von uns' AND muster = ?", id, muster);
      staat.versand.einreihen(id, 'event.unsubscribe', { topics });
    });
  }

  #abonniert(staat, richtung, thema) {
    return this.staat.speicher.alle('SELECT muster FROM abos WHERE staat = ? AND richtung = ?', staat, richtung).some(({ muster }) => passt(muster, thema));
  }

  // ---- Veröffentlichen ----

  /** Veröffentlicht ein Ereignis. `an` nennt die Staaten bei der Sichtbarkeit `selected`. */
  veroeffentlichen({ von = 'staat', durch, thema, titel, kurz, text, sichtbar = 'public', daten = {}, ersetzt, an = [] }) {
    const { staat } = this;
    staat.handlungsfaehig();
    const quelle = staat.handelnder(von);
    if (thema === 'diplomacy.recognition' && quelle.art !== 'state') throw new Fehler('not_allowed', 'Eine Anerkennung spricht nur der Staat selbst aus.');
    if (!this.#darfHerausgeben(thema, quelle.art, staat.id, quelle.id, ersetzt)) throw new Fehler('not_allowed', 'Dieses Thema ist amtlich. Es sprechen nur der Staat und seine Behörden.');
    if (nenntAnderen(thema, quelle.id, daten)) throw new Fehler('invalid_data', 'Die Angaben nennen einen anderen Herausgeber.', { details: { field: `data.${HERAUSGEBER[thema]}` } });
    const id = randomUUID();
    const inhalt = {
      mulink: '1.0', id, topic: thema, origin: staat.id, source: { ...staat.kurzform(quelle), actor: staat.actor(quelle, durch) },
      time: zeittext(staat.uhr()), title: titel, ...(kurz && { summary: kurz }), ...(text && { body: text }),
      visibility: sichtbar, data: daten, ...(ersetzt && { replaces: ersetzt }),
    };
    const verstoss = staat.schemas.fehler('event', inhalt);
    if (verstoss) throw new Fehler('invalid_data', `${verstoss.feld} ${verstoss.text}.`);
    staat.speicher.zusammen(() => {
      const jws = staat.unterschreiben(TYP.ereignis, inhalt);
      this.#speichern(jws, inhalt);
      for (const partner of staat.partnerliste('connected')) {
        if (!staat.kann(partner, 'events')) continue;
        const betroffen = thema === 'diplomacy.recognition' && daten.state === partner.id;
        const gewuenscht = sichtbar === 'selected' ? an.includes(partner.id) : this.#abonniert(partner.id, 'bei uns', thema);
        if (gewuenscht || betroffen) staat.versand.einreihen(partner.id, 'event.publish', { event: jws });
      }
    });
    return id;
  }

  /** Darf diese Art von Teilnehmer das Thema herausgeben? Ein eigenes früheres Ereignis darf jeder zurückziehen. */
  #darfHerausgeben(thema, art, herkunft, quelle, ersetzt) {
    if (art === undefined || !AMTLICH.includes(thema) || istBehoerde(art)) return true;
    const frueheres = ersetzt && this.staat.speicher.eine('SELECT jws FROM ereignisse WHERE herkunft = ? AND id = ? AND thema = ?', herkunft, ersetzt, thema);
    return Boolean(frueheres) && lesen(frueheres.jws, TYP.ereignis).inhalt.source.id === quelle;
  }

  /**
   * Themen, die der Betreiber abgeschaltet hat: Einstellung `abgeschaltet` = ["trade.*", "economy.*"]. Punkt 4: Das ist `unsupported`,
   * außer ein eigenes Abo reicht weiter als das Abgeschaltete. Dann liefert die Funktion true, und das Ereignis wird übergangen.
   */
  #abgeschaltet(von, thema) {
    const aus = this.staat.speicher.einstellung('abgeschaltet') ?? [];
    if (!aus.some((muster) => passt(muster, thema))) return false;
    const weiter = this.staat.speicher.alle("SELECT muster FROM abos WHERE staat = ? AND richtung = 'von uns'", von)
      .some(({ muster }) => passt(muster, thema) && !aus.some((a) => a === '*' || a === muster || (a.endsWith('.*') && muster.startsWith(a.slice(0, -1)))));
    if (!weiter) throw new Fehler('unsupported', 'Dieses Thema verwenden wir nicht.');
    return true;
  }

  #speichern(jws, e) {
    this.staat.speicher.tun('INSERT INTO ereignisse (herkunft, id, thema, sichtbar, zeit, ersetzt, jws) VALUES (?, ?, ?, ?, ?, ?, ?)',
      e.origin, e.id, e.topic, e.visibility, zeit(e.time), e.replaces ?? null, jws);
  }

  // ---- Empfangen ----

  /** Punkte 1 und 2 aus Abschnitt 3. Liefert das Ereignis. */
  #pruefen(von, jws) {
    const { staat } = this;
    const g = lesen(jws, TYP.ereignis);
    const e = g.inhalt;
    if (!VERSION.test(e.mulink)) throw new Fehler('unsupported', 'Diese Protokollversion wird nicht unterstützt.');
    const verstoss = staat.schemas.fehler('event', e);
    if (verstoss) throw new Fehler('invalid_data', `Das Ereignis ist unvollständig: ${verstoss.feld} ${verstoss.text}.`, { details: { field: verstoss.feld } });
    if (g.staat !== e.origin || e.origin !== von || heimat(e.source.id) !== e.origin) throw new Fehler('invalid_data', 'Das Ereignis stammt nicht vom Absender.');
    if (e.source.actor?.id && heimat(e.source.actor.id) !== e.origin) throw new Fehler('invalid_data', 'Der Handelnde gehört zu einem anderen Staat.', { details: { field: 'source.actor.id' } });
    if (!this.#darfHerausgeben(e.topic, e.source.kind, e.origin, e.source.id, e.replaces)) throw new Fehler('invalid_data', 'Dieses Thema ist amtlich. Es sprechen nur der Staat und seine Behörden.', { details: { field: 'source.kind' } });
    staat.pruefen(g, e.time, false);
    return e;
  }

  #ablegen(jws, e) {
    const { speicher } = this.staat;
    const vorhanden = speicher.eine('SELECT jws FROM ereignisse WHERE herkunft = ? AND id = ?', e.origin, e.id);
    if (vorhanden && vorhanden.jws !== jws) throw new Fehler('conflict', 'Unter dieser Kennung liegt schon ein anderes Ereignis.');
    if (!vorhanden) this.#speichern(jws, e);
    return !vorhanden;
  }

  #empfangen(von, jws) {
    const { staat } = this;
    const e = this.#pruefen(von, jws);
    const betrifftUns = istAnerkennung(e) && e.data.state === staat.id;
    if (e.visibility !== 'selected' && !betrifftUns && !this.#abonniert(von, 'von uns', e.topic)) {
      throw new Fehler('rejected_by_policy', 'Dieses Thema ist nicht abonniert.');
    }
    if (this.#abgeschaltet(von, e.topic)) return;
    if (this.#ablegen(jws, e)) staat.melden(`${staat.partner(von).profil.name} meldet: ${e.title}${e.replaces ? ' (ersetzt eine frühere Meldung)' : ''}`);
  }

  /** Holt frühere öffentliche Ereignisse eines Partners. */
  async nachladen(id) {
    const { staat } = this;
    const { events } = staat.partner(id).profil.endpoints;
    if (!events) return 0;
    const limit = 100;
    const antwort = ausJson((await staat.holen(mitParametern(events, { limit }), { grenze: 4 * MIB })).koerper);
    let neue = 0;
    for (const jws of [antwort?.events ?? []].flat().slice(0, limit)) {
      try {
        const e = this.#pruefen(id, jws);
        if (!this.#abgeschaltet(id, e.topic) && this.#ablegen(jws, e)) neue++;
      } catch (fehler) {
        if (!(fehler instanceof Fehler)) throw fehler; // ein einzelnes ungültiges Ereignis wird übergangen
      }
    }
    return neue;
  }

  // ---- Lesen ----

  /** Alle Ereignisse, das neueste zuerst. Zurückgezogene sind gekennzeichnet, egal in welcher Reihenfolge sie kamen. */
  liste({ herkunft, nurOeffentlich = false } = {}) {
    return this.staat.speicher
      .alle(`SELECT e.*, EXISTS (SELECT 1 FROM ereignisse n WHERE n.herkunft = e.herkunft AND n.ersetzt = e.id) AS zurueckgezogen
             FROM ereignisse e WHERE (? IS NULL OR herkunft = ?) ORDER BY zeit DESC, nr DESC`, herkunft ?? null, herkunft ?? null)
      .filter((z) => !nurOeffentlich || (z.sichtbar === 'public' && !z.zurueckgezogen))
      .map((z) => ({ ...z, zurueckgezogen: z.zurueckgezogen === 1, inhalt: lesen(z.jws, TYP.ereignis).inhalt }));
  }

  /** Antwort des Endpunkts `events`. */
  seite({ topic = '*', limit = '30', before }) {
    if (!MUSTER.test(topic)) throw new Fehler('invalid_request', 'Das Thema hat eine falsche Form.');
    const zahl = Math.min(100, Math.max(1, Number.parseInt(limit, 10) || 30));
    const alle = this.liste({ herkunft: this.staat.id, nurOeffentlich: true }).filter((e) => passt(topic, e.thema));
    const start = before === undefined ? 0 : alle.findIndex((e) => String(e.nr) === before) + 1 || alle.length;
    const seite = alle.slice(start, start + zahl);
    return { events: seite.map((e) => e.jws), ...(start + zahl < alle.length && { next: String(seite.at(-1).nr) }) };
  }

  /** Ein Angebot aus der neuesten eigenen Preisliste eines Verkäufers (Kapitel 08, Abschnitt 10.1). Listen, die einen anderen Verkäufer nennen, zählen nicht. */
  eigenesAngebot(verkaeufer, angebot) {
    const liste = this.liste({ herkunft: this.staat.id }).find((e) => e.thema === 'trade.offer' && e.inhalt.source.id === verkaeufer && !nenntAnderen(e.thema, verkaeufer, e.inhalt.data));
    return [liste?.inhalt.data.offers ?? []].flat().find((a) => istObjekt(a) && a.offer === angebot);
  }

  /** Wie steht ein Staat zu einem anderen? Maßgeblich ist die späteste Erklärung (Abschnitt 6). */
  anerkennung(von, zu) {
    const erklaerung = this.liste({ herkunft: von }).find((e) => istAnerkennung(e.inhalt) && e.inhalt.data.state === zu && STAAT.test(zu));
    return erklaerung?.inhalt.data.status ?? 'none';
  }
}
