<template>
  <div class="beautyzone-page">
    <a class="bz-skip-link" href="#obsah">Preskočiť na obsah</a>
    <SiteHeader
      :service-menu="serviceMenu"
      :nav-links="navLinks"
      :cta-href="ctaHref"
      :services-url="servicesUrl"
      :current="current" />

    <main id="obsah" class="bz-page" tabindex="-1">
      <slot />
    </main>

    <SiteFooter :current="current" />
    <InquiryModal v-if="inquiryModal" />
  </div>
</template>

<script setup>
import { computed } from "vue";
import InquiryModal from "./InquiryModal.vue";
import SiteFooter from "./SiteFooter.vue";
import SiteHeader from "./SiteHeader.vue";
import { buildServiceMenu, ctaHref, navLinks, servicesUrl } from "./pageData.js";

const props = defineProps({
  catalog: { type: Object, required: true },
  current: { type: String, required: true },
  // Off on the order page: two forms would repeat the same ids.
  inquiryModal: { type: Boolean, default: true },
});

const serviceMenu = computed(() => buildServiceMenu(props.catalog));
</script>
