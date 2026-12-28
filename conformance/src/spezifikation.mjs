// Lädt Schemas, Vorgangsarten und Beispiele aus spec/.
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { Schemata } from './schema.mjs';
import { ladeVorgangsarten } from './vorgang.mjs';

export function ladeSpezifikation(ordner = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'spec')) {
  if (!existsSync(join(ordner, 'schemas', 'message.schema.json'))) throw new Error(`In ${ordner} liegt keine Spezifikation. Nenne den Ordner mit --spec.`);
  const schemata = new Schemata(join(ordner, 'schemas'));
  // Kapitel 06, Abschnitt 1, und Kapitel 05, Abschnitt 2.5, sagen SOLL. Das Schema verlangt mehr. Der Text geht vor.
  schemata.lockere('message', 'mail', ['thread', 'official']);
  schemata.lockere('common', 'file', ['mediaType', 'size']);
  return {
    ordner, schemata, arten: ladeVorgangsarten(join(ordner, 'types')),
    beispiel: (name) => JSON.parse(readFileSync(join(ordner, 'examples', `${name}.json`), 'utf8')),
  };
}

/** Kürzel, HTTP-Status und Wiederholbarkeit aus Kapitel 04, Abschnitt 7. null heißt: hängt vom Fall ab. */
export const KUERZEL = {
  invalid_request: [400, false], invalid_signature: [401, false], unknown_key: [401, null], not_connected: [403, false], blocked: [403, false],
  not_allowed: [403, false], unknown_recipient: [404, false], not_found: [404, false], conflict: [409, false], gap: [409, true],
  invalid_transition: [409, false], withdrawn: [409, false], expired: [410, false], too_large: [413, false], invalid_data: [422, false],
  unsupported: [422, false], rejected_by_policy: [422, false], insufficient_funds: [422, false], insufficient_stock: [422, false],
  limit_exceeded: [422, false], rate_limited: [429, true], internal: [500, true], unavailable: [503, true],
};
