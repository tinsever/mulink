// Kapitel 04, Abschnitte 5 bis 7: Nachrichten unterschreiben, zustellen, wiederholen und Quittungen prüfen.
import { randomUUID } from 'node:crypto';
import { Fehler, istVoruebergehend } from './fehler.mjs';
import { lesen, TYP } from './jws.mjs';
import { MIB } from './netz.mjs';
import { ausJson, istObjekt, zeittext } from './werte.mjs';

const TAG = 86400;
const WARTEN = [30, 120, 600, 1800, 3600, 3 * 3600, 6 * 3600, 12 * 3600];

export class Versand {
  #laeuft;

  constructor(staat) {
    this.staat = staat;
  }

  /** Unterschreibt eine Nachricht und legt sie in den Ausgang. `bezug` sagt der Auswertung, worum es ging. Mit `warten` geht sie erst nach so vielen Sekunden hinaus. */
  einreihen(an, typ, body, bezug = {}, warten = 0) {
    const { staat } = this;
    staat.handlungsfaehig();
    const partner = staat.partner(an);
    const zeit = staat.uhr();
    const id = randomUUID();
    const nachricht = {
      mulink: '1.0', id, type: typ, from: staat.id, to: an,
      time: zeittext(zeit), expires: zeittext(zeit + 30 * TAG), body,
    };
    const jws = staat.unterschreiben(TYP.nachricht, nachricht);
    const grenze = partner.profil.limits?.maxMessageBytes ?? MIB;
    if (jws.length + 14 > grenze) throw new Fehler('too_large', `Die Nachricht ist für ${partner.profil.name} zu groß.`);
    const reihe = staat.speicher.eine('SELECT COALESCE(MAX(reihe), 0) + 1 AS n FROM ausgang').n;
    staat.speicher.tun(
      'INSERT INTO ausgang (id, an, typ, jws, bezug, naechster, ablauf, reihe) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
      id, an, typ, jws, JSON.stringify(bezug), zeit + warten, zeit + 30 * TAG, reihe,
    );
    return id;
  }

  /** Stellt alles Fällige zu. Ein stummer Partner hält die anderen nicht auf. */
  zustellen() {
    this.#laeuft ??= this.#alle().finally(() => (this.#laeuft = undefined));
    return this.#laeuft;
  }

  async #alle() {
    const { speicher, uhr } = this.staat;
    if (this.staat.status === 'moved') return; // Der neue Server hat dieselben wartenden Nachrichten.
    for (;;) {
      const partner = speicher.alle("SELECT DISTINCT an FROM ausgang WHERE stand = 'wartet' AND naechster <= ?", uhr());
      const erledigt = await Promise.all(partner.map(({ an }) => this.#anPartner(an)));
      if (!erledigt.some((n) => n > 0)) return;
    }
  }

  async #anPartner(an) {
    const { staat } = this;
    const { speicher, uhr } = staat;
    let zahl = 0;
    let hindernis; // Meldet sich unter der Adresse nicht der Partner, geht nichts hinaus.
    try {
      await staat.adressePruefen(an);
    } catch (grund) {
      if (!(grund instanceof Fehler)) throw grund;
      hindernis = grund;
    }
    for (;;) {
      // Solange eine Zusage zur Verbindung unterwegs ist, warten andere Nachrichten.
      // Der Partner würde sie sonst endgültig mit not_connected ablehnen.
      const zeile = speicher.eine(
        `SELECT * FROM ausgang WHERE an = ? AND stand = 'wartet' AND naechster <= ?
         AND (typ LIKE 'link.%' OR NOT EXISTS (SELECT 1 FROM ausgang z WHERE z.an = ausgang.an AND z.stand = 'wartet' AND z.typ LIKE 'link.%'))
         ORDER BY reihe LIMIT 1`, an, uhr());
      if (!zeile) return zahl;
      // Die Frist vorab verlängern. So verschickt kein zweiter Prozess dieselbe Nachricht gleichzeitig.
      if (!speicher.tun("UPDATE ausgang SET naechster = ? WHERE id = ? AND stand = 'wartet' AND naechster = ?", uhr() + 60, zeile.id, zeile.naechster)) continue;
      await this.#versuchen({ ...zeile, bezug: JSON.parse(zeile.bezug) }, hindernis);
      zahl++;
    }
  }

  async #versuchen(zeile, hindernis) {
    const { staat } = this;
    if (staat.uhr() > zeile.ablauf) return this.#abschliessen(zeile, 'aufgegeben', { fehler: { code: 'expired', message: 'Die Frist zur Zustellung ist vorbei.' } });

    let warten = 0;
    let geantwortet = false;
    let fehler;
    try {
      if (hindernis) throw hindernis;
      const partner = staat.partner(zeile.an);
      const antwort = await staat.holen(partner.profil.endpoints.inbox, { methode: 'POST', koerper: JSON.stringify({ message: zeile.jws }), grenze: MIB })
        .catch((grund) => { throw new Fehler('unavailable', `${partner.profil.name} antwortet nicht: ${grund.message}`); });
      warten = Math.min(Number(antwort.kopf['retry-after']) || 0, TAG);
      const inhalt = lesbar(antwort);
      geantwortet = true;
      if (inhalt.receipt !== undefined) {
        const quittung = await this.#quittungPruefen(zeile, inhalt.receipt);
        const { status, error, result } = quittung.inhalt;
        if (zeile.typ.startsWith('case.') && Array.isArray(result.entries)) await staat.vorgaenge.verfasserSuchen(result.entries);
        if (status === 'accepted') return this.#abschliessen(zeile, 'zugestellt', quittung);
        // Eine Unterschrift beweist: Der Empfänger hat ein aktuelles Bild von uns. Ein unknown_key gilt dann dem Inhalt und ist endgültig.
        if (error.code === 'unknown_key' || !this.#nochEinmal(zeile, error)) return this.#abschliessen(zeile, 'abgelehnt', { ...quittung, fehler: error });
        fehler = error;
      } else fehler = inhalt.error;
    } catch (grund) {
      if (!(grund instanceof Fehler)) throw grund;
      fehler = grund.alsObjekt();
    }
    if (!this.#nochEinmal(zeile, fehler)) return this.#abschliessen(zeile, 'aufgegeben', { fehler });

    warten = Math.max(warten, WARTEN[Math.min(zeile.versuche, WARTEN.length - 1)]);
    staat.speicher.tun('UPDATE ausgang SET versuche = versuche + 1, naechster = ?, fehler = ? WHERE id = ?', staat.uhr() + warten, JSON.stringify(fehler), zeile.id);
    // Vielleicht ist der Partner umgezogen (Kapitel 03, Abschnitt 6).
    if (!hindernis && (geantwortet || zeile.versuche >= 1)) await staat.profilNachladen(zeile.an);
  }

  #nochEinmal(zeile, fehler) {
    if (fehler.code === 'unknown_key') return zeile.versuche < 4; // insgesamt 5 Versuche
    return istVoruebergehend(fehler);
  }

  async #quittungPruefen(zeile, jws) {
    const { staat } = this;
    const q = lesen(jws, TYP.quittung);
    const { inhalt } = q;
    const eigene = lesen(zeile.jws, TYP.nachricht);
    if (inhalt.message !== zeile.id || inhalt.digest !== eigene.digest || inhalt.from !== zeile.an || inhalt.to !== staat.id) {
      throw new Fehler('invalid_signature', 'Die Quittung gehört nicht zu dieser Nachricht.');
    }
    await staat.mitNachladen(zeile.an, () => staat.pruefen(q, inhalt.time, true));
    const verstoss = staat.schemas.fehler('receipt', inhalt);
    if (verstoss) throw new Fehler('invalid_data', `Die Quittung ist unvollständig: ${verstoss.feld} ${verstoss.text}.`);
    return q;
  }

  #abschliessen(zeile, stand, { jws = null, inhalt, fehler }) {
    const { staat } = this;
    try {
      staat.speicher.zusammen(() => {
        // Inzwischen kann der Benutzer den Schritt zurückgezogen haben. Dann zählt die Antwort trotzdem.
        staat.speicher.tun('UPDATE ausgang SET stand = ?, quittung = ?, fehler = ? WHERE id = ?', stand, jws, fehler ? JSON.stringify(fehler) : null, zeile.id);
        staat.antworten[zeile.typ]?.({ ...zeile, stand, result: inhalt?.result ?? {}, fehler, body: lesen(zeile.jws, TYP.nachricht).inhalt.body });
      });
    } catch (grund) {
      // Die Nachricht ist zugestellt, nur die Auswertung der Antwort scheiterte. Auch Unsinn vom Partner darf den Versand nicht anhalten.
      if (!(grund instanceof Fehler)) console.error(grund);
      staat.speicher.zusammen(() => {
        staat.speicher.tun('UPDATE ausgang SET stand = ?, quittung = ? WHERE id = ?', stand, jws, zeile.id);
        grund.danach?.();
        staat.melden(`Die Antwort auf ${zeile.typ} ließ sich nicht übernehmen: ${grund.message}`, { warnung: true });
      });
    }
  }

  /** Meldet sich ein Partner, versuchen wir Wartendes sofort (Abschnitt 5, „Bald wieder da“). Was ihm zu viel war, wartet weiter. */
  wecken(an) {
    this.staat.speicher.tun(`UPDATE ausgang SET naechster = ? WHERE an = ? AND stand = 'wartet' AND versuche > 0
      AND COALESCE(json_extract(fehler, '$.code'), '') <> 'rate_limited'`, this.staat.uhr(), an);
  }

  /** Nach dem Widerruf eines Schlüssels stecken Wartende in neuen Umschlägen (Kapitel 02, Abschnitt 7). */
  neuVerpacken() {
    const { staat } = this;
    for (const zeile of staat.speicher.alle("SELECT * FROM ausgang WHERE stand = 'wartet' ORDER BY reihe")) {
      const { type, body } = lesen(zeile.jws, TYP.nachricht).inhalt;
      const bezug = JSON.parse(zeile.bezug);
      if (body.profile) body.profile = staat.profil;
      if (body.status) body.status = staat.nachweise.auskunft(lesen(body.status, TYP.status).inhalt.credential);
      if (type === 'case.step') body.step = staat.vorgaenge.neuUnterschreiben(body.step);
      const neu = this.einreihen(zeile.an, type, body, bezug);
      staat.speicher.tun('DELETE FROM ausgang WHERE id = ?', zeile.id);
      staat.speicher.tun('UPDATE ausgang SET reihe = ? WHERE id = ?', zeile.reihe, neu);
      staat.speicher.tun("UPDATE vorgaenge SET offen = json_set(offen, '$.nachricht', ?) WHERE json_extract(offen, '$.nachricht') = ?", neu, zeile.id);
    }
  }
}

/** Liest die Antwort. Alles, was nicht nach µLink aussieht, gilt als vorübergehende Störung. */
function lesbar({ status, koerper }) {
  try {
    const inhalt = ausJson(koerper);
    if (istObjekt(inhalt) && (inhalt.receipt !== undefined || typeof inhalt.error?.code === 'string')) return inhalt;
  } catch {
    // Keine Antwort von µLink, siehe unten.
  }
  return { error: status === 413 ? new Fehler('too_large', 'Die Nachricht ist zu groß.').alsObjekt() : new Fehler('unavailable', `Unerwartete Antwort mit Status ${status}.`).alsObjekt() };
}
