// Macht die Bilder vom Programm für die Website: website/programm/*.webp
// Richtet dafür eine Kopie des letzten Commits mit erfundenen Staaten ein und räumt danach wieder auf.
// Aufruf: PLAYWRIGHT=/pfad/zu/node_modules/playwright-core node scripts/website/programm/bilder.mjs [--behalten]
import { execFileSync, spawn } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url)), root = resolve(here, '../../..');
const { chromium } = await import(`${process.env.PLAYWRIGHT ?? 'playwright'}/index.mjs`);
const work = realpathSync(mkdtempSync(join(tmpdir(), 'mulink-bilder-'))), copy = `${work}/kopie`, out = `${root}/website/programm`;
const keep = process.argv.includes('--behalten');
const password = randomBytes(12).toString('base64url');
const servers = [];
const free = () => new Promise((yes) => { const s = createServer().listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => yes(port)); }); });
let browser;
process.on('SIGINT', () => process.exit(130));
process.on('exit', () => { servers.forEach((s) => s.kill()); if (!keep) rmSync(work, { recursive: true, force: true }); });

mkdirSync(copy);
execFileSync('git', ['-C', root, 'archive', '-o', `${work}/stand.tar`, 'HEAD', 'app', 'lib', 'modules']);
execFileSync('tar', ['-xf', `${work}/stand.tar`, '-C', copy]);
for (const part of ['app', 'lib']) if (existsSync(`${root}/${part}/vendor`)) cpSync(`${root}/${part}/vendor`, `${copy}/${part}/vendor`, { recursive: true, verbatimSymlinks: true });

const ports = [await free(), await free()];
browser = await chromium.launch({ channel: process.env.CHANNEL ?? 'chrome', args: [`--host-resolver-rules=MAP navaria.example:80 127.0.0.1:${ports[0]}, MAP brauland.example:80 127.0.0.1:${ports[1]}`] });

// Kopfbild für Navaria aus den Zeichnungen der Website
const art = await browser.newPage({ viewport: { width: 1800, height: 520 } });
await art.setContent(`<style>body{margin:0;background:#1c2f8f;--foam:#8fb0ff}</style>${readFileSync(`${root}/website/bilder.html`, 'utf8')}<svg width="1800" height="520" viewBox="0 0 1800 520"><circle cx="1270" cy="330" r="300" fill="#ffd75e"/><path d="M0 400h1800v120H0z" fill="#2446e0"/><use href="#navaria" x="1040" y="70" width="460" height="406"/><use href="#ship" x="760" y="350" width="170" height="120"/><use href="#ship" x="1590" y="400" width="110" height="78"/></svg>`);
await art.screenshot({ path: `${work}/hafen.png` });
await art.close();

const made = JSON.parse(execFileSync('php', [`${here}/daten.php`, copy, `${work}/navaria`, `${work}/brauland`, password, `${work}/hafen.png`], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim().split('\n').pop());
for (const [i, name] of ['navaria', 'brauland'].entries()) servers.push(spawn('php', [`${copy}/app/bin/console`, 'server', `--daten=${work}/${name}`, `--port=${ports[i]}`, '--prozesse=1'], { stdio: 'ignore' }));
for (const port of ports) for (let i = 0; ; i++) {
  if (await fetch(`http://127.0.0.1:${port}/.well-known/mulink.json`).then((r) => r.ok, () => false)) break;
  if (i > 60) throw new Error(`Der Server auf Port ${port} antwortet nicht.`);
  await new Promise((r) => setTimeout(r, 100));
}

const design = (template) => execFileSync('php', ['-r', `require '${copy}/app/src/bootstrap.php'; $a = new MuLink\\Standalone\\App(MuLink\\Standalone\\Paths::detect('${work}/navaria')); $n = $a->node(); $s = $n->states()->default(); $d = $n->settings->get($s->id, 'design', []); $d['template'] = '${template}'; $n->settings->set($s->id, 'design', $d);`]);

mkdirSync(out, { recursive: true });
const sizes = {};
const shoot = async (name, host, login, path, width, height, part) => {
  for (const scheme of ['light', 'dark']) {
    const context = await browser.newContext({ viewport: { width, height }, colorScheme: scheme, locale: 'de-DE', timezoneId: 'Europe/Berlin', deviceScaleFactor: 2 });
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    if (login) {
      await page.goto(`http://${host}/anmelden`);
      await page.fill('input[name=login]', login);
      await page.fill('input[name=password]', password);
      await page.locator('main button[type=submit]').click();
      await page.waitForLoadState();
    }
    const response = await page.goto(`http://${host}${path}`);
    if (response.status() !== 200) throw new Error(`${response.status()} ${path}`);
    await page.evaluate(() => document.fonts.ready);
    const png = await page.screenshot(part ? { fullPage: true, clip: await part(page) } : {});
    // Chrome rechnet das Bild selbst in WebP um. Dafür ist kein weiteres Programm nötig.
    const data = await (await context.newPage()).evaluate(async (src) => {
      const image = new Image(); image.src = src; await image.decode();
      const canvas = Object.assign(document.createElement('canvas'), { width: image.naturalWidth, height: image.naturalHeight });
      canvas.getContext('2d').drawImage(image, 0, 0);
      return canvas.toDataURL('image/webp', 0.82).split(',')[1];
    }, `data:image/png;base64,${png.toString('base64')}`);
    const file = `${name}${scheme === 'dark' ? '-dunkel' : ''}.webp`, bytes = Buffer.from(data, 'base64');
    writeFileSync(`${out}/${file}`, bytes);
    sizes[file] = `${Math.round(bytes.length / 1024)} KB`;
    await context.close();
  }
};
const N = 'navaria.example';
// Vom Vorgang nur den Verlauf
const history = (page) => page.evaluate(() => {
  const title = [...document.querySelectorAll('main h2')].find((h) => h.textContent.trim() === 'Verlauf').getBoundingClientRect();
  return { x: 0, y: Math.round(title.top + scrollY - 30), width: innerWidth, height: 530 };
});
await Promise.all([
  shoot('uebersicht', N, 'Clara', '/', 1100, 690),
  shoot('verlauf', N, 'Clara', `/vorgaenge/${made.visum}`, 900, 900, history),
  shoot('land', N, 'Clara', '/wirtschaft/land', 1100, 860),
]);
for (const template of ['banner', 'kanzlei', 'residenz']) {
  design(template);
  await shoot(`vorlage-${template}`, N, '', '/', 1100, 868);
}
await browser.close();
console.log(sizes);
if (keep) console.log(work);
process.exit(0);
