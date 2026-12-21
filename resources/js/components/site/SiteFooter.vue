<template>
  <!-- Address, phone and opening hours are not confirmed yet (BEAUTYZONE-PLAN.md): only the order form is linked. -->
  <footer id="kontakt" class="bz-footer" aria-labelledby="bz-footer-title">
    <div class="bz-shell bz-footer__inner">
      <div class="bz-footer__contact">
        <h2 id="bz-footer-title" class="bz-footer__title">Kontakt</h2>
        <p class="bz-footer__place">Beauty Zone · Poprad</p>
        <p class="bz-footer__text">
          Nechajte nám kontakt a ozveme sa vám. Termín ošetrenia spolu dohodneme telefonicky.
        </p>
        <a v-if="current !== 'inquiry'" class="bz-btn bz-btn--gold" :href="ctaHref">Objednať sa</a>
      </div>
      <nav class="bz-footer__nav" aria-label="Pätička">
        <ul>
          <li><a :href="servicesUrl">Služby</a></li>
          <li><a :href="pricingUrl">Cenník</a></li>
        </ul>
      </nav>
    </div>
  </footer>
</template>

<script setup>
import { ctaHref, pricingUrl, servicesUrl } from "./pageData.js";

defineProps({
  current: { type: String, default: "" },
});
</script>
