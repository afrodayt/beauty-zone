export const WEEKDAYS = ["Понедельник", "Вторник", "Среда", "Четверг", "Пятница", "Суббота", "Воскресенье"];

export function scheduleDraft(user) {
  return {
    restricted: user.weekly_schedule !== null,
    days: Array.from({ length: 7 }, (_, index) => {
      const shift = user.weekly_schedule?.[index];
      return { working: !!shift, start: shift?.start || "09:00", end: shift?.end || "18:00" };
    }),
    exceptions: (user.schedule_exceptions || []).map((row) => ({
      ...row,
      start: row.start || "09:00",
      end: row.end || "18:00",
    })),
    schedule_version: user.schedule_version,
  };
}

export function schedulePayload(form) {
  return {
    weekly_schedule: form.restricted
      ? form.days.map((row) => (row.working ? { start: row.start, end: row.end } : null))
      : null,
    exceptions: form.exceptions.map((row) =>
      row.type === "closed"
        ? { from: row.from, to: row.to, type: row.type }
        : { from: row.from, to: row.to, type: row.type, start: row.start, end: row.end }
    ),
    schedule_version: form.schedule_version,
  };
}
