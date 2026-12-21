<template>
  <nav class="bz-breadcrumbs" aria-label="Omrvinková navigácia">
    <ol>
      <li v-for="(item, index) in items" :key="item.label">
        <a v-if="index < items.length - 1" :href="item.href">{{ item.label }}</a>
        <span v-else aria-current="page">{{ item.label }}</span>
      </li>
    </ol>
  </nav>
</template>

<script setup>
defineProps({
  // [{ label, href }] – the last item is the current page
  items: { type: Array, required: true },
});
</script>
