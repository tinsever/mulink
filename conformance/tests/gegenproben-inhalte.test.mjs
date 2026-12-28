import { gegenproben } from './gegenproben.mjs';

gegenproben('Post', { stufe: 'post' }, [['post-absender', 'post.absender'], ['anhang', 'post.ungueltig'], ['post-empfaenger', 'post.unbekannt'], ['handelnder', 'post.handelnder'], ['post-neue-empfaenger', 'post.neue-empfaenger']]);
gegenproben('Ereignisse', { stufe: 'ereignisse' }, [['ereignis-form', 'ereignis.ungueltig'], ['ereignis-herkunft', 'ereignis.herkunft'], ['abo', 'ereignis.ohne-abo'], ['ereignis-doppelt', 'ereignis.kennung-doppelt'], ['ereignis-amtlich', 'ereignis.amtlich'], ['ereignis-amtlich', 'ereignis.amtlich-rueckzug'], ['amtlich-rueckzug', 'ereignis.amtlich-rueckzug'], ['ereignis-gross', 'ereignis.gross'], ['handelnder', 'ereignis.handelnder'], ['anerkennung-ablehnen', 'ereignis.anerkennung-amt'], ['anerkennung-jeder', 'ereignis.anerkennung-ohne-abo']]);
gegenproben('Nachweise', { stufe: 'nachweise' }, [
  ['nachweis-amtlich', 'nachweis.amtlich'], ['nachweis-gross', 'nachweis.gross'], ['status-gross', 'nachweis.gross'],
  ['nachweis-form', 'nachweis.ungueltig'], ['nachweis-herkunft', 'nachweis.aussteller'], ['nachweis-inhaber', 'nachweis.inhaber'], ['nachweis-nur-nummer', 'nachweis.nummer-doppelt'], ['nachweis-nur-nummer', 'nachweisstatus.fremder'], ['grund-bytes', 'nachweisstatus.grund'], ['grund-streng', 'nachweisstatus.grund'],
  ['nachweis-anders', 'nachweis.nummer-anders'], ['nachweis-nur-bytes', 'nachweis.neu-unterschrieben'], ['nachweis-reihenfolge', 'nachweis.neu-unterschrieben'], ['status-aussteller', 'nachweisstatus.aussteller'],
  ['status-herkunft', 'nachweisstatus.unterzeichner'], ['status-form', 'nachweisstatus.form'], ['status-unbekannt', 'nachweisstatus.unbekannt'], ['nachweis-nur-bytes', 'nachweis.ohne-angaben'],
]);
gegenproben('Nachweise über die Schnittstelle', { stufe: 'nachweise' }, [
  ['nummer-erster', 'schnittstelle.nummer-mehrdeutig'], ['nummer-issuer-egal', 'schnittstelle.nummer-mehrdeutig'], ['nachweis-nur-nummer', 'schnittstelle.nummer-mehrdeutig'], ['grund-still', 'schnittstelle.widerruf-grund'], ['grund-streng', 'schnittstelle.widerruf-grund'],
  ['ersetzt-still', 'schnittstelle.nachweis-ersetzt'], ['ersetzt-ohne-status', 'schnittstelle.nachweis-ersetzt'], ['nachweis-ungeprueft-bleibt', 'schnittstelle.nachweis-ersetzt'], ['ungeprueft-echt', 'schnittstelle.nachweis-ersetzt'],
  ['angaben-liste', 'schnittstelle.leere-angaben'], ['ausgestellt-angaben-liste', 'schnittstelle.ausstellen-ohne-angaben'],
]);
