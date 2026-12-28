// Kapitel 09: Belege prüfen, ganz ohne Verbindung.
import { ANFANG, auswerten, beschreibungPruefen, protokollfuehrer } from './auswertung.mjs';
import { aktePruefen, fortsetzung, lesen, pruefen, TYP } from './jws.mjs';
import { feld, gleich, istObjekt, ohne, TOLERANZ, VERSION, zeit } from './werte.mjs';

/**
 * Prüft eine Beweisdatei. `arten` sind die eigenen Beschreibungen des Standards nach Namen,
 * `bekannt(staat)` liefert die eigene Kopie einer Schlüsselakte oder undefined.
 * Ergebnis: { gueltig, probleme, hinweise, schritte, nachrichten }
 */
export function belegPruefen(datei, { arten, schemas, bekannt = () => undefined }) {
  const ergebnis = { gueltig: false, probleme: [], hinweise: [], schritte: [], nachrichten: [] };
  const { probleme, hinweise } = ergebnis;
  const versuch = (ort, tun) => {
    try {
      return tun();
    } catch (fehler) {
      probleme.push(`${ort}: ${fehler.message}`);
    }
  };

  // Schritt 1: Form
  if (!istObjekt(datei) || datei.kind !== 'evidence' || !VERSION.test(datei.mulink) || !Array.isArray(datei.entries) || !istObjekt(datei.keyLogs)) {
    probleme.push('Das ist keine Beweisdatei.');
    return ergebnis;
  }

  // Schritt 2: Schlüsselakten
  const akten = {};
  for (const [staat, akte] of Object.entries(datei.keyLogs)) {
    versuch(`Schlüsselakte ${staat}`, () => {
      akten[staat] = aktePruefen(akte, staat, schemas);
      const eigene = bekannt(staat);
      if (!eigene) hinweise.push(`${staat} ist hier unbekannt. Die Kennung ist geprüft, der Name nicht.`);
      else {
        fortsetzung(eigene, akte);
        if (eigene.length > akte.length) akten[staat].spaeter = aktePruefen(eigene, staat, schemas).schluessel;
      }
    });
  }

  // Schritt 3: Unterschriften
  const unterschrift = (ort, jws, typ, schema, urheber, eingetragen) =>
    versuch(ort, () => {
      const g = lesen(jws, typ);
      const verstoss = schemas.fehler(schema, g.inhalt);
      if (verstoss) throw new Error(`${verstoss.feld} ${verstoss.text}.`);
      if (g.inhalt[urheber] !== g.staat) throw new Error('Unterschrieben hat ein anderer Staat als angegeben.');
      const akte = feld(akten, g.staat);
      if (!akte) throw new Error(`Die Schlüsselakte von ${g.staat} fehlt oder ist ungültig.`);
      // Den Widerruf kennt vielleicht nur die eigene, längere Akte.
      const widerrufen = pruefen(g, akte, g.inhalt.time, false) ?? akte.spaeter?.find((s) => s.kid === g.schluessel)?.widerrufen ?? null;
      // Ein Schritt mit einem widerrufenen Schlüssel zählt nur, wenn er bald nach dem Widerruf im Protokoll stand (02, Abschnitt 5).
      if (eingetragen && widerrufen !== null && zeit(eingetragen) > widerrufen + TOLERANZ) throw new Error('Der Schritt kam erst nach dem Widerruf seines Schlüssels ins Protokoll.');
      if (widerrufen !== null) hinweise.push(`${ort}: Der Schlüssel ${g.schluessel} wurde später widerrufen. Allein mit ihm ist nichts bewiesen.`);
      return g;
    });

  // Schritte 4 und 5: Kette und Nachrechnen
  let art;
  let stand = ANFANG;
  let host;
  datei.entries.forEach((jws, i) => {
    const ort = `Eintrag ${i + 1}`;
    const e = unterschrift(ort, jws, TYP.eintrag, 'entry', 'host');
    const s = e && unterschrift(`Schritt in ${ort}`, e.inhalt.step, TYP.schritt, 'step', 'author', e.inhalt.time);
    if (!s) return void (stand = null);
    const eintrag = e.inhalt;
    const schritt = s.inhalt;
    ergebnis.schritte.push({ eintrag, schritt });
    if (i === 0) {
      art = versuch(ort, () => fassung(schritt, datei.definition, { arten, schemas, hinweise }));
      host = art && protokollfuehrer(art, schritt);
      if (schritt.action !== 'open') probleme.push(`${ort}: Der erste Schritt muss den Vorgang eröffnen.`);
    }
    if (eintrag.seq !== i + 1) probleme.push(`${ort}: Die Nummer ${eintrag.seq} passt nicht in die Reihe.`);
    if (stand && eintrag.prev !== stand.kopf) probleme.push(`${ort}: Der Eintrag schließt nicht an den vorigen an.`);
    if (eintrag.case !== datei.case || schritt.case !== datei.case) probleme.push(`${ort}: Der Eintrag gehört zu einem anderen Vorgang.`);
    if (eintrag.type !== schritt.type || eintrag.version !== schritt.version || (art && (eintrag.type !== art.type || eintrag.version !== art.version))) {
      probleme.push(`${ort}: Die Vorgangsart stimmt nicht überein.`);
    }
    if (eintrag.host !== host) probleme.push(`${ort}: Dieser Staat führt das Protokoll nicht.`);
    if (!art || !stand) return void (stand = null);
    const neu = versuch(ort, () => auswerten(art, stand, schritt));
    if (neu && neu.zustand !== eintrag.status) probleme.push(`${ort}: Der Zustand müsste ${neu.zustand} sein und nicht ${eintrag.status}.`);
    stand = neu ? { ...neu, nr: i + 1, kopf: e.digest } : null;
  });
  if (stand?.nr) ergebnis.stand = stand;

  // Schritt 6: Quittungen
  let zugestellt = 0;
  if (!Array.isArray(datei.receipts)) probleme.push('Die Liste der Quittungen fehlt.');
  else datei.receipts.forEach((paar, i) => {
    const n = unterschrift(`Nachricht ${i + 1}`, paar?.message, TYP.nachricht, 'message', 'from');
    const q = unterschrift(`Quittung ${i + 1}`, paar?.receipt, TYP.quittung, 'receipt', 'from');
    if (!n || !q) return;
    if (q.inhalt.digest !== n.digest || q.inhalt.message !== n.inhalt.id) probleme.push(`Quittung ${i + 1}: Sie gehört zu einer anderen Nachricht.`);
    if (q.inhalt.from !== n.inhalt.to || q.inhalt.to !== n.inhalt.from) probleme.push(`Quittung ${i + 1}: Absender und Empfänger passen nicht.`);
    if (q.inhalt.status === 'accepted') zugestellt++;
    else hinweise.push(`Quittung ${i + 1}: Der Empfänger hat abgelehnt (${q.inhalt.error?.code}).`);
    ergebnis.nachrichten.push({ nachricht: n.inhalt, quittung: q.inhalt });
  });

  if (!datei.entries.length && !zugestellt) probleme.push('Der Beleg enthält weder einen Eintrag noch eine angenommene Zustellung.');
  ergebnis.gueltig = probleme.length === 0;
  return ergebnis;
}

/** Welche Beschreibung gilt? Kapitel 09, Abschnitt 3, Schritt 5. */
function fassung(schritt, mitgeliefert, { arten, schemas, hinweise }) {
  if (schritt.type.includes(':')) return beschreibungPruefen(schritt.definition, schemas);
  const eigene = feld(arten, schritt.type);
  if (eigene?.version === schritt.version) {
    if (mitgeliefert && !gleich(ohne(mitgeliefert, '$schema'), ohne(eigene, '$schema'))) {
      hinweise.push('Die mitgelieferte Beschreibung weicht von der eigenen ab. Gerechnet wurde mit der eigenen.');
    }
    return eigene;
  }
  if (!mitgeliefert) throw new Error(`Die Vorgangsart ${schritt.type} ist unbekannt.`);
  hinweise.push(`Die Vorgangsart ${schritt.type} ist hier unbekannt. Gerechnet wurde mit der Beschreibung aus der Datei.`);
  return beschreibungPruefen(mitgeliefert, schemas);
}
