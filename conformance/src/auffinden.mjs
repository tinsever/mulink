// Vom Namen zum Staat: Hostdokument, Profil und Auffinden nach Kapitel 03, Abschnitte 1 bis 3.
import { Verstoss, istVereinbar, liesZeit } from './werte.mjs';
import { liesJson, liesUtf8, ohneNull } from './json.mjs';
import { pruefeMitAkte, zerlege } from './jws.mjs';
import { pruefeAkte, vergleicheAkten } from './akte.mjs';

/** Kandidaten für das Hostdokument, in der Reihenfolge aus Abschnitt 3, Schritt 1 */
export function kandidaten(adresse) {
  const [host, ...pfad] = adresse.split('/');
  const orte = [host];
  if (pfad.length > 0) orte.push(adresse);
  if (pfad.length > 1) orte.push([host, ...pfad.slice(0, -1)].join('/'));
  return orte;
}

/** Wählt den Eintrag zur gesuchten Adresse (Schritt 2). */
export function waehleEintrag(dokument, adresse, ort) {
  const genau = dokument.states.find((s) => s.address === adresse);
  if (genau) return genau;
  if (ort !== adresse) return undefined;
  return dokument.states.find((s) => s.default === true) ?? (dokument.states.length === 1 ? dokument.states[0] : undefined);
}

/**
 * Prüft ein Profil nach Abschnitt 2, Punkte 1 bis 4.
 * @param {(wert: object) => object} vorbereiten passt den Inhalt vor dem Schema an, etwa http:// im örtlichen Test
 */
export function pruefeProfil(jws, { schemata, frisch = true, vorbereiten = (w) => w } = {}) {
  const teile = zerlege(jws, 'mulink-profile+jws');
  const profil = ohneNull(teile.inhalt);
  if (!istVereinbar(profil.mulink)) throw new Verstoss('unsupported', 'Die Version des Profils ist nicht vereinbar.');
  const akte = pruefeAkte(profil.keyLog, profil.id);
  pruefeMitAkte(teile, akte, liesZeit(profil.time), frisch);
  const verstoesse = schemata.pruefe('profile', vorbereiten(profil));
  if (verstoesse.length > 0) throw new Verstoss('invalid_data', `Profil: ${verstoesse.join(' ')}`);
  return { jws, teile, profil, akte };
}

/** Punkte 5 und 6: Setzt das neue Profil das bekannte fort? Liefert das Profil, das ab jetzt gilt. */
export function fortsetzung(bekannt, neu) {
  const vergleich = vergleicheAkten(bekannt.akte.liste, neu.akte.liste);
  if (vergleich === 'widerspruch') throw new Verstoss('conflict', 'Die Schlüsselakte widerspricht der bekannten.');
  if (vergleich === 'veraltet' || (vergleich === 'gleich' && neu.profil.revision < bekannt.profil.revision)) return bekannt;
  return neu;
}

/** Für den örtlichen Test: behandelt http-Adressen eines Profils vor der Schemaprüfung wie https (03, Abschnitt 7). */
export function alsHttps(profil) {
  const s = (w) => (typeof w === 'string' ? w.replace(/^http:\/\//, 'https://') : w);
  const istObjekt = (w) => typeof w === 'object' && w !== null && !Array.isArray(w);
  return {
    ...profil, ...(profil.website ? { website: s(profil.website) } : {}), ...(profil.flag ? { flag: s(profil.flag) } : {}),
    endpoints: istObjekt(profil.endpoints) ? Object.fromEntries(Object.entries(profil.endpoints).map(([k, w]) => [k, s(w)])) : profil.endpoints,
    capabilities: Array.isArray(profil.capabilities) ? profil.capabilities.map((f) => (f?.definition ? { ...f, definition: s(f.definition) } : f)) : profil.capabilities,
  };
}

/** Dasselbe für ein flaches Dokument, etwa die statusUrl eines Nachweises */
export const felderAlsHttps = (inhalt) => Object.fromEntries(Object.entries(inhalt).map(([k, w]) => [k, typeof w === 'string' ? w.replace(/^http:\/\//, 'https://') : w]));

export function liesHostdokument(text, schemata) {
  const { wert } = liesJson(text);
  const verstoesse = schemata.pruefe('host-document', wert);
  if (verstoesse.length > 0) throw new Verstoss('invalid_data', verstoesse.join(' '));
  return wert;
}

/**
 * Löst eine Adresse auf, Schritte 1 bis 4 ohne den Umweg über successor.
 * @param {(ort: string) => Promise<{status: number, bytes: Buffer}|null>} hole ruft das Hostdokument an einem Ort ab
 * @param {string|null} erwartet beim Umweg nach Schritt 4: Kennung des Staates, der sich dort melden muss
 */
export async function findeStaat(adresse, hole, optionen, erwartet = null) {
  let letzter = null;
  for (const ort of kandidaten(adresse)) {
    const antwort = await hole(ort);
    if (antwort?.status !== 200) continue;
    let eintrag;
    try {
      eintrag = waehleEintrag(liesHostdokument(liesUtf8(antwort.bytes), optionen.schemata), adresse, ort);
      if (!eintrag) {
        if (ort === adresse) letzter = new Verstoss('unavailable', 'Das Hostdokument führt dort keinen Staat.');
        continue;
      }
      const gefunden = pruefeProfil(eintrag.profile, optionen);
      if (erwartet !== null && gefunden.profil.id !== erwartet) throw new Verstoss('conflict', 'Unter der Adresse aus dem Profil meldet sich ein anderer Staat.');
      if (gefunden.profil.address === adresse) return gefunden;
      if (erwartet !== null) continue;
      return await findeStaat(gefunden.profil.address, hole, optionen, gefunden.profil.id);
    } catch (e) {
      if (e.code === 'conflict') throw e;
      letzter = e;
    }
  }
  throw new Verstoss('unavailable', `Unter ${adresse} meldet sich kein Staat.${letzter ? ` ${letzter.message}` : ''}`);
}
