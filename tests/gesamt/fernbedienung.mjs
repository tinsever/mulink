// Läuft neben der Spielwelt in Node.js. Der Prüfablauf bedient sie darüber wie ein Betreiber am Terminal:
// Eine Anfrage an Port 8080 enthält die Worte eines Befehls, die Antwort seine Ausgabe.
// Port 8171 steht für den Webserver, den ein echter Betreiber vor die Spielwelt stellt.
import { execFile, spawn } from 'node:child_process';
import http from 'node:http';
import net from 'node:net';

const programm = '/srv/examples/spielwelt-node/spielwelt.mjs';
const daten = ['--daten', '/srv/daten'];
let server;

function ausfuehren(worte) {
  return new Promise((fertig) => {
    if (worte[0] === 'starten') {
      server = spawn(process.execPath, [programm, 'starten', ...daten], { stdio: ['ignore', 'pipe', 'inherit'] });
      server.stdout.on('data', (text) => {
        process.stdout.write(text);
        if (String(text).includes('läuft unter')) fertig({ code: 0, text: String(text) });
      });
      server.on('exit', (code) => fertig({ code, text: 'Der Server ist beendet.' }));
    } else if (worte[0] === 'beenden') {
      server.on('exit', (code) => fertig({ code, text: 'Der Server ist beendet.' }));
      server.kill('SIGTERM');
    } else execFile(process.execPath, [programm, ...worte, ...daten], (fehler, text, meldung) => fertig({ code: fehler?.code ?? 0, text: text + meldung }));
  });
}

http.createServer(async (anfrage, antwort) => {
  let text = '';
  for await (const teil of anfrage) text += teil;
  antwort.end(JSON.stringify(await ausfuehren(JSON.parse(text))));
}).listen(8080);

net.createServer((aussen) => {
  const innen = net.connect(8170, '127.0.0.1');
  for (const [von, nach] of [[aussen, innen], [innen, aussen]]) von.on('error', () => nach.destroy()).pipe(nach);
}).listen(8171);
