// Run: node --test tests/js/inquiries.test.mjs
import assert from "node:assert/strict";
import test from "node:test";
import { formatInquiryDate, INQUIRY_STATUSES, inquiryPrice, inquiryStatus } from "../../resources/js/admin/services/inquiries.js";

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

test("the confirmed price is shown as the starting price the client saw", () => {
  assert.equal(inquiryPrice({ price_label: "Tvár", price_formatted: "96,40\u00A0€" }), "Tvár — od\u00A096,40\u00A0€");
  assert.equal(inquiryPrice({ price_label: null, price_formatted: null }), "");
  assert.equal(
    inquiryPrice({ price_label: "Tvár", price_formatted: "96,40\u00A0€", regular_price_formatted: "120,50\u00A0€" }),
    "Tvár — Акция: от\u00A096,40\u00A0€, обычная от\u00A0120,50\u00A0€"
  );
});

test("the preferred date is shown without a time zone shift", () => {
  assert.equal(formatInquiryDate("2027-01-05"), "05.01.2027");
  assert.equal(formatInquiryDate(null), "—");
});
