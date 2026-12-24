import assert from "node:assert/strict";
import { test } from "node:test";
import {
  createRow,
  isDirty,
  isUnsettled,
  openConflicts,
  reconcile,
  reconcileRows,
  resetRow,
  resolveConflict,
  saveRow,
} from "../../resources/js/admin/services/serviceContentDraft.js";

const item = (overrides = {}) => ({
  id: "hifu",
  name: "HIFU lifting",
  default_summary: "Default S",
  default_description: "Default D",
  summary: "Base S",
  description: "Base D",
  lock_version: 1,
  ...overrides,
});

const httpError = (status, data) => Object.assign(new Error(`HTTP ${status}`), { response: { status, data } });
const rejecting = (error) => () => Promise.reject(error);

// A server with the same version check as SiteServiceContentController.
function fakeServer(initial) {
  const server = {
    item: initial,
    send(payload) {
      if (payload.lock_version !== server.item.lock_version) {
        return Promise.reject(httpError(409, { code: "stale", item: server.item }));
      }
      const { summary, description } = payload;
      server.item = { ...server.item, summary, description, lock_version: server.item.lock_version + 1 };

      return Promise.resolve(server.item);
    },
  };

  return server;
}

test("an untouched field takes the server text, an edited one keeps the draft", () => {
  const row = createRow(item());
  row.draft.summary = "Mine S";

  reconcile(row, item({ description: "Theirs D", lock_version: 2 }));

  assert.deepEqual(row.draft, { summary: "Mine S", description: "Theirs D" });
  assert.deepEqual(openConflicts(row), []);
  assert.equal(row.item.lock_version, 2);
  assert.equal(isDirty(row), true);
});

test("edits of different fields are both saved after the retry", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  row.draft.summary = "Mine S";
  await server.send({ summary: "Base S", description: "Theirs D", lock_version: 1 });

  assert.equal((await saveRow(row, server.send)).outcome, "merged");
  assert.equal(server.item.summary, "Base S");
  assert.equal((await saveRow(row, server.send)).outcome, "saved");

  assert.equal(server.item.summary, "Mine S");
  assert.equal(server.item.description, "Theirs D");
  assert.equal(isDirty(row), false);
});

test("the same field changed on both sides blocks saving until the admin chooses", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  row.draft.summary = "Mine S";
  await server.send({ summary: "Theirs S", description: "Base D", lock_version: 1 });

  assert.equal((await saveRow(row, server.send)).outcome, "conflict");
  assert.equal(row.draft.summary, "Mine S");
  assert.deepEqual(row.conflicts, { summary: "Theirs S" });

  // Pressing save again is not a choice.
  assert.equal((await saveRow(row, server.send)).outcome, "conflict");
  assert.equal(server.item.summary, "Theirs S");

  resolveConflict(row, "summary", "mine");
  assert.equal((await saveRow(row, server.send)).outcome, "saved");
  assert.equal(server.item.summary, "Mine S");
});

test("each conflicting field has its own choice", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  Object.assign(row.draft, { summary: "Mine S", description: "Mine D" });
  await server.send({ summary: "Theirs S", description: "Theirs D", lock_version: 1 });
  await saveRow(row, server.send);

  resolveConflict(row, "summary", "server");
  assert.deepEqual(openConflicts(row), ["description"]);
  assert.equal((await saveRow(row, server.send)).outcome, "conflict");

  resolveConflict(row, "description", "mine");
  assert.equal((await saveRow(row, server.send)).outcome, "saved");
  assert.equal(server.item.summary, "Theirs S");
  assert.equal(server.item.description, "Mine D");
});

test("the save after a choice is conditional: a newer edit asks again", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  row.draft.summary = "Mine S";
  await server.send({ summary: "Theirs S", description: "Base D", lock_version: 1 });
  await saveRow(row, server.send);
  resolveConflict(row, "summary", "mine");
  await server.send({ summary: "Newest S", description: "Base D", lock_version: 2 });

  assert.equal((await saveRow(row, server.send)).outcome, "conflict");
  assert.deepEqual(row.conflicts, { summary: "Newest S" });
  assert.equal(row.draft.summary, "Mine S");
  assert.equal(server.item.summary, "Newest S");
});

test("an open conflict survives a reload with the same server version", () => {
  const row = createRow(item());
  row.draft.summary = "Mine S";
  const theirs = item({ summary: "Theirs S", lock_version: 2 });

  reconcile(row, theirs);
  reconcile(row, { ...theirs });

  assert.deepEqual(openConflicts(row), ["summary"]);
  assert.equal(row.draft.summary, "Mine S");
});

// Commits the save, then loses the answer.
const losingAnswer = (server, error) => async (payload) => {
  await server.send(payload);
  throw error;
};

for (const [name, error] of [
  ["no answer", new Error("Network Error")],
  ["a proxy error", httpError(504, "<html>")],
]) {
  test(`${name} after a commit: the old text put back is guarded and can be saved`, async () => {
    const server = fakeServer(item());
    const rows = [createRow(server.item)];
    const [row] = rows;
    row.draft.summary = "Sent S";
    assert.equal((await saveRow(row, losingAnswer(server, error))).outcome, "unknown");

    row.draft.summary = "Base S";
    // The draft equals the last known version, but the site already shows the sent text.
    assert.equal(isDirty(row), false);
    assert.equal(isUnsettled(row), true);

    reconcileRows(rows, [server.item]);

    // Confirmed: the text put back on purpose is not replaced and is not a conflict with one's own save.
    assert.equal(row.draft.summary, "Base S");
    assert.deepEqual(row.pending, []);
    assert.deepEqual(openConflicts(row), []);
    assert.equal(isDirty(row), true);
    assert.equal((await saveRow(row, server.send)).outcome, "saved");
    assert.equal(server.item.summary, "Base S");
    assert.equal(isUnsettled(row), false);
  });
}

test("saving the old text again without a reload also finds the lost save", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  row.draft.summary = "Sent S";
  await saveRow(row, losingAnswer(server, new Error("Network Error")));
  row.draft.summary = "Base S";

  assert.equal((await saveRow(row, server.send)).outcome, "recovered");
  assert.equal(server.item.summary, "Sent S");
  assert.equal((await saveRow(row, server.send)).outcome, "saved");
  assert.equal(server.item.summary, "Base S");
});

test("cancel and a failed check do not settle an unknown save", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  row.draft.summary = "Sent S";
  await saveRow(row, losingAnswer(server, new Error("Network Error")));

  resetRow(row);
  assert.equal(isUnsettled(row), true);
  await saveRow(row, rejecting(httpError(403, {})));
  assert.equal(isUnsettled(row), true);
  assert.deepEqual(
    reconcileRows([row], []).map((kept) => kept.item.id),
    ["hifu"]
  );
});

test("an equal-version check cannot settle a timed-out request that commits later", async () => {
  const server = fakeServer(item());
  const rows = [createRow(server.item)];
  const [row] = rows;
  let delayed;
  row.draft.summary = "Sent S";
  assert.equal(
    (
      await saveRow(row, async (payload) => {
        delayed = payload;
        throw new Error("Timeout before commit");
      })
    ).outcome,
    "unknown"
  );

  row.draft.summary = "Base S";
  assert.equal(isDirty(row), false);
  assert.equal(isUnsettled(row), true);
  reconcileRows(rows, [server.item]);
  assert.equal(row.item.lock_version, 1);
  assert.equal(row.pending.length, 1);
  assert.equal(isUnsettled(row), true);

  await server.send(delayed);
  assert.equal(server.item.summary, "Sent S");
  assert.equal(isUnsettled(row), true);
  reconcileRows(rows, [server.item]);
  assert.equal(row.draft.summary, "Base S");
  assert.equal(row.pending.length, 0);
  assert.deepEqual(openConflicts(row), []);
  assert.equal(isUnsettled(row), true);
  assert.equal((await saveRow(row, server.send)).outcome, "saved");
  assert.equal(server.item.summary, "Base S");
  assert.equal(isUnsettled(row), false);
});

test("re-saving the current text can settle an unknown write even before it commits", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  let delayed;
  row.draft.summary = "Sent S";
  await saveRow(row, async (payload) => {
    delayed = payload;
    throw new Error("Timeout before commit");
  });
  resetRow(row);
  reconcile(row, server.item);
  assert.equal(isUnsettled(row), true);

  // The explicit retry writes even unchanged text and advances the lock version.
  assert.equal((await saveRow(row, server.send)).outcome, "saved");
  assert.equal(server.item.lock_version, 2);
  assert.equal(isUnsettled(row), false);
  await assert.rejects(server.send(delayed), (error) => error.response.status === 409);
  assert.equal(server.item.summary, "Base S");
});

test("a same-version check followed by a concurrent write still requires a choice", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  row.draft.summary = "Sent S";
  await saveRow(row, rejecting(new Error("Timeout before commit")));
  resetRow(row);
  reconcile(row, server.item);
  await server.send({ summary: "Theirs S", description: "Base D", lock_version: 1 });
  assert.equal((await saveRow(row, server.send)).outcome, "conflict");
  assert.deepEqual(openConflicts(row), ["summary"]);
  assert.equal(row.draft.summary, "Base S");
  assert.equal(server.item.summary, "Theirs S");
});

test("somebody else's edit after a lost save conflicts with the old text put back", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  row.draft.summary = "Sent S";
  await saveRow(row, losingAnswer(server, new Error("Network Error")));
  row.draft.summary = "Base S";
  await server.send({ summary: "Theirs S", description: "Theirs D", lock_version: 2 });

  reconcile(row, server.item);

  assert.deepEqual(openConflicts(row), ["summary"]);
  assert.deepEqual(row.draft, { summary: "Base S", description: "Theirs D" });
});

test("after two lost answers either sent text is recognized as one's own", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  row.draft.summary = "First S";
  await saveRow(row, losingAnswer(server, new Error("Network Error")));
  row.draft.summary = "Second S";
  await saveRow(row, rejecting(new Error("Network Error")));
  row.draft.summary = "Third S";

  reconcile(row, server.item);

  assert.deepEqual(openConflicts(row), []);
  assert.equal(row.draft.summary, "Third S");
  assert.equal(isDirty(row), true);
});

for (const [name, error, outcome] of [
  ["503", httpError(503, { code: "site_service_contents_unavailable", message: "x" }), "failed"],
  ["403", httpError(403, {}), "failed"],
  ["no answer", new Error("Network Error"), "unknown"],
]) {
  test(`${name} keeps this draft and the others, and the retry saves`, async () => {
    const server = fakeServer(item());
    const rows = [createRow(server.item), createRow(item({ id: "peeling" }))];
    rows[0].draft.summary = "Mine S";
    rows[1].draft.description = "Other D";

    assert.equal((await saveRow(rows[0], rejecting(error))).outcome, outcome);
    // A definite refusal is not an unknown save.
    assert.equal(rows[0].pending.length, outcome === "unknown" ? 1 : 0);

    assert.equal(rows[0].draft.summary, "Mine S");
    assert.equal(rows[0].saving, false);
    // Still dirty, so the warning before leaving the page stays.
    assert.deepEqual(rows.map(isDirty), [true, true]);

    const reloaded = reconcileRows(rows, [server.item, item({ id: "peeling" })]);
    assert.deepEqual(reloaded.map(isDirty), [true, true]);
    assert.equal((await saveRow(reloaded[0], server.send)).outcome, "saved");
    assert.equal(server.item.summary, "Mine S");
    assert.equal(reloaded[1].draft.description, "Other D");
  });
}

test("a reload keeps a dirty row missing from the list and drops a clean one", () => {
  const rows = [createRow(item({ id: "a" })), createRow(item({ id: "b" }))];
  rows[0].draft.summary = "Mine S";

  const reloaded = reconcileRows(rows, [item({ id: "c" })]);

  assert.deepEqual(
    reloaded.map((row) => row.item.id),
    ["c", "a"]
  );
});

test("a save whose answer was lost is recognized on the retry", async () => {
  const server = fakeServer(item());
  const row = createRow(server.item);
  // The server trims the text, so it is not letter for letter what was typed.
  row.draft.summary = "Mine S ";
  await server.send({ summary: "Mine S", description: "Base D", lock_version: 1 });

  assert.equal((await saveRow(row, server.send)).outcome, "unchanged");
  assert.equal(row.draft.summary, "Mine S");
  assert.equal(isDirty(row), false);
});

test("an emptied field means the default text", () => {
  const same = createRow(item());
  same.draft.summary = "";
  reconcile(same, item({ summary: null, lock_version: 2 }));
  assert.deepEqual(openConflicts(same), []);
  assert.equal(same.draft.summary, "Default S");

  const different = createRow(item());
  different.draft.summary = "";
  reconcile(different, item({ summary: "Theirs S", lock_version: 2 }));
  assert.deepEqual(openConflicts(different), ["summary"]);
  assert.equal(different.draft.summary, "");
});

test("text typed while saving stays as a new edit", async () => {
  const row = createRow(item());
  row.draft.summary = "Sent S";

  const { outcome } = await saveRow(row, ({ summary, description }) => {
    row.draft.summary = "Typed later";

    return Promise.resolve(item({ summary, description, lock_version: 2 }));
  });

  assert.equal(outcome, "saved");
  assert.equal(row.draft.summary, "Typed later");
  assert.equal(isDirty(row), true);
  assert.equal(row.item.lock_version, 2);
});

test("422 shows field errors and keeps the draft", async () => {
  const row = createRow(item());
  row.draft.summary = "Mine S";

  const { outcome } = await saveRow(row, rejecting(httpError(422, { errors: { summary: ["Too long"] } })));

  assert.equal(outcome, "invalid");
  assert.deepEqual(row.errors, { summary: "Too long" });
  assert.equal(row.draft.summary, "Mine S");
});

test("cancel returns to the server texts and closes conflicts", () => {
  const row = createRow(item());
  row.draft.summary = "Mine S";
  reconcile(row, item({ summary: "Theirs S", lock_version: 2 }));

  resetRow(row);

  assert.equal(row.draft.summary, "Theirs S");
  assert.deepEqual(openConflicts(row), []);
  assert.equal(isDirty(row), false);
});
