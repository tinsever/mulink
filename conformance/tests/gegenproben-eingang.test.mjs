import { gegenproben } from './gegenproben.mjs';

gegenproben('Posteingang und Umschlag', { stufe: 'kern' }, [
  ['methode', 'eingang.methode'], ['groesse', 'eingang.zugross'], ['version', 'eingang.version'], ['form', 'eingang.form'], ['empfaenger', 'eingang.empfaenger'],
  ['zeitform', 'eingang.zeitform'], ['koerperform', 'eingang.koerper'], ['laufzeit', 'eingang.laufzeit'], ['laufzeit', 'eingang.reihenfolge'], ['laufzeit', 'kern.laufzeit'], ['laufzeit', 'wechsel.alter-schluessel'], ['zukunft', 'eingang.zukunft'], ['ablauf', 'eingang.abgelaufen'], ['adresse', 'vorstellung.fremde-adresse'], ['umleitungen', 'vorstellung.umleitungen'], ['nichts-endgueltig', 'vorstellung.ohne-hostdokument'], ['ohne-staat-endgueltig', 'vorstellung.ohne-staat'],
  ['nachrichtentyp', 'kern.unbekannter-typ'], ['verbindung', 'verbinden.unverbunden'], ['annahme', 'verbinden.annahme-ohne-anfrage'], ['kennung-doppelt', 'kern.kennung-doppelt'], ['wiederholung', 'kern.kennung-doppelt'],
  ['koerper', 'verbindung.form'], ['widerruf', 'schluessel.zeitraum'], ['widerruf', 'wechsel.nachtraeglich'], ['akte-fortsetzung', 'wechsel.widerspruch'], ['nachladen', 'wechsel.nachladen', 'SOLL'], ['verzeichnis', 'teilnehmer.liste'], ['status-uuid', 'status.form'],
  ['profil-spaet', 'vorstellung.ohne-profil'], ['veraltetes-abrufen', 'profil.veraltet-adresse'], ['notiz-wirkt', 'ende.notiz'], ['link-ueberholen', 'zustellung.link-zuerst'], ['adresse-ist-staat', 'umzug.neuer-besitzer'],
  ['kopf-401', 'gesamt.koepfe'], ['kopf-no-store', 'gesamt.koepfe'], ['kopf-retry-after', 'gesamt.retry-after', 'SOLL'],
]);
