// Sammelt Prüfungen und gibt sie auf Deutsch aus.
import { writeFileSync } from 'node:fs';

export const BESTANDEN = 'bestanden';
export const DURCHGEFALLEN = 'nicht bestanden';
export const UEBERSPRUNGEN = 'übersprungen';

export class Abweichung extends Error {}
export class Ausgelassen extends Error {}

const kurz = (w) => {
  const text = typeof w === 'string' ? w : JSON.stringify(w) ?? String(w);
  return text.length > 300 ? `${text.slice(0, 297)}…` : text;
};

/** Werkzeuge innerhalb einer Prüfung */
export class Pruefung {
  hinweise = [];

  falsch(text) {
    throw new Abweichung(text);
  }

  wahr(bedingung, text) {
    if (!bedingung) throw new Abweichung(text);
  }

  gleich(ist, soll, was) {
    if (ist !== soll) throw new Abweichung(`${was}: erwartet ${kurz(soll)}, erhalten ${kurz(ist)}.`);
  }

  /** Eine Liste von Verstößen muss leer sein. */
  leer(verstoesse, was) {
    if (verstoesse.length > 0) throw new Abweichung(`${was}: ${verstoesse.slice(0, 5).join(' ')}${verstoesse.length > 5 ? ` Dazu ${verstoesse.length - 5} weitere.` : ''}`);
  }

  auslassen(grund) {
    throw new Ausgelassen(grund);
  }

  hinweis(text) {
    if (!this.hinweise.includes(text)) this.hinweise.push(text);
  }
}

export class Bericht {
  constructor({ ausgabe = (zeile) => process.stdout.write(`${zeile}\n`), farbe = false } = {}) {
    this.ausgabe = ausgabe;
    this.farbe = farbe;
    this.pruefungen = [];
    this.beginn = Date.now();
    this.gruppenname = '';
  }

  #bunt(text, nummer) {
    return this.farbe ? `\x1b[${nummer}m${text}\x1b[0m` : text;
  }

  zeile(text = '') {
    this.ausgabe(text);
  }

  gruppe(name) {
    this.gruppenname = name;
    this.zeile();
    this.zeile(this.#bunt(name, 1));
  }

  /**
   * Führt eine Prüfung aus und hält das Ergebnis fest.
   * @param {string} regel Fundstelle, etwa „04, Abschnitt 3, Nr. 8“
   * @param {(p: Pruefung) => any} ablauf wirft bei einer Abweichung
   * @returns {Promise<any>} Rückgabe des Ablaufs, undefined wenn die Prüfung nicht bestanden oder übersprungen ist
   */
  async pruefe(id, titel, regel, ablauf, { soll = false } = {}) {
    const p = new Pruefung();
    const beginn = Date.now();
    const eintrag = { id, gruppe: this.gruppenname, titel, regel, art: soll ? 'SOLL' : 'MUSS', ergebnis: BESTANDEN };
    let wert;
    try {
      wert = await ablauf(p);
    } catch (e) {
      eintrag.ergebnis = e instanceof Ausgelassen ? UEBERSPRUNGEN : DURCHGEFALLEN;
      eintrag.grund = e instanceof Ausgelassen || e instanceof Abweichung || e.code ? e.message : `Die Prüfung brach ab: ${e.stack?.split('\n').slice(0, 2).join(' ') ?? e}`;
      wert = undefined;
    }
    if (p.hinweise.length > 0) eintrag.hinweise = p.hinweise;
    eintrag.millisekunden = Date.now() - beginn;
    this.halteFest(eintrag);
    return wert;
  }

  halteFest(eintrag) {
    this.pruefungen.push(eintrag);
    const zeichen = { [BESTANDEN]: this.#bunt('✓', 32), [DURCHGEFALLEN]: this.#bunt('✗', eintrag.art === 'MUSS' ? 31 : 33), [UEBERSPRUNGEN]: this.#bunt('–', 90) }[eintrag.ergebnis];
    this.zeile(`  ${zeichen} ${eintrag.art} ${eintrag.titel} ${this.#bunt(`[${eintrag.regel}]`, 90)}`);
    if (eintrag.ergebnis !== BESTANDEN) this.zeile(`         ${eintrag.ergebnis}: ${eintrag.grund}`);
    for (const h of eintrag.hinweise ?? []) this.zeile(`         Hinweis: ${h}`);
  }

  /** Lässt mehrere Prüfungen mit demselben Grund aus. */
  lasseAus(liste, grund) {
    for (const [id, titel, regel, art = 'MUSS'] of liste) this.halteFest({ id, gruppe: this.gruppenname, titel, regel, art, ergebnis: UEBERSPRUNGEN, grund, millisekunden: 0 });
  }

  anzahl(art, ergebnis) {
    return this.pruefungen.filter((p) => p.art === art && p.ergebnis === ergebnis).length;
  }

  get bestanden() {
    return this.anzahl('MUSS', DURCHGEFALLEN) === 0;
  }

  schluss({ streng = false } = {}) {
    const zusammen = {};
    this.zeile();
    this.zeile(this.#bunt('Zusammenfassung', 1));
    for (const art of ['MUSS', 'SOLL']) {
      zusammen[art] = { bestanden: this.anzahl(art, BESTANDEN), nichtBestanden: this.anzahl(art, DURCHGEFALLEN), uebersprungen: this.anzahl(art, UEBERSPRUNGEN) };
      this.zeile(`  ${art}: ${zusammen[art].bestanden} bestanden, ${zusammen[art].nichtBestanden} nicht bestanden, ${zusammen[art].uebersprungen} übersprungen`);
    }
    const fehler = this.pruefungen.filter((p) => p.ergebnis === DURCHGEFALLEN);
    if (fehler.length > 0) {
      this.zeile();
      this.zeile('  Nicht bestanden:');
      for (const p of fehler) this.zeile(`  ${p.art} ${p.titel} [${p.regel}]`);
    }
    const gut = this.bestanden && (!streng || zusammen.SOLL.nichtBestanden === 0);
    const sekunden = Math.round((Date.now() - this.beginn) / 100) / 10;
    this.zeile();
    this.zeile(`  Ergebnis: ${this.#bunt(gut ? 'bestanden' : 'nicht bestanden', gut ? 32 : 31)}, ${this.pruefungen.length} Prüfungen in ${sekunden.toLocaleString('de-DE')} Sekunden.`);
    if (zusammen.MUSS.uebersprungen > 0) this.zeile('  Übersprungene Prüfungen sind nicht bestanden, sondern offen. Die Gründe stehen oben.');
    return { gut, zusammen, sekunden };
  }

  schreibeJson(datei, kopf, schluss) {
    const inhalt = { ...kopf, begonnen: new Date(this.beginn).toISOString(), sekunden: schluss.sekunden, ergebnis: schluss.gut ? BESTANDEN : DURCHGEFALLEN, zusammenfassung: schluss.zusammen, pruefungen: this.pruefungen };
    writeFileSync(datei, `${JSON.stringify(inhalt, null, 2)}\n`);
  }
}
