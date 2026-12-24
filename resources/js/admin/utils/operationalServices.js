export const INTERNAL_SERVICE = "__internal__";

export function availablePublicServices(publicServices, existingServices) {
  const taken = new Set(existingServices.map((service) => service.code));
  return publicServices.filter((service) => !taken.has(service.id));
}

export function operationalPayload(form) {
  return {
    code: form.code,
    name: form.name.trim(),
    color: form.color || null,
    duration_minutes: form.duration_minutes,
    base_price: form.base_price,
    is_active: form.is_active,
  };
}

export function isInternalCode(code, publicServices) {
  return /^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/.test(code) && !publicServices.some((service) => service.id === code);
}
