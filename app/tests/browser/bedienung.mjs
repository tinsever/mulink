// Bedienung im echten Browser: Tastatur, Menü am Telefon, Figurenwechsel, Ansicht, Mitteilungen, Wartung, Druck, ohne JavaScript.
// Aufruf: PLAYWRIGHT=… node bedienung.mjs <Basis> <Zielordner für Bilder>   Betreiber: Leitung, Kennwort wie in einrichtung.mjs
import { mkdirSync } from 'node:fs';
const { chromium } = await import(`${process.env.PLAYWRIGHT ?? 'playwright'}/index.mjs`);
const [base, out] = process.argv.slice(2);
mkdirSync(out, { recursive: true });
const browser = await chromium.launch();
const problems = [];
const expect = (ok, text) => { console.log(`${ok ? 'ok    ' : 'FEHLER'} ${text}`); if (!ok) problems.push(text); };
const seite = (route) => `${base}/index.php?r=${route}`;
const fresh = async (options = {}) => {
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, colorScheme: 'light', locale: 'de-DE', ...options });
  const page = await context.newPage();
  page.setDefaultTimeout(6000);
  page.on('pageerror', (e) => expect(false, `Skriptfehler: ${e.message}`));
  return page;
};
const login = async (page, password = 'Leuchtturm-Hafen-7') => {
  await page.goto(seite('anmelden'));
  await page.fill('input[name=login]', 'Leitung');
  await page.fill('input[name=password]', password);
  await page.locator('main button[type=submit]').click();
  await page.waitForLoadState();
};
const focused = (page) => page.evaluate(() => { const e = document.activeElement; return e.getAttribute('name') ?? e.id ?? e.className; });

const page = await fresh();
await page.goto(seite('post'));
expect(page.url().includes('zurueck='), 'Gäste landen bei der Anmeldung');
await login(page, 'falsch-falsch');
expect((await page.locator('main').innerText()).includes('Name oder Kennwort stimmt nicht.'), 'Falsches Kennwort wird gemeldet');
expect(await focused(page) === 'password', 'Der Fokus steht im Kennwortfeld');
expect((await page.title()).startsWith('Fehler:'), 'Der Fenstertitel nennt den Fehler');
await login(page);
expect(await page.locator('.app-tools details').last().locator('.app-tool-name').innerText() === 'Leitung', 'Anmeldung klappt');

// Tastatur
await page.goto(seite('post'));
await page.keyboard.press('Tab');
const skip = page.locator('.app-skip');
expect(await skip.evaluate((e) => e === document.activeElement && e.getBoundingClientRect().top >= 0), 'Der Sprunglink kommt zuerst und wird sichtbar');
await page.keyboard.press('Enter');
await page.keyboard.press('Tab');
expect(await page.evaluate(() => document.getElementById('inhalt').contains(document.activeElement)), 'Er führt in den Inhalt');
const drop = page.locator('.app-tools details').last();
await drop.locator('summary').focus();
await page.keyboard.press('Enter');
expect(await drop.evaluate((e) => e.open), 'Das Kontomenü öffnet mit der Tastatur');
await page.screenshot({ path: `${out}/kontomenue-1280-light.png` });
await page.keyboard.press('Tab');
await page.keyboard.press('Escape');
expect(await drop.evaluate((e) => !e.open && e.querySelector('summary') === document.activeElement), 'Escape schließt es und gibt den Fokus zurück');
const outline = await drop.locator('summary').evaluate((e) => getComputedStyle(e).outlineStyle);
expect(outline !== 'none', 'Der Fokus ist sichtbar');

// Ansicht
await drop.locator('summary').click();
await drop.getByRole('button', { name: 'Dunkel' }).click();
expect(await page.evaluate(() => document.documentElement.dataset.theme) === 'dark', 'Dunkle Ansicht gilt sofort');
await page.goto(seite('figuren'));
expect(await page.evaluate(() => document.documentElement.dataset.theme) === 'dark', 'Sie bleibt auf der nächsten Seite');
await page.locator('.app-tools details').last().locator('summary').click();
await page.getByRole('button', { name: 'Automatisch' }).click();

// Figuren
for (const kind of ['Probe', 'Zweite Probe']) { // zwei, damit der Wechsel auch auf einer frischen Instanz geht
  const name = `${kind} ${Date.now() % 100000}`;
  await page.goto(seite('figuren/neu'));
  await page.fill('input[name=name]', name);
  await page.locator('main form button[type=submit]').first().click();
  await page.waitForLoadState();
  expect((await page.locator('main').innerText()).includes(name), `Eine Figur lässt sich anlegen: ${kind}`);
}
await page.goto(seite('mitteilungen'));
const current = await page.locator('.app-acting .app-figure-name').innerText();
await page.locator('.app-acting .app-figure summary').click();
await page.screenshot({ path: `${out}/figurenwechsel-1280-light.png` });
const other = page.locator('.app-acting .app-figure-panel button').first();
const target = (await other.locator('span').last().innerText()).trim();
await other.click();
await page.waitForLoadState();
expect(await page.locator('.app-acting .app-figure-name').innerText() === target && target !== current, `Figurenwechsel von ${current} zu ${target}`);
expect(page.url().includes('mitteilungen'), 'Nach dem Wechsel steht man auf derselben Seite');

// Mitteilungen
if (await page.getByRole('button', { name: 'Alle als gelesen markieren' }).count() > 0) {
  await page.getByRole('button', { name: 'Alle als gelesen markieren' }).click();
  await page.waitForLoadState();
  expect(await page.locator('.app-bell .app-dot').count() === 0, 'Der Zähler verschwindet, wenn alles gelesen ist');
}

// Telefon
const phone = await fresh({ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true, storageState: await page.context().storageState() });
await phone.goto(seite('vorgaenge'));
expect(!await phone.locator('#menue').isVisible(), 'Am Telefon ist das Menü zu');
expect((await phone.locator('.app-acting').innerText()).includes(target), 'Die handelnde Figur steht über der Seite');
await phone.locator('.app-acting summary').tap();
expect(await phone.locator('.app-acting .app-figure-panel button').first().isVisible(), 'Dort lässt sie sich auch wechseln');
await phone.keyboard.press('Escape');
await phone.locator('.app-menu-button').tap();
expect(await phone.locator('#menue').isVisible(), 'Das Menü öffnet sich');
expect(await phone.locator('#menue a[aria-current=page]').innerText() === 'Vorgänge', 'Die aktuelle Seite ist markiert');
await phone.waitForTimeout(400);
await phone.screenshot({ path: `${out}/menue-360-light.png` });
const inside = () => phone.evaluate(() => document.getElementById('menue').contains(document.activeElement) && document.activeElement.textContent.trim());
const first = await inside();
await phone.keyboard.press('Shift+Tab');
const last = await inside();
expect(first === 'Menü schließen' && last && last !== first, `Rückwärts mit Tab bleibt man im offenen Menü: ${first}, ${last}`);
await phone.keyboard.press('Tab');
expect(await inside() === first, 'Vorwärts geht es vom Ende wieder an den Anfang');
await phone.keyboard.press('Escape');
expect(!await phone.locator('#menue').isVisible(), 'Escape schließt das Menü');
await phone.locator('.app-menu-button').tap();
const area = phone.locator('#menue details').filter({ has: phone.locator('a[href*="register"]') });
await area.locator('summary').tap();
expect(await phone.locator('#menue details').first().evaluate((e) => e.open) && await phone.locator('#menue').isVisible(), 'Ein Bereich klappt auf und bleibt offen');
await phone.locator('#menue').getByRole('link', { name: 'Register', exact: true }).tap();
await phone.waitForLoadState();
expect(await phone.locator('h1').innerText() === 'Register' && !await phone.locator('#menue').isVisible(), 'Ein Menüpunkt führt weiter');
const small = await phone.evaluate(() => [...document.querySelectorAll('button, .mu-button, .app-tool, summary, input:not([type=hidden]):not([type=checkbox]):not([type=radio])')].filter((e) => e.checkVisibility()).map((e) => [e.textContent.trim().slice(0, 30), e.getBoundingClientRect()]).filter(([, r]) => r.width > 1 && (r.width < 24 || r.height < 24)).map(([t]) => t));
expect(small.length === 0, `Alle Schaltflächen sind groß genug ${small.join(', ')}`);

// Ohne JavaScript
const plain = await fresh({ javaScriptEnabled: false, storageState: await page.context().storageState(), viewport: { width: 360, height: 740 } });
await plain.goto(seite('post'));
await plain.locator('.app-menu-button').click();
expect(await plain.locator('#menue').isVisible(), 'Ohne JavaScript öffnet sich das Menü ebenso');
await plain.locator('#menue').getByRole('link', { name: 'Übersicht' }).click();
expect(await plain.locator('h1').count() === 1, 'und führt weiter');

// Breites Menü: Die Bereiche sind Aufklappmenüs, immer nur eines ist offen.
await page.goto(seite('mitteilungen'));
const areas = page.locator('.app-nav > details');
await areas.first().locator('summary').click();
await areas.last().locator('summary').click();
expect(await areas.evaluateAll((all) => all.filter((e) => e.open).length) === 1 && await areas.last().getByRole('link', { name: 'Server' }).isVisible(), 'Es ist immer nur ein Bereich offen');
await page.screenshot({ path: `${out}/technik-1280-light.png` });
expect(await areas.last().locator('ul').evaluate((e) => { const r = e.getBoundingClientRect(); return r.left >= 0 && r.right <= document.documentElement.clientWidth; }), 'Er bleibt im Fenster');
await page.keyboard.press('Escape');
expect(await areas.evaluateAll((all) => all.every((e) => !e.open)), 'Escape schließt ihn');

// Wartung
await page.goto(seite('verwaltung/server'));
const maintenance = page.locator('form:has(input[name=_form][value=wartung])');
await maintenance.locator('input[name=maintenance]').check();
await maintenance.locator('textarea').fill('Wir ziehen gerade um. Heute Abend geht es weiter.');
await maintenance.locator('button[type=submit]').click();
await page.waitForLoadState();
const guest = await fresh();
expect((await guest.goto(`${base}/`)).status() === 503 && (await guest.locator('body').innerText()).includes('Heute Abend geht es weiter.'), 'Gäste sehen den Hinweis zur Wartung');
await guest.screenshot({ path: `${out}/wartung-1280-light.png` });
expect((await guest.goto(`${base}/index.php?x=mulink`)).status() === 200, 'Andere Staaten erreichen den Server weiterhin');
await page.goto(seite(''));
await page.screenshot({ path: `${out}/wartung-betreiber-1280-light.png` });
await page.goto(seite('verwaltung/server'));
await page.locator('form:has(input[name=_form][value=wartung]) input[name=maintenance]').uncheck();
await page.locator('form:has(input[name=_form][value=wartung]) button[type=submit]').click();
await page.waitForLoadState();
expect((await guest.goto(`${base}/`)).status() === 200, 'Danach ist die Seite wieder offen');
await guest.screenshot({ path: `${out}/gast-1280-light.png`, fullPage: true });

// Druck, mit einer Figur, die einen Nachweis besitzt
let credential = page.locator('main a[href*="nachweise/"]').filter({ hasNotText: /ausstellen|prüfen/i }).first();
const names = await page.goto(seite('figuren')).then(() => page.locator('.app-acting .app-figure-panel button').allTextContents());
for (const figure of ['', ...names.map((n) => n.trim())]) {
  if (figure !== '') {
    await page.locator('.app-acting .app-figure summary').click();
    await page.locator('.app-acting .app-figure-panel button').filter({ hasText: figure.replace(/^\S+\s+(?=\S+\s)/, '') }).first().click();
    await page.waitForLoadState();
  }
  await page.goto(seite('nachweise'));
  if (await credential.count() > 0) break;
}
if (await credential.count() === 0) console.log('       Kein Nachweis vorhanden, der Druck bleibt ungeprüft');
else {
  await credential.click();
  await page.waitForLoadState();
  await page.emulateMedia({ media: 'print', colorScheme: 'dark' });
  expect(!await page.locator('.app-nav').isVisible() && !await page.locator('.app-acting').isVisible() && !await page.locator('.app-tools').isVisible(), 'Im Druck fehlen Menü und Werkzeuge');
  expect(await page.evaluate(() => getComputedStyle(document.body).backgroundColor) === 'rgb(255, 255, 255)', 'Gedruckt wird immer hell');
  expect(await page.locator('.mu-credential .mu-badge').evaluate((e) => getComputedStyle(e).backgroundColor) === 'rgb(255, 255, 255)', 'Auch der Ausweis ist hell');
  expect(!(await page.locator('.mu-copy').evaluateAll((all) => all.some((e) => e.checkVisibility()))) && !await page.getByRole('heading', { name: 'Vorzeigen' }).isVisible(), 'Link und Prüfcode zum Kopieren werden nicht gedruckt');
  await page.screenshot({ path: `${out}/druck-nachweis.png`, fullPage: true });
}
await page.emulateMedia({ media: 'screen', colorScheme: 'light' });
await page.locator('.app-tools details').last().locator('summary').click();
await page.getByRole('button', { name: 'Abmelden' }).click();
await page.waitForLoadState();
await page.goto(seite('konto'));
expect(page.url().includes('anmelden'), 'Nach dem Abmelden ist das Konto zu');
await browser.close();
console.log(problems.length === 0 ? 'Alles in Ordnung.' : `${problems.length} Fehler`);
process.exit(problems.length === 0 ? 0 : 1);
