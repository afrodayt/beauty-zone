<template>
  <SiteLayout :catalog="catalog" current="services">
    <div class="bz-shell bz-page__inner">
      <SiteBreadcrumbs :items="breadcrumbs" />
      <header class="bz-page__head">
        <h1 class="bz-page__title">Naše služby</h1>
        <p class="bz-page__lead">
          Laserová epilácia, ošetrenia tváre a tela, úprava obočia a permanentný make-up na jednom mieste.
        </p>
      </header>

      <section
        v-for="group in groups"
        :id="group.id"
        :key="group.id"
        class="bz-catalog-group"
        :aria-labelledby="`bz-category-${group.id}`">
        <div class="bz-catalog-group__media">
          <img :src="group.image" alt="" loading="lazy" width="960" height="720" />
        </div>
        <div class="bz-catalog-group__body">
          <h2 :id="`bz-category-${group.id}`" class="bz-catalog-group__title">{{ group.name }}</h2>
          <ul class="bz-service-list">
            <li v-for="service in group.services" :key="service.id" class="bz-service-item">
              <h3 class="bz-service-item__title">
                <a class="bz-service-item__link" :href="service.url">
                  {{ service.name }}
                  <span class="bz-service-item__arrow" aria-hidden="true">→</span>
                </a>
              </h3>
              <p class="bz-service-item__text">{{ service.summary }}</p>
            </li>
          </ul>
        </div>
      </section>
    </div>
  </SiteLayout>
</template>

<script setup>
import { onMounted } from "vue";
import SiteBreadcrumbs from "./SiteBreadcrumbs.vue";
import SiteLayout from "./SiteLayout.vue";
import { afterPageLoad, currentHashId, servicesById } from "./pageData.js";

const props = defineProps({
  pageData: { type: Object, required: true },
});

const catalog = props.pageData.catalog;
const byId = servicesById(catalog);

const breadcrumbs = [{ label: "Úvod", href: "/" }, { label: "Služby" }];

// A service listed in two categories is the same record with the same URL.
const groups = catalog.categories.map((category) => ({
  ...category,
  services: category.serviceIds.map((id) => byId.get(id)).filter(Boolean),
}));

// The page is rendered on the client, so the browser cannot jump to "/sluzby#tvar" by itself.
onMounted(() => {
  const id = currentHashId();
  if (id && groups.some((group) => group.id === id)) {
    afterPageLoad(() => {
      // Skip if the user has meanwhile changed the URL or started working elsewhere (e.g. the mobile menu).
      const busy = document.activeElement !== null && document.activeElement !== document.body;
      if (!busy && currentHashId() === id) {
        document.getElementById(id)?.scrollIntoView({ block: "start", behavior: "instant" });
      }
    });
  }
});
</script>
