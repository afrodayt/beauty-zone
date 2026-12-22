// Run: node --test tests/js/staleGuard.test.mjs
import assert from "node:assert/strict";
import test from "node:test";
import { createStaleGuard } from "../../resources/js/admin/services/staleGuard.js";

function setUp(key) {
  const page = { key };
  const guard = createStaleGuard(() => page.key);

  return {
    guard,
    goTo(next) {
      page.key = next;
      guard.next();
    },
    page,
  };
}

test("an answer for the open draft is accepted", () => {
  const { guard } = setUp("A");
  const isCurrent = guard.capture();

  assert.equal(isCurrent(), true);
  assert.equal(isCurrent(), true);
});

test("A -> B -> A: the held first answer does not overwrite the new draft with the same id", async () => {
  const { guard, goTo } = setUp("A");
  const form = { price: 0 };
  const load = async (answer) => {
    const isCurrent = guard.capture();
    const price = await answer;
    if (isCurrent()) {
      form.price = price;
    }
  };

  let releaseFirst;
  const first = load(new Promise((resolve) => (releaseFirst = resolve)));
  goTo("B");
  goTo("A");
  await load(Promise.resolve(120));
  form.price = 99; // typed by the administrator

  releaseFirst(120);
  await first;

  assert.equal(form.price, 99);
});

test("another id is stale even before the form has been replaced", () => {
  const { guard, page } = setUp("A");
  const isCurrent = guard.capture();
  page.key = "B";

  assert.equal(isCurrent(), false);
});

test("a page that was left is stale with the same id", () => {
  const { guard } = setUp("A");
  const isCurrent = guard.capture();
  guard.next();

  assert.equal(isCurrent(), false);
});
