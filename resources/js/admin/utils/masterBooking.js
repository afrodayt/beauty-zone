export function masterCanPerform(master, serviceId) {
  return !serviceId || master.all_services || (master.service_ids || []).includes(Number(serviceId));
}

export function eligibleMasters(masters, serviceId) {
  return masters.filter((master) => masterCanPerform(master, serviceId));
}

export function bookingDraft(user) {
  return {
    is_bookable: user.is_bookable,
    all_services: user.all_services,
    service_ids: [...(user.service_ids || [])],
    booking_version: user.booking_version,
  };
}

export function bookingPayload(form) {
  return {
    ...form,
    service_ids: form.all_services ? [] : [...form.service_ids],
  };
}
