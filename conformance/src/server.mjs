// Ablauf der Prüfung eines laufenden Servers
import { staatsadresse, istStaatsadresse } from './werte.mjs';
import { Umgebung, istOertlich } from './umgebung.mjs';
import { aufruffehler, sucheGenannte } from './genannte.mjs';
import { themaPasst } from './staat.mjs';
import { pruefeAnerkennungen, pruefeLeseendpunkte, pruefeProfilUndHost } from './pruefungen/oeffentlich.mjs';
import { pruefeUnbekannte, pruefeVerbinden, pruefeWiederholungen } from './pruefungen/verbinden.mjs';
import { pruefeKern } from './pruefungen/kern.mjs';
import { pruefePost } from './pruefungen/post.mjs';
import { pruefeAbgelehnteAbos, pruefeEreignisse, pruefeOhneAbo } from './pruefungen/ereignisse.mjs';
import { bereiteAnhaltenVor, bereiteUnbekanntenSchluesselVor, pruefeAnhalten, pruefeEigeneVorgangsart, pruefeUnbekanntenSchluessel, pruefeVisum } from './pruefungen/vorgaenge.mjs';
import { pruefeFolgen, pruefeProtokollnachbau } from './pruefungen/protokoll.mjs';
import { pruefeNachweise } from './pruefungen/nachweise.mjs';
import { pruefeSchnittstelle } from './pruefungen/schnittstelle.mjs';
import { pruefeWirtschaft, pruefeZahlungsverkehr } from './pruefungen/wirtschaft.mjs';
import { pruefeFrist, pruefeGegenseitig, pruefeHandlungen, pruefeZustellungen } from './pruefungen/gegenseite.mjs';
import { pruefeAlleAntworten, pruefeEnde, pruefeNeuenBesitzer, pruefeSchluesselwechsel } from './pruefungen/wechsel.mjs';

export const STUFEN = ['kern', 'post', 'ereignisse', 'vorgaenge', 'nachweise', 'wirtschaft', 'zahlung', 'alle'];

function liesOptionen(eingabe, optionen) {
  const adresse = staatsadresse(eingabe);
  if (adresse === null) throw aufruffehler(`${eingabe} ist keine Staatsadresse.`);
  const stufen = new Set(optionen.stufe.split(',').map((s) => s.trim()));
  for (const s of stufen) if (!STUFEN.includes(s)) throw aufruffehler(`Die Stufe ${s} gibt es nicht. Möglich sind ${STUFEN.join(', ')}.`);
  if (stufen.has('alle')) STUFEN.forEach((s) => stufen.add(s));
  const port = Number(optionen.port);
  if (!Number.isInteger(port) || port < 0 || port > 65535) throw aufruffehler(`${optionen.port} ist kein Port.`);
  if (optionen.adresse !== undefined && !istStaatsadresse(optionen.adresse)) throw aufruffehler(`${optionen.adresse} ist keine Adresse in Normalform. Beispiel: pruefung.example oder pruefung.example/test`);
  const lokal = optionen.lokal || istOertlich(adresse);
  if (optionen.schnittstelle !== undefined && !optionen.zugangsschluessel) throw aufruffehler('Zu --schnittstelle gehört der Zugangsschlüssel einer Anwendung in der Umgebungsvariablen PRUEF_ZUGANGSSCHLUESSEL.');
  if (optionen.schnittstelle !== undefined && !/^https?:$/.test(URL.parse(optionen.schnittstelle)?.protocol ?? '')) throw aufruffehler(`${optionen.schnittstelle} ist keine Adresse einer Schnittstelle. Sie beginnt mit https:// oder im örtlichen Test mit http://.`);
  if (!lokal && optionen.adresse === undefined) throw aufruffehler('Der geprüfte Server muss die Prüfstaaten über HTTPS erreichen. Nenne deren Adresse mit --adresse, siehe README.');
  return { adresse, stufen, port, lokal };
}

/** Prüfstaaten: der verbundene Partner, ein zweiter Staat und einige, die nie verbunden sind */
function stelleStaatenAuf(u) {
  const a = u.neuerStaat('pruefstaat', 'Prüfstaat', { adresse: u.eigeneAdresse, schluessel: ['haupt', 'alt', 'verloren'] });
  // Zwei Schlüssel sind schon seit gestern außer Dienst: einer ausgemustert, einer widerrufen. Auch der Eintrag in der Akte ist von gestern.
  a.akte = a.verlaengerteAkte((alle, zeit) => alle.map((k) => (k.kid === 'haupt' ? k : { ...k, status: k.kid === 'alt' ? 'retired' : 'revoked', until: zeit })), { zeit: Math.floor(Date.now() / 1000) - 86400 });
  const f = u.neuerStaat('fremd', 'Fremdstaat', { faehigkeiten: u.faehigkeiten({ wirtschaft: true }) });
  u.neuerStaat('dritter', 'Dritter Staat');
  u.neuerStaat('nirgends', 'Unerreichbarer Staat', { ort: 'nirgends', adresse: 'pruefstaat.invalid' });
  u.neuerStaat('umleitung', 'Umgeleiteter Staat', { ort: 'umleitung' });
  u.neuerStaat('unlesbar', 'Staat ohne Hostdokument', { ort: 'unlesbar' });
  u.neuerStaat('leer', 'Staat an einem leeren Ort', { ort: 'nirgends' });
  u.neuerStaat('untermieter', 'Staat am Ort anderer Staaten', { ort: 'andere' });
  u.neuerStaat('niemand', 'Staat an einem Ort ohne Staaten', { ort: 'keiner' });
  // Diese beiden kennt der geprüfte Server noch nicht. Er fragt sie später selbst an.
  u.neuerStaat('gast', 'Gaststaat', { faehigkeiten: u.faehigkeiten().filter((x) => x.id !== 'events') }).partner.clear();
  u.neuerStaat('stiller', 'Stiller Staat').partner.clear();
  // Der Fremdstaat erlaubt niemandem ein Abo auf Anerkennungen. So ist zu sehen, was trotz Ablehnung und ohne Abo ankommt.
  f.verweigert = (muster) => themaPasst(muster, 'diplomacy.recognition');
  // Die beiden Prüfstaaten kennen sich, damit sie gemeinsame Vorgänge nachrechnen können.
  u.verbindePruefstaaten(a, f);
}

/** @returns {Promise<object>} Angaben für den Kopf der JSON-Ausgabe */
export async function pruefeServer(bericht, spez, eingabe, optionen) {
  const { adresse, stufen, port, lokal } = liesOptionen(eingabe, optionen);
  const u = new Umgebung({ spez, bericht, adresse, lokal, port, eigeneAdresse: optionen.adresse, lauschen: optionen.lauschen, optionen });
  // Länger als die empfohlenen 30 Sekunden, damit auffällt, wer Retry-After übergeht. Die eigenen Tests kürzen das.
  u.nachfrist = optionen.nachfrist ?? 35;
  // So viele Sekunden nach dem Ende einer Frist darf nichts geschehen sein.
  u.beobachtung = optionen.beobachtung ?? 10;
  await u.starte();
  try {
    u.genannte = await sucheGenannte(u);
    bericht.zeile(`Geprüft wird ${u.schema}://${adresse}. Die Prüfstaaten nennen Adressen unter ${u.basis}.`);
    if (lokal) bericht.zeile('Örtlicher Modus: Beide Seiten verwenden http://, und interne Adressen sind erlaubt.');
    if (!(await pruefeProfilUndHost(u))) {
      bericht.lasseAus([['rest', 'Alle weiteren Prüfungen', '03 bis 07']], 'Ohne gültiges Profil geht es nicht weiter.');
      return { adresse, stufen: [...stufen] };
    }
    stelleStaatenAuf(u);
    await pruefeLeseendpunkte(u);
    await pruefeUnbekannte(u);
    if (await pruefeVerbinden(u)) await pruefeVerbundene(u, stufen, optionen);
    else bericht.lasseAus([['verbunden', 'Alle Prüfungen mit einem verbundenen Staat', '04 bis 07']], 'Die Verbindung kam nicht zustande.');
    await pruefeAnerkennungen(u);
    await pruefeAlleAntworten(u);
    return { adresse, staat: u.ziel.id, name: u.ziel.profil.name, stufen: [...stufen] };
  } finally {
    await u.beende();
  }
}

async function pruefeVerbundene(u, stufen, optionen) {
  const { bericht: b } = u;
  const kann = (id) => u.ziel.profil.capabilities.some((f) => f.id === id);
  const fehlt = (id, titel, regel) => b.lasseAus([[id, titel, regel]], `Der Staat nennt die Fähigkeit ${id} nicht.`);
  const frist = optionen.frist ?? (optionen.lang ? 15 * 60000 : 60000);
  // So früh, dass die Beobachtung am Ende des Laufs schon vorbei ist.
  if (stufen.has('vorgaenge')) await bereiteUnbekanntenSchluesselVor(u);
  await pruefeKern(u);
  if (stufen.has('post')) kann('mail') ? await pruefePost(u) : fehlt('mail', 'Post', '06, Abschnitt 1');
  if (stufen.has('ereignisse')) kann('events') ? await pruefeEreignisse(u) : fehlt('events', 'Ereignisse', '06, Abschnitte 3 bis 6');
  if (stufen.has('nachweise')) kann('credentials') ? await pruefeNachweise(u) : fehlt('credentials', 'Nachweise', '07, Abschnitte 4 bis 6');
  if (stufen.has('vorgaenge')) {
    await pruefeVisum(u);
    await pruefeEigeneVorgangsart(u);
    await pruefeProtokollnachbau(u);
    await bereiteAnhaltenVor(u);
  }
  if (stufen.has('nachweise') && kann('credentials')) await pruefeSchnittstelle(u);
  // zahlung ist ein Teil von wirtschaft und läuft deshalb nur allein.
  if (stufen.has('wirtschaft')) await pruefeWirtschaft(u);
  else if (stufen.has('zahlung')) await pruefeZahlungsverkehr(u);
  await pruefeHandlungen(u, stufen, frist);
  await pruefeSchluesselwechsel(u, stufen);
  await pruefeZustellungen(u, frist);
  if (stufen.has('vorgaenge')) await pruefeFolgen(u, frist);
  await pruefeWiederholungen(u, frist);
  b.gruppe('Was erst am Ende des Laufs zu sehen ist');
  await pruefeFrist(u);
  if (stufen.has('vorgaenge')) {
    await pruefeAnhalten(u, frist);
    await pruefeUnbekanntenSchluessel(u, frist);
  }
  await pruefeGegenseitig(u, frist);
  if (stufen.has('ereignisse') && kann('events')) {
    await pruefeAbgelehnteAbos(u, frist);
    await pruefeOhneAbo(u, frist);
  }
  await pruefeNeuenBesitzer(u);
  await pruefeEnde(u);
}
