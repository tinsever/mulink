// Kleiner Prüfer für JSON Schema 2020-12. Er kennt genau die Schlüsselwörter aus spec/schemas und lehnt andere beim Laden ab.
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { gleich, laenge } from './werte.mjs';

const OHNE_WIRKUNG = new Set(['$schema', 'title', 'description', 'default', 'examples', 'contentEncoding', '$comment']);
const UNTERSCHEMA = new Set(['items', 'contains', 'additionalProperties', 'propertyNames', 'not', 'if', 'then', 'else']);
const LISTE = new Set(['allOf', 'anyOf']);
const TABELLE = new Set(['properties', '$defs']);
const EINFACH = new Set(['$ref', 'type', 'const', 'enum', 'pattern', 'minLength', 'maxLength', 'minimum', 'maximum', 'minItems', 'maxItems', 'required', 'minProperties', 'maxProperties']);

const art = (w) => (w === null ? 'null' : Array.isArray(w) ? 'array' : typeof w);
const passtZuTyp = (w, typ) => (typ === 'integer' ? Number.isInteger(w) : typ === art(w));

export class Schemata {
  constructor(ordner) {
    this.dateien = new Map();
    this.muster = new Map();
    for (const name of readdirSync(ordner).filter((n) => n.endsWith('.schema.json'))) {
      this.dateien.set(name, JSON.parse(readFileSync(join(ordner, name), 'utf8')));
    }
    for (const [name, schema] of this.dateien) this.#pruefeSchluesselwoerter(schema, name, name);
  }

  #pruefeSchluesselwoerter(schema, ort, datei) {
    if (typeof schema === 'boolean') return;
    for (const [wort, wert] of Object.entries(schema)) {
      if (UNTERSCHEMA.has(wort)) this.#pruefeSchluesselwoerter(wert, `${ort}/${wort}`, datei);
      else if (LISTE.has(wort)) wert.forEach((s, i) => this.#pruefeSchluesselwoerter(s, `${ort}/${wort}/${i}`, datei));
      else if (TABELLE.has(wort)) Object.entries(wert).forEach(([k, s]) => this.#pruefeSchluesselwoerter(s, `${ort}/${wort}/${k}`, datei));
      else if (!EINFACH.has(wort) && !OHNE_WIRKUNG.has(wort)) throw new Error(`Das Schlüsselwort ${wort} in ${ort} kennt dieser Prüfer nicht.`);
      if (wort === '$ref') this.#finde(wert, datei);
    }
  }

  /** Nimmt Pflichtfelder heraus, bei denen der Kapiteltext weniger verlangt als das Schema. Der Text geht vor (README, Verbindliche Wörter). */
  lockere(datei, def, felder) {
    const schema = this.dateien.get(`${datei}.schema.json`).$defs[def];
    schema.required = schema.required.filter((f) => !felder.includes(f));
  }

  #finde(ref, datei) {
    const [name, zeiger = ''] = ref.split('#');
    const ziel = name === '' ? datei : name;
    let schema = this.dateien.get(ziel);
    for (const teil of zeiger.split('/').slice(1)) schema = schema?.[teil.replaceAll('~1', '/').replaceAll('~0', '~')];
    if (schema === undefined) throw new Error(`Der Verweis ${ref} in ${datei} führt ins Leere.`);
    return [schema, ziel];
  }

  /**
   * Prüft einen Wert gegen eine Datei (`message`) oder einen Baustein daraus (`receipt#case.step`).
   * @returns {string[]} Verstöße, leer bei einem gültigen Wert
   */
  pruefe(name, wert) {
    const [datei, def] = name.split('#');
    const [schema, ziel] = this.#finde(def === undefined ? '' : `#/$defs/${def}`, `${datei}.schema.json`);
    return this.#pruefe(schema, wert, '', ziel);
  }

  kennt(name) {
    const [datei, def] = name.split('#');
    const schema = this.dateien.get(`${datei}.schema.json`);
    return schema !== undefined && (def === undefined || schema.$defs?.[def] !== undefined);
  }

  #pruefe(schema, wert, pfad, datei) {
    const wo = pfad === '' ? 'Der Wert' : pfad.slice(1);
    if (schema === true) return [];
    if (schema === false) return [`${wo} ist hier nicht erlaubt.`];
    const aus = [];
    const unter = (s, w = wert, p = pfad, d = datei) => this.#pruefe(s, w, p, d);
    const s = schema;
    if (s.$ref !== undefined) {
      const [ziel, zieldatei] = this.#finde(s.$ref, datei);
      aus.push(...unter(ziel, wert, pfad, zieldatei));
    }
    if (s.type !== undefined && ![s.type].flat().some((t) => passtZuTyp(wert, t))) aus.push(`${wo} hat den Typ ${art(wert)} statt ${[s.type].flat().join(' oder ')}.`);
    if ('const' in s && !gleich(wert, s.const)) aus.push(`${wo} ist nicht ${JSON.stringify(s.const)}.`);
    if (s.enum !== undefined && !s.enum.some((w) => gleich(w, wert))) aus.push(`${wo} ist ${kurz(wert)}, erlaubt sind ${s.enum.join(', ')}.`);
    if (typeof wert === 'string') {
      if (s.minLength !== undefined && laenge(wert) < s.minLength) aus.push(`${wo} ist kürzer als ${s.minLength} Zeichen.`);
      if (s.maxLength !== undefined && laenge(wert) > s.maxLength) aus.push(`${wo} ist länger als ${s.maxLength} Zeichen.`);
      if (s.pattern !== undefined && !this.#passt(s.pattern, wert)) aus.push(`${wo} hat nicht die verlangte Form: ${kurz(wert)}`);
    }
    if (typeof wert === 'number') {
      if (s.minimum !== undefined && wert < s.minimum) aus.push(`${wo} ist kleiner als ${s.minimum}.`);
      if (s.maximum !== undefined && wert > s.maximum) aus.push(`${wo} ist größer als ${s.maximum}.`);
    }
    if (Array.isArray(wert)) {
      if (s.minItems !== undefined && wert.length < s.minItems) aus.push(`${wo} hat weniger als ${s.minItems} Einträge.`);
      if (s.maxItems !== undefined && wert.length > s.maxItems) aus.push(`${wo} hat mehr als ${s.maxItems} Einträge.`);
      if (s.items !== undefined) wert.forEach((w, i) => aus.push(...unter(s.items, w, `${pfad}.${i}`)));
      if (s.contains !== undefined && !wert.some((w, i) => unter(s.contains, w, `${pfad}.${i}`).length === 0)) aus.push(`${wo} enthält keinen passenden Eintrag.`);
    }
    if (art(wert) === 'object') {
      const namen = Object.keys(wert);
      for (const pflicht of s.required ?? []) if (!Object.hasOwn(wert, pflicht) || wert[pflicht] === undefined) aus.push(`${pfad === '' ? '' : `${wo}.`}${pflicht} fehlt.`);
      if (s.minProperties !== undefined && namen.length < s.minProperties) aus.push(`${wo} hat weniger als ${s.minProperties} Felder.`);
      if (s.maxProperties !== undefined && namen.length > s.maxProperties) aus.push(`${wo} hat mehr als ${s.maxProperties} Felder.`);
      for (const name of namen) {
        if (s.propertyNames !== undefined && unter(s.propertyNames, name).length > 0) aus.push(`Der Name ${name} in ${wo} hat nicht die verlangte Form.`);
        const eigen = s.properties !== undefined && Object.hasOwn(s.properties, name);
        if (eigen) aus.push(...unter(s.properties[name], wert[name], `${pfad}.${name}`));
        else if (s.additionalProperties !== undefined) aus.push(...unter(s.additionalProperties, wert[name], `${pfad}.${name}`));
      }
    }
    for (const teil of s.allOf ?? []) aus.push(...unter(teil));
    if (s.anyOf !== undefined) {
      const versuche = s.anyOf.map((teil) => unter(teil));
      if (!versuche.some((v) => v.length === 0)) aus.push(...versuche.sort((a, b) => a.length - b.length)[0]);
    }
    if (s.not !== undefined && unter(s.not).length === 0) aus.push(`${wo} enthält etwas, das hier nicht stehen darf.`);
    if (s.if !== undefined) {
      const zweig = unter(s.if).length === 0 ? s.then : s.else;
      if (zweig !== undefined) aus.push(...unter(zweig));
    }
    return [...new Set(aus)];
  }

  #passt(muster, wert) {
    if (!this.muster.has(muster)) this.muster.set(muster, new RegExp(muster, 'u'));
    return this.muster.get(muster).test(wert);
  }
}

const kurz = (wert) => {
  const text = JSON.stringify(wert) ?? String(wert);
  return text.length > 80 ? `${text.slice(0, 77)}…` : text;
};
