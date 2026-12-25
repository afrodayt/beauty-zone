<template>
  <div v-if="meta && meta.last_page > 1" class="d-flex flex-wrap justify-content-between align-items-center gap-2">
    <button
      type="button"
      class="btn btn-sm btn-outline-secondary"
      :disabled="busy || meta.current_page <= 1"
      @click="$emit('page', meta.current_page - 1)">
      Назад
    </button>
    <small class="text-secondary">Страница {{ meta.current_page }} / {{ meta.last_page }}</small>
    <button
      type="button"
      class="btn btn-sm btn-outline-secondary"
      :disabled="busy || meta.current_page >= meta.last_page"
      @click="$emit('page', meta.current_page + 1)">
      Вперёд
    </button>
  </div>
</template>

<script setup>
defineProps({
  meta: { type: Object, default: null },
  busy: { type: Boolean, default: false },
});
defineEmits(["page"]);
</script>
