import { test } from "node:test";
import assert from "node:assert/strict";
import {
  createReservationAttempts,
  ReservationAttemptStorageError,
} from "../../resources/js/services/shopReservationAttempts.js";

const key = "123e4567-e89b-42d3-a456-426614174000";
const next = "123e4567-e89b-42d3-a456-426614174001";

function memoryStorage() {
  const values = new Map();
  return {
    getItem: (name) => values.get(name) ?? null,
    setItem: (name, value) => values.set(name, value),
    removeItem: (name) => values.delete(name),
  };
}
test("a lost response remains replayable after previous TTL and reload", () => {
  const storage = memoryStorage();
  storage.setItem("bz-shop-attempt-1", `${key}|0`);
  const afterReload = createReservationAttempts(
    () => storage,
    () => next
  );
  assert.equal(afterReload.key(1), key);
  assert.equal(storage.getItem("bz-shop-attempt-1"), key);
  const retry = createReservationAttempts(
    () => storage,
    () => next
  );
  assert.equal(retry.key(1), key);
  retry.finish(1);
  assert.equal(retry.key(1), next);
});
test("blocked, corrupted or silently dropped storage cannot start an unsafe new request", () => {
  const blocked = createReservationAttempts(
    () => {
      throw Error("blocked");
    },
    () => key
  );
  assert.throws(() => blocked.key(1), ReservationAttemptStorageError);
  const silent = createReservationAttempts(
    () => ({ getItem: () => null, setItem: () => {} }),
    () => key
  );
  assert.throws(() => silent.key(1), ReservationAttemptStorageError);
  const storage = memoryStorage();
  storage.setItem("bz-shop-attempt-1", "broken");
  const corrupted = createReservationAttempts(
    () => storage,
    () => key
  );
  assert.throws(() => corrupted.key(1), ReservationAttemptStorageError);
});
