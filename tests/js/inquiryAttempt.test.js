import { test } from "node:test";
import assert from "node:assert/strict";
import {
  readInquiryAttempt,
  prepareInquiryAttempt,
  clearInquiryAttempt,
} from "../../resources/js/components/site/inquiryAttempt.js";
const a = "11111111-2222-4333-8444-555555555555";
const b = "11111111-2222-4333-8444-555555555556";
function storage(initial = null) {
  let value = initial;
  return {
    getItem: () => value,
    setItem: (key, next) => {
      value = next;
    },
    removeItem: () => {
      value = null;
    },
  };
}

test("legacy unresolved key never expires and a reload reuses it without PII", () => {
  const state = storage(`${a}|1`);
  assert.equal(
    prepareInquiryAttempt(state, null, () => b),
    a
  );
  assert.equal(state.getItem(), a);
  assert.equal(readInquiryAttempt(state), a);
  clearInquiryAttempt(state, a);
  assert.equal(
    prepareInquiryAttempt(state, null, () => b),
    b
  );
});
test("blocked, corrupted or no-op storage fails before a POST can be started", () => {
  assert.throws(() => prepareInquiryAttempt(storage("corrupt"), null, () => b));
  assert.throws(() =>
    prepareInquiryAttempt(
      {
        getItem: () => {
          throw Error("blocked");
        },
      },
      null,
      () => b
    )
  );
  assert.throws(() => prepareInquiryAttempt({ getItem: () => null, setItem: () => {} }, null, () => b));
  assert.throws(() =>
    prepareInquiryAttempt(
      {
        getItem: () => null,
        setItem: () => {
          throw Error("blocked");
        },
      },
      null,
      () => b
    )
  );
  assert.throws(() => prepareInquiryAttempt(storage(a), b, () => b));
});
