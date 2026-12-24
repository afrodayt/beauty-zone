<template>
  <span v-if="item.promotion" class="bz-promo">
    <span class="bz-promo__badge">Akcia</span>
    <s class="bz-promo__regular">
      <span class="visually-hidden">Bežná cena</span>
      {{ fromPrice(item.promotion.regularPriceFormatted) }}
    </s>
    <strong class="bz-promo__price">
      <span class="visually-hidden">Akciová cena</span>
      {{ fromPrice(item.priceFormatted) }}
    </strong>
    <span class="bz-promo__until">do {{ formatDate(item.promotion.endsOn) }} vrátane</span>
  </span>
  <span v-else>{{ fromPrice(item.priceFormatted) }}</span>
</template>

<script setup>
import { formatDate, fromPrice } from "./pageData.js";

// A Cenník item from the server (ServiceCatalog::publicPrice); "promotion" is there only while one applies.
defineProps({
  item: { type: Object, required: true },
});
</script>
