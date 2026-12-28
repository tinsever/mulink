import { gegenproben } from './gegenproben.mjs';

gegenproben('Zustellungen des Servers', { handeln: true }, [
  ['parameter', 'verbinden.accept'], ['eigene-laufzeit', 'gesamt.eingang'], ['neue-bytes', 'zustellung.gast.bytes'], ['ohne-retry-after', 'zustellung.gast.retry-after'], ['sichtbarkeit', 'handlung.ereignis'], ['ereignis-an-alle', 'zustellung.ereignis'], ['anerkennung-nur-abo', 'zustellung.anerkennung'],
  ['widerruf-ohne-status', 'handlung.status-widerrufen'], ['angabe-haelt-an', 'abgleich.angabe'], ['angabe-egal', 'abgleich.angabe'], ['stumm-case.list', 'abgleich.angabe'], ['fremde-liste-schweigt', 'abgleich.unbeteiligt', 'SOLL'], ['fremde-liste-stand', 'abgleich.unbeteiligt', 'SOLL'], ['fremde-antwort-wirkt', 'abgleich.unbeteiligt-folgenlos'], ['status-grund', 'status.ohne-grund'], ['status-grund', 'zustellung.status'], ['anerkennung-jeder', 'ereignis.anerkennung-ohne-abo'], ['stumm-link.accept', 'verbinden.annahme'], ['stumm-link.request', 'zustellung.anfrage'], ['stumm-case.entry', 'zustellung.behoerde'],
  ['stumm-event.publish', 'zustellung.ereignis'], ['stumm-mail.send', 'zustellung.post'], ['stumm-credential.status', 'zustellung.status'],
]);
