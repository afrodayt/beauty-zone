import { test } from "node:test";
import assert from "node:assert/strict";
import { acquisitionDraft, acquisitionLabel, cohorts, acquisitionSources } from "../../resources/js/admin/utils/clientAcquisition.js";

test("master never transmits optional business classifications", () => {
  assert.deepEqual(acquisitionDraft(false, {cohort:"new_salon", acquisition_source:"website"}), {});
  assert.deepEqual(acquisitionDraft(true), {cohort:null, acquisition_source:null});
  assert.deepEqual(acquisitionDraft(true,{cohort:"legacy_partner", acquisition_source:"referral"}), {cohort:"legacy_partner", acquisition_source:"referral"});
});
test("unknown label never implies an acquisition channel or cohort", () => {
  assert.equal(acquisitionLabel(cohorts, null), "Не определено");
  assert.equal(acquisitionLabel(acquisitionSources, undefined), "Не определено");
  assert.equal(acquisitionLabel(acquisitionSources, "website"), "Сайт");
});