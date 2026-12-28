// Prüft Objekte mit den Schemas aus spec/schemas. Umgesetzt ist nur, was diese Schemas verwenden.
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { istObjekt, laenge } from './werte.mjs';

const TYPEN = {
  object: istObjekt,
  array: Array.isArray,
  string: (w) => typeof w === 'string',
  integer: Number.isSafeInteger,
  number: (w) => typeof w === 'number',
  boolean: (w) => typeof w === 'boolean',
  null: (w) => w === null,
};

export class Schemas {
  /** `streng: false` lockert die Schemas dort, wo der Text der Kapitel mehr erlaubt. Der Text geht vor. */
  constructor(ordner, { streng = false, test = false } = {}) {
    this.dateien = {};
    for (const datei of readdirSync(ordner)) {
      this.dateien[datei] = JSON.parse(readFileSync(join(ordner, datei), 'utf8'));
    }
    if (!streng) this.lockern();
    if (test) this.dateien['common.schema.json'].$defs.webUrl.pattern = '^https?://[^\\s]+$';
  }

  lockern() {
    const gemeinsam = this.dateien['common.schema.json'].$defs;
    gemeinsam.file.required = ['name', 'digest']; // 05, 2.5: mediaType und size SOLLEN vorhanden sein
    delete gemeinsam.file.properties.mediaType;
    delete gemeinsam.file.properties.size;
    gemeinsam.kind = { type: 'string', minLength: 1 }; // 07, 1.1: unbekannte Arten sind erlaubt
    const post = this.dateien['message.schema.json'].$defs.mail;
    post.required = post.required.filter((n) => n !== 'thread' && n !== 'official'); // 06, 1: SOLL
    delete post.properties.thread; // 06, 1: Eine ungültige Unterhaltung gilt als fehlend
    this.dateien['profile.schema.json'].properties.status = { type: 'string' }; // 03, 2: unbekannt gilt als active
    delete this.dateien['step.schema.json'].$defs.member.properties.address; // 05, 3: Daran scheitert ein Schritt nur beim Protokollführer
    delete this.dateien['event.schema.json'].else; // 06, 3: data ist kein Grund zur Ablehnung
  }

  /** Liefert null oder `{ feld, text }` zum ersten Verstoß. `name` ist etwa 'step' oder 'message#mail.send'. */
  fehler(name, wert) {
    const [datei, teil] = name.split('#');
    const schema = this.dateien[datei + '.schema.json'];
    return this.pruefe(teil ? schema.$defs[teil] : schema, wert, datei + '.schema.json', '');
  }

  pruefe(schema, wert, datei, pfad) {
    const verstoss = (text) => ({ feld: pfad, text });
    if (schema === true) return null;
    if (schema === false) return verstoss('ist hier nicht erlaubt');
    const tiefer = (s, w, name) => this.pruefe(s, w, datei, pfad ? `${pfad}.${name}` : String(name));
    const passt = (s) => !this.pruefe(s, wert, datei, pfad);

    if (schema.$ref) {
      const [andere, teil] = schema.$ref.split('#');
      const ziel = this.dateien[andere || datei];
      const treffer = this.pruefe(teil ? ziel.$defs[teil.replace('/$defs/', '')] : ziel, wert, andere || datei, pfad);
      if (treffer) return treffer;
    }
    const typen = [schema.type ?? []].flat(); // ein Typ oder eine Liste erlaubter Typen
    if (typen.length && !typen.some((t) => TYPEN[t](wert))) return verstoss(`muss vom Typ ${typen.join(' oder ')} sein`);
    if ('const' in schema && wert !== schema.const) return verstoss('hat einen anderen Wert als erwartet');
    if (schema.enum && !schema.enum.includes(wert)) return verstoss('hat einen unbekannten Wert');

    if (typeof wert === 'string') {
      if (schema.pattern && !new RegExp(schema.pattern, 'u').test(wert)) return verstoss('hat eine falsche Form');
      if (laenge(wert) < (schema.minLength ?? 0)) return verstoss('ist zu kurz');
      if (laenge(wert) > (schema.maxLength ?? Infinity)) return verstoss('ist zu lang');
    }
    if (typeof wert === 'number') {
      if (wert < (schema.minimum ?? -Infinity) || wert > (schema.maximum ?? Infinity)) return verstoss('liegt außerhalb der Grenzen');
    }
    if (Array.isArray(wert)) {
      if (wert.length < (schema.minItems ?? 0)) return verstoss('hat zu wenige Einträge');
      if (wert.length > (schema.maxItems ?? Infinity)) return verstoss('hat zu viele Einträge');
      if (schema.items) for (const [i, w] of wert.entries()) { const f = tiefer(schema.items, w, i); if (f) return f; }
    }
    if (istObjekt(wert)) {
      for (const name of schema.required ?? []) {
        if (!Object.hasOwn(wert, name)) return { feld: pfad ? `${pfad}.${name}` : name, text: 'fehlt' };
      }
      const namen = Object.keys(wert);
      if (namen.length < (schema.minProperties ?? 0)) return verstoss('hat zu wenige Felder');
      if (namen.length > (schema.maxProperties ?? Infinity)) return verstoss('hat zu viele Felder');
      for (const name of namen) {
        const eigenes = schema.properties && Object.hasOwn(schema.properties, name) ? schema.properties[name] : schema.additionalProperties;
        const f = (schema.propertyNames && tiefer(schema.propertyNames, name, name)) || (eigenes !== undefined && tiefer(eigenes, wert[name], name));
        if (f) return f;
      }
    }
    for (const s of schema.allOf ?? []) { const f = this.pruefe(s, wert, datei, pfad); if (f) return f; }
    if (schema.anyOf && !schema.anyOf.some(passt)) return verstoss('passt zu keiner erlaubten Form');
    if (schema.not && passt(schema.not)) return verstoss('ist so nicht erlaubt');
    if (schema.if) {
      const zweig = passt(schema.if) ? schema.then : schema.else;
      if (zweig !== undefined) return this.pruefe(zweig, wert, datei, pfad);
    }
    return null;
  }
}
