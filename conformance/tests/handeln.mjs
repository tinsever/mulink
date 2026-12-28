// Gibt einen Auftrag des Prüfprogramms an die Attrappe weiter. Dient als --annahme-befehl und --handlungs-befehl.
const auftrag = Object.fromEntries(Object.entries(process.env).filter(([k]) => k.startsWith('PRUEF_')));
const antwort = await fetch(`http://${process.env.PRUEF_ZIEL}/steuerung`, { method: 'POST', body: JSON.stringify(auftrag) });
if (!antwort.ok) {
  process.stderr.write(await antwort.text());
  process.exitCode = 1;
}
