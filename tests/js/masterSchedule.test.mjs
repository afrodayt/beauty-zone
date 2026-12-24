import { test } from "node:test";
import assert from "node:assert/strict";
import { scheduleDraft, schedulePayload } from "../../resources/js/admin/utils/masterSchedule.js";

test("unrestricted week/null is not the same as a fully closed configured week", () => {
  const draft = scheduleDraft({ weekly_schedule: null, schedule_exceptions: [], schedule_version: 3 });
  assert.equal(draft.days.length, 7);
  assert.equal(schedulePayload(draft).weekly_schedule, null);
  draft.restricted = true;
  assert.deepEqual(schedulePayload(draft).weekly_schedule, Array(7).fill(null));
  draft.days[0].working = true;
  assert.deepEqual(schedulePayload(draft).weekly_schedule[0], { start: "09:00", end: "18:00" });
});

test("schedule drafts do not mutate saved exceptions and preserve the original version", () => {
  const user = {
    weekly_schedule: null,
    schedule_exceptions: [{ type: "closed", from: "2027-01-01", to: "2027-01-01" }],
    schedule_version: 9,
  };
  const draft = scheduleDraft(user);
  draft.exceptions[0].to = "2027-01-03";
  assert.equal(user.schedule_exceptions[0].to, "2027-01-01");
  assert.deepEqual(schedulePayload(draft), {
    weekly_schedule: null,
    exceptions: [{ type: "closed", from: "2027-01-01", to: "2027-01-03" }],
    schedule_version: 9,
  });
});
