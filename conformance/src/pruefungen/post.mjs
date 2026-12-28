// Post (06, Abschnitt 1)
import { schreibZeit, sha256, uuid } from '../werte.mjs';
import { erwarteAlle, fallFuer } from './hilfe.mjs';
import { pruefeGleichzeitige } from './kern.mjs';
import { staatDort } from './akte.mjs';

export function datei(name = 'pruefung.txt', inhalt = 'Inhalt der Prüfung', zusatz = {}) {
  const bytes = Buffer.from(inhalt);
  return { name, mediaType: 'text/plain', size: bytes.length, digest: sha256(bytes).toString('hex'), content: bytes.toString('base64'), ...zusatz };
}

export function brief(von, absender, empfaenger, zusatz = {}) {
  const id = uuid();
  return { id, thread: id, from: von.kurzform(absender), to: empfaenger, subject: 'Automatische Prüfung', text: 'Diese Post schickt ein Prüfprogramm.', official: false, sentAt: schreibZeit(Date.now() / 1000), ...zusatz };
}

/** Sucht einen aktiven Teilnehmer der geprüften Seite, der Post bekommen kann. */
export function empfaengerDort(u) {
  const kurz = (t) => ({ id: t.id, name: t.name, address: t.address, kind: t.kind });
  const liste = u.teilnehmer ?? [];
  const t = u.genannte.empfaenger?.teilnehmer ?? liste.find((x) => x.kind === 'person') ?? liste.find((x) => x.kind !== 'state');
  return t ? kurz(t) : { id: `${u.ziel.id}.state`, name: u.ziel.profil.name, address: `staat@${u.ziel.profil.address}`, kind: 'state' };
}

export async function pruefePost(u) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  const f = u.staaten.get('fremd');
  const fall = fallFuer(u);
  const dort = empfaengerDort(u);
  const unbekannt = `${u.ziel.id}.gibtesnicht234567`;
  const sende = (zusatz = {}, { von = a, absender = von.person, an = [dort.id], ...o } = {}) => u.sende(von, 'mail.send', { mail: brief(von, absender, [dort], zusatz), recipients: an }, o);
  b.gruppe('Post');
  await fall('post.gueltig', `Post an ${dort.name} wird zugestellt`, '06, Abschnitt 1', null, () => sende(), {
    dann: (p, x) => {
      p.gleich(x.ergebnis.delivered.join(), dort.id, 'delivered');
      p.wahr(x.ergebnis.unknown === undefined, 'unknown steht da, obwohl alle bekannt sind.');
    },
  });
  const mail = brief(a, a.person, [dort], { subject: 'Doppelte Zustellung' });
  await b.pruefe('post.doppelt', 'Dieselbe Post in einem neuen Umschlag gilt als zugestellt', '06, Abschnitt 1, Punkt 5; 04, Abschnitt 4', (p) => erwarteAlle(u, p, ['erste', 'zweite'].map((was) => [was, () => u.sende(a, 'mail.send', { mail, recipients: [dort.id] })]), null, { unterschrieben: true }));
  await fall('post.kennung-je-staat', 'Post eines anderen Staats mit derselben id ist andere Post', '06, Abschnitt 1, Punkt 5', null, () => sende({ id: mail.id }, { von: f }), { dann: (p, x) => p.gleich(x.ergebnis.delivered.join(), dort.id, 'delivered') });
  await fall('post.anhang', 'Post mit Anhang wird zugestellt', '06, Abschnitt 1, attachments', null, () => sende({ attachments: [datei(), datei('leer.bin', '', { mediaType: 'application/octet-stream' })] }));
  await fall('post.teilweise', 'Unbekannte Empfänger stehen in unknown, die anderen bekommen die Post', '06, Abschnitt 1', null, () => sende({}, { an: [dort.id, unbekannt] }), {
    dann: (p, x) => {
      p.gleich(x.ergebnis.delivered.join(), dort.id, 'delivered');
      p.gleich((x.ergebnis.unknown ?? []).join(), unbekannt, 'unknown');
    },
  });
  await fall('post.unbekannt', 'Ist kein Empfänger bekannt, ist die Antwort unknown_recipient', '06, Abschnitt 1, Punkt 4', 'unknown_recipient', () => sende({}, { an: [unbekannt] }));
  await b.pruefe('post.absender', 'Post im Namen eines fremden Teilnehmers ergibt not_allowed, auch bei unbekanntem Empfänger', '06, Abschnitt 1, Punkte 2 und 4', (p) => erwarteAlle(u, p, [
    ['Teilnehmer eines anderen Staates', () => sende({ from: f.kurzform(f.person) })], ['Teilnehmer des Empfängerstaats', () => sende({ from: dort })], ['dazu unbekannter Empfänger', () => sende({ from: f.kurzform(f.person) }, { an: [unbekannt] })],
  ], 'not_allowed', { unterschrieben: true }));
  await b.pruefe('post.grenzen', 'Längen zählen in Unicode-Zeichen: 200 Zeichen Betreff und 100000 Zeichen Text sind erlaubt', '06, Abschnitt 1; 01, Abschnitt 6, Punkt 8', (p) => erwarteAlle(u, p, [
    ['200 Emojis im Betreff', () => sende({ subject: '🙂'.repeat(200) })], ['100000 Umlaute', () => sende({ text: 'ä'.repeat(100000) })],
  ], null, { unterschrieben: true }));
  await b.pruefe('post.ungueltig', 'Falscher Aufbau ergibt invalid_data', '06, Abschnitt 1, Punkte 1 und 3; 05, Abschnitt 2.5', (p) => erwarteAlle(u, p, [
    ['leerer Betreff', () => sende({ subject: '' })], ['201 Zeichen Betreff', () => sende({ subject: 'ä'.repeat(201) })], ['ohne Text', () => sende({ text: undefined })], ['100001 Zeichen Text', () => sende({ text: 'x'.repeat(100001) })],
    ['ohne Empfänger', () => sende({ to: [] })], ['recipients leer', () => sende({}, { an: [] })], ['id ist keine UUID', () => sende({ id: '17' })], ['sentAt ohne Zeitzone', () => sende({ sentAt: '2027-01-15T10:00:00' })],
    ['falsche Prüfsumme eines Anhangs', () => sende({ attachments: [datei('a.txt', 'a', { digest: '0'.repeat(64) })] })], ['Anhang ohne Inhalt', () => sende({ attachments: [datei('a.txt', 'a', { content: undefined })] })],
    ['Anhang mit Pfad im Namen', () => sende({ attachments: [datei('../a.txt')] })], ['21 Anhänge', () => sende({ attachments: Array.from({ length: 21 }, (_, n) => datei(`${n}.txt`)) })],
  ], 'invalid_data', { unterschrieben: true }));
  await b.pruefe('post.freiwillig', 'Post ohne thread und official oder mit unbrauchbarem thread wird angenommen', '06, Abschnitt 1, Felder', (p) => erwarteAlle(u, p, [
    ['ohne thread', () => sende({ thread: undefined })], ['ohne official', () => sende({ official: undefined })], ['thread ist keine UUID', () => sende({ thread: 'gespraech' })],
  ], null, { unterschrieben: true }));
  await b.pruefe('post.handelnder', 'Ein Handelnder aus einem anderen Staat ergibt invalid_data', '06, Abschnitt 1, Punkt 1; 07, Abschnitt 3', async (p) => {
    const mit = (actor) => sende({ from: { ...a.kurzform(a.amt), actor }, official: true });
    await erwarteAlle(u, p, [['Figur des Fremdstaats', () => mit(f.handelnder(f.person))], ['Figur des Empfängerstaats', () => mit({ id: dort.id, name: dort.name })]], 'invalid_data', { unterschrieben: true });
    await erwarteAlle(u, p, [['eigene Figur', () => mit(a.handelnder(a.person))], ['nur das Amt', () => mit({ name: 'Sekretariat' })]], null, { unterschrieben: true });
  });
  const zweiter = [...(u.teilnehmer ?? []), staatDort(u)].find((t) => t.id !== dort.id);
  if (zweiter) await b.pruefe('post.neue-empfaenger', 'Dieselbe Post mit weiteren Empfängern wird ihnen zugestellt, delivered nennt alle bekannten', '06, Abschnitt 1, Punkt 5', async (p) => {
    const rundschreiben = brief(a, a.person, [dort, { id: zweiter.id, name: zweiter.name, address: zweiter.address, kind: zweiter.kind }], { subject: 'Rundschreiben' });
    for (const [was, recipients] of [['an den ersten', [dort.id]], ['an beide', [dort.id, zweiter.id]]]) {
      const x = await u.sende(a, 'mail.send', { mail: rundschreiben, recipients });
      u.erwarte(p, x, null, { unterschrieben: true, was });
      p.gleich([...x.ergebnis.delivered].sort().join(), [...recipients].sort().join(), `${was}: delivered`);
    }
  });
  const doppelt = a.nachricht(u.ziel.id, 'mail.send', { mail: brief(a, a.person, [dort], { subject: 'Gleichzeitige Zustellung' }), recipients: [dort.id] });
  await b.pruefe('post.gleichzeitig', '20 gleichzeitige Zustellungen derselben Post ergeben genau eine Quittung', '04, Abschnitt 4', async (p) => {
    pruefeGleichzeitige(u, p, await Promise.all(Array.from({ length: 20 }, () => u.schickeJws(doppelt))), await u.schickeJws(doppelt));
    p.hinweis('Ob die Post nur einmal im Posteingang liegt, siehst du nur auf der geprüften Seite (Betreff „Gleichzeitige Zustellung“).');
  });
}
