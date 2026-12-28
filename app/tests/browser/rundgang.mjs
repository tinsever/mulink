// Öffnet alle erreichbaren Seiten einer Instanz und prüft Breite, Skriptfehler und Barrierefreiheit (axe-core, WCAG 2.2 AA).
// Aufruf: PLAYWRIGHT=… AXE=/pfad/axe.min.js node rundgang.mjs <Basis> <Name> <Kennwort> [Zielordner für Bilder]
// Mit TEIL=1 (breit) und TEIL=2 (schmal) laufen zwei Hälften gleichzeitig.
import { mkdirSync, readFileSync } from 'node:fs';
const { chromium } = await import(`${process.env.PLAYWRIGHT ?? 'playwright'}/index.mjs`);
const [base, name, password, out] = process.argv.slice(2);
if (out) mkdirSync(out, { recursive: true });
const axe = process.env.AXE ? readFileSync(process.env.AXE, 'utf8') : '';
const browser = await chromium.launch();
const problems = new Map();
const report = (text, where) => problems.set(text, [...(problems.get(text) ?? []), where]);
const first = await browser.newContext({ locale: 'de-DE' });
const login = await first.newPage();
await login.goto(`${base}/index.php?r=anmelden`);
await login.fill('input[name=login]', name);
await login.fill('input[name=password]', password);
await login.locator('main button[type=submit]').click();
await login.waitForLoadState();
const storageState = await first.storageState();
const seen = new Set(['/']);
const queue = ['/'];
const skip = /^\/(entwicklung|abmelden|verwaltung\/server\/sicherungen\/|(dokumente|vorgaenge)\/.*\/datei)/;
/** Der Weg einer Seite, ob die Adresse umgeschrieben ist oder `index.php?r=…` heißt. Andere Angaben zählen nicht. */
const route = (url) => {
  const path = url.pathname.slice(new URL(base).pathname.replace(/\/$/, '').length);
  return path === '/index.php' ? `/${url.searchParams.get('r') ?? ''}` : path;
};
let busy = 0;
// evaluate() kennt keine Zeitgrenze, eine hängende Seite hielte sonst den ganzen Rundgang an
const within = (work, step) => {
  let timer;
  return Promise.race([work, new Promise((_, no) => { timer = setTimeout(() => no(new Error(`${step} nach 20 s nicht fertig`)), 20000); })]).finally(() => clearTimeout(timer));
};
const all = [[1280, 'light'], [1280, 'dark'], [320, 'light'], [360, 'dark']];
const chosen = { 1: all.slice(0, 2), 2: all.slice(2) }[process.env.TEIL] ?? all;
const worker = async () => {
  const views = [];
  for (const [width, colorScheme] of chosen) {
    const context = await browser.newContext({ viewport: { width, height: width < 700 ? 740 : 900 }, colorScheme, storageState, locale: 'de-DE' });
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    const label = `${width} ${colorScheme}`;
    page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) report(`Konsole: ${m.text()}`, `${page.url()} ${label}`); });
    page.on('pageerror', (e) => report(`Skriptfehler: ${e.message}`, page.url()));
    views.push([page, label]);
  }
  while (queue.length > 0 || busy > 0) {
    const path = queue.shift();
    if (path === undefined) { await new Promise((r) => setTimeout(r, 50)); continue; }
    busy++;
    try {
      await Promise.all(views.map(async ([page, label]) => {
        const response = await page.goto(`${base}/index.php?r=${path.slice(1)}`).catch((e) => (String(e).includes('Download') ? null : Promise.reject(e)));
        if (response === null) return;
        if (response.status() !== 200) report(`Status ${response.status()}`, path);
        if (page === views[0][0]) {
          for (const link of await page.locator('a[href]').evaluateAll((all) => all.map((a) => a.href))) {
            const short = link.startsWith(`${base}/`) ? route(new URL(link)) : '';
            if (short !== '' && !seen.has(short) && !skip.test(short) && seen.size < 220) { seen.add(short); queue.push(short); }
          }
        }
        await within(page.evaluate(() => document.fonts.ready.then(() => true)), `Schriften bei ${label}`);
        const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (wide > 0) report(`Zu breit bei ${label}`, `${path} (${wide}px)`);
        if (process.env.AXE && !label.startsWith('360')) {
          await page.evaluate(axe);
          const result = await within(page.evaluate(() => window.axe.run(document, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })), `axe bei ${label}`);
          for (const v of result.violations) for (const node of v.nodes) report(`${v.id} (${v.impact}): ${v.help} · ${node.target.join(' ')} · ${node.failureSummary.split('\n').slice(1, 2).join(' ').trim().slice(0, 160)}`, `${path} ${label}`);
        }
        if (out && !path.includes('%')) await page.screenshot({ path: `${out}/${(path.slice(1).replaceAll(/[^a-z0-9.@-]+/gi, '_') || 'start').slice(0, 80)}-${label.replace(' ', '-')}.png`, fullPage: true });
      }));
    } catch (e) { report(`Abbruch: ${String(e).split('\n')[0]}`, path); }
    busy--;
  }
};
await Promise.all([worker(), worker(), worker()]);
await browser.close();
console.log(`${seen.size} Seiten geöffnet, ${chosen.map((v) => v.join(' ')).join(', ')}`);
for (const [text, where] of [...problems].sort((a, b) => b[1].length - a[1].length)) console.log(`${String(where.length).padStart(4)} × ${text}\n       ${[...new Set(where)].slice(0, 3).join('\n       ')}`);
process.exit(problems.size === 0 ? 0 : 1);
