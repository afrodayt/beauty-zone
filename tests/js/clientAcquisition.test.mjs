import { test } from "node:test";
import assert from "node:assert/strict";
import {
  acquisitionDraft,
  acquisitionLabel,
  cohorts,
  acquisitionSources,
  clientListFilters,
} from "../../resources/js/admin/utils/clientAcquisition.js";

test("master never transmits optional business classifications", () => {
  assert.deepEqual(acquisitionDraft(false, { cohort: "new_salon", acquisition_source: "website" }), {});
  assert.deepEqual(acquisitionDraft(true), { cohort: null, acquisition_source: null });
  assert.deepEqual(acquisitionDraft(true, { cohort: "legacy_partner", acquisition_source: "referral" }), {
    cohort: "legacy_partner",
    acquisition_source: "referral",
  });
});
test("unknown label never implies an acquisition channel or cohort", () => {
  assert.equal(acquisitionLabel(cohorts, null), "Не определено");
  assert.equal(acquisitionLabel(acquisitionSources, undefined), "Не определено");
  assert.equal(acquisitionLabel(acquisitionSources, "website"), "Сайт");
});
test("MASTER list GET never receives archive or classification filters, even if stale or selected", () => {
  const filters = {
    search: "Synthetic",
    status: "ACTIVE",
    archive: "1",
    cohort: "new_salon",
    acquisition_source: "website",
  };
  assert.deepEqual(clientListFilters(false, filters, 2), { search: "Synthetic", status: "ACTIVE", page: 2 });
  assert.deepEqual(clientListFilters(true, filters, 3), { ...filters, page: 3 });
});
