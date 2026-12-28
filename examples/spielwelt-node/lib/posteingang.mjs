// Kapitel 04, Abschnitte 2 bis 4: Nachrichten annehmen, genau einmal verarbeiten, Quittungen ausstellen.
import { Fehler } from './fehler.mjs';
import { lesen, TYP } from './jws.mjs';
import { MIB } from './netz.mjs';
import { ausJson, istObjekt, STAAT, TOLERANZ, UUID, VERSION, zeit, zeittext } from './werte.mjs';

export const GRENZE = 4 * MIB;
const LAUFZEIT = 60 * 86400; // Mit einem längst ersetzten Schlüssel lässt sich danach keine Nachricht mehr rückdatieren.
const NACHRICHTENTYP = /^([a-z0-9-]+(\.[a-z0-9-]+)+:)?[a-z][a-z0-9_.-]*$/;
const MIT_PROFIL = ['link.request', 'link.accept', 'state.updated'];

export class Posteingang {
  constructor(staat) {
    this.staat = staat;
  }

  /** Verarbeitet den Körper einer Anfrage. Liefert `{ status, koerper }`. */
  async annehmen(koerper) {
    let nachricht;
    try {
      nachricht = await this.#absenderFeststellen(koerper);
      const { from, type, body } = nachricht.inhalt;
      // Ab hier läuft alles in einer Transaktion ohne Netz. Unbekannte Verfasser sucht der Posteingang deshalb vorher.
      if (type === 'case.entry' && this.staat.partner(from).stand === 'connected') await this.staat.vorgaenge.verfasserSuchen([body.entry]);
    } catch (fehler) {
      return einfacherFehler(fehler);
    }
    return this.#beantworten(nachricht);
  }

  // ---- Teil A: einfache Fehler ohne Unterschrift ----

  async #absenderFeststellen(koerper) {
    const { staat } = this;
    let anfrage;
    try {
      anfrage = ausJson(koerper);
    } catch {
      // Die Prüfung darunter meldet den Fehler.
    }
    if (!istObjekt(anfrage) || anfrage.message === undefined) throw new Fehler('invalid_request', 'Erwartet wurde ein JSON-Objekt mit message.'); // 4
    const g = lesen(anfrage.message, TYP.nachricht); // 5
    const n = g.inhalt;
    if (!VERSION.test(n.mulink)) throw new Fehler('unsupported', 'Diese Protokollversion wird nicht unterstützt.'); // 6
    if (!UUID.test(n.id) || !STAAT.test(n.from) || typeof n.type !== 'string' || n.type.length > 100 || !NACHRICHTENTYP.test(n.type)
      || zeit(n.time) === null || zeit(n.expires) === null || !istObjekt(n.body)) {
      throw new Fehler('invalid_request', 'id, from, type, time, expires oder body haben eine falsche Form.'); // 7
    }
    if (zeit(n.expires) - zeit(n.time) > LAUFZEIT) throw new Fehler('invalid_request', 'Eine Nachricht läuft höchstens 60 Tage.');
    if (n.to !== staat.id) throw new Fehler('unknown_recipient', 'Die Nachricht ist an einen anderen Staat gerichtet.'); // 8
    if (staat.status === 'closed') throw new Fehler('not_connected', 'Dieser Staat ist geschlossen.'); // 9
    if (staat.status === 'moved') throw new Fehler('unavailable', 'Dieser Staat ist umgezogen.');
    const jetzt = staat.uhr();
    if (zeit(n.time) > jetzt + TOLERANZ) throw new Fehler('invalid_request', 'Der Zeitpunkt liegt in der Zukunft.'); // 10
    if (zeit(n.expires) < jetzt) throw new Fehler('expired', 'Die Nachricht ist abgelaufen.'); // 11
    if (MIT_PROFIL.includes(n.type)) await this.#profilAnnehmen(n); // 12
    if (!staat.kennt(n.from)) throw new Fehler('not_connected', 'Dieser Staat ist hier nicht bekannt.');
    await staat.mitNachladen(n.from, () => {
      if (g.staat !== n.from) throw new Fehler('unknown_key', 'Der Schlüssel gehört einem anderen Staat.');
      staat.pruefen(g, n.time, true); // 13
    });
    return g;
  }

  /** Zu Punkt 12: das mitgeschickte Profil prüfen und die Adresse bestätigen. */
  async #profilAnnehmen({ type, from, body }) {
    const { staat } = this;
    if (body.profile === undefined) throw new Fehler('invalid_request', 'Es fehlt body.profile.');
    const geprueft = staat.profilPruefen(body.profile);
    if (geprueft.profil.id !== from) throw new Fehler('invalid_signature', 'Das Profil gehört zu einem anderen Staat.');
    const bekannt = staat.kennt(from) && staat.partner(from);
    if (!bekannt && type !== 'link.request') throw new Fehler('not_connected', 'Dieser Staat ist hier nicht bekannt.');
    // Ein veraltetes Profil ändert nichts. Seine alte Adresse abzurufen wäre sinnlos.
    if (bekannt && staat.istVeraltet(geprueft, bekannt)) return;
    if (!bekannt || bekannt.profil.address !== geprueft.profil.address) {
      const fund = await staat.auffindenFuerFremde(geprueft.profil.address);
      if (fund.profil.id !== from) throw new Fehler('invalid_signature', 'Unter der genannten Adresse meldet sich ein anderer Staat.');
      staat.profilSpeichern(fund);
    } else staat.profilSpeichern(geprueft);
  }

  // ---- Teil B: Ab hier ist jede Antwort unterschrieben ----

  #beantworten(g) {
    const { staat } = this;
    const n = g.inhalt;
    try {
      const quittung = staat.speicher.zusammen(() => {
        const { stand } = staat.partner(n.from);
        if (stand === 'connected') staat.drossel('partner:' + n.from, 600); // 14
        else staat.drossel('fremd:' + n.from, 30, 600);
        if (stand === 'blocked') throw new Fehler('blocked', 'Dieser Staat ist gesperrt.'); // 15
        const behandlung = Object.hasOwn(staat.empfang, n.type) && staat.empfang[n.type];
        if (!behandlung) throw new Fehler('unsupported', 'Diesen Nachrichtentyp gibt es hier nicht.'); // 16
        if (stand !== 'connected' && !n.type.startsWith('link.') && n.type !== 'state.updated') { // 17
          throw new Fehler('not_connected', 'Es besteht keine Verbindung.');
        }
        const frueher = staat.speicher.eine('SELECT digest, quittung FROM eingang WHERE von = ? AND id = ?', n.from, n.id); // 18
        if (frueher?.digest === g.digest) return frueher.quittung;
        if (frueher) throw new Fehler('conflict', 'Diese Kennung gehört schon zu einer anderen Nachricht.');
        const result = behandlung(n.from, n.body) ?? {}; // 19
        const neu = this.#quittung(g, { status: 'accepted', result });
        staat.speicher.tun('INSERT INTO eingang VALUES (?, ?, ?, ?, ?, ?, ?)', n.from, n.id, n.type, g.digest, g.jws, neu, staat.uhr());
        return neu;
      });
      staat.versand.wecken(n.from);
      return { status: 200, koerper: { receipt: quittung } };
    } catch (fehler) {
      if (!(fehler instanceof Fehler)) return einfacherFehler(fehler);
      if (fehler.danach) staat.speicher.zusammen(fehler.danach);
      const quittung = this.#quittung(g, { status: 'rejected', result: fehler.result ?? {}, error: fehler.alsObjekt() });
      return { status: fehler.status, koerper: { receipt: quittung } };
    }
  }

  #quittung({ inhalt, digest }, ergebnis) {
    const { staat } = this;
    return staat.unterschreiben(TYP.quittung, {
      mulink: '1.0', message: inhalt.id, digest, from: staat.id, to: inhalt.from, time: zeittext(staat.uhr()), ...ergebnis,
    });
  }
}

export function einfacherFehler(grund) {
  if (!(grund instanceof Fehler)) console.error(grund);
  const fehler = grund instanceof Fehler ? grund : new Fehler('internal', 'Bei der Verarbeitung ist ein Fehler aufgetreten.');
  return { status: fehler.status, koerper: { error: fehler.alsObjekt() }, spaeter: fehler.voruebergehend };
}
