// Kapitel 07, Abschnitte 4 bis 6: Nachweise ausstellen, empfangen, prüfen und widerrufen.
import { randomUUID } from 'node:crypto';
import { Fehler } from './fehler.mjs';
import { lesen, TYP } from './jws.mjs';
import { mitParametern, MIB } from './netz.mjs';
import { ausJson, beginn, ende, gleich, heimat, istBehoerde, laenge, teilnehmeradresse, TOLERANZ, UUID, VERSION, zeit, zeittext } from './werte.mjs';

/** Diese Arten stellen nur der Staat und seine Behörden aus (Abschnitt 4). */
const AMTLICH = ['visa', 'passport', 'identity', 'citizenship', 'accreditation'];

export class Nachweise {
  constructor(staat) {
    this.staat = staat;
    this.empfang = {
      'credential.issue': (von, body) => this.#empfangen(von, body.credential),
      'credential.status': (von, body) => ({ known: this.#auskunftEmpfangen(von, body) }),
    };
    this.antworten = {
      'credential.issue': ({ an, stand, fehler }) => {
        if (stand !== 'zugestellt') staat.melden(`${staat.partner(an).profil.name} hat den Nachweis nicht bestätigt: ${fehler.message}`, { warnung: true });
      },
    };
  }

  // ---- Ausstellen ----

  /** Unterschreibt einen Nachweis. `aussteller` ist ein eigener Teilnehmer, `inhaber` eine Kurzform. `amtlich` erlaubt amtliche Arten auch einer Organisation. */
  unterschreiben({ aussteller, inhaber, art, titel, angaben = {}, von, bis, vorgang, amtlich = false }) {
    const { staat } = this;
    if (AMTLICH.includes(art) && !istBehoerde(aussteller.art) && !amtlich) throw new Fehler('not_allowed', 'Diese Art von Nachweis stellen nur der Staat und seine Behörden aus.');
    const jetzt = zeittext(staat.uhr());
    const adresse = teilnehmeradresse(inhaber.address); // aus einem fremden Schritt vielleicht unbrauchbar
    const inhalt = {
      mulink: '1.0', id: randomUUID(), kind: art, title: titel,
      issuer: { state: staat.id, id: aussteller.id, name: aussteller.name, kind: aussteller.art },
      subject: { id: inhaber.id, name: inhaber.name, ...(adresse && { address: `${adresse.lokal}@${adresse.adresse}` }) },
      claims: angaben, validFrom: von ?? jetzt.slice(0, 10), ...(bis && { validUntil: bis }),
      issuedAt: jetzt, statusUrl: `${staat.basis}/mulink/status`, ...(vorgang && { case: vorgang }),
    };
    const verstoss = staat.schemas.fehler('credential', inhalt);
    if (verstoss) throw new Fehler('invalid_data', `${verstoss.feld} ${verstoss.text}.`);
    return staat.unterschreiben(TYP.nachweis, inhalt);
  }

  /** Stellt einen Nachweis ohne Vorgang aus. */
  async ausstellen({ als, inhaber, ...angaben }) {
    const { staat } = this;
    const aussteller = staat.handelnder(als);
    const ziel = await staat.teilnehmerFinden(inhaber);
    const jws = this.unterschreiben({ aussteller, inhaber: ziel, ...angaben });
    staat.speicher.zusammen(() => {
      this.ablegen(jws);
      if (ziel.state === staat.id) return;
      const partner = staat.partner(ziel.state);
      if (partner.stand !== 'connected' || !staat.kann(partner, 'credentials')) throw new Fehler('not_connected', `${partner.profil.name} ist nicht verbunden oder nimmt keine Nachweise an.`);
      staat.versand.einreihen(ziel.state, 'credential.issue', { credential: jws });
    });
    return jws;
  }

  /** Legt einen geprüften Nachweis in die Sammlung. `vorgang` steht nur da, wenn er wirklich aus diesem Vorgang stammt. */
  ablegen(jws, vorgang = null) {
    const { inhalt } = lesen(jws, TYP.nachweis);
    this.staat.speicher.tun(`INSERT INTO nachweise (aussteller, id, inhaber, jws, vorgang, geaendert) VALUES (?, ?, ?, ?, ?, ?)
      ON CONFLICT (aussteller, id) DO UPDATE SET vorgang = COALESCE(vorgang, excluded.vorgang)`,
      inhalt.issuer.state, inhalt.id, inhalt.subject.id, jws, vorgang, this.staat.uhr());
  }

  // ---- Status ----

  /** Setzt den Status. Ein Widerruf ist endgültig. Der Heimatstaat des Inhabers bekommt eine Auskunft, auf Wunsch mit einem Grund für den Inhaber. */
  statusSetzen(aussteller, id, status, grund) {
    const { staat } = this;
    if (grund !== undefined && !istGrund(grund)) throw new Fehler('invalid_data', 'Der Grund ist ein Text mit höchstens 1000 Zeichen.', { details: { field: 'reason' } });
    // Der Grund gehört zum Status und geht mit ihm.
    if (!staat.speicher.tun(`UPDATE nachweise SET grund = COALESCE(?, CASE WHEN status = ? THEN grund END), status = ?, geaendert = ?
      WHERE aussteller = ? AND id = ? AND status <> 'revoked'`, grund || null, status, status, staat.uhr(), aussteller, id)) return;
    if (aussteller !== staat.id) return;
    const { inhaber } = this.#zeile(aussteller, id);
    const ziel = heimat(inhaber);
    if (ziel === staat.id || !staat.kennt(ziel)) return;
    const partner = staat.partner(ziel);
    if (partner.stand === 'connected' && staat.kann(partner, 'credentials')) staat.versand.einreihen(ziel, 'credential.status', { status: this.auskunft(id), ...(grund && { reason: grund }) });
  }

  #zeile(aussteller, id) {
    return this.staat.speicher.eine('SELECT * FROM nachweise WHERE aussteller = ? AND id = ?', aussteller, id);
  }

  /** Antwort des Endpunkts `status`, auch für unbekannte Nummern. */
  auskunft(id) {
    const { staat } = this;
    if (!UUID.test(id)) throw new Fehler('invalid_request', 'Die Nummer des Nachweises hat eine falsche Form.');
    const zeile = this.#zeile(staat.id, id);
    return staat.unterschreiben(TYP.status, {
      mulink: '1.0', credential: id, issuer: staat.id, status: zeile ? this.#abgelaufen(zeile) : 'unknown',
      checkedAt: zeittext(staat.uhr()), ...(zeile && { changedAt: zeittext(zeile.geaendert) }),
    });
  }

  #abgelaufen(zeile) {
    const { validUntil } = lesen(zeile.jws, TYP.nachweis).inhalt;
    return zeile.status !== 'revoked' && validUntil && ende(validUntil) < this.staat.uhr() ? 'expired' : zeile.status;
  }

  // ---- Empfangen ----

  /** Aufbau und Zugehörigkeit eines Nachweises, noch ohne Unterschrift. */
  lesen(jws) {
    const g = lesen(jws, TYP.nachweis);
    const { inhalt } = g;
    if (!VERSION.test(inhalt.mulink)) throw new Fehler('unsupported', 'Diese Protokollversion wird nicht unterstützt.');
    const verstoss = this.staat.schemas.fehler('credential', inhalt);
    if (verstoss) throw new Fehler('invalid_data', `Der Nachweis ist unvollständig: ${verstoss.feld} ${verstoss.text}.`);
    if (inhalt.issuer.state !== g.staat || heimat(inhalt.issuer.id) !== g.staat) throw new Fehler('invalid_data', 'Aussteller und Unterzeichner passen nicht zusammen.');
    return g;
  }

  /**
   * Hat dieser Aussteller unter der Nummer schon einen anderen Nachweis ausgestellt? Derselbe Inhalt darf neu
   * unterschrieben sein, etwa nach einem Schlüsselwechsel. Nummern anderer Aussteller zählen nicht.
   * Liefert das JWS, das schon da ist.
   */
  vorhanden({ inhalt }) {
    const zeile = this.#zeile(inhalt.issuer.state, inhalt.id);
    if (zeile && !gleich(lesen(zeile.jws, TYP.nachweis).inhalt, inhalt)) throw new Fehler('conflict', 'Unter dieser Nummer liegt schon ein anderer Nachweis dieses Ausstellers.');
    return zeile?.jws;
  }

  /** Nennt der Nachweis eine amtliche Art, aber einen Aussteller, der keine Behörde ist? */
  angemasst({ kind, issuer }) {
    return AMTLICH.includes(kind) && issuer.kind !== undefined && !istBehoerde(issuer.kind);
  }

  #empfangen(von, jws) {
    const { staat } = this;
    const g = this.lesen(jws); // 1
    if (g.staat !== von) throw new Fehler('invalid_data', 'Der Nachweis stammt nicht vom Absender.');
    if (this.angemasst(g.inhalt)) throw new Fehler('invalid_data', 'Diese Art von Nachweis stellen nur ein Staat und seine Behörden aus.', { details: { field: 'issuer.kind' } });
    staat.pruefen(g, g.inhalt.issuedAt, false); // 2
    const { title, subject } = g.inhalt;
    if (!staat.speicher.eine('SELECT 1 FROM teilnehmer WHERE id = ?', subject.id)) throw new Fehler('unknown_recipient', 'Den Inhaber gibt es hier nicht.'); // 3
    const erster = this.vorhanden(g); // 4
    if (erster) {
      // Es bleibt beim ersten. Nur wenn dessen Unterschrift nicht stimmt, tritt der geprüfte an seine Stelle.
      if (!this.#echt(erster)) staat.speicher.tun('UPDATE nachweise SET jws = ? WHERE aussteller = ? AND id = ?', jws, von, g.inhalt.id);
      return;
    }
    this.ablegen(jws);
    staat.melden(`${staat.partner(von).profil.name} hat für ${subject.name} ausgestellt: ${title}`);
  }

  #auskunftEmpfangen(von, { status, reason }) {
    const { staat } = this;
    const g = lesen(status, TYP.status);
    if (g.staat !== von) throw new Fehler('invalid_signature', 'Die Auskunft stammt nicht vom Absender.'); // 1
    staat.pruefen(g, g.inhalt.checkedAt, true);
    if (g.inhalt.issuer !== von || staat.schemas.fehler('credential-status', g.inhalt)) throw new Fehler('invalid_data', 'Die Auskunft ist unvollständig oder nennt einen anderen Aussteller.'); // 2
    return this.#auskunftSpeichern(g, istGrund(reason) ? reason : undefined); // Ein unbrauchbarer Grund hält einen Widerruf nicht auf.
  }

  /** Der Grund gehört zum Status. Eine spätere Auskunft ohne Grund löscht ihn nur, wenn sich der Status ändert. */
  #auskunftSpeichern({ jws, inhalt }, grund) {
    const { staat } = this;
    const zeile = this.#zeile(inhalt.issuer, inhalt.credential);
    if (!zeile) return false; // 3
    const geprueft = zeit(inhalt.checkedAt);
    if (geprueft < (zeile.geprueft ?? 0) || (zeile.status === 'revoked' && inhalt.status !== 'revoked')) return true; // 4
    staat.speicher.tun('UPDATE nachweise SET status = ?, geaendert = ?, auskunft = ?, geprueft = ?, grund = ? WHERE aussteller = ? AND id = ?',
      inhalt.status, zeit(inhalt.changedAt ?? inhalt.checkedAt), jws, geprueft, grund || (zeile.status === inhalt.status ? zeile.grund : null), inhalt.issuer, inhalt.credential);
    if (zeile.status !== inhalt.status) staat.melden(`Der Nachweis „${lesen(zeile.jws, TYP.nachweis).inhalt.title}“ hat jetzt den Status ${inhalt.status}.`);
    return true;
  }

  // ---- Prüfen (Abschnitt 6.1) ----

  /** Prüft einen vorgelegten Nachweis. Das Ergebnis trennt: echt, jetzt gültig, Auskunft aktuell. */
  async pruefen(text) {
    const { staat } = this;
    const g = this.lesen(String(text).replace(/\s+/g, ''));
    const { inhalt } = g;
    const hinweise = [];
    const art = await this.#ausstellerart(inhalt.issuer);
    if (art && !istBehoerde(art)) hinweise.push(`Ausgestellt hat ihn ${inhalt.issuer.name}. Das ist keine Behörde.`);
    if (!staat.akteVon(g.staat)) return { echt: null, hinweise: ['Der Aussteller ist hier unbekannt. Es lässt sich nichts bestätigen.'], nachweis: inhalt };
    if (await staat.mitNachladen(g.staat, () => staat.pruefen(g, inhalt.issuedAt, false))) hinweise.push('Der Schlüssel wurde später widerrufen. Allein mit ihm ist nichts bewiesen.');

    let status;
    let aktuell = true;
    if (g.staat === staat.id) status = lesen(this.auskunft(inhalt.id), TYP.status).inhalt.status;
    else {
      try {
        const antwort = await staat.holen(mitParametern(staat.partner(g.staat).profil.endpoints.status, { id: inhalt.id }), { grenze: MIB });
        const s = lesen(ausJson(antwort.koerper).status, TYP.status);
        await staat.mitNachladen(g.staat, () => staat.pruefen(s, s.inhalt.checkedAt, true));
        if (s.staat !== g.staat || s.inhalt.issuer !== g.staat || s.inhalt.credential !== inhalt.id || Math.abs(zeit(s.inhalt.checkedAt) - staat.uhr()) > TOLERANZ) {
          throw new Error('Die Auskunft passt nicht.');
        }
        this.#auskunftSpeichern(s);
        status = s.inhalt.status;
      } catch {
        const zeile = this.#zeile(g.staat, inhalt.id);
        aktuell = false;
        status = zeile?.status;
        hinweise.push(zeile?.geprueft ? `Der Aussteller antwortet nicht. Letzter Stand vom ${zeittext(zeile.geprueft)}.` : 'Der Aussteller antwortet nicht. Ein Status ist nicht bekannt.');
      }
    }
    const jetzt = staat.uhr();
    const imZeitraum = beginn(inhalt.validFrom) <= jetzt && (!inhalt.validUntil || ende(inhalt.validUntil) >= jetzt);
    return { echt: true, gueltig: status === 'valid' && imZeitraum, aktuell, status, imZeitraum, hinweise, nachweis: inhalt };
  }

  /** Welche Art von Teilnehmer hat ausgestellt? Fehlt die Angabe, hilft sein Profil (Abschnitt 4). Ist auch das nicht zu bekommen, bleibt es offen. */
  async #ausstellerart({ kind, id }) {
    if (kind) return kind;
    try {
      return (await this.staat.teilnehmerFinden(id)).kind;
    } catch {
      return undefined;
    }
  }

  /** Stimmt die Unterschrift? Bei Nachweisen aus Vorgängen kann der Schlüssel noch unbekannt sein (Kapitel 05, Abschnitt 12, Punkt 6). */
  #echt(jws) {
    const g = lesen(jws, TYP.nachweis);
    try {
      this.staat.pruefen(g, g.inhalt.issuedAt, false);
      return true;
    } catch (fehler) {
      if (!(fehler instanceof Fehler)) throw fehler;
      return false;
    }
  }

  /**
   * Alle Nachweise, wahlweise nur die eines eigenen Inhabers. `echt` sagt, ob die Unterschrift geprüft ist.
   * Den Grund für einen Status bekommt nur der Inhaber zu sehen (Abschnitt 6).
   */
  liste(inhaber) {
    const id = inhaber && this.staat.handelnder(inhaber).id;
    return this.staat.speicher.alle('SELECT * FROM nachweise WHERE (? IS NULL OR inhaber = ?) ORDER BY geaendert DESC', id ?? null, id ?? null)
      .map((z) => ({ ...lesen(z.jws, TYP.nachweis).inhalt, status: this.#abgelaufen(z), echt: this.#echt(z.jws), jws: z.jws, ...(inhaber && z.grund && { grund: z.grund }) }));
  }
}

const istGrund = (grund) => typeof grund === 'string' && laenge(grund) <= 1000;
