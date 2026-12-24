import assert from "node:assert/strict";
import test from "node:test";
import { centsToInput, createOutcome, promoCents, toCents } from "../../resources/js/admin/services/promotions.js";

test("prices are read like on the server and written without floating point", () => {
  for (const [text, cents] of [["39", 3900], [" 39,9 ", 3990], ["39.05", 3905], ["1 200,50", 120050], ["999 999,99", 99999999]]) {
    assert.equal(toCents(text), cents, text);
  }
  for (const text of ["", "-1", "1,999", "abc", "1e3", null]) {
    assert.equal(toCents(text), null, String(text));
  }
  assert.equal(centsToInput(3905), "39,05");
  assert.equal(centsToInput(1), "0,01");
});

test("a percent drops the part of a cent, so the discount is never smaller than entered", () => {
  assert.equal(promoCents("percent", "20", 4500), 3600);
  assert.equal(promoCents("percent", "15", 1001), 850); // 850.85
  assert.equal(promoCents("percent", "33", 9999), 6699); // 6699.33
  assert.equal(promoCents("percent", "99", 99999999), 999999);
  for (let regular = 1; regular <= 3000; regular++) {
    for (const percent of [1, 7, 15, 50, 99]) {
      const promo = promoCents("percent", String(percent), regular);
      if (promo !== null) {
        assert.ok(Number.isInteger(promo) && promo > 0 && promo < regular);
        assert.ok((regular - promo) * 100 >= percent * regular);
      }
    }
  }
});

test("a discount never gives a zero, negative or unchanged price", () => {
  assert.equal(promoCents("percent", "50", 1), null);
  assert.equal(promoCents("percent", "99", 50), null);
  for (const text of ["0", "100", "150", "-5", "12,5", ""]) {
    assert.equal(promoCents("percent", text, 4500), null, text);
  }
  assert.equal(promoCents("amount", "5,50", 4500), 3950);
  assert.equal(promoCents("amount", "45", 4500), null);
  assert.equal(promoCents("amount", "46", 4500), null);
  assert.equal(promoCents("amount", "0", 4500), null);
  assert.equal(promoCents("price", "45", 4500), null);
  assert.equal(promoCents("price", "44,99", 4500), 4499);
  assert.equal(promoCents("percent", "20", 0), null);
});

test("only a clear refusal releases the key of a create request", () => {
  assert.equal(createOutcome(undefined, false), "unknown");
  assert.equal(createOutcome({ status: 500 }, false), "unknown");
  assert.equal(createOutcome({ status: 422, data: {} }, true), "refused");
  assert.equal(createOutcome({ status: 409, data: { code: "regular_price_changed" } }, true), "refused");
  assert.equal(createOutcome({ status: 419 }, false), "refused");
  assert.equal(createOutcome({ status: 419 }, true), "unknown");
  assert.equal(createOutcome({ status: 503, data: { code: "site_promotions_unavailable" } }, false), "refused");
  assert.equal(createOutcome({ status: 503, data: { code: "site_promotions_unavailable" } }, true), "unknown");
});
