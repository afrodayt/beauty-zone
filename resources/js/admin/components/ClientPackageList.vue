<template>
  <ul class="list-group list-group-flush">
    <li v-for="item in packages" :key="item.id" class="list-group-item" :data-package="item.id">
      <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div class="package-main">
          <div v-if="showClient" class="fw-semibold">
            <RouterLink v-if="!item.client?.is_archived || isAdmin" :to="`/clients/${item.client_id}`">
              {{ item.client?.full_name || `Клиент #${item.client_id}` }}
            </RouterLink>
            <template v-else>{{ item.client?.full_name }}</template>
            <span v-if="item.client?.is_archived" class="badge text-bg-secondary ms-1">Архив</span>
            <small class="text-secondary fw-normal ms-1">{{ item.client?.phone }}</small>
          </div>
          <div>
            {{ item.name }}
            <span class="badge ms-1" :class="packageState(item).badge">{{ packageState(item).label }}</span>
          </div>
          <small class="d-block text-secondary">
            {{ item.service ? `Услуга: ${item.service.name}` : "Любая услуга" }} ·
            {{ packageTerm(item) }}
          </small>
        </div>
        <div class="text-end ms-auto">
          <div>
            Осталось
            <strong>{{ item.remaining_procedures }}</strong>
            из {{ item.total_procedures }}
          </div>
          <div class="d-flex flex-wrap justify-content-end gap-2 mt-1">
            <button
              type="button"
              class="btn btn-sm btn-outline-secondary"
              :aria-expanded="opened.has(item.id)"
              @click="toggle(item.id)">
              История ({{ item.redemptions?.length || 0 }})
            </button>
            <slot name="actions" :item="item" />
          </div>
        </div>
      </div>
      <ul v-if="opened.has(item.id)" class="list-unstyled small border-top mt-2 pt-2 mb-0">
        <li v-for="entry in item.redemptions" :key="entry.id" class="mb-1">
          −{{ entry.procedures_deducted }} · {{ formatSalonDateTime(entry.redeemed_at) }} ·
          {{ entry.service_name || "Услуга в архиве" }} · {{ enumLabel(entry.visit_status) }}
          <RouterLink v-if="!entry.visit_deleted" class="ms-1" :to="`/visits/${entry.visit_id}/edit`">
            Визит #{{ entry.visit_id }}
          </RouterLink>
          <span v-else class="text-secondary ms-1">Визит #{{ entry.visit_id }} удалён</span>
        </li>
        <li v-if="usedWithoutVisit(item)" class="text-secondary">
          Использовано без привязки к визиту: {{ usedWithoutVisit(item) }}
        </li>
        <li v-if="!item.redemptions?.length && !usedWithoutVisit(item)" class="text-secondary">Списаний не было</li>
      </ul>
    </li>
    <li v-if="!packages.length" class="list-group-item text-center text-secondary py-3">{{ emptyText }}</li>
  </ul>
</template>

<script setup>
import { ref } from "vue";
import { enumLabel } from "../services/labels";
import { packageState, packageTerm, usedWithoutVisit } from "../services/packages";
import { formatSalonDateTime } from "../services/salonTime";

defineProps({
  packages: { type: Array, required: true },
  showClient: { type: Boolean, default: false },
  emptyText: { type: String, default: "Нет пакетов" },
});

const isAdmin = window.__ADMIN_USER__?.role === "ADMIN";
const opened = ref(new Set());

function toggle(id) {
  if (!opened.value.delete(id)) {
    opened.value.add(id);
  }
}
</script>

<style scoped>
.package-main {
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
