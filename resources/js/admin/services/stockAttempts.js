/* global globalThis */
/*
 * Manual stock changes whose result may be unknown (lost answer, server error, closed page).
 *
 * A change is stored BEFORE it is sent and stays "unknown" until the server gives a clear answer. While it is
 * unknown, only the very same request (same key, same numbers, same version) may be sent for that product:
 * the server applies a key at most once, so this finds out the result and never counts twice.
 *
 * localStorage, not sessionStorage: a closed tab must not lose an unknown change. No personal data is stored.
 * There is no fallback in memory: a key that a reload can lose protects nothing, so then nothing is sent.
 */
const storageName = (productId) => `bz-admin-stock-${productId}`;

// The browser cannot keep the key (storage blocked, full or damaged). Nothing may be sent.
export class StockNotStoredError extends Error {}

export function createStockAttempts(storage, makeKey) {
  // The stored attempt or null. Throws when that cannot be told: there may be an unknown change.
  function read(productId) {
    let attempt;

    try {
      const text = storage.getItem(storageName(productId));
      if (text === null) {
        return null;
      }
      attempt = JSON.parse(text);
    } catch {
      throw new StockNotStoredError("Stock attempt is not readable");
    }

    if (!attempt?.body?.idempotency_key) {
      throw new StockNotStoredError("Stock attempt is damaged");
    }

    return attempt;
  }

  // Stores the attempt and reads it back. On failure the previous one is put back as far as possible.
  function write(productId, attempt) {
    const name = storageName(productId);
    const text = JSON.stringify(attempt);
    let previous = null;

    try {
      previous = storage.getItem(name);
      storage.setItem(name, text);
      if (storage.getItem(name) === text) {
        return;
      }
    } catch {
      // blocked or full
    }

    try {
      if (previous === null) {
        storage.removeItem(name);
      } else {
        storage.setItem(name, previous);
      }
    } catch {
      // At worst the unsent change stays stored as unknown and has to be checked first: still never counted twice.
    }

    throw new StockNotStoredError("Stock attempt is not stored");
  }

  return {
    // The request whose result is unknown, or null. Throws StockNotStoredError when the storage is not readable.
    unknown(productId) {
      const attempt = read(productId);

      return attempt?.unknown ? attempt.body : null;
    },

    /*
     * The request to send: the unknown change shown in the form (shownKey) exactly as it was, or a new one.
     * It is returned only while it is safely stored; otherwise throws StockNotStoredError.
     * Returns null when the form is out of date, because another tab has sent or finished a change meanwhile:
     * nothing may be sent then. Otherwise a change finished there would be sent from here again as a new one.
     */
    begin(productId, draft, shownKey = null) {
      const attempt = read(productId);
      const unknown = attempt?.unknown ? attempt.body : null;
      if ((unknown?.idempotency_key ?? null) !== shownKey) {
        return null;
      }
      if (unknown) {
        return unknown;
      }

      const body = { ...draft, idempotency_key: attempt?.body.idempotency_key ?? makeKey() };
      write(productId, { body, unknown: true });

      return body;
    },

    /*
     * - "done" and "rejected": the key is finished, the next change gets a new one;
     * - "refused": not applied, the admin may correct the numbers. The key is kept: should an earlier copy of the
     *   request still arrive, the corrected one is rejected instead of being applied on top of it;
     * - "unknown": nothing changes.
     * A late answer to an earlier request (another key) does not touch the current one.
     * If the storage fails here, the change stays unknown and is checked again later: the server answers the same.
     */
    settle(productId, outcome, key) {
      try {
        const attempt = read(productId);
        if (attempt?.body.idempotency_key !== key) {
          return;
        }

        if (outcome === "done" || outcome === "rejected") {
          storage.removeItem(storageName(productId));
        } else if (outcome === "refused") {
          write(productId, { ...attempt, unknown: false });
        }
      } catch {
        // stays unknown
      }
    },
  };
}

// What the answer says about the change. Anything that is not a clear answer of this endpoint is "unknown".
export function stockOutcome(response) {
  const { status, data } = response ?? {};

  if (status === 200 && data?.data?.id && data.adjustment) {
    return "done";
  }
  if (status === 409 && data?.item) {
    return ["below_held", "too_many"].includes(data.code) ? "refused" : "rejected";
  }

  return status === 422 && data?.errors ? "refused" : "unknown";
}

// crypto.randomUUID() needs HTTPS; getRandomValues() does not.
export function newKey() {
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");

  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}
