// Bedient die Oberfläche und die Schnittstelle der Standalone-Anwendung, damit die Prüfung ohne Menschen läuft.
// Gehört nur zu gegen-standalone.sh. Die Merkdatei steht in BEDIENUNG_DATEI.
import { readFileSync, writeFileSync } from 'node:fs';
import { randomUUID } from 'node:crypto';

const datei = process.env.BEDIENUNG_DATEI;
const merk = JSON.parse(readFileSync(datei, 'utf8'));
const speichere = () => writeFileSync(datei, JSON.stringify(merk, null, 2));

const entschluessele = (s) => s.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const attribute = (s) => Object.fromEntries([...s.matchAll(/([a-z_-]+)(?:="([^"]*)")?/gi)].map(([, k, w]) => [k, entschluessele(w ?? '')]));

async function rufe(ziel, optionen = {}) {
  let url = new URL(ziel, merk.adresse);
  let o = optionen;
  for (let n = 0; n < 6; n++) {
    const a = await fetch(url, { redirect: 'manual', ...o, headers: { cookie: Object.entries(merk.kekse).map(([k, w]) => `${k}=${w}`).join('; ') } });
    for (const c of a.headers.getSetCookie()) {
      const [, k, w] = /^([^=]+)=([^;]*)/.exec(c);
      merk.kekse[k] = w;
    }
    if (a.status < 300 || a.status > 399) return { status: a.status, url: url.href, text: await a.text() };
    url = new URL(a.headers.get('location'), url);
    o = {};
  }
  throw new Error(`Zu viele Umleitungen ab ${ziel}`);
}

/** Liest ein Formular samt Vorgaben. `name` ist der Wert des versteckten Feldes _form. */
function formular(seite, name, { topic } = {}) {
  for (const [, kopf, inhalt] of seite.text.matchAll(/<form([^>]*)>([\s\S]*?)<\/form>/g)) {
    const felder = [];
    for (const [, a] of inhalt.matchAll(/<input([^>]*)>/g)) {
      const f = attribute(a);
      if (f.name && (!['checkbox', 'radio'].includes(f.type) || 'checked' in f)) felder.push([f.name, f.value ?? '']);
    }
    for (const [, a, optionen] of inhalt.matchAll(/<select([^>]*)>([\s\S]*?)<\/select>/g)) {
      const alle = [...optionen.matchAll(/<option([^>]*)>/g)].map(([, o]) => attribute(o));
      const wahl = alle.find((o) => 'selected' in o) ?? alle[0];
      if (attribute(a).name && wahl) felder.push([attribute(a).name, wahl.value ?? '']);
    }
    // Je Abo gibt es ein eigenes Formular mit demselben Namen.
    const passt = name !== 'revoke' || felder.some(([k, w]) => k === 'topic' && w === topic);
    if (passt && felder.some(([k, w]) => k === '_form' && w === name)) return { ziel: attribute(kopf).action, mehrteilig: /multipart/.test(kopf), felder };
  }
  throw new Error(`Das Formular ${name} fehlt unter ${seite.url} (Status ${seite.status}).`);
}

async function sende(seite, name, werte) {
  const f = formular(await rufe(seite), name, werte);
  const daten = f.mehrteilig ? new FormData() : new URLSearchParams();
  const eigene = Object.entries(werte);
  for (const [k, w] of [...f.felder.filter(([k]) => !(k in werte)), ...eigene.flatMap(([k, w]) => [w].flat().map((x) => [k, x]))]) daten.append(k, w);
  const antwort = await rufe(f.ziel, { method: 'POST', body: daten });
  if (antwort.status >= 400) throw new Error(`Das Formular ${name} unter ${seite} ergab den Status ${antwort.status}.`);
  return antwort;
}

async function schnittstelle(pfad, daten, schluessel = merk.schluessel) {
  const url = new URL(merk.api);
  url.searchParams.append('path', pfad);
  const a = await fetch(url, { method: daten ? 'POST' : 'GET', headers: { Authorization: `Bearer ${schluessel}`, 'Content-Type': 'application/json' }, ...(daten ? { body: JSON.stringify(daten) } : {}) });
  const text = await a.text();
  if (!a.ok) throw new Error(`${pfad}: Status ${a.status}, ${text.slice(0, 400)}`);
  return JSON.parse(text);
}

/** Legt eine Anwendung an. Die Aufrufe der Schnittstelle laufen danach mit ihrem Schlüssel. */
async function schliesseAn(name, entity) {
  const seite = await sende('index.php?r=anwendungen/neu', 'save', { name, entity, 'topics[]': ['*'], 'scopes[]': ['*'] });
  merk.schluessel = /mulink_[A-Za-z0-9_-]{32,}/.exec(seite.text)?.[0];
  merk.api = entschluessele(/https?:\/\/[^\s"<]*x=api[^\s"<]*/.exec(seite.text)?.[0] ?? '');
  if (!merk.schluessel || !merk.api) throw new Error('Die Seite der neuen Anwendung zeigt keinen Zugangsschlüssel oder keine Adresse der Schnittstelle.');
  await schnittstelle('me');
}

async function richteEin() {
  const [, name, kennwort] = process.argv.slice(2);
  merk.kekse = {};
  await sende('index.php?r=anmelden', '', { login: name, password: kennwort });
  const teilnehmer = async (gesucht) => {
    const { states: [staat] } = await (await fetch(new URL('.well-known/mulink.json', merk.adresse))).json();
    const { endpoints } = JSON.parse(Buffer.from(staat.profile.split('.')[1], 'base64url'));
    const url = new URL(endpoints.entities);
    url.searchParams.append('name', gesucht);
    const { entity } = await (await fetch(url)).json();
    return JSON.parse(Buffer.from(entity.split('.')[1], 'base64url')).id;
  };
  await sende('index.php?r=behoerden/neu', '', { kind: 'institution', name: 'Einwanderungsamt', local_name: 'einwanderungsamt', description: 'Visa und Aufenthalt' });
  await sende('index.php?r=figuren/neu', '', { name: 'Clara Degen', local_name: 'clara.degen' });
  merk.amt = await teilnehmer('einwanderungsamt');
  const staat = `${merk.amt.split('.')[0]}.state`;
  // Der Staat hat schon etwas veröffentlicht. Sonst gäbe es am Endpunkt events nichts zu prüfen. Für ihn spricht eine eigene Anwendung.
  await schliesseAn('Staatskanzlei', staat);
  merk.staatsschluessel = merk.schluessel;
  for (const [topic, title] of [['news.announcement', 'Der Server ist eingerichtet'], ['state.office', 'Das Einwanderungsamt ist besetzt']]) {
    await schnittstelle('events', { source: staat, topic, title, visibility: 'public', id: randomUUID() });
  }
  await schliesseAn('Konformität', merk.amt);
}

/** Währung, Zentralbank und Staatskasse. µLink führt danach das Kontobuch. */
async function richteBankEin() {
  const seite = await sende('index.php?r=bank/einstellungen', 'setup', { name: 'Referenztaler', code: 'REF', bankName: 'Zentralbank', treasury: '1000' });
  if (!seite.text.includes('Währung, Zentralbank und Staatskasse sind angelegt')) throw new Error('Die Bank ließ sich nicht einrichten.');
}

const TITEL = 'Meldung der Referenz';
const HANDLUNGEN = {
  rueckfrage: (e) => handleImVorgang(e, 'ask', { question: 'Bitte nennen Sie den Zweck genauer.' }),
  erteilen: (e) => handleImVorgang(e, 'grant', { validFrom: '2099-02-10', validUntil: '2099-02-20', conditions: 'Keine Erwerbstätigkeit' }),
  widerrufen: (e) => handleImVorgang(e, 'revoke', { reason: 'Die Einladung wurde zurückgezogen.' }),
  ereignis: (e) => schnittstelle('events', { source: merk.amt, topic: 'news.article', title: TITEL, summary: 'Ein Ereignis für die Prüfung', visibility: e.PRUEF_SICHTBARKEIT, id: randomUUID() }),
  post: (e) => schnittstelle('mail', { from: merk.amt, to: [e.PRUEF_AN], subject: 'Guten Tag', text: 'Post der Referenz an den Prüfstaat.', id: randomUUID() }),
  anfrage: (e) => sende('index.php?r=verwaltung/partner', 'request', { address: e.PRUEF_AN, note: 'Anfrage der Referenz' }),
  anerkennung: (e) => schnittstelle(`partners/${e.PRUEF_KENNUNG}/recognition`, { status: 'recognized', id: randomUUID() }, merk.staatsschluessel),
  abosperre: (e) => sende(`index.php?r=verwaltung/partner/${e.PRUEF_KENNUNG}`, 'revoke', { topic: e.PRUEF_MUSTER }),
  abgleich: (e) => sende(`index.php?r=verwaltung/partner/${e.PRUEF_KENNUNG}`, 'check', {}),
};

async function handleImVorgang({ PRUEF_VORGANG: vorgang }, action, data) {
  const { seq } = await schnittstelle(`cases/${vorgang}`);
  return schnittstelle(`cases/${vorgang}/actions`, { action, data, seq, step: randomUUID() });
}

try {
  const befehl = process.argv[2];
  if (befehl === 'einrichten') await richteEin();
  else if (befehl === 'bank') await richteBankEin();
  else if (befehl === 'annehmen') await sende(`index.php?r=verwaltung/partner/${process.env.PRUEF_KENNUNG}`, 'decide', { decision: 'accept', note: '' });
  else if (befehl === 'handeln') await HANDLUNGEN[process.env.PRUEF_HANDLUNG](process.env);
  else throw new Error(`Den Befehl ${befehl} gibt es nicht.`);
  speichere();
} catch (e) {
  process.stderr.write(`${e.message}\n`);
  process.exitCode = 1;
}
