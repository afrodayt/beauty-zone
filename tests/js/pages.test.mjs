import assert from "node:assert/strict";
import { test } from "node:test";
import { loadAllPages } from "../../resources/js/admin/services/pages.js";

test("the row after the first hundred can be chosen, a shifted row comes once", async () => {
  const all = Array.from({ length: 201 }, (_, id) => ({ id }));
  const get = async (url, { page, per_page, active }) => {
    assert.deepEqual([url, per_page, active], ["/x", 100, 1]);
    const from = (page - 1) * 100 - (page > 1 ? 1 : 0);
    return { data: all.slice(from, from + 100 + (page === 3 ? 2 : 0)), meta: { last_page: 3 } };
  };
  assert.deepEqual(await loadAllPages(get, "/x", { active: 1 }), all);
});
