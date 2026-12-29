// Einrichtung im Browser von Anfang bis Ende, mit Bildern.
// Aufruf: PLAYWRIGHT=/pfad/zu/node_modules/playwright node einrichtung.mjs http://localhost:8102 /ziel/bilder /pfad/zu/daten
import { mkdirSync, readFileSync, readdirSync } from 'node:fs';
const { chromium } = await import(`${process.env.PLAYWRIGHT ?? 'playwright'}/index.mjs`);
const [base, out, data] = process.argv.slice(2);
mkdirSync(out, { recursive: true });
const browser = await chromium.launch();
const problems = [];
const expect = (ok, text) => { console.log(`${ok ? 'ok    ' : 'FEHLER'} ${text}`); if (!ok) problems.push(text); };
const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, colorScheme: 'light', acceptDownloads: true, locale: 'de-DE' });
const page = await context.newPage();
page.on('console', (m) => { if (m.type() === 'error' && !/ (403|404|422) /.test(m.text())) expect(false, `Konsole: ${m.text()}`); });
page.on('pageerror', (e) => expect(false, `Skriptfehler: ${e.message}`));
const shot = async (name) => {
  for (const [width, theme] of [[1280, 'light'], [768, 'dark'], [360, 'light'], [360, 'dark']]) {
    await page.setViewportSize({ width, height: width < 700 ? 740 : 900 });
    await page.emulateMedia({ colorScheme: theme });
    const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (wide > 0) expect(false, `${name} ist bei ${width}px um ${wide}px zu breit`);
    await page.screenshot({ path: `${out}/${name}-${width}-${theme}.png`, fullPage: true });
  }
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.emulateMedia({ colorScheme: 'light' });
};
const h1 = () => page.locator('h1').innerText();
const next = async (text) => { await page.getByRole('button', { name: text, exact: true }).click(); await page.waitForLoadState(); };

await page.goto(`${base}/`);
expect(await h1() === 'µLink einrichten', 'Startseite führt zur Einrichtung');
await shot('einrichtung-1-start');
await page.fill('input[name=code]', readdirSync(data).find((f) => f.startsWith('einrichtungscode-')));
await next('Beginnen');
expect(await h1() === 'Wo sollen die Daten liegen?', 'Schritt Datenbank');

// Ein zweiter Browser darf nicht mitmachen
const stranger = await browser.newContext();
const other = await stranger.newPage();
await other.goto(`${base}/index.php?r=datenbank`);
expect((await other.locator('.mu-notice.mu-warning').innerText()).includes('anderen Browser'), 'Fremde Browser sehen den Hinweis');
expect(await other.locator('input[name=code]').count() === 1, 'Fremde Browser brauchen den Code');
await other.screenshot({ path: `${out}/einrichtung-fremd-1280-light.png` });
await stranger.close();

await shot('einrichtung-2-datenbank');
if (process.env.MYSQL) {
  const [host, name, user, password] = process.env.MYSQL.split(',');
  await page.getByLabel('MySQL oder MariaDB').first().check();
  await page.fill('input[name=host]', host);
  await page.fill('input[name=dbname]', name);
  await page.fill('input[name=user]', user);
  await page.fill('input[name=dbpassword]', 'falsch');
  await next('Prüfen und weiter');
  expect((await page.locator('.mu-notice.mu-danger').innerText()).includes('stimmen nicht'), 'Falsches Datenbankkennwort wird erklärt');
  await page.fill('input[name=dbpassword]', password);
}
await next('Prüfen und weiter');
expect(await h1() === 'Dein Konto als Betreiber', 'Schritt Konto');
await page.fill('input[name=name]', 'Leitung');
await page.fill('input[name=email]', 'leitung@navaria.example');
await page.fill('input[name=password]', 'Leuchtturm-Hafen-7');
await page.fill('input[name=repeat]', 'etwas anderes');
await next('Weiter');
expect(await page.locator('.mu-error').innerText() === 'Die beiden Kennwörter sind verschieden.', 'Fehler steht am Feld');
expect(await page.evaluate(() => document.activeElement?.getAttribute('name')) === 'repeat', 'Der Fokus steht auf dem beanstandeten Feld');
await shot('einrichtung-3-konto');
await page.fill('input[name=password]', 'Leuchtturm-Hafen-7');
await page.fill('input[name=repeat]', 'Leuchtturm-Hafen-7');
await next('Weiter');
expect(await h1() === 'Dein Land', 'Schritt Land');
await page.locator('input[name=name]').pressSequentially('Freie Republik Süd-Navaria');
expect(await page.inputValue('input[name=handle]') === 'sued-navaria', 'Das Kürzel wird vorgeschlagen');
await shot('einrichtung-4-land');
await next('Weiter');
expect(await h1() === 'Zwei Dinge für deinen Tresor', 'Schritt Schlüssel');
await page.check('input[name=sure]');
await next('Einrichtung abschließen');
expect((await page.locator('.mu-notice.mu-danger').innerText()).includes('zuerst die Wiederherstellungsdatei'), 'Ohne Datei geht es nicht weiter');
const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Datei herunterladen' }).click()]);
const recovery = JSON.parse(readFileSync(await download.path(), 'utf8'));
expect(recovery.kind === 'recovery' && recovery.rootSecret.length > 40, 'Die Wiederherstellungsdatei ist vollständig');
expect((await page.locator('.mu-copy textarea').inputValue()).length === 24, 'Das Kennwort der Sicherungen wird gezeigt');
await shot('einrichtung-5-schluessel');
await page.check('input[name=sure]');
await next('Einrichtung abschließen');
expect(await page.locator('.app-tool-name').first().innerText() === 'Leitung', 'Das neue Konto ist angemeldet');

// Einfach verbinden
expect(await h1() === 'Was möchtest du machen?', 'Danach kommt die Frage nach dem Ziel');
await shot('einrichtung-6-ziel');
await next('Weiter');
expect(await h1() === 'Was möchtest du verbinden?', 'Bausteine');
expect(!await page.locator('.mu-choice', { hasText: 'Post' }).locator('input[type=text]').first().isVisible().catch(() => false), 'Felder eines ausgeschalteten Bausteins sind versteckt');
await shot('einrichtung-7-bausteine');
await next('Weiter');
expect(await h1() === 'Mit welchem Land möchtest du dich verbinden?', 'Partnerland');
await shot('einrichtung-8-partner');
await next('Überspringen');
expect((await page.locator('main').innerText()).includes('ist eingerichtet'), 'Die Einrichtung ist fertig');
await shot('einrichtung-9-fertig');
const menu = (await page.locator('nav a').allInnerTexts()).map((t) => t.trim()).filter((t) => t !== '');
console.log(`Menü: ${menu.join(', ')}`);
expect(!menu.some((t) => /Behörden|Ämter|Vorgänge|Figuren|Nachweise|Verwaltung/.test(t)), 'Das Menü zeigt nur die Bausteine');
for (const route of ['flughafen', 'einstellungen', 'verwaltung/server/start']) {
  await page.goto(`${base}/index.php?r=${route}`);
  await shot(`einfach-${route.replaceAll('/', '-')}`);
}

// Größer werden, erst mit Wirtschaft, dann als ganzer Staat. Die Prüfungen danach brauchen ihn.
const goal = async (text) => { await page.goto(`${base}/index.php?r=einrichten/ziel`); await page.getByLabel(text).check(); await next('Übernehmen'); };
await goal('Mit Wirtschaft');
await shot('wirtschaft-1-bausteine');
await next('Weiter');
expect(await h1() === 'Wie soll die Wirtschaft laufen?', 'Schritt Wirtschaft');
await shot('wirtschaft-2-tiefe');
await next('Weiter');
await next('Überspringen');
await shot('wirtschaft-3-fertig');
await goal('Ganzer Staat');
await shot('staat-1-bausteine');
await next('Weiter');
if (await h1() === 'Wie soll die Wirtschaft laufen?') await next('Weiter');
expect(await h1() === 'Wie groß soll die Verwaltung sein?', 'Schritt Verwaltung');
await shot('staat-2-verwaltung');
await next('Weiter');
await next('Überspringen');
await shot('staat-3-fertig');
await page.goto(`${base}/index.php?r=verwaltung/server/start`);
expect(await h1() === 'Dein Server', 'Selbsttest und Cronjob stehen auf einer Seite');
await shot('staat-4-server');
const again = await page.goto(`${base}/index.php?r=datenbank`);
expect(again.status() === 404, 'Die Einrichtung ist gesperrt');
await browser.close();
console.log(problems.length === 0 ? 'Alles in Ordnung.' : `${problems.length} Fehler`);
process.exit(problems.length === 0 ? 0 : 1);
