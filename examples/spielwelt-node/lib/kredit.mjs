// Kapitel 08, Abschnitt 8: Kredite aus der Sicht des Kunden. Er rechnet nach, was die Bank angibt.
// Diese Spielwelt ist nie selbst die Bank.
import { dezimal } from './auswertung.mjs';
import { Fehler } from './fehler.mjs';
import { zeit, zeittext } from './werte.mjs';

const verlange = (bedingung, code, text, field) => {
  if (!bedingung) throw new Fehler(code, text, { details: { field } });
};
const gleichesGeld = (a, b) => a.currency === b.currency && a.issuer === b.issuer && dezimal(a.amount) === dezimal(b.amount);
const summe = (werte) => werte.reduce((a, b) => a + b, 0n);

// ---- Tilgungsplan (Abschnitt 8.2) ----

// Anteil eines Abstands am Jahr als Bruch
const ANTEIL = { day: [1n, 365n], week: [7n, 365n], month: [1n, 12n], quarter: [1n, 4n], year: [1n, 1n] };
const TAGE = { day: 1, week: 7 };
const MONATE = { month: 1, quarter: 3, year: 12 };
const EINS = 10n ** 60n; // Zwischenergebnisse haben 60 Nachkommastellen, verlangt sind 30.

/** Der Tag, der `anzahl` Abstände nach `tag` liegt. Fehlt er im Monat, gilt dessen letzter Tag. */
export function spaeter(tag, abstand, anzahl) {
  const [jahr, monat, t] = tag.split('-').map(Number);
  const datum = TAGE[abstand]
    ? new Date(Date.UTC(jahr, monat - 1, t + anzahl * TAGE[abstand]))
    : new Date(Date.UTC(jahr, monat - 1 + anzahl * MONATE[abstand], 1));
  if (MONATE[abstand]) datum.setUTCDate(Math.min(t, new Date(Date.UTC(datum.getUTCFullYear(), datum.getUTCMonth() + 1, 0)).getUTCDate()));
  return datum.toISOString().slice(0, 10);
}

/** Rechnet den Plan aus den Bedingungen eines Angebots. Alle Beträge sind ganze Zahlen mit 8 Nachkommastellen. */
export function tilgungsplan({ principal, decimals, annualRate, installments, interval, repayment }, ersteRate) {
  const einheit = 10n ** BigInt(8 - decimals);
  const runden = (zaehler, nenner) => ((2n * zaehler + nenner * einheit) / (2n * nenner * einheit)) * einheit;
  const [teil, jahr] = ANTEIL[interval];
  const satz = dezimal(annualRate) * teil; // durch 10^8 · 100 · jahr
  const zinsen = (schuld) => runden(schuld * satz, 10n ** 10n * jahr);

  const schuld = dezimal(principal.amount);
  const raten = BigInt(installments);
  let fest = runden(schuld, raten);
  if (repayment === 'annuity' && satz > 0n) {
    const i = (satz * EINS) / (10n ** 10n * jahr);
    let hoch = EINS;
    for (let n = 0; n < installments; n++) hoch = (hoch * (EINS + i)) / EINS;
    fest = runden(schuld * i * hoch, (hoch - EINS) * EINS);
  }

  let rest = schuld;
  const plan = [];
  // Ist die Schuld durch das Runden früher getilgt, endet der Plan mit dieser Rate.
  for (let n = 0; n < installments && (n === 0 || rest > 0n); n++) {
    const zins = zinsen(rest);
    let tilgung = { annuity: fest - zins, linear: fest, bullet: 0n }[repayment];
    if (tilgung < 0n) tilgung = 0n;
    if (tilgung > rest || n === installments - 1) tilgung = rest;
    rest -= tilgung;
    plan.push({ number: n + 1, due: spaeter(ersteRate, interval, n), payment: zins + tilgung, interest: zins, principal: tilgung, balance: rest });
  }
  return plan;
}

const ZAHLEN = ['payment', 'interest', 'principal', 'balance'];

/** Stimmt ein genannter Plan in jeder Zeile und jeder Zahl mit dem gerechneten überein? Weitere Zeilen mit Nullen darf es nicht geben. */
function planStimmt(genannt, gerechnet) {
  return genannt.length === gerechnet.length && genannt.every((z, i) => {
    const r = gerechnet[i];
    return z.number === r.number && z.due === r.due && ZAHLEN.every((n) => dezimal(z[n]) === r[n]);
  });
}

// ---- Auszahlung (Abschnitte 1.3 und 8.3) ----

/**
 * Prüft eine Auszahlung, bevor der Kunde die Schuld übernimmt. `vorher` ist die Akte vor dem Schritt, also mit dem Angebot.
 * `vorgang` sucht einen anderen Vorgang.
 */
export function kredit({ action, data, case: id, time }, _akte, { vorher, beteiligte, vorgang }) {
  if (action !== 'disburse') return;
  // Ein Tag mehr lässt Platz für Zeitzonen. Sonst könnte die Bank den ganzen Plan verschieben.
  verlange(data.disbursedOn <= zeittext(zeit(time) + 86400).slice(0, 10), 'invalid_data', 'Der Tag der Auszahlung liegt in der Zukunft.', 'disbursedOn');
  if (data.disbursedOn < vorher.firstDue) {
    verlange(!data.schedule, 'invalid_data', 'Die Auszahlung ist rechtzeitig. Es gilt der Plan aus dem Angebot.', 'schedule');
    verlange(!data.firstDue || data.firstDue === vorher.firstDue, 'invalid_data', 'Die Auszahlung ist rechtzeitig. Die erste Rate bleibt, wie sie ist.', 'firstDue');
  } else {
    const ersteRate = spaeter(data.disbursedOn, vorher.interval, 1);
    verlange(data.firstDue === ersteRate, 'invalid_data', `Die Auszahlung ist verspätet. Die neue erste Rate ist am ${ersteRate} fällig.`, 'firstDue');
    verlange(planStimmt(data.schedule ?? [], tilgungsplan(vorher, ersteRate)), 'invalid_data', 'Der neue Tilgungsplan ergibt sich nicht aus dem Angebot.', 'schedule');
  }
  if (!data.payoutPayment) return;
  const v = vorgang(data.payoutPayment);
  verlange(v?.stand.nr > 0, 'unavailable', 'Die Überweisung der Auszahlung ist hier noch nicht bekannt.', 'payoutPayment');
  const { stand } = v;
  verlange(v.art.type === 'payment.transfer' && stand.beteiligte.payer[0].id === beteiligte.bank[0].id && stand.beteiligte.payee[0].id === beteiligte.customer[0].id
    && stand.akte.loan === id && gleichesGeld(stand.akte.amount, vorher.principal), 'invalid_data', 'Die genannte Überweisung zahlt diesen Kredit nicht aus.', 'payoutPayment');
  verlange(!['declined', 'rejected', 'cancelled'].includes(stand.zustand), 'invalid_data', 'Die genannte Überweisung kam nicht zustande.', 'payoutPayment');
  verlange(stand.zustand === 'completed', 'unavailable', 'Die Überweisung der Auszahlung ist noch nicht gutgeschrieben.', 'payoutPayment');
}

// ---- Hinweise für den Kunden, ohne Anhalten ----

const FESTGEHALTEN = ['recordPayment', 'recordPartial', 'recordFinal'];

/** Verteilt eine Zahlung nach Abschnitt 8.5. Verändert `offen` = { gebuehren, raten: [{ due, zins, tilgung }] } und liefert die drei Teile. */
function verteilen(offen, { received, receivedOn }) {
  let rest = dezimal(received.amount);
  const nimm = (betrag) => {
    const teil = betrag < rest ? betrag : rest;
    rest -= teil;
    return teil;
  };
  const gebuehr = nimm(offen.gebuehren);
  offen.gebuehren -= gebuehr;
  let zins = 0n;
  let tilgung = 0n;
  const laufende = offen.raten.findIndex((r) => r.due > receivedOn);
  for (const rate of offen.raten.slice(0, laufende < 0 ? undefined : laufende + 1)) {
    const [z, t] = [nimm(rate.zins), nimm(rate.tilgung)];
    rate.zins -= z;
    rate.tilgung -= t;
    zins += z;
    tilgung += t;
  }
  return [gebuehr, zins, tilgung + rest]; // Der Rest ist eine Sondertilgung.
}

/** Was vor einem Schritt noch offen ist, aus allen früheren Schritten. Ohne Auszahlung ist nichts bekannt. */
function offenVor(schritte) {
  const offen = { gebuehren: 0n };
  const raten = (plan) => plan.map((z) => ({ number: z.number, due: z.due, zins: dezimal(z.interest), tilgung: dezimal(z.principal) }));
  let angebot;
  for (const { action, data } of schritte) {
    if (action === 'offer') angebot = data.schedule;
    if (action === 'disburse') offen.raten = raten(data.schedule ?? angebot);
    if (action === 'remind') offen.gebuehren += dezimal(data.reminderFee ?? '0');
    if (!FESTGEHALTEN.includes(action) || !offen.raten) continue;
    verteilen(offen, data);
    // Nach einer Sondertilgung ersetzt der neue Plan die Raten nach dem laufenden Abstand.
    if (data.schedule) offen.raten = [...offen.raten.filter((r) => r.number < data.schedule[0].number), ...raten(data.schedule)];
  }
  return offen;
}

/** Mängel in einem Schritt der Bank. `vorher` ist die Akte vor dem Schritt, `schritte` sind die früheren. */
export function kreditMaengel({ action, data }, vorher, schritte) {
  const maengel = [];
  const pruefe = (bedingung, text) => { if (!bedingung) maengel.push(text); };
  if (action === 'offer') { // Abschnitt 8.1
    const plan = tilgungsplan(data, data.firstDue);
    pruefe(planStimmt(data.schedule, plan), 'Der Tilgungsplan passt nicht zu Kreditbetrag und Zinssatz.');
    pruefe(gleichesGeld(data.totalInterest, { ...data.principal, amount: data.totalInterest.amount }) && dezimal(data.totalInterest.amount) === summe(data.schedule.map((z) => dezimal(z.interest))), 'Die Summe der Zinsen stimmt nicht.');
  }
  if (FESTGEHALTEN.includes(action)) { // Abschnitt 8.5
    const bisher = schritte.filter((s) => FESTGEHALTEN.includes(s.action)).at(-1)?.data.outstanding ?? vorher.principal;
    pruefe(dezimal(data.feePart) + dezimal(data.interestPart) + dezimal(data.principalPart) === dezimal(data.received.amount), 'Gebühren, Zinsen und Tilgung ergeben nicht den eingegangenen Betrag.');
    const offen = offenVor(schritte);
    if (offen.raten) {
      const teile = verteilen(offen, data);
      pruefe(['feePart', 'interestPart', 'principalPart'].every((name, i) => dezimal(data[name]) === teile[i]), 'Die Zahlung ist falsch auf Gebühren, Zinsen und Tilgung verteilt.');
    }
    pruefe(dezimal(bisher.amount) - dezimal(data.principalPart) === dezimal(data.outstanding.amount), 'Die Restschuld passt nicht zur Tilgung.');
  }
  if (action === 'remind' && data.reminderFee) pruefe(dezimal(data.reminderFee) <= dezimal(vorher.lateFee ?? '0'), 'Die Mahngebühr ist höher als vereinbart.');
  return maengel;
}
