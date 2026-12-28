// Strenges Lesen von JSON nach Kapitel 01, Abschnitt 6. JSON.parse allein verschweigt doppelte Schlüssel, Kommazahlen und Tiefe.

export const MAX_TIEFE = 64;

/**
 * Liest JSON und nennt Verstöße gegen die Regeln für Sender.
 * @returns {{ wert: any, maengel: string[], tiefe: number }}
 */
export function liesJson(text) {
  let i = 0;
  let tiefe = 0;
  const maengel = [];
  const melde = (satz) => {
    if (maengel.length < 20) maengel.push(satz);
  };
  const fehler = (was) => {
    throw new SyntaxError(`${was} an Stelle ${i}`);
  };
  const leer = () => {
    for (let c = text.charCodeAt(i); c === 32 || c === 9 || c === 10 || c === 13; c = text.charCodeAt(++i));
  };
  const zeichenkette = () => {
    const anfang = i++;
    for (;;) {
      const ende = text.indexOf('"', i);
      if (ende < 0) fehler('Zeichenkette ohne Ende');
      let schraeg = 0;
      while (text[ende - 1 - schraeg] === '\\') schraeg++;
      i = ende + 1;
      if (schraeg % 2 === 0) break;
    }
    const wert = JSON.parse(text.slice(anfang, i));
    if (!wert.isWellFormed()) melde('Eine Zeichenkette enthält ein halbes Zeichen (Ersatzcode ohne Partner).');
    return wert;
  };
  const wert = (ebene, pfad) => {
    if (ebene > tiefe) tiefe = ebene;
    if (ebene > 2000) fehler('Zu tief verschachtelt');
    leer();
    const c = text[i];
    if (c === '{') {
      const objekt = {};
      i++;
      leer();
      if (text[i] === '}') {
        i++;
        return objekt;
      }
      for (;;) {
        leer();
        if (text[i] !== '"') fehler('Schlüssel erwartet');
        const name = zeichenkette();
        if (Object.hasOwn(objekt, name)) melde(`Der Schlüssel ${pfad}${name} kommt zweimal vor.`);
        leer();
        if (text[i++] !== ':') fehler('Doppelpunkt erwartet');
        Object.defineProperty(objekt, name, { value: wert(ebene + 1, `${pfad}${name}.`), enumerable: true, writable: true, configurable: true });
        leer();
        const z = text[i++];
        if (z === '}') return objekt;
        if (z !== ',') fehler('Komma erwartet');
      }
    }
    if (c === '[') {
      const liste = [];
      i++;
      leer();
      if (text[i] === ']') {
        i++;
        return liste;
      }
      for (;;) {
        liste.push(wert(ebene + 1, `${pfad}${liste.length}.`));
        leer();
        const z = text[i++];
        if (z === ']') return liste;
        if (z !== ',') fehler('Komma erwartet');
      }
    }
    if (c === '"') return zeichenkette();
    for (const [wort, ergebnis] of [['true', true], ['false', false], ['null', null]]) {
      if (text.startsWith(wort, i)) {
        i += wort.length;
        return ergebnis;
      }
    }
    const m = /-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/y;
    m.lastIndex = i;
    const zahl = m.exec(text);
    if (!zahl) fehler('Kein gültiger Wert');
    i += zahl[0].length;
    if (/[.eE]/.test(zahl[0])) melde(`${pfad.slice(0, -1) || 'Der Wert'} ist die Zahl ${zahl[0]}. Zahlen haben weder Komma noch Exponent.`);
    else if (!Number.isSafeInteger(Number(zahl[0]))) melde(`${pfad.slice(0, -1) || 'Der Wert'} liegt außerhalb des erlaubten Zahlenbereichs.`);
    return Number(zahl[0]);
  };
  const ergebnis = wert(0, '');
  leer();
  if (i < text.length) fehler('Text nach dem Ende');
  // Eine Ebene ist ein Objekt oder eine Liste. Der innerste einfache Wert zählt nicht mit.
  const ebenen = zaehleEbenen(ergebnis);
  if (ebenen > MAX_TIEFE) melde(`Die Verschachtelung ist ${ebenen} Ebenen tief, erlaubt sind ${MAX_TIEFE}.`);
  return { wert: ergebnis, maengel, tiefe: ebenen };
}

export function zaehleEbenen(wert) {
  let ebene = [wert];
  let n = 0;
  for (;;) {
    ebene = ebene.filter((w) => typeof w === 'object' && w !== null);
    if (ebene.length === 0) return n;
    n++;
    ebene = ebene.flatMap((w) => Object.values(w));
  }
}

const utf8 = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });

/** Bytes als Text, wirft bei ungültigem UTF-8. */
export const liesUtf8 = (bytes) => utf8.decode(bytes);

/** Felder mit null gelten als nicht vorhanden. Ausnahmen sind base und prev (01, Abschnitt 6, Punkt 5). */
export function ohneNull(wert, ausser = ['base', 'prev'], oben = true) {
  if (Array.isArray(wert)) return wert.map((w) => ohneNull(w, ausser, false));
  if (typeof wert !== 'object' || wert === null) return wert;
  const aus = {};
  for (const [k, w] of Object.entries(wert)) {
    if (w !== null || (oben && ausser.includes(k))) Object.defineProperty(aus, k, { value: ohneNull(w, ausser, false), enumerable: true, writable: true, configurable: true });
  }
  return aus;
}
