import assert from "node:assert/strict";
import { test } from "node:test";
import {
  cleanSeoText,
  createRow,
  isDirty,
  openConflicts,
  reconcileRows,
  resolveConflict,
  saveRow,
} from "../../resources/js/admin/services/seoTextDraft.js";

const item = (overrides = {}) => ({
  id: "home",
  default_title: "Default T",
  default_description: "Default D",
  title: null,
  description: null,
  lock_version: 0,
  ...overrides,
});
const stale = (current) => () =>
  Promise.reject(Object.assign(new Error("409"), { response: { status: 409, data: { item: current } } }));

test("a default text is not put into the draft, so saving the other field does not freeze it", async () => {
  const row = createRow(item());
  assert.deepEqual(row.draft, { title: "", description: "" });
  row.draft.title = "Mine T";

  let sent;
  const { outcome } = await saveRow(row, (payload) => {
    sent = payload;
    return Promise.resolve(item({ title: "Mine T", lock_version: 1 }));
  });

  assert.equal(outcome, "saved");
  assert.deepEqual(sent, { title: "Mine T", description: "", lock_version: 0 });
  assert.equal(isDirty(row), false);
});

test("another admin's edit is merged, and the same field asks for a choice", async () => {
  const row = createRow(item());
  row.draft.title = "Mine T";

  const merged = item({ description: "Theirs D", lock_version: 1 });
  assert.equal((await saveRow(row, stale(merged))).outcome, "merged");
  assert.deepEqual(row.draft, { title: "Mine T", description: "Theirs D" });

  assert.equal((await saveRow(row, stale({ ...merged, title: "Theirs T", lock_version: 2 }))).outcome, "conflict");
  assert.deepEqual(openConflicts(row), ["title"]);
  resolveConflict(row, "title", "server");
  assert.deepEqual(row.draft, { title: "Theirs T", description: "Theirs D" });
});

test("a changed default does not make a row dirty", () => {
  const [row] = reconcileRows([createRow(item())], [item({ default_description: "New default" })]);
  assert.equal(isDirty(row), false);
  assert.equal(row.item.default_description, "New default");
});

test("the text is cleaned as on the server, and the editor's own 503 is a definite refusal", async () => {
  assert.equal(cleanSeoText("  Prvý\r\n\u00A0 názov\u200B "), "Prvý názov");
  assert.equal(cleanSeoText(" \u00A0\u200B\n"), "");

  const row = createRow(item());
  row.draft.title = "Mine T";
  const response = { status: 503, data: { code: "site_seo_texts_unavailable" } };
  const { outcome } = await saveRow(row, () => Promise.reject(Object.assign(new Error("503"), { response })));
  assert.equal(outcome, "failed");
  assert.equal(row.draft.title, "Mine T");
});
