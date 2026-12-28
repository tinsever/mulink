// Prüfung einer Beweisdatei ohne Server nach Kapitel 09, Abschnitt 3.
import { TOLERANZ, Verstoss, istVereinbar, liesZeit, pruefsumme } from './werte.mjs';
import { liesJson, ohneNull } from './json.mjs';
import { pruefeMitAkte, zerlege } from './jws.mjs';
import { pruefeAkte, vergleicheAkten } from './akte.mjs';
import { gleicheBeschreibung, neuerStand, ohneFremdeAdressen, protokollfuehrer, pruefeAufbauNachweis, pruefeAufbauSchritt, pruefeBeschreibung, pruefeNachweisImSchritt, werteAus } from './vorgang.mjs';

/**
 * Öffnet ein JWS und prüft Aufbau, Urheber, Unterschrift und Schlüssel.
 * @param {{ probleme: string[], hinweise: string[] }} melde
 * @param {{ datei: Map<string, object>, eigene: Map<string, object> }} akten geprüfte Akten aus der Datei und eigene
 * @param {(inhalt: object) => object} fuerSchema passt den Inhalt vor der Schemaprüfung an
 */
function oeffne(jws, art, urheber, akten, spez, { probleme, hinweise }, wo, fuerSchema = (w) => w) {
  let teile;
  try {
    teile = zerlege(jws, `mulink-${art}+jws`);
  } catch (e) {
    probleme.push(`${wo}: ${e.message}`);
    return null;
  }
  const inhalt = ohneNull(teile.inhalt);
  if (!istVereinbar(inhalt.mulink)) probleme.push(`${wo}: Die Version ${inhalt.mulink} ist nicht vereinbar.`);
  const { definition: _definition, ...ohneBeschreibung } = inhalt;
  probleme.push(...spez.schemata.pruefe(art, fuerSchema(ohneBeschreibung)).map((v) => `${wo}: ${v}`));
  if (inhalt[urheber] !== teile.staat) probleme.push(`${wo}: ${urheber} nennt ${inhalt[urheber]}, unterschrieben hat ${teile.staat}.`);
  const akte = akten.datei.get(teile.staat);
  if (!akte) probleme.push(`${wo}: Die Schlüsselakte von ${teile.staat} fehlt in der Datei.`);
  else {
    try {
      pruefeMitAkte(teile, akte, liesZeit(inhalt.time), false);
      if (widerrufAus(akten, teile) !== null) hinweise.push(`${wo}: Der Schlüssel ${teile.kopf.kid} wurde später widerrufen. Allein mit ihm ist nichts bewiesen.`);
    } catch (e) {
      probleme.push(`${wo}: ${e.message}`);
    }
  }
  return { teile, inhalt };
}

/** Zeitpunkt des Widerrufs nach der Akte aus der Datei oder nach der eigenen, null ohne Widerruf (Schritt 3, Nr. 3 und 4) */
function widerrufAus({ datei, eigene }, { staat, schluessel }) {
  const zeiten = [datei, eigene].map((akten) => akten.get(staat)?.schluessel.get(schluessel)).filter((k) => k?.status === 'revoked').map((k) => k.widerruf);
  return zeiten.length > 0 ? Math.min(...zeiten) : null;
}

/**
 * @param {string} text Inhalt der Datei
 * @param {{ bekannt?: Map<string, string[]>, vorbereitenNachweis?: (c: object) => object }} [o]
 *   die eigenen Schlüsselakten bekannter Staaten und die Anpassung von Nachweisen im örtlichen Test
 */
export function pruefeBeleg(text, spez, { bekannt = new Map(), vorbereitenNachweis = (w) => w } = {}) {
  const schritte = [];
  const schritt = (id, titel, regel) => {
    const s = { id, titel, regel, probleme: [], hinweise: [] };
    schritte.push(s);
    return s;
  };
  const inhalt = [];
  const form = schritt('form', 'Form der Datei', '09, Abschnitt 3, Schritt 1');
  let datei;
  try {
    const gelesen = liesJson(text);
    datei = ohneNull(gelesen.wert);
    form.hinweise.push(...gelesen.maengel);
    form.probleme.push(...spez.schemata.pruefe('evidence', datei).filter((v) => !v.startsWith('definition')));
  } catch (e) {
    form.probleme.push(`Die Datei ist kein lesbares JSON: ${e.message}`);
  }
  if (!Array.isArray(datei?.entries) || typeof datei.keyLogs !== 'object' || Array.isArray(datei.keyLogs) || !Array.isArray(datei.receipts)) {
    if (form.probleme.length === 0) form.probleme.push('entries, keyLogs oder receipts fehlt.');
    return ergebnis(schritte, inhalt, datei);
  }

  const akten = new Map();
  const eigene = new Map([...bekannt].map(([staat, liste]) => [staat, pruefeAkte(liste, staat)]));
  const aktenschritt = schritt('schluesselakten', `${Object.keys(datei.keyLogs).length} Schlüsselakten`, '09, Abschnitt 3, Schritt 2');
  for (const [staat, liste] of Object.entries(datei.keyLogs)) {
    try {
      akten.set(staat, pruefeAkte(liste, staat));
      if (!bekannt.has(staat)) aktenschritt.hinweise.push(`${staat}: Die Kennung ist geprüft, der Name nicht.`);
      else if (vergleicheAkten(bekannt.get(staat), liste) === 'widerspruch') aktenschritt.probleme.push(`${staat}: Die Akte widerspricht der bekannten.`);
    } catch (e) {
      aktenschritt.probleme.push(`${staat}: ${e.message}`);
    }
  }

  const unterschriften = schritt('unterschriften', 'Unterschriften aller Einträge, Schritte, Nachrichten und Quittungen', '09, Abschnitt 3, Schritt 3');
  const oeffneHier = (jws, art, urheber, wo, fuerSchema) => oeffne(jws, art, urheber, { datei: akten, eigene }, spez, unterschriften, wo, fuerSchema);
  const eintraege = datei.entries.map((jws, n) => {
    const e = oeffneHier(jws, 'entry', 'host', `Eintrag ${n + 1}`);
    return { eintrag: e, schritt: e && oeffneHier(e.inhalt.step, 'step', 'author', `Schritt in Eintrag ${n + 1}`, (s) => ohneFremdeAdressen(s, e.inhalt.host)), digest: typeof jws === 'string' ? pruefsumme(jws) : '' };
  });
  // Ein Schritt eines widerrufenen Schlüssels zählt nur, wenn er bis zum Widerruf im Protokoll stand (09, Schritt 3, Nr. 3; 02, Abschnitt 5).
  eintraege.forEach(({ eintrag, schritt: s }, n) => {
    const widerruf = s && widerrufAus({ datei: akten, eigene }, s.teile);
    if (widerruf !== null && !(liesZeit(eintrag.inhalt.time) <= widerruf + TOLERANZ)) unterschriften.probleme.push(`Schritt in Eintrag ${n + 1}: Der Eintrag entstand erst nach dem Widerruf des Schlüssels ${s.teile.kopf.kid}.`);
  });
  const paare = datei.receipts.map((p, n) => ({ nachricht: oeffneHier(p?.message, 'message', 'from', `Nachricht ${n + 1}`), quittung: oeffneHier(p?.receipt, 'receipt', 'from', `Quittung ${n + 1}`), digest: typeof p?.message === 'string' ? pruefsumme(p.message) : '' }));

  const lesbar = eintraege.every((e) => e.eintrag && e.schritt);
  if (eintraege.length > 0) {
    const kette = schritt('kette', `Kette aus ${eintraege.length} Einträgen`, '09, Abschnitt 3, Schritt 4');
    const rechnen = schritt('nachrechnen', 'Nachrechnen aller Schritte', '09, Abschnitt 3, Schritt 5');
    if (!lesbar) {
      kette.probleme.push('Nicht alle Einträge lassen sich lesen.');
      rechnen.probleme.push('Nicht alle Einträge lassen sich lesen.');
    } else {
      pruefeKette(datei, eintraege, kette);
      rechneNach(datei, eintraege, akten, spez, kette, rechnen, inhalt, vorbereitenNachweis);
    }
  }

  let zugestellt = 0;
  if (paare.length > 0) {
    const quittungen = schritt('quittungen', `${paare.length} Quittungen`, '09, Abschnitt 3, Schritt 6');
    paare.forEach(({ nachricht, quittung, digest }, n) => {
      const wo = `Quittung ${n + 1}`;
      if (!nachricht || !quittung) return quittungen.probleme.push(`${wo}: Das Paar lässt sich nicht lesen.`);
      const q = quittung.inhalt;
      const m = nachricht.inhalt;
      if (q.digest !== digest) quittungen.probleme.push(`${wo}: digest ist nicht die Prüfsumme der Nachricht.`);
      if (q.message !== m.id) quittungen.probleme.push(`${wo}: message ist nicht die Kennung der Nachricht.`);
      if (q.from !== m.to || q.to !== m.from) quittungen.probleme.push(`${wo}: Absender und Empfänger passen nicht zusammen.`);
      if (q.status === 'accepted') zugestellt++;
      else quittungen.hinweise.push(`${wo}: Der Empfänger hat abgelehnt (${q.error?.code}). Das belegt keine Zustellung.`);
      inhalt.push(`Nachricht ${m.type} von ${m.from} an ${m.to}, ${m.time}: ${q.status === 'accepted' ? 'angenommen' : 'abgelehnt'}`);
      return undefined;
    });
  }
  const etwas = schritt('inhalt', 'Mindestens ein Eintrag oder eine angenommene Zustellung', '09, Abschnitt 3, Ergebnis');
  if (eintraege.length === 0 && zugestellt === 0) etwas.probleme.push('Der Beleg enthält weder einen Eintrag noch eine angenommene Zustellung.');
  return ergebnis(schritte, inhalt, datei);
}

const ergebnis = (schritte, inhalt, datei) => ({ gueltig: schritte.every((s) => s.probleme.length === 0), schritte, inhalt, datei });

function pruefeKette(datei, eintraege, kette) {
  const erster = eintraege[0];
  eintraege.forEach(({ eintrag, schritt: s }, n) => {
    const e = eintrag.inhalt;
    const wo = `Eintrag ${n + 1}`;
    if (e.seq !== n + 1) kette.probleme.push(`${wo}: seq ist ${e.seq}.`);
    if ((e.prev ?? null) !== (n === 0 ? null : eintraege[n - 1].digest)) kette.probleme.push(`${wo}: prev ist nicht die Prüfsumme des vorigen Eintrags.`);
    if (e.case !== datei.case || s.inhalt.case !== e.case) kette.probleme.push(`${wo}: case ist nicht überall gleich.`);
    if (e.type !== s.inhalt.type || e.version !== s.inhalt.version) kette.probleme.push(`${wo}: type oder version weicht vom Schritt ab.`);
    if (e.type !== erster.eintrag.inhalt.type || e.version !== erster.eintrag.inhalt.version) kette.probleme.push(`${wo}: Die Vorgangsart wechselt.`);
    if (e.host !== erster.eintrag.inhalt.host) kette.probleme.push(`${wo}: Der Protokollführer wechselt.`);
  });
  if (erster.schritt.inhalt.action !== 'open') kette.probleme.push('Der erste Schritt ist nicht open.');
  if (datei.type !== erster.eintrag.inhalt.type) kette.hinweise.push('type der Datei weicht von den Einträgen ab. Die Angabe der Datei ist unbestätigt.');
}

/** Wählt die Fassung der Vorgangsart nach Schritt 5. */
export function waehleArt(ersterSchritt, beigelegt, spez, melde) {
  const { type, version, definition } = ersterSchritt;
  const fremd = type.includes(':');
  const eigene = fremd ? undefined : spez.arten.get(`${type}@${version}`);
  if (eigene) {
    if (beigelegt && !gleicheBeschreibung(beigelegt, eigene)) melde('hinweis', 'definition weicht von der Fassung des Standards ab. Es zählt die des Standards.');
    return eigene;
  }
  const art = fremd ? definition : beigelegt;
  if (!art) {
    melde('problem', `Die Vorgangsart ${type}, Version ${version}, ist nicht bekannt und liegt nicht bei.`);
    return null;
  }
  const verstoesse = pruefeBeschreibung(art, spez.schemata);
  if (verstoesse.length > 0 || art.type !== type || art.version !== version) {
    melde('problem', `Die Beschreibung der Vorgangsart ist ungültig. ${verstoesse.join(' ')}`);
    return null;
  }
  if (!fremd) melde('hinweis', `Die Vorgangsart ${type}, Version ${version}, ist hier nicht bekannt. Es zählt die Fassung aus der Datei.`);
  return art;
}

function rechneNach(datei, eintraege, akten, spez, kette, rechnen, inhalt, vorbereitenNachweis) {
  const erster = eintraege[0];
  const art = waehleArt(erster.schritt.inhalt, datei.definition, spez, (was, text) => rechnen[was === 'problem' ? 'probleme' : 'hinweise'].push(text));
  if (!art) return;
  if (erster.schritt.inhalt.action === 'open' && protokollfuehrer(art, erster.schritt.inhalt) !== erster.eintrag.inhalt.host) kette.probleme.push('host ist nicht der Protokollführer dieses Vorgangs.');
  let stand = neuerStand();
  for (const [n, { eintrag, schritt: s, digest }] of eintraege.entries()) {
    const wo = `Eintrag ${n + 1}`;
    try {
      const aufbau = pruefeAufbauSchritt(s.inhalt);
      if (aufbau !== null) throw new Verstoss('invalid_data', aufbau);
      stand = werteAus(stand, art, s.inhalt);
      if (stand.zustand !== eintrag.inhalt.status) rechnen.probleme.push(`${wo}: status ist ${eintrag.inhalt.status}, nachgerechnet ${stand.zustand}.`);
      const aktion = art.actions[s.inhalt.action];
      if (aktion.issues) rechnen.probleme.push(...pruefeNachweisUnterschrift(aktion, s.inhalt, stand.beteiligte, akten.get(s.inhalt.author), spez, vorbereitenNachweis).map((v) => `${wo}: Nachweis: ${v}`));
    } catch (e) {
      rechnen.probleme.push(`${wo}: ${e.message}`);
      return;
    }
    stand.kopf = { seq: eintrag.inhalt.seq, digest };
    const wer = s.inhalt.actor;
    inhalt.push(`${n + 1}. ${eintrag.inhalt.time} ${art.actions[s.inhalt.action].title}, ${wer.name}${wer.office ? ` (${wer.office})` : ''}, Zustand ${eintrag.inhalt.status}`);
  }
}

export function pruefeNachweisUnterschrift(aktion, schritt, beteiligte, akte, spez, vorbereitenNachweis = (w) => w) {
  let teile;
  try {
    teile = zerlege(schritt.data.credential, 'mulink-credential+jws');
  } catch (e) {
    return [e.message];
  }
  const c = ohneNull(teile.inhalt);
  const verstoesse = [...pruefeAufbauNachweis(vorbereitenNachweis(c), spez.schemata), ...pruefeNachweisImSchritt(aktion, schritt, c, beteiligte)];
  if (teile.staat !== schritt.author) verstoesse.push('Der Unterzeichner ist nicht der Verfasser.');
  if (akte && verstoesse.length === 0) {
    try {
      pruefeMitAkte(teile, akte, liesZeit(c.issuedAt), false);
    } catch (e) {
      if (e.code !== 'unknown_key') verstoesse.push(e.message);
    }
  }
  return verstoesse;
}

/** Zwei gültige Belege zum selben Vorgang (Abschnitt 4) */
export function vergleicheBelege(a, b) {
  if (a.case !== b.case || a.case === undefined) return { art: 'verschieden', text: 'Die Belege betreffen verschiedene Vorgänge.' };
  const n = Math.min(a.entries.length, b.entries.length);
  for (let i = 0; i < n; i++) {
    if (a.entries[i] !== b.entries[i]) return { art: 'widerspruch', text: `Zu Nummer ${i + 1} gibt es zwei unterschriebene Fassungen. Beide Dateien zusammen beweisen das.` };
  }
  if (a.entries.length === b.entries.length) return { art: 'gleich', text: 'Beide Belege enthalten dieselben Einträge.' };
  return { art: 'laenger', text: `Der ${a.entries.length > b.entries.length ? 'erste' : 'zweite'} Beleg ist neuer. Der andere ist ein Anfang davon.` };
}
