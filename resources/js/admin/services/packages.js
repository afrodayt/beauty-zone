import { SALON_TIME_ZONE } from "./salonTime.js";

// State of a sold package as the server reports it (current_status, expires_soon).
export const PACKAGE_STATES = {
  ACTIVE: { label: "Действует", badge: "text-bg-success" },
  EXPIRES_SOON: { label: "Скоро истекает", badge: "text-bg-warning" },
  EXPIRED: { label: "Срок истёк", badge: "text-bg-danger" },
  EXHAUSTED: { label: "Израсходован", badge: "text-bg-secondary" },
  CANCELED: { label: "Отменён", badge: "text-bg-dark" },
};

export function packageState(item) {
  return PACKAGE_STATES[item.expires_soon ? "EXPIRES_SOON" : item.current_status] || PACKAGE_STATES.ACTIVE;
}

// The server checks the same when a procedure is deducted. A package without a service pays for any of them.
export function packageFits(item, clientId, serviceId) {
  return (
    Number(item.client_id) === Number(clientId) &&
    (!item.service || !serviceId || Number(item.service.id) === Number(serviceId))
  );
}

// Procedures marked as used when the package was entered: no visit stands behind them.
export function usedWithoutVisit(item) {
  const deducted = (item.redemptions || []).reduce((sum, entry) => sum + entry.procedures_deducted, 0);
  return Math.max(0, item.total_procedures - item.remaining_procedures - deducted);
}

export function packageTerm(item) {
  if (!item.expires_at) {
    return "без срока";
  }
  const options = { timeZone: SALON_TIME_ZONE, dateStyle: "short", timeStyle: "short" };
  return `до ${new Date(item.expires_at).toLocaleString("ru-RU", options)}`;
}
