// Bildschirmfotos der Foren. Läuft im Container `playwright` im Netz des Prüfstands.
//
// Aufruf: node shots.mjs LISTE.json ZIELORDNER [BREITE AM TELEFON]
// Liste: [{ "name": "start", "url": "https://…", "user": "Mia", "password": "…", "acp": false }]
import { readFileSync, mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';

const { chromium } = createRequire('/pw/')('playwright');
const [list, target, phone = '360'] = process.argv.slice(2);
const pages = JSON.parse(readFileSync(list, 'utf8'));
const views = [[+phone, 'light'], [+phone, 'dark'], [1280, 'light'], [1280, 'dark']];
mkdirSync(target, { recursive: true });

const browser = await chromium.launch({ args: ['--ignore-certificate-errors'] });
const sessions = new Map();
const origin = (page) => page.base ?? page.url.replace(/index\.php.*$/, '').replace(/acp\/$/, '');

async function session(page) {
	const key = `${origin(page)}|${page.user ?? ''}|${page.acp ? 1 : 0}`;
	if (!sessions.has(key)) {
		sessions.set(key, (async () => {
			if (!page.user) return undefined;
			const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'de-DE' });
			const tab = await context.newPage();
			await tab.goto(`${origin(page)}${page.acp ? 'acp/' : ''}index.php?login/`);
			await tab.fill('input[name=username]', page.user);
			await tab.fill('input[name=password]', page.password);
			// Den Formularschlüssel trägt erst das JavaScript des Forums ein.
			await tab.waitForFunction(() => [...document.querySelectorAll('input[name=t]')].every((i) => i.value !== '' && i.value !== 'NOT_MODIFIED'));
			await Promise.all([tab.waitForNavigation(), tab.press('input[name=password]', 'Enter')]);
			if (await tab.locator('input[name=password]').count() > 0) throw new Error(`Anmeldung von ${page.user} an ${origin(page)} ist gescheitert.`);
			const state = await context.storageState();
			await context.close();
			return state;
		})());
	}
	return sessions.get(key);
}

let failed = 0;
async function shoot(page, [width, colorScheme]) {
	const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'de-DE', colorScheme, viewport: { width, height: width < 600 ? 780 : 900 }, storageState: await session(page), hasTouch: width < 600, isMobile: width < 600 });
	const tab = await context.newPage();
	const problems = [];
	tab.on('pageerror', (e) => problems.push(e.message));
	tab.on('console', (m) => m.type() === 'error' && !(page.status && m.text().includes(`status of ${page.status}`)) && problems.push(m.text()));
	const response = await tab.goto(page.url, { waitUntil: 'networkidle' });
	for (const step of page.click ?? []) await tab.click(step);
	const overflow = await tab.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
	await tab.screenshot({ path: `${target}/${page.name}-${width}-${colorScheme === 'dark' ? 'dunkel' : 'hell'}.png`, fullPage: page.full !== false });
	if (page.user && await tab.locator('form#loginForm, input[name=password][autocomplete=current-password]').count() > 0) problems.push('Anmeldung statt Inhalt');
	if (overflow > 0) problems.push(`${overflow} Pixel zu breit`);
	if (response.status() !== (page.status ?? 200)) problems.push(`Status ${response.status()}`);
	if (problems.length > 0) {
		failed++;
		console.log(`${page.name} ${width} ${colorScheme}: ${[...new Set(problems)].join(' | ').slice(0, 400)}`);
	}
	await context.close();
}

const queue = pages.flatMap((page) => views.filter(([w, c]) => !page.only || page.only.includes(`${w}-${c}`)).map((view) => [page, view]));
await Promise.all(Array.from({ length: 4 }, async () => {
	for (let job; (job = queue.shift()); ) await shoot(...job);
}));
await browser.close();
console.log(failed === 0 ? 'Alle Bilder ohne Auffälligkeiten.' : `${failed} Bilder mit Auffälligkeiten.`);
