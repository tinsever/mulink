// Exaktes Rechnen mit Dezimalzahlen nach Kapitel 08, Abschnitt 2. Ein Wert ist `z` geteilt durch 10 hoch `s`, ohne Gleitkomma.

export function dezimal(text) {
  const [, minus, ganz, bruch = ''] = /^(-?)([0-9]+)(?:\.([0-9]+))?$/.exec(text);
  const z = BigInt(ganz + bruch);
  return { z: minus === '' ? z : -z, s: bruch.length };
}

export const NULL = { z: 0n, s: 0 };
const auf = (a, s) => a.z * 10n ** BigInt(s - a.s);

export function plus(a, b) {
  const s = Math.max(a.s, b.s);
  return { z: auf(a, s) + auf(b, s), s };
}
export const minus = (a, b) => plus(a, { z: -b.z, s: b.s });
export const mal = (a, b) => ({ z: a.z * b.z, s: a.s + b.s });
export const summe = (liste) => liste.reduce(plus, NULL);

/** Negativ, wenn a kleiner ist, 0 bei Gleichheit, sonst positiv */
export const vergleiche = (a, b) => {
  const { z } = minus(a, b);
  return z < 0n ? -1 : z > 0n ? 1 : 0;
};
export const gleichViel = (a, b) => vergleiche(a, b) === 0;

/** a geteilt durch eine ganze Zahl, kaufmännisch gerundet: Ab 5 geht es vom Nullpunkt weg. */
export function runde(a, stellen, teiler = 1) {
  const zaehler = (a.z < 0n ? -a.z : a.z) * 10n ** BigInt(stellen);
  const nenner = 10n ** BigInt(a.s) * BigInt(teiler);
  const z = (2n * zaehler + nenner) / (2n * nenner);
  return { z: a.z < 0n ? -z : z, s: stellen };
}

export function alsText({ z, s }) {
  const ziffern = String(z < 0n ? -z : z).padStart(s + 1, '0');
  return `${z < 0n ? '-' : ''}${ziffern.slice(0, ziffern.length - s)}${s > 0 ? `.${ziffern.slice(-s)}` : ''}`;
}

/** Zeilen und Summen einer Bestellung oder Rechnung (Abschnitt 2.3), jeweils als Dezimalzahlen */
export function rechneSummen(zeilen, stellen) {
  const netto = zeilen.map((x) => runde(mal(dezimal(x.quantity), dezimal(x.unitPrice.amount)), stellen));
  const saetze = new Map();
  zeilen.forEach((x, n) => {
    if (x.taxRate === undefined) return;
    const satz = alsText(runde(dezimal(x.taxRate), 8));
    saetze.set(satz, plus(saetze.get(satz) ?? NULL, netto[n]));
  });
  const steuern = [...saetze].map(([satz, base]) => ({ rate: dezimal(satz), base, amount: runde(mal(base, dezimal(satz)), stellen, 100) }));
  const netTotal = summe(netto);
  const taxTotal = summe(steuern.map((x) => x.amount));
  return { netto, netTotal, steuern, taxTotal, total: plus(netTotal, taxTotal) };
}

/** Tag im Kalender, `n` Monate nach `tag`. Fehlt er im Monat, gilt der letzte (Abschnitt 8.2). */
export function monateSpaeter(tag, n) {
  const [jahr, monat, t] = tag.split('-').map(Number);
  const letzter = new Date(Date.UTC(jahr, monat - 1 + n + 1, 0));
  return new Date(Date.UTC(jahr, monat - 1 + n, Math.min(t, letzter.getUTCDate()))).toISOString().slice(0, 10);
}

/** Plan eines Kredits mit gleicher Tilgung und monatlichen Raten (Abschnitt 8.2) */
export function linearerPlan({ betrag, satz, raten, erste, stellen }) {
  const tilgung = runde(dezimal(betrag), stellen, raten);
  let rest = runde(dezimal(betrag), stellen);
  const plan = [];
  // Durch das Runden kann die Schuld früher getilgt sein. Dann endet der Plan dort.
  for (let n = 0; n < raten && (n === 0 || vergleiche(rest, NULL) > 0); n++) {
    const zinsen = runde(mal(rest, dezimal(satz)), stellen, 1200);
    const teil = n === raten - 1 || vergleiche(tilgung, rest) > 0 ? rest : tilgung;
    rest = minus(rest, teil);
    plan.push({ number: n + 1, due: monateSpaeter(erste, n), payment: alsText(plus(teil, zinsen)), interest: alsText(zinsen), principal: alsText(teil), balance: alsText(rest) });
  }
  return plan;
}
