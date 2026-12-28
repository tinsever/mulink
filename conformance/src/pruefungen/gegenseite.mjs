// Was der geprüfte Staat von sich aus schickt: Handlungen seiner Behörde, Zustellungen, Fristen.
import { gleich, liesZeit } from '../werte.mjs';
import { zerlege } from '../jws.mjs';
import { pruefeProfil } from '../auffinden.mjs';
import { pruefeBeleg } from '../beleg.mjs';
import { themaPasst } from '../staat.mjs';
import { schlafe } from '../umgebung.mjs';
import { gleicheAb, handle, pruefeEintrag, schickeSchritt, visumsantrag, vorgangVon } from './akte.mjs';
import { datei } from './post.mjs';
import { bereiteWartezeitenVor } from './verbinden.mjs';
import { bereiteFremdeListeVor, pruefeListenvergleich } from './protokoll.mjs';

const GUT = { unterschrieben: true };

/** Ist die Nachricht eine Anerkennung dieses Prüfstaats? */
const betrifft = (e, staat) => {
  const { topic, data } = zerlege(e.nachricht.body.event).inhalt;
  return topic === 'diplomacy.recognition' && data?.state === staat.id;
};

/** Gibt einen Auftrag an den Befehl aus --handlungs-befehl. */
export async function lasseHandeln(u, p, handlung, werte = {}, { freiwillig = false } = {}) {
  const r = await u.fuehreAus(u.optionen['handlungs-befehl'], { PRUEF_ZIEL: u.ziel.profil.address, PRUEF_HANDLUNG: handlung, ...werte });
  // Diese Handlung kam später dazu. Ältere Befehle kennen sie nicht.
  if (freiwillig && r.status !== 0) p.auslassen(`Der Befehl für „${handlung}“ endete mit ${r.status}: ${r.ausgabe.slice(-200)}`);
  p.wahr(r.status === 0, `Der Befehl für „${handlung}“ endete mit ${r.status}: ${r.ausgabe.slice(-300)}`);
}

/** Lässt die Gegenseite handeln. Die Zustellungen prüft `pruefeZustellungen` am Ende. */
export async function pruefeHandlungen(u, stufen, frist) {
  const { bericht: b } = u;
  const a = u.staaten.get('pruefstaat');
  b.gruppe('Handlungen der geprüften Seite');
  u.handlungen = {};
  if (!u.optionen['handlungs-befehl']) {
    return b.lasseAus([
      ['handlung.visum', 'Rückfrage, Erteilung und Widerruf eines Visums', '05, Abschnitt 12; 07, Abschnitt 6'], ['handlung.ereignis', 'Eigene Ereignisse der geprüften Seite', '06, Abschnitte 3 und 4'],
      ['abgleich.angabe', 'Auswertung von case.list', '05, Abschnitt 8'], ['abgleich.unbeteiligt', 'Auswertung von case.list eines Unbeteiligten', '05, Abschnitt 8', 'SOLL'], ['handlung.post', 'Post der geprüften Seite', '06, Abschnitt 1'], ['handlung.anfrage', 'Verbindungsanfrage der geprüften Seite', '03, Abschnitt 4'],
    ], 'Dafür muss jemand auf der geprüften Seite handeln. Mit --handlungs-befehl geht das automatisch.');
  }
  if (stufen.has('vorgaenge') && u.visastelle) await pruefeVisumsverfahren(u, a);
  if (stufen.has('vorgaenge')) {
    await pruefeListenvergleich(u, lasseHandeln, frist);
    await bereiteFremdeListeVor(u, lasseHandeln);
  }
  const kann = (id) => u.ziel.profil.capabilities.some((f) => f.id === id);
  if (stufen.has('ereignisse') && kann('events')) {
    u.handlungen.ereignisse = await b.pruefe('handlung.ereignis', 'Die geprüfte Seite veröffentlicht ein öffentliches Ereignis und eines nur für Partner', '06, Abschnitte 3 und 4', async (p) => {
      const vorher = new Set((u.liesEreignisse ? (await u.liesEreignisse({ limit: '100' })).liste : []).map((x) => x.id));
      const beginn = Date.now();
      await lasseHandeln(u, p, 'ereignis', { PRUEF_SICHTBARKEIT: 'public' });
      await lasseHandeln(u, p, 'ereignis', { PRUEF_SICHTBARKEIT: 'partners' });
      if (!u.liesEreignisse) return { beginn };
      const neu = (await u.liesEreignisse({ limit: '100' })).liste.filter((x) => !vorher.has(x.id));
      p.gleich(neu.length, 1, 'Zahl der neuen Ereignisse am Endpunkt events');
      p.gleich(neu[0].visibility, 'public', 'visibility');
      return { beginn, oeffentlich: neu[0] };
    });
    u.handlungen.anerkennung = await b.pruefe('handlung.anerkennung', 'Die geprüfte Seite erkennt den zweiten Prüfstaat an', '06, Abschnitt 6', async (p) => {
      const beginn = Date.now();
      await lasseHandeln(u, p, 'anerkennung', { PRUEF_KENNUNG: u.staaten.get('fremd').id }, { freiwillig: true });
      return { beginn };
    });
  }
  if (stufen.has('post') && kann('mail')) u.handlungen.post = await b.pruefe('handlung.post', 'Die geprüfte Seite schreibt eine Post an eine Figur des Prüfstaats', '06, Abschnitt 1', async (p) => {
    await lasseHandeln(u, p, 'post', { PRUEF_AN: a.person.adresse });
    return { beginn: Date.now() };
  });
  u.handlungen.anfrage = await b.pruefe('handlung.anfrage', 'Die geprüfte Seite fragt eine Verbindung zu zwei neuen Prüfstaaten an', '03, Abschnitt 4, Ablauf', async (p) => {
    bereiteWartezeitenVor(u);
    for (const kurz of ['gast', 'stiller']) await lasseHandeln(u, p, 'anfrage', { PRUEF_AN: u.staaten.get(kurz).adresse });
    return { beginn: Date.now() };
  });
}

async function pruefeVisumsverfahren(u, a) {
  const { bericht: b, spez } = u;
  const s = visumsantrag(u, a, { daten: { purpose: 'Staatsbesuch', arrival: '2099-02-10', documents: [datei('einladung.txt', 'Einladung')] } });
  const v = vorgangVon(s);
  const letzter = () => a.vorgaenge.get(v).eintraege.at(-1);
  const holeEintrag = async (p, seq, aktion, status) => {
    const x = await gleicheAb(u, a, v);
    p.wahr(x.eintragsfehler === undefined, `Beim Nachrechnen fällt ein Eintrag durch: ${x.eintragsfehler}`);
    const e = letzter();
    p.gleich(e.seq, seq, 'Nummer des letzten Eintrags');
    p.gleich(e.schritt.action, aktion, 'Aktion');
    p.gleich(e.eintrag.status, status, 'status');
    p.gleich(e.schritt.author, u.ziel.id, 'author');
    p.gleich(e.schritt.party, u.visastelle.id, 'party');
    p.wahr(typeof e.schritt.actor?.name === 'string', 'actor.name fehlt (07, Abschnitt 3).');
    return e;
  };
  const gefragt = await b.pruefe('handlung.rueckfrage', 'Die Visastelle stellt eine Rückfrage: Eintrag 2 mit richtiger Unterschrift, Kette und Auswertung', '05, Abschnitte 3, 6 und 7', async (p) => {
    const x = await schickeSchritt(u, a, s);
    u.erwarte(p, x, null, { ...GUT, was: 'Antrag' });
    await lasseHandeln(u, p, 'rueckfrage', { PRUEF_VORGANG: v });
    return holeEintrag(p, 2, 'ask', 'question');
  });
  if (!gefragt) return;
  u.handlungen.visum = { vorgang: v };
  await b.pruefe('handlung.antwort', 'Der Antragsteller antwortet mit einer schon bekannten Datei ohne Inhalt', '05, Abschnitt 2.5', async (p) => {
    const x = await handle(u, a, v, 'answer', { rolle: 'applicant', daten: { answer: 'Siehe Einladung.', documents: [datei('einladung.txt', 'Einladung', { content: undefined })] } });
    u.erwarte(p, x, null, GUT);
    pruefeEintrag(p, x, { seq: 3, status: 'submitted' });
  });
  const nachweis = await b.pruefe('handlung.erteilen', 'Die Visastelle erteilt das Visum: Der Nachweis im Schritt passt zum Vorgang', '05, Abschnitt 12; 07, Abschnitt 4', async (p) => {
    await lasseHandeln(u, p, 'erteilen', { PRUEF_VORGANG: v });
    const e = await holeEintrag(p, 4, 'grant', 'granted');
    const { inhalt } = u.oeffne(e.schritt.data.credential, 'credential', { zeitfeld: 'issuedAt', frisch: false });
    p.gleich(inhalt.validFrom, e.schritt.data.validFrom, 'validFrom');
    p.gleich(inhalt.validUntil, e.schritt.data.validUntil, 'validUntil');
    const soll = Object.fromEntries([['purpose', 'Staatsbesuch'], ['conditions', e.schritt.data.conditions]].filter(([, w]) => (w ?? '') !== ''));
    p.wahr(gleich(inhalt.claims, soll), `claims ist ${JSON.stringify(inhalt.claims)} statt ${JSON.stringify(soll)}.`);
    return inhalt;
  });
  if (!nachweis) return;
  await b.pruefe('handlung.status-url', 'Der Nachweis nennt statusUrl', '07, Abschnitt 4', (p) => p.wahr(nachweis.statusUrl !== undefined, 'statusUrl fehlt.'), { soll: true });
  if (u.liesStatus) await b.pruefe('handlung.status-gueltig', 'Der Statusendpunkt meldet das Visum als valid', '07, Abschnitt 6', async (p) => p.gleich((await u.liesStatus(nachweis.id)).status, 'valid', 'status'));
  await b.pruefe('handlung.beleg', 'Die Einträge ergeben zusammen einen gültigen Beleg', '09, Abschnitte 2 und 3', (p) => {
    const w = a.vorgaenge.get(v);
    const beleg = pruefeBeleg(JSON.stringify({ mulink: '1.0', kind: 'evidence', case: v, type: w.type, title: 'Beleg der Prüfung', exportedAt: new Date().toISOString().replace(/\.\d+/, ''), entries: w.eintraege.map((e) => e.jws), keyLogs: { [a.id]: a.akte, [u.ziel.id]: u.ziel.akte.liste }, receipts: [] }), spez, { vorbereitenNachweis: u.vorbereitenNachweis });
    p.leer(beleg.schritte.flatMap((x) => x.probleme), 'Verstöße');
  });
  await b.pruefe('handlung.widerrufen', 'Die Visastelle widerruft das Visum: Eintrag 5 im Zustand revoked', '05, Abschnitt 12', async (p) => {
    await lasseHandeln(u, p, 'widerrufen', { PRUEF_VORGANG: v });
    const e = await holeEintrag(p, 5, 'revoke', 'revoked');
    u.handlungen.widerruf = { nachweis: nachweis.id, beginn: Date.now(), grund: e.schritt.data.reason };
  });
  if (u.liesStatus && u.handlungen.widerruf) {
    await b.pruefe('handlung.status-widerrufen', 'Danach meldet der Statusendpunkt revoked mit dem Zeitpunkt der Änderung', '05, Abschnitt 12; 07, Abschnitt 6', async (p) => {
      const x = await u.liesStatus(nachweis.id);
      p.gleich(x.status, 'revoked', 'status');
      p.wahr(liesZeit(x.changedAt) !== null, 'changedAt fehlt.');
    });
    await b.pruefe('status.ohne-grund', 'Die öffentliche Auskunft nennt weder Inhaber noch Grund', '07, Abschnitt 6', async (p) => p.leer(verraet(await u.liesStatus(nachweis.id), u.handlungen.widerruf.grund), 'Die Auskunft enthält'));
  }
}

/** Stellen einer Auskunft, die Inhaber oder Grund verraten. `grund` steht in der Aktion, die den Nachweis widerrief. */
function verraet(auskunft, grund) {
  const felder = ['reason', 'subject'].filter((feld) => auskunft[feld] !== undefined);
  const nenntGrund = typeof grund === 'string' && grund.length > 3 && Object.values(auskunft).some((w) => typeof w === 'string' && w.includes(grund));
  return [...felder.map((feld) => `das Feld ${feld}.`), ...(nenntGrund && felder.length === 0 ? ['den Grund des Widerrufs.'] : [])];
}

/** Zustellungen, die im Hintergrund laufen. Wartet höchstens `frist` Millisekunden ab der jeweiligen Handlung. */
export async function pruefeZustellungen(u, frist) {
  const { bericht: b } = u;
  const [a, f, gast] = ['pruefstaat', 'fremd', 'gast'].map((k) => u.staaten.get(k));
  const h = u.handlungen;
  const rest = (beginn) => Math.max(0, beginn + frist - Date.now());
  const eintraegeVon = (staat, vorgang) => new Set(u.eingang.filter((e) => e.staat === staat && e.nachricht?.type === 'case.entry' && zerlege(e.nachricht.body.entry).inhalt.case === vorgang).map((e) => e.nachricht.body.entry));
  b.gruppe('Zustellungen des geprüften Staates');
  const warteAufEintraege = async (p, staat, vorgang, soll) => {
    const ende = Date.now() + frist;
    for (;;) {
      const da = eintraegeVon(staat, vorgang);
      const fehlt = soll.filter((e) => !da.has(e.jws));
      if (fehlt.length === 0) return;
      if (Date.now() > ende) p.falsch(`In ${frist / 1000} Sekunden kamen die Einträge ${fehlt.map((e) => e.seq).join(', ')} nicht als case.entry bei ${staat.name} an.`);
      await schlafe(250);
    }
  };
  if (u.gemeinsam) {
    await b.pruefe('zustellung.eintraege', 'Alle übrigen beteiligten Staaten bekommen jeden Eintrag als case.entry', '05, Abschnitt 6', async (p) => {
      for (const [staat, verfasser] of [[f, a], [a, f]]) await warteAufEintraege(p, staat, u.gemeinsam, staat.vorgaenge.get(u.gemeinsam).eintraege.filter((e) => e.schritt.author === verfasser.id));
    });
  }
  if (h.visum) {
    await b.pruefe('zustellung.behoerde', 'Schritte der eigenen Behörde kommen als case.entry beim Antragsteller an', '05, Abschnitt 6', (p) => warteAufEintraege(p, a, h.visum.vorgang, a.vorgaenge.get(h.visum.vorgang).eintraege.filter((e) => e.schritt.author === u.ziel.id)));
  }
  if (h.widerruf) {
    await b.pruefe('zustellung.status', 'Nach dem Widerruf kommt eine unterschriebene Auskunft als credential.status, der Grund steht höchstens daneben', '05, Abschnitt 12; 07, Abschnitt 6; 04, Abschnitt 9', async (p) => {
      const e = await u.warteAufNachricht(a, 'credential.status', rest(h.widerruf.beginn));
      p.wahr(e !== null, `In ${frist / 1000} Sekunden kam keine Auskunft an.`);
      const { inhalt } = u.oeffne(e.nachricht.body.status, 'status', { zeitfeld: 'checkedAt', urheber: 'issuer' });
      p.leer(e.maengel, 'Mängel der Nachricht');
      p.gleich(inhalt.credential, h.widerruf.nachweis, 'credential');
      p.gleich(inhalt.status, 'revoked', 'status');
      p.leer(verraet(inhalt, h.widerruf.grund), 'Die Auskunft enthält');
    });
  }
  if (h.ereignisse) {
    await b.pruefe('zustellung.ereignis', 'Abonnenten bekommen beide Ereignisse, andere Staaten keines', '06, Abschnitte 3 und 4', async (p) => {
      const passt = (e) => [...a.partner.get(u.ziel.id).meineAbos].some((m) => themaPasst(m, zerlege(e.nachricht.body.event).inhalt.topic));
      // Was der geprüfte Staat nicht erlaubt, darf auch nicht kommen. Das prüft pruefeAbgelehnteAbos.
      if (![...a.partner.get(u.ziel.id).meineAbos].some((m) => themaPasst(m, 'news.article'))) p.auslassen('Der Server erlaubt dem Prüfstaat kein Abo auf news.article.');
      for (const sichtbar of ['public', 'partners']) {
        const e = await u.warteAufNachricht(a, 'event.publish', rest(h.ereignisse.beginn), (x) => zerlege(x.nachricht.body.event).inhalt.visibility === sichtbar);
        p.wahr(e !== null, `In ${frist / 1000} Sekunden kam das Ereignis mit der Sichtbarkeit ${sichtbar} nicht an.`);
        p.leer(e.maengel, 'Mängel der Nachricht');
        p.wahr(passt(e), 'Das Thema war nicht abonniert.');
      }
      p.wahr(!u.eingang.some((e) => e.staat === f && e.nachricht?.type === 'event.publish' && !betrifft(e, f)), 'Auch der zweite Prüfstaat bekam ein Ereignis, obwohl er nichts abonniert hat.');
    });
  }
  if (h.anerkennung) {
    await b.pruefe('zustellung.anerkennung', 'Eine Anerkennung kommt beim betroffenen Staat an, auch ohne Abo', '06, Abschnitt 6, Regel 2', async (p) => {
      const e = await u.warteAufNachricht(f, 'event.publish', rest(h.anerkennung.beginn), (x) => betrifft(x, f));
      p.wahr(e !== null, `In ${frist / 1000} Sekunden kam die Anerkennung nicht an.`);
      p.leer(e.maengel, 'Mängel der Nachricht');
    });
  }
  if (h.post) {
    await b.pruefe('zustellung.post', 'Die Post kommt beim Heimatstaat des Empfängers an und erfüllt alle Regeln', '06, Abschnitt 1', async (p) => {
      const e = await u.warteAufNachricht(a, 'mail.send', rest(h.post.beginn));
      p.wahr(e !== null, `In ${frist / 1000} Sekunden kam keine Post an.`);
      p.leer(e.maengel, 'Mängel der Nachricht');
      p.gleich(e.nachricht.body.recipients.join(), a.person.id, 'recipients');
      const { mail } = e.nachricht.body;
      p.gleich(mail.official === true, !['person', 'player'].includes(mail.from.kind), 'official');
    });
  }
  if (h.anfrage) await pruefeAnfrage(u, gast, rest(h.anfrage.beginn), frist);
}

/** Fristen fremder Vorgangsarten lösen nichts von selbst aus. Läuft spät, damit die Beobachtung ohne eigene Wartezeit lang ist. */
export async function pruefeFrist(u) {
  if (!u.frist) return;
  await u.bericht.pruefe('frist.fremd', 'Läuft die Frist einer fremden Vorgangsart ab, entsteht kein Eintrag von selbst', '05, Abschnitte 11 und 13', async (p) => {
    const a = u.staaten.get('pruefstaat');
    await schlafe(Math.max(0, u.frist.seit + u.beobachtung * 1000 - Date.now()));
    const x = await gleicheAb(u, a, u.frist.vorgang);
    u.erwarte(p, x, null, GUT);
    const { schritt, eintrag } = a.vorgaenge.get(u.frist.vorgang).eintraege.at(-1);
    p.wahr(x.ergebnis.head.seq === 2, `Eintrag ${x.ergebnis.head.seq} entstand mit der Aktion ${schritt.action} von ${schritt.actor.name}, Zustand ${eintrag.status}.`);
    p.hinweis(`Beobachtet ab dem Ende der Frist: ${Math.round((Date.now() - u.frist.seit) / 1000)} Sekunden.`);
  });
}

/** Die Anfrage der geprüften Seite. Die erste Zustellung scheitert mit Absicht, der Inhalt lässt sich trotzdem prüfen. */
async function pruefeAnfrage(u, gast, rest, frist) {
  const e = await u.warteAufNachricht(gast, 'link.request', rest);
  await u.bericht.pruefe('zustellung.anfrage', 'link.request der geprüften Seite kommt mit gültigem Profil an', '03, Abschnitt 4; 04, Abschnitt 9', (p) => {
    p.wahr(e !== null, `In ${frist / 1000} Sekunden kam keine Anfrage an.`);
    p.leer(e.maengel, 'Mängel der Nachricht');
    p.gleich(pruefeProfil(e.nachricht.body.profile, { schemata: u.spez.schemata, vorbereiten: u.vorbereiten }).profil.id, u.ziel.id, 'Kennung im Profil');
  });
}

/** Beide Seiten fragen gleichzeitig an (03, Abschnitt 4, Tabelle). Danach schweigt der Gaststaat nicht mehr. */
export async function pruefeGegenseitig(u, frist) {
  const gast = u.staaten.get('gast');
  if (!u.eingang.some((e) => e.staat === gast && e.nachricht?.type === 'link.request')) return;
  await u.bericht.pruefe('verbindung.gegenseitig', 'Fragt die andere Seite auch an, ist die Antwort connected, und link.accept folgt', '03, Abschnitt 4, Tabelle', async (p) => {
    // Kurz warten, damit der Server die Quittung auf seine Anfrage verarbeiten kann.
    await schlafe(500);
    if (!gast.partner.has(u.ziel.id)) u.macheBekannt(gast);
    const x = await u.sende(gast, 'link.request', { address: gast.adresse, profile: gast.profil() });
    u.erwarte(p, x, null, GUT);
    p.gleich(x.ergebnis.link, 'connected', 'link');
    u.verbundene.add(gast.id);
    gast.partner.get(u.ziel.id).stand = 'requested';
    p.wahr((await u.warteAufNachricht(gast, 'link.accept', frist)) !== null, `In ${frist / 1000} Sekunden kam kein link.accept an.`);
  });
}
