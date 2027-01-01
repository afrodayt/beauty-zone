<template>
  <div class="beautyzone-page">
    <a class="bz-skip-link" href="#obsah">Preskočiť na obsah</a>
    <SiteHeader
      :service-menu="serviceMenu"
      :nav-links="navLinks"
      :cta-href="homeOrderHref"
      :services-url="servicesUrl"
      current="home" />

    <main id="obsah" tabindex="-1">
      <section class="bz-hero" aria-labelledby="bz-hero-title">
        <div class="bz-hero__media">
          <img :src="heroImage" alt="" width="1881" height="836" fetchpriority="high" />
        </div>
        <div class="bz-shell bz-hero__inner">
          <div class="bz-hero__copy">
            <p class="bz-kicker">BeautyZone · Poprad</p>
            <!-- prettier-ignore -->
            <h1 id="bz-hero-title" class="bz-hero__title"><span class="bz-hero__line">Miesto, kde</span> <span class="bz-hero__line">sa začína</span> <span class="bz-hero__line">krása…</span></h1>
            <p class="bz-hero__lead">Estetická starostlivosť o tvár a telo.</p>
            <div class="bz-hero__actions">
              <a class="bz-btn bz-btn--gold bz-btn--lg" :href="homeOrderHref">Objednať sa</a>
              <a class="bz-text-link" :href="pricingUrl">Pozrieť cenník</a>
            </div>
          </div>
        </div>
      </section>

      <section
        v-if="pageData.inquiry"
        id="objednat"
        class="bz-section bz-home-inquiry"
        aria-labelledby="bz-booking-title">
        <div class="bz-shell">
          <h2 id="bz-booking-title" class="bz-section__title">Objednať sa</h2>
          <p class="bz-page__lead bz-home-inquiry__lead">
            Vyberte službu a dostupný deň. Nechajte nám kontakt a termín spolu dohodneme telefonicky.
          </p>
          <InquiryForm ref="inquiryForm" :page-data="pageData" />
        </div>
      </section>

      <section v-if="promotions.length" id="akcie" class="bz-section" aria-labelledby="bz-promos-title">
        <div class="bz-shell">
          <h2 id="bz-promos-title" class="bz-section__title bz-home-promos__title">Aktuálne akcie</h2>
          <PromoList class="bz-home-promos" :entries="promotions" show-service :order="orderPromotion" />
          <p class="bz-promo-terms">{{ promoTerms }}</p>
        </div>
      </section>

      <section id="sluzby" class="bz-section" aria-labelledby="bz-services-title">
        <div class="bz-shell">
          <h2 id="bz-services-title" class="bz-section__title">Naše služby</h2>
          <ul class="bz-cards">
            <li v-for="card in serviceCards" :key="card.id" class="bz-card">
              <div class="bz-card__media">
                <img :src="card.image" alt="" loading="lazy" width="960" height="720" />
              </div>
              <!-- prettier-ignore -->
              <h3 class="bz-card__title">{{ card.titleTail ? `${card.title} ` : card.title }}<span v-if="card.titleTail" class="bz-nowrap">{{ card.titleTail }}</span></h3>
              <a class="bz-card__link" :href="card.href">
                Zobraziť služby
                <span class="visually-hidden">
                  – {{ card.titleTail ? `${card.title} ${card.titleTail}` : card.title }}
                </span>
                <span aria-hidden="true">→</span>
              </a>
            </li>
          </ul>
        </div>
      </section>

      <section class="bz-section bz-section--about" aria-labelledby="bz-about-title">
        <div class="bz-shell">
          <h2 id="bz-about-title" class="bz-section__title">Beauty Zone v Poprade</h2>
          <p class="bz-about__text">
            Laserová epilácia, ošetrenia tváre a tela, úprava obočia a permanentný make-up na jednom mieste.
          </p>
        </div>
      </section>
    </main>

    <SiteFooter current="home" :order-link="homeOrderHref" />
  </div>
</template>

<script setup>
import { computed, reactive, ref } from "vue";
import InquiryForm from "./site/InquiryForm.vue";
import PromoList from "./site/PromoList.vue";
import SiteFooter from "./site/SiteFooter.vue";
import SiteHeader from "./site/SiteHeader.vue";
import {
  activePromotions,
  buildServiceMenu,
  ctaHref,
  navLinks,
  pricingUrl,
  promoTerms,
  readPageData,
  servicesById,
  servicesUrl,
} from "./site/pageData.js";

// Ilustračné obrázky (AI), pozri BEAUTYZONE-ASSETS.md.
const heroImage = "/images/beautyzone/hero-portrait-v3.webp";

// Katalóg (kategórie a služby) posiela Laravel, pozri config/site_catalog.php.
// Karty majú vlastné nadpisy z 1. etapy; obrázok a odkaz berú z kategórie katalógu.
const pageData = readPageData();
// Shared with the form: when the server reports a changed or ended promotion there, the list below follows.
pageData.prices = reactive(pageData.prices ?? []);
const { catalog } = pageData;
const inquiryForm = ref(null);
const byId = servicesById(catalog);
const promotions = computed(() => activePromotions(pageData.prices, byId));

function orderPromotion(serviceId, priceId) {
  inquiryForm.value?.choose(serviceId, priceId);
  return inquiryForm.value !== null;
}

const homeOrderHref = pageData.inquiry ? "#objednat" : ctaHref;
const serviceMenu = buildServiceMenu(catalog);
const categories = new Map(catalog.categories.map((category) => [category.id, category]));

const serviceCards = [
  {
    id: "epilacia",
    title: "Laserová epilácia",
  },
  {
    id: "tvar",
    title: "Ošetrenie tváre",
  },
  {
    id: "telo",
    title: "Ošetrenie tela",
  },
  {
    id: "obocie-pmu",
    title: "Obočie a permanentný",
    titleTail: "make-up",
  },
].map((card) => ({
  ...card,
  image: categories.get(card.id)?.image ?? "",
  href: categories.get(card.id)?.url ?? servicesUrl,
}));
</script>
