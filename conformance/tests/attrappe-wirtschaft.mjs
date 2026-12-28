// Die Regeln der Wirtschaft (Kapitel 08) für den Testserver. Er führt keine Konten und kein Lager.
import { Verstoss, liesZeit, schreibDatum, uuid } from '../src/werte.mjs';
import { ohneNull } from '../src/json.mjs';
import { zerlege } from '../src/jws.mjs';
import { NULL, alsText, dezimal, gleichViel, linearerPlan, minus, monateSpaeter, plus, rechneSummen, runde, vergleiche } from '../src/rechnen.mjs';
import { einzeln, hole } from '../src/http.mjs';

export const ARTEN = ['trade.order', 'trade.invoice', 'payment.transfer', 'payment.settlement', 'bank.loan'];

const waehrung = (g) => `${g.currency}|${g.issuer}`;
const groesser = (a, b) => vergleiche(a, b) > 0;
const mindestens0 = (a) => (vergleiche(a, NULL) < 0 ? NULL : a);

/** @param {import('./attrappe.mjs').Attrappe} server */
export function pruefeWirtschaft(server, s, vorgang, neu) {
  const o = server.ausnahmen;
  const regel = (name, ok, code, text, zusatz) => server.regel(name, ok, code, text, zusatz);
  const d = s.data;
  const akte = vorgang?.stand.akte ?? {};
  const eintraege = vorgang?.eintraege.map((e) => e.schritt) ?? [];
  const mitAktion = (...namen) => eintraege.filter((e) => namen.includes(e.action));
  const stellen = d.decimals ?? akte.decimals ?? 2;
  const heute = schreibDatum(server.uhr());

  /** Menge je Position. Ohne die Regel „mehrfach“ zählt nur die letzte Zeile. */
  const jePosition = (liste = []) => {
    const m = new Map();
    for (const { position, quantity } of liste) m.set(position, plus(o.has('mehrfach') ? NULL : m.get(position) ?? NULL, dezimal(quantity)));
    return m;
  };
  const von = (m, position) => m.get(position) ?? NULL;
  const eineWaehrung = (betraege, streng) => new Set(betraege.map((g) => (streng ? waehrung(g) : g.currency))).size <= 1;

  const zuletzt = (e) => mitAktion('ship').find((x) => x.data.deliveryNote === e);
  const eingaenge = mitAktion('receive').map((x) => ({ versandt: jePosition(zuletzt(x.data.deliveryNote).data.shipped), kam: jePosition(x.data.received) }));
  const eingegangen = (position) => eingaenge.reduce((n, x) => plus(n, von(x.kam, position)), NULL);
  /** Abschnitt 3.5 */
  const offen = (position) => {
    let n = dezimal(akte.items[position - 1].quantity);
    for (const x of mitAktion('ship')) n = minus(n, von(jePosition(x.data.shipped), position));
    if (!o.has('offen-gefehlt')) for (const x of eingaenge) n = plus(n, minus(von(x.versandt, position), von(x.kam, position)));
    let genannt = [];
    for (const x of eintraege) {
      if (x.action === 'claim') genannt = x.data.claimed ?? (o.has('letzte-menge') ? genannt : []);
      if (x.action === 'resolve' && x.data.resolution === 'replacement' && !o.has('offen-ersatz')) n = plus(n, von(jePosition(genannt), position));
    }
    return mindestens0(n);
  };

  /** Mit „nennt-bank“ führt die Behörde aus den Leistungen auch dann ein Kontobuch, wenn der Staat selbst keines hat. */
  const hatKontobuch = (bank) => !o.has('kein-kontobuch') || (o.has('nennt-bank') && bank.id === server.amt.id);

  const pruefungen = {
    'trade.order': {
      open: () => {
        regel('bestellung-menge', d.items.every((x) => groesser(dezimal(x.quantity), NULL)), 'invalid_data', 'Jede Menge ist größer als 0.');
        const preise = d.items.filter((x) => x.unitPrice).map((x) => x.unitPrice);
        const betraege = [...preise, ...(d.netTotal ? [d.netTotal] : [])];
        regel('bestellung-waehrung', eineWaehrung(betraege, !o.has('bestellung-herausgeber')), 'invalid_data', 'Alle Preise haben dieselbe Währung.');
        if (!d.netTotal) return;
        regel('bestellung-preis-fehlt', preise.length === d.items.length, 'invalid_data', 'netTotal steht nur da, wenn jede Zeile einen Preis hat.');
        if (preise.length < d.items.length) return;
        const bei = o.has('bestellung-decimals') ? 2 : stellen;
        // Die Falle der Gleitkommazahlen: 1.005 mal 100 ist 100.49999…
        const summe = o.has('gleitkomma') ? dezimal(d.items.reduce((n, x) => n + Math.round(x.quantity * x.unitPrice.amount * 10 ** bei) / 10 ** bei, 0).toFixed(bei)) : rechneSummen(d.items, bei).netTotal;
        regel('bestellung-summe', gleichViel(dezimal(d.netTotal.amount), summe), 'invalid_data', 'netTotal stimmt nicht.');
      },
      quote: () => pruefungen['trade.order'].open(),
      accept: () => {
        const vorbei = akte.validUntil !== undefined && (o.has('angebot-tag') ? akte.validUntil <= heute : akte.validUntil < heute);
        regel('angebot-frist', !vorbei, 'invalid_transition', 'Das Angebot ist abgelaufen.');
      },
      ship: () => {
        regel('lieferschein-doppelt', !zuletzt(d.deliveryNote), 'conflict', 'Diesen Lieferschein gibt es schon.');
        regel('versand-null', d.shipped.every((x) => groesser(dezimal(x.quantity), NULL)), 'invalid_data', 'Jede Menge ist größer als 0.');
        const m = jePosition(d.shipped);
        const gibtEs = (position) => position <= akte.items.length;
        regel('versand-position', [...m.keys()].every(gibtEs), 'invalid_data', 'Diese Position gibt es nicht.');
        const bekannte = [...m].filter(([position]) => gibtEs(position));
        regel('versand-offen', bekannte.every(([position, n]) => !groesser(n, offen(position))), 'invalid_data', 'So viel ist nicht offen.');
        const alles = akte.items.every((_x, n) => gleichViel(von(m, n + 1), offen(n + 1)));
        regel('versand-teil', akte.partialDelivery !== false || mitAktion('ship').length > 0 || alles, 'invalid_data', 'Teillieferungen sind nicht erlaubt.');
      },
      receive: () => {
        const schein = zuletzt(d.deliveryNote);
        regel('eingang-unbekannt', schein !== undefined, 'invalid_data', 'Diesen Lieferschein gibt es nicht.');
        regel('eingang-doppelt', !mitAktion('receive').some((x) => x.data.deliveryNote === d.deliveryNote), 'conflict', 'Dieser Lieferschein ist schon bestätigt.');
        const versandt = jePosition(schein?.data.shipped);
        const passt = [...jePosition(d.received)].every(([position, n]) => !groesser(n, von(versandt, position)));
        regel('eingang-menge', passt, 'invalid_data', 'Mehr als versandt.');
        if (o.has('eingang-null') && d.received.some((x) => gleichViel(dezimal(x.quantity), NULL))) throw new Verstoss('invalid_data', 'Die Menge ist 0.');
      },
      claim: () => {
        regel('reklamation-menge', [...jePosition(d.claimed)].every(([position, n]) => !groesser(n, eingegangen(position))), 'invalid_data', 'Mehr als eingegangen.');
        if (o.has('letzte-akte') && !d.claimed && akte.claimed) neu.akte.claimed = akte.claimed;
      },
      complete: () => {
        const frist = server.uhr() - 14 * 86400;
        const offene = vorgang.eintraege.filter((e) => e.schritt.action === 'ship' && liesZeit(e.eintrag.time) > frist && !mitAktion('receive').some((x) => x.data.deliveryNote === e.schritt.data.deliveryNote));
        regel('abschluss', offene.length === 0, 'invalid_transition', 'Ein Lieferschein ist noch nicht bestätigt.');
      },
    },
    'trade.invoice': {
      open: () => {
        const eigene = s.author === server.id;
        // Eine falsche Rechnung eines anderen bewegt noch nichts (Abschnitt 1.3).
        if (!eigene && !o.has('rechnung-fremd')) return;
        const betraege = [...d.items.flatMap((x) => [x.unitPrice, x.net]), d.netTotal, ...(d.taxes ?? []).flatMap((x) => [x.base, x.amount]), ...(d.taxTotal ? [d.taxTotal] : []), d.total];
        regel('rechnung-waehrung', eineWaehrung(betraege, !o.has('rechnung-herausgeber')), 'invalid_data', 'Alle Beträge haben dieselbe Währung.');
        const r = rechneSummen(d.items, stellen);
        const ist = (g, soll) => gleichViel(dezimal(g?.amount ?? '0'), soll);
        const zeilen = d.items.every((x, n) => ist(x.net, r.netto[n]));
        const steuern = r.steuern.every((x) => (d.taxes ?? []).some((y) => gleichViel(dezimal(y.rate), x.rate) && ist(y.base, x.base) && ist(y.amount, x.amount)));
        regel('rechnung-zeilen', zeilen, 'invalid_data', 'Eine Zeile stimmt nicht.');
        regel('rechnung-steuer', steuern, 'invalid_data', 'Die Steuer stimmt nicht.');
        regel('rechnung-total', ist(d.netTotal, r.netTotal) && ist(d.taxTotal, r.taxTotal) && ist(d.total, r.total), 'invalid_data', 'Eine Summe stimmt nicht.');
        const andere = [...server.vorgaenge.values()].filter((v) => v.type === s.type && v.host === server.id && v.stand.akte.number === d.number && !(o.has('nummer-storniert') && v.stand.zustand === 'cancelled'));
        regel('rechnung-nummer', andere.length === 0, 'conflict', 'Diese Rechnungsnummer ist vergeben.');
      },
      reportPayment: () => einmal(),
      confirmPayment: () => eingang(false),
      confirmPartial: () => eingang(true),
    },
    'payment.transfer': {
      open: () => {
        if (neu.beteiligte.payeeBank[0].state !== server.id) return;
        regel('ueberweisung-null', groesser(dezimal(d.amount.amount), NULL), 'invalid_data', 'Der Betrag ist größer als 0.');
        if (hatKontobuch(neu.beteiligte.payeeBank[0])) throw new Verstoss(o.has('konto-kuerzel') ? 'not_found' : 'unknown_recipient', 'Dieses Konto gibt es hier nicht.');
      },
      credit: () => {
        const p = vorgang.stand.beteiligte;
        const freigegeben = p.payer[0].state === server.id || mitAktion('authorize').length > 0;
        if (p.payerBank[0].state === server.id) regel('ohne-freigabe', freigegeben, 'invalid_transition', 'Die Bank des Zahlers hat nichts freigegeben.');
      },
    },
    'payment.settlement': {
      open: () => {
        if (hatKontobuch(neu.beteiligte.creditorBank[0])) throw new Verstoss(o.has('ausgleich-kuerzel') ? 'invalid_data' : 'conflict', 'So groß ist die Forderung nicht.');
      },
    },
    'bank.loan': {
      disburse: () => {
        regel('plan-zukunft', d.disbursedOn <= schreibDatum(liesZeit(s.time) + 86400), 'invalid_data', 'Die Auszahlung liegt in der Zukunft.');
        const verspaetet = d.disbursedOn >= akte.firstDue;
        if (!verspaetet) return regel('plan-rechtzeitig', d.schedule === undefined && (d.firstDue ?? akte.firstDue) === akte.firstDue, 'invalid_data', 'Es gilt der Plan aus dem Angebot.');
        const erste = monateSpaeter(d.disbursedOn, 1);
        const soll = linearerPlan({ betrag: akte.principal.amount, satz: akte.annualRate, raten: akte.installments, stellen: akte.decimals, erste });
        regel('plan-nullzeile', (d.schedule?.length ?? 0) <= soll.length, 'invalid_data', 'Der neue Plan hat zu viele Zeilen.');
        const stimmt = d.firstDue === erste && soll.every((z, n) => ['payment', 'interest', 'principal', 'balance'].every((feld) => gleichViel(dezimal(z[feld]), dezimal(d.schedule?.[n]?.[feld] ?? '-1'))) && d.schedule[n].due === z.due);
        regel('plan-verspaetet', stimmt, 'invalid_data', 'Der neue Plan stimmt nicht.');
      },
      recordPayment: () => {
        // Eine falsche Aufteilung übernimmt der Kunde und warnt nur. Hier reicht ein grober Blick auf die Zinsen der ersten Rate.
        if (o.has('aufteilung-haelt-an') && gleichViel(dezimal(d.interestPart), NULL)) throw new Verstoss('invalid_data', 'Die Aufteilung stimmt nicht.');
      },
    },
  };

  /** Eine Überweisung zählt einmal (Abschnitt 4.2). Ohne payment gilt die zuletzt gemeldete. */
  const einmal = () => {
    const gemeldet = (liste) => (o.has('ueberweisung-ohne-nennung') ? undefined : liste.findLast((e) => e.action === 'reportPayment')?.data.payment);
    const payment = d.payment ?? (s.action === 'reportPayment' ? undefined : gemeldet(eintraege));
    if (payment === undefined || (o.has('ueberweisung-meldung') && s.action === 'reportPayment')) return;
    const gezaehlt = [...server.vorgaenge.values()].filter((v) => (v.host === server.id || o.has('ueberweisung-fremd')) && !(o.has('ueberweisung-anderswo') && v.case !== s.case)).some((v) => {
      const schritte = v.eintraege.map((e) => e.schritt);
      return schritte.some((e, n) => (e.action.startsWith('confirm') && (e.data.payment ?? gemeldet(schritte.slice(0, n))) === payment) || (o.has('ueberweisung-gemeldet') && e.action === 'reportPayment' && e.data.payment === payment));
    });
    regel('ueberweisung-einmal', !gezaehlt, 'conflict', 'Diese Überweisung ist schon gezählt.', o.has('ueberweisung-feld') ? {} : { details: { field: 'payment' } });
  };
  const eingang = (teil) => {
    regel('zahlung-waehrung', eineWaehrung([d.receivedAmount, akte.total], !o.has('zahlung-herausgeber')), 'invalid_data', 'Die Währung ist eine andere.');
    regel('zahlung-null', groesser(dezimal(d.receivedAmount.amount), NULL), 'invalid_data', 'Der Betrag ist größer als 0.');
    const bisher = o.has('zahlung-teile') ? [] : mitAktion('confirmPartial');
    const rest = bisher.reduce((n, e) => minus(n, dezimal(e.data.receivedAmount.amount)), dezimal(akte.total.amount));
    const erreicht = !groesser(rest, dezimal(d.receivedAmount.amount));
    // Den Betrag 0 lehnt sonst schon diese Regel ab.
    if (!gleichViel(dezimal(d.receivedAmount.amount), NULL)) regel(teil ? 'zahlung-teil' : 'zahlung-voll', erreicht !== teil, 'invalid_data', 'Der Betrag passt nicht zur Aktion.');
    einmal();
  };
  pruefungen[s.type]?.[s.action]?.();
}

/** Rechnet eine Rechnung neu, wie es ein Server im eigenen Formular tut. */
function berichtige(d) {
  const { currency, issuer } = d.items[0].unitPrice;
  const g = (betrag) => ({ amount: alsText(betrag), currency, issuer });
  const r = rechneSummen(d.items, d.decimals ?? 2);
  d.items.forEach((x, n) => (x.net = g(r.netto[n])));
  Object.assign(d, { netTotal: g(r.netTotal), taxes: r.steuern.map((x) => ({ rate: alsText(runde(x.rate, 2)), base: g(x.base), amount: g(x.amount) })), taxTotal: g(r.taxTotal), total: g(r.total) });
}

/** Aufrufe der Schnittstelle, die Vorgänge eröffnen, lesen und in fremden Protokollen handeln */
export class Vorgangsschnittstelle {
  constructor(server) {
    this.server = server;
  }

  zeige(v) {
    return { id: v.case, type: v.type, status: v.stand.zustand, seq: v.stand.kopf.seq, host: v.host, data: v.stand.akte, frozen: v.angehalten };
  }

  /** Schickt einen Schritt an den Protokollführer und übernimmt den Eintrag aus der Quittung. */
  async schicke(host, jws) {
    const { server } = this;
    if (host === server.id) return void server.nimmSchrittAuf(jws, server.id);
    const nachricht = server.nachricht(host, 'case.step', { step: jws });
    const a = await einzeln(server.partner.get(host).profil.endpoints.inbox, { methode: 'POST', koepfe: { 'Content-Type': 'application/json' }, koerper: Buffer.from(JSON.stringify({ message: nachricht })) });
    const q = zerlege(JSON.parse(a.bytes.toString('utf8')).receipt).inhalt;
    if (q.status !== 'accepted') throw new Verstoss(q.error.code, q.error.message, { details: q.error.details });
    server.uebernimmEintrag(q.result.entry);
  }

  async findeTeilnehmer(adresse) {
    const { server } = this;
    const partner = [...server.partner.values()].find((p) => adresse.endsWith(`@${p.profil.address}`));
    const ort = `${partner.profil.endpoints.entities}&name=${adresse.split('@')[0]}`;
    const t = ohneNull(zerlege(JSON.parse((await hole(ort)).bytes.toString('utf8')).entity).inhalt);
    return { state: partner.id, id: t.id, name: t.name, address: t.address, kind: t.kind };
  }

  async eroeffne({ type, parties, party, data, step }) {
    const { server } = this;
    if (type === 'trade.invoice' && server.ausnahmen.has('rechnung-berichtigt')) berichtige(data);
    const art = server.beschreibungFuer({ type, version: 1 });
    const fuer = server.teilnehmer.get(party);
    const alle = { [art.opener]: [server.beteiligter(fuer)] };
    for (const [rolle, liste] of Object.entries(parties)) alle[rolle] = await Promise.all(liste.map((x) => this.findeTeilnehmer(x)));
    const vorgang = uuid();
    const jws = server.schritt({ vorgang, typ: type, aktion: 'open', rolle: art.opener, fuer, title: art.title, parties: alle, daten: data, step });
    await this.schicke(art.host === 'opener' ? server.id : alle[art.host][0].state, jws);
    return { status: 201, koerper: this.zeige(server.vorgaenge.get(vorgang)) };
  }
}
