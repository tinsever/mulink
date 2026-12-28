// Gegenproben: Der Testserver verletzt genau eine Regel. Das Prüfprogramm muss es an der genannten Stelle merken.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { pruefeAttrappe } from './lauf.mjs';

/** @param {[string, string, 'SOLL'?][]} faelle abgeschaltete Regel, Prüfung, die sie bemerken muss, und deren Art */
export function gegenproben(name, optionen, faelle) {
  describe(name, { concurrency: 8 }, () => {
    for (const [regel, erwartet, art = 'MUSS'] of faelle) {
      it(`ohne „${regel}“ fällt ${erwartet} durch`, async () => {
        const { verfehlt } = await pruefeAttrappe({ ausnahmen: [regel], ...optionen });
        assert.ok(verfehlt(art).includes(erwartet), `Nicht bestanden waren nur: ${verfehlt(art).join(', ') || 'keine'}`);
      });
    }
  });
}
