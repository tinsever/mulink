// Die Endpunkte über HTTP (Kapitel 03, Abschnitte 1, 7 und 9, dazu 06 und 07) und eine kleine öffentliche Seite.
import http from 'node:http';
import { Fehler } from './fehler.mjs';
import { einfacherFehler, GRENZE } from './posteingang.mjs';
import { beginn, fingerabdruck } from './werte.mjs';

export function serverStarten(staat, { host = '127.0.0.1', port = staat.speicher.einstellung('port') } = {}) {
  const pfad = new URL(staat.basis).pathname.replace(/\/$/, '');
  const server = http.createServer(async (anfrage, antwort) => {
    const url = new URL(anfrage.url, 'http://server');
    const weg = url.pathname.startsWith(pfad) ? url.pathname.slice(pfad.length) : url.pathname;
    const parameter = Object.fromEntries(url.searchParams);
    try {
      if (weg === '/mulink/inbox') return senden(antwort, await posteingang(staat, anfrage));
      if (!['GET', 'HEAD'].includes(anfrage.method)) throw new Fehler('invalid_request', 'Hier ist nur GET möglich.');
      staat.drossel('ip:' + anfrage.socket.remoteAddress, 300);
      if (weg === '/.well-known/mulink.json') {
        return senden(antwort, { status: 200, koerper: staat.hostdokument() }, { 'Access-Control-Allow-Origin': '*', 'Cache-Control': 'public, max-age=60' });
      }
      if (weg === '/' || weg === '') return seite(staat, antwort);
      const lesen = Object.hasOwn(LESEN, weg) && LESEN[weg];
      if (!lesen) throw new Fehler('not_found', 'Diese Adresse gibt es hier nicht.');
      senden(antwort, { status: 200, koerper: lesen(staat, parameter) });
    } catch (fehler) {
      senden(antwort, einfacherFehler(fehler));
    }
  });
  return new Promise((ja, nein) => {
    server.once('error', nein);
    server.listen(port, host, () => ja(server));
  });
}

const LESEN = {
  '/mulink/status': (staat, { id }) => ({ status: staat.nachweise.auskunft(id ?? '') }),
  '/mulink/events': (staat, parameter) => staat.ereignisse.seite(parameter),
  '/mulink/definitions': (staat, { type }) => {
    if (type === undefined) return { definitions: staat.angeboten.map((art) => staat.arten[art]) };
    if (!staat.angeboten.includes(type)) throw new Fehler('not_found', 'Diese Vorgangsart gibt es hier nicht.');
    return staat.arten[type];
  },
  '/mulink/entities': (staat, { id, name, q, after }) => {
    if (id !== undefined || name !== undefined) {
      const t = staat.speicher.eine('SELECT * FROM teilnehmer WHERE id = ? OR lokal = ?', id ?? '', id === undefined ? name : '');
      if (!t) throw new Fehler('not_found', 'Diesen Teilnehmer gibt es hier nicht.');
      return { entity: staat.teilnehmerprofil(t) };
    }
    const suche = `%${(q ?? '').replace(/[%_\\]/g, '\\$&')}%`;
    const liste = staat.speicher.alle(
      `SELECT * FROM teilnehmer WHERE status = 'active' AND gelistet = 1 AND (name LIKE ? ESCAPE '\\' OR lokal LIKE ? ESCAPE '\\') AND id > ? ORDER BY id LIMIT 51`, suche, suche, after ?? '');
    return { entities: liste.slice(0, 50).map((t) => staat.teilnehmerprofil(t)), ...(liste.length > 50 && { next: liste[49].id }) };
  },
};

async function posteingang(staat, anfrage) {
  if (anfrage.method !== 'POST') return einfacherFehler(new Fehler('invalid_request', 'Der Posteingang nimmt nur POST an.')); // 1
  const teile = [];
  let groesse = 0;
  for await (const teil of anfrage) { // 2
    groesse += teil.length;
    if (groesse > GRENZE) return einfacherFehler(new Fehler('too_large', 'Die Nachricht ist zu groß.'));
    teile.push(teil);
  }
  staat.drossel('ip:' + anfrage.socket.remoteAddress, 1200); // 3
  const ergebnis = await staat.posteingang.annehmen(Buffer.concat(teile));
  setImmediate(() => staat.anstossen?.());
  return ergebnis;
}

function senden(antwort, { status, koerper, spaeter }, kopf = {}) {
  antwort.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff',
    ...(status === 401 && { 'WWW-Authenticate': 'MuLink' }), ...(spaeter && { 'Retry-After': '30' }), ...kopf,
  });
  antwort.end(JSON.stringify(koerper));
}

const html = (text) => String(text).replace(/[&<>"']/g, (z) => `&#${z.charCodeAt(0)};`);

/** Öffentliche Übersicht. Sie zeigt nur, was ohnehin jeder abrufen kann. */
function seite(staat, antwort) {
  const jetzt = staat.uhr();
  const teilnehmer = staat.speicher.alle("SELECT * FROM teilnehmer WHERE status = 'active' AND gelistet = 1 ORDER BY name");
  const nachrichten = staat.ereignisse.liste({ herkunft: staat.id, nurOeffentlich: true }).filter(({ inhalt }) => !inhalt.expires || beginn(inhalt.expires) > jetzt);
  antwort.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'" });
  antwort.end(`<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width">
<title>${html(staat.name)}</title><style>body{font:1rem/1.5 system-ui;max-width:42rem;margin:2rem auto;padding:0 1rem}code{overflow-wrap:anywhere}</style>
<h1>${html(staat.name)}</h1><p>${html(staat.speicher.einstellung('beschreibung') ?? '')}</p>
<p>Adresse: <code>${html(staat.adresse)}</code><br>Kennung: <code>${html(staat.id)}</code><br>Fingerabdruck: <code>${fingerabdruck(staat.id)}</code></p>
<h2>Teilnehmer</h2><ul>${teilnehmer.map((t) => `<li>${html(t.name)} <code>${html(t.lokal)}@${html(staat.adresse)}</code></li>`).join('')}</ul>
<h2>Nachrichten</h2>${nachrichten.map(({ inhalt }) => `<h3>${html(inhalt.title)}</h3><p>${html(inhalt.summary ?? inhalt.body ?? '')}</p>`).join('') || '<p>Noch keine.</p>'}`);
}

/** Startet Server, Versand und regelmäßige Arbeit. Liefert eine Funktion zum Beenden. */
export async function betreiben(staat, wahl) {
  const server = await serverStarten(staat, wahl);
  let ende = false;
  const zustellen = () => !ende && staat.versand.zustellen().catch((fehler) => console.error(fehler));
  staat.anstossen = zustellen;
  const uhren = [
    setInterval(zustellen, 1000),
    setInterval(() => !ende && staat.arbeiten().catch((fehler) => console.error(fehler)), 30_000),
  ];
  return async () => {
    ende = true;
    uhren.forEach(clearInterval);
    server.closeAllConnections();
    await new Promise((fertig) => server.close(fertig));
    await staat.versand.zustellen().catch(() => {});
    await staat.fertig();
  };
}
