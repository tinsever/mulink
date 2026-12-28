import { gegenproben } from './gegenproben.mjs';

gegenproben('Einträge übernehmen und Datenschutz', { stufe: 'vorgaenge' }, [
  ['eintrag-absender', 'eintrag.unterschrift'], ['verfasser', 'eintrag.unterschrift'], ['erster-eintrag', 'eintrag.aufbau'], ['nicht-beteiligt', 'eintrag.unbeteiligt'], ['zwei-fassungen', 'eintrag.zwei-fassungen'],
  ['luecke', 'eintrag.luecke'], ['kette', 'eintrag.nachrechnen'], ['nachrechnen', 'eintrag.nachrechnen'], ['schritt-zweimal', 'eintrag.schritt-zweimal'], ['schritt-je-verfasser', 'eintrag.schritt-fremd'], ['stumm-case.sync', 'luecke.abgleich'], ['handelnder', 'eintrag.handelnder'],
  ['verfasser-nicht-suchen', 'eintrag.dritter'], ['verfasser-nicht-suchen', 'wechsel.verfasser'], ['verfasser-ungeklaert', 'eintrag.dritter-unerreichbar'], ['verfasser', 'eintrag.dritter-falsch'], ['verfasser-haelt-an', 'eintrag.dritter-falsch'],
  ['verfasser-haelt-an', 'eintrag.dritter-unerreichbar'], ['fremder-haelt-an', 'eintrag.fremder-fuehrer'], ['fremder-protokollfuehrer', 'eintrag.fremder-fuehrer'], ['angehalten', 'eintrag.zwei-fassungen'], ['angehalten', 'eintrag.nachrechnen'],
  ['eintrag-zukunft', 'eintrag.zukunft'], ['eintrag-nach-widerruf', 'eintrag.widerrufen'], ['eintrag-rueckdatiert', 'eintrag.widerrufen'], ['eintrag-frisch', 'wechsel.alter-eintrag'], ['opener-als-rolle', 'eintrag.schluesselwort'],
  ['widerruf-until', 'wechsel.eintrag-ausgemustert'], ['verfasser-zeit', 'eintrag.schluessel-zeit'], ['verfasser-haelt-an', 'eintrag.schluessel-zeit'], ['eintrag-adresse', 'eintrag.adresse'],
  ['fremder-protokollfuehrer', 'eintrag.fremder-gleich'], ['fremder-ohne-abgleich', 'luecke.fremder', 'SOLL'], ['fremder-abgleich-stand', 'luecke.fremder', 'SOLL'], ['fremde-antwort-wirkt', 'luecke.fremde-antwort'],
  ['rueckzug-fuehrer', 'rueckzug.falscher-fuehrer'], ['rueckzug-verraet', 'rueckzug.unbeteiligt'], ['nachweis-ungeprueft', 'eintrag.nachweis'], ['nachweis-vorgang-doppelt', 'eintrag.nachweis-nummer'], ['nachweis-nur-nummer', 'eintrag.nachweis-fremde-nummer'], ['nachweis-schluessel', 'eintrag.nachweis-schluessel'], ['nachweis-ungeprueft-bleibt', 'eintrag.nachweis-ersetzt'],
  ['abgleich-fremder', 'fremde.abgleich'], ['liste-fremder', 'fremde.liste'],
]);
