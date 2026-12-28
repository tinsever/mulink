// HTTP-Abrufe und der kleine Server, unter dem die Prüfstaaten erreichbar sind.
import http from 'node:http';
import https from 'node:https';
import { EventEmitter } from 'node:events';

const MAX_ANTWORT = 8 * 1024 * 1024;

/** Eine Anfrage ohne Umleitung. Netzfehler stehen in `fehler`, der Status ist dann 0. */
export function einzeln(url, { methode = 'GET', koepfe = {}, koerper = null, zeitlimit = 30000 } = {}) {
  return new Promise((fertig) => {
    const beginn = Date.now();
    let erledigt = false;
    const ende = (teil) => {
      if (erledigt) return;
      erledigt = true;
      clearTimeout(uhr);
      fertig({ url, status: 0, koepfe: {}, bytes: Buffer.alloc(0), dauer: Date.now() - beginn, ...teil });
    };
    let anfrage;
    const uhr = setTimeout(() => {
      anfrage?.destroy();
      ende({ fehler: `Keine Antwort in ${zeitlimit / 1000} Sekunden` });
    }, zeitlimit);
    try {
      const ziel = new URL(url);
      const kopf = { 'User-Agent': 'MuLink-Konformitaetspruefung', Accept: 'application/json', ...koepfe };
      if (koerper !== null) kopf['Content-Length'] = koerper.length;
      anfrage = (ziel.protocol === 'https:' ? https : http).request(ziel, { method: methode, headers: kopf, agent: false }, (antwort) => {
        const teile = [];
        let groesse = 0;
        antwort.on('data', (t) => {
          groesse += t.length;
          if (groesse > MAX_ANTWORT) {
            antwort.destroy();
            ende({ status: antwort.statusCode, koepfe: antwort.headers, fehler: 'Die Antwort ist größer als 8 MiB' });
          } else teile.push(t);
        });
        antwort.on('end', () => ende({ status: antwort.statusCode, koepfe: antwort.headers, bytes: Buffer.concat(teile) }));
        antwort.on('error', () => ende({ status: antwort.statusCode, koepfe: antwort.headers, bytes: Buffer.concat(teile), fehler: 'Die Antwort brach ab' }));
      });
      // Lehnt der Server eine große Anfrage früh ab, bricht das Schreiben ab. Die Antwort kann trotzdem noch kommen.
      anfrage.on('error', (e) => setTimeout(() => ende({ fehler: `Verbindungsfehler ${e.code ?? e.message}` }), koerper !== null && koerper.length > 100000 ? 300 : 0));
      if (koerper !== null) anfrage.write(koerper);
      anfrage.end();
    } catch (e) {
      ende({ fehler: e.message });
    }
  });
}

/** GET mit höchstens 3 Umleitungen (03, Abschnitt 7) */
export async function hole(url, optionen = {}) {
  let ziel = url;
  for (let n = 0; ; n++) {
    const antwort = await einzeln(ziel, optionen);
    if (![301, 302, 307, 308].includes(antwort.status) || !antwort.koepfe.location || n === 3) return { ...antwort, umleitungen: n };
    ziel = new URL(antwort.koepfe.location, ziel).href;
  }
}

/** Hängt Parameter an und behält vorhandene (03, Abschnitt 2, Endpunkte). */
export function mitParametern(url, parameter) {
  const ziel = new URL(url);
  for (const [k, w] of Object.entries(parameter)) ziel.searchParams.append(k, w);
  return ziel.href;
}

/**
 * Server der Prüfstaaten. Er schreibt jede Anfrage mit und meldet sie als Ereignis `anfrage`.
 * `antworte` bekommt { methode, pfad, parameter, koepfe, bytes } und liefert { status, koerper, koepfe }, 'abbrechen' oder null.
 */
export class Gegenstelle extends EventEmitter {
  anfragen = [];

  constructor({ port, lauschen, antworte }) {
    super();
    this.port = port;
    this.lauschen = lauschen;
    this.antworte = antworte;
    this.server = http.createServer((q, a) => this.#bediene(q, a));
  }

  async #bediene(anfrage, antwort) {
    const teile = [];
    try {
      for await (const t of anfrage) teile.push(t);
    } catch {
      return;
    }
    const url = new URL(anfrage.url, 'http://gegenstelle');
    const eintrag = { zeit: Date.now(), methode: anfrage.method, url: anfrage.url, pfad: url.pathname, parameter: url.searchParams, koepfe: anfrage.headers, bytes: Buffer.concat(teile), antwort: null };
    this.anfragen.push(eintrag);
    let ergebnis;
    try {
      ergebnis = await this.antworte(eintrag);
    } catch (e) {
      ergebnis = { status: 500, koerper: { error: { code: 'internal', message: 'Fehler im Prüfprogramm.', temporary: true } } };
      eintrag.fehler = e;
    }
    eintrag.antwort = ergebnis;
    this.emit('anfrage', eintrag);
    if (ergebnis === 'abbrechen') {
      anfrage.socket.destroy();
      return;
    }
    const { status = 404, koerper = { error: { code: 'not_found', message: 'Hier ist nichts.' } }, koepfe = {} } = ergebnis ?? {};
    const text = typeof koerper === 'string' ? koerper : JSON.stringify(koerper);
    antwort.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', 'Content-Length': Buffer.byteLength(text), ...(status === 401 ? { 'WWW-Authenticate': 'MuLink' } : {}), ...koepfe });
    antwort.end(text);
  }

  starte() {
    return new Promise((fertig, fehler) => {
      this.server.once('error', fehler);
      this.server.listen(this.port, this.lauschen, () => {
        this.port = this.server.address().port;
        fertig();
      });
    });
  }

  beende() {
    this.server.closeAllConnections();
    return new Promise((fertig) => {
      this.server.close(() => fertig());
    });
  }

  /** Wartet auf die nächste Anfrage, höchstens `ms` Millisekunden. */
  naechste(ms) {
    return new Promise((fertig) => {
      const ende = () => {
        clearTimeout(uhr);
        this.off('anfrage', ende);
        fertig();
      };
      const uhr = setTimeout(ende, ms);
      this.on('anfrage', ende);
    });
  }
}
