// Kapitel 06, Abschnitt 1: Post schreiben und empfangen.
import { randomUUID } from 'node:crypto';
import { felderPruefen } from './auswertung.mjs';
import { Fehler } from './fehler.mjs';
import { ohne, heimat, UUID, zeittext } from './werte.mjs';

const ANHAENGE = [{ name: 'attachments', type: 'files', title: 'Anhänge' }];

export class Post {
  constructor(staat) {
    this.staat = staat;
    this.empfang = { 'mail.send': (von, body) => this.#empfangen(von, body) };
    this.antworten = {
      'mail.send': ({ an, stand, result, fehler, body }) => {
        const name = staat.partner(an).profil.name;
        if (stand !== 'zugestellt') return staat.melden(`Die Post „${body.mail.subject}“ an ${name} ist nicht bestätigt: ${fehler.message}`, { warnung: true });
        if (result.unknown?.length) staat.melden(`Die Post „${body.mail.subject}“ erreichte in ${name} nicht alle: ${result.unknown.join(', ')}`);
      },
    };
  }

  /** Schreibt Post an Empfänger in beliebig vielen Staaten. Liefert die Kennung. */
  async senden({ von, durch, an, betreff, text, antwortAuf, anhaenge, id = randomUUID() }) {
    const { staat } = this;
    const absender = staat.handelnder(von);
    const empfaenger = [];
    for (const wer of an) empfaenger.push(await staat.teilnehmerFinden(wer));
    const frage = antwortAuf && staat.speicher.eine('SELECT inhalt FROM post WHERE id = ?', antwortAuf);
    const mail = {
      id,
      thread: (frage && JSON.parse(frage.inhalt).thread) ?? id,
      from: { ...staat.kurzform(absender), actor: staat.actor(absender, durch) },
      to: empfaenger.map((e) => ohne(e, 'state', 'status')),
      subject: betreff,
      text,
      official: !['person', 'player'].includes(absender.art),
      sentAt: zeittext(staat.uhr()),
      ...(antwortAuf && { replyTo: antwortAuf }),
      ...(anhaenge?.length && { attachments: anhaenge }),
    };
    this.#aufbau({ mail, recipients: empfaenger.map((e) => e.id) });
    staat.speicher.zusammen(() => {
      const hier = empfaenger.filter((e) => e.state === staat.id).map((e) => e.id);
      staat.speicher.tun('INSERT INTO post VALUES (?, ?, ?, ?, ?)', staat.id, id, JSON.stringify(mail), JSON.stringify(hier), staat.uhr());
      for (const ziel of new Set(empfaenger.map((e) => e.state))) {
        if (ziel === staat.id) continue;
        const partner = staat.partner(ziel);
        if (partner.stand !== 'connected' || !staat.kann(partner, 'mail')) throw new Fehler('not_connected', `${partner.profil.name} ist nicht verbunden oder nimmt keine Post an.`);
        staat.versand.einreihen(ziel, 'mail.send', { mail, recipients: empfaenger.filter((e) => e.state === ziel).map((e) => e.id) }, { post: id });
      }
    });
    return id;
  }

  #aufbau(body) {
    const verstoss = this.staat.schemas.fehler('message#mail.send', body);
    if (verstoss) throw new Fehler('invalid_data', `${verstoss.feld} ${verstoss.text}.`, { details: { field: verstoss.feld } });
  }

  #empfangen(von, body) {
    const { staat } = this;
    this.#aufbau(body); // 1
    const { mail, recipients } = body;
    if (mail.from.actor?.id && heimat(mail.from.actor.id) !== von) throw new Fehler('invalid_data', 'Der Handelnde gehört zu einem anderen Staat.', { details: { field: 'mail.from.actor.id' } });
    if (heimat(mail.from.id) !== von) throw new Fehler('not_allowed', 'Der Absender der Post gehört nicht zum sendenden Staat.'); // 2
    felderPruefen(ANHAENGE, mail); // 3
    const bekannt = (id) => staat.speicher.eine("SELECT 1 FROM teilnehmer WHERE id = ? AND status = 'active'", id);
    const delivered = recipients.filter(bekannt); // 4
    const unknown = recipients.filter((id) => !bekannt(id));
    if (!delivered.length) throw new Fehler('unknown_recipient', 'Keiner der Empfänger ist hier bekannt.');
    const vorhanden = staat.speicher.eine('SELECT empfaenger FROM post WHERE staat = ? AND id = ?', von, mail.id); // 5
    if (vorhanden) { // Dieselbe Post bekommen nur noch die, die sie noch nicht haben.
      staat.speicher.tun('UPDATE post SET empfaenger = ? WHERE staat = ? AND id = ?', JSON.stringify([...new Set([...JSON.parse(vorhanden.empfaenger), ...delivered])]), von, mail.id);
    } else {
      staat.speicher.tun('INSERT INTO post VALUES (?, ?, ?, ?, ?)', von, mail.id,
        JSON.stringify({ ...mail, thread: UUID.test(mail.thread) ? mail.thread : mail.id, official: mail.official === true }), JSON.stringify(delivered), staat.uhr());
    }
    if (!vorhanden) staat.melden(`Neue Post von ${staat.anzeige(mail.from)}: ${mail.subject}`);
    return { delivered, ...(unknown.length && { unknown }) };
  }

  /** Eingegangene Post, die neueste zuerst. */
  liste(fuer) {
    const id = fuer && this.staat.handelnder(fuer).id;
    return this.staat.speicher.alle('SELECT * FROM post ORDER BY zeit DESC').map((z) => ({ staat: z.staat, ...JSON.parse(z.inhalt), empfaenger: JSON.parse(z.empfaenger) }))
      .filter((p) => (id ? p.empfaenger.includes(id) : p.empfaenger.length));
  }

  /** Nachricht und Quittung einer Post für einen Beleg, gesendet oder empfangen. */
  zustellungen(id) {
    const { speicher } = this.staat;
    const gesendet = speicher.alle("SELECT jws AS message, quittung AS receipt FROM ausgang WHERE typ = 'mail.send' AND quittung IS NOT NULL AND json_extract(bezug, '$.post') = ?", id);
    const empfangen = speicher.alle("SELECT jws AS message, quittung AS receipt FROM eingang WHERE typ = 'mail.send'")
      .filter(({ message }) => JSON.parse(Buffer.from(message.split('.')[1], 'base64url')).body.mail.id === id);
    return [...gesendet, ...empfangen].map(({ message, receipt }) => ({ message, receipt }));
  }
}
