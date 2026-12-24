import { test } from "node:test";
import assert from "node:assert/strict";
import {
  exactClient,
  duplicatePhoneMessage,
  postSavePhoneWarning,
} from "../../resources/js/admin/utils/clientEditing.js";
import { createStaleGuard } from "../../resources/js/admin/services/staleGuard.js";

test("client response must match target and carry revision", () => {
  const valid = { id: 1, revision: "a".repeat(64) };
  assert.equal(exactClient({ client: valid }, 1), valid);
  assert.equal(exactClient({ data: valid }, 2), null);
  assert.equal(exactClient({ client: { id: 1 } }, 1), null);
});
test("A to B to A client reads and saves remain bound to their opening generation", () => {
  let target = 1;
  const guard = createStaleGuard(() => target);
  const old = guard.capture();
  target = 2;
  guard.next();
  const b = guard.capture();
  target = 1;
  guard.next();
  const fresh = guard.capture();
  assert.equal(old(), false);
  assert.equal(b(), false);
  assert.equal(fresh(), true);
});
test("shared phones are explicit advisory only", () => {
  assert.equal(duplicatePhoneMessage({ total: 0 }), "");
  assert.match(duplicatePhoneMessage({ total: 2, archived: 1 }), /семейный номер допустим/);
});

test("late duplicate warning respects authoritative save metadata, even after zero preflight", () => {
  const response = { meta: { phone_matches: { total: 2, active: 1, archived: 1 } } };
  assert.ok(postSavePhoneWarning(response, { total: 0 }));
  assert.ok(postSavePhoneWarning(response, { total: 1, archived: 0 }));
  assert.equal(postSavePhoneWarning(response, { total: 2, archived: 1 }), "");
  assert.equal(postSavePhoneWarning({ meta: {} }, null), "");
});
