#!/usr/bin/env node
// Prüfprogramm für den Standard µLink. Aufruf und Umfang stehen in README.md.
import { readFileSync } from 'node:fs';
import { parseArgs } from 'node:util';
import { BESTANDEN, Bericht, DURCHGEFALLEN } from './src/bericht.mjs';
import { pruefeBeispiele } from './src/beispiele.mjs';
import { pruefeBeleg, vergleicheBelege } from './src/beleg.mjs';
import { pruefeServer, STUFEN } from './src/server.mjs';
import { ladeSpezifikation } from './src/spezifikation.mjs';

const HILFE = `Prüfprogramm für µLink 1.0

Aufrufe:
  node conformance/pruefen.mjs datei <Belegdatei> [--vergleich <zweite Belegdatei>]
      Prüft eine Beweisdatei nach Kapitel 09, ohne einen Server zu fragen.

  node conformance/pruefen.mjs beispiele
      Rechnet alle Prüfwerte und Abläufe aus spec/examples/ nach.

  node conformance/pruefen.mjs server <Adresse des Staates>
      Prüft einen laufenden Server. Das Programm tritt dabei selbst als Staat auf.

Für alle Aufrufe:
  --json <Datei>             Schreibt das Ergebnis zusätzlich als JSON
  --streng                   Auch nicht erfüllte SOLL-Regeln ergeben den Rückgabewert 1
  --spec <Ordner>            Ordner der Spezifikation, sonst ../spec neben diesem Programm

Für server:
  --port <Nummer>            Port, auf dem die Prüfstaaten lauschen (Vorgabe 8190)
  --lauschen <IP>            IP-Adresse, auf der sie lauschen (Vorgabe 127.0.0.1)
  --adresse <Host[/Pfad]>    Adresse, unter der der geprüfte Server die Prüfstaaten erreicht
                             (Vorgabe 127.0.0.1:<Port>)
  --stufe <Liste>            Was geprüft wird: ${STUFEN.join(', ')}
                             Mehrere mit Komma. kern läuft immer mit. (Vorgabe alle)
                             zahlung prüft aus wirtschaft nur Überweisung und Ausgleich.
  --lokal                    Test ohne Zertifikate: Beide Seiten verwenden http://, und interne
                             Adressen sind erlaubt. Auch die Prüfstaaten nennen dann nur
                             http://-Adressen, gleich welche --adresse du angibst. Lass
                             --lokal weg, wenn dein Server das Programm über HTTPS erreicht.
                             Gilt von selbst, wenn der geprüfte Staat unter localhost oder
                             127.x.x.x liegt.
  --annahme-befehl <Befehl>  Shellbefehl, der die Anfrage eines Prüfstaats annimmt
  --handlungs-befehl <Befehl> Shellbefehl, der auf der geprüften Seite handelt
  --behoerde <Adresse>       Behörde der geprüften Seite für den Visumsantrag
  --empfaenger <Adresse>     Teilnehmer der geprüften Seite für Post. Gibt es Behörde oder
                             Empfänger dort nicht, beginnt die Prüfung nicht.
  --bank <Adresse>           Bank der geprüften Seite für Überweisungen und Ausgleich
  --schnittstelle <URL>      Schnittstelle der geprüften Seite für eigene Programme (Kapitel 10,
                             freiwillig). Der Zugangsschlüssel einer Anwendung steht in der
                             Umgebungsvariablen PRUEF_ZUGANGSSCHLUESSEL.
  --wartezeit <Sekunden>     Frist für die Annahme (Vorgabe 300 von Hand, 60 mit Befehl)
  --lang                     Prüft auch Regeln, die mehrere Minuten brauchen

Rückgabewert: 0, wenn keine MUSS-Regel verletzt ist. 1, wenn doch. 2 bei falschem Aufruf,
auch wenn es --behoerde, --empfaenger oder --bank nicht gibt.
`;

const OPTIONEN = {
  json: { type: 'string' }, streng: { type: 'boolean', default: false }, spec: { type: 'string' }, vergleich: { type: 'string' },
  port: { type: 'string', default: '8190' }, lauschen: { type: 'string', default: '127.0.0.1' }, adresse: { type: 'string' }, stufe: { type: 'string', default: 'alle' },
  lokal: { type: 'boolean', default: false }, 'annahme-befehl': { type: 'string' }, 'handlungs-befehl': { type: 'string' }, behoerde: { type: 'string' }, empfaenger: { type: 'string' }, bank: { type: 'string' }, schnittstelle: { type: 'string' },
  wartezeit: { type: 'string' }, lang: { type: 'boolean', default: false }, hilfe: { type: 'boolean', short: 'h', default: false },
};

class Aufruffehler extends Error {}

function lies(argumente) {
  let gelesen;
  try {
    gelesen = parseArgs({ args: argumente, options: OPTIONEN, allowPositionals: true });
  } catch (e) {
    throw new Aufruffehler(e.message);
  }
  const [befehl, ziel, ...rest] = gelesen.positionals;
  const erwartet = { datei: 1, beispiele: 0, server: 1 }[befehl];
  if (gelesen.values.hilfe || befehl === undefined) return { befehl: 'hilfe' };
  if (erwartet === undefined) throw new Aufruffehler(`Den Befehl ${befehl} gibt es nicht.`);
  if (rest.length > 0 || (ziel !== undefined) !== (erwartet === 1)) throw new Aufruffehler(erwartet === 1 ? `Nach ${befehl} steht genau eine Angabe.` : `Nach ${befehl} steht nichts.`);
  return { befehl, ziel, optionen: gelesen.values };
}

function berichteBeleg(bericht, datei, spez) {
  const ergebnis = pruefeBeleg(readFileSync(datei, 'utf8'), spez);
  for (const s of ergebnis.schritte) {
    bericht.halteFest({
      id: s.id, gruppe: bericht.gruppenname, titel: s.titel, regel: s.regel, art: 'MUSS', millisekunden: 0,
      ergebnis: s.probleme.length > 0 ? DURCHGEFALLEN : BESTANDEN, ...(s.probleme.length > 0 ? { grund: s.probleme.join(' ') } : {}), ...(s.hinweise.length > 0 ? { hinweise: s.hinweise } : {}),
    });
  }
  if (ergebnis.inhalt.length > 0) {
    bericht.zeile();
    bericht.zeile('  Inhalt laut Datei:');
    ergebnis.inhalt.forEach((zeile) => bericht.zeile(`    ${zeile}`));
  }
  return ergebnis;
}

async function hauptteil(argumente) {
  const { befehl, ziel, optionen } = lies(argumente);
  if (befehl === 'hilfe') {
    process.stdout.write(HILFE);
    return 0;
  }
  const spez = ladeSpezifikation(optionen.spec);
  const bericht = new Bericht({ farbe: process.stdout.isTTY === true && process.env.NO_COLOR === undefined });
  let kopf = { programm: 'mulink-konformitaet', standard: '1.0', befehl };
  if (befehl === 'datei') {
    bericht.gruppe(`Beweisdatei ${ziel}`);
    const erste = berichteBeleg(bericht, ziel, spez);
    if (optionen.vergleich !== undefined) {
      bericht.gruppe(`Beweisdatei ${optionen.vergleich}`);
      const zweite = berichteBeleg(bericht, optionen.vergleich, spez);
      bericht.gruppe('Vergleich');
      await bericht.pruefe('beleg.vergleich', 'Beide Fassungen stimmen in gemeinsamen Einträgen überein', '09, Abschnitt 4', (p) => {
        if (!erste.gueltig || !zweite.gueltig) p.auslassen('Eine der Dateien ist ungültig.');
        const v = vergleicheBelege(erste.datei, zweite.datei);
        p.wahr(v.art !== 'widerspruch', v.text);
        p.hinweis(v.text);
      });
    }
    kopf = { ...kopf, datei: ziel, vergleich: optionen.vergleich };
  } else if (befehl === 'beispiele') await pruefeBeispiele(bericht, spez);
  else kopf = { ...kopf, ...(await pruefeServer(bericht, spez, ziel, { ...optionen, zugangsschluessel: process.env.PRUEF_ZUGANGSSCHLUESSEL })) };
  const schluss = bericht.schluss({ streng: optionen.streng });
  if (optionen.json !== undefined) bericht.schreibeJson(optionen.json, kopf, schluss);
  return schluss.gut ? 0 : 1;
}

try {
  process.exitCode = await hauptteil(process.argv.slice(2));
} catch (e) {
  if (!(e instanceof Aufruffehler) && e.code !== 'ENOENT' && e.code !== 'EADDRINUSE' && !e.aufruf) throw e;
  process.stderr.write(`${e.message}\n\nHilfe: node conformance/pruefen.mjs --hilfe\n`);
  process.exitCode = 2;
}
