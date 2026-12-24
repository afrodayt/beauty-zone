const DAY_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const DAY_MS = 86400000;

// Treat the server's salon-local day as a calendar label, never a browser-local instant.
function parseDay(value) {
  if (typeof value !== "string" || !DAY_PATTERN.test(value)) {
    return null;
  }
  const date = new Date(`${value}T00:00:00Z`);
  return Number.isNaN(date.getTime()) || date.toISOString().slice(0, 10) !== value ? null : date;
}

export function addDays(day, amount) {
  const date = parseDay(day);
  return date ? new Date(date.getTime() + amount * DAY_MS).toISOString().slice(0, 10) : "";
}

export function mondayOf(day) {
  const date = parseDay(day);
  return date ? addDays(day, -((date.getUTCDay() + 6) % 7)) : "";
}

export function daysOfWeek(monday) {
  return mondayOf(monday) === monday && monday ? Array.from({ length: 7 }, (_, index) => addDays(monday, index)) : [];
}

// A server response must describe exactly the requested week. Discard invalid date values.
export function availabilityDates(payload, week, minimum, maximum) {
  if (payload?.week !== week || !Array.isArray(payload?.dates)) {
    throw new Error("Unexpected date availability response");
  }
  const days = new Set(daysOfWeek(week));
  return [...new Set(payload.dates)].filter((date) => days.has(date) && date >= minimum && date <= maximum).sort();
}

// The request generation, not merely service ID/week, handles A -> B -> A races.
export function availabilityRequests() {
  let generation = 0;
  return {
    begin() {
      const current = ++generation;
      return () => current === generation;
    },
    cancel() {
      generation++;
    },
  };
}

export function unavailableSelection({ selected, week, dates, retryDate }) {
  return !!selected && mondayOf(selected) === week && !dates.includes(selected) && retryDate !== selected;
}
