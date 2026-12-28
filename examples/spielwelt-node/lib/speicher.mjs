// Eine SQLite-Datei je Staat. Alles, was zusammengehört, läuft in einer Transaktion.

// Node 22 meldet bei jedem Start, dass node:sqlite noch als experimentell gilt. Diese eine Warnung entfällt hier.
const { emitWarning } = process;
process.emitWarning = (text, ...rest) => String(text).includes('SQLite') || emitWarning.call(process, text, ...rest);
const { DatabaseSync } = process.getBuiltinModule('node:sqlite');
process.emitWarning = emitWarning;

const TABELLEN = `
CREATE TABLE IF NOT EXISTS einstellungen (name TEXT PRIMARY KEY, wert TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS schluessel (kid TEXT PRIMARY KEY, geheim BLOB NOT NULL);
CREATE TABLE IF NOT EXISTS teilnehmer (id TEXT PRIMARY KEY, lokal TEXT NOT NULL UNIQUE, art TEXT NOT NULL, name TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'active', gelistet INTEGER NOT NULL DEFAULT 1, beschreibung TEXT);
CREATE TABLE IF NOT EXISTS aemter (person TEXT NOT NULL, stelle TEXT NOT NULL, titel TEXT NOT NULL, seit TEXT NOT NULL, PRIMARY KEY (person, stelle));
CREATE TABLE IF NOT EXISTS staaten (id TEXT PRIMARY KEY, stand TEXT, profil TEXT NOT NULL, geladen INTEGER NOT NULL, notiz TEXT);
CREATE TABLE IF NOT EXISTS eingang (von TEXT NOT NULL, id TEXT NOT NULL, typ TEXT NOT NULL, digest TEXT NOT NULL, jws TEXT NOT NULL,
  quittung TEXT NOT NULL, zeit INTEGER NOT NULL, PRIMARY KEY (von, id));
CREATE TABLE IF NOT EXISTS ausgang (id TEXT PRIMARY KEY, an TEXT NOT NULL, typ TEXT NOT NULL, jws TEXT NOT NULL, bezug TEXT NOT NULL,
  stand TEXT NOT NULL DEFAULT 'wartet', versuche INTEGER NOT NULL DEFAULT 0, naechster INTEGER NOT NULL, ablauf INTEGER NOT NULL,
  quittung TEXT, fehler TEXT, reihe INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS ausgang_faellig ON ausgang (stand, naechster);
CREATE TABLE IF NOT EXISTS meldungen (nr INTEGER PRIMARY KEY, zeit INTEGER NOT NULL, warnung INTEGER NOT NULL, text TEXT NOT NULL,
  beweis TEXT, erledigt INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS post (staat TEXT NOT NULL, id TEXT NOT NULL, inhalt TEXT NOT NULL, empfaenger TEXT NOT NULL, zeit INTEGER NOT NULL, PRIMARY KEY (staat, id));
CREATE TABLE IF NOT EXISTS abos (staat TEXT NOT NULL, richtung TEXT NOT NULL, muster TEXT NOT NULL, PRIMARY KEY (staat, richtung, muster));
CREATE TABLE IF NOT EXISTS ereignisse (nr INTEGER PRIMARY KEY, herkunft TEXT NOT NULL, id TEXT NOT NULL, thema TEXT NOT NULL, sichtbar TEXT NOT NULL,
  zeit INTEGER NOT NULL, ersetzt TEXT, jws TEXT NOT NULL, UNIQUE (herkunft, id));
CREATE TABLE IF NOT EXISTS nachweise (aussteller TEXT NOT NULL, id TEXT NOT NULL, inhaber TEXT NOT NULL, jws TEXT NOT NULL, vorgang TEXT,
  status TEXT NOT NULL DEFAULT 'valid', geaendert INTEGER, auskunft TEXT, geprueft INTEGER, grund TEXT, PRIMARY KEY (aussteller, id));
CREATE TABLE IF NOT EXISTS vorgaenge (id TEXT PRIMARY KEY, art TEXT NOT NULL, version INTEGER NOT NULL, titel TEXT NOT NULL, definition TEXT,
  host TEXT NOT NULL, stand TEXT, offen TEXT, angehalten TEXT, related TEXT, geaendert INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS eintraege (vorgang TEXT NOT NULL, nr INTEGER NOT NULL, jws TEXT NOT NULL, digest TEXT NOT NULL,
  schritt TEXT NOT NULL, verfasser TEXT NOT NULL, PRIMARY KEY (vorgang, nr));
CREATE TABLE IF NOT EXISTS ungeklaert (vorgang TEXT NOT NULL, nr INTEGER NOT NULL, naechster INTEGER NOT NULL, PRIMARY KEY (vorgang, nr));
CREATE TABLE IF NOT EXISTS zurueckgezogen (staat TEXT NOT NULL, schritt TEXT NOT NULL, PRIMARY KEY (staat, schritt));
`;

export class Speicher {
  #db;
  #offen = false;
  #befehle = new Map();

  constructor(datei) {
    this.#db = new DatabaseSync(datei);
    this.#db.exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 10000; PRAGMA synchronous = FULL;' + TABELLEN);
    // Ältere Datenordner kennen diese Spalte noch nicht.
    if (!this.eine("SELECT 1 FROM pragma_table_info('nachweise') WHERE name = 'grund'")) this.#db.exec('ALTER TABLE nachweise ADD COLUMN grund TEXT');
  }

  #befehl(sql) {
    if (!this.#befehle.has(sql)) this.#befehle.set(sql, this.#db.prepare(sql));
    return this.#befehle.get(sql);
  }

  alle(sql, ...werte) {
    return this.#befehl(sql).all(...werte);
  }

  eine(sql, ...werte) {
    return this.#befehl(sql).get(...werte);
  }

  /** Führt eine Änderung aus und liefert die Zahl der betroffenen Zeilen. */
  tun(sql, ...werte) {
    return Number(this.#befehl(sql).run(...werte).changes);
  }

  einstellung(name) {
    const zeile = this.eine('SELECT wert FROM einstellungen WHERE name = ?', name);
    return zeile && JSON.parse(zeile.wert);
  }

  merken(name, wert) {
    if (wert === undefined) this.tun('DELETE FROM einstellungen WHERE name = ?', name);
    else this.tun('INSERT OR REPLACE INTO einstellungen VALUES (?, ?)', name, JSON.stringify(wert));
  }

  /** Alles oder nichts. Innere Aufrufe gehören zur äußeren Transaktion. */
  zusammen(tun) {
    if (this.#offen) return tun();
    this.#db.exec('BEGIN IMMEDIATE');
    this.#offen = true;
    try {
      const ergebnis = tun();
      this.#db.exec('COMMIT');
      return ergebnis;
    } catch (fehler) {
      this.#db.exec('ROLLBACK');
      throw fehler;
    } finally {
      this.#offen = false;
    }
  }

  schliessen() {
    this.#db.close();
  }
}
