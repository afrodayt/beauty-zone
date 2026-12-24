<template>
  <div>
    <h6 class="mb-2">Связанные заявки сайта ({{ meta?.total ?? items.length }})</h6>
    <p class="small text-secondary mb-2">
      Только заявки, из которых создан визит этого клиента. Источник привлечения задаётся отдельно и не определяется по
      номеру телефона или повторной записи.
    </p>
    <div v-if="items.length" class="table-responsive">
      <table class="table table-sm align-middle mb-2">
        <thead>
          <tr>
            <th>Заявка</th>
            <th>Получена</th>
            <th>Визит</th>
            <th>Статус визита</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in items" :key="item.id">
            <td>#{{ item.id }}</td>
            <td>{{ formatSalonDateTime(item.created_at) }}</td>
            <td>
              <RouterLink v-if="paginated && !item.visit_deleted" :to="`/visits/${item.visit_id}/edit`">
                #{{ item.visit_id }}
              </RouterLink>
              <span v-else>#{{ item.visit_id }}</span>
              <span class="d-block text-secondary">{{ formatSalonDateTime(item.visit_starts_at) }}</span>
            </td>
            <td>{{ item.visit_deleted ? "Удалён" : enumLabel(item.visit_status) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else class="small text-secondary mb-2">Нет явно связанных заявок.</p>
    <small v-if="!paginated && items.length" class="d-block text-secondary mb-2">
      Открыть связанный визит можно в полной карточке клиента.
    </small>
    <div
      v-if="meta?.last_page > 1 && paginated"
      class="d-flex flex-wrap justify-content-between align-items-center gap-2">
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
    <small v-else-if="meta?.last_page > 1" class="text-secondary">
      Показано {{ items.length }} из {{ meta.total }}. Остальные доступны в полной карточке.
    </small>
  </div>
</template>
<script setup>
import { formatSalonDateTime } from "../services/salonTime";
import { enumLabel } from "../services/labels";
defineProps({
  items: { type: Array, default: () => [] },
  meta: { type: Object, default: null },
  busy: { type: Boolean, default: false },
  paginated: { type: Boolean, default: false },
});
defineEmits(["page"]);
</script>
