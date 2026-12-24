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
// The regular price is there only if it was saved with the inquiry, i.e. the client confirmed a promotion price.
export function inquiryPrice({ price_label: label, price_formatted: price, regular_price_formatted: regular }) {
  const amount = regular ? `Акция: от\u00A0${price}, обычная от\u00A0${regular}` : price && `od\u00A0${price}`;

  return [label, amount].filter(Boolean).join(" — ");
}

// A calendar date without time ("YYYY-MM-DD"): shown as is, no time zone shift.
export function formatInquiryDate(value) {
  return value ? value.split("-").reverse().join(".") : "—";
}
