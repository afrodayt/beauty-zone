import assert from "node:assert/strict";
import test from "node:test";
import { packageFits, packageState, packageTerm, usedWithoutVisit } from "../../resources/js/admin/services/packages.js";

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
  const redemptions = [{ procedures_deducted: 1 }];
  assert.equal(usedWithoutVisit({ total_procedures: 10, remaining_procedures: 6, redemptions }), 3);
  assert.equal(usedWithoutVisit({ total_procedures: 10, remaining_procedures: 9, redemptions }), 0);
});

test("the term is shown in the salon's time", () => {
  assert.equal(packageTerm({ expires_at: "2027-06-30T18:00:00Z" }), "до 30.06.2027, 20:00");
  assert.equal(packageTerm({ expires_at: null }), "без срока");
});
