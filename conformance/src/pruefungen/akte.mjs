// Helfer für Vorgänge: Schritte schicken, Einträge übernehmen, abgleichen.
import { schreibDatum, uuid } from '../werte.mjs';
import { zerlege } from '../jws.mjs';

export const kopf = (staat, vorgang) => staat.vorgaenge.get(vorgang)?.stand.kopf ?? null;

/** Teilnehmer der geprüften Seite, an den sich Anträge richten. null, wenn der aus --behoerde nicht nachzuschlagen war. */
export function behoerdeDort(u, art) {
  const genannt = u.genannte.behoerde;
  if (genannt && !genannt.teilnehmer) return null;
  const t = genannt?.teilnehmer ?? (u.leistungen ?? []).find((l) => l.type === art)?.institution ?? (u.teilnehmer ?? []).find((x) => x.kind === 'institution');
  return t ? { state: u.ziel.id, id: t.id, name: t.name, address: t.address, kind: t.kind } : staatDort(u);
}

export const staatDort = (u) => ({ state: u.ziel.id, id: `${u.ziel.id}.state`, name: u.ziel.profil.name, address: `staat@${u.ziel.profil.address}`, kind: 'state' });

/** Schickt einen Schritt und übernimmt den Eintrag aus der Quittung in die Kopie des Prüfstaats. */
export async function schickeSchritt(u, staat, jws, o = {}) {
  const a = await u.sende(staat, 'case.step', { step: jws }, o);
  a.schritt = jws;
  if (a.code === null && typeof a.ergebnis?.entry === 'string') {
    a.eintrag = lesbar(a.ergebnis.entry);
    try {
      staat.uebernimmEintrag(a.ergebnis.entry);
    } catch (e) {
      a.eintragsfehler = `${e.code ?? 'Fehler'}: ${e.message}`;
    }
  }
  return a;
}

const lesbar = (jws) => {
  try {
    return zerlege(jws).inhalt;
  } catch {
    return undefined;
  }
};

/** Schritt in einem laufenden Vorgang, bezogen auf den Stand des Prüfstaats */
export function schritt(staat, vorgang, aktion, o = {}) {
  const v = staat.vorgaenge.get(vorgang);
  return staat.schritt({ vorgang, typ: v?.type, version: v?.version, aktion, fuer: staat.person, basis: kopf(staat, vorgang), ...o });
}

export const handle = (u, staat, vorgang, aktion, o) => schickeSchritt(u, staat, schritt(staat, vorgang, aktion, o));

/** Der Eintrag gehört zum Schritt, trägt die richtige Nummer und den richtigen Zustand, und die Kopie des Prüfstaats nimmt ihn an. */
export function pruefeEintrag(p, a, { seq, status }) {
  p.wahr(a.eintrag !== undefined, 'result.entry ist kein lesbares JWS.');
  p.wahr(a.eintrag.step === a.schritt, 'Im Eintrag steht nicht genau der geschickte Schritt.');
  p.gleich(a.eintrag.seq, seq, 'seq');
  p.gleich(a.eintrag.status, status, 'status');
  p.wahr(a.eintragsfehler === undefined, `Beim Nachrechnen fällt der Eintrag durch: ${a.eintragsfehler}`);
}

/** Holt fehlende Einträge mit case.sync. */
export async function gleicheAb(u, staat, vorgang, { nach = kopf(staat, vorgang)?.seq ?? 0, ...zusatz } = {}) {
  const a = await u.sende(staat, 'case.sync', { case: vorgang, after: nach, ...zusatz });
  a.uebernommen = 0;
  for (const jws of a.ergebnis?.entries ?? []) {
    try {
      staat.uebernimmEintrag(jws);
      a.uebernommen++;
    } catch (e) {
      a.eintragsfehler ??= `${e.code ?? 'Fehler'}: ${e.message}`;
    }
  }
  return a;
}

/** Erster Schritt eines Visumsantrags */
export function visumsantrag(u, staat, zusatz = {}) {
  const amt = u.visastelle;
  return staat.schritt({
    vorgang: uuid(), typ: 'visa.application', aktion: 'open', rolle: 'applicant', fuer: staat.person, title: 'Visum: Prüfung',
    parties: { applicant: [staat.beteiligter(staat.person)], authority: [amt] }, daten: { purpose: 'Prüfung', arrival: schreibDatum(Date.now() / 1000 + 30 * 86400) }, ...zusatz,
  });
}

export const vorgangVon = (jws) => zerlege(jws).inhalt.case;
export const schrittkennung = (jws) => zerlege(jws).inhalt.step;
