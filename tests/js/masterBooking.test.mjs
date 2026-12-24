import { test } from "node:test";
import assert from "node:assert/strict";
import { eligibleMasters, bookingDraft, bookingPayload } from "../../resources/js/admin/utils/masterBooking.js";

test("service selectors show all-service and specifically qualified masters only", () => {
  const options = [
    { id: 1, all_services: true, service_ids: [] },
    { id: 2, all_services: false, service_ids: [8] },
    { id: 3, all_services: false, service_ids: [9] },
  ];
  assert.deepEqual(
    eligibleMasters(options, 8).map((x) => x.id),
    [1, 2]
  );
  assert.deepEqual(
    eligibleMasters(options, "9").map((x) => x.id),
    [1, 3]
  );
  assert.deepEqual(
    eligibleMasters(options, "").map((x) => x.id),
    [1, 2, 3]
  );
});

test("booking drafts retain original version, clear hidden specific list when all services selected", () => {
  const user = {
    id: 9,
    role: "ADMIN",
    is_bookable: true,
    all_services: false,
    service_ids: [1, 2],
    booking_version: 4,
  };
  const draft = bookingDraft(user);
  draft.service_ids.push(3);
  assert.deepEqual(user.service_ids, [1, 2]);
  assert.deepEqual(bookingPayload({ ...draft, all_services: true }), {
    is_bookable: true,
    all_services: true,
    service_ids: [],
    booking_version: 4,
  });
  assert.equal(bookingPayload(draft).booking_version, 4);
});
