export const cohorts = {
  legacy_partner: "Старый клиент партнёрши",
  new_salon: "Новый клиент салона",
};
export const acquisitionSources = {
  website: "Сайт",
  google_maps: "Google Maps",
  instagram: "Instagram",
  referral: "Рекомендация",
  phone: "Звонок",
  walk_in: "Пришёл самостоятельно",
  other: "Другое",
};
export function acquisitionLabel(options, value) {
  return options[value] || "Не определено";
}
export function acquisitionDraft(isAdmin, client = {}) {
  // MASTER requests must omit fields completely, including null values.
  return isAdmin ? { cohort: client.cohort ?? null, acquisition_source: client.acquisition_source ?? null } : {};
}
