<template>
  <SiteLayout :catalog="catalog" current="services">
    <article class="bz-shell bz-page__inner bz-service">
      <SiteBreadcrumbs :items="breadcrumbs" />

      <div class="bz-service__hero">
        <div class="bz-service__intro">
          <p class="bz-kicker">{{ categoryNames }}</p>
          <h1 class="bz-page__title">{{ service.name }}</h1>
          <p class="bz-page__lead">{{ service.summary }}</p>
          <a class="bz-btn bz-btn--gold bz-btn--lg" :href="orderHref(service)">Mám záujem</a>
        </div>
        <div class="bz-service__media">
          <img :src="service.image" alt="" width="960" height="720" fetchpriority="high" />
        </div>
      </div>

      <section class="bz-service__section" aria-labelledby="bz-service-about">
        <h2 id="bz-service-about" class="bz-service__heading">O ošetrení</h2>
        <p v-for="(paragraph, index) in description" :key="index" class="bz-service__text">{{ paragraph }}</p>
      </section>

      <section class="bz-service__section" aria-labelledby="bz-service-price">
        <h2 id="bz-service-price" class="bz-service__heading">Cena</h2>
        <ul v-if="promotedPrices.length" class="bz-service__promos" aria-label="Aktuálne akcie">
          <li v-for="item in promotedPrices" :key="item.id">
            <span class="bz-service__promo-label">{{ item.label }}</span>
            <PriceAmount :item="item" />
            <a class="bz-arrow-link" :href="orderHref(service, item.id)">
              Objednať
              <span class="visually-hidden">– {{ item.label }}</span>
              <span aria-hidden="true">→</span>
            </a>
          </li>
        </ul>
        <p v-if="promotedPrices.length" class="bz-promo-terms">{{ promoTerms }}</p>
        <p class="bz-service__text">
          {{ service.hasPrices ? "Ceny tejto služby nájdete v cenníku." : "Cenník pre túto službu pripravujeme." }}
        </p>
        <a class="bz-arrow-link" :href="service.pricingUrl">
          Pozrieť cenník
          <span class="visually-hidden">– {{ service.name }}</span>
          <span aria-hidden="true">→</span>
        </a>
      </section>
    </article>
  </SiteLayout>
</template>

<script setup>
import PriceAmount from "./PriceAmount.vue";
import SiteBreadcrumbs from "./SiteBreadcrumbs.vue";
import SiteLayout from "./SiteLayout.vue";
import { orderHref, promoTerms, servicesById, servicesUrl } from "./pageData.js";
import { textParagraphs } from "./textParagraphs.js";

const props = defineProps({
  pageData: { type: Object, required: true },
});

const catalog = props.pageData.catalog;
// Laravel answers 404 for an unknown slug, so the service is always in the catalog here.
const service = servicesById(catalog).get(props.pageData.serviceId);

// Plain text saved in the admin or the default one; Vue escapes it.
const description = textParagraphs(props.pageData.serviceDescription);

const promotedPrices = props.pageData.promotedPrices ?? [];

const categoryNames = catalog.categories
  .filter((category) => service.categoryIds.includes(category.id))
  .map((category) => category.name)
  .join(" · ");

const breadcrumbs = [{ label: "Úvod", href: "/" }, { label: "Služby", href: servicesUrl }, { label: service.name }];
</script>
