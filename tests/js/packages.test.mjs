import assert from "node:assert/strict";
import test from "node:test";
import { lastValidDay, packageFits, packageState, packageTerm, paymentText, usedWithoutVisit } from "../../resources/js/admin/services/packages.js";

test("the label follows the current state, not the stored status", () => {
  assert.equal(packageState({ status: "ACTIVE", current_status: "EXPIRED", expires_soon: false }).label, "Срок истёк");
  assert.equal(packageState({ current_status: "ACTIVE", expires_soon: true }).label, "Скоро истекает");
});

test("a package fits its client and its service; without a service it fits any", () => {
  const laser = { client_id: 1, service: { id: 7 } };
  assert.equal(packageFits(laser, 1, 7), true);
  assert.equal(packageFits(laser, 1, 8), false);
  assert.equal(packageFits(laser, 2, 7), false);
  assert.equal(packageFits({ client_id: 1, service: null }, 1, 8), true);
});

test("procedures used before the package was entered are told apart from visits", () => {
  assert.equal(usedWithoutVisit({ total_procedures: 10, remaining_procedures: 6, deducted_by_visits: 1 }), 3);
  assert.equal(usedWithoutVisit({ total_procedures: 10, remaining_procedures: 9, deducted_by_visits: 1 }), 0);
});

test("the term is shown in the salon's time", () => {
  assert.equal(packageTerm({ expires_at: "2027-06-30T18:00:00Z" }), "до 30.06.2027, 20:00");
  assert.equal(packageTerm({ expires_at: null }), "без срока");
});

test("an unpaid or old package is never shown as paid", () => {
  assert.equal(paymentText({ payment_state: "UNPAID" }), "Не оплачен");
  assert.match(paymentText({ payment_state: "LEGACY" }), /не привязана/);
  assert.equal(paymentText({ payment_state: "PAID", payment: { payment_method: "CARD" } }), "Оплачен: карта");
});

test("the term counts from the purchase day, also over a clock change", () => {
  assert.equal(lastValidDay("2027-01-10", 90), "10.04.2027");
  assert.equal(lastValidDay("", 90), "—");
});
