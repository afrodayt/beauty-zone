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

// Append-only log of the server.
export const OPERATIONS = {
  DEDUCTED: "Списание",
  RETURNED: "Возврат в пакет",
  CANCELED: "Пакет отменён",
  REOPENED: "Отмена снята",
  TERM_CHANGED: "Изменён срок",
};

const PAYMENT_METHODS = { CASH: "наличные", CARD: "карта", TRANSFER: "перевод" };

// An old package is never called paid or unpaid: its payment was not linked and cannot be told.
export function paymentText(item) {
  switch (item.payment_state) {
    case "PAID":
      return `Оплачен: ${PAYMENT_METHODS[item.payment?.payment_method] || "другой метод"}`;
    case "UNPAID":
      return "Не оплачен";
    case "FREE":
      return "Бесплатный";
    default:
      return "Старый пакет: оплата не привязана";
  }
}

// The server checks the same when a procedure is deducted. Only old packages may have no service.
export function packageFits(item, clientId, serviceId) {
  return (
    Number(item.client_id) === Number(clientId) &&
    (!item.service || !serviceId || Number(item.service.id) === Number(serviceId))
  );
}

// Procedures marked as used when the package was entered: no visit stands behind them.
export function usedWithoutVisit(item) {
  return Math.max(0, item.total_procedures - item.remaining_procedures - (item.deducted_by_visits || 0));
}

export function packageTerm(item) {
  if (!item.expires_at) {
    return "без срока";
  }
  const options = { timeZone: SALON_TIME_ZONE, dateStyle: "short", timeStyle: "short" };
  return `до ${new Date(item.expires_at).toLocaleString("ru-RU", options)}`;
}

// The server counts the same: purchase day + days, through the end of that salon day.
export function lastValidDay(purchasedOn, days) {
  const start = Date.parse(`${purchasedOn}T00:00:00Z`);
  if (Number.isNaN(start)) {
    return "—";
  }
  return new Date(start + days * 86400000).toISOString().slice(0, 10).split("-").reverse().join(".");
}
