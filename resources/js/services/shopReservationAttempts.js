const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const storageName = (productId) => `bz-shop-attempt-${productId}`;

export class ReservationAttemptStorageError extends Error {}

/**
 * An unresolved request may have been accepted minutes or hours ago.
 * Never age its key out after a lost response: retain only the opaque key in this tab, not personal data.
 * Previous versions stored key|timestamp. Recover that key without applying the old 30-minute TTL.
 */
export function createReservationAttempts(getStorage, newKey) {
  function storage() {
    try {
      return getStorage();
    } catch {
      throw new ReservationAttemptStorageError();
    }
  }

  return {
    key(productId) {
      try {
        const area = storage();
        const name = storageName(productId);
        const saved = area.getItem(name);
        const key = saved === null ? newKey() : saved.split("|")[0];
        if (!UUID_PATTERN.test(key)) {
          throw new ReservationAttemptStorageError();
        }
        area.setItem(name, key);
        if (area.getItem(name) !== key) {
          throw new ReservationAttemptStorageError();
        }
        return key;
      } catch {
        throw new ReservationAttemptStorageError();
      }
    },
    finish(productId) {
      try {
        const area = storage();
        area.removeItem(storageName(productId));
        return area.getItem(storageName(productId)) === null;
      } catch {
        // If a successful receipt could not erase the key, a later identical submit safely replays it.
        return false;
      }
    },
  };
}
