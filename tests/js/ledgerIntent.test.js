import assert from "node:assert/strict";
import { test } from "node:test";
import { ledgerIntent, saveLedgerIntent } from "../../resources/js/admin/services/ledgerIntent.js";

test("double submit and timeout retry use one immutable ledger intent", async () => {
  const state = ledgerIntent();
  let resolve;
  const submitted = [];
  const send = (payload) => {
    submitted.push({ ...payload });
    return new Promise((ok) => {
      resolve = ok;
    });
  };
  const makeKey = () => "one";
  const first = saveLedgerIntent(state, { amount: 10 }, send, makeKey);
  assert.equal(await saveLedgerIntent(state, { amount: 99 }, send, makeKey), "busy");
  resolve();
  assert.equal(await first, "saved");
  assert.deepEqual(submitted, [{ amount: 10, idempotency_key: "one" }]);

  const lost = await saveLedgerIntent(
    state,
    { amount: 20 },
    (body) => {
      submitted.push({ ...body });
      throw new Error("timeout");
    },
    () => "two"
  );
  assert.equal(lost, "unknown");
  assert.equal(state.unknown, true);
  assert.equal(
    await saveLedgerIntent(
      state,
      { amount: 99 },
      (body) => {
        submitted.push({ ...body });
        return Promise.resolve();
      },
      () => "three"
    ),
    "saved"
  );
  assert.deepEqual(submitted.slice(-2), [
    { amount: 20, idempotency_key: "two" },
    { amount: 20, idempotency_key: "two" },
  ]);
  assert.equal(state.pending, null);
});
