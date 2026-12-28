// Prüft in einem echten Browser, was vom JavaScript und vom Stil des Forums abhängt. Läuft im Container `playwright` im Netz des Prüfstands.
//
// Aufruf: node browser.mjs
import { createRequire } from 'node:module';

const { chromium } = createRequire('/pw/')('playwright');
const A = 'https://wsc-a.test/', page = (route) => `${A}index.php?mulink/${route}`;
let passed = 0, failed = 0;
const ok = (what, condition, detail = '') => {
	condition ? passed++ : failed++;
	console.log(condition ? `  ok      ${what}` : `  FEHLER  ${what}: ${JSON.stringify(detail).slice(0, 900)}`);
};
const browser = await chromium.launch({ args: ['--ignore-certificate-errors'] });
const open = async (options = {}) => {
	const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'de-DE', viewport: { width: 1280, height: 900 }, ...options });
	const tab = await context.newPage();
	tab.setDefaultTimeout(15000);
	tab.on('pageerror', (e) => ok('keine Skriptfehler', false, e.message));
	return tab;
};
const login = async (name, password, acp = false) => {
	const tab = await open();
	await tab.goto(`${A}${acp ? 'acp/' : ''}index.php?login/`);
	await tab.fill('input[name=username]', name);
	await tab.fill('input[name=password]', password);
	// Den Formularschlüssel trägt erst das JavaScript des Forums ein.
	await tab.waitForFunction(() => [...document.querySelectorAll('input[name=t]')].every((i) => i.value !== '' && i.value !== 'NOT_MODIFIED'));
	await Promise.all([tab.waitForNavigation(), tab.press('input[name=password]', 'Enter')]);
	const state = await tab.context().storageState();
	await tab.context().close();
	return state;
};

const admin = await login('admin', 'admin-Test-2026', true);
const setup = await open({ storageState: admin });
await setup.goto(`${A}acp/index.php?mulink-setup/`);
if (await setup.locator('input[name=handle]').count() > 0) {
	console.log('\nEinrichtung');
	ok('das Kürzel passt zum vorgeschlagenen Namen', await setup.inputValue('input[name=handle]') !== '', await setup.inputValue('input[name=handle]'));
	await setup.fill('input[name=name]', 'Freie Republik Süd-Navaria');
	ok('es folgt dem Namen', await setup.inputValue('input[name=handle]') === 'sued-navaria', await setup.inputValue('input[name=handle]'));
	await setup.fill('input[name=handle]', 'navaria');
	await setup.fill('input[name=name]', 'Republik Navaria am Meer');
	ok('ein eigenes Kürzel bleibt stehen', await setup.inputValue('input[name=handle]') === 'navaria', await setup.inputValue('input[name=handle]'));
	console.log('\nOhne Staat gibt es sonst nichts zu prüfen.');
} else {
	const storageState = await login('Mia', 'mia-Test-2026');

	console.log('\nFilter und Suche');
	for (const javaScriptEnabled of [true, false]) {
		const how = javaScriptEnabled ? 'mit JavaScript' : 'ohne JavaScript';
		const tab = await open({ storageState, javaScriptEnabled });
		await tab.goto(page('post/'), { waitUntil: javaScriptEnabled ? 'networkidle' : 'load' });
		await tab.fill('input[name=suche]', 'Danke');
		await Promise.all([tab.waitForNavigation(), tab.press('input[name=suche]', 'Enter')]);
		ok(`die Suche landet in der Adresse, ${how}`, tab.url().includes('suche=Danke'), tab.url());
		ok(`und liefert ein Ergebnis, ${how}`, await tab.inputValue('input[name=suche]') === 'Danke' && !(await tab.locator('body').innerText()).includes('Sitzung ist abgelaufen'), (await tab.locator('#content').innerText()).slice(0, 500));
		await tab.context().close();
	}

	console.log('\nHandelnde Figur');
	for (const width of [390, 1280]) {
		const tab = await open({ storageState, viewport: { width, height: 800 } });
		await tab.goto(page('vorgaenge/'));
		const bar = tab.locator('.mulinkActing');
		const wanted = width < 1024;
		ok(`bei ${width} Pixeln ${wanted ? 'steht sie über dem Inhalt' : 'genügt die Seitenleiste'}`, await bar.isVisible() === wanted && await tab.locator('.sidebar .mu-entity-name, .boxesSidebarLeft .mu-entity-name').first().isVisible() !== wanted, [await bar.isVisible()]);
		if (wanted) ok('ohne zu scrollen', await bar.evaluate((e) => e.getBoundingClientRect().bottom <= innerHeight), await bar.boundingBox());
		await tab.context().close();
	}

	console.log('\nKontrast, mindestens 4,5:1');
	for (const colorScheme of ['light', 'dark']) {
		const tab = await open({ storageState, colorScheme });
		for (const route of ['', 'post/', 'vorgaenge/&ansicht=alle', 'adressbuch/', 'figuren/']) {
			await tab.goto(page(route));
			const { seen, low } = await tab.evaluate(() => {
				const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
				const rgba = (color) => { canvas.clearRect(0, 0, 1, 1); canvas.fillStyle = color; canvas.fillRect(0, 0, 1, 1); return [...canvas.getImageData(0, 0, 1, 1).data].map((v, i) => i === 3 ? v / 255 : v); };
				const over = (top, below) => [0, 1, 2].map((i) => top[i] * top[3] + below[i] * (1 - top[3]));
				const ground = (e) => { if (!e) return [255, 255, 255]; const c = rgba(getComputedStyle(e).backgroundColor); return c[3] === 1 ? c.slice(0, 3) : over(c, ground(e.parentElement)); };
				const light = (c) => { const [r, g, b] = c.map((v) => (v /= 255) <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
				const found = new Map();
				let seen = 0;
				for (const e of document.querySelectorAll('.mulink *, .mulinkActing *')) {
					if (![...e.childNodes].some((n) => n.nodeType === 3 && n.data.trim() !== '') || !e.checkVisibility() || e.closest('[disabled], [aria-hidden=true]')) continue;
					seen++;
					const back = ground(e), text = over(rgba(getComputedStyle(e).color), back);
					const [hi, lo] = [light(back), light(text)].sort((x, y) => y - x);
					const ratio = (hi + 0.05) / (lo + 0.05);
					if (ratio < 4.5) found.set(`${e.tagName}.${e.className}`, `${e.textContent.trim().slice(0, 40)}: ${ratio.toFixed(2)}`);
				}
				return { seen, low: [...found] };
			});
			ok(`${colorScheme === 'dark' ? 'dunkel' : 'hell'}, ${route || 'Übersicht'}`, seen > 5 && low.length === 0, [seen, low]);
		}
		await tab.context().close();
	}
}
await browser.close();
console.log(`\n${passed} Prüfungen bestanden, ${failed} gescheitert.`);
process.exit(failed === 0 ? 0 : 1);
