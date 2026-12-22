// Run: node --test tests/js/inquiries.test.mjs
import assert from "node:assert/strict";
import test from "node:test";
import { formatInquiryDate, INQUIRY_STATUSES, inquiryStatus } from "../../resources/js/admin/services/inquiries.js";

test("every inquiry status has its Russian label", () => {
  assert.deepEqual(
    INQUIRY_STATUSES.map(({ value, label }) => [value, label]),
    [
      ["NEW", "Новая"],
      ["CONTACTED", "Связались"],
      ["BOOKED", "Записана"],
      ["CLOSED", "Закрыта"],
    ]
  );
  assert.equal(inquiryStatus("BOOKED").label, "Записана");
  assert.equal(inquiryStatus("OTHER").label, "OTHER");
});

test("the preferred date is shown without a time zone shift", () => {
  assert.equal(formatInquiryDate("2027-01-05"), "05.01.2027");
  assert.equal(formatInquiryDate(null), "—");
});
