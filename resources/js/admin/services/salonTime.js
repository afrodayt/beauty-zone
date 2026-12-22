// Visits are entered and shown in the salon's time zone, whatever the browser's own zone is; the API gets UTC.
export const SALON_TIME_ZONE = "Europe/Bratislava";

const HOUR = 60 * 60 * 1000;

const wallClock = new Intl.DateTimeFormat("en-GB", {
  timeZone: SALON_TIME_ZONE,
  hourCycle: "h23",
  year: "numeric",
  month: "2-digit",
  day: "2-digit",
  hour: "2-digit",
  minute: "2-digit",
});

// UTC instant -> "YYYY-MM-DDTHH:mm" for <input type="datetime-local">.
export function toSalonInput(value) {
  if (!value) {
    return "";
  }

  const parts = Object.fromEntries(wallClock.formatToParts(new Date(value)).map((part) => [part.type, part.value]));

  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

// "YYYY-MM-DDTHH:mm" in the salon -> UTC ISO string. Null when there is no such time (the hour skipped in
// spring). In the hour repeated in autumn the first occurrence is taken.
export function salonInputToUtcIso(value) {
  const local = String(value || "").slice(0, 16);
  const asUtc = Date.parse(`${local}:00Z`);

  if (Number.isNaN(asUtc)) {
    return null;
  }

  // Bratislava is UTC+2 in summer and UTC+1 in winter; the earlier instant is tried first.
  const instant = [asUtc - 2 * HOUR, asUtc - HOUR].find((candidate) => toSalonInput(candidate) === local);

  return instant === undefined ? null : new Date(instant).toISOString();
}

export function salonToday() {
  return toSalonInput(new Date()).slice(0, 10);
}

export function formatSalonDateTime(value) {
  return value ? new Date(value).toLocaleString("ru-RU", { timeZone: SALON_TIME_ZONE }) : "-";
}
