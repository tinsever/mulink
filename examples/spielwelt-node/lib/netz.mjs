// Kapitel 03, Abschnitte 3 und 7: Abrufe mit Schutz vor internen Adressen, dazu das Auffinden von Staaten.
import { lookup } from 'node:dns/promises';
import http from 'node:http';
import https from 'node:https';
import { BlockList, isIP } from 'node:net';
import { Fehler } from './fehler.mjs';
import { ausJson, istObjekt, staatsadresse } from './werte.mjs';

export const MIB = 1024 * 1024;

// Zwei Listen, weil BlockList sonst jede IPv4-Adresse auch gegen ::ffff:0:0/96 prüft.
const liste = (familie, ...netze) => {
  const gesperrt = new BlockList();
  for (const netz of netze) gesperrt.addSubnet(netz.split('/')[0], Number(netz.split('/')[1]), familie);
  return gesperrt;
};
const INTERN = {
  4: liste('ipv4', '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.168.0.0/16', '198.18.0.0/15', '224.0.0.0/3'),
  6: liste('ipv6', '::/96', '::ffff:0:0/96', '64:ff9b::/96', '2001::/23', '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8'),
};
export const istOeffentlich = (ip) => isIP(ip) !== 0 && !INTERN[isIP(ip)].check(ip, 'ipv' + isIP(ip));

/** Im Testbetrieb sind Adressen auf dem eigenen Rechner über http:// erreichbar. */
export function webadresse(adresse, test) {
  const lokal = /^(127\.0\.0\.1|localhost|\[::1\])(:|\/|$)/.test(adresse);
  return (test && lokal ? 'http://' : 'https://') + adresse;
}

/** Hängt Parameter an und lässt vorhandene unverändert. */
export function mitParametern(url, parameter) {
  const text = new URLSearchParams(Object.entries(parameter).filter(([, w]) => w !== undefined)).toString();
  return text ? url + (url.includes('?') ? '&' : '?') + text : url;
}

const einmal = (url, { methode, koerper, grenze, test }) =>
  new Promise((ja, nein) => {
    (async () => {
      const ziel = new URL(url);
      if (ziel.protocol !== 'https:' && !(test && ziel.protocol === 'http:')) throw new Error('Nur https:// ist erlaubt.');
      if (ziel.username || ziel.password) throw new Error('Die Adresse enthält Zugangsdaten.');
      const host = ziel.hostname.replace(/^\[|\]$/g, '');
      if (host.endsWith('.')) throw new Error('Der Hostname endet mit einem Punkt.'); // Zertifikat und Sperrlisten passen dann nicht mehr
      const ips = isIP(host) ? [{ address: host, family: isIP(host) }] : await lookup(host, { all: true });
      if (!ips.length || (!test && !ips.every((ip) => istOeffentlich(ip.address)))) throw new Error('Die Adresse ist nicht öffentlich.');
      const anfrage = (ziel.protocol === 'https:' ? https : http).request(ziel, {
        method: methode,
        agent: false,
        signal: AbortSignal.timeout(30_000),
        // Genau die geprüften Adressen verwenden. Eine zweite Auflösung könnte etwas anderes liefern.
        lookup: (_, wahl, fertig) => (wahl.all ? fertig(null, ips) : fertig(null, ips[0].address, ips[0].family)),
        headers: { Accept: 'application/json', ...(koerper !== undefined && { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(koerper) }) },
      });
      anfrage.on('error', nein);
      anfrage.on('response', (antwort) => {
        const teile = [];
        let groesse = 0;
        antwort.on('data', (teil) => {
          groesse += teil.length;
          if (groesse > grenze) anfrage.destroy(new Error('Die Antwort ist zu groß.'));
          else teile.push(teil);
        });
        antwort.on('error', nein);
        antwort.on('end', () => ja({ status: antwort.statusCode, kopf: antwort.headers, koerper: Buffer.concat(teile) }));
      });
      anfrage.end(koerper);
    })().catch(nein);
  });

/** Ein HTTP-Abruf. GET folgt höchstens 3 Umleitungen, POST keiner. */
export async function abruf(url, { methode = 'GET', koerper, grenze = 2 * MIB, test = false } = {}) {
  for (let umleitungen = 0; ; umleitungen++) {
    const antwort = await einmal(url, { methode, koerper, grenze, test });
    if (methode !== 'GET' || ![301, 302, 307, 308].includes(antwort.status) || !antwort.kopf.location) return antwort;
    if (umleitungen === 3) throw new Error('Es gab zu viele Umleitungen.');
    url = new URL(antwort.kopf.location, url).href;
  }
}

const nichtErreichbar = (adresse, grund) => new Fehler('unavailable', `Unter ${adresse} ist kein Staat zu finden${grund ? ': ' + grund : ''}.`);

/** Schritte 1 bis 3 aus Abschnitt 3. `pruefe` prüft ein Profil und wirft bei Fehlern. */
async function nachschlagen(adresse, { holen, pruefe, test }) {
  const [host, ...pfad] = adresse.split('/');
  const orte = [host, pfad.length && adresse, pfad.length > 1 && [host, ...pfad.slice(0, -1)].join('/')].filter(Boolean);
  let letzter;
  for (const ort of orte) {
    try {
      const antwort = await holen(webadresse(ort, test) + '/.well-known/mulink.json', { grenze: 4 * MIB });
      const dokument = antwort.status === 200 && ausJson(antwort.koerper);
      if (!istObjekt(dokument) || !Array.isArray(dokument.states)) continue;
      const staaten = dokument.states.filter(istObjekt);
      const treffer =
        staaten.find((s) => s.address === adresse) ??
        (ort === adresse ? staaten.find((s) => s.default === true) ?? (staaten.length === 1 ? staaten[0] : undefined) : undefined);
      if (treffer) return pruefe(treffer.profile);
    } catch (fehler) {
      if (fehler.code === 'conflict') throw fehler;
      letzter = fehler;
    }
  }
  throw nichtErreichbar(adresse, letzter?.message);
}

/** Findet das geprüfte Profil zu einer Adresse, mit Bestätigung der Adresse und Umzug (Schritte 4 und 5). */
export async function auffinden(adresse, umgebung) {
  const fund = await nachschlagen(adresse, umgebung);
  const { id, address, status, successor } = fund.profil;
  if (address !== adresse) {
    const dort = await nachschlagen(address, umgebung);
    if (dort.profil.id !== id || dort.profil.address !== address) {
      throw new Fehler('conflict', `Das Profil nennt die Adresse ${address}, dort meldet sich aber ein anderer Staat.`);
    }
    return dort;
  }
  const neu = status === 'moved' && successor && staatsadresse(successor);
  if (neu) {
    const dort = await nachschlagen(neu, umgebung).catch(() => null);
    if (dort?.profil.id === id && dort.profil.address === neu) return dort;
  }
  return fund;
}
