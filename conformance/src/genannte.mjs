// Schlägt die Teilnehmer aus --behoerde, --empfaenger und --bank nach, bevor die Prüfungen beginnen (07, Abschnitt 1.3).
import { mitParametern } from './http.mjs';
import { staatVon, staatsadresse } from './werte.mjs';

export const aufruffehler = (text) => Object.assign(new Error(text), { aufruf: true });

/**
 * Gibt es einen Teilnehmer nicht, ist der Aufruf falsch. Antwortet der Server fehlerhaft, melden das erst die Prüfungen.
 * @returns {Promise<Record<string, {gesucht: string, teilnehmer?: object, fehler?: string}>>} je genannter Option ein Eintrag
 */
export async function sucheGenannte(u) {
  const optionen = ['behoerde', 'empfaenger', 'bank'].filter((o) => u.optionen[o] !== undefined);
  if (optionen.length === 0) return {};
  const ziel = await u.finde(u.adresse).catch(() => null);
  if (!ziel) return {};
  const liste = [];
  for (const o of optionen) liste.push([o, { gesucht: u.optionen[o], ...(await suche(u, ziel, o, u.optionen[o])) }]);
  return Object.fromEntries(liste);
}

async function suche(u, ziel, option, gesucht) {
  const { id: staat, address, endpoints } = ziel.profil;
  const parameter = liesAngabe(gesucht, staat, [address, u.adresse]);
  if (parameter === null) throw aufruffehler(`--${option}: ${gesucht} ist keine Adresse und keine Kennung eines Teilnehmers von ${address}. Beispiel: amt@${address}`);
  if (!endpoints.entities) return { fehler: 'Das Profil nennt den Endpunkt entities nicht.' };
  const { status, wert, fehler } = await u.lies(mitParametern(endpoints.entities, parameter));
  if (status === 404) throw aufruffehler(`--${option}: ${gesucht} gibt es beim geprüften Staat nicht. Sein Verzeichnis antwortet mit Status 404.`);
  if (status !== 200) return { fehler: `Der Endpunkt entities antwortet mit ${fehler ?? `Status ${status}`}.` };
  let teilnehmer;
  try {
    teilnehmer = u.oeffne(wert?.entity, 'entity', { urheber: 'state', akte: ziel.akte }).inhalt;
    if (staatVon(teilnehmer.id) !== staat) return { fehler: `${teilnehmer.id} gehört nicht zu diesem Staat.` };
  } catch (e) {
    return { fehler: e.message };
  }
  if (teilnehmer.status !== 'active') throw aufruffehler(`--${option}: ${gesucht} ist nicht aktiv (Status ${teilnehmer.status}). Nenne einen aktiven Teilnehmer.`);
  return { teilnehmer };
}

/** Eine Adresse mit @, eine Kennung oder die Adresse des Staates selbst */
function liesAngabe(gesucht, staat, adressen) {
  const [name, ort, ...rest] = gesucht.split('@');
  if (rest.length > 0) return null;
  if (ort !== undefined) return name !== '' && adressen.includes(staatsadresse(ort)) ? { name } : null;
  if (gesucht.startsWith(`${staat}.`)) return { id: gesucht };
  return adressen.includes(staatsadresse(gesucht)) ? { id: `${staat}.state` } : null;
}
