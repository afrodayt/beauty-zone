/* global globalThis */
/*
 * Manual stock changes whose result may be unknown (lost answer, server error, closed page).
 *
 * A change is stored BEFORE it is sent and stays "unknown" until the server gives a clear answer. While it is
 * unknown, only the very same request (same key, same numbers, same version) may be sent for that product:
 * the server applies a key at most once, so this finds out the result and never counts twice.
 *
 * localStorage, not sessionStorage: a closed tab must not lose an unknown change. No personal data is stored.
 */
const storageName = (productId) => `bz-admin-stock-${productId}`;

export function createStockAttempts(storage, makeKey) {
  // Holds only what the storage refused to keep (blocked or full): another tab may have finished a stored change.
  const memory = new Map();

  function read(productId) {
    if (memory.has(productId)) {
      return memory.get(productId);
    }

    try {
      const stored = JSON.parse(storage.getItem(storageName(productId)));
      if (stored?.body?.idempotency_key) {
        return stored;
      }
    } catch {
      // storage blocked or damaged: nothing stored
    }

    return null;
  }

  function write(productId, attempt) {
    try {
      storage.setItem(storageName(productId), JSON.stringify(attempt));
      memory.delete(productId);
    } catch {
      memory.set(productId, attempt);
    }
  }

  return {
    // The request whose result is unknown, or null.
    unknown(productId) {
      const attempt = read(productId);

      return attempt?.unknown ? attempt.body : null;
    },

    /*
     * The request to send: the unknown change shown in the form (shownKey) exactly as it was, or a new one.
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
     */
    settle(productId, outcome, key) {
      const attempt = read(productId);
      if (attempt?.body.idempotency_key !== key) {
        return;
      }

      if (outcome === "done" || outcome === "rejected") {
        memory.delete(productId);
        try {
          storage.removeItem(storageName(productId));
        } catch {
          // storage blocked: nothing stored
        }
      } else if (outcome === "refused") {
        write(productId, { ...attempt, unknown: false });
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
