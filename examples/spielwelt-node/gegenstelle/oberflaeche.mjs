// Bedient die Oberfläche von µLink Standalone über HTTP: anmelden, Formulare absenden, Anwendungen anlegen.
// Nur für die Prüfung gegen eine Gegenstelle. Die Spielwelt selbst braucht das nicht.

const KLAR = { '&quot;': '"', '&lt;': '<', '&gt;': '>', '&#39;': "'", '&#039;': "'", '&amp;': '&' };
const klar = (text) => text.replace(/&(quot|lt|gt|#0?39|amp);/g, (z) => KLAR[z]);
const ohneTags = (text) => klar(text.replace(/<svg.*?<\/svg>/gs, '').replace(/<[^>]*>/g, ' ')).replace(/\s+/g, ' ').trim();
const merkmale = (text) => Object.fromEntries([...text.matchAll(/([a-zA-Z-]+)(?:="([^"]*)")?/g)].map(([, name, wert]) => [name, wert === undefined ? true : klar(wert)]));

function formulare(html, url) {
  return [...html.matchAll(/<form([^>]*)>(.*?)<\/form>/gs)].map(([, kopf, inhalt]) => {
    const felder = [...inhalt.matchAll(/<(input)([^>]*)>|<(select|textarea|button)([^>]*)>(.*?)<\/\3>/gs)].map((m) => {
      const f = { art: m[1] ?? m[3], text: ohneTags(m[5] ?? ''), ...merkmale(m[2] ?? m[4]) };
      if (f.art === 'select') f.wahl = [...m[5].matchAll(/<option([^>]*)>([^<]*)/g)].map(([, o, text]) => ({ text: klar(text).trim(), ...merkmale(o) }));
      return f;
    });
    return { ziel: new URL(merkmale(kopf).action ?? url, url).href, felder, knoepfe: felder.filter((f) => f.art === 'button') };
  });
}

export class Oberflaeche {
  #kekse = new Map();

  constructor(basis) {
    this.basis = basis;
  }

  async #abrufen(url, wahl = {}) {
    for (let i = 0; i < 6; i++) {
      const cookie = [...this.#kekse].map((k) => k.join('=')).join('; ');
      const antwort = await fetch(url, { redirect: 'manual', ...wahl, headers: { ...wahl.headers, cookie, origin: new URL(this.basis).origin } });
      for (const keks of antwort.headers.getSetCookie()) {
        const [name, wert] = keks.split(';')[0].split(/=(.*)/s);
        this.#kekse.set(name, wert);
      }
      const text = await antwort.text();
      if (antwort.status < 300 || antwort.status >= 400) return { status: antwort.status, url: String(url), text, lesbar: ohneTags(text.slice(text.indexOf('<main'), text.indexOf('</main'))) };
      url = new URL(antwort.headers.get('location'), url);
      wahl = {};
    }
    throw new Error('Zu viele Umleitungen.');
  }

  seite(name) {
    return this.#abrufen(new URL('index.php?r=' + name, this.basis));
  }

  /** Sucht auf einer Seite das Formular mit diesem Knopf und sendet es mit den Werten ab. */
  async absenden(name, knopf, werte = {}) {
    const seite = await this.seite(name);
    const formular = formulare(seite.text, seite.url).find((f) => f.knoepfe.some((k) => k.text === knopf));
    if (!formular) throw new Error(`Auf der Seite ${name} gibt es den Knopf „${knopf}“ nicht. Zu sehen ist: ${seite.lesbar.slice(0, 300)}`);
    const daten = new FormData();
    for (const f of formular.felder) {
      if (typeof f.name !== 'string' || f.name in werte) continue;
      if (f.art === 'button' ? f.text !== knopf || f.value === undefined : ['checkbox', 'radio'].includes(f.type) && !f.checked) continue;
      if (f.type === 'file') continue;
      daten.append(f.name, f.art === 'select' ? (f.wahl.find((o) => o.selected) ?? f.wahl[0])?.value ?? '' : f.art === 'textarea' ? f.text : f.value ?? '');
    }
    for (const [feld, wert] of Object.entries(werte)) {
      for (const w of [wert].flat()) if (w instanceof Blob) daten.append(feld, w, 'datei.json'); else daten.append(feld, w);
    }
    const mitDatei = Object.values(werte).some((w) => w instanceof Blob);
    const antwort = await this.#abrufen(formular.ziel, { method: 'POST', body: mitDatei ? daten : new URLSearchParams([...daten]) });
    if (antwort.status >= 400) throw new Error(`${name}, „${knopf}“: Status ${antwort.status}. ${antwort.lesbar.slice(0, 300)}`);
    return antwort;
  }

  async anmelden(name, kennwort) {
    const antwort = await this.absenden('anmelden', 'Anmelden', { login: name, password: kennwort });
    if (antwort.url.includes('anmelden')) throw new Error('Die Anmeldung an der Gegenstelle ist fehlgeschlagen.');
  }

  /** Legt einen Teilnehmer an und liefert seine Kennung. */
  async teilnehmer(art, name, lokal) {
    const antwort = art === 'person'
      ? await this.absenden('figuren/neu', 'Anlegen', { name, local_name: lokal })
      : await this.absenden('behoerden/neu', 'Anlegen', { kind: art, name, local_name: lokal });
    return antwort.url.match(/mn_[a-z2-7]{32}\.[a-z0-9]+/)[0];
  }

  /** Schließt eine Anwendung mit allen Befugnissen an und liefert ihre Schnittstelle nach Kapitel 10. */
  async anwendung(name, teilnehmer) {
    const antwort = await this.absenden('anwendungen/neu', 'Anschließen', { name, entity: teilnehmer, 'topics[]': '*', 'scopes[]': '*' });
    const schluessel = antwort.text.match(/mulink_[A-Za-z0-9_-]{32,}/)[0];
    const adresse = klar((await this.seite(new URL(antwort.url).searchParams.get('r'))).text.match(/https?:[^"<> ]*x=api[^"<> ]*/)[0]);
    return new Schnittstelle(adresse, schluessel, teilnehmer);
  }

  /** Stößt den Hintergrundlauf der Gegenstelle an. Er versendet Nachrichten und erledigt Aufgaben. */
  arbeiten() {
    return this.absenden('verwaltung/server', 'Jetzt ausführen');
  }
}

class Schnittstelle {
  constructor(adresse, schluessel, teilnehmer) {
    Object.assign(this, { adresse, schluessel, teilnehmer });
  }

  async #aufruf(methode, pfad, inhalt) {
    const [path, frage = ''] = pfad.split('?');
    const url = `${this.adresse}${this.adresse.includes('?') ? '&' : '?'}path=${encodeURIComponent(path)}${frage && '&' + frage}`;
    const antwort = await fetch(url, {
      method: methode, headers: { Authorization: `Bearer ${this.schluessel}`, 'Content-Type': 'application/json' }, body: inhalt && JSON.stringify(inhalt),
    });
    const text = await antwort.text();
    let daten;
    try { daten = JSON.parse(text); } catch { throw new Error(`${methode} ${pfad}: Status ${antwort.status} ohne JSON: ${text.slice(0, 200)}`); }
    if (daten.error) throw Object.assign(new Error(`${methode} ${pfad}: ${daten.error.code}, ${daten.error.message}`), { code: daten.error.code, details: daten.error.details });
    return daten;
  }

  hole(pfad) { return this.#aufruf('GET', pfad); }
  sende(pfad, inhalt) { return this.#aufruf('POST', pfad, inhalt); }
  vorgang(id) { return this.hole('cases/' + id).catch((f) => { if (f.code === 'not_found') return undefined; throw f; }); }
  eroeffne(type, parties, data, rest = {}) { return this.sende('cases', { type, parties, data, step: crypto.randomUUID(), ...rest }); }
  async handle(id, action, data = {}) { return this.sende(`cases/${id}/actions`, { action, data, seq: (await this.vorgang(id)).seq, step: crypto.randomUUID() }); }
}
