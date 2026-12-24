// Page data rendered by Laravel (App\Http\Controllers\SiteController) into
// <script type="application/json" id="bz-page-data">. The catalog comes from
// config/site_catalog.php; prices are present only on the Cenník page and in the order form,
// and the service page gets its items in a current promotion.

export function readPageData() {
  const el = document.getElementById("bz-page-data");
  const data = el ? JSON.parse(el.textContent) : {};
  return {
    ...data,
    catalog: data.catalog ?? { categories: [], services: [] },
  };
}

// Order form ("Objednať sa"). "Kontakt" jumps to the footer (SiteFooter.vue) present on every public page.
export const ctaHref = "/objednavka";
export const servicesUrl = "/sluzby";
export const pricingUrl = "/cennik";

// Public contact details shown in the footer, confirmed by the client on 2026-12-21.
// The structured data for search engines repeats them: change config/seo.php too.
// Floor, opening hours, messengers, social networks and e-mail are not confirmed: do not add them.
export const contact = {
  name: "Beauty Zone",
  street: "Námestie svätého Egídia 18/41",
  city: "058 01 Poprad",
  phone: "+421 949 491 147",
  phoneHref: "tel:+421949491147",
  note: "Len na objednávku",
  mapsHref:
    "https://www.google.com/maps/dir/?api=1&destination=N%C3%A1mestie%20sv%C3%A4t%C3%A9ho%20Eg%C3%ADdia%2018%2F41%2C%20058%2001%20Poprad&destination_place_id=ChIJjRWiEQA7PkcRstwIFXfx4dg",
};

export const navLinks = [
  { id: "pricing", label: "Cenník", href: pricingUrl },
  { id: "shop", label: "Kozmetika", href: "/kozmetika" },
  { id: "contact", label: "Kontakt", href: "#kontakt" },
];

// Order form with a preselected service and, optionally, a Cenník item; the visitor can change both.
export function orderHref(service, priceId = null) {
  const params = new URLSearchParams({ sluzba: service.slug });
  if (priceId) {
    params.set("polozka", priceId);
  }
  return `${ctaHref}?${params}`;
}

// Every public price is a starting price: "od 45 €" (the amount itself comes formatted from the server).
export function fromPrice(priceFormatted) {
  return `od\u00A0${priceFormatted}`;
}

// Owner's rule: the day the request is sent decides about the promotion price, not the day of the visit.
export const promoTerms =
  "Pre akciovú cenu rozhoduje deň odoslania žiadosti. Samotné ošetrenie môže byť aj po skončení akcie.";

// Items in a current promotion with their service, in Cenník order. The server decides what is in a promotion.
export function activePromotions(prices, byId) {
  return prices.flatMap((entry) => {
    const service = byId.get(entry.serviceId);
    return service ? entry.items.filter((item) => item.promotion).map((item) => ({ service, item })) : [];
  });
}

// Ctrl/Cmd/Shift/Alt-click and other buttons keep the browser's own behaviour (e.g. a new tab).
export function isPlainClick(event) {
  return (
    !event.defaultPrevented &&
    event.button === 0 &&
    !event.ctrlKey &&
    !event.metaKey &&
    !event.shiftKey &&
    !event.altKey
  );
}

// "2026-12-24" -> "24. 12. 2026" (Slovak format).
export function formatDate(value) {
  const [year, month, day] = value.split("-").map(Number);
  return `${day}. ${month}. ${year}`;
}

export function servicesById(catalog) {
  return new Map(catalog.services.map((service) => [service.id, service]));
}

// Categories with their service links for the header menus.
export function buildServiceMenu(catalog) {
  const byId = servicesById(catalog);
  return catalog.categories.map((category) => ({
    id: category.id,
    label: category.name,
    items: category.serviceIds
      .map((id) => byId.get(id))
      .filter(Boolean)
      .map((service) => ({ id: service.id, label: service.name, href: service.url })),
  }));
}

// Fragment of the current URL ("#tvar" -> "tvar"), or "" when it is missing or malformed.
export function currentHashId() {
  try {
    return decodeURIComponent(window.location.hash.slice(1));
  } catch {
    return "";
  }
}

export function prefersReducedMotion() {
  return window.matchMedia("(prefers-reduced-motion: reduce)").matches;
}

// The browser handles the URL fragment itself while the page loads (and may move focus to <body>),
// so client-side scrolling to "#id" runs only after the load event.
export function afterPageLoad(callback) {
  const run = () => requestAnimationFrame(() => callback());
  if (document.readyState === "complete") {
    run();
  } else {
    window.addEventListener("load", run, { once: true });
  }
}
