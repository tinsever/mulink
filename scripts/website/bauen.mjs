// Baut die Website nach dist/website.
// Themenseiten kommen aus website/seiten, Hilfe und Spezifikation aus den Originaldateien des Projekts.
// Aufruf: node scripts/website/bauen.mjs [Zielordner]
import { rmSync } from 'node:fs';
import { cp, mkdir, readFile, readdir, rename, rm, writeFile } from 'node:fs/promises';
import { dirname, posix, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { Marked } from './marked.esm.js';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const site = resolve(process.argv[2] ?? `${root}/dist/website`);
// Gebaut wird daneben. Erst ein fehlerfreier Stand ersetzt den alten.
const out = `${site}.bau-${process.pid}`;
process.on('exit', () => rmSync(out, { recursive: true, force: true }));
const NAME = 'µLink';
const REPO = 'https://github.com/tinsever/mulink';
const VERSION = (await readFile(`${root}/lib/src/Version.php`, 'utf8')).match(/NUMBER = '([^']+)'/)[1];

const spec = [
  ['01-grundlagen', 'Grundlagen'], ['02-schluessel', 'Schlüssel'], ['03-verbindung', 'Verbindung'], ['04-nachrichten', 'Nachrichten'],
  ['05-vorgaenge', 'Vorgänge'], ['06-post-ereignisse', 'Post und Ereignisse'], ['07-identitaet-nachweise', 'Identität und Nachweise'],
  ['08-wirtschaft', 'Wirtschaft'], ['09-belege', 'Belege'], ['10-anwendungen', 'Anwendungen'], ['11-sicherheit', 'Sicherheit'], ['12-vorgangsarten', 'Vorgangsarten'],
];

/** Quelle im Projekt, Ziel auf der Website, kurzer Name, Beschreibung, Gruppe */
const docs = [
  ['lib/resources/help/spieler.md', 'hilfe/spieler.html', 'Hilfe für Spieler', 'Figuren, Post, Anträge, Nachweise und Handel', 'Mitspielen'],
  ['lib/resources/help/betreiber.md', 'hilfe/betreiber.html', 'Hilfe für Betreiber', 'Von der Einrichtung bis zum täglichen Betrieb', 'Staat betreiben'],
  ['docs/INSTALLATION.md', 'hilfe/installation.html', 'Installation', 'Beide Wege Schritt für Schritt, Umzug und Probleme', 'Staat betreiben'],
  ['docs/ANSCHLIESSEN.md', 'hilfe/anschliessen.html', 'Vorhandenes Portal anschließen', 'Bürgerportal, Meldeamt oder Ausweise bleiben, wo sie sind', 'Staat betreiben'],
  ['lib/resources/help/ki.md', 'hilfe/ki.html', 'Programme mit KI', 'Einen Assistenten verbinden und sicher begrenzen', 'Staat betreiben'],
  ['docs/GESTALTUNG.md', 'hilfe/gestaltung.html', 'Gestaltung mit CSS', 'Werte, Bausteine und eigene Vorlagen', 'Staat betreiben'],
  ['docs/ENTWICKLER.md', 'hilfe/entwickeln.html', 'Entwickeln', 'Eigene Programme, Module und Umsetzungen', 'Entwickeln'],
  ['docs/BANKANBINDUNG.md', 'hilfe/bankanbindung.html', 'Eigene Bank-App anschließen', 'Überweisungen mit anderen Staaten, das Kontobuch bleibt bei dir', 'Entwickeln'],
  ['examples/bank/README.md', 'hilfe/bank.html', 'Beispiel Bank', 'Eine Bank-App mit eigenem Kontobuch', 'Entwickeln'],
  ['examples/brauerei/README.md', 'hilfe/brauerei.html', 'Beispiel Brauerei', 'Ein Programm verkauft Bier an andere Staaten', 'Entwickeln'],
  ['examples/buergerportal/README.md', 'hilfe/buergerportal.html', 'Beispiel Bürgerportal', 'Ein eigenes Portal stellt Ausweise aus und entscheidet über Visa', 'Entwickeln'],
  ['examples/woltlab-modul/README.md', 'hilfe/woltlab-modul.html', 'Modul fürs Forum', 'Ein eigenes Modul als WoltLab-Paket', 'Entwickeln'],
  ['docs/ARCHITEKTUR.md', 'hilfe/architektur.html', 'Architektur', 'Wie die Teile des Programms zusammenhängen', 'Entwickeln'],
  ['examples/spielwelt-node/README.md', 'hilfe/spielwelt-node.html', 'Spielwelt in Node.js', 'Eine Umsetzung nur nach der Spezifikation', 'Entwickeln'],
  ['conformance/README.md', 'hilfe/kompatibilitaetstest.html', 'Kompatibilitätstest', 'Prüft, ob dein Server zum Standard passt', 'Entwickeln'],
  ['spec/README.md', 'spezifikation/index.html', 'Überblick', 'Grundgedanken, Pflichtkern und Einstieg', 'Spezifikation'],
  ...spec.map(([f, t]) => [`spec/${f}.md`, `spezifikation/${f}.html`, `${f.slice(0, 2)} ${t}`, '', 'Spezifikation']),
  ['spec/examples/README.md', 'spezifikation/beispiele.html', 'Beispiele', 'Echte Nachrichten mit gültigen Unterschriften', 'Spezifikation'],
];
const target = new Map(docs.map(([src, to]) => [src, to]));

const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
const plain = (html) => html.replace(/<[^>]+>/g, '').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&amp;/g, '&');
const rel = (from, to) => posix.relative(posix.dirname(from), to) || posix.basename(to);

/** Die Hilfe im Programm hängt einzelne Stellen mit `[[mail:Text]]` an Bereiche und Module. Hier steht der Text für einen Staat, der alles nutzt. */
const everything = (md) => md.replace(/^\[\[[\w+]*![\w+!]*:[^\n]*?\]\]\n/gm, '').replace(/\[\[([\w+!]+):([\s\S]*?)\]\]/g, (_, when, text) => (when.includes('!') ? '' : text));

const nav = [['moeglichkeiten.html', 'Möglichkeiten', 'moeglichkeiten'], ['wirtschaft.html', 'Wirtschaft', 'wirtschaft'], ['sicherheit.html', 'Sicherheit', 'sicherheit'], ['protokoll.html', 'Protokoll', 'protokoll'], ['hilfe/index.html', 'Hilfe', 'hilfe']];
const foot = [
  ['Kennenlernen', [['index.html', 'Startseite'], ['moeglichkeiten.html', 'Möglichkeiten'], ['wirtschaft.html', 'Wirtschaft'], ['sicherheit.html', 'Sicherheit und Datenschutz']]],
  ['Loslegen', [['start.html', 'Staat verbinden'], ['hilfe/installation.html', 'Installation'], ['hilfe/betreiber.html', 'Hilfe für Betreiber'], ['hilfe/spieler.html', 'Hilfe für Spieler']]],
  ['Entwickeln', [['protokoll.html', 'Das Protokoll'], ['spezifikation/index.html', 'Spezifikation'], ['hilfe/entwickeln.html', 'Programme und Module'], ['hilfe/kompatibilitaetstest.html', 'Kompatibilitätstest'], [REPO, 'Quelltext auf GitHub']]],
];
const icon = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='16' fill='%232446e0'/%3E%3Cpath d='M20 14v38M20 32c0 14 22 14 22 0V14M42 30c0 8 2 10 6 9' fill='none' stroke='%23fff' stroke-width='7' stroke-linecap='round'/%3E%3Ccircle cx='48' cy='14' r='6' fill='%23ff5436'/%3E%3C/svg%3E";
const logo = '<svg viewBox="12 4 51 64" aria-hidden="true"><path d="M18 14v42M18 32c0 15 25 15 25 0V14M43 30c0 9 2 12 8 10" fill="none" stroke="#fff" stroke-width="8" stroke-linecap="round"/><circle cx="55" cy="13" r="7" fill="#ff5436"/></svg>Link';

function frame({ path, title, text, area, hero, body, wide = '' }) {
  const link = (to) => (to.startsWith('https:') ? to : rel(path, to));
  const items = nav.map(([to, name, key]) => `<a href="${link(to)}"${key === area ? ' aria-current="true"' : ''}>${name}</a>`).join('');
  return `<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${esc(title)}</title>
<meta name="description" content="${esc(text)}">
<meta property="og:title" content="${esc(title)}">
<meta property="og:description" content="${esc(text)}">
<link rel="icon" href="${icon}">
<link rel="stylesheet" href="${link('style.css')}">
</head>
<body class="${wide}">
<a class="skip" href="#inhalt">Zum Inhalt</a>
<header class="hero"><div class="in">
<div class="top">
<a class="logo" href="${link('index.html')}" aria-label="${NAME}, zur Startseite">${logo}</a>
<nav class="bar" aria-label="Hauptmenü">${items}</nav>
<a class="btn main go-btn" href="${link('start.html')}">Staat verbinden</a>
<details class="menu"><summary>Menü</summary><nav aria-label="Hauptmenü">${items}<a href="${link('start.html')}">Staat verbinden</a></nav></details>
</div>
${hero}
</div></header>
<main id="inhalt">
${body}
</main>
<footer><div class="in">
<div class="about"><a class="logo" href="${link('index.html')}" aria-label="${NAME}, zur Startseite">${logo}</a><p>Freie Software für Micronationen. Programme unter MIT, Spezifikation gemeinfrei nach CC0.</p></div>
${foot.map(([name, links]) => `<div><h2>${name}</h2><ul>${links.map(([to, t]) => `<li><a href="${link(to)}">${t}</a></li>`).join('')}</ul></div>`).join('\n')}
</div></footer>
${wide ? "<script>if (matchMedia('(max-width:959px)').matches) document.querySelector('.side')?.removeAttribute('open')</script>\n" : ''}</body>
</html>
`;
}

const written = [];
async function put(path, text) {
  await mkdir(dirname(`${out}/${path}`), { recursive: true });
  await writeFile(`${out}/${path}`, text);
  written.push(path);
}

/** Alle Vorgangsarten des Standards, direkt aus spec/types */
async function caseTypes(groups) {
  let html = '';
  const all = new Set((await readdir(`${root}/spec/types`)).filter((f) => f.endsWith('.json')).map((f) => f.slice(0, -5)));
  for (const [name, ids] of groups) {
    html += `<h3>${name}</h3><dl class="types">`;
    for (const id of ids) {
      if (!all.delete(id)) throw new Error(`Vorgangsart fehlt: ${id}`);
      const d = JSON.parse(await readFile(`${root}/spec/types/${id}.json`, 'utf8'));
      html += `<div><dt>${esc(d.title)}</dt><dd>${esc(d.description ?? '')}</dd></div>`;
    }
    html += '</dl>';
  }
  if (all.size) throw new Error(`Vorgangsarten ohne Gruppe: ${[...all].join(', ')}`);
  return html;
}

const index = [];

async function renderDoc([src, path, short, text, group]) {
  let md = await readFile(`${root}/${src}`, 'utf8');
  md = md.replace(/^<!--[\s\S]*?-->\n?/gm, '');
  if (src.startsWith('lib/resources/help/')) {
    md = everything(md);
    if (md.includes('[[') || md.includes(']]')) throw new Error(`Unaufgelöste Bedingung in ${src}`);
  }
  const ids = new Map(), toc = [], sections = [];
  let title = short;
  const marked = new Marked({
    renderer: {
      heading({ tokens, depth }) {
        const html = this.parser.parseInline(tokens), t = plain(html);
        if (depth === 1) { title = t; return ''; }
        let id = t.toLowerCase().replace(/[^\p{L}\p{N}\s_-]/gu, '').trim().replace(/\s/g, '-');
        const n = ids.get(id) ?? 0; ids.set(id, n + 1); if (n) id += `-${n}`;
        if (depth === 2) toc.push([id, html]);
        return `<h${depth} id="${id}"><a href="#${id}">${html}</a></h${depth}>\n`;
      },
      table(token) {
        const cell = (c, tag) => `<${tag}>${this.parser.parseInline(c.tokens)}</${tag}>`;
        return `<div class="scroll" tabindex="0"><table><thead><tr>${token.header.map((c) => cell(c, 'th')).join('')}</tr></thead><tbody>${token.rows.map((r) => `<tr>${r.map((c) => cell(c, 'td')).join('')}</tr>`).join('')}</tbody></table></div>\n`;
      },
      code({ text: t }) { return `<pre tabindex="0"><code>${esc(t)}</code></pre>\n`; },
      html({ text: t }) { return esc(t); },
      link({ href, tokens }) {
        const html = this.parser.parseInline(tokens);
        if (/^https?:/.test(href)) return `<a href="${esc(href)}">${html}</a>`;
        const [file, hash = ''] = href.split('#');
        if (!file) return `<a href="#${esc(hash)}">${html}</a>`;
        const at = posix.normalize(posix.join(posix.dirname(src), file)).replace(/\/$/, '');
        let to = target.get(at);
        if (!to && at === 'spec') to = 'spezifikation/index.html';
        if (!to && at === 'spec/examples') to = 'spezifikation/beispiele.html';
        if (!to && /^spec\/(schemas|types)$/.test(at)) to = `spezifikation/dateien.html`;
        if (!to && /^spec\/(schemas|types|examples)\/.+\.json$/.test(at)) to = at.replace('spec/', 'spezifikation/');
        return to ? `<a href="${rel(path, to)}${hash ? `#${esc(hash)}` : ''}">${html}</a>` : html;
      },
    },
  });
  const html = marked.parse(md);
  for (const part of html.split(/(?=<h[23] id=)/)) {
    const h = part.match(/^<h[23] id="([^"]+)"><a[^>]*>([\s\S]*?)<\/a><\/h/);
    sections.push({ s: title, h: h ? plain(h[2]) : '', u: path + (h ? `#${h[1]}` : ''), x: plain((h ? part.slice(part.indexOf('</h') + 5) : part).replace(/<\/(p|li|td|th|h\d|pre|summary|div)>/g, ' $&')).replace(/\s+/g, ' ').trim() });
  }
  index.push(...sections.filter((s) => s.x || s.h));
  const inSpec = group === 'Spezifikation', pos = docs.findIndex((d) => d[1] === path);
  const near = (i) => { const d = docs[pos + i]; return d && d[4] === 'Spezifikation' && inSpec ? d : null; };
  const [prev, next] = [near(-1), near(1)];
  await put(path, frame({
    path, title: `${title} – ${NAME}`, text: text || `Kapitel „${short.replace(/^\d+ /, '')}“ der offenen Spezifikation von ${NAME}.`, area: inSpec ? 'protokoll' : 'hilfe', wide: 'doc',
    hero: `<div class="docs-title"><p><a href="${rel(path, inSpec ? 'spezifikation/index.html' : 'hilfe/index.html')}">${inSpec ? 'Spezifikation' : 'Hilfe'}</a></p><h1>${esc(title.replace(/^\d\d /, ''))}</h1></div>`,
    body: `<div class="docs in"><aside>${side(path, inSpec)}</aside><article>${toc.length > 2 ? `<details class="toc"${toc.length < 12 ? ' open' : ''}><summary>Auf dieser Seite</summary><ul>${toc.map(([id, h]) => `<li><a href="#${id}">${h.replace(/<\/?a[^>]*>/g, '')}</a></li>`).join('')}</ul></details>` : ''}${html}${prev || next ? `<nav class="turn" aria-label="Kapitel">${prev ? `<a href="${rel(path, prev[1])}">Zurück: ${prev[2].replace(/^\d+ /, '')}</a>` : '<span></span>'}${next ? `<a href="${rel(path, next[1])}">Weiter: ${next[2].replace(/^\d+ /, '')}</a>` : ''}</nav>` : ''}</article></div>`,
  }));
}

function side(path, inSpec) {
  const groups = new Map();
  for (const d of docs) if ((d[4] === 'Spezifikation') === inSpec) groups.set(d[4], [...(groups.get(d[4]) ?? []), d]);
  const extra = inSpec ? [[null, 'spezifikation/dateien.html', 'Schemas und Dateien']] : [];
  const list = [...groups].map(([g, ds]) => `<h2>${g}</h2><ul>${[...ds, ...extra].map((d) => `<li><a href="${rel(path, d[1])}"${d[1] === path ? ' aria-current="page"' : ''}>${d[2]}</a></li>`).join('')}</ul>`).join('');
  return `<details class="side" open><summary>${inSpec ? 'Alle Kapitel' : 'Alle Themen'}</summary>${list}</details>`;
}

async function files() {
  const path = 'spezifikation/dateien.html';
  const rows = async (dir, name) => (await Promise.all((await readdir(`${root}/spec/${dir}`)).filter((f) => f.endsWith('.json')).sort().map(async (f) => {
    const d = JSON.parse(await readFile(`${root}/spec/${dir}/${f}`, 'utf8'));
    return `<tr><td>${esc(name(d) ?? '')}</td><td><a href="${dir}/${f}">${f}</a></td></tr>`;
  }))).join('');
  const table = (head, body) => `<div class="scroll" tabindex="0"><table><thead><tr><th>${head}</th><th>Datei</th></tr></thead><tbody>${body}</tbody></table></div>`;
  await put(path, frame({
    path, title: `Schemas und Dateien – ${NAME}`, text: 'Alle maschinenlesbaren Dateien der Spezifikation: Schemas, Vorgangsarten und Beispiele.', area: 'protokoll', wide: 'doc',
    hero: '<div class="docs-title"><p><a href="index.html">Spezifikation</a></p><h1>Schemas und Dateien</h1></div>',
    body: `<div class="docs in"><aside>${side(path, true)}</aside><article><p>Alle Dateien sind gemeinfrei. Du darfst sie ohne Nachfrage verwenden, verändern und weitergeben.</p>
<h2 id="vorgangsarten">Vorgangsarten</h2><p>Die maßgeblichen Beschreibungen. Eigene Vorgangsarten haben denselben Aufbau.</p>${table('Vorgang', await rows('types', (d) => d.title))}
<h2 id="schemas">Schemas</h2><p>JSON Schema in der Fassung 2020-12, für jedes Objekt des Protokolls.</p>${table('Objekt', await rows('schemas', (d) => d.title ?? d.description))}
<h2 id="beispiele">Beispiele</h2><p>Was sie zeigen, erklärt die Seite <a href="beispiele.html">Beispiele</a>.</p>${table('Inhalt', await rows('examples', (d) => d.title))}</article></div>`,
  }));
}

// Nur einen Ordner ersetzen, den dieses Programm selbst angelegt hat.
const found = await readdir(site).catch(() => []);
if (found.length && !found.includes('suche.json')) throw new Error(`${site} enthält fremde Dateien.`);
await mkdir(out, { recursive: true });
await cp(`${root}/website/style.css`, `${out}/style.css`);
await cp(`${root}/website/fonts`, `${out}/fonts`, { recursive: true });
await cp(`${root}/website/programm`, `${out}/programm`, { recursive: true });
for (const dir of ['schemas', 'types', 'examples']) await cp(`${root}/spec/${dir}`, `${out}/spezifikation/${dir}`, { recursive: true, filter: (f) => !f.endsWith('.md') });

/** Bild vom Programm, hell und dunkel: `{{bild:name|Beschreibung}}` */
const picture = async (name, alt) => {
  const data = await readFile(`${root}/website/programm/${name}.webp`), wide = data.toString('latin1', 12, 16) === 'VP8X';
  const [w, h] = wide ? [data.readUIntLE(24, 3) + 1, data.readUIntLE(27, 3) + 1] : [data.readUInt16LE(26) & 0x3fff, data.readUInt16LE(28) & 0x3fff];
  return `<picture><source srcset="programm/${name}-dunkel.webp" media="(prefers-color-scheme:dark)"><img src="programm/${name}.webp" width="${w / 2}" height="${h / 2}" alt="${esc(alt)}" loading="lazy" decoding="async"></picture>`;
};
const art = await readFile(`${root}/website/bilder.html`, 'utf8');
const types = await caseTypes([
  ['Reisen und Papiere', ['visa.application', 'passport.application', 'identity.application', 'citizenship.application', 'licence.application', 'application.general', 'information.request']],
  ['Diplomatie und Dokumente', ['treaty', 'diplomacy.relations', 'accreditation', 'document', 'document.delivery']],
  ['Handel und Geld', ['trade.order', 'trade.invoice', 'payment.transfer', 'payment.settlement', 'bank.account', 'bank.loan', 'securities.order']],
]);
const list = (group) => `<ul class="links">${docs.filter((d) => d[4] === group).map(([, to, name, text]) => `<li><a href="${rel('hilfe/index.html', to)}">${name}</a>${text ? `<span>${text}</span>` : ''}</li>`).join('')}</ul>`;

for (const file of (await readdir(`${root}/website/seiten`, { recursive: true })).filter((f) => f.endsWith('.html'))) {
  let raw = await readFile(`${root}/website/seiten/${file}`, 'utf8');
  for (const [all, name, alt] of raw.matchAll(/\{\{bild:([a-z-]+)\|([^}]+)\}\}/g)) raw = raw.replace(all, await picture(name, alt));
  const meta = JSON.parse(raw.match(/^<!-- (\{.*\}) -->/)[1]);
  const [hero, body] = raw.slice(raw.indexOf('-->') + 3).replaceAll('{{bilder}}', () => art).replaceAll('{{vorgangsarten}}', () => types).replaceAll('{{version}}', VERSION).replaceAll('{{repo}}', REPO).replaceAll('{{paket}}', `${REPO}/releases/download/v${VERSION}`).replace(/\{\{liste:(.+?)\}\}/g, (_, g) => list(g)).split('<!-- inhalt -->');
  await put(file, frame({ path: file, title: meta.titel, text: meta.text, area: meta.bereich, hero, body }));
}
for (const d of docs) await renderDoc(d);
await files();
await writeFile(`${out}/suche.json`, JSON.stringify(index));

// Jeder Verweis muss ankommen, sonst gilt der Bau als gescheitert.
const ids = new Map(), broken = [];
const pages = new Map(await Promise.all(written.map(async (p) => [p, await readFile(`${out}/${p}`, 'utf8')])));
for (const [p, html] of pages) ids.set(p, new Set([...html.matchAll(/ id="([^"]+)"/g)].map((m) => m[1])));
const data = new Set((await readdir(out, { recursive: true })).map((f) => f.replaceAll('\\', '/')));
for (const [p, html] of pages) for (const [, href] of html.matchAll(/<(?:a|link|img|source)\b[^>]*? (?:href|src|srcset)="([^"]+)"/g)) {
  if (/^(https?:|data:)/.test(href)) continue;
  const [file, hash] = href.split('#'), to = file ? posix.normalize(posix.join(posix.dirname(p), file)) : p;
  if (!data.has(to) || (hash && !ids.get(to)?.has(decodeURIComponent(hash)))) broken.push(`${p}: ${href}`);
}
if (broken.length) throw new Error(`Verweise ohne Ziel:\n${broken.join('\n')}`);
await rm(site, { recursive: true, force: true });
await rename(out, site);
console.log(`${written.length} Seiten gebaut: ${site}`);
