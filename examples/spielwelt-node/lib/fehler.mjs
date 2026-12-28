// Fehlerkürzel aus Kapitel 04, Abschnitt 7: HTTP-Status und ob eine Wiederholung sinnvoll ist.
const KUERZEL = {
  invalid_request: [400, false],
  invalid_signature: [401, false],
  unknown_key: [401, false],
  not_connected: [403, false],
  blocked: [403, false],
  not_allowed: [403, false],
  unknown_recipient: [404, false],
  not_found: [404, false],
  conflict: [409, false],
  gap: [409, true],
  invalid_transition: [409, false],
  withdrawn: [409, false],
  expired: [410, false],
  too_large: [413, false],
  invalid_data: [422, false],
  unsupported: [422, false],
  rejected_by_policy: [422, false],
  insufficient_funds: [422, false],
  insufficient_stock: [422, false],
  limit_exceeded: [422, false],
  rate_limited: [429, true],
  internal: [500, true],
  unavailable: [503, true],
};

/**
 * Ein Fehler des Protokolls.
 * `result` landet in der Quittung. `danach` läuft, nachdem die Verarbeitung zurückgerollt ist,
 * zum Beispiel um einen Vorgang anzuhalten.
 */
export class Fehler extends Error {
  constructor(code, text, { details, result, danach } = {}) {
    super(text);
    Object.assign(this, { code, details, result, danach });
  }

  get status() {
    return KUERZEL[this.code]?.[0] ?? 422;
  }

  get voruebergehend() {
    return KUERZEL[this.code]?.[1] ?? false;
  }

  alsObjekt() {
    return {
      code: this.code,
      message: this.message,
      temporary: this.voruebergehend,
      ...(this.details && { details: this.details }),
    };
  }
}

/** Entscheidet nach Kapitel 04, Abschnitt 7, ob ein empfangener Fehler vorübergehend ist. */
export const istVoruebergehend = (fehler) => KUERZEL[fehler?.code]?.[1] ?? fehler?.temporary === true;
