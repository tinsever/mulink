// Baut assets/icons.svg und src/Ui/icon-names.php aus der Sammlung Lucide.
// Aufruf: node tools/icons/build.mjs <Ordner von lucide-static>
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const app = join(here, '..', '..');
const source = process.argv[2];
if (!source) throw new Error('Der Ordner von lucide-static fehlt.');
const nodes = JSON.parse(readFileSync(join(source, 'icon-nodes.json'), 'utf8'));
const names = JSON.parse(readFileSync(join(here, 'icons.json'), 'utf8'));
const version = JSON.parse(readFileSync(join(source, 'package.json'), 'utf8')).version;
const missing = Object.entries(names).filter(([, lucide]) => !nodes[lucide]);
if (missing.length) throw new Error('Unbekannt: ' + missing.map(([fa, l]) => `${fa} -> ${l}`).join(', '));
const element = ([tag, attributes]) => `<${tag} ${Object.entries(attributes).map(([k, v]) => `${k}="${v}"`).join(' ')}/>`;
const keys = Object.keys(names).sort();
const symbols = keys.map((name) => `<symbol id="${name}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">${nodes[names[name]].map(element).join('')}</symbol>`);
writeFileSync(join(app, 'assets', 'icons.svg'), `<!-- Lucide ${version}, ISC. Siehe lizenzen/LUCIDE.txt -->\n<svg xmlns="http://www.w3.org/2000/svg">\n${symbols.join('\n')}\n</svg>\n`);
writeFileSync(join(app, 'src', 'Ui', 'icon-names.php'), `<?php\n\n// Erzeugt von tools/icons/build.mjs.\nreturn [${keys.map((k) => `'${k}' => 1`).join(', ')}];\n`);
console.log(`${keys.length} Zeichen`);
