// Same formats the server accepts: "39", "39,90", "1 200,50". Integer cents or null; the server decides.
export function toCents(value) {
  let text = String(value ?? "").trim();
  if (/^\d{1,3}(?:[ \u00a0\u202f]\d{3})+(?:[.,]\d{1,2})?$/.test(text)) {
    text = text.replace(/[ \u00a0\u202f]/g, "");
  }
  if (!/^\d{1,6}(?:[.,]\d{1,2})?$/.test(text)) {
    return null;
  }
  const [euros, fraction = ""] = text.split(/[.,]/);

  return Number(euros) * 100 + Number(fraction.padEnd(2, "0"));
}

// 3990 -> "39,90": a value for the price field, no floating point.
export function centsToInput(cents) {
  return `${Math.trunc(cents / 100)},${String(cents % 100).padStart(2, "0")}`;
}

/*
 * The promotion price in cents for a discount from the regular price, or null when there is none:
 * the result must be above zero and below the regular price.
 * - "price": the promotion price itself;
 * - "percent": whole percent, 1–99; a part of a cent is dropped, so the discount is never smaller than entered;
 * - "amount": euros off.
 * Only the resulting price is sent and saved, exactly as the admin sees it before saving.
 */
export function promoCents(mode, value, regularCents) {
  let cents = null;
  if (mode === "percent") {
    const text = String(value ?? "").trim();
    cents = /^[1-9]\d?$/.test(text) ? Math.floor((regularCents * (100 - Number(text))) / 100) : null;
  } else {
    const entered = toCents(value);
    cents = entered === null || mode === "price" ? entered : regularCents - entered;
  }

  return cents !== null && cents > 0 && cents < regularCents ? cents : null;
}

/*
 * What an answer to "create" says about the promotion:
 * - "refused": certainly not created by this request, the form may be corrected and gets a new key;
 * - "unknown": it may have been created (lost answer, server error). Only the very same request with the same
 *   key may follow: the server then returns the saved promotion or creates it once.
 * After an unknown result an answer given before the server looks at the key (session, access, limits,
 * missing table) does not settle anything.
 */
export function createOutcome(response, wasUnknown) {
  const status = response?.status;
  if (status === 422 || (status === 409 && response.data?.code)) {
    return "refused";
  }
  if (!status || status >= 500) {
    return status === 503 && response.data?.code === "site_promotions_unavailable" && !wasUnknown
      ? "refused"
      : "unknown";
  }

  return wasUnknown ? "unknown" : "refused";
}
