import { test } from "node:test";
import assert from "node:assert/strict";
import {
  addDays,
  mondayOf,
  daysOfWeek,
  availabilityDates,
  availabilityRequests,
  unavailableSelection,
} from "../../resources/js/components/site/inquiryAvailability.js";

test("ISO week calculations are day-label based, including DST and year edge", () => {
  assert.equal(mondayOf("2026-12-31"), "2026-12-28");
  assert.equal(addDays("2026-12-28", 7), "2027-01-04");
  assert.deepEqual(daysOfWeek("2026-12-28"), [
    "2026-12-28",
    "2026-12-29",
    "2026-12-30",
    "2026-12-31",
    "2027-01-01",
    "2027-01-02",
    "2027-01-03",
  ]);
  assert.equal(mondayOf("2027-03-28"), "2027-03-22");
  assert.equal(addDays("2027-10-30", 2), "2027-11-01");
  assert.equal(mondayOf("2026-02-31"), "");
});

test("only server-returned dates in the requested week and date bounds may be green", () => {
  const week = "2026-12-28";
  assert.deepEqual(
    availabilityDates(
      { week, dates: ["2027-01-04", "2026-12-28", "2027-01-03", "2026-12-31", "2026-12-31", null] },
      week,
      "2026-12-29",
      "2027-01-02"
    ),
    ["2026-12-31"]
  );
  assert.throws(() => availabilityDates({ week: "2027-01-04", dates: [] }, week, "2026-12-29", "2027-01-02"));
});

test("A B A delayed responses cannot update newer calendar state", () => {
  const requests = availabilityRequests();
  const a = requests.begin();
  const b = requests.begin();
  const aAgain = requests.begin();
  assert.equal(a(), false);
  assert.equal(b(), false);
  assert.equal(aAgain(), true);
  requests.cancel();
  assert.equal(aAgain(), false);
});

test("date invalidation rechecks only its week, preserves unknown same-key retry", () => {
  const selection = { selected: "2026-12-31", week: "2026-12-28", dates: [], retryDate: "" };
  assert.equal(unavailableSelection(selection), true);
  assert.equal(unavailableSelection({ ...selection, dates: [selection.selected] }), false);
  assert.equal(unavailableSelection({ ...selection, week: "2027-01-04" }), false);
  assert.equal(unavailableSelection({ ...selection, retryDate: selection.selected }), false);
});
