// Aktualisierung über die Oberfläche: kaputtes Paket, neue Version, Rückweg.
// Aufruf: PLAYWRIGHT=… node aktualisierung.mjs <Basis> <neues Paket> <Zielordner für Bilder>   Konto Leitung aus einrichtung.mjs
// Das neue Paket baut MULINK_TESTVERSION=1.0.1 scripts/build-app.sh --ziel=…
import { mkdirSync, readFileSync, writeFileSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
const { chromium } = await import(`${process.env.PLAYWRIGHT ?? 'playwright'}/index.mjs`);
const [base, zip, out] = process.argv.slice(2);
mkdirSync(out, { recursive: true });
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, colorScheme: 'light', locale: 'de-DE' });
page.setDefaultTimeout(8000);
const problems = [];
const expect = (ok, text) => { console.log(`${ok ? 'ok    ' : 'FEHLER'} ${text}`); if (!ok) problems.push(text); };
const seite = (route) => `${base}/index.php?r=${route}`;
const body = () => page.locator('main').innerText();
const shot = (name) => page.screenshot({ path: `${out}/${name}-1280-light.png`, fullPage: true });
const password = 'Leuchtturm-Hafen-7';

await page.goto(seite('anmelden'));
await page.fill('input[name=login]', 'Leitung');
await page.fill('input[name=password]', password);
await page.locator('main button[type=submit]').click();
await page.goto(seite('verwaltung/server/aktualisierung'));
const old = (await body()).match(/Version (\S+)/)[1];
await shot('aktualisierung-1');

const broken = `${mkdtempSync(`${tmpdir()}/mu-`)}/kaputt.zip`;
const bytes = readFileSync(zip);
// Mehrere Stellen, denn eine einzelne träfe vielleicht nur unwichtige Angaben im Archiv.
for (let i = 0; i < 2000; i += 100) bytes[Math.floor(bytes.length / 2) + i] ^= 0xff;
writeFileSync(broken, bytes);
await page.setInputFiles('input[name=package]', broken);
await page.getByRole('button', { name: 'Paket prüfen' }).click();
expect(await page.locator('.mu-notice.mu-danger').count() > 0, `Beschädigtes Paket wird abgelehnt: ${(await page.locator('.mu-notice.mu-danger').first().innerText()).trim()}`);
await shot('aktualisierung-2-beschaedigt');

await page.setInputFiles('input[name=package]', zip);
await page.getByRole('button', { name: 'Paket prüfen' }).click();
const version = (await page.locator('h1').innerText()).match(/Version (\S+) einspielen/)?.[1];
expect(version !== undefined && version !== old, `Das Paket enthält Version ${version}, installiert ist ${old}`);
await shot('aktualisierung-3-bestaetigen');
await page.fill('input[name=current]', 'falsch-falsch');
await page.getByRole('button', { name: 'Jetzt einspielen' }).click();
expect((await body()).includes('Kennwort stimmt nicht'), 'Ohne richtiges Kennwort geschieht nichts');
await page.fill('input[name=current]', password);
const start = Date.now();
await page.getByRole('button', { name: 'Jetzt einspielen' }).click();
await page.waitForLoadState();
expect((await body()).includes(`Version ${version} ist eingespielt.`), `Version ${version} ist nach ${((Date.now() - start) / 1000).toFixed(1)} Sekunden eingespielt`);
expect((await body()).includes(`Version ${old} wiederherstellen`), 'Der Rückweg wird angeboten');
await shot('aktualisierung-4-fertig');
await page.goto(seite('verwaltung/server/sicherungen'));
expect((await body()).includes('Vor einer Aktualisierung'), 'Vorher ist eine Sicherung entstanden');
expect((await page.goto(`${base}/rueckweg.php`)).status() === 404, 'Der Rückweg ist ohne Schlüssel verschlossen');

// Der Rückweg muss auch gehen, wenn die neue Version nicht mehr startet. Dafür gibt es die Datei rueckweg.php mit Cookie.
await page.goto(seite('verwaltung/server/aktualisierung'));
await page.fill('input[name=current]', password);
await page.getByRole('button', { name: `Version ${old} wiederherstellen` }).click();
await page.waitForLoadState();
expect((await body()).includes(`Version ${old} ist wiederhergestellt.`), `Version ${old} läuft wieder`);
await page.goto(seite('post'));
expect(await page.locator('h1').count() === 1, 'Die Seiten öffnen sich nach dem Rückweg');
await browser.close();
console.log(problems.length === 0 ? 'Alles in Ordnung.' : `${problems.length} Fehler`);
process.exit(problems.length === 0 ? 0 : 1);
