// Was ein Staat jedem zeigt: Hostdokument, Profil, Schlüsselakte und Leseendpunkte.
import { gleich, istStaatsadresse, liesZeit, schreibZeit, staatVon, uuid } from '../werte.mjs';
import { liesJson, liesUtf8 } from '../json.mjs';
import { zerlege } from '../jws.mjs';
import { pruefeAkte } from '../akte.mjs';
import { kandidaten, liesHostdokument, pruefeProfil, waehleEintrag } from '../auffinden.mjs';
import { gleicheBeschreibung, pruefeBeschreibung } from '../vorgang.mjs';
import { hole, mitParametern } from '../http.mjs';
import { pruefeAnerkennung } from '../umgebung.mjs';

/** Felder, die auf Konten, Geräte oder den Spieler hinweisen (07, Abschnitt 2) */
const PRIVAT = /^(accounts?|users?|user_?id|user_?name|login|e?_?mail_?address|email|ip|ip_?address|password|last_?login|session|konto|benutzer|kennwort|owner|player_?id|figures|characters)$/i;

export function privateFelder(wert, pfad = '') {
  if (typeof wert !== 'object' || wert === null) return [];
  return Object.entries(wert).flatMap(([k, w]) => {
    const hier = pfad === '' ? k : `${pfad}.${k}`;
    return [...(!Array.isArray(wert) && PRIVAT.test(k) ? [hier] : []), ...privateFelder(w, hier)];
  });
}

const kann = (u, id) => u.ziel.profil.capabilities.some((f) => f.id === id);

/** @returns {Promise<boolean>} ob ein gültiges Profil da ist. Ohne Profil lässt sich nichts weiter prüfen. */
export async function pruefeProfilUndHost(u) {
  const { bericht: b } = u;
  b.gruppe('Hostdokument, Profil und Schlüsselakte');
  let fund = null;
  await b.pruefe('host.dokument', 'Unter einem der vorgesehenen Orte liegt ein Hostdokument mit Status 200', '03, Abschnitte 1 und 3', async (p) => {
    const versuche = [];
    for (const ort of kandidaten(u.adresse)) {
      const url = `${u.schema}://${ort}/.well-known/mulink.json`;
      const antwort = await hole(url);
      if (antwort.status !== 200) {
        versuche.push(`${url}: ${antwort.fehler ?? `Status ${antwort.status}`}`);
        continue;
      }
      try {
        const dokument = liesHostdokument(liesUtf8(antwort.bytes), u.spez.schemata);
        const eintrag = waehleEintrag(dokument, u.adresse, ort);
        if (eintrag) {
          fund = { url, antwort, dokument, eintrag, ort };
          return;
        }
        versuche.push(`${url}: Kein Eintrag passt zu ${u.adresse}.`);
      } catch (e) {
        versuche.push(`${url}: ${e.message}`);
      }
    }
    p.falsch(versuche.join(' '));
  });
  if (!fund) return false;
  const { antwort, dokument, eintrag } = fund;

  await b.pruefe('host.standard', 'Höchstens ein Eintrag hat default: true, keine Kennung und keine Adresse steht doppelt da', '03, Abschnitt 1', (p) => {
    p.wahr(dokument.states.filter((s) => s.default === true).length <= 1, 'Mehrere Einträge haben default: true.');
    for (const feld of ['id', 'address']) p.wahr(new Set(dokument.states.map((s) => s[feld])).size === dokument.states.length, `Ein Wert von ${feld} kommt mehrfach vor.`);
  });
  await b.pruefe('host.koepfe', 'Kopfzeilen des Hostdokuments: Content-Type, Access-Control-Allow-Origin, Cache-Control', '03, Abschnitt 1', (p) => {
    const falsch = [];
    if (!/^application\/json\b/.test(antwort.koepfe['content-type'] ?? '')) falsch.push(`Content-Type ist ${antwort.koepfe['content-type'] ?? 'nicht gesetzt'}.`);
    if (antwort.koepfe['access-control-allow-origin'] !== '*') falsch.push(`Access-Control-Allow-Origin ist ${antwort.koepfe['access-control-allow-origin'] ?? 'nicht gesetzt'}.`);
    const frist = /\bmax-age=(\d+)/.exec(antwort.koepfe['cache-control'] ?? '');
    if (!frist || !/\bpublic\b/.test(antwort.koepfe['cache-control'])) falsch.push(`Cache-Control ist ${antwort.koepfe['cache-control'] ?? 'nicht gesetzt'}, vorgesehen ist public, max-age=60.`);
    else if (+frist[1] > 300) falsch.push(`max-age ist ${frist[1]} und damit länger als 300 Sekunden.`);
    p.leer(falsch, 'Abweichungen');
  }, { soll: true });

  let ziel = null;
  await b.pruefe('profil.gueltig', 'Profil: Typ, Schema, Schlüsselakte und frische Unterschrift', '03, Abschnitt 2, Prüfung eines Profils', (p) => {
    const roh = zerlege(eintrag.profile);
    if (u.lokal && Object.values(roh.inhalt.endpoints ?? {}).some((w) => String(w).startsWith('http://'))) p.hinweis('Endpunkte beginnen mit http://. Das ist nur im örtlichen Test erlaubt (03, Abschnitt 7).');
    ziel = pruefeProfil(eintrag.profile, { schemata: u.spez.schemata, vorbereiten: u.vorbereiten });
    p.leer(ziel.teile.maengel, 'JSON');
  });
  if (!ziel) return false;
  const { profil } = ziel;
  u.ziel = { id: profil.id, ...ziel };

  await b.pruefe('profil.adresse', 'Das Profil nennt die gesuchte Adresse in Normalform, der Eintrag nennt dieselbe Kennung und Adresse', '03, Abschnitte 1 und 3; 01, Abschnitt 4.1', async (p) => {
    p.wahr(istStaatsadresse(profil.address), `${profil.address} ist keine Staatsadresse in Normalform.`);
    p.gleich(eintrag.id, profil.id, 'id im Hostdokument');
    p.gleich(eintrag.address, profil.address, 'address im Hostdokument');
    if (profil.address !== u.adresse) {
      p.hinweis(`Gesucht war ${u.adresse}, das Profil nennt ${profil.address}.`);
      const dort = await u.finde(profil.address);
      p.gleich(dort.profil.id, profil.id, 'Kennung unter der Adresse aus dem Profil');
    }
  });
  await b.pruefe('profil.akte', 'Die Schlüsselakte ist lückenlos und beginnt mit dem Schlüssel, aus dem die Kennung folgt', '02, Abschnitt 4', (p) => {
    const akte = pruefeAkte(profil.keyLog, profil.id);
    p.wahr([...akte.schluessel.values()].some((k) => k.status === 'active'), 'Kein Betriebsschlüssel ist aktiv.');
    p.leer(profil.keyLog.flatMap((jws) => u.spez.schemata.pruefe('key-entry', zerlege(jws).inhalt)), 'Schema');
  });
  await b.pruefe('profil.schluessel', 'Das Profil ist mit einem aktiven Betriebsschlüssel unterschrieben', '03, Abschnitt 2', (p) => {
    p.gleich(ziel.akte.schluessel.get(ziel.teile.schluessel)?.status, 'active', `Status des Schlüssels ${ziel.teile.schluessel}`);
  });
  await b.pruefe('profil.zeit', 'time liegt nicht in der Zukunft', '01, Abschnitt 5; 03, Abschnitt 2', (p) => {
    const abstand = liesZeit(profil.time) - Date.now() / 1000;
    p.wahr(abstand <= 600, `time liegt ${Math.round(abstand)} Sekunden in der Zukunft.`);
  });
  await b.pruefe('profil.groesse', 'maxMessageBytes ist mindestens 4 MiB', '04, Abschnitt 8', (p) => {
    p.wahr((profil.limits?.maxMessageBytes ?? 1048576) >= 4194304, `Die Grenze ist ${profil.limits?.maxMessageBytes ?? '1048576 (Vorgabe, weil die Angabe fehlt)'}.`);
  }, { soll: true });
  await b.pruefe('profil.endpunkte', 'Zu jeder Fähigkeit nennt das Profil die nötigen Endpunkte', '07, Abschnitte 1.3, 6 und 8.2', (p) => {
    const fehlt = [];
    const braucht = (id, namen) => kann(u, id) && namen.filter((n) => !profil.endpoints[n]).forEach((n) => fehlt.push(`${n} (wegen ${id})`));
    if (profil.capabilities.length > 0 && !profil.endpoints.entities) fehlt.push('entities');
    braucht('credentials', ['status']);
    braucht('login', ['authorize', 'token', 'jwks']);
    p.wahr(fehlt.length === 0, `Es fehlen: ${fehlt.join(', ')}.`);
  });
  await b.pruefe('profil.faehigkeiten', 'Vorgangsarten mit Namensraum nennen in definition eine abrufbare, gültige Beschreibung', '03, Abschnitt 2, Fähigkeiten; 05, Abschnitt 2.6', async (p) => {
    const eigene = profil.capabilities.filter((f) => f.id.includes(':'));
    if (eigene.length === 0) p.auslassen('Der Staat nennt keine Fähigkeit mit Namensraum.');
    for (const f of eigene) {
      p.wahr(f.definition !== undefined, `${f.id} nennt keine definition.`);
      const { status, wert } = await u.lies(f.definition);
      p.gleich(status, 200, `Status von ${f.definition}`);
      const art = wert.definitions ? wert.definitions.find((d) => d.type === f.id) : wert;
      p.wahr(art?.type === f.id, `Unter ${f.definition} liegt nicht die Beschreibung von ${f.id}.`);
      p.leer(pruefeBeschreibung(art, u.spez.schemata), f.id);
    }
  });
  await b.pruefe('profil.revision', 'Ohne Änderung bleiben Revision und Inhalt des Profils gleich', '03, Abschnitt 2, revision', async (p) => {
    const { profil: zweites } = await u.finde(profil.address);
    p.wahr(zweites.revision >= profil.revision, `Die Revision fiel von ${profil.revision} auf ${zweites.revision}.`);
    if (zweites.revision !== profil.revision) return p.hinweis('Das Profil hat sich während der Prüfung geändert.');
    const { time: _a, ...x } = profil;
    const { time: _b, ...y } = zweites;
    return p.wahr(gleich(x, y), 'Der Inhalt hat sich geändert, die Revision nicht.');
  });
  return true;
}

/** Fehler eines Leseendpunkts: Status, Form und Kürzel (03, Abschnitt 7). Statt invalid_request gilt auch invalid_data (04, Abschnitt 7). */
function erwarteFehler(u, p, antwort, status, code) {
  const auch = code === 'invalid_request' && antwort.wert?.error?.code === 'invalid_data';
  if (!auch) p.gleich(antwort.wert?.error?.code, code, 'Kürzel');
  p.gleich(antwort.status, auch ? 422 : status, 'HTTP-Status');
  p.leer(u.spez.schemata.pruefe('responses#error', antwort.wert), 'Form des Fehlers');
}

export async function pruefeLeseendpunkte(u) {
  const { bericht: b, spez } = u;
  const { profil, akte } = u.ziel;
  const e = profil.endpoints;
  const seiten = [];
  const lies = async (url) => {
    const antwort = await u.lies(url);
    seiten.push([url, antwort]);
    return antwort;
  };

  b.gruppe('Teilnehmer');
  if (!e.entities) b.lasseAus([['teilnehmer', 'Endpunkt entities', '07, Abschnitt 1.3']], 'Das Profil nennt den Endpunkt nicht.');
  else {
    const pruefeEinen = (jws) => {
      const { inhalt } = u.oeffne(jws, 'entity', { urheber: 'state' });
      if (staatVon(inhalt.id) !== profil.id) throw new Error(`${inhalt.id} gehört nicht zu diesem Staat.`);
      return inhalt;
    };
    const selbst = await b.pruefe('teilnehmer.staat', 'Der Staat selbst ist als Teilnehmer abrufbar, unterschrieben und von der Art state', '07, Abschnitte 1.1 und 1.3; 01, Abschnitt 3', async (p) => {
      const { status, wert } = await lies(mitParametern(e.entities, { id: `${profil.id}.state` }));
      p.gleich(status, 200, 'HTTP-Status');
      const t = pruefeEinen(wert.entity);
      p.gleich(t.id, `${profil.id}.state`, 'id');
      p.gleich(t.kind, 'state', 'kind');
      return t;
    });
    await b.pruefe('teilnehmer.staatsname', 'Der Teilnehmer state trägt den lokalen Namen staat', '01, Abschnitt 4.2', (p) => {
      if (!selbst) p.auslassen('Der Teilnehmer fehlt.');
      p.gleich(selbst.address, `staat@${profil.address}`, 'address');
    }, { soll: true });
    await b.pruefe('teilnehmer.name', 'Suche mit dem lokalen Namen liefert denselben Teilnehmer', '07, Abschnitt 1.3', async (p) => {
      if (!selbst) p.auslassen('Der Teilnehmer fehlt.');
      const { wert } = await lies(mitParametern(e.entities, { name: selbst.address.split('@')[0] }));
      p.gleich(pruefeEinen(wert?.entity).id, selbst.id, 'id');
    });
    u.teilnehmer = await b.pruefe('teilnehmer.liste', 'Die Liste enthält nur aktive, gelistete Teilnehmer, höchstens 50 je Seite, und lässt sich durchblättern', '07, Abschnitt 1.3', async (p) => {
      const alle = [];
      let nach;
      for (let n = 0; n < 10; n++) {
        const { status, wert } = await lies(mitParametern(e.entities, nach === undefined ? {} : { after: nach }));
        p.gleich(status, 200, 'HTTP-Status');
        p.leer(spez.schemata.pruefe('responses#entities', wert), 'Form');
        p.wahr(wert.entities.length <= 50, `Eine Seite hat ${wert.entities.length} Einträge.`);
        alle.push(...wert.entities.map(pruefeEinen));
        nach = wert.next;
        if (nach === undefined) break;
      }
      const falsch = alle.filter((t) => t.status !== 'active' || t.listed !== true);
      p.wahr(falsch.length === 0, `Nicht aktiv oder nicht gelistet: ${falsch.map((t) => t.name).join(', ')}.`);
      p.wahr(new Set(alle.map((t) => t.id)).size === alle.length, 'Ein Teilnehmer steht mehrfach in der Liste.');
      return alle;
    }) ?? [];
    for (const [option, { gesucht, fehler }] of Object.entries(u.genannte)) {
      await b.pruefe(`teilnehmer.${option}`, `${gesucht} aus --${option} ist abrufbar und gültig unterschrieben`, '07, Abschnitt 1.3', (p) => p.wahr(fehler === undefined, fehler));
    }
    await b.pruefe('teilnehmer.suche', 'q sucht in Namen', '07, Abschnitt 1.3', async (p) => {
      const t = u.teilnehmer.find((x) => x.name.length > 3);
      if (!t) p.auslassen('In der Liste steht niemand.');
      const treffer = (await lies(mitParametern(e.entities, { q: t.name }))).wert.entities.map(pruefeEinen);
      p.wahr(treffer.some((x) => x.id === t.id), `Die Suche nach ${t.name} findet ${t.name} nicht.`);
      const nichts = (await lies(mitParametern(e.entities, { q: `zz${uuid()}` }))).wert.entities;
      p.gleich(nichts.length, 0, 'Treffer für einen Namen, den es nicht gibt');
    });
    await b.pruefe('teilnehmer.unbekannt', 'Unbekannte Teilnehmer ergeben not_found', '07, Abschnitt 1.3; 03, Abschnitt 7', async (p) => {
      erwarteFehler(u, p, await lies(mitParametern(e.entities, { id: `${profil.id}.gibtesnicht` })), 404, 'not_found');
      erwarteFehler(u, p, await lies(mitParametern(e.entities, { name: 'gibt.es.nicht' })), 404, 'not_found');
    });
    await b.pruefe('teilnehmer.parameter', 'Ein unbekannter Parameter wird ignoriert', '03, Abschnitt 7', async (p) => {
      const { wert } = await lies(mitParametern(e.entities, { id: `${profil.id}.state`, pruefung: '1' }));
      p.gleich(pruefeEinen(wert?.entity).id, `${profil.id}.state`, 'id');
    });
    await b.pruefe('teilnehmer.privat', 'Teilnehmerprofile enthalten keine Angaben zu Konten, Geräten oder Spielern', '07, Abschnitt 2', (p) => {
      p.leer([...new Set([selbst, ...u.teilnehmer].filter(Boolean).flatMap((t) => privateFelder(t)))], 'Verdächtige Felder');
    });
    await b.pruefe('teilnehmer.kennung', 'Lokale Teile sind zufällig und haben mindestens 80 Bit, keine fortlaufenden Nummern', '01, Abschnitt 3', (p) => {
      const lokale = u.teilnehmer.map((t) => t.id.split('.')[1]).filter((x) => x !== 'state');
      if (lokale.length === 0) p.auslassen('Außer dem Staat ist niemand gelistet.');
      const kurz = lokale.filter((x) => x.length < 16 || /^\d+$/.test(x));
      p.wahr(kurz.length === 0, `Zu kurz oder nur Ziffern: ${kurz.join(', ')}.`);
    }, { soll: true });
  }

  b.gruppe('Weitere Leseendpunkte');
  const eigeneEreignisse = async (url) => {
    const { status, wert } = await lies(url);
    if (status !== 200) throw new Error(`Status ${status} unter ${url}.`);
    const verstoesse = spez.schemata.pruefe('responses#events', wert);
    if (verstoesse.length > 0) throw new Error(verstoesse.join(' '));
    return { next: wert.next, liste: wert.events.map((jws) => u.oeffne(jws, 'event', { urheber: 'origin', frisch: false }).inhalt) };
  };
  u.liesEreignisse = (parameter = {}) => eigeneEreignisse(mitParametern(e.events, parameter));
  if (!e.events) b.lasseAus([['ereignisse.endpunkt', 'Endpunkt events', '06, Abschnitt 4', 'SOLL']], 'Das Profil nennt den Endpunkt nicht.');
  else {
    await b.pruefe('ereignisse.liste', 'events liefert eigene, öffentliche, nicht zurückgezogene Ereignisse, das neueste zuerst', '06, Abschnitt 4', async (p) => {
      const { liste } = await u.liesEreignisse({ limit: '100' });
      if (liste.length === 0) p.hinweis('Es gibt noch keine Ereignisse. Geprüft ist nur die leere Liste.');
      p.wahr(liste.every((x) => x.visibility === 'public'), 'Ein Ereignis ist nicht öffentlich.');
      p.wahr(liste.every((x, n) => n === 0 || liesZeit(liste[n - 1].time) >= liesZeit(x.time)), 'Die Reihenfolge stimmt nicht.');
      const ersetzt = new Set(liste.map((x) => x.replaces));
      p.wahr(!liste.some((x) => ersetzt.has(x.id)), 'Ein zurückgezogenes Ereignis steht noch in der Liste.');
    });
    await b.pruefe('ereignisse.blaettern', 'limit, before und topic wirken', '06, Abschnitt 4', async (p) => {
      const alle = (await u.liesEreignisse({ limit: '100' })).liste;
      if (alle.length < 2) p.auslassen('Es gibt weniger als zwei Ereignisse.');
      const erste = await u.liesEreignisse({ limit: '1' });
      p.gleich(erste.liste.length, 1, 'Anzahl bei limit=1');
      p.wahr(erste.next !== undefined, 'next fehlt, obwohl es weitere Ereignisse gibt.');
      p.gleich((await u.liesEreignisse({ limit: '1', before: erste.next })).liste[0]?.id, alle[1].id, 'Ereignis der zweiten Seite');
      const thema = alle[0].topic;
      p.wahr((await u.liesEreignisse({ topic: thema })).liste.every((x) => x.topic === thema), 'topic filtert nicht.');
      p.gleich((await u.liesEreignisse({ topic: 'pruefung.gibt-es-nicht' })).liste.length, 0, 'Treffer für ein unbekanntes Thema');
    });
  }
  if (!e.status) b.lasseAus([['status.endpunkt', 'Endpunkt status', '07, Abschnitt 6']], 'Das Profil nennt den Endpunkt nicht.');
  else {
    u.liesStatus = async (id) => {
      const { status, wert } = await lies(mitParametern(e.status, { id }));
      if (status !== 200) throw new Error(`Der Endpunkt status antwortet mit ${status}.`);
      return u.oeffne(wert.status, 'status', { zeitfeld: 'checkedAt', urheber: 'issuer' }).inhalt;
    };
    await b.pruefe('status.unbekannt', 'Eine unbekannte Nummer ergibt Status 200 und die unterschriebene Auskunft unknown', '07, Abschnitt 6', async (p) => {
      const id = uuid();
      const s = await u.liesStatus(id);
      p.gleich(s.status, 'unknown', 'status');
      p.gleich(s.credential, id, 'credential');
      p.wahr(Math.abs(liesZeit(s.checkedAt) - Date.now() / 1000) <= 600, `checkedAt ist ${s.checkedAt}.`);
    });
    await b.pruefe('status.form', 'Ist id keine UUID, ist die Antwort invalid_request', '07, Abschnitt 6', async (p) => {
      for (const id of ['1', 'A40E8459-6AB2-898E-A079-B52AC9CF293C', "' OR 1=1"]) erwarteFehler(u, p, await lies(mitParametern(e.status, { id })), 400, 'invalid_request');
      erwarteFehler(u, p, await lies(e.status), 400, 'invalid_request');
    });
  }
  if (!e.services) b.lasseAus([['services', 'Endpunkt services', '03, Abschnitt 9']], 'Das Profil nennt den freiwilligen Endpunkt nicht.');
  else {
    await b.pruefe('services', 'services: Form und Zuständigkeit', '03, Abschnitt 9', async (p) => {
      const { status, wert } = await lies(e.services);
      p.gleich(status, 200, 'HTTP-Status');
      p.leer(spez.schemata.pruefe('responses#services', wert), 'Form');
      p.wahr(wert.services.every((s) => staatVon(s.institution.id) === profil.id), 'Eine Leistung gehört zu einem anderen Staat.');
      u.leistungen = wert.services;
    });
  }
  if (!e.registers) b.lasseAus([['registers', 'Endpunkt registers', '03, Abschnitt 9']], 'Das Profil nennt den freiwilligen Endpunkt nicht.');
  else {
    await b.pruefe('registers', 'registers: Übersicht, Seiten und unbekanntes Register', '03, Abschnitt 9', async (p) => {
      const { status, wert } = await lies(e.registers);
      p.gleich(status, 200, 'HTTP-Status');
      p.leer(spez.schemata.pruefe('responses#registers', wert), 'Form der Übersicht');
      for (const r of wert.registers.slice(0, 5)) {
        const seite = await lies(mitParametern(e.registers, { register: r.id }));
        p.gleich(seite.status, 200, `Status des Registers ${r.id}`);
        p.leer(spez.schemata.pruefe('responses#register', seite.wert), `Form des Registers ${r.id}`);
      }
      erwarteFehler(u, p, await lies(mitParametern(e.registers, { register: 'gibt-es-nicht' })), 404, 'not_found');
    });
  }
  if (!e.definitions) b.lasseAus([['definitions', 'Endpunkt definitions', '03, Abschnitt 9']], 'Das Profil nennt den freiwilligen Endpunkt nicht.');
  else {
    await b.pruefe('definitions', 'definitions: Vorgangsarten des Standards sind unverändert, eigene sind gültig', '03, Abschnitt 9; 05, Abschnitt 2.7', async (p) => {
      const { status, wert } = await lies(e.definitions);
      p.gleich(status, 200, 'HTTP-Status');
      p.wahr(Array.isArray(wert.definitions), 'definitions ist keine Liste.');
      for (const d of wert.definitions) {
        const eigene = spez.arten.get(`${d.type}@${d.version}`);
        if (!d.type.includes(':')) p.wahr(eigene !== undefined && gleicheBeschreibung(d, eigene), `${d.type}, Version ${d.version}, weicht von spec/types/ ab.`);
        p.leer(pruefeBeschreibung(d, spez.schemata), d.type);
      }
      if (wert.definitions.length > 0) {
        const eine = await lies(mitParametern(e.definitions, { type: wert.definitions[0].type }));
        p.wahr(gleicheBeschreibung(eine.wert, wert.definitions[0]), 'Der Abruf mit type liefert nicht dieselbe Beschreibung.');
      }
      erwarteFehler(u, p, await lies(mitParametern(e.definitions, { type: 'gibt.es.nicht' })), 404, 'not_found');
    });
  }
  await b.pruefe('lesen.koepfe', 'Leseendpunkte antworten mit Content-Type: application/json und Cache-Control: no-store', '03, Abschnitt 7', (p) => {
    p.leer([...new Set(seiten.flatMap(([url, a]) => [
      ...(/^application\/json\b/.test(a.koepfe['content-type'] ?? '') ? [] : [`${url.split('?')[0]}: Content-Type ${a.koepfe['content-type']}.`]),
      ...(/\bno-store\b/.test(a.koepfe['cache-control'] ?? '') ? [] : [`${url.split('?')[0]}: Cache-Control ${a.koepfe['cache-control'] ?? 'fehlt'}.`]),
    ]))], 'Abweichungen');
  });

  await pruefeAnmeldung(u, akte);
}

/** Läuft am Ende. Bis dahin hat der geprüfte Staat vielleicht eine Anerkennung veröffentlicht. */
export async function pruefeAnerkennungen(u) {
  if (!u.liesEreignisse || !u.ziel.profil.endpoints.events) return;
  await u.bericht.pruefe('ereignisse.anerkennung', 'Eigene Anerkennungen nennen den Staat selbst als source', '06, Abschnitt 6, Regel 1', async (p) => {
    const { liste } = await u.liesEreignisse({ limit: '100', topic: 'diplomacy.recognition' });
    if (liste.length === 0) p.auslassen('Der Staat hat noch keine Anerkennung veröffentlicht.');
    p.leer(liste.flatMap(pruefeAnerkennung), 'Verstöße');
  });
}

async function pruefeAnmeldung(u, akte) {
  const { bericht: b } = u;
  const e = u.ziel.profil.endpoints;
  b.gruppe('Anmeldung bei fremden Diensten');
  if (!kann(u, 'login')) return b.lasseAus([['anmeldung', 'Fähigkeit login', '07, Abschnitt 8']], 'Der Staat nennt die Fähigkeit nicht.');
  if (!e.authorize || !e.token || !e.jwks) return b.lasseAus([['anmeldung', 'Fähigkeit login', '07, Abschnitt 8']], 'authorize, token oder jwks fehlt im Profil.');
  await b.pruefe('anmeldung.jwks', 'jwks enthält genau die nicht widerrufenen Betriebsschlüssel, ohne geheime Teile', '07, Abschnitt 8.2', async (p) => {
    const { status, wert } = await u.lies(e.jwks);
    p.gleich(status, 200, 'HTTP-Status');
    const soll = [...akte.schluessel.values()].filter((k) => k.status !== 'revoked').map((k) => `${akte.staat}#${k.kid} ${k.public}`).sort();
    p.gleich(wert.keys.map((k) => `${k.kid} ${k.x}`).sort().join(', '), soll.join(', '), 'Schlüssel');
    for (const k of wert.keys) {
      p.wahr(k.d === undefined, 'Ein geheimer Schlüssel (d) steht im Dokument.');
      p.gleich([k.kty, k.crv, k.alg, k.use].join(' '), 'OKP Ed25519 EdDSA sig', 'kty, crv, alg und use');
    }
  });
  const issuer = `${u.schema}://${u.ziel.profil.address}`;
  await b.pruefe('anmeldung.discovery', 'Dokument nach OpenID Connect Discovery', '07, Abschnitt 8.2', async (p) => {
    const { status, wert } = await u.lies(`${issuer}/.well-known/openid-configuration`);
    p.gleich(status, 200, 'HTTP-Status');
    const soll = {
      issuer, authorization_endpoint: e.authorize, token_endpoint: e.token, jwks_uri: e.jwks, response_types_supported: ['code'], grant_types_supported: ['authorization_code'],
      subject_types_supported: ['public'], id_token_signing_alg_values_supported: ['EdDSA'], scopes_supported: ['openid', 'profile', 'offices', 'credentials'],
      code_challenge_methods_supported: ['S256'], token_endpoint_auth_methods_supported: ['none'], authorization_response_iss_parameter_supported: true, client_id_metadata_document_supported: true,
    };
    p.leer(Object.entries(soll).filter(([k, w]) => !gleich(wert[k], w)).map(([k, w]) => `${k} ist ${JSON.stringify(wert[k])} statt ${JSON.stringify(w)}.`), 'Abweichungen');
  }, { soll: true });
  const dienst = `${u.basis}/dienst`;
  const gut = {
    response_type: 'code', client_id: dienst, redirect_uri: `${dienst}/zurueck`, scope: 'openid profile', state: 'pruefzustand-1234567890', nonce: 'pruefnonce-1234567890',
    code_challenge: 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', code_challenge_method: 'S256',
  };
  const zumDienst = (a) => String(a.koepfe.location ?? '').startsWith(dienst);
  await b.pruefe('anmeldung.start', 'Eine gültige Anfrage führt den Benutzer zum Heimatstaat und nicht sofort zurück zum Dienst', '07, Abschnitt 8.3, Schritte 2 und 3', async (p) => {
    const a = await u.einzeln(mitParametern(e.authorize, gut));
    p.wahr(!zumDienst(a), 'Der Server leitet ohne Zustimmung zum Dienst zurück.');
    p.wahr(a.status >= 200 && a.status < 400, `Der Status ist ${a.status}.`);
  });
  await b.pruefe('anmeldung.ungueltig', 'Ungültige Anfragen führen nie zurück zum Dienst', '07, Abschnitte 8.3, Schritt 2, und 8.6', async (p) => {
    const faelle = {
      'fremde Rücksprungadresse': { redirect_uri: `${dienst}/anderswo` }, 'andere Beschreibung unter client_id': { client_id: `${dienst}?x=1` }, 'code_challenge_method plain': { code_challenge_method: 'plain' },
      'ohne nonce': { nonce: undefined }, 'ohne state': { state: undefined }, 'ohne code_challenge': { code_challenge: undefined }, 'response_type token': { response_type: 'token' },
    };
    const falsch = [];
    for (const [was, anders] of Object.entries(faelle)) {
      const a = await u.einzeln(mitParametern(e.authorize, Object.fromEntries(Object.entries({ ...gut, ...anders }).filter(([, w]) => w !== undefined))));
      if (zumDienst(a)) falsch.push(`${was}: Umleitung zum Dienst.`);
      else if (a.status < 400) p.hinweis('Der Server zeigt nicht sofort einen Fehler, sondern verlangt vielleicht zuerst eine Anmeldung. Ob danach eine Fehlerseite kommt, prüft dieses Programm nicht.');
    }
    p.leer(falsch, 'Abweichungen');
  });
  await b.pruefe('anmeldung.token', 'Ein erfundener Code ergibt Status 400 mit invalid_grant, ein anderes Verfahren unsupported_grant_type', '07, Abschnitt 8.3, Schritt 6', async (p) => {
    const frage = async (felder) => {
      const a = await u.einzeln(e.token, { methode: 'POST', koepfe: { 'Content-Type': 'application/x-www-form-urlencoded' }, koerper: Buffer.from(new URLSearchParams(felder).toString()) });
      return { status: a.status, wert: liesJson(liesUtf8(a.bytes)).wert };
    };
    const code = await frage({ grant_type: 'authorization_code', code: 'erfunden-0123456789abcdef', client_id: dienst, redirect_uri: gut.redirect_uri, code_verifier: 'x'.repeat(43) });
    p.gleich(code.status, 400, 'HTTP-Status');
    p.gleich(code.wert.error, 'invalid_grant', 'error');
    const art = await frage({ grant_type: 'password', client_id: dienst });
    p.gleich(art.status, 400, 'HTTP-Status bei grant_type password');
    p.gleich(art.wert.error, 'unsupported_grant_type', 'error bei grant_type password');
  });
  return b.lasseAus([['anmeldung.ausweis', 'Ausweis nach der Zustimmung des Benutzers', '07, Abschnitte 8.3 bis 8.5']], 'Die Zustimmung braucht einen Menschen im Browser. Das prüft dieses Programm nicht.');
}

export const heute = (tage = 0) => schreibZeit(Date.now() / 1000 + tage * 86400).slice(0, 10);
