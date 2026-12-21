<template>
  <div class="card shadow-sm">
    <div class="card-header fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span>Заявки с сайта</span>
      <div class="d-flex align-items-center gap-3">
        <small class="text-secondary">Всего: {{ meta.total || 0 }}</small>
        <button
          class="btn btn-sm btn-outline-secondary"
          type="button"
          :disabled="loading || forbidden"
          @click="load(meta.current_page || 1)">
          <span v-if="loading" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
          <i v-else class="bi bi-arrow-clockwise me-1" />
          Обновить
        </button>
      </div>
    </div>

    <div v-if="error" class="alert alert-danger rounded-0 mb-0" role="alert">{{ error }}</div>

    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead>
          <tr>
            <th>Поступила</th>
            <th>Имя</th>
            <th>Телефон</th>
            <th>Услуга</th>
            <th>Желаемая дата</th>
            <th>Комментарий</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="inquiry in items" :key="inquiry.id">
            <td class="text-nowrap">{{ formatDateTime(inquiry.created_at) }}</td>
            <td>{{ inquiry.name }}</td>
            <td class="text-nowrap">
              <a :href="`tel:${inquiry.phone}`">{{ inquiry.phone }}</a>
            </td>
            <td>
              <div>{{ inquiry.service_name }}</div>
              <small v-if="inquiry.price_label || inquiry.price_formatted" class="text-secondary">
                {{ [inquiry.price_label, inquiry.price_formatted].filter(Boolean).join(" — ") }}
              </small>
            </td>
            <td class="text-nowrap">{{ formatDate(inquiry.preferred_date) }}</td>
            <td class="inquiry-comment">{{ inquiry.comment || "—" }}</td>
          </tr>
          <tr v-if="!items.length && !error">
            <td colspan="6" class="text-center text-secondary py-4">
              {{ loaded ? "Заявок пока нет." : "Загрузка…" }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="card-footer d-flex justify-content-between align-items-center">
      <button
        class="btn btn-sm btn-outline-secondary"
        type="button"
        :disabled="loading || meta.current_page <= 1"
        @click="load(meta.current_page - 1)">
        Назад
      </button>
      <small class="text-secondary">Страница {{ meta.current_page || 1 }} / {{ meta.last_page || 1 }}</small>
      <button
        class="btn btn-sm btn-outline-secondary"
        type="button"
        :disabled="loading || meta.current_page >= meta.last_page"
        @click="load(meta.current_page + 1)">
        Вперед
      </button>
    </div>
  </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from "vue";
import { api } from "../services/api";

// The first page refreshes itself while it is open; plain polling, one request at a time.
const REFRESH_MS = 15000;

const items = ref([]);
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
const loading = ref(false);
const loaded = ref(false);
const forbidden = ref(false);
const error = ref("");

let active = true;
let timer = null;
let controller = null;

function stopTimer() {
  if (timer !== null) {
    clearTimeout(timer);
    timer = null;
  }
}

function scheduleRefresh() {
  stopTimer();

  if (!active || forbidden.value || meta.value.current_page !== 1) {
    return;
  }

  timer = setTimeout(() => {
    timer = null;

    if (document.hidden) {
      scheduleRefresh();
      return;
    }

    load(1);
  }, REFRESH_MS);
}

async function load(page) {
  if (!active || loading.value) {
    return;
  }

  stopTimer();
  loading.value = true;
  controller = new AbortController();

  try {
    const payload = await api.get("/site-inquiries", { page }, { silent: true, signal: controller.signal });

    if (!active) {
      return;
    }

    items.value = payload.data || [];
    meta.value = payload.meta || meta.value;
    error.value = "";
    loaded.value = true;
  } catch (exception) {
    if (!active) {
      return;
    }

    if (exception?.response?.status === 403) {
      forbidden.value = true;
      items.value = [];
      error.value = "Нет доступа к заявкам.";
    } else {
      error.value = "Не удалось загрузить заявки. Список обновится автоматически или нажмите «Обновить».";
    }
  } finally {
    controller = null;
    loading.value = false;
    scheduleRefresh();
  }
}

function formatDateTime(value) {
  return value ? new Date(value).toLocaleString("ru-RU", { dateStyle: "short", timeStyle: "short" }) : "—";
}

// A calendar date without time: shown as is, no time zone shift.
function formatDate(value) {
  if (!value) {
    return "—";
  }

  const [year, month, day] = value.split("-");

  return `${day}.${month}.${year}`;
}

onMounted(() => {
  load(1);
});

onBeforeUnmount(() => {
  active = false;
  stopTimer();
  controller?.abort();
});
</script>

<style scoped>
.inquiry-comment {
  min-width: 200px;
  max-width: 360px;
  white-space: pre-line;
  overflow-wrap: anywhere;
}
</style>
