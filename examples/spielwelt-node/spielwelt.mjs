#!/usr/bin/env node
// Bedienung einer Spielwelt über die Kommandozeile. Hilfe: node spielwelt.mjs hilfe
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';
import { belegPruefen } from './lib/beleg.mjs';
import { Fehler } from './lib/fehler.mjs';
import { betreiben } from './lib/server.mjs';
import { Staat } from './lib/staat.mjs';
import { ausJson, feld, fingerabdruck, istBehoerde, sha256, staatsadresse, zeittext } from './lib/werte.mjs';

const HILFE = `Aufruf: node spielwelt.mjs <Befehl> [Angaben] [--daten <Ordner>]

Einrichten
  anlegen --name <Name> --adresse <Adresse> [--beschreibung <Text>] [--port 8170] [--test] [--automatisch]
                                           --test erlaubt http:// auf dem eigenen Rechner,
                                           --automatisch nimmt Verbindungsanfragen ohne Rückfrage an
  starten                                  Server und Versand, bis Strg+C
  info                                     Kennung, Fingerabdruck, Fähigkeiten
  teilnehmer [anlegen <Kurzname> <Name> [Art]]
  amt <Person> <Stelle> <Titel>            Person darf für die Stelle handeln
  meldungen [erledigt <Nummer>]

Verbindungen
  verbinden <Adresse> [Notiz]
  partner [annehmen|ablehnen|trennen|sperren|entsperren <Adresse oder Kennung> [Notiz]]

Post und Ereignisse
  post                                     Posteingang
  post senden --von <Kurzname> --an <Adresse> [--an …] --betreff <Text> --text <Text> [--durch <Person>] [--anhang <Datei>] [--antwort <Kennung>]
  post beleg <Kennung> <Datei>
  ereignisse
  ereignis --thema <Thema> --titel <Text> [--kurz <Text>] [--text <Text>] [--sichtbar public|partners|selected] [--an <Kennung>] [--ersetzt <Kennung>] [--json <Daten>]
  abonnieren <Partner> <Muster> …          abbestellen <Partner> <Muster> …

Vorgänge
  vorgang arten                            Alle Vorgangsarten
  vorgang                                  Alle Vorgänge
  vorgang zeigen <Kennung>
  vorgang eroeffnen <Art> --als <Kurzname> --rolle <Rolle>=<Adresse> [--feld <Name>=<Wert>] [--json <Daten>] [--durch <Person>] [--titel <Text>] [--related <Kennung>] [--definition <Datei>]
  vorgang aktion <Kennung> <Aktion> [--als <Kurzname>] [--durch <Person>] [--feld <Name>=<Wert>] [--json <Daten>]
  vorgang nachrechnen <Kennung>            Rechnung prüfen, bevor du zahlst
  vorgang zurueckziehen <Kennung>          Unbestätigten Schritt zurückziehen
  vorgang fortsetzen <Kennung>             Angehaltenen Vorgang nach der Klärung fortsetzen
  vorgang beleg <Kennung> <Datei>
  beleg <Datei>                            Beweisdatei prüfen, auch ohne Netz

Nachweise
  nachweis [--inhaber <Kurzname>]          Eigene und ausgestellte Nachweise. Mit --inhaber die eines Teilnehmers, samt Grund für einen Widerruf
  nachweis ausstellen --als <Stelle> --inhaber <Adresse> --art <Art> --titel <Text> [--von <Datum>] [--bis <Datum>] [--json <Angaben>]
  nachweis widerrufen <Nummer> [--grund <Text>]
  nachweis pruefen <Prüfcode oder Datei>

Betrieb
  schluessel wechseln | widerrufen [--fruehere] | sichern <Datei>
  zustand active|closing|closed|moved [--nachfolger <Adresse>]
  umziehen <neue Adresse>                  Auf dem neuen Server ausführen
  ruecksicherung                           Nach dem Einspielen einer Sicherung
  abgleichen                               Vorgänge mit allen Partnern vergleichen

Werte bei --feld: Text, Zahl, ja oder nein. Dateien mit @<Pfad>. Geld als "12.50 NVK <Staatskennung>".
Alles andere als JSON über --json.`;

// ---- Angaben lesen ----

const MEHRFACH = ['an', 'feld', 'rolle', 'anhang'];
const SCHALTER = ['fruehere', 'test', 'automatisch'];

function angabenLesen(argumente) {
  const worte = [];
  const wahl = { an: [], feld: [], rolle: [], anhang: [] };
  for (let i = 0; i < argumente.length; i++) {
    if (!argumente[i].startsWith('--')) { worte.push(argumente[i]); continue; }
    const name = argumente[i].slice(2);
    if (SCHALTER.includes(name)) wahl[name] = true;
    else if (++i >= argumente.length) throw new Error(`Zu --${name} fehlt der Wert.`);
    else if (MEHRFACH.includes(name)) wahl[name].push(argumente[i]);
    else wahl[name] = argumente[i];
  }
  return { worte, wahl };
}

const paar = (text) => [text.slice(0, text.indexOf('=')), text.slice(text.indexOf('=') + 1)];

function datei(pfad) {
  const inhalt = readFileSync(pfad);
  const typen = { txt: 'text/plain', pdf: 'application/pdf', png: 'image/png', jpg: 'image/jpeg', json: 'application/json' };
  return { name: basename(pfad), mediaType: typen[pfad.split('.').pop()] ?? 'application/octet-stream', size: inhalt.length, digest: sha256(inhalt), content: inhalt.toString('base64') };
}

function wertLesen(f, text) {
  if (!f) throw new Error('Dieses Feld gibt es bei der Aktion nicht.');
  if (f.type === 'integer') return Number(text);
  if (f.type === 'boolean') return ['ja', 'true', '1'].includes(text);
  if (f.type === 'files') return [datei(text.replace(/^@/, ''))];
  if (f.type === 'money') { const [amount, currency, issuer] = text.split(' '); return { amount, currency, issuer }; }
  if (f.type === 'entity' || f.type === 'list') return JSON.parse(text);
  return text;
}

function datenLesen(aktion, wahl) {
  const daten = wahl.json ? JSON.parse(wahl.json) : {};
  for (const [name, text] of wahl.feld.map(paar)) {
    const wert = wertLesen(aktion?.fields?.find((f) => f.name === name), text);
    daten[name] = Array.isArray(daten[name]) && Array.isArray(wert) ? [...daten[name], ...wert] : wert;
  }
  return daten;
}

// ---- Befehle ----

const { worte: [befehl = 'hilfe', ...worte], wahl } = angabenLesen(process.argv.slice(2));
const ordner = wahl.daten ?? process.env.SPIELWELT_DATEN ?? './daten';
const zeige = (...zeilen) => console.log(zeilen.join('\n'));

function partnerFinden(staat, wer) {
  const adresse = staatsadresse(wer ?? '');
  const treffer = staat.partnerliste().find((p) => p.id === wer || p.profil.address === adresse);
  if (!treffer) throw new Error(`Der Staat ${wer} ist hier nicht bekannt.`);
  return treffer;
}

const BEFEHLE = {
  info(staat) {
    zeige(`${staat.name} (${staat.adresse}), Status ${staat.status}`, `Kennung:       ${staat.id}`, `Fingerabdruck: ${fingerabdruck(staat.id)}`, `Vorgangsarten: ${staat.angeboten.join(', ')}`);
  },

  async starten(staat) {
    const beenden = await betreiben(staat);
    zeige(`${staat.name} läuft unter ${staat.basis}/ (Prozess ${process.pid}). Beenden mit Strg+C.`);
    await new Promise((ende) => { process.once('SIGINT', ende); process.once('SIGTERM', ende); });
    await beenden();
  },

  teilnehmer(staat, [was, lokal, name, art]) {
    if (was === 'anlegen') zeige(staat.teilnehmerAnlegen(lokal, name, art));
    else for (const t of staat.speicher.alle('SELECT * FROM teilnehmer ORDER BY lokal')) zeige(`${t.lokal.padEnd(24)} ${t.art.padEnd(12)} ${t.name}  ${t.id}`);
  },

  amt(staat, [person, stelle, titel]) {
    staat.amtVergeben(person, stelle, titel);
  },

  meldungen(staat, [was, nummer]) {
    if (was === 'erledigt') staat.speicher.tun('UPDATE meldungen SET erledigt = 1 WHERE nr = ?', Number(nummer));
    for (const m of staat.speicher.alle('SELECT * FROM meldungen WHERE erledigt = 0 ORDER BY nr DESC LIMIT 50')) zeige(`${m.nr}  ${zeittext(m.zeit)}  ${m.warnung ? 'WARNUNG: ' : ''}${m.text}`);
  },

  async verbinden(staat, [adresse, notiz]) {
    const p = await staat.verbinden(adresse, notiz);
    zeige(`${p.profil.name} (${p.profil.address})`, `Kennung:       ${p.id}`, `Fingerabdruck: ${fingerabdruck(p.id)}`, `Stand:         ${p.stand}`);
  },

  partner(staat, [was, wer, notiz]) {
    if (was) {
      const { id } = partnerFinden(staat, wer);
      if (was === 'sperren' || was === 'entsperren') staat.sperren(id, was === 'sperren');
      else if (['annehmen', 'ablehnen', 'trennen'].includes(was)) staat[was](id, notiz);
      else throw new Error('Das geht nicht. Siehe: node spielwelt.mjs hilfe');
    }
    for (const p of staat.partnerliste()) zeige(`${p.stand.padEnd(10)} ${p.profil.address.padEnd(28)} ${p.profil.name}  ${p.id}`);
  },

  async post(staat, [was, id, ziel]) {
    if (was === 'senden') {
      zeige(await staat.post.senden({ von: wahl.von, durch: wahl.durch, an: wahl.an, betreff: wahl.betreff, text: wahl.text, antwortAuf: wahl.antwort, anhaenge: wahl.anhang.map(datei) }));
    } else if (was === 'beleg') writeFileSync(ziel, JSON.stringify(staat.vorgaenge.postbeleg(id), null, 2));
    else for (const p of staat.post.liste(wahl.von)) zeige(`${p.id}  ${p.sentAt}  ${p.official ? '[amtlich] ' : ''}${staat.anzeige(p.from)}`, `  ${p.subject}`, '  ' + p.text.replaceAll('\n', '\n  '));
  },

  ereignisse(staat) {
    for (const e of staat.ereignisse.liste()) zeige(`${e.inhalt.time}  ${e.thema.padEnd(24)} ${e.zurueckgezogen ? '[zurückgezogen] ' : ''}${e.inhalt.title}  (${staat.anzeige(e.inhalt.source)})  ${e.id}`);
  },

  ereignis(staat) {
    zeige(staat.ereignisse.veroeffentlichen({ von: wahl.von, durch: wahl.durch, thema: wahl.thema, titel: wahl.titel, kurz: wahl.kurz, text: wahl.text,
      sichtbar: wahl.sichtbar, ersetzt: wahl.ersetzt, an: wahl.an.map((a) => partnerFinden(staat, a).id), daten: wahl.json ? JSON.parse(wahl.json) : {} }));
  },

  abonnieren: (staat, [wer, ...muster]) => staat.ereignisse.abonnieren(partnerFinden(staat, wer).id, muster),
  abbestellen: (staat, [wer, ...muster]) => staat.ereignisse.abbestellen(partnerFinden(staat, wer).id, muster),

  async vorgang(staat, [was, id, drittes]) {
    const { vorgaenge } = staat;
    if (was === 'arten') {
      for (const art of Object.values(staat.arten)) zeige(`${art.type.padEnd(26)} ${art.title}: ${Object.entries(art.roles).map(([r, { title }]) => `${r} (${title})`).join(', ')}${staat.angeboten.includes(art.type) ? '' : ' [nicht angeboten]'}`);
    } else if (was === 'eroeffnen') {
      const definition = wahl.definition && ausJson(readFileSync(wahl.definition));
      const art = definition ?? feld(staat.arten, id);
      const beteiligte = {};
      for (const [rolle, wer] of wahl.rolle.map(paar)) (beteiligte[rolle] ??= []).push(wer);
      zeige(await vorgaenge.eroeffnen(id, { als: wahl.als, durch: wahl.durch, beteiligte, daten: datenLesen(art?.actions.open, wahl), titel: wahl.titel, related: wahl.related, definition }));
    } else if (was === 'aktion') {
      const v = vorgaenge.vorgang(id);
      vorgaenge.handeln(id, drittes, { als: wahl.als, durch: wahl.durch, daten: datenLesen(feld(v?.art.actions, drittes), wahl) });
    } else if (was === 'nachrechnen') {
      if (vorgaenge.vorgang(id)?.art.type !== 'trade.invoice') throw new Error('Diese Rechnung gibt es hier nicht.');
      const maengel = vorgaenge.rechnungPruefen(id);
      zeige(...(maengel.length ? maengel.map((m) => 'Mangel: ' + m) : ['Die Rechnung stimmt.']));
    } else if (was === 'zurueckziehen') vorgaenge.zurueckziehen(id);
    else if (was === 'fortsetzen') vorgaenge.fortsetzen(id);
    else if (was === 'beleg') writeFileSync(drittes, JSON.stringify(vorgaenge.beleg(id), null, 2));
    else if (was === 'zeigen') vorgangZeigen(staat, vorgaenge.vorgang(id));
    else for (const v of vorgaenge.liste()) zeige(`${v.id}  ${vorgaenge.zustand(v).padEnd(14)} ${v.titel}${v.angehalten ? '  [ANGEHALTEN]' : ''}${v.offen ? '  [unbestätigter Schritt]' : ''}`);
  },

  async nachweis(staat, [was, id]) {
    const { nachweise } = staat;
    if (was === 'ausstellen') zeige(await nachweise.ausstellen({ als: wahl.als, inhaber: wahl.inhaber, art: wahl.art, titel: wahl.titel, von: wahl.von, bis: wahl.bis, angaben: wahl.json ? JSON.parse(wahl.json) : {} }));
    else if (was === 'widerrufen') staat.speicher.zusammen(() => nachweise.statusSetzen(staat.id, id, 'revoked', wahl.grund));
    else if (was === 'pruefen') zeige(JSON.stringify(await nachweise.pruefen(existsSync(id) ? readFileSync(id, 'utf8') : id), null, 2));
    else for (const n of nachweise.liste(wahl.inhaber)) zeige(`${n.id}  ${(n.echt ? n.status : 'ungeprüft').padEnd(10)} ${n.title} für ${staat.anzeige(n.subject)}, ausgestellt von ${n.issuer.name}${n.issuer.kind && !istBehoerde(n.issuer.kind) ? ' (keine Behörde)' : ''}`, ...(n.grund ? [`  Grund: ${n.grund}`] : []));
  },

  schluessel(staat, [was, ziel]) {
    if (was === 'wechseln') staat.schluesselWechseln();
    else if (was === 'widerrufen') staat.schluesselWechseln({ widerrufen: true, fruehere: wahl.fruehere });
    else if (was === 'sichern') writeFileSync(ziel, JSON.stringify(staat.wiederherstellungsdatei(), null, 2), { mode: 0o600 });
    else throw new Error('Möglich sind wechseln, widerrufen und sichern <Datei>.');
  },

  zustand(staat, [status]) {
    if (!['active', 'closing', 'closed', 'moved'].includes(status) || (status === 'moved' && !wahl.nachfolger)) throw new Error('Diese Angabe ist unvollständig.');
    staat.speicher.zusammen(() => {
      staat.speicher.merken('status', status);
      staat.speicher.merken('nachfolger', wahl.nachfolger && staatsadresse(wahl.nachfolger));
      staat.profilErneuern();
      if (status !== 'moved') staat.bekanntgeben();
    });
  },

  umziehen(staat, [adresse]) {
    const normal = staatsadresse(adresse ?? '');
    if (!normal) throw new Error('Diese Adresse ist ungültig.');
    staat.speicher.merken('adresse', normal);
    staat.vorgaenge.ruecksicherung(); // neue Revision, alle Partner benachrichtigen, Vorgänge abgleichen
  },

  ruecksicherung: (staat) => staat.vorgaenge.ruecksicherung(),
  abgleichen: (staat) => staat.speicher.zusammen(() => staat.partnerliste('connected').forEach(({ id }) => staat.vorgaenge.abgleichen(id))),

  beleg(staat, [pfad]) {
    const e = belegPruefen(ausJson(readFileSync(pfad)), { arten: staat.arten, schemas: staat.schemas, bekannt: (id) => staat.akteVon(id) });
    zeige(e.gueltig ? 'Der Beleg ist gültig.' : 'Der Beleg ist UNGÜLTIG.', ...e.probleme.map((p) => 'Problem: ' + p), ...e.hinweise.map((h) => 'Hinweis: ' + h));
    for (const { eintrag, schritt } of e.schritte) zeige(`${eintrag.seq}. ${schritt.time}  ${schritt.action} durch ${schritt.actor.name}, Zustand ${eintrag.status}`);
    for (const { nachricht, quittung } of e.nachrichten) zeige(`${nachricht.type} von ${nachricht.from} an ${nachricht.to}: ${quittung.status} am ${quittung.time}`);
    if (!e.gueltig) process.exitCode = 1;
  },
};

function vorgangZeigen(staat, v) {
  if (!v) throw new Error('Diesen Vorgang gibt es hier nicht.');
  zeige(v.titel, `Art: ${v.art.title}, Zustand: ${v.art.states[v.stand.zustand]?.title ?? staat.vorgaenge.zustand(v)}, Eintrag ${v.stand.nr}`, `Protokoll: ${v.host}`);
  if (v.angehalten) zeige(`ANGEHALTEN: ${v.angehalten}`);
  if (v.offen) zeige(`Unbestätigt: ${v.offen.aktion}. Das Protokoll hat diesen Schritt noch nicht aufgenommen.`);
  for (const [rolle, liste] of Object.entries(v.stand.beteiligte)) zeige(`${v.art.roles[rolle].title}: ${liste.map((b) => staat.anzeige(b)).join(', ')}`);
  for (const [name, wert] of Object.entries(v.stand.akte)) zeige(`  ${name}: ${typeof wert === 'string' ? wert : JSON.stringify(wert, (k, w) => (k === 'content' ? undefined : w))}`);
  for (const m of staat.vorgaenge.moeglich(v)) zeige(`Möglich: ${m.aktion} (${m.titel}) als ${m.als.name}${m.felder.length ? ', Felder: ' + m.felder.map((f) => f.name + (f.required ? '*' : '')).join(', ') : ''}`);
}

try {
  if (befehl === 'hilfe') zeige(HILFE);
  else if (befehl === 'anlegen') {
    const staat = Staat.anlegen(ordner, { name: wahl.name, adresse: wahl.adresse, port: Number(wahl.port ?? 8170), test: wahl.test, automatisch: wahl.automatisch, beschreibung: wahl.beschreibung });
    BEFEHLE.info(staat);
    zeige('', 'Sichere jetzt den Stammschlüssel: node spielwelt.mjs schluessel sichern <Datei>');
  } else if (!Object.hasOwn(BEFEHLE, befehl)) throw new Error(`Den Befehl ${befehl} gibt es nicht. Siehe: node spielwelt.mjs hilfe`);
  else {
    if (!existsSync(ordner)) throw new Error(`Den Ordner ${ordner} gibt es nicht. Lege zuerst einen Staat an.`);
    const staat = new Staat(ordner, { ausgabe: (text) => console.log(text) });
    await BEFEHLE[befehl](staat, worte);
    if (befehl !== 'starten') await staat.versand.zustellen();
    await staat.fertig();
    staat.schliessen();
  }
} catch (fehler) {
  console.error(fehler instanceof Fehler ? `Abgelehnt (${fehler.code}): ${fehler.message}` : fehler instanceof Error ? fehler.message : fehler);
  process.exitCode = 1;
}
