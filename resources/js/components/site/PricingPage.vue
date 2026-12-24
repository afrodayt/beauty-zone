<template>
  <SiteLayout :catalog="catalog" current="pricing">
    <div class="bz-shell bz-page__inner">
      <SiteBreadcrumbs :items="breadcrumbs" />
      <header class="bz-page__head">
        <h1 class="bz-page__title">Cenník</h1>
        <p v-if="hasPrices" class="bz-page__lead">Ceny služieb Beauty Zone v Poprade.</p>
        <p v-else class="bz-notice">Cenník práve pripravujeme. Aktuálnu cenu vám radi povieme pri dohodnutí termínu.</p>
      </header>

      <nav class="bz-quicklinks" aria-label="Služby v cenníku">
        <ul>
          <li v-for="entry in sections" :key="entry.service.id">
            <a
              class="bz-quicklinks__link"
              :href="`#${entry.service.slug}`"
              @click="onQuickLink($event, entry.service.slug)">
              {{ entry.service.name }}
            </a>
          </li>
        </ul>
      </nav>

      <div class="bz-accordion">
        <section
          v-for="entry in sections"
          :id="entry.service.slug"
          :key="entry.service.id"
          class="bz-accordion__item"
          :class="{ 'is-open': isOpen(entry.service.slug) }">
          <h2 class="bz-accordion__heading">
            <button
              :id="buttonId(entry.service.slug)"
              type="button"
              class="bz-accordion__toggle"
              :aria-expanded="isOpen(entry.service.slug) ? 'true' : 'false'"
              :aria-controls="panelId(entry.service.slug)"
              @click="toggle(entry.service.slug)">
              <span>
                {{ entry.service.name }}
                <span v-if="entry.promotions.length" class="bz-promo__badge bz-accordion__badge">Akcia</span>
              </span>
              <span class="bz-accordion__icon" aria-hidden="true"></span>
            </button>
          </h2>
          <!-- Closed section: its current promotions stay readable; an open one shows them in the table. -->
          <div v-if="entry.promotions.length && !isOpen(entry.service.slug)" class="bz-accordion__promos">
            <PromoList :entries="entry.promotions" :aria-label="`Aktuálne akcie – ${entry.service.name}`" />
            <p class="bz-promo-terms">{{ promoTerms }}</p>
          </div>
          <div v-show="isOpen(entry.service.slug)" :id="panelId(entry.service.slug)" class="bz-accordion__panel">
            <!-- Explicit roles: on phones the rows are laid out as a grid, which may drop native table semantics. -->
            <table v-if="entry.items.length" class="bz-price-table" role="table">
              <caption class="visually-hidden">Cenník – {{ entry.service.name }}</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th scope="col" role="columnheader">Položka</th>
                  <th scope="col" role="columnheader">Cena</th>
                  <th scope="col" role="columnheader"><span class="visually-hidden">Objednávka</span></th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                <tr v-for="item in entry.items" :key="item.id" role="row">
                  <th scope="row" role="rowheader">{{ item.label }}</th>
                  <td class="bz-price-table__price" role="cell"><PriceAmount :item="item" /></td>
                  <td class="bz-price-table__order" role="cell">
                    <a class="bz-arrow-link" :href="orderHref(entry.service, item.id)">
                      Objednať
                      <span class="visually-hidden">– {{ entry.service.name }}, {{ item.label }}</span>
                      <span aria-hidden="true">→</span>
                    </a>
                  </td>
                </tr>
              </tbody>
            </table>
            <p v-else class="bz-accordion__empty">Ceny pre túto službu zatiaľ nie sú zverejnené.</p>
            <p v-if="entry.promotions.length" class="bz-promo-terms">{{ promoTerms }}</p>
            <a class="bz-arrow-link" :href="entry.service.url">
              Viac o službe
              <span class="visually-hidden">– {{ entry.service.name }}</span>
              <span aria-hidden="true">→</span>
            </a>
          </div>
        </section>
      </div>
    </div>
  </SiteLayout>
</template>

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from "vue";
import PriceAmount from "./PriceAmount.vue";
import PromoList from "./PromoList.vue";
import SiteBreadcrumbs from "./SiteBreadcrumbs.vue";
import SiteLayout from "./SiteLayout.vue";
import {
  activePromotions,
  afterPageLoad,
  currentHashId,
  orderHref,
  prefersReducedMotion,
  promoTerms,
  servicesById,
} from "./pageData.js";

const props = defineProps({
  pageData: { type: Object, required: true },
});

const catalog = props.pageData.catalog;
const byId = servicesById(catalog);

const breadcrumbs = [{ label: "Úvod", href: "/" }, { label: "Cenník" }];

// Prices come only from the server (site_prices via ServiceCatalog), already formatted for sk-SK / EUR.
const sections = (props.pageData.prices ?? [])
  .map((entry) => ({
    service: byId.get(entry.serviceId),
    items: entry.items,
    promotions: activePromotions([entry], byId),
  }))
  .filter((entry) => entry.service);
const slugs = new Set(sections.map((entry) => entry.service.slug));
const hasPrices = sections.some((entry) => entry.items.length > 0);

const openSlugs = ref([]);

const buttonId = (slug) => `bz-price-toggle-${slug}`;
const panelId = (slug) => `bz-price-panel-${slug}`;
const isOpen = (slug) => openSlugs.value.includes(slug);

// The direct-link reveal waits for the load event; any user action on the price list cancels it.
let initialRevealPending = false;

function toggle(slug) {
  initialRevealPending = false;
  openSlugs.value = isOpen(slug) ? openSlugs.value.filter((item) => item !== slug) : [...openSlugs.value, slug];
}

// Open a section, scroll to it and (optionally) move focus to its heading button.
async function reveal(slug, { focus, smooth }) {
  if (!slugs.has(slug)) {
    return;
  }
  if (!isOpen(slug)) {
    openSlugs.value = [...openSlugs.value, slug];
  }
  await nextTick();
  const behavior = smooth && !prefersReducedMotion() ? "smooth" : "instant";
  document.getElementById(slug)?.scrollIntoView({ block: "start", behavior });
  if (focus) {
    document.getElementById(buttonId(slug))?.focus({ preventScroll: true });
  }
}

function onQuickLink(event, slug) {
  // Keep the browser's own behaviour for Ctrl/Cmd/Shift/Alt-click and non-primary buttons.
  if (
    event.defaultPrevented ||
    event.button !== 0 ||
    event.ctrlKey ||
    event.metaKey ||
    event.shiftKey ||
    event.altKey
  ) {
    return;
  }
  event.preventDefault();
  initialRevealPending = false;
  if (currentHashId() !== slug) {
    history.pushState(null, "", `#${slug}`);
  }
  reveal(slug, { focus: true, smooth: true });
}

// Chrome moves focus itself between popstate and hashchange when it traverses to a fragment,
// so remember where focus was before that.
let focusBeforeTraversal = null;

function onPopState() {
  focusBeforeTraversal = document.activeElement;
}

async function onHashChange() {
  initialRevealPending = false;
  // Back/Forward with the mobile menu open: open and scroll the section, but keep focus where it was
  // in the header (menu items or the burger, both inside the menu's focus trap).
  const mobileMenu = document.getElementById("bz-mobile-menu");
  const mobileMenuOpen = !!mobileMenu && mobileMenu.getClientRects().length > 0;
  const menuFocus = mobileMenuOpen && focusBeforeTraversal?.closest?.(".bz-header") ? focusBeforeTraversal : null;
  focusBeforeTraversal = null;
  await reveal(currentHashId(), { focus: !menuFocus, smooth: false });
  menuFocus?.focus({ preventScroll: true });
}

onMounted(() => {
  // Direct link "/cennik#slug": open the section at once, scroll and focus once the page has loaded.
  const slug = currentHashId();
  if (slugs.has(slug)) {
    openSlugs.value = [slug];
    initialRevealPending = true;
    afterPageLoad(() => {
      // Skip if, while the page was loading, the user picked or closed a section, changed the URL
      // or started working elsewhere (focus is no longer on <body>, e.g. in the mobile menu).
      const busy = document.activeElement !== null && document.activeElement !== document.body;
      if (initialRevealPending && !busy && currentHashId() === slug) {
        reveal(slug, { focus: true, smooth: false });
      }
      initialRevealPending = false;
    });
  }
  window.addEventListener("popstate", onPopState);
  window.addEventListener("hashchange", onHashChange);
});

onBeforeUnmount(() => {
  window.removeEventListener("popstate", onPopState);
  window.removeEventListener("hashchange", onHashChange);
});
</script>
