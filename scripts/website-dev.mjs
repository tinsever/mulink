// Baut die Website, zeigt sie im lokalen Netz und lädt offene Seiten nach jeder Änderung neu.
// Aufruf: node scripts/website-dev.mjs [Port]
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { existsSync, watch } from 'node:fs';
import { spawn } from 'node:child_process';
import { extname, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const base = resolve(fileURLToPath(new URL('..', import.meta.url)));
const root = `${base}/dist/website`;
const port = Number(process.argv[2] ?? 4321);
const types = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.png': 'image/png', '.webp': 'image/webp', '.json': 'application/json; charset=utf-8', '.txt': 'text/plain; charset=utf-8' };
const client = '<script>{const e=new EventSource("/__live");let was=0;e.onopen=()=>{if(was)location.reload();was=1};e.onmessage=()=>location.reload()}</script>';
const open = new Set();

let timer, busy = false, again = false;
function build() {
  if (busy) { again = true; return; }
  busy = true;
  spawn(process.execPath, [`${base}/scripts/website/bauen.mjs`], { stdio: 'inherit' }).on('exit', (code) => {
    busy = false;
    if (code === 0) open.forEach((r) => r.write('data: neu\n\n'));
    if (again) { again = false; build(); }
  });
}
for (const dir of ['website', 'scripts/website', 'docs', 'spec', 'lib/resources/help', 'conformance', 'examples']) {
  if (existsSync(`${base}/${dir}`)) watch(`${base}/${dir}`, { recursive: true }, (_, file) => {
    if (/^(conformance|examples)$/.test(dir) && !/README\.md$/.test(file ?? '')) return;
    clearTimeout(timer);
    timer = setTimeout(build, 200);
  });
}
build();

createServer(async (req, res) => {
  try {
    const path = decodeURIComponent(new URL(req.url, 'http://x').pathname);
    if (path === '/__live') {
      res.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-store' }).write(':\n\n');
      open.add(res);
      req.on('close', () => open.delete(res));
      return;
    }
    const file = resolve(root, '.' + (path.endsWith('/') ? path + 'index.html' : path));
    if (!file.startsWith(root + sep)) throw new Error('außerhalb');
    let body = await readFile(file);
    if (extname(file) === '.html') body = body.toString().replace('</body>', client + '</body>');
    res.writeHead(200, { 'Content-Type': types[extname(file)] ?? 'application/octet-stream', 'Cache-Control': 'no-store' }).end(body);
  } catch {
    res.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' }).end('Nicht gefunden');
  }
}).listen(port, '0.0.0.0', () => console.log(`Bereit auf Port ${port}`));
