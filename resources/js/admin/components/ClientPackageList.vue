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
            {{ item.service ? `Услуга: ${item.service.name}` : "Старый пакет без услуги" }} ·
            {{ packageTerm(item) }}
          </small>
          <small v-if="item.payment_state" class="d-block" :data-payment="item.payment_state">
            <span class="text-secondary">
              <template v-if="item.purchased_on">Куплен {{ formatDay(item.purchased_on) }} ·</template>
              {{ Number(item.purchased_amount).toFixed(2) }} EUR ·
            </span>
            <span :class="item.payment_state === 'UNPAID' ? 'text-danger fw-semibold' : 'text-secondary'">
              {{ paymentText(item) }}
            </span>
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
              v-if="item.history"
              type="button"
              class="btn btn-sm btn-outline-secondary"
              :aria-expanded="opened.has(item.id)"
              @click="toggle(item.id)">
              История ({{ item.history.length }})
            </button>
            <slot name="actions" :item="item" />
          </div>
        </div>
      </div>
      <ul v-if="opened.has(item.id)" class="list-unstyled small border-top mt-2 pt-2 mb-0">
        <li v-for="entry in item.history" :key="entry.key" class="mb-2" :data-operation="entry.type">
          <strong class="me-1">{{ OPERATIONS[entry.type] }}</strong>
          <template v-if="entry.procedures">
            {{ entry.procedures > 0 ? "+" : "−" }}{{ Math.abs(entry.procedures) }}
          </template>
          <span v-if="entry.remaining_after !== null" class="text-secondary">
            · остаток {{ entry.remaining_after }}
          </span>
          <div v-if="entry.visit_id">
            {{ entry.service_name || "Услуга в архиве" }}, визит {{ formatSalonDateTime(entry.visit_starts_at) }}
            <RouterLink :to="`/visits/${entry.visit_id}/edit`">#{{ entry.visit_id }}</RouterLink>
          </div>
          <div class="text-secondary">
            {{
              [entry.note, entry.created_at && formatSalonDateTime(entry.created_at), entry.user_name]
                .filter(Boolean)
                .join(" · ")
            }}
          </div>
        </li>
        <li v-if="usedWithoutVisit(item)" class="text-secondary">
          Использовано без привязки к визиту: {{ usedWithoutVisit(item) }}
        </li>
        <li v-if="!item.history.length && !usedWithoutVisit(item)" class="text-secondary">Операций не было</li>
      </ul>
    </li>
    <li v-if="!packages.length" class="list-group-item text-center text-secondary py-3">{{ emptyText }}</li>
  </ul>
</template>

<script setup>
import { ref } from "vue";
import { OPERATIONS, packageState, packageTerm, paymentText, usedWithoutVisit } from "../services/packages";
import { formatSalonDateTime } from "../services/salonTime";

defineProps({
  packages: { type: Array, required: true },
  showClient: { type: Boolean, default: false },
  emptyText: { type: String, default: "Нет пакетов" },
});

const isAdmin = window.__ADMIN_USER__?.role === "ADMIN";
const opened = ref(new Set());

function formatDay(value) {
  return value.split("-").reverse().join(".");
}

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
