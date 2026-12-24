// Run: node --test tests/js/shopAdmin.test.mjs
import assert from "node:assert/strict";
import { test } from "node:test";
import { formValues, rebase, reconcile } from "../../resources/js/admin/services/productDraft.js";
import {
  StockNotStoredError,
  createStockAttempts,
  newKey,
  stockOutcome,
} from "../../resources/js/admin/services/stockAttempts.js";

function fakeStorage() {
  const data = new Map();
  return {
    getItem: (name) => data.get(name) ?? null,
    setItem: (name, value) => data.set(name, value),
    removeItem: (name) => data.delete(name),
  };
}

// The rules of App\Services\Shop\ProductStock for one product.
function fakeServer() {
  const product = { id: 7, stock_quantity: 5, held_quantity: 0, lock_version: 1 };
  const applied = new Map();
  const refuse = (code) => ({ status: 409, data: { code, item: { ...product } } });
  return {
    product,
    post(body) {
      const row = applied.get(body.idempotency_key);
      if (row) {
        return row.operation === body.operation && row.quantity === body.quantity
          ? { status: 200, data: { data: { ...product }, adjustment: { replayed: true } } }
          : refuse("key_used");
      }
      if (body.lock_version !== product.lock_version) {
        return refuse("stale");
      }
      const after = product.stock_quantity + (body.operation === "sale" ? -body.quantity : body.quantity);
      if (after < product.held_quantity) {
        return refuse("below_held");
      }
      Object.assign(product, { stock_quantity: after, lock_version: product.lock_version + 1 });
      applied.set(body.idempotency_key, body);
      return { status: 200, data: { data: { ...product }, adjustment: { replayed: false } } };
    },
  };
}

const sale = (product, quantity = 1) => ({ operation: "sale", quantity, lock_version: product.lock_version });

test("5 -> 4 with a lost answer, page reloaded and list refreshed: the repeat leaves 4", () => {
  const storage = fakeStorage();
  const server = fakeServer();
  const firstPage = createStockAttempts(storage, newKey);

  const lost = firstPage.begin(7, sale(server.product));
  server.post(lost);
  firstPage.settle(7, stockOutcome(undefined), lost.idempotency_key);
  assert.equal(server.product.stock_quantity, 4);

  // A new page knows the current version, but must first resolve the unknown change.
  const secondPage = createStockAttempts(storage, newKey);
  assert.deepEqual(secondPage.unknown(7), lost);
  assert.equal(secondPage.begin(7, sale(server.product)), null);
  const answer = server.post(secondPage.begin(7, sale(server.product), lost.idempotency_key));
  secondPage.settle(7, stockOutcome(answer), lost.idempotency_key);

  assert.equal(answer.data.adjustment.replayed, true);
  assert.equal(server.product.stock_quantity, 4);
  assert.equal(secondPage.unknown(7), null);

  // The next real sale is a new change.
  server.post(secondPage.begin(7, sale(server.product)));
  assert.equal(server.product.stock_quantity, 3);
});

test("a request that never arrived is applied once when its result is checked", () => {
  const server = fakeServer();
  const attempts = createStockAttempts(fakeStorage(), newKey);
  const { idempotency_key: key } = attempts.begin(7, sale(server.product));
  attempts.settle(7, "unknown", key);

  const body = attempts.begin(7, sale(server.product, 3), key);
  assert.equal(body.quantity, 1);
  server.post(body);
  server.post(body);
  assert.equal(server.product.stock_quantity, 4);
});

test("after a clear stale answer the late original cannot be applied any more", () => {
  const server = fakeServer();
  const attempts = createStockAttempts(fakeStorage(), newKey);
  const original = attempts.begin(7, sale(server.product));
  server.post({ ...sale(server.product, 2), idempotency_key: newKey() });

  const repeat = attempts.begin(7, sale(server.product), original.idempotency_key);
  assert.equal(stockOutcome(server.post(repeat)), "rejected");
  attempts.settle(7, "rejected", original.idempotency_key);
  assert.equal(attempts.unknown(7), null);
  assert.equal(server.post(original).data.code, "stale");
  assert.equal(server.product.stock_quantity, 3);
});

test("a corrected draft keeps the key of a refused one, so both can never be applied", () => {
  const server = fakeServer();
  server.product.held_quantity = 5;
  const attempts = createStockAttempts(fakeStorage(), newKey);
  const original = attempts.begin(7, sale(server.product, 2));
  attempts.settle(7, stockOutcome(server.post(original)), original.idempotency_key);
  assert.equal(attempts.unknown(7), null);

  server.product.held_quantity = 0;
  const corrected = attempts.begin(7, sale(server.product, 1));
  server.post(original);
  const answer = server.post(corrected);
  assert.equal(answer.data.code, "key_used");
  assert.equal(stockOutcome(answer), "rejected");
  assert.equal(server.product.stock_quantity, 3);
});

test("two tabs: a change finished in one is not sent again from the other as a new one", () => {
  const storage = fakeStorage();
  const server = fakeServer();
  const tabA = createStockAttempts(storage, newKey);
  const tabB = createStockAttempts(storage, newKey);
  const { idempotency_key: key } = tabA.begin(7, sale(server.product));
  tabA.settle(7, "unknown", key);

  // Both tabs show the unknown change; B finds out the result first.
  const answer = server.post(tabB.begin(7, sale(server.product), key));
  tabB.settle(7, stockOutcome(answer), key);
  assert.equal(server.product.stock_quantity, 4);

  // A even knows the current version by now, but must not send anything.
  assert.equal(tabA.begin(7, sale(server.product), key), null);

  // A late answer to the old request does not finish the next change.
  const next = tabB.begin(7, sale(server.product));
  tabA.settle(7, "done", key);
  assert.deepEqual(tabB.unknown(7), next);
});

test("only a clear answer of the endpoint ends the unknown state", () => {
  for (const response of [
    undefined,
    { status: 500, data: {} },
    { status: 502, data: "<html>" },
    { status: 419, data: { message: "CSRF token mismatch." } },
    { status: 403, data: {} },
    { status: 200, data: "<html>" },
  ]) {
    assert.equal(stockOutcome(response), "unknown");
  }
  assert.equal(stockOutcome({ status: 422, data: { errors: { quantity: ["x"] } } }), "refused");
});

const fail = () => {
  throw new Error("storage");
};

test("no request is given out unless its key is stored and read back", () => {
  const unusable = {
    blocked: { getItem: fail, setItem: fail, removeItem: fail },
    full: { ...fakeStorage(), setItem: fail },
    "silently ignoring writes": { ...fakeStorage(), setItem: () => {} },
    "changing the text": (() => {
      const storage = fakeStorage();
      return { ...storage, setItem: (name, value) => storage.setItem(name, value.slice(0, -1)) };
    })(),
  };

  for (const [name, storage] of Object.entries(unusable)) {
    const attempts = createStockAttempts(storage, newKey);
    assert.throws(() => attempts.begin(7, sale({ lock_version: 1 })), StockNotStoredError, name);
    // Asking again on the same page does not get through either.
    assert.throws(() => attempts.begin(7, sale({ lock_version: 1 })), StockNotStoredError, name);
  }
});

test("a change that could not be stored leaves nothing behind and works once there is space", () => {
  const storage = fakeStorage();
  let full = true;
  const attempts = createStockAttempts(
    { ...storage, setItem: (name, value) => (full ? fail() : storage.setItem(name, value)) },
    newKey
  );
  assert.throws(() => attempts.begin(7, sale({ lock_version: 1 })), StockNotStoredError);
  assert.equal(attempts.unknown(7), null);

  full = false;
  const body = attempts.begin(7, sale({ lock_version: 1 }));
  assert.deepEqual(createStockAttempts(storage, newKey).unknown(7), body);
});

test("an unreadable or damaged entry is not taken for 'no unknown change'", () => {
  const storage = fakeStorage();
  const { idempotency_key: key } = createStockAttempts(storage, newKey).begin(7, sale({ lock_version: 1 }));

  const blocked = createStockAttempts({ ...storage, getItem: fail }, newKey);
  assert.throws(() => blocked.unknown(7), StockNotStoredError);
  assert.throws(() => blocked.begin(7, sale({ lock_version: 1 }), key), StockNotStoredError);

  for (const text of ["{", "{}", "null"]) {
    const damaged = createStockAttempts({ ...storage, getItem: () => text }, newKey);
    assert.throws(() => damaged.begin(7, sale({ lock_version: 1 })), StockNotStoredError);
  }
});

test("a storage failing after the answer keeps the change unknown; checking it again does not count twice", () => {
  const storage = fakeStorage();
  const server = fakeServer();
  const attempts = createStockAttempts({ ...storage, removeItem: fail }, newKey);
  const body = attempts.begin(7, sale(server.product));
  attempts.settle(7, stockOutcome(server.post(body)), body.idempotency_key);

  assert.deepEqual(attempts.unknown(7), body);
  server.post(attempts.begin(7, sale(server.product), body.idempotency_key));
  assert.equal(server.product.stock_quantity, 4);
});

const base = { title: "Krém", description: "Starý popis", price: "50,00", is_published: true };

test("fields changed by someone else are taken over, own changes stay", () => {
  const result = reconcile(base, { ...base, description: "Nový popis" }, { ...base, price: "55" });

  assert.deepEqual(result.values, { ...base, description: "Nový popis", price: "55" });
  assert.deepEqual([result.updated, result.conflicts, result.saved], [["description"], [], false]);
});

test("a field changed on both sides is a conflict and is not decided silently", () => {
  const result = reconcile(base, { ...base, description: "Ich popis" }, { ...base, description: "Môj popis" });

  assert.deepEqual(result.conflicts, ["description"]);
  assert.equal(result.values.description, "Môj popis");
});

const product = (values, lockVersion) => ({
  id: 7,
  title: "Krém",
  description: "Starý popis",
  price: "50.00",
  is_published: true,
  lock_version: lockVersion,
  ...values,
});

test("photo failed after a save: the retry does not overwrite a change the answer already contained", () => {
  // Sent: a new price. The answer already contains a description someone else saved right after it.
  const sent = { ...base, price: "55" };
  const answer = product({ price: "55.00", description: "Ich popis" }, 3);
  const form = rebase(sent, answer, sent);

  // The form is not "saved", shows the other description and only then continues from version 3.
  assert.equal(form.saved, false);
  assert.deepEqual([form.updated, form.conflicts, form.lockVersion], [["description"], [], 3]);
  assert.equal(form.values.description, "Ich popis");
  assert.equal(form.values.price, "55");
});

test("photo failed after a save, then someone else saved: the retry is refused and takes the change over", () => {
  const sent = { ...base, price: "55" };
  const form = rebase(sent, product({ price: "55.00" }, 2), sent);
  assert.deepEqual([form.saved, form.lockVersion], [true, 2]);

  // The retry sends version 2, the server answers 409 with version 3.
  const retry = rebase(form.base, product({ price: "55.00", description: "Ich popis" }, 3), form.values);
  assert.equal(retry.saved, false);
  assert.equal(retry.values.description, "Ich popis");
  assert.deepEqual(retry.updated, ["description"]);
});

test("a field sent, then changed by someone else and in the form again, has to be decided", () => {
  const sent = { ...base, description: "Môj popis" };
  const form = rebase(sent, product({ description: "Ich popis" }, 3), { ...sent, description: "Môj popis 2" });

  assert.deepEqual(form.conflicts, [{ field: "description", current: "Ich popis" }]);
  assert.equal(form.values.description, "Môj popis 2");
});

test("a field sent and then overwritten by someone else is shown as theirs, not sent again", () => {
  const sent = { ...base, description: "Môj popis" };
  const form = rebase(sent, product({ description: "Ich popis" }, 3), sent);

  assert.deepEqual([form.saved, form.updated], [false, ["description"]]);
  assert.equal(form.values.description, "Ich popis");
});

test("a repeat after a lost answer is recognised as already saved", () => {
  const draft = { ...base, title: " Sérum ", price: "1 200,5", description: "a\nb" };
  const current = formValues({ title: "Sérum", description: "a\r\nb", price: "1200.50", is_published: true });

  const result = reconcile(base, current, draft);
  assert.deepEqual([result.saved, result.updated, result.conflicts], [true, [], []]);
});
