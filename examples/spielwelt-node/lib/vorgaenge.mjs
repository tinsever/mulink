// Kapitel 05: Vorgänge als Beteiligter und als Protokollführer.
import { randomUUID } from 'node:crypto';
import { aktePasst, ANFANG, aufKopf, auswerten, beschreibungPruefen, bestaetigungen, protokollfuehrer, staatenIn } from './auswertung.mjs';
import { Fehler } from './fehler.mjs';
import { gezaehlteUeberweisungen, handelPruefen, rechnungPruefen } from './handel.mjs';
import { aktePruefen, lesen, pruefen, TYP } from './jws.mjs';
import { kreditMaengel } from './kredit.mjs';
import { ende, feld, gleich, heimat, istObjekt, ohne, teilnehmeradresse, TOLERANZ, UUID, VERSION, zeit, zeittext } from './werte.mjs';

const TAG = 86400;
// Lehnt ein Beteiligter einen Eintrag so ab, hält der Protokollführer den Vorgang an (Abschnitt 10).
const WIDERSPRUCH = ['conflict', 'invalid_transition', 'invalid_data', 'invalid_request', 'invalid_signature', 'unknown_key', 'not_allowed'];

export class Vorgaenge {
  constructor(staat) {
    this.staat = staat;
    this.speicher = staat.speicher;
    this.empfang = {
      'case.step': (von, body) => ({ entry: this.aufnehmen(body.step, von) }),
      'case.entry': (von, body) => ({ seq: this.uebernehmen(body.entry, von) }),
      'case.sync': (von, body) => this.#syncBeantworten(von, body),
      'case.list': (von, body) => this.#listeBeantworten(von, body),
    };
    this.antworten = {
      'case.step': (antwort) => this.#schrittBeantwortet(antwort),
      'case.entry': (antwort) => this.#eintragBeantwortet(antwort),
      'case.sync': (antwort) => this.#syncAuswerten(antwort),
      'case.list': (antwort) => this.#listeAuswerten(antwort),
    };
  }

  // ---- Lesen ----

  vorgang(id) {
    const z = this.speicher.eine('SELECT * FROM vorgaenge WHERE id = ?', id);
    if (!z) return undefined;
    const lade = (text) => (text ? JSON.parse(text) : null);
    return { ...z, art: lade(z.definition) ?? this.staat.arten[z.art], stand: lade(z.stand) ?? ANFANG, offen: lade(z.offen) };
  }

  #noetig(id) {
    const v = this.vorgang(id);
    if (!v) throw new Fehler('not_found', 'Diesen Vorgang gibt es hier nicht.');
    return v;
  }

  liste() {
    return this.speicher.alle('SELECT id FROM vorgaenge ORDER BY geaendert DESC').map(({ id }) => this.vorgang(id));
  }

  eintraege(id, nach = 0) {
    return this.speicher.alle('SELECT * FROM eintraege WHERE vorgang = ? AND nr > ? ORDER BY nr', id, nach);
  }

  /** Die Schritte eines Vorgangs in der Reihenfolge der Einträge. `eingetragen` ist der Zeitpunkt im Protokoll. */
  schritte(id) {
    return this.eintraege(id).map(({ jws }) => {
      const eintrag = lesen(jws, TYP.eintrag).inhalt;
      return { ...lesen(eintrag.step, TYP.schritt).inhalt, eingetragen: eintrag.time };
    });
  }

  /** Zustand für die Anzeige. `_sending` und `_rejected` gelten nur örtlich. */
  zustand(v) {
    return v.stand.zustand ?? (v.offen ? '_sending' : '_rejected');
  }

  /** Aktionen, die ein eigener Beteiligter jetzt ausführen könnte. */
  moeglich(v) {
    if (v.angehalten || v.offen || !v.stand.zustand) return [];
    return Object.entries(v.art.actions).flatMap(([aktion, a]) => {
      if (aktion === 'open' || a.internal || !a.from.includes(v.stand.zustand)) return [];
      return a.by.flatMap((rolle) => (feld(v.stand.beteiligte, rolle) ?? [])
        .filter((b) => b.state === this.staat.id && !(a.when && v.stand.zustimmungen[aktion]?.includes(b.id)))
        .map((b) => ({ aktion, titel: a.title, rolle, als: b, felder: a.fields ?? [] })));
    });
  }

  // ---- Handeln ----

  /** Eröffnet einen Vorgang. `beteiligte` ist { rolle: [Adresse oder Kennung] } ohne den Eröffnenden. */
  async eroeffnen(name, { als, durch, beteiligte = {}, daten = {}, titel, related, definition }) {
    const { staat } = this;
    const art = definition ? beschreibungPruefen(definition, staat.schemas) : feld(staat.arten, name);
    if (!art || art.type !== name) throw new Fehler('unsupported', `Die Vorgangsart ${name} ist unbekannt.`);
    const eroeffnender = staat.handelnder(als);
    const parties = {};
    const ich = { id: eroeffnender.id, name: eroeffnender.name, address: staat.kurzform(eroeffnender).address, kind: eroeffnender.art, state: staat.id };
    parties[art.opener] = [mitStaatVorn(ich)];
    for (const [rolle, liste] of Object.entries(beteiligte)) {
      for (const wer of liste) {
        const t = await staat.teilnehmerFinden(wer);
        if (t.status !== 'active') throw new Fehler('unknown_recipient', `${t.name} ist nicht aktiv.`);
        parties[rolle] ??= [];
        if (!parties[rolle].some((b) => b.id === t.id)) parties[rolle].push(mitStaatVorn(ohne(t, 'status')));
      }
    }
    const zusatz = feld(daten, art.subject);
    const schritt = {
      case: randomUUID(), type: art.type, version: art.version, action: 'open', role: art.opener, party: eroeffnender.id,
      actor: staat.actor(eroeffnender, durch), base: null, data: daten,
      title: [...(titel ?? (zusatz ? `${art.title}: ${zusatz}` : art.title))].slice(0, 200).join(''),
      parties, ...(related && { related }), ...(definition && { definition }),
    };
    return this.speicher.zusammen(() => {
      for (const id of staatenIn(parties)) {
        if (id === staat.id) continue;
        const partner = staat.partner(id);
        if (partner.stand !== 'connected') throw new Fehler('not_connected', `Mit ${partner.profil.name} besteht keine Verbindung.`);
        if (partner.profil.status === 'closed') throw new Fehler('not_connected', `${partner.profil.name} ist geschlossen.`);
        if (!staat.kann(partner, art.type, art.version)) throw new Fehler('unsupported', `${partner.profil.name} bearbeitet ${art.title} nicht.`);
      }
      this.#abschicken(art, ANFANG, schritt);
      return schritt.case;
    });
  }

  /** Führt eine Aktion in einem laufenden Vorgang aus. */
  handeln(id, aktion, { als, durch, daten = {} } = {}) {
    const { staat } = this;
    return this.speicher.zusammen(() => {
      const v = this.#noetig(id);
      if (v.angehalten) throw new Fehler('conflict', `Der Vorgang ist angehalten: ${v.angehalten}`);
      if (v.offen) throw new Fehler('conflict', 'Ein früherer Schritt ist noch nicht bestätigt.');
      const a = feld(v.art.actions, aktion);
      if (!a || aktion === 'open') throw new Fehler('invalid_transition', 'Diese Aktion gibt es nicht.');
      const wer = als && staat.handelnder(als).id;
      const treffer = a.by.flatMap((rolle) => (feld(v.stand.beteiligte, rolle) ?? []).filter((b) => b.state === staat.id && (!wer || b.id === wer)).map((b) => ({ rolle, b })));
      if (!treffer.length) throw new Fehler('not_allowed', 'Kein eigener Beteiligter darf diese Aktion ausführen.');
      const { rolle, b } = treffer[0];
      const teilnehmer = staat.handelnder(b.id);
      const data = { ...daten };
      if (a.issues) data.credential = this.#nachweisErstellen(v, a.issues, teilnehmer, daten);
      const pins = bestaetigungen(a, v.stand.akte);
      this.#abschicken(v.art, v.stand, {
        case: id, type: v.art.type, version: v.art.version, action: aktion, role: rolle, party: b.id, actor: staat.actor(teilnehmer, durch),
        base: { seq: v.stand.nr, digest: v.stand.kopf }, data, ...(a.pins && { pins }),
      });
      return this.vorgang(id);
    });
  }

  #nachweisErstellen(v, issues, teilnehmer, daten) {
    const wert = (name) => feld(daten, name) ?? feld(v.stand.akte, name);
    return this.staat.nachweise.unterschreiben({
      amtlich: v.art.type === 'accreditation', // Dort empfängt auch eine Organisation Gesandte (Kapitel 07, Abschnitt 4).
      aussteller: teilnehmer, inhaber: v.stand.beteiligte[issues.subject][0], art: issues.kind, titel: issues.title ?? v.art.title,
      angaben: Object.fromEntries((issues.claims ?? []).map((n) => [n, wert(n)]).filter(([, w]) => w !== undefined && w !== '')),
      von: issues.validFrom && wert(issues.validFrom), bis: issues.validUntil && wert(issues.validUntil), vorgang: v.id,
    });
  }

  /** Unterschreibt einen Schritt. Wer das Protokoll führt, nimmt ihn gleich auf, sonst geht er auf die Reise. */
  #abschicken(art, stand, angaben) {
    const { staat } = this;
    staat.handlungsfaehig();
    const inhalt = { mulink: '1.0', case: angaben.case, step: randomUUID(), type: angaben.type, version: angaben.version, action: angaben.action, author: staat.id,
      role: angaben.role, party: angaben.party, actor: angaben.actor, time: zeittext(staat.uhr()), ...ohne(angaben, 'case', 'type', 'version', 'action', 'role', 'party', 'actor') };
    const verstoss = staat.schemas.fehler('step', inhalt);
    if (verstoss) throw new Fehler('invalid_data', `${verstoss.feld} ${verstoss.text}.`, { details: { field: verstoss.feld } });
    auswerten(art, stand, inhalt); // Was hier scheitert, soll niemand unterschreiben.
    const jws = staat.unterschreiben(TYP.schritt, inhalt);
    const host = inhalt.action === 'open' ? protokollfuehrer(art, inhalt) : this.vorgang(inhalt.case).host;
    if (host === staat.id) return this.aufnehmen(jws, staat.id);
    if (inhalt.action === 'open') this.#anlegen(inhalt, art, host);
    const nachricht = staat.versand.einreihen(host, 'case.step', { step: jws });
    this.speicher.tun('UPDATE vorgaenge SET offen = ? WHERE id = ?', JSON.stringify({ schritt: inhalt.step, aktion: inhalt.action, nachricht }), inhalt.case);
  }

  #anlegen(schritt, art, host) {
    this.speicher.tun('INSERT INTO vorgaenge (id, art, version, titel, definition, host, related, geaendert) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
      schritt.case, art.type, art.version, schritt.title, art.type.includes(':') ? JSON.stringify(art) : null, host, schritt.related ?? null, this.staat.uhr());
  }

  // ---- Als Protokollführer: Schritte aufnehmen (Abschnitt 6) ----

  /** Prüft einen Schritt und nimmt ihn auf. Liefert den Eintrag. Wirft, wenn er abgelehnt wird. */
  aufnehmen(jws, absender) {
    const { staat, speicher } = this;
    const g = lesen(jws, TYP.schritt); // 1
    if (g.staat !== absender) throw new Fehler('invalid_signature', 'Der Schritt stammt nicht vom Absender der Nachricht.');
    if (zeit(g.inhalt.time) === null) throw new Fehler('invalid_data', 'Der Zeitpunkt des Schritts ist ungültig.', { details: { field: 'time' } });
    staat.pruefen(g, g.inhalt.time, true); // 2, ein neuer Schritt ist frisch
    const schritt = this.#aufbau(g); // 3
    this.#protokollrolle(schritt);
    const v = this.vorgang(schritt.case);
    const bekannt = v?.stand.nr > 0;
    if (bekannt && schritt.action !== 'open' && !staatenIn(v.stand.beteiligte).includes(absender)) throw new Fehler('not_found', 'Diesen Vorgang gibt es hier nicht.'); // 4

    const vorhanden = speicher.eine('SELECT jws FROM eintraege WHERE vorgang = ? AND schritt = ?', schritt.case, schritt.step); // 5
    if (vorhanden) { // Die Kennung zählt im Vorgang nur einmal, auch wenn der frühere Schritt einen anderen Verfasser hat.
      const alt = lesen(lesen(vorhanden.jws, TYP.eintrag).inhalt.step, TYP.schritt).inhalt;
      if (gleich(ohne(alt, 'time'), ohne(schritt, 'time'))) return vorhanden.jws;
      throw new Fehler('conflict', 'Diese Schrittkennung gehört schon zu einem anderen Schritt.');
    }
    if (speicher.eine('SELECT 1 FROM zurueckgezogen WHERE staat = ? AND schritt = ?', absender, schritt.step)) throw new Fehler('withdrawn', 'Dieser Schritt wurde zurückgezogen.'); // 6
    if (zeit(schritt.time) > staat.uhr() + TOLERANZ) throw new Fehler('invalid_request', 'Der Schritt trägt einen Zeitpunkt in der Zukunft.'); // 7
    if (schritt.action !== 'open') this.#nachRuecksicherung(bekannt ? staatenIn(v.stand.beteiligte) : [absender]);

    if (!bekannt && schritt.action !== 'open') throw new Fehler('not_found', 'Diesen Vorgang gibt es hier nicht.'); // 8
    if (bekannt && (v.art.type !== schritt.type || v.version !== schritt.version)) throw new Fehler('conflict', 'Der Vorgang hat eine andere Vorgangsart.'); // 9
    const art = bekannt ? v.art : this.#fassung(schritt); // 10
    if (bekannt && schritt.action === 'open') throw new Fehler('conflict', 'Diesen Vorgang gibt es schon.'); // 11
    if (v && v.host !== staat.id) throw new Fehler('invalid_request', 'Dieser Staat führt das Protokoll nicht.'); // 14
    if (!bekannt) this.#neuerVorgang(art, schritt); // 12 bis 16
    if (!Object.hasOwn(art.actions, schritt.action)) throw new Fehler('invalid_transition', 'Diese Aktion gibt es nicht.'); // 17
    if (v?.angehalten) throw new Fehler('conflict', 'Der Vorgang ist angehalten.'); // 18
    const stand = v?.stand ?? ANFANG;
    if (schritt.action !== 'open' && !art.actions[schritt.action].concurrent && !aufKopf(stand, schritt)) { // 19
      // Kennt der Absender zu base.seq eine andere Fassung, soll er beide sehen.
      const { seq, digest } = schritt.base;
      const eigener = speicher.eine('SELECT digest FROM eintraege WHERE vorgang = ? AND nr = ?', schritt.case, seq);
      throw new Fehler('conflict', 'Der Vorgang ist inzwischen weiter.', { result: this.#auszug(schritt.case, stand, eigener && eigener.digest !== digest ? seq - 1 : seq) });
    }
    const neu = auswerten(art, stand, schritt); // 20
    if (!aktePasst(neu.akte)) throw new Fehler('too_large', 'Die Akte dieses Vorgangs würde zu groß.');
    const geklaert = this.#nachweisPruefen(art, neu, schritt); // 21
    this.#handelPruefen(art, stand, neu, schritt, true);

    if (!v) this.#anlegen(schritt, art, staat.id);
    const eintrag = {
      mulink: '1.0', case: schritt.case, type: schritt.type, version: schritt.version, host: staat.id, seq: stand.nr + 1, prev: stand.kopf,
      time: zeittext(staat.uhr()), status: neu.zustand, step: jws,
    };
    const eintragJws = staat.unterschreiben(TYP.eintrag, eintrag);
    this.#speichern(lesen(eintragJws, TYP.eintrag), schritt, art, neu, geklaert);
    for (const ziel of staatenIn(neu.beteiligte)) {
      if (ziel !== staat.id && ziel !== absender) staat.versand.einreihen(ziel, 'case.entry', { entry: eintragJws }, { vorgang: schritt.case, nr: eintrag.seq });
    }
    return eintragJws;
  }

  #aufbau(g) {
    const schritt = g.inhalt;
    if (!VERSION.test(schritt.mulink)) throw new Fehler('unsupported', 'Diese Protokollversion wird nicht unterstützt.');
    const verstoss = this.staat.schemas.fehler('step', ohne(schritt, 'definition')); // Die Beschreibung prüft #fassung.
    if (verstoss) throw new Fehler('invalid_data', `Der Schritt ist unvollständig: ${verstoss.feld} ${verstoss.text}.`, { details: { field: verstoss.feld } });
    if (schritt.author !== g.staat || zeit(schritt.time) === null || heimat(schritt.party) !== schritt.author) throw new Fehler('invalid_data', 'Verfasser, Beteiligter oder Zeitpunkt des Schritts sind ungültig.');
    if (Object.values(schritt.parties ?? {}).flat().some((b) => heimat(b.id) !== b.state)) throw new Fehler('invalid_data', 'Ein Beteiligter gehört nicht zum genannten Staat.');
    if (schritt.actor.id && heimat(schritt.actor.id) !== schritt.author) throw new Fehler('invalid_data', 'Der Handelnde gehört zu einem anderen Staat.', { details: { field: 'actor.id' } });
    return schritt;
  }

  /** Ohne die Rolle, deren Staat das Protokoll führt, ist ein erster Schritt unvollständig. */
  #protokollrolle(schritt) {
    const art = schritt.type.includes(':') ? schritt.definition : feld(this.staat.arten, schritt.type);
    if (schritt.action === 'open' && art && !protokollfuehrer(art, schritt)) throw new Fehler('invalid_data', 'Es fehlt die Rolle, deren Staat das Protokoll führt.', { details: { field: 'parties' } });
  }

  /** Welche Beschreibung gilt für einen neuen Vorgang? Mit `angeboten` muss der eigene Staat ihn auch bearbeiten (Abschnitte 2.7 und 13). */
  #fassung(schritt, angeboten = true) {
    if (schritt.type.includes(':')) {
      if (!schritt.definition) throw new Fehler('unsupported', 'Die Beschreibung der Vorgangsart fehlt.');
      const art = beschreibungPruefen(schritt.definition, this.staat.schemas);
      if (art.type !== schritt.type || art.version !== schritt.version) throw new Fehler('invalid_data', 'Beschreibung und Schritt nennen verschiedene Vorgangsarten.');
      return art; // cases.generic: Ein Mensch entscheidet, das Programm leitet nichts weiter daraus ab.
    }
    const art = feld(this.staat.arten, schritt.type);
    if (art?.version !== schritt.version || (angeboten && !this.staat.angeboten.includes(schritt.type))) throw new Fehler('unsupported', 'Diese Vorgangsart wird hier nicht bearbeitet.');
    return art;
  }

  #neuerVorgang(art, schritt) {
    const { staat } = this;
    if (schritt.author !== staat.id) this.#regeln(schritt); // 13
    if (protokollfuehrer(art, schritt) !== staat.id) throw new Fehler('invalid_request', 'Dieser Staat führt das Protokoll nicht.'); // 14
    for (const id of staatenIn(schritt.parties)) { // 15
      if (id !== staat.id && (!staat.kennt(id) || staat.partner(id).stand !== 'connected')) throw new Fehler('not_connected', 'Ein beteiligter Staat ist hier nicht verbunden.');
    }
    this.#eigeneBeteiligte(schritt); // 16
    this.#adressen(schritt);
  }

  /** Einen dritten Staat finden die übrigen nur über seine Adresse (Abschnitt 3). Beteiligte prüfen das nicht. */
  #adressen({ parties, author }) {
    for (const { state, address } of Object.values(parties).flat()) {
      if (state === author || state === this.staat.id) continue;
      if (this.staat.schemas.fehler('common#entityAddress', address) || !teilnehmeradresse(address)) {
        throw new Fehler('invalid_data', 'Einem Beteiligten aus einem dritten Staat fehlt eine gültige Adresse.', { details: { field: 'parties' } });
      }
    }
  }

  /** Örtliche Sperren einzelner Vorgangsarten: Einstellung `sperren` = { "<Staat>": ["<Art>"] }. */
  #regeln(schritt) {
    if (feld(this.staat.speicher.einstellung('sperren') ?? {}, schritt.author)?.includes(schritt.type)) {
      throw new Fehler('rejected_by_policy', 'Diese Vorgangsart nehmen wir von deinem Staat nicht an.');
    }
  }

  #eigeneBeteiligte({ parties }) {
    for (const b of Object.values(parties).flat()) {
      if (b.state === this.staat.id && !this.speicher.eine("SELECT 1 FROM teilnehmer WHERE id = ? AND status = 'active'", b.id)) {
        throw new Fehler('unknown_recipient', 'Ein genannter Teilnehmer ist hier nicht bekannt oder nicht aktiv.');
      }
    }
  }

  /** Prüft den Nachweis in einem Schritt mit `issues` (Abschnitt 12). Liefert false, wenn nur sein Schlüssel noch fehlt. Das hält den Schritt nicht auf. */
  #nachweisPruefen(art, stand, schritt) {
    const { issues } = art.actions[schritt.action];
    if (!issues) return true;
    const pruefe = (bedingung, text) => {
      if (!bedingung) throw new Fehler('invalid_data', text, { details: { field: 'credential' } });
    };
    let g;
    try {
      g = this.staat.nachweise.lesen(schritt.data.credential);
    } catch (fehler) {
      pruefe(false, `Der beigefügte Nachweis ist ungültig: ${fehler.message}`);
    }
    const n = g.inhalt;
    pruefe(g.staat === schritt.author && n.issuer.id === schritt.party, 'Der Nachweis stammt nicht vom Handelnden.');
    pruefe(n.kind === issues.kind, 'Der Nachweis hat eine andere Art.');
    pruefe(n.subject.id === feld(stand.beteiligte, issues.subject)?.[0]?.id, 'Der Nachweis nennt einen anderen Inhaber.');
    pruefe(n.case === schritt.case, 'Der Nachweis gehört zu einem anderen Vorgang.');
    pruefe(art.type === 'accreditation' || !this.staat.nachweise.angemasst(n), 'Diese Art von Nachweis stellen nur ein Staat und seine Behörden aus.'); // 7. Gesandte empfängt auch eine Organisation.
    const bekannt = this.staat.schluesselBekannt(g);
    try {
      if (bekannt) this.staat.pruefen(g, n.issuedAt, false);
    } catch (fehler) {
      pruefe(false, fehler.message);
    }
    this.staat.nachweise.vorhanden(g); // wirft conflict bei einem anderen Nachweis mit dieser Nummer
    return bekannt;
  }

  /** Zusätzliche Regeln für Handel und Zahlungen (Kapitel 08). Beteiligte prüfen nur, was die eigenen Bücher betrifft. */
  #handelPruefen(art, stand, neu, schritt, protokoll) {
    const { staat } = this;
    handelPruefen(art.type, schritt, neu.akte, {
      protokoll, eigener: staat.id, schritte: this.schritte(schritt.case), beteiligte: neu.beteiligte, zustand: stand.zustand, vorher: stand.akte, jetzt: staat.uhr(),
      rechnungen: () => this.#rechnungen(),
      // Nur Einträge aus dem eigenen Protokoll zählen. Sonst könnte ein Partner eine Überweisung an uns vorab verbrauchen.
      gezaehlt: (ueberweisung) => this.#rechnungen().some((v) => v.host === staat.id && gezaehlteUeberweisungen(this.schritte(v.id)).includes(ueberweisung)),
      vorgang: (id) => this.vorgang(id),
      angebot: (id) => staat.ereignisse.eigenesAngebot(neu.beteiligte.seller[0].id, id),
    });
  }

  /** Alle eingetragenen Rechnungen, auch stornierte. */
  #rechnungen() {
    return this.speicher.alle("SELECT id FROM vorgaenge WHERE art = 'trade.invoice' AND stand IS NOT NULL").map(({ id }) => this.vorgang(id));
  }

  /** Eine Rechnung nachrechnen, bevor jemand sie bezahlt. Liefert die Mängel als Texte. */
  rechnungPruefen(id) {
    const { stand } = this.#noetig(id);
    const andere = this.#rechnungen().filter((v) => v.id !== id);
    const weitere = andere.filter((v) => v.stand.zustand !== 'cancelled' && v.stand.akte.order === stand.akte.order).map((v) => v.stand.akte);
    const nummerVergeben = andere.some((v) => v.stand.akte.number === stand.akte.number && v.stand.beteiligte.issuer[0].id === stand.beteiligte.issuer[0].id);
    return rechnungPruefen(stand.akte, stand.beteiligte, stand.akte.order && this.#mitOffenerEroeffnung(stand.akte.order), weitere, nummerVergeben);
  }

  /**
   * Eine schnelle Gegenseite schickt die Rechnung, bevor ihre Antwort auf unsere Bestellung verarbeitet ist.
   * Dann zählt der Schritt, den wir selbst unterschrieben haben.
   */
  #mitOffenerEroeffnung(id) {
    const v = this.vorgang(id);
    const nachricht = v?.stand.nr === 0 && v.offen?.aktion === 'open' && this.speicher.eine('SELECT jws FROM ausgang WHERE id = ?', v.offen.nachricht);
    if (!nachricht) return v;
    const schritt = lesen(lesen(nachricht.jws, TYP.nachricht).inhalt.body.step, TYP.schritt).inhalt;
    return { ...v, stand: auswerten(v.art, ANFANG, schritt) };
  }

  // ---- Als Beteiligter: Einträge übernehmen (Abschnitt 7) ----

  /**
   * Sucht unbekannte Schlüssel zu Einträgen, bevor `uebernehmen` sie braucht. Der Verfasser kann ein dritter Staat sein.
   * Fehler bleiben hier ohne Folgen. Die Prüfung beim Übernehmen meldet sie.
   */
  async verfasserSuchen(eintraege) {
    const { staat } = this;
    let beteiligte = {};
    for (const jws of eintraege) {
      try {
        const g = lesen(jws, TYP.eintrag);
        const s = lesen(g.inhalt.step, TYP.schritt);
        const v = this.vorgang(g.inhalt.case);
        beteiligte = s.inhalt.parties ?? (v?.stand.nr ? v.stand.beteiligte : beteiligte);
        const suchen = (x) => {
          const b = istObjekt(beteiligte) && Object.values(beteiligte).flat().find((y) => y?.state === x.staat && teilnehmeradresse(y.address));
          return staat.schluesselSuchen(x, b && teilnehmeradresse(b.address).adresse);
        };
        await suchen(g);
        staat.pruefen(g, g.inhalt.time, false); // Nur ein echter Eintrag darf weitere Abrufe auslösen.
        await suchen(s);
        if (s.inhalt.data?.credential) await suchen(lesen(s.inhalt.data.credential, TYP.nachweis));
      } catch (fehler) {
        if (!(fehler instanceof Fehler)) throw fehler;
      }
    }
  }

  /** Prüft einen Eintrag und legt ihn ab. `absender` steht nur bei case.entry da. Liefert die Nummer. */
  uebernehmen(jws, absender) {
    const { staat, speicher } = this;
    const g = lesen(jws, TYP.eintrag); // 1
    const e = g.inhalt;
    if (!VERSION.test(e.mulink)) throw new Fehler('unsupported', 'Diese Protokollversion wird nicht unterstützt.');
    const verstoss = staat.schemas.fehler('entry', e);
    if (verstoss || e.host !== g.staat || zeit(e.time) === null) throw new Fehler('invalid_data', 'Der Eintrag ist unvollständig oder nennt einen anderen Protokollführer.');
    if (zeit(e.time) > staat.uhr() + TOLERANZ) throw new Fehler('invalid_request', 'Der Eintrag trägt einen Zeitpunkt in der Zukunft.');
    if (absender && g.staat !== absender) throw new Fehler('invalid_signature', 'Der Eintrag stammt nicht vom Absender der Nachricht.'); // 2
    staat.pruefen(g, e.time, false); // 3
    const s = lesen(e.step, TYP.schritt); // 4
    const schritt = this.#aufbau(s);
    if (schritt.case !== e.case || schritt.type !== e.type || schritt.version !== e.version) throw new Fehler('invalid_data', 'Eintrag und Schritt passen nicht zusammen.');
    if (!staat.schluesselBekannt(s)) throw new Fehler('unavailable', 'Der Schlüssel des Verfassers ist hier noch nicht bekannt.'); // 5
    const widerruf = staat.pruefen(s, schritt.time, false); // 6

    const v = this.vorgang(e.case);
    const stand = v?.stand ?? ANFANG;
    const halt = (text) => ({ danach: () => v && this.anhalten(v.id, text, { eintrag: jws }) });
    if (v && v.host !== g.staat) { // 7, ein Fremder erfährt nichts und hält nichts an
      if (e.seq > 1 && !staatenIn(stand.beteiligte).includes(g.staat)) {
        // So antwortet auch, wer den Vorgang nicht kennt. Dazu gehört die Nachfrage.
        throw new Fehler('gap', 'Es fehlen Einträge ab Nummer 1.', { details: { have: 0 }, danach: () => this.nachfragen(e.case, g.staat, { after: 0 }) });
      }
      throw new Fehler('conflict', 'Dieser Staat führt das Protokoll nicht.');
    }
    const vorhanden = speicher.eine('SELECT digest FROM eintraege WHERE vorgang = ? AND nr = ?', e.case, e.seq); // 8
    if (vorhanden?.digest === g.digest) return e.seq;
    if (vorhanden) throw new Fehler('conflict', `Zu Eintrag ${e.seq} gibt es zwei Fassungen.`, halt(`Zu Eintrag ${e.seq} gibt es zwei unterschriebene Fassungen.`));
    if (v?.angehalten) throw new Fehler('conflict', 'Der Vorgang ist angehalten.'); // 9
    if (e.seq !== stand.nr + 1) { // 10
      throw new Fehler('gap', `Es fehlen Einträge ab Nummer ${stand.nr + 1}.`, { details: { have: stand.nr }, danach: () => this.nachfragen(e.case, g.staat) });
    }
    if (widerruf !== null) { // 11
      const voriger = stand.nr ? zeit(lesen(this.eintraege(e.case, stand.nr - 1)[0].jws, TYP.eintrag).inhalt.time) : -Infinity;
      if (zeit(e.time) > widerruf + TOLERANZ || zeit(e.time) < voriger - TOLERANZ) throw new Fehler('invalid_signature', 'Der Schlüssel des Verfassers war schon widerrufen.');
    }
    if (e.prev !== stand.kopf) throw new Fehler('conflict', 'Der Eintrag schließt nicht an die eigene Kopie an.', halt(`Eintrag ${e.seq} schließt nicht an die eigene Kopie an.`)); // 12
    if (v && (v.art.type !== e.type || v.version !== e.version)) throw new Fehler('conflict', 'Der Vorgang hat eine andere Vorgangsart.'); // 13
    const art = v ? v.art : this.#fassung(schritt, schritt.author !== staat.id); // 13 und 16
    if (stand.nr === 0) {
      if (schritt.action !== 'open' || protokollfuehrer(art, schritt) !== e.host) throw new Fehler('invalid_data', 'Der erste Eintrag muss vom richtigen Protokollführer stammen und den Vorgang eröffnen.'); // 14
      if (!staatenIn(schritt.parties).includes(staat.id)) throw new Fehler('not_allowed', 'Dieser Staat ist nicht beteiligt.'); // 15
      if (schritt.author !== staat.id) { // 16
        this.#regeln(schritt);
        this.#eigeneBeteiligte(schritt);
      }
    }
    let neu;
    let geklaert;
    try {
      neu = auswerten(art, stand, schritt); // 17
      if (!aktePasst(neu.akte, 1.5)) throw new Fehler('too_large', 'Die Akte dieses Vorgangs ist zu groß.');
      if (neu.zustand !== e.status) throw new Fehler('conflict', `Eintrag ${e.seq} nennt den Zustand ${e.status}, richtig ist ${neu.zustand}.`);
      geklaert = this.#nachweisPruefen(art, neu, schritt); // 18
      if (speicher.eine('SELECT 1 FROM eintraege WHERE vorgang = ? AND schritt = ?', e.case, schritt.step)) throw new Fehler('conflict', 'Dieser Schritt steht schon in einem früheren Eintrag.'); // 19, egal von wem
      this.#handelPruefen(art, stand, neu, schritt, false); // 20, Kapitel 08, Abschnitt 1.3
    } catch (fehler) {
      if (fehler.code === 'too_large') { // Der Eintrag ist erlaubt, wir können ihm nur nicht folgen. Anhalten würde den Vorgang für alle beenden.
        fehler.danach = () => staat.melden(`Vorgang ${e.case}: Eintrag ${e.seq} ist hier zu groß. Dieser Staat kann dem Vorgang nicht mehr folgen.`, { warnung: true, einmal: true });
        throw fehler;
      }
      if (fehler.code === 'unavailable') throw fehler; // Es fehlt nur noch ein anderer Vorgang. Der Eintrag kommt später noch einmal.
      throw new Fehler(fehler.code, fehler.message, { details: fehler.details, ...halt(`Eintrag ${e.seq} ist nach der Auswertung nicht erlaubt: ${fehler.message}`) });
    }

    if (!v) this.#anlegen(schritt, art, e.host);
    this.#speichern(g, schritt, art, neu, geklaert);
    return e.seq;
  }

  /** Prüft Nachweise nach, deren Schlüssel beim Übernehmen noch unbekannt war (Abschnitt 12, Punkt 6). */
  async klaeren() {
    const { staat, speicher } = this;
    for (const { vorgang, nr } of speicher.alle('SELECT * FROM ungeklaert WHERE naechster <= ?', staat.uhr())) {
      const { jws } = this.eintraege(vorgang, nr - 1)[0];
      const n = staat.nachweise.lesen(lesen(lesen(jws, TYP.eintrag).inhalt.step, TYP.schritt).inhalt.data.credential);
      await staat.schluesselSuchen(n);
      speicher.zusammen(() => {
        if (!staat.schluesselBekannt(n)) return speicher.tun('UPDATE ungeklaert SET naechster = ? WHERE vorgang = ? AND nr = ?', staat.uhr() + TAG, vorgang, nr);
        speicher.tun('DELETE FROM ungeklaert WHERE vorgang = ? AND nr = ?', vorgang, nr);
        try {
          staat.pruefen(n, n.inhalt.issuedAt, false);
        } catch (fehler) {
          if (!(fehler instanceof Fehler)) throw fehler;
          this.anhalten(vorgang, `Der Nachweis in Eintrag ${nr} ist ungültig: ${fehler.message}`, { eintrag: jws });
        }
      });
    }
  }

  // ---- Speichern und Folgen ----

  #speichern(g, schritt, art, neu, geklaert) {
    const { seq, case: id } = g.inhalt;
    const vorher = this.vorgang(id).stand.akte;
    const stand = { ...neu, nr: seq, kopf: g.digest };
    this.speicher.tun('INSERT INTO eintraege VALUES (?, ?, ?, ?, ?, ?)', id, seq, g.jws, g.digest, schritt.step, schritt.author);
    if (!geklaert) this.speicher.tun('INSERT INTO ungeklaert VALUES (?, ?, ?)', id, seq, this.staat.uhr() + 3600);
    this.speicher.tun('UPDATE vorgaenge SET stand = ?, geaendert = ? WHERE id = ?', JSON.stringify(stand), this.staat.uhr(), id);
    this.speicher.tun("UPDATE vorgaenge SET offen = NULL WHERE id = ? AND json_extract(offen, '$.schritt') = ?", id, schritt.step);
    this.#folgen(schritt, art, stand, vorher);
  }

  /** Was außerhalb des Vorgangs aus einem Eintrag folgt, tritt in derselben Transaktion ein. */
  #folgen(schritt, art, stand, vorher) {
    const { staat, speicher } = this;
    const aktion = art.actions[schritt.action];
    if (aktion.issues) {
      const { subject } = lesen(schritt.data.credential, TYP.nachweis).inhalt;
      if (schritt.author === staat.id || heimat(subject.id) === staat.id) staat.nachweise.ablegen(schritt.data.credential, schritt.case);
    }
    if (aktion.credentialStatus) {
      for (const { aussteller, id } of speicher.alle('SELECT aussteller, id FROM nachweise WHERE vorgang = ?', schritt.case)) {
        staat.nachweise.statusSetzen(aussteller, id, aktion.credentialStatus);
      }
    }
    if (schritt.author !== staat.id) {
      const { titel } = speicher.eine('SELECT titel FROM vorgaenge WHERE id = ?', schritt.case);
      staat.melden(`${titel}: „${aktion.title}“ durch ${schritt.actor.name}. Zustand: ${art.states[stand.zustand].title}. Vorgang ${schritt.case}`);
      if (art.type === 'trade.invoice' && schritt.action === 'open') {
        for (const mangel of this.rechnungPruefen(schritt.case)) staat.melden(`${titel}: ${mangel} Prüfe die Rechnung, bevor du zahlst.`, { warnung: true });
      }
      if (art.type === 'bank.loan') {
        for (const mangel of kreditMaengel(schritt, vorher, this.schritte(schritt.case).slice(0, -1))) staat.melden(`${titel}: ${mangel} Kläre das mit der Bank.`, { warnung: true });
      }
    }
  }

  // ---- Antworten auf eigene Nachrichten ----

  #schrittBeantwortet({ an, stand, result, fehler, body }) {
    const schritt = lesen(body.step, TYP.schritt).inhalt;
    if (stand === 'zugestellt') return this.#ausQuittung(this.#form('case.step', result).entry, an);
    const v = this.vorgang(schritt.case);
    if (v?.offen?.schritt !== schritt.step) return;
    if (stand === 'aufgegeben') { // Ohne Unterschrift ist nichts bewiesen. Der Schritt bleibt offen.
      return this.staat.melden(`${v.titel}: Der Schritt „${schritt.action}“ ist nicht bestätigt (${fehler.message}). Zieh ihn zurück, wenn er nicht mehr gelten soll.`, { warnung: true });
    }
    this.speicher.tun('UPDATE vorgaenge SET offen = NULL WHERE id = ?', v.id);
    this.staat.melden(`${v.titel}: Der Schritt „${schritt.action}“ wurde abgelehnt: ${fehler.message}`);
    if (result.entries) this.#auszugUebernehmen(v.id, an, this.#form('case.step.conflict', result), { after: schritt.base?.seq ?? 0 });
  }

  /** Prüft die Form einer Antwort. Auch ein verbundener Partner kann Unsinn schicken. */
  #form(name, result) {
    const verstoss = this.staat.schemas.fehler('receipt#' + name, result);
    if (verstoss) throw new Fehler('invalid_data', `${verstoss.feld} ${verstoss.text}.`);
    return result;
  }

  /** Bei einem Eintrag aus einer Quittung können frühere fehlen. Dann holt ihn der Abgleich. */
  #ausQuittung(jws, host) {
    try {
      this.uebernehmen(jws);
    } catch (fehler) {
      if (fehler.code !== 'gap') throw fehler;
      this.nachfragen(lesen(jws, TYP.eintrag).inhalt.case, host);
    }
  }

  #eintragBeantwortet({ an, stand, fehler, bezug }) {
    if (stand === 'zugestellt') return;
    const { titel } = this.#noetig(bezug.vorgang);
    const name = this.staat.partner(an).profil.name;
    if (stand === 'abgelehnt' && WIDERSPRUCH.includes(fehler.code)) this.anhalten(bezug.vorgang, `${name} lehnt Eintrag ${bezug.nr} ab: ${fehler.message}`);
    else if (stand === 'abgelehnt' && fehler.code === 'too_large' && bezug.nr > 1) { // Kein Grund zum Anhalten (Abschnitt 10)
      this.staat.melden(`${titel}: Für ${name} ist Eintrag ${bezug.nr} zu groß. Dieser Staat kann dem Vorgang von jetzt an nicht mehr folgen. Sprich mit ihm ab, wie es weitergeht.`, { warnung: true });
    } else this.staat.melden(`${titel}: ${name} hat Eintrag ${bezug.nr} nicht angenommen (${fehler.message}).${bezug.nr === 1 && stand === 'abgelehnt' ? ' Dieser Staat nimmt an dem Vorgang nicht teil.' : ''}`, { warnung: true });
  }

  // ---- Abgleich (Abschnitt 8) ----

  /** Holt fehlende Einträge. `versuch` zählt Wiederholungen, die auf einen unbekannten Verfasser warten. */
  nachfragen(id, an, { after = this.vorgang(id)?.stand.nr ?? 0, withdraw, versuch = 0 } = {}) {
    const { speicher, versand } = this.staat;
    if (versuch && speicher.eine("SELECT 1 FROM ausgang WHERE an = ? AND typ = 'case.sync' AND stand = 'wartet' AND json_extract(bezug, '$.vorgang') = ?", an, id)) return;
    versand.einreihen(an, 'case.sync', { case: id, after, ...(withdraw && { withdraw }) }, { vorgang: id, after, versuch, ...(withdraw && { withdraw }) }, versuch && Math.min(600 * 2 ** (versuch - 1), TAG));
  }

  #syncBeantworten(von, { case: id, after, withdraw }) {
    const verstoss = this.staat.schemas.fehler('message#case.sync', { case: id, after, ...(withdraw !== undefined && { withdraw }) });
    if (verstoss) throw new Fehler('invalid_data', `${verstoss.feld} ${verstoss.text}.`, { details: { field: verstoss.feld } });
    const v = this.vorgang(id);
    const beteiligt = v?.stand.nr > 0 && staatenIn(v.stand.beteiligte).includes(von);
    let withdrawn;
    if (withdraw) {
      if (beteiligt && v.host !== this.staat.id) throw new Fehler('invalid_request', 'Nur der Protokollführer kann einen Rückzug bestätigen.');
      withdrawn = !this.speicher.eine('SELECT 1 FROM eintraege WHERE vorgang = ? AND schritt = ? AND verfasser = ?', id, withdraw, von);
      if (withdrawn) this.speicher.tun('INSERT OR IGNORE INTO zurueckgezogen VALUES (?, ?)', von, withdraw);
    }
    return { known: beteiligt, ...(beteiligt ? this.#auszug(id, v.stand, after) : { entries: [] }), ...(withdraw && { withdrawn }) };
  }

  /** Einträge nach einer Nummer, höchstens 100 und etwa 700000 Byte, mindestens aber einer. */
  #auszug(id, stand, nach) {
    const entries = [];
    let groesse = 0;
    for (const { jws } of this.eintraege(id, nach).slice(0, 100)) {
      if (entries.length && groesse + jws.length > 700000) break;
      groesse += jws.length;
      entries.push(jws);
    }
    return { entries, head: { seq: stand.nr, digest: stand.kopf } };
  }

  /**
   * Übernimmt Einträge aus einer Quittung. Was davon gilt, bleibt, auch wenn ein späterer scheitert.
   * `after` ist die Nummer, nach der gefragt wurde.
   */
  #auszugUebernehmen(id, von, { entries, head }, { after, versuch = 0 }) {
    const nummer = () => this.vorgang(id)?.stand.nr ?? 0;
    const vorher = nummer();
    for (const jws of entries) {
      try {
        this.uebernehmen(jws);
      } catch (fehler) {
        if (!(fehler instanceof Fehler)) throw fehler;
        if (fehler.code === 'unavailable') return this.nachfragen(id, von, { versuch: versuch + 1 }); // später noch einmal
        if (fehler.code !== 'gap') fehler.danach?.(); // Eine falsche Antwort auf case.sync löst kein neues case.sync aus.
        return this.staat.melden(`Vorgang ${id}: Ein Eintrag von ${this.staat.partner(von).profil.name} ließ sich nicht übernehmen: ${fehler.message}`, { warnung: true, einmal: true });
      }
    }
    if (head.seq > nummer()) return void (nummer() > vorher && this.nachfragen(id, von));
    // Eine andere Prüfsumme ist nur eine Behauptung. Erst der unterschriebene Eintrag dazu entscheidet.
    const eigener = this.speicher.eine('SELECT digest FROM eintraege WHERE vorgang = ? AND nr = ?', id, head.seq);
    if (eigener && eigener.digest !== head.digest && after >= head.seq) this.nachfragen(id, von, { after: head.seq - 1 });
  }

  #syncAuswerten({ an, stand, result, bezug }) {
    if (stand !== 'zugestellt') return;
    this.#form('case.sync', result);
    const v = this.vorgang(bezug.vorgang);
    // Nur der Protokollführer kann bestätigen, dass ein Schritt nicht im Protokoll steht.
    if (bezug.withdraw && result.withdrawn === true && an === v?.host && v.offen?.schritt === bezug.withdraw) {
      this.speicher.tun('UPDATE vorgaenge SET offen = NULL WHERE id = ?', v.id);
      this.staat.melden(`${v.titel}: Der Rückzug ist bestätigt. Der Schritt gilt als nicht geschehen.`);
    }
    if (result.known && !(v && this.#unbeteiligt(v, an))) this.#auszugUebernehmen(bezug.vorgang, an, result, bezug);
  }

  /** Einen Unbeteiligten fragen wir nur zum Schein. Bei einem eigenen Antrag ohne Bestätigung zählt, wen er nennt. */
  #unbeteiligt(v, id) {
    return v.host !== id && !staatenIn(this.#mitOffenerEroeffnung(v.id).stand.beteiligte).includes(id);
  }

  /** Vergleicht alle gemeinsamen Vorgänge mit einem Partner. */
  abgleichen(an, after) {
    const { staat } = this;
    if (!staat.partner(an).profil.capabilities.some((c) => c.id === 'cases.generic' || feld(staat.arten, c.id) || c.id.includes(':'))) return;
    staat.versand.einreihen(an, 'case.list', after ? { after } : {});
    staat.speicher.merken('abgeglichen', { ...staat.speicher.einstellung('abgeglichen'), [an]: staat.uhr() });
  }

  #listeBeantworten(von, { after }) {
    if (after !== undefined && !UUID.test(after)) throw new Fehler('invalid_data', 'after muss eine Vorgangskennung sein.', { details: { field: 'after' } });
    const alle = this.speicher.alle('SELECT id FROM vorgaenge WHERE stand IS NOT NULL AND id > ? ORDER BY id', after ?? '')
      .map(({ id }) => this.vorgang(id)).filter((v) => staatenIn(v.stand.beteiligte).includes(von));
    const cases = alle.slice(0, 500).map((v) => ({ case: v.id, seq: v.stand.nr, digest: v.stand.kopf, host: v.host }));
    return { cases, ...(alle.length > 500 && { next: cases.at(-1).case }) };
  }

  #listeAuswerten({ an, stand, result }) {
    if (stand !== 'zugestellt') return;
    this.#form('case.list', result);
    for (const { case: id, seq, digest } of result.cases) {
      const v = this.vorgang(id);
      if (v && this.#unbeteiligt(v, an)) { this.nachfragen(id, an, { after: 0 }); continue; } // Unser Schweigen verriete ihm, dass es den Vorgang gibt.
      if (v?.angehalten) continue;
      const nr = v?.stand.nr ?? 0;
      if (seq > nr) { this.nachfragen(id, an); continue; }
      const eigener = this.speicher.eine('SELECT digest FROM eintraege WHERE vorgang = ? AND nr = ?', id, seq);
      if (eigener.digest !== digest) this.nachfragen(id, an, { after: seq - 1 }); // Erst seine unterschriebene Fassung ist ein Beweis.
      else if (seq < nr && v.host === this.staat.id) {
        for (const e of this.eintraege(id, seq)) this.staat.versand.einreihen(an, 'case.entry', { entry: e.jws }, { vorgang: id, nr: e.nr });
      }
    }
    if (result.next) this.abgleichen(an, result.next);
  }

  /** Nach dem Einspielen einer Sicherung: Profil neu, Vorgänge mit allen abgleichen, bis dahin keine Schritte. */
  ruecksicherung() {
    const { staat } = this;
    staat.speicher.zusammen(() => {
      staat.speicher.merken('ruecksicherung', staat.uhr());
      staat.profilErneuern({ rueckgesichert: true });
      staat.bekanntgeben();
      for (const { id } of staat.partnerliste('connected')) this.abgleichen(id);
    });
  }

  #nachRuecksicherung(staaten) {
    const seit = this.staat.speicher.einstellung('ruecksicherung');
    if (!seit || this.staat.uhr() > seit + TAG) return;
    const wartet = staaten.some((id) => this.speicher.eine("SELECT 1 FROM ausgang WHERE an = ? AND stand = 'wartet' AND typ IN ('case.list', 'case.sync')", id));
    if (wartet) throw new Fehler('unavailable', 'Nach einer Rücksicherung läuft noch der Abgleich. Versuche es später erneut.');
  }

  // ---- Rückzug, Anhalten, Fristen (Abschnitte 9 bis 11) ----

  zurueckziehen(id) {
    this.speicher.zusammen(() => {
      const v = this.#noetig(id);
      if (!v.offen) throw new Fehler('invalid_transition', 'Es gibt keinen offenen Schritt.');
      this.speicher.tun("UPDATE ausgang SET stand = 'eingestellt' WHERE id = ? AND stand = 'wartet'", v.offen.nachricht);
      this.nachfragen(id, v.host, { withdraw: v.offen.schritt });
    });
  }

  anhalten(id, grund, beweis) {
    this.speicher.tun('UPDATE vorgaenge SET angehalten = COALESCE(angehalten, ?) WHERE id = ?', grund, id);
    this.staat.melden(`Vorgang ${id} ist angehalten. ${grund}`, { warnung: true, beweis });
  }

  /** Hebt das Anhalten auf, nachdem die Betreiber die Ursache geklärt haben. */
  fortsetzen(id) {
    this.speicher.zusammen(() => {
      const v = this.#noetig(id);
      this.speicher.tun('UPDATE vorgaenge SET angehalten = NULL WHERE id = ?', id);
      for (const staat of staatenIn(v.stand.beteiligte)) if (staat !== this.staat.id) this.nachfragen(id, staat);
    });
  }

  /** Nimmt für abgelaufene Fristen einen Schritt auf. Das darf nur der Protokollführer. */
  fristen() {
    const { staat } = this;
    for (const v of this.liste()) {
      const frist = v.host === staat.id && !v.angehalten && v.art.states[v.stand.zustand]?.deadline;
      const wert = frist && feld(v.stand.akte, frist.field);
      if (!wert || ende(wert) >= staat.uhr()) continue;
      if (v.art.type.includes(':')) { // Eine fremde Beschreibung löst nichts von selbst aus (Abschnitt 13).
        staat.melden(`${v.titel}: Die Frist ist vorbei (${wert}). Vorgesehen ist die Aktion „${v.art.actions[frist.action].title}“. Vorgang ${v.id}`, { einmal: true });
        continue;
      }
      const rolle = v.art.actions[frist.action].by.find((r) => feld(v.stand.beteiligte, r)?.some((b) => b.state === staat.id));
      const b = rolle && v.stand.beteiligte[rolle].find((x) => x.state === staat.id);
      if (!b) continue;
      try {
        this.speicher.zusammen(() => this.#abschicken(v.art, v.stand, {
          case: v.id, type: v.art.type, version: v.version, action: frist.action, role: rolle, party: b.id,
          actor: { name: 'Fristablauf', automated: true }, base: { seq: v.stand.nr, digest: v.stand.kopf }, data: {},
        }));
      } catch (fehler) {
        if (!(fehler instanceof Fehler)) throw fehler;
        this.speicher.zusammen(() => this.anhalten(v.id, `Die Frist ließ sich nicht auslösen: ${fehler.message}`));
      }
    }
  }

  /** Nach einem Schlüsselwiderruf: derselbe Schritt mit neuer Zeit und neuem Schlüssel (Kapitel 02, Abschnitt 7). */
  neuUnterschreiben(jws) {
    return this.staat.unterschreiben(TYP.schritt, { ...lesen(jws, TYP.schritt).inhalt, time: zeittext(this.staat.uhr()) });
  }

  // ---- Belege (Kapitel 09) ----

  /** Erzeugt eine Beweisdatei zu einem Vorgang. */
  beleg(id) {
    const v = this.#noetig(id);
    const entries = this.eintraege(id).map((e) => e.jws);
    if (!entries.length) throw new Fehler('not_found', 'Zu diesem Vorgang gibt es noch keinen Eintrag.');
    const unterschriften = entries.flatMap((jws) => [lesen(jws, TYP.eintrag), lesen(lesen(jws, TYP.eintrag).inhalt.step, TYP.schritt)]);
    return {
      ...belegkopf(this.staat, v.titel, { case: id, type: v.art.type }), entries,
      keyLogs: this.#akten(unterschriften), receipts: [],
      ...(!v.art.type.includes(':') && { definition: v.art }),
    };
  }

  /** Erzeugt eine Beweisdatei zu zugestellter Post. */
  postbeleg(id) {
    const receipts = this.staat.post.zustellungen(id);
    if (!receipts.length) throw new Fehler('not_found', 'Zu dieser Post gibt es keine Quittung.');
    const unterschriften = receipts.flatMap((p) => [lesen(p.message, TYP.nachricht), lesen(p.receipt, TYP.quittung)]);
    const { subject } = unterschriften[0].inhalt.body.mail;
    return { ...belegkopf(this.staat, `Post: ${subject}`.slice(0, 200)), entries: [], keyLogs: this.#akten(unterschriften), receipts };
  }

  /** Zu jedem Unterzeichner der neueste Stand der Akte, zu dem alle Unterschriften passen. */
  #akten(unterschriften) {
    const akten = {};
    for (const id of new Set(unterschriften.map((g) => g.staat))) {
      const akte = this.staat.akteVon(id);
      if (!akte) throw new Fehler('not_found', `Die Schlüsselakte von ${id} ist nicht bekannt.`);
      const seine = unterschriften.filter((g) => g.staat === id);
      const passt = (n) => {
        try {
          const geprueft = aktePruefen(akte.slice(0, n), id, this.staat.schemas);
          return seine.every((g) => (pruefen(g, geprueft, g.inhalt.time, false), true));
        } catch {
          return false;
        }
      };
      let n = akte.length;
      while (n > 1 && !passt(n)) n--;
      akten[id] = akte.slice(0, n);
    }
    return akten;
  }
}

const belegkopf = (staat, title, angaben = {}) => ({ mulink: '1.0', kind: 'evidence', ...angaben, title, exportedAt: zeittext(staat.uhr()), exportedBy: staat.id });

const mitStaatVorn = ({ state, ...rest }) => ({ state, ...rest });
