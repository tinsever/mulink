// Posteingang gegenüber Unbekannten (04, Abschnitt 3, Teil A) und der Weg zur Verbindung (03, Abschnitt 4).
import { fingerabdruck, schreibZeit, uuid } from '../werte.mjs';
import { zerlege } from '../jws.mjs';
import { pruefeProfil } from '../auffinden.mjs';
import { erwarteAlle, fallFuer } from './hilfe.mjs';

const TAG = 86400;
const jetzt = () => Math.floor(Date.now() / 1000);

/** Ein JWS mit frei gewähltem Kopf, unterschrieben mit dem Schlüssel des Staates */
export function mitKopf(staat, kopf, inhalt) {
  return staat.unterschreibe('message', { mulink: '1.0', id: uuid(), type: 'mail.send', from: staat.id, time: schreibZeit(jetzt()), expires: schreibZeit(jetzt() + 30 * TAG), body: {}, ...inhalt }, staat.kid, kopf);
}

/** Ein Staat, den der geprüfte Server nicht kennt, schreibt. Alle Antworten sind einfache Fehler. */
export async function pruefeUnbekannte(u) {
  const { bericht: b } = u;
  const c = u.staaten.get('dritter');
  const an = u.ziel.id;
  const fall = fallFuer(u, { unterschrieben: false });
  const post = ({ an: ziel = an, typ = 'mail.send', ...o } = {}) => c.nachricht(ziel, typ, {}, o);
  const ohne = { unterschrieben: false };
  b.gruppe('Posteingang gegenüber Unbekannten');

  await b.pruefe('eingang.methode', 'Andere Methoden als POST werden am Posteingang abgelehnt, mit invalid_request oder vom Webserver davor', '04, Abschnitte 1 und 3, Nr. 1', (p) => erwarteAlle(u, p, [
    ['GET', () => u.poste(null, { methode: 'GET', koepfe: {} })], ['PUT mit einer Nachricht', () => u.poste(JSON.stringify({ message: post() }), { methode: 'PUT' })],
  ], 'invalid_request', ohne));
  await fall('eingang.zugross', 'Eine Anfrage über maxMessageBytes ergibt too_large', '04, Abschnitt 3, Nr. 2', 'too_large', () => u.poste(Buffer.alloc((u.ziel.profil.limits?.maxMessageBytes ?? 1048576) + 1, 0x20)));
  await b.pruefe('eingang.json', 'Ein Körper ohne JSON-Objekt mit message ergibt invalid_request', '04, Abschnitt 3, Nr. 4', (p) => erwarteAlle(u, p, [
    ['Text', () => u.poste('Das ist kein JSON.')], ['Leerer Körper', () => u.poste('')], ['Abgeschnittenes JSON', () => u.poste('{"message":"abc')], ['Liste', () => u.poste('[]')], ['Leeres Objekt', () => u.poste('{}')],
    ['Kein UTF-8', () => u.poste(Buffer.from([0x7b, 0x22, 0xff, 0xfe, 0x22, 0x7d]))],
  ], 'invalid_request', ohne));
  await b.pruefe('eingang.jws', 'Ein Wert, der kein JWS ist, ergibt invalid_request', '02, Abschnitt 3, Punkte 1 und 2; 01, Abschnitt 7', (p) => {
    const gut = post();
    const [k, i, s] = gut.split('.');
    const roh = (jws) => () => u.poste(JSON.stringify({ message: jws }));
    return erwarteAlle(u, p, [
      ['Zahl', roh(5)], ['Text', roh('abc')], ['Vier Teile', roh(`${gut}.x`)], ['Zeilenumbruch am Ende', roh(`${gut}\n`)], ['Auffüllzeichen', roh(`${k}.${i}.${s}==`)],
      // 64 Byte lassen im letzten Zeichen 4 Bit übrig. Sie müssen 0 sein.
      ['Überzählige Bits', roh(`${k}.${i}.${s.slice(0, -1)}${String.fromCharCode(s.charCodeAt(s.length - 1) + 1)}`)],
      ['Inhalt ist eine Liste', roh(`${k}.${Buffer.from('[]').toString('base64url')}.${s}`)],
    ], 'invalid_request', ohne);
  });
  await fall('eingang.typ', 'Ein JWS mit anderem typ ergibt invalid_request', '02, Abschnitt 3, Punkt 4', 'invalid_request', () => u.schickeJws(mitKopf(c, { typ: 'mulink-event+jws' }, { to: an })));
  await b.pruefe('eingang.verfahren', 'Andere Verfahren als EdDSA und der Kopf crit ergeben invalid_signature', '02, Abschnitte 2 und 3, Punkt 3', (p) => erwarteAlle(u, p, [
    ['alg none', () => u.schickeJws(mitKopf(c, { alg: 'none' }, { to: an }))], ['alg HS256', () => u.schickeJws(mitKopf(c, { alg: 'HS256' }, { to: an }))],
    ['alg fehlt', () => u.schickeJws(mitKopf(c, { alg: undefined }, { to: an }))], ['crit', () => u.schickeJws(mitKopf(c, { crit: ['b64'], b64: true }, { to: an }))],
    ['kid fehlt', () => u.schickeJws(mitKopf(c, { kid: undefined }, { to: an }))],
  ], 'invalid_signature', ohne));
  await b.pruefe('eingang.version', 'Eine unvereinbare Protokollversion ergibt unsupported', '01, Abschnitte 7 und 9; 04, Abschnitt 3, Nr. 6', (p) => erwarteAlle(u, p, ['2.0', '1', '1.0\n', '01.0'].map((v) => [JSON.stringify(v), () => u.schickeJws(post({ mulink: v }))]), 'unsupported', ohne));
  await b.pruefe('eingang.form', 'id, from oder type in falscher Form ergibt invalid_request', '04, Abschnitt 3, Nr. 7; 01, Abschnitt 7', (p) => erwarteAlle(u, p, [
    ['id ist keine UUID', () => u.schickeJws(post({ id: '4711' }))], ['id in Großbuchstaben', () => u.schickeJws(post({ id: uuid().toUpperCase() }))], ['id mit Zeilenumbruch', () => u.schickeJws(post({ id: `${uuid()}\n` }))],
    ['from', () => u.schickeJws(post({ from: 'mn_kurz' }))], ['type', () => u.schickeJws(post({ typ: 'Mail Senden' }))], ['type mit 101 Zeichen', () => u.schickeJws(post({ typ: `a${'b'.repeat(100)}` }))],
  ], 'invalid_request', ohne));
  await b.pruefe('eingang.koerper', 'Ist body kein Objekt, ist die Antwort invalid_request', '04, Abschnitt 3, Nr. 7', (p) => erwarteAlle(u, p, [
    ['body fehlt', undefined], ['Text', 'x'], ['Liste mit Inhalt', [1]], ['leere Liste', []],
  ].map(([was, body]) => [was, () => u.schickeJws(post({ body }))]), 'invalid_request', ohne));
  await fall('eingang.empfaenger', 'Eine Nachricht an einen anderen Staat ergibt unknown_recipient', '04, Abschnitt 3, Nr. 8', 'unknown_recipient', () => u.schickeJws(post({ an: u.staaten.get('fremd').id })));
  await b.pruefe('eingang.zukunft', 'time mehr als 600 Sekunden in der Zukunft ergibt invalid_request', '04, Abschnitt 3, Nr. 10', (p) => erwarteAlle(u, p, [
    ['15 Minuten', () => u.schickeJws(post({ zeit: jetzt() + 900 }))], ['11 Minuten mit Zeitzone', () => u.schickeJws(post({ time: new Date((jetzt() + 660 + 7200) * 1000).toISOString().replace(/\.\d+Z/, '+02:00') }))],
  ], 'invalid_request', ohne));
  await b.pruefe('eingang.zeitform', 'time oder expires ohne Zeitzone ergibt invalid_request', '04, Abschnitt 3, Nr. 7; 01, Abschnitt 5', (p) => erwarteAlle(u, p, [['time', jetzt()], ['expires', jetzt() + 30 * TAG]].map(([feld, zeit]) => [feld, () => u.schickeJws(post({ [feld]: schreibZeit(zeit).replace('Z', '') }))]), 'invalid_request', ohne));
  await b.pruefe('eingang.laufzeit', 'expires mehr als 60 Tage nach time ergibt invalid_request', '04, Abschnitte 1 und 3, Nr. 7', (p) => erwarteAlle(u, p, [
    ['61 Tage', () => u.schickeJws(post({ ablauf: jetzt() + 61 * TAG }))], ['vor 61 Tagen, noch einen Tag gültig', () => u.schickeJws(post({ zeit: jetzt() - 61 * TAG, ablauf: jetzt() + TAG }))],
  ], 'invalid_request', ohne));
  await fall('eingang.abgelaufen', 'Eine abgelaufene Nachricht ergibt expired', '04, Abschnitt 3, Nr. 11', 'expired', () => u.schickeJws(post({ zeit: jetzt() - 2 * TAG, ablauf: jetzt() - TAG })));
  await fall('eingang.unbekannt', 'Ein unbekannter Staat bekommt not_connected ohne Unterschrift', '04, Abschnitt 3, Nr. 12', 'not_connected', () => u.schickeJws(post()));
  await b.pruefe('eingang.reihenfolge', 'Bei mehreren Verstößen entscheidet der erste', '04, Abschnitt 3; 11, Abschnitt 3, Nr. 7', async (p) => {
    const faelle = [
      ['Version vor Empfänger', 'unsupported', post({ mulink: '2.0', an: c.id })], ['Form vor Empfänger', 'invalid_request', post({ id: 'x', an: c.id })], ['Zeitform vor Empfänger', 'invalid_request', post({ time: schreibZeit(jetzt()).slice(0, 10), an: c.id })], ['body vor Empfänger', 'invalid_request', post({ body: 'x', an: c.id })], ['Laufzeit vor Empfänger', 'invalid_request', post({ ablauf: jetzt() + 61 * TAG, an: c.id })], ['Empfänger vor Ablauf', 'unknown_recipient', post({ an: c.id, zeit: jetzt() - 2 * TAG, ablauf: jetzt() - TAG })],
      ['Laufzeit vor Ablauf', 'invalid_request', post({ zeit: jetzt() - 100 * TAG, ablauf: jetzt() - TAG })], ['Zukunft vor Ablauf', 'invalid_request', post({ zeit: jetzt() + 900, ablauf: jetzt() - TAG })], ['Ablauf vor Absender', 'expired', post({ ablauf: jetzt() - TAG })],
      ['Absender vor Unterschrift', 'not_connected', `${post().slice(0, -86)}${'A'.repeat(86)}`], ['Absender vor Nachrichtentyp', 'not_connected', post({ typ: 'gibt.es.nicht' })],
    ];
    await erwarteAlle(u, p, faelle.map(([was, code, jws]) => [was, () => u.schickeJws(jws), code]), undefined, ohne);
  });

  b.gruppe('Vorstellung und Schutz der Adresse');
  const vorstellung = (staat, typ, profil, adresse = staat.adresse) => u.sende(staat, typ, { address: adresse, profile: profil });
  await b.pruefe('vorstellung.nur-anfrage', 'Von einem unbekannten Staat ist nur link.request erlaubt', '04, Abschnitt 3, zu Punkt 12, Nr. 2', (p) => erwarteAlle(u, p, ['link.accept', 'state.updated'].map((typ) => [typ, () => vorstellung(c, typ, c.profil())]), 'not_connected', ohne));
  await fall('vorstellung.fremdes-profil', 'Das Profil eines anderen Staates ergibt invalid_signature', '04, Abschnitt 3, zu Punkt 12, Nr. 1', 'invalid_signature', () => vorstellung(c, 'link.request', u.staaten.get('fremd').profil()));
  await fall('vorstellung.falsche-akte', 'Eine Schlüsselakte, aus der die Kennung nicht folgt, ergibt invalid_signature', '02, Abschnitt 4, Prüfung, Punkt 2', 'invalid_signature', () => vorstellung(c, 'link.request', c.profil({ keyLog: u.staaten.get('fremd').akte })));
  await fall('vorstellung.fremde-adresse', 'Ein Staat kann sich nicht mit der Adresse eines anderen vorstellen', '03, Abschnitt 5; 04, Abschnitt 3, zu Punkt 12, Nr. 3', 'invalid_signature', () => vorstellung(c, 'link.request', c.profil({ address: u.staaten.get('pruefstaat').adresse }), u.staaten.get('pruefstaat').adresse));
  /** Je ein Staat, der sich vorstellt. Was unter seiner Adresse liegt, steht in `stelleStaatenAuf`. */
  const anOrten = (liste) => liste.map(([was, kurz]) => [was, () => vorstellung(u.staaten.get(kurz), 'link.request', u.staaten.get(kurz).profil())]);
  await b.pruefe('vorstellung.unerreichbar', 'Eine nicht erreichbare Adresse ergibt unavailable', '04, Abschnitt 3, zu Punkt 12, Nr. 3', (p) => erwarteAlle(u, p, anOrten([['Name ohne Server', 'nirgends']]), 'unavailable', ohne));
  await b.pruefe('vorstellung.ohne-hostdokument', 'Liegt an der Adresse kein lesbares Hostdokument, ist die Antwort unavailable', '04, Abschnitt 3, zu Punkt 12, Nr. 3', (p) => erwarteAlle(u, p, anOrten([['Status 404', 'leer'], ['Status 200 mit einer Webseite', 'unlesbar']]), 'unavailable', ohne));
  await b.pruefe('vorstellung.ohne-staat', 'Führt das Hostdokument unter der Adresse keinen Staat, ist die Antwort unavailable', '04, Abschnitt 3, zu Punkt 12, Nr. 3; 03, Abschnitt 3, Schritt 2', (p) => erwarteAlle(u, p, anOrten([['zwei Staaten mit anderen Adressen', 'untermieter'], ['leere Liste', 'niemand']]), 'unavailable', ohne));
  await b.pruefe('vorstellung.umleitungen', 'Beim Abruf der Adresse folgt der Server höchstens 3 Umleitungen, danach gilt sie als nicht erreichbar', '03, Abschnitt 7, Umleitungen; 04, Abschnitt 3, zu Punkt 12, Nr. 3', async (p) => {
    const d = u.staaten.get('umleitung');
    const x = await vorstellung(d, 'link.request', d.profil());
    p.wahr(!u.gegenstelle.anfragen.some((q) => q.pfad.endsWith('/ziel')), 'Der Server folgte 6 Umleitungen.');
    u.erwarte(p, x, 'unavailable', ohne);
  });
  await b.pruefe('vorstellung.ohne-profil', 'Fehlt das Profil, ist die Antwort invalid_request, noch bevor der Absender zählt', '04, Abschnitt 3, zu Punkt 12', (p) => erwarteAlle(u, p, ['link.request', 'state.updated'].map((typ) => [typ, () => u.sende(c, typ, { address: c.adresse })]), 'invalid_request', ohne));
  await fall('vorstellung.folgenlos', 'Abgelehnte Vorstellungen machen einen Staat nicht bekannt', '04, Abschnitt 3', 'not_connected', () => u.schickeJws(post()));
}

/** Ein Nachrichtentyp, den der Staat laut Profil kennt. Einen anderen dürfte er schon vorher mit unsupported ablehnen. */
function bekannterTyp(u) {
  const ids = u.ziel.profil.capabilities.map((f) => f.id);
  const allgemein = { mail: 'mail.send', events: 'event.subscribe', credentials: 'credential.issue' };
  const id = ids.find((x) => allgemein[x]);
  return id ? allgemein[id] : ids.length > 0 ? 'case.list' : null;
}

/** Anfrage, Annahme und die erste Zustellung, die absichtlich scheitert */
export async function pruefeVerbinden(u) {
  const { bericht: b, optionen } = u;
  const [a, f] = ['pruefstaat', 'fremd'].map((k) => u.staaten.get(k));
  const an = u.ziel.id;
  const fall = fallFuer(u);
  b.gruppe('Verbinden');
  // Überholt eine andere Nachricht link.accept, meldet das zustellung.link-zuerst. Die Prüfstaaten nehmen sie trotzdem an.
  for (const staat of [a, f]) staat.partner.get(an).stand = 'connected';
  // Diese Zustellungen scheitern beim ersten Mal mit Absicht. Der Server muss sie wiederholen. Solange link.accept
  // fehlt, darf der Fremdstaat nichts anderes bekommen. Der erste Prüfstaat bekommt es deshalb sofort.
  u.lasseScheitern(f, 'link.accept', 'abgebrochene Verbindung', 'abbrechen');
  u.lasseScheitern(a, 'case.entry', 'Status 500', voruebergehend());

  const anfrage = (staat, note) => staat.nachricht(an, 'link.request', { address: staat.adresse, profile: staat.profil(), ...(note ? { note } : {}) });
  const erste = anfrage(a, 'Automatische Prüfung der Umsetzung.');
  const antwort = await fall('verbinden.anfrage', 'link.request wird mit unterschriebener Quittung angenommen, das Ergebnis ist pending oder connected', '03, Abschnitt 4; 04, Abschnitt 9', null, () => u.schickeJws(erste), {
    dann: (p, x) => p.wahr(['pending', 'connected'].includes(x.ergebnis.link), `link ist ${x.ergebnis.link}.`),
  });
  await b.pruefe('verbinden.selbst-abgerufen', 'Der Server ruft das Profil an der genannten Adresse selbst ab', '03, Abschnitte 4 und 5', (p) => {
    // Ein Zwischenspeicher ist erlaubt. Deshalb zählen auch Abrufe von früher in diesem Lauf.
    p.wahr(u.gegenstelle.anfragen.some((x) => x.methode === 'GET' && x.pfad === `${u.pfadvorsatz}/.well-known/mulink.json`), 'Der Server hat das Hostdokument des Prüfstaats nie abgerufen.');
  });
  if (!antwort) return false;
  const sofort = antwort.ergebnis.link === 'connected';
  u.ohneRueckfrage = sofort;
  await fall('verbinden.wiederholt', 'Dieselbe Anfrage noch einmal ergibt dieselbe Quittung, Byte für Byte', '04, Abschnitt 4', null, () => u.schickeJws(erste), { dann: (p, x) => p.wahr(x.quittungJws === antwort.quittungJws, 'Die zweite Quittung hat andere Bytes.') });
  await fall('verbinden.zweiter-kandidat', 'Der Fremdstaat wird gefunden, obwohl sein Hostdokument erst am zweiten vorgesehenen Ort liegt', '03, Abschnitt 3, Schritte 1 und 2', null, () => u.schickeJws(anfrage(f, 'Zweiter Prüfstaat.')));
  if (sofort) b.lasseAus([['verbinden.unverbunden', 'Nachrichten vor der Annahme', '04, Abschnitt 3, Nr. 17']], 'Der Server nimmt Anfragen ohne Rückfrage an.');
  else {
    await b.pruefe('verbinden.unverbunden', 'Vor der Annahme ergeben Nachrichten not_connected, jetzt mit Unterschrift', '04, Abschnitt 3, Nr. 17 und Teil B', async (p) => {
      const typ = bekannterTyp(u);
      if (!typ) p.auslassen('Der Staat nennt keine Fähigkeit, für die eine Verbindung nötig ist.');
      u.erwarte(p, await u.sende(a, typ, {}), 'not_connected', { unterschrieben: true });
    });
    await fall('verbinden.typ-zuerst', 'Ein unbekannter Nachrichtentyp ergibt auch vor der Annahme unsupported', '04, Abschnitt 3, Nr. 16 vor 17', 'unsupported', () => u.sende(a, 'gibt.es.nicht', {}));
    await fall('verbinden.unterschrift', 'Eine falsche Unterschrift eines bekannten Staates ergibt invalid_signature ohne Unterschrift', '04, Abschnitt 3, Nr. 13', 'invalid_signature', () => u.schickeJws(`${a.nachricht(an, 'event.subscribe', { topics: ['news.*'] }).slice(0, -86)}${'A'.repeat(86)}`), { unterschrieben: false });
    await fall('verbinden.annahme-ohne-anfrage', 'link.accept ohne eigene Anfrage ergibt invalid_transition', '03, Abschnitt 4, Tabelle', 'invalid_transition', () => u.sende(a, 'link.accept', { address: a.adresse, profile: a.profil() }));
  }

  const befehl = optionen['annahme-befehl'];
  const frist = Number(optionen.wartezeit ?? (befehl ? 60 : 300)) * 1000;
  const nachricht = await b.pruefe('verbinden.annahme', 'Nach der Zustimmung des Betreibers kommt link.accept an', '03, Abschnitt 4, Ablauf', async (p) => {
    if (!sofort && befehl) {
      for (const staat of [a, f]) {
        const r = await u.fuehreAus(befehl, { PRUEF_ZIEL: u.ziel.profil.address, PRUEF_ADRESSE: staat.adresse, PRUEF_KENNUNG: staat.id, PRUEF_NAME: staat.name, PRUEF_FINGERABDRUCK: fingerabdruck(staat.id) });
        p.wahr(r.status === 0, `Der Befehl für die Annahme endete mit ${r.status}: ${r.ausgabe.slice(-300)}`);
      }
    } else if (!sofort) {
      b.zeile();
      b.zeile(`  Bitte nimm jetzt in ${u.ziel.profil.name} diese beiden Anfragen an:`);
      for (const staat of [a, f]) b.zeile(`    ${staat.name}, Adresse ${staat.adresse}, Fingerabdruck ${fingerabdruck(staat.id)}`);
      b.zeile(`  Das Programm wartet höchstens ${frist / 1000} Sekunden.`);
      b.zeile();
    }
    const ende = Date.now() + frist;
    const eingang = [];
    for (const staat of [a, f]) {
      eingang.push(await u.warteAufNachricht(staat, 'link.accept', Math.max(0, ende - Date.now())));
      p.wahr(eingang.at(-1) !== null, `Von ${staat.name} kam in ${frist / 1000} Sekunden kein link.accept an.`);
    }
    return eingang[0];
  });
  if (!nachricht) return false;
  u.verbundene.add(a.id).add(f.id);
  await b.pruefe('verbinden.accept', 'link.accept: Umschlag, eigenes gültiges Profil und Zustellung an den Endpunkt mit allen Parametern', '04, Abschnitte 1 und 9; 03, Abschnitt 2, Endpunkte', (p) => {
    p.leer(nachricht.maengel, 'Mängel der Nachricht');
    const { profil } = pruefeProfil(nachricht.nachricht.body.profile, { schemata: u.spez.schemata, vorbereiten: u.vorbereiten });
    p.gleich(profil.id, an, 'Kennung im Profil');
    p.gleich(nachricht.nachricht.from, an, 'from');
    p.gleich(zerlege(nachricht.jws).staat, an, 'Unterzeichner');
  });
  return true;
}

/**
 * Lässt die erste link.request an zwei neue Prüfstaaten scheitern, die danach schweigen. Nur so ist die Wartezeit
 * prüfbar: Meldet sich ein Partner selbst, KANN der Absender sofort neu zustellen (04, Abschnitt 5).
 */
export function bereiteWartezeitenVor(u) {
  const { nachfrist } = u;
  u.lasseScheitern(u.staaten.get('gast'), 'link.request', `Status 500 mit Retry-After: ${nachfrist}`, voruebergehend(nachfrist), { frueh: nachfrist, still: true });
  u.lasseScheitern(u.staaten.get('stiller'), 'link.request', 'abgebrochene Verbindung', 'abbrechen', { still: true });
}

const voruebergehend = (retryAfter) => ({
  status: 500, koepfe: retryAfter === undefined ? {} : { 'Retry-After': String(retryAfter) },
  koerper: { error: { code: 'internal', message: 'Absichtlicher Fehler des Prüfprogramms.', temporary: true } },
});

/** Wartet am Ende auf die Wiederholungen der gescheiterten Zustellungen (04, Abschnitt 5). */
export async function pruefeWiederholungen(u, frist) {
  const { bericht: b } = u;
  b.gruppe('Wiederholung nach verlorener Antwort');
  for (const { staat, typ, art, erste, frueh, still } of u.wiederholungen) {
    if (!erste) continue;
    const id = `zustellung.${staat.kurz}`;
    const zweite = await u.warteAufNachricht(staat, typ, Math.max(0, erste.zeit + frist - Date.now()), (e) => e !== erste && e.nachricht.id === erste.nachricht.id);
    // Eine Sekunde Spielraum, weil viele Umsetzungen mit ganzen Sekunden rechnen.
    const abstand = zweite ? (zweite.zeit - erste.zeit) / 1000 : null;
    const gerundet = Math.round(abstand);
    await b.pruefe(`${id}.bytes`, `${typ}, ${art}: Dieselbe Nachricht kommt mit denselben Bytes noch einmal`, '04, Abschnitt 5, Nr. 5', (p) => {
      if (!zweite) {
        const neu = u.eingang.find((e) => e.staat === staat && e !== erste && e.nachricht?.type === typ);
        p.wahr(!neu, 'Statt derselben Nachricht kam eine neue mit anderer Kennung.');
        p.auslassen(`In ${frist / 1000} Sekunden kam keine Wiederholung. Die Wartezeiten sind nur empfohlen. Mit --lang wartet das Programm länger.`);
      }
      p.wahr(zweite.jws === erste.jws, 'Die Bytes sind andere.');
      p.hinweis(`Die Wiederholung kam nach ${gerundet} Sekunden.`);
    });
    if (!still || !zweite) continue;
    if (frueh > 0) await b.pruefe(`${id}.retry-after`, `${typ}, ${art}: Der Server wartet mindestens so lange, wie Retry-After verlangt`, '04, Abschnitt 5, Wartezeiten', (p) => p.wahr(abstand >= frueh - 1, `Die Wiederholung kam schon nach ${gerundet} Sekunden.`));
    else await b.pruefe(`${id}.abstand`, `${typ}, ${art}: Die erste Wiederholung kommt nach etwa 30 Sekunden`, '04, Abschnitt 5, Wartezeiten', (p) => p.wahr(abstand >= 25, `Sie kam schon nach ${gerundet} Sekunden.`), { soll: true });
  }
  await b.pruefe('zustellung.link-zuerst', 'Bis link.* zugestellt ist, kommt keine andere Nachricht an denselben Staat', '03, Abschnitt 4, Ablauf', (p) => {
    const falsch = [];
    let gesehen = 0;
    for (const kurz of ['pruefstaat', 'fremd', 'gast', 'stiller']) {
      const liste = u.eingang.filter((e) => e.staat.kurz === kurz && e.nachricht);
      const istLink = (e) => e.nachricht.type.startsWith('link.');
      const zugestellt = liste.findIndex((e) => istLink(e) && !e.ersatz);
      gesehen += liste.filter((e) => !istLink(e)).length;
      for (const e of (zugestellt < 0 ? liste : liste.slice(0, zugestellt)).filter((x) => !istLink(x))) falsch.push(`${e.nachricht.type} an ${e.staat.name}.`);
    }
    p.leer([...new Set(falsch)], 'Zu früh kam');
    if (gesehen === 0) p.auslassen('Der Server schickte nur link.*. Daran ist die Reihenfolge nicht zu sehen.');
  });
  if (!u.wiederholungen.some((w) => w.still)) b.lasseAus([['zustellung.wartezeiten', 'Wartezeiten nach einem Fehler', '04, Abschnitt 5, Wartezeiten']], 'Dafür muss die geprüfte Seite neue Prüfstaaten anfragen. Mit --handlungs-befehl geht das automatisch.');
}
