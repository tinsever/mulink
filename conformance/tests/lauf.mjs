// Startet für die Tests einen Testserver und lässt das Prüfprogramm dagegen laufen.
import { fileURLToPath } from 'node:url';
import { Bericht } from '../src/bericht.mjs';
import { pruefeServer } from '../src/server.mjs';
import { ladeSpezifikation } from '../src/spezifikation.mjs';
import { Attrappe } from './attrappe.mjs';

export const spez = ladeSpezifikation();
export const HANDELN = `'${process.execPath}' '${fileURLToPath(new URL('handeln.mjs', import.meta.url))}'`;

/**
 * @param {object} o
 * @param {string[]} [o.ausnahmen] Regeln, die der Testserver verletzt
 * @param {string} [o.stufe] Stufen wie bei --stufe
 * @param {boolean} [o.handeln] ob die geprüfte Seite auf Befehl handelt
 * @param {(a: Attrappe) => void} [o.vorher] ändert den Testserver vor dem Lauf
 * @returns {Promise<{bericht: Bericht, verfehlt: (art?: string) => string[], ausgabe: string}>}
 */
export async function pruefeAttrappe({ ausnahmen = [], stufe = 'alle', handeln = false, vorher, optionen = {}, ...rest } = {}) {
  const attrappe = await Attrappe.starte({ spez, ausnahmen, annahme: handeln ? 'steuerung' : 'selbst', ...rest });
  const zeilen = [];
  const bericht = new Bericht({ ausgabe: (z) => zeilen.push(z) });
  try {
    vorher?.(attrappe);
    // Kurze Fristen: Der Testserver antwortet sofort und wiederholt nach Bruchteilen einer Sekunde.
    await pruefeServer(bericht, spez, attrappe.adresse, {
      schnittstelle: attrappe.schnittstelle, zugangsschluessel: attrappe.zugangsschluessel, stufe, port: '0', lauschen: '127.0.0.1', nachfrist: 2, beobachtung: 1.5, wartezeit: 5, frist: 5000, ...(handeln ? { 'annahme-befehl': HANDELN, 'handlungs-befehl': HANDELN } : {}), ...optionen,
    });
  } finally {
    await attrappe.beende();
  }
  const verfehlt = (art = 'MUSS') => bericht.pruefungen.filter((p) => p.art === art && p.ergebnis === 'nicht bestanden').map((p) => p.id);
  return { bericht, verfehlt, ausgabe: zeilen.join('\n') };
}
