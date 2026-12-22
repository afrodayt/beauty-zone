// Run: node --test tests/js/salonTime.test.mjs (repeat with another TZ, e.g. TZ=America/New_York).
import assert from "node:assert/strict";
import test from "node:test";
import { formatSalonDateTime, salonInputToUtcIso, toSalonInput } from "../../resources/js/admin/services/salonTime.js";

test("winter and summer offsets", () => {
  assert.equal(salonInputToUtcIso("2027-01-15T10:00"), "2027-01-15T09:00:00.000Z");
  assert.equal(salonInputToUtcIso("2027-07-15T10:00"), "2027-07-15T08:00:00.000Z");
  assert.equal(toSalonInput("2027-01-15T09:00:00+00:00"), "2027-01-15T10:00");
  assert.equal(toSalonInput("2027-07-15T08:00:00+00:00"), "2027-07-15T10:00");
});

test("just after local midnight belongs to the new local day", () => {
  assert.equal(salonInputToUtcIso("2027-07-15T00:30"), "2027-07-14T22:30:00.000Z");
  assert.equal(toSalonInput("2027-07-14T22:30:00Z"), "2027-07-15T00:30");
});

test("the hour skipped in spring is rejected", () => {
  assert.equal(salonInputToUtcIso("2027-03-28T02:30"), null);
  assert.equal(salonInputToUtcIso("2027-03-28T01:59"), "2027-03-28T00:59:00.000Z");
  assert.equal(salonInputToUtcIso("2027-03-28T03:00"), "2027-03-28T01:00:00.000Z");
});

test("the hour repeated in autumn means its first occurrence", () => {
  assert.equal(salonInputToUtcIso("2027-10-31T02:30"), "2027-10-31T00:30:00.000Z");
  assert.equal(toSalonInput("2027-10-31T01:30:00Z"), "2027-10-31T02:30");
  assert.equal(salonInputToUtcIso("2027-10-31T03:00"), "2027-10-31T02:00:00.000Z");
});

test("empty and invalid input", () => {
  assert.equal(salonInputToUtcIso(""), null);
  assert.equal(salonInputToUtcIso("nonsense"), null);
  assert.equal(toSalonInput(""), "");
  assert.equal(formatSalonDateTime(null), "-");
});

test("display uses the salon zone", () => {
  assert.match(formatSalonDateTime("2027-07-14T22:30:00Z"), /15\.07\.2027.*00:30/);
});
