// Nachweise zustellen und ihr Status (07, Abschnitte 5 und 6)
import { schreibDatum, schreibZeit, uuid } from '../werte.mjs';
import { zerlege } from '../jws.mjs';
import { erwarteAlle, fallFuer } from './hilfe.mjs';
import { empfaengerDort } from './post.mjs';

export async function pruefeNachweise(u) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  const f = u.staaten.get('fremd');
  const an = u.ziel.id;
  const fall = fallFuer(u);
  const gut = { unterschrieben: true };
  const { kind: _kind, ...inhaber } = empfaengerDort(u);
  const heute = schreibDatum(Date.now() / 1000);
  const stelleAus = (von, zusatz = {}) => von.stelleAus({ art: 'certificate', titel: 'Bescheinigung der Prüfung', aussteller: von.amt, inhaber, angaben: { zweck: 'Prüfung' }, von: heute, ...zusatz });
  const sende = (jws, von = a) => u.sende(von, 'credential.issue', { credential: jws });
  const nummer = (jws) => zerlege(jws).inhalt.id;
  b.gruppe('Nachweise');
  // Wo der Absender egal ist, schickt der Fremdstaat. Sonst käme der Prüfstaat an seine Grenze je Minute, und der Lauf würde warten.
  const jws = stelleAus(a);
  await b.pruefe('nachweis.zustellen', `Ein Nachweis für ${inhaber.name} wird angenommen, auch noch einmal`, '07, Abschnitt 5', (p) => erwarteAlle(u, p, [['zum ersten Mal', () => sende(jws)], ['noch einmal', () => sende(jws)]], null, gut));
  await b.pruefe('nachweis.nummer-doppelt', 'Dieselbe Nummer von einem anderen Aussteller ist ein eigener Nachweis: Beide gelten nebeneinander', '07, Abschnitt 5, Punkt 4', async (p) => {
    const anderer = stelleAus(f, { id: nummer(jws) });
    await erwarteAlle(u, p, [
      ['Nachweis des Fremdstaats', () => sende(anderer, f)], ['noch einmal', () => sende(anderer, f)], ['der erste noch einmal', () => sende(jws)],
      ['Nachweis des Fremdstaats mit anderem Inhalt', () => sende(stelleAus(f, { id: nummer(jws), titel: 'Andere Bescheinigung' }), f), 'conflict'],
    ], null, gut);
  });
  const inhalt = zerlege(jws).inhalt;
  await fall('nachweis.nummer-anders', 'Dieselbe Nummer desselben Ausstellers mit anderem Inhalt ergibt conflict', '07, Abschnitt 5, Punkt 4', 'conflict', () => sende(a.unterschreibe('credential', { ...inhalt, title: 'Andere Bescheinigung' })));
  // Ein weiteres Kopffeld ändert die Bytes und die Unterschrift, der Inhalt bleibt gleich.
  await b.pruefe('nachweis.neu-unterschrieben', 'Derselbe Inhalt mit neuer Unterschrift wird angenommen, auch mit anderer Reihenfolge der Schlüssel', '07, Abschnitt 5, Punkt 4', (p) => erwarteAlle(u, p, [
    ['neue Unterschrift', () => sende(a.unterschreibe('credential', inhalt, a.kid, { cty: 'json' }))], ['umgekehrte Reihenfolge', () => sende(a.unterschreibe('credential', Object.fromEntries(Object.entries(inhalt).reverse())))],
  ], null, gut));
  await b.pruefe('nachweis.ohne-angaben', 'Ein Nachweis ohne Angaben wird angenommen, auch noch einmal mit neuer Unterschrift', '07, Abschnitte 4 und 5, Punkt 4', (p) => {
    const leer = stelleAus(f, { angaben: {} });
    return erwarteAlle(u, p, [['claims ist {}', () => sende(leer, f)], ['neue Unterschrift', () => sende(f.unterschreibe('credential', zerlege(leer).inhalt, f.kid, { cty: 'json' }), f)]], null, gut);
  });
  await fall('nachweis.inhaber', 'Ein unbekannter Inhaber ergibt unknown_recipient', '07, Abschnitt 5, Punkt 3', 'unknown_recipient', () => sende(stelleAus(a, { inhaber: { id: `${an}.gibtesnicht234567`, name: 'Niemand' } })));
  await b.pruefe('nachweis.aussteller', 'Aussteller, Unterzeichner und Absender müssen derselbe Staat sein, sonst invalid_data', '07, Abschnitt 5, Punkt 1', (p) => erwarteAlle(u, p, [
    ['Nachweis eines anderen Staates', () => sende(stelleAus(f))], ['issuer.state ist ein anderer Staat', () => sende(stelleAus(a, { issuer: { state: f.id, id: f.amt.id, name: f.amt.name } }))],
    ['issuer.id gehört einem anderen Staat', () => sende(stelleAus(a, { issuer: { state: a.id, id: f.amt.id, name: f.amt.name } }))],
  ], 'invalid_data', gut));
  await b.pruefe('nachweis.amtlich', 'Einen Ausweis von einer Firma lehnt der Server mit invalid_data ab, eine Bescheinigung von ihr nimmt er an', '07, Abschnitte 4, Amtliche Arten, und 5, Punkt 1', (p) => {
    const firma = (art) => stelleAus(f, { art, issuer: { state: f.id, id: f.amt.id, name: 'Meldeamt GmbH', kind: 'company' } });
    return erwarteAlle(u, p, [...['identity', 'passport', 'citizenship', 'visa', 'accreditation'].map((art) => [art, () => sende(firma(art), f)]), ['certificate', () => sende(firma('certificate'), f), null]], 'invalid_data', gut);
  });
  await b.pruefe('nachweis.gross', 'Ein Nachweis bis 131072 Byte wird angenommen, ein größerer und eine Auskunft über 16384 Byte ergeben too_large', '07, Abschnitte 4 und 5, Punkt 1; 04, Abschnitt 8', (p) => {
    const auskunft = f.unterschreibe('status', { mulink: '1.0', credential: uuid(), issuer: f.id, status: 'valid', checkedAt: schreibZeit(Date.now() / 1000), pruefung: 'x'.repeat(13000) });
    const mit = (laenge) => () => sende(stelleAus(f, { angaben: { text: 'x'.repeat(laenge) } }), f);
    return erwarteAlle(u, p, [['Nachweis knapp darunter', mit(96000), null], ['Nachweis darüber', mit(99000)], ['Auskunft', () => u.sende(f, 'credential.status', { status: auskunft })]], 'too_large', gut);
  });
  await b.pruefe('nachweis.ungueltig', 'Ein unvollständiger Nachweis ergibt invalid_data', '07, Abschnitte 4 und 5, Punkt 1', (p) => erwarteAlle(u, p, [
    ['ohne claims', { claims: undefined }], ['claims ist eine Liste', { claims: [] }], ['ohne title', { title: undefined }], ['validFrom ist kein Tag', { validFrom: '2027-02-30' }], ['id ist keine UUID', { id: '12' }],
  ].map(([was, zusatz]) => {
    const { id, ...rest } = zusatz;
    return [was, () => sende(stelleAus(f, { ...rest, ...(id ? { id } : {}) }), f)];
  }), 'invalid_data', gut));
  await b.pruefe('nachweis.schluessel', 'Eine falsche Unterschrift ergibt invalid_signature, ein Schlüssel nach seinem Widerruf unknown_key', '07, Abschnitt 5, Punkt 2; 02, Abschnitt 5', async (p) => {
    await erwarteAlle(u, p, [['veränderter Inhalt', () => sende(`${stelleAus(a).slice(0, -86)}${'A'.repeat(86)}`)]], 'invalid_signature', gut);
    await erwarteAlle(u, p, [['nach dem Widerruf', () => sende(a.unterschreibe('credential', { ...inhalt, id: uuid() }, 'verloren'))]], 'unknown_key', gut);
  });

  b.gruppe('Status von Nachweisen');
  const auskunft = (von, status) => u.sende(a, 'credential.status', { status: status ?? von.statusauskunft(nummer(jws)) });
  await fall('nachweisstatus.bekannt', 'Der Status eines zugestellten Nachweises ergibt known: true', '07, Abschnitt 6', null, () => auskunft(a), { dann: (p, x) => p.gleich(x.ergebnis.known, true, 'known') });
  await fall('nachweisstatus.unbekannt', 'Der Status eines unbekannten Nachweises ergibt known: false und keinen Fehler', '07, Abschnitt 6, Punkt 3', null, () => auskunft(a, a.statusauskunft(uuid())), { dann: (p, x) => p.gleich(x.ergebnis.known, false, 'known') });
  await b.pruefe('nachweisstatus.fremder', 'Ein anderer Staat erfährt nicht, dass es den Nachweis gibt', '07, Abschnitte 5, Punkt 4, und 6, Punkt 3', async (p) => {
    // Eine Nummer, die der Fremdstaat nie vergeben hat
    const eigener = stelleAus(a);
    u.erwarte(p, await sende(eigener), null, { ...gut, was: 'Nachweis' });
    const inhaltHier = zerlege(a.statusauskunft(nummer(eigener))).inhalt;
    const x = await u.sende(f, 'credential.status', { status: f.unterschreibe('status', { ...inhaltHier, issuer: f.id, status: 'revoked' }) });
    u.erwarte(p, x, null, { ...gut, was: 'Auskunft des Fremdstaats' });
    p.gleich(x.ergebnis.known, false, 'known');
  });
  await fall('nachweisstatus.unterzeichner', 'Eine Auskunft, die ein anderer Staat unterschrieben hat, ergibt invalid_signature oder unknown_key', '07, Abschnitt 6, Punkt 1', ['invalid_signature', 'unknown_key'], () => auskunft(f));
  await fall('nachweisstatus.schluessel', 'Eine Auskunft mit einem widerrufenen Schlüssel ergibt unknown_key', '07, Abschnitt 6, Punkt 1; 02, Abschnitt 5', 'unknown_key', () => auskunft(a, a.unterschreibe('status', { ...zerlege(a.statusauskunft(nummer(jws))).inhalt, checkedAt: schreibZeit(Date.now() / 1000 - 1.5 * 86400) }, 'verloren')));
  await fall('nachweisstatus.aussteller', 'Nennt die Auskunft einen anderen Staat als issuer, ist die Antwort invalid_data', '07, Abschnitt 6, Punkt 2', 'invalid_data', () => auskunft(a, a.unterschreibe('status', { ...zerlege(a.statusauskunft(nummer(jws))).inhalt, issuer: f.id })));
  await b.pruefe('nachweisstatus.form', 'Eine Auskunft in falscher Form ergibt invalid_data', '07, Abschnitt 6, Punkt 2', (p) => {
    const auskunftHeute = zerlege(a.statusauskunft(nummer(jws))).inhalt;
    return erwarteAlle(u, p, [['unbekannter status', { status: 'verloren' }], ['credential ist keine UUID', { credential: '12' }]].map(([was, zusatz]) => [was, () => auskunft(a, a.unterschreibe('status', { ...auskunftHeute, ...zusatz }))]), 'invalid_data', gut);
  });
  await b.pruefe('nachweisstatus.grund', 'credential.status darf daneben einen Grund nennen, ein unbrauchbarer Grund hält die Auskunft nicht auf', '04, Abschnitt 9, credential.status; 07, Abschnitt 6; 01, Abschnitt 6, Nr. 8', async (p) => {
    const mit = (reason) => () => u.sende(f, 'credential.status', { status: f.statusauskunft(nummer(jws)), reason });
    // Ein Zeichen ist ein Codepunkt. Dieses hier belegt in UTF-16 zwei Einheiten und in UTF-8 vier Byte.
    await erwarteAlle(u, p, [
      ['kurzer Grund', mit('Falsche Angaben im Antrag')], ['1000 Zeichen', mit('🏛'.repeat(1000))], ['1001 Zeichen', mit('x'.repeat(1001))],
      ['Zahl statt Text', mit(5)], ['Objekt statt Text', mit({ text: 'Falsche Angaben' })],
    ], null, gut);
  });
  await b.pruefe('nachweisstatus.widerruf', 'Widerruf und eine spätere andere Auskunft werden ohne Fehler angenommen', '07, Abschnitt 6', async (p) => {
    const eigener = a.ausgestellt.get(nummer(jws));
    Object.assign(eigener, { status: 'revoked', geaendert: Math.floor(Date.now() / 1000) });
    await erwarteAlle(u, p, [['Widerruf', () => auskunft(a)]], null, gut);
    eigener.status = 'valid';
    await erwarteAlle(u, p, [['danach wieder valid', () => auskunft(a)]], null, gut);
    eigener.status = 'revoked';
    p.hinweis('Der Nachweis muss auf der geprüften Seite danach weiter widerrufen sein. Von außen ist das nicht zu sehen.');
  });
  if (u.liesStatus) {
    await b.pruefe('status.fremder-nachweis', 'Der Statusendpunkt gibt für fremde Nachweise unknown an', '07, Abschnitt 6, Tabelle', async (p) => {
      p.gleich((await u.liesStatus(nummer(jws))).status, 'unknown', 'status');
    });
  }
}
