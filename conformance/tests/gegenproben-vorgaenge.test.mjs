import { gegenproben } from './gegenproben.mjs';

gegenproben('Schritte aufnehmen und auswerten', { stufe: 'vorgaenge' }, [
  ['vorgangsart', 'visum.vorgangsart'], ['fremde-beschreibung', 'visum.fremde-beschreibung'], ['beschreibung', 'eigene.ungueltig'], ['schritt-unterzeichner', 'visum.unterzeichner'], ['schritt-verfasser', 'visum.unterzeichner'],
  ['fremder-schritt', 'fremde.schritt'], ['schritt-anders', 'visum.schritt-anders'], ['schritt-verfasserwechsel', 'auswertung.fremde-kennung'], ['schritt-doppelt', 'visum.schritt-doppelt'], ['zurueckgezogen', 'rueckzug.nie-angekommen'], ['rueckzug', 'rueckzug.nie-angekommen'],
  ['schritt-zukunft', 'visum.zukunft'], ['vorgang-unbekannt', 'fremde.schritt'], ['vorgang-doppelt', 'visum.zweites-open'], ['protokollfuehrer', 'visum.protokollfuehrer'], ['dritte', 'eigene.dritte'],
  ['eigene-beteiligte', 'visum.empfaenger'], ['stand', 'visum.veraltet'], ['stand-ergebnis', 'visum.veraltet'], ['auswertung-rolle', 'visum.rolle'], ['auswertung-zustand', 'visum.zustand'],
  ['schritt-widerrufen', 'visum.vor-widerruf'], ['schritt-widerrufen', 'wechsel.alter-schritt'], ['handelnder', 'visum.handelnder'], ['vorgangsart-wechsel', 'visum.vorgangsart-wechsel'], ['stand-fassung', 'visum.falscher-bezug'],
  ['fremde-frist', 'frist.fremd'], ['ablehnung-egal', 'anhalten.ablehnung'], ['ablehnung-invalid_request', 'anhalten.ablehnung'], ['ablehnung-unknown_key', 'anhalten.ablehnung'], ['angehalten', 'anhalten.ablehnung'], ['ablehnung-immer', 'anhalten.zu-gross'], ['beschreibung-gross', 'eigene.gross'],
  ['dritter-ohne-adresse', 'eigene.adresse'], ['datei-im-schritt', 'auswertung.datei-schritt'], ['nachweis-ungeprueft', 'nachweis.vorgang'], ['nachweis-schluessel', 'nachweis.schluessel-unbekannt'], ['nachweis-nur-nummer', 'nachweis.fremde-nummer'], ['nachweis-vorgang-amtlich', 'nachweis.vorgang-amtlich'],
  ['unknown-key-wiederholen', 'zustellung.unknown-key-quittung'], ['unknown-key-sofort', 'zustellung.unknown-key-einfach', 'SOLL'],
  ['auswertung-pflichtfeld', 'visum.felder'], ['auswertung-grenzen', 'felder.ungueltig'], ['auswertung-pins', 'auswertung.verfall'], ['auswertung-when', 'auswertung.alle'], ['auswertung-resets', 'auswertung.verfall'],
]);
