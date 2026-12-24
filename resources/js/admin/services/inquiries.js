// Statuses of site inquiries (App\Enums\InquiryStatus).
export const INQUIRY_STATUSES = [
  { value: "NEW", label: "Новая", filterLabel: "Новые", badge: "text-bg-primary" },
  { value: "CONTACTED", label: "Связались", filterLabel: "Связались", badge: "text-bg-warning" },
  { value: "BOOKED", label: "Записана", filterLabel: "Записаны", badge: "text-bg-success" },
  { value: "CLOSED", label: "Закрыта", filterLabel: "Закрыты", badge: "text-bg-secondary" },
];

export function inquiryStatus(value) {
  return INQUIRY_STATUSES.find((status) => status.value === value) || { value, label: value, badge: "text-bg-light" };
}

// The confirmed snapshot of the Cenník item: every public price is a starting price, shown to the client as "od …".
export function inquiryPrice({ price_label: label, price_formatted: price }) {
  return [label, price && `od\u00A0${price}`].filter(Boolean).join(" — ");
}

// A calendar date without time ("YYYY-MM-DD"): shown as is, no time zone shift.
export function formatInquiryDate(value) {
  return value ? value.split("-").reverse().join(".") : "—";
}
