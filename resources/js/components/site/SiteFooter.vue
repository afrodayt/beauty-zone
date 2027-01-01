<template>
  <!-- Contact details come from pageData.js (contact); opening hours are not confirmed yet. -->
  <footer id="kontakt" class="bz-footer" aria-labelledby="bz-footer-title">
    <div class="bz-shell bz-footer__inner">
      <div class="bz-footer__contact">
        <h2 id="bz-footer-title" class="bz-footer__title">Kontakt</h2>
        <address class="bz-footer__address">
          <span class="bz-footer__place">{{ contact.name }}</span>
          <span>{{ contact.street }}</span>
          <span>{{ contact.city }}</span>
          <a class="bz-footer__phone" :href="contact.phoneHref">{{ contact.phone }}</a>
        </address>
        <p class="bz-footer__note">{{ contact.note }}</p>
        <p class="bz-footer__text">
          Nechajte nám kontakt a ozveme sa vám. Termín ošetrenia spolu dohodneme telefonicky.
        </p>
        <div class="bz-footer__actions">
          <a v-if="current !== 'inquiry'" class="bz-btn bz-btn--gold" :href="orderLink">Objednať sa</a>
          <a class="bz-btn bz-btn--line" :href="contact.phoneHref">Zavolať</a>
          <a class="bz-btn bz-btn--line" :href="contact.mapsHref" target="_blank" rel="noopener noreferrer">
            Navigovať
          </a>
        </div>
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
import { contact, ctaHref, pricingUrl, servicesUrl } from "./pageData.js";

defineProps({
  current: { type: String, default: "" },
  // The homepage has its own order form: leaving the page would lose what was typed there.
  orderLink: { type: String, default: ctaHref },
});
</script>
