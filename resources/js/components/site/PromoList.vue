<template>
  <ul class="bz-promo-list">
    <li v-for="{ service, item } in entries" :key="item.id" class="bz-promo-list__item">
      <p class="bz-promo-list__label">
        <span v-if="showService" class="bz-promo-list__service">{{ service.name }}</span>
        {{ item.label }}
      </p>
      <PriceAmount :item="item" />
      <!-- A real link (new tab, no form on the page); the homepage handles a plain click in its own form. -->
      <a class="bz-arrow-link" :href="orderHref(service, item.id)" @click="onOrder($event, service, item)">
        Objednať
        <span class="visually-hidden">– {{ service.name }}, {{ item.label }}</span>
        <span aria-hidden="true">→</span>
      </a>
    </li>
  </ul>
</template>

<script setup>
import PriceAmount from "./PriceAmount.vue";
import { isPlainClick, orderHref } from "./pageData.js";

// Items in a current promotion (activePromotions() in pageData.js), readable without any click.
const props = defineProps({
  entries: { type: Array, required: true },
  showService: { type: Boolean, default: false },
  // (serviceId, priceId) => true when the choice was taken over by a form on this page.
  order: { type: Function, default: null },
});

function onOrder(event, service, item) {
  if (props.order && isPlainClick(event) && props.order(service.id, item.id)) {
    event.preventDefault();
  }
}
</script>
