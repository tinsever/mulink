// Kleine Helfer für Prüfungen, die eine Nachricht schicken und eine Antwort erwarten.
import { Ausgelassen } from '../bericht.mjs';

/**
 * Baut die Funktion `fall(id, titel, regel, code, tu, o)`.
 * `code` ist das erwartete Kürzel, null für „angenommen“ oder eine Liste erlaubter Antworten.
 * `tu` schickt die Nachricht und liefert die ausgewertete Antwort. `o.dann` prüft weiter.
 */
export const fallFuer = (u, voreinstellung = {}) => (id, titel, regel, code, tu, o = {}) => {
  const { unterschrieben = true, dann, soll = false } = { ...voreinstellung, ...o };
  return u.bericht.pruefe(id, titel, regel, async (p) => {
    const a = await tu(p);
    u.erwarte(p, a, code, { unterschrieben });
    await dann?.(p, a);
    return a;
  }, { soll });
};

/** Prüft mehrere Varianten unter einem Namen. Jede Variante ist [Bezeichnung, Funktion, abweichendes Kürzel]. */
export async function erwarteAlle(u, p, varianten, code, o) {
  const falsch = [];
  for (const [was, tu, eigener = code] of varianten) {
    const antwort = await tu();
    try {
      u.erwarte(p, antwort, eigener, { ...o, was });
    } catch (e) {
      if (e instanceof Ausgelassen) throw e;
      falsch.push(e.message);
    }
  }
  p.leer(falsch, `${falsch.length} von ${varianten.length} Fällen`);
}

