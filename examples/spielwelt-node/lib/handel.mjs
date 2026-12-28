// Kapitel 08: Regeln für Bestellung, Rechnung und Überweisung, die über die Beschreibung der Vorgangsart hinausgehen.
// Diese Spielwelt führt weder Konten noch Lager. Sie rechnet nach, und Menschen entscheiden (Abschnitte 1, 5.1 und 11).
import { dezimal } from './auswertung.mjs';
import { Fehler } from './fehler.mjs';
import { kredit } from './kredit.mjs';
import { ende, feld, zeit } from './werte.mjs';

const verlange = (bedingung, code, text, field) => {
  if (!bedingung) throw new Fehler(code, text, field && { details: { field } });
};

// ---- Zahlen (Abschnitt 2) ----
// `dezimal` liefert ganze Zahlen mit 8 Nachkommastellen. Ein Produkt hat damit 16.

/** Rundet kaufmännisch von `skala` auf `stellen` Nachkommastellen. Das Ergebnis hat wieder 8. */
function runden(wert, skala, stellen) {
  const teiler = 10n ** BigInt(skala - stellen);
  const betrag = ((wert < 0n ? -wert : wert) * 2n + teiler) / (teiler * 2n);
  return (wert < 0n ? -betrag : betrag) * 10n ** BigInt(8 - stellen);
}
const mal = (a, b, stellen) => runden(dezimal(a) * dezimal(b), 16, stellen);
const summe = (werte) => werte.reduce((a, b) => a + b, 0n);
const waehrung = (geld) => `${geld.currency} ${geld.issuer}`;

/** Alle Preise eines Vorgangs haben dieselbe Währung. */
function eineWaehrung(betraege) {
  verlange(new Set(betraege.filter(Boolean).map(waehrung)).size <= 1, 'invalid_data', 'Alle Beträge müssen dieselbe Währung haben.', 'items');
}

/** Rechnet eine Rechnung nach Abschnitt 2.3 nach. Wirft beim ersten Fehler. */
export function rechnungRechnen({ items, netTotal, taxes = [], taxTotal, total, decimals = 2 }) {
  eineWaehrung([...items.flatMap((z) => [z.unitPrice, z.net]), netTotal, taxTotal, total, ...taxes.flatMap((t) => [t.base, t.amount])]);
  const jeSatz = new Map();
  for (const [i, z] of items.entries()) {
    verlange(dezimal(z.quantity) > 0n, 'invalid_data', 'Die Menge muss größer als 0 sein.', `items.${i}.quantity`);
    const netto = mal(z.quantity, z.unitPrice.amount, decimals);
    verlange(netto === dezimal(z.net.amount), 'invalid_data', `Der Nettobetrag von Zeile ${i + 1} stimmt nicht.`, `items.${i}.net`);
    const satz = dezimal(z.taxRate ?? '0');
    jeSatz.set(satz, (jeSatz.get(satz) ?? 0n) + netto);
  }
  verlange(summe(items.map((z) => dezimal(z.net.amount))) === dezimal(netTotal.amount), 'invalid_data', 'Die Nettosumme stimmt nicht.', 'netTotal');
  const genannt = new Map(taxes.map((t) => [dezimal(t.rate), t]));
  verlange(genannt.size === taxes.length, 'invalid_data', 'Ein Steuersatz steht doppelt darin.', 'taxes');
  let steuern = 0n;
  for (const [satz, basis] of jeSatz) {
    const zeile = genannt.get(satz);
    genannt.delete(satz);
    if (satz === 0n && !zeile) continue;
    const betrag = runden(basis * satz, 18, decimals);
    verlange(zeile && dezimal(zeile.base.amount) === basis && dezimal(zeile.amount.amount) === betrag, 'invalid_data', 'Die Steuer stimmt nicht.', 'taxes');
    steuern += betrag;
  }
  verlange(genannt.size === 0, 'invalid_data', 'Zu einem Steuersatz gibt es keine Zeile.', 'taxes');
  verlange(dezimal(taxTotal?.amount ?? '0') === steuern, 'invalid_data', 'Die Steuersumme stimmt nicht.', 'taxTotal');
  verlange(dezimal(total.amount) === dezimal(netTotal.amount) + steuern, 'invalid_data', 'Der Gesamtbetrag stimmt nicht.', 'total');
}

// ---- Bestellung (Abschnitt 3) ----

/** Mengen je Position. Steht eine Position doppelt da, zählt die Summe. */
function mengen(liste = []) {
  const ergebnis = new Map();
  for (const { position, quantity } of liste) ergebnis.set(position, (ergebnis.get(position) ?? 0n) + dezimal(quantity));
  return ergebnis;
}

/** Leitet aus den Schritten Lieferscheine und offene Mengen ab (Abschnitt 3.5). */
export function lieferstand(schritte) {
  let positionen = [];
  let reklamiert = new Map();
  const scheine = new Map();
  const ersatz = new Map();
  for (const { action, data, eingetragen } of schritte) {
    if (['open', 'quote'].includes(action)) positionen = data.items;
    if (action === 'ship') scheine.set(data.deliveryNote, { versandt: mengen(data.shipped), am: eingetragen });
    if (action === 'receive' && scheine.has(data.deliveryNote)) scheine.get(data.deliveryNote).eingegangen = mengen(data.received);
    if (action === 'claim') reklamiert = mengen(data.claimed ?? []);
    if (action === 'resolve' && data.resolution === 'replacement') for (const [p, m] of reklamiert) ersatz.set(p, (ersatz.get(p) ?? 0n) + m);
  }
  const alle = [...scheine.values()];
  const menge = (karte, p) => karte.get(p) ?? 0n;
  const zeilen = positionen.map((z, i) => {
    const p = i + 1;
    const versandt = summe(alle.map((s) => menge(s.versandt, p)));
    const eingegangen = summe(alle.map((s) => (s.eingegangen ? menge(s.eingegangen, p) : 0n)));
    const gefehlt = summe(alle.map((s) => (s.eingegangen ? menge(s.versandt, p) - menge(s.eingegangen, p) : 0n)));
    const offen = dezimal(z.quantity) + menge(ersatz, p) + gefehlt - versandt;
    return { position: p, bestellt: dezimal(z.quantity), eingegangen, offen: offen < 0n ? 0n : offen };
  });
  return { zeilen, scheine };
}

function mengenPruefen(liste, zeilen, grenze, name, abNull) {
  for (const [p, menge] of mengen(liste)) {
    const zeile = zeilen[p - 1];
    verlange(zeile, 'invalid_data', `Position ${p} gibt es nicht.`, name);
    verlange(menge <= grenze(zeile), 'invalid_data', `Die Menge zu Position ${p} ist zu groß.`, name);
  }
  verlange(liste.every((z) => dezimal(z.quantity) > 0n || (abNull && dezimal(z.quantity) === 0n)), 'invalid_data', 'Jede Menge muss größer als 0 sein.', name);
}

const VIERZEHN_TAGE = 14 * 86400;

function bestellung({ action, data }, akte, { schritte, jetzt, angebot }) {
  const { zeilen, scheine } = lieferstand(schritte);
  if (action === 'open') {
    // Eigene Daten gehen vor (Abschnitt 1.3): Der Käufer darf zu einem Angebot keine andere Ware nennen.
    for (const [i, z] of data.items.entries()) {
      const eigenes = z.offer && angebot(z.offer);
      for (const name of ['product', 'origin']) verlange(!eigenes?.[name] || !z[name] || eigenes[name] === z[name], 'invalid_data', `Zeile ${i + 1} nennt eine andere Ware als das Angebot.`, `items.${i}.${name}`);
    }
  }
  if (['open', 'quote'].includes(action)) {
    const { items, netTotal } = data;
    verlange(items.every((z) => dezimal(z.quantity) > 0n), 'invalid_data', 'Jede Menge muss größer als 0 sein.', 'items');
    eineWaehrung([...items.map((z) => z.unitPrice), netTotal]);
    if (netTotal) {
      verlange(items.every((z) => z.unitPrice), 'invalid_data', 'Eine Summe braucht einen Preis in jeder Zeile.', 'netTotal');
      const richtig = summe(items.map((z) => mal(z.quantity, z.unitPrice.amount, akte.decimals ?? 2)));
      verlange(dezimal(netTotal.amount) === richtig, 'invalid_data', 'Die Nettosumme stimmt nicht.', 'netTotal');
    }
  }
  if (action === 'accept') verlange(!akte.validUntil || ende(akte.validUntil) >= jetzt, 'invalid_transition', 'Das Angebot ist abgelaufen.');
  if (action === 'ship') {
    verlange(!scheine.has(data.deliveryNote), 'conflict', 'Diesen Lieferschein gibt es schon.', 'deliveryNote');
    mengenPruefen(data.shipped, zeilen, (z) => z.offen, 'shipped');
    const geliefert = mengen(data.shipped);
    verlange(akte.partialDelivery !== false || scheine.size > 0 || zeilen.every((z) => (geliefert.get(z.position) ?? 0n) === z.offen), 'invalid_data', 'Teillieferungen sind ausgeschlossen.', 'shipped');
  }
  if (action === 'receive') {
    const schein = scheine.get(data.deliveryNote);
    verlange(schein, 'invalid_data', 'Diesen Lieferschein gibt es nicht.', 'deliveryNote');
    verlange(!schein.eingegangen, 'conflict', 'Dieser Lieferschein ist schon bestätigt.', 'deliveryNote');
    mengenPruefen(data.received, zeilen, (z) => schein.versandt.get(z.position) ?? 0n, 'received', true);
  }
  if (action === 'claim' && data.claimed) mengenPruefen(data.claimed, zeilen, (z) => z.eingegangen, 'claimed', true);
  if (action === 'complete') {
    verlange([...scheine.values()].every((s) => s.eingegangen || zeit(s.am) < jetzt - VIERZEHN_TAGE), 'invalid_transition', 'Ein Lieferschein der letzten 14 Tage ist noch nicht bestätigt.');
  }
}

// ---- Rechnung (Abschnitt 4) ----

const BESTAETIGT = ['confirmPayment', 'confirmPartial'];

/**
 * Überweisungen, die in den Schritten einer Rechnung schon als Eingang zählen (Abschnitt 4.2).
 * Nennt die Bestätigung keine, zählt die zuvor gemeldete.
 */
export function gezaehlteUeberweisungen(schritte) {
  const gezaehlt = [];
  let gemeldet;
  for (const { action, data } of schritte) {
    if (BESTAETIGT.includes(action)) gezaehlt.push(data.payment ?? gemeldet);
    if (action === 'reportPayment') gemeldet = data.payment;
    else if (action !== 'open') gemeldet = undefined;
  }
  return gezaehlt.filter(Boolean);
}

function rechnung(schritt, akte, { schritte, rechnungen, gezaehlt }) {
  const { action, data } = schritt;
  if (action === 'open') {
    rechnungRechnen(data);
    const doppelt = rechnungen().some((v) => v.id !== schritt.case && v.stand.akte.number === data.number && v.stand.beteiligte.issuer[0].id === schritt.party);
    verlange(!doppelt, 'conflict', 'Diese Rechnungsnummer ist schon vergeben.', 'number');
  }
  if (data.payment) verlange(!gezaehlt(data.payment), 'conflict', 'Diese Überweisung ist schon berücksichtigt. Sie zählt nur einmal.', 'payment');
  if (!BESTAETIGT.includes(action)) return;
  const bisher = schritte.filter((s) => BESTAETIGT.includes(s.action)).map((s) => s.data);
  const { receivedAmount: betrag } = data;
  verlange(waehrung(betrag) === waehrung(akte.total), 'invalid_data', 'Der Betrag hat eine andere Währung als die Rechnung.', 'receivedAmount');
  const offen = dezimal(akte.total.amount) - summe(bisher.map((d) => dezimal(d.receivedAmount.amount)));
  const wert = dezimal(betrag.amount);
  if (action === 'confirmPayment') verlange(wert >= offen, 'invalid_data', 'Damit ist die Rechnung noch nicht bezahlt.', 'receivedAmount');
  else verlange(wert > 0n && wert < offen, 'invalid_data', 'Eine Teilzahlung muss einen Rest offen lassen.', 'receivedAmount');
}

/**
 * Was der Empfänger vor dem Bezahlen prüfen soll. `weitere` sind die anderen, nicht stornierten Rechnungen derselben Bestellung.
 * `nummerVergeben` sagt, ob derselbe Aussteller die Nummer schon einmal verwendet hat.
 */
export function rechnungPruefen(akte, beteiligte, auftrag, weitere = [], nummerVergeben = false) {
  const maengel = nummerVergeben ? [`Die Rechnungsnummer ${akte.number} hat dieser Aussteller schon verwendet.`] : [];
  try {
    rechnungRechnen(akte);
  } catch (fehler) {
    maengel.push(fehler.message);
  }
  if (!akte.order) return maengel;
  if (auftrag?.stand.beteiligte.buyer?.[0].id !== beteiligte.recipient[0].id || auftrag.stand.beteiligte.seller[0].id !== beteiligte.issuer[0].id) {
    return [...maengel, 'Eine passende Bestellung zwischen denselben Beteiligten gibt es hier nicht.'];
  }
  const { items } = auftrag.stand.akte;
  for (const z of akte.items) {
    const bestellt = items[z.position - 1];
    if (!bestellt) maengel.push(`${z.name}: Diese Position steht nicht in der Bestellung.`);
    else if (bestellt.unitPrice && (waehrung(bestellt.unitPrice) !== waehrung(z.unitPrice) || dezimal(z.unitPrice.amount) > dezimal(bestellt.unitPrice.amount))) maengel.push(`${z.name}: Der Preis ist höher als bestellt.`);
  }
  const berechnet = mengen([akte, ...weitere].flatMap((r) => r.items).filter((z) => z.position));
  for (const [p, menge] of berechnet) if (items[p - 1] && menge > dezimal(items[p - 1].quantity)) maengel.push(`Position ${p}: Berechnet ist mehr als bestellt.`);
  return maengel;
}

// ---- Überweisung (Abschnitt 5, Bank ohne Kontobuch) ----

function ueberweisung({ action, data }, _akte, { beteiligte, zustand, protokoll, eigener }) {
  if (action === 'open') verlange(dezimal(data.amount.amount) > 0n, 'invalid_data', 'Der Betrag muss größer als 0 sein.', 'amount');
  if (action === 'credit') {
    const staat = (rolle) => beteiligte[rolle][0].state;
    const freigabe = staat('payerBank') !== staat('payer') && staat('payerBank') !== staat('payeeBank');
    // Außer dem Protokollführer prüft das nur die Bank, deren Konto belastet würde (Abschnitt 5.3).
    if (freigabe && (protokoll || staat('payerBank') === eigener)) verlange(zustand === 'authorized', 'invalid_transition', 'Die Bank des Zahlers hat die Zahlung nicht freigegeben.');
  }
}

/** Prüfungen je Vorgangsart. Der Protokollführer wendet sie auf jeden Schritt an, bevor er ihn einträgt. */
const REGELN = { 'trade.order': bestellung, 'trade.invoice': rechnung, 'payment.transfer': ueberweisung, 'bank.loan': kredit };

/** Diese Einträge bewegen Geld, Ware oder Schulden. Deshalb prüft sie auch jeder Beteiligte (Abschnitt 1.3). */
const BEWEGT = { 'trade.order': ['ship', 'receive'], 'payment.transfer': ['credit'], 'bank.loan': ['disburse'] };

/**
 * Prüft einen Schritt nach Kapitel 08. `akte` ist der Stand nach dem Schritt, `umfeld` nennt den Stand davor:
 * { protokoll, eigener, schritte, beteiligte, zustand, vorher, jetzt } und die Suche in anderen Vorgängen:
 * { rechnungen(), gezaehlt(Überweisung), vorgang(Kennung), angebot(Kennung) }.
 */
export function handelPruefen(type, schritt, akte, umfeld) {
  if (umfeld.protokoll || feld(BEWEGT, type)?.includes(schritt.action)) feld(REGELN, type)?.(schritt, akte, umfeld);
}
