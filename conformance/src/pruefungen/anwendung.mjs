// Zugang zur Schnittstelle für eigene Programme (Kapitel 10)
import { liesJson, liesUtf8 } from '../json.mjs';
import { mitParametern } from '../http.mjs';

export const ZUGANG = ['schnittstelle.zugang', 'GET me nennt diesen Staat und die Teilnehmer, für die die Anwendung handelt', '10, Abschnitte 1 und 3'];

/** Baut die Funktion für Aufrufe. Umleitungen folgt sie nicht, sonst ginge der Zugangsschlüssel an eine andere Adresse. */
export function rufeFuer(u) {
  const { schnittstelle, zugangsschluessel } = u.optionen;
  return async (pfad, { parameter = {}, daten } = {}) => {
    const roh = await u.einzeln(mitParametern(schnittstelle, { path: pfad, ...parameter }), {
      methode: daten ? 'POST' : 'GET', koepfe: { Authorization: `Bearer ${zugangsschluessel}`, ...(daten ? { 'Content-Type': 'application/json' } : {}) }, koerper: daten ? Buffer.from(JSON.stringify(daten)) : null,
    });
    let wert;
    try {
      wert = liesJson(liesUtf8(roh.bytes)).wert;
    } catch {
      wert = undefined;
    }
    const fehler = wert?.error;
    return { ...roh, wert, beschreibung: roh.fehler ?? `Status ${roh.status}${fehler ? `, ${fehler.code} („${String(fehler.message).slice(0, 160)}“)` : wert === undefined ? ' ohne JSON' : ''}` };
  };
}

/**
 * Prüft den Zugang beim ersten Aufruf und merkt sich das Ergebnis.
 * @returns {Promise<object|undefined>} Teilnehmer, für den die Anwendung handelt
 */
export async function pruefeZugang(u) {
  u.zugang ??= u.bericht.pruefe(...ZUGANG, async (p) => {
    const x = await rufeFuer(u)('me');
    p.wahr(x.status === 200, `erwartet Status 200, erhalten ${x.beschreibung}.${x.wert === undefined ? ' Stimmt die Adresse der Schnittstelle?' : ''}`);
    p.gleich(x.wert?.state?.id, u.ziel.id, 'state.id');
    const kennungen = (Array.isArray(x.wert.actsFor) ? x.wert.actsFor : []).map((t) => t?.id);
    p.wahr(kennungen.length > 0, 'actsFor ist leer. Die Anwendung braucht für die Prüfung mindestens einen Teilnehmer.');
    const id = kennungen.find((k) => k !== `${u.ziel.id}.state`) ?? kennungen[0];
    const { wert } = await u.lies(mitParametern(u.ziel.profil.endpoints.entities, { id }));
    const t = u.oeffne(wert?.entity, 'entity', { urheber: 'state' }).inhalt;
    return { id: t.id, name: t.name, address: t.address, kind: t.kind };
  });
  return u.zugang;
}
