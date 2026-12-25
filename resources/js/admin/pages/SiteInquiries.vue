<template>
  <div class="card shadow-sm">
    <div class="card-header fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span>Заявки с сайта</span>
      <div class="d-flex align-items-center gap-3">
        <small class="text-secondary">Найдено: {{ meta.total || 0 }}</small>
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

    <div class="d-flex flex-wrap gap-2 px-3 py-2 border-bottom" role="group" aria-label="Фильтр по статусу">
      <button
        v-for="option in filterOptions"
        :key="option.value"
        type="button"
        class="btn btn-sm"
        :class="option.value === statusFilter ? 'btn-primary' : 'btn-outline-secondary'"
        :aria-pressed="option.value === statusFilter"
        :disabled="forbidden"
        @click="setFilter(option.value)">
        {{ option.label }}: {{ option.total }}
      </button>
    </div>

    <div v-if="error" class="alert alert-danger rounded-0 mb-0" role="alert">{{ error }}</div>

    <div class="table-responsive">
      <table class="table align-middle mb-0 inquiries-table">
        <thead>
          <tr>
            <th>Поступила</th>
            <th>Имя</th>
            <th>Телефон</th>
            <th>Услуга</th>
            <th>Желаемая дата</th>
            <th>Комментарий</th>
            <th>Статус</th>
            <th>Действия</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="inquiry in items" :key="inquiry.id">
            <td data-label="Поступила" class="text-nowrap">{{ formatDateTime(inquiry.created_at) }}</td>
            <td data-label="Имя">{{ inquiry.name }}</td>
            <td data-label="Телефон" class="text-nowrap">
              <a :href="`tel:${inquiry.phone}`">{{ inquiry.phone }}</a>
            </td>
            <td data-label="Услуга">
              <div>{{ inquiry.service_name }}</div>
              <small v-if="inquiryPrice(inquiry)" class="text-secondary">{{ inquiryPrice(inquiry) }}</small>
            </td>
            <td data-label="Желаемая дата" class="text-nowrap">{{ formatInquiryDate(inquiry.preferred_date) }}</td>
            <td data-label="Комментарий" class="inquiry-comment">{{ inquiry.comment || "—" }}</td>
            <td data-label="Статус">
              <span class="badge" :class="inquiryStatus(inquiry.status).badge">
                {{ inquiryStatus(inquiry.status).label }}
              </span>
              <div v-if="inquiry.status === 'BOOKED'" class="small text-secondary mt-1">
                <template v-if="inquiry.visit && !inquiry.visit.deleted">
                  Визит {{ formatSalonDateTime(inquiry.visit.starts_at) }}: {{ enumLabel(inquiry.visit.visit_status) }}
                </template>
                <template v-else>Визит удалён</template>
              </div>
            </td>
            <td data-label="Действия">
              <div class="d-flex flex-wrap gap-2">
                <RouterLink
                  v-if="isOpen(inquiry)"
                  class="btn btn-sm btn-primary"
                  :to="{ path: '/visits/new', query: { inquiry: String(inquiry.id) } }">
                  Создать визит
                </RouterLink>
                <button
                  v-if="inquiry.status === 'NEW' || inquiry.status === 'CLOSED'"
                  type="button"
                  class="btn btn-sm btn-outline-secondary"
                  :disabled="savingId !== null"
                  @click="saveStatus(inquiry, 'CONTACTED')">
                  {{ inquiry.status === "NEW" ? "Связались" : "Вернуть в работу" }}
                </button>
                <button
                  v-if="isOpen(inquiry)"
                  type="button"
                  class="btn btn-sm btn-outline-secondary"
                  :disabled="savingId !== null"
                  @click="saveStatus(inquiry, 'CLOSED')">
                  Закрыть
                </button>
                <RouterLink
                  v-if="inquiry.visit && !inquiry.visit.deleted"
                  class="btn btn-sm btn-outline-primary"
                  :to="`/visits/${inquiry.visit.id}/edit`">
                  Открыть визит
                </RouterLink>
              </div>
            </td>
          </tr>
          <tr v-if="!items.length && !error">
            <td colspan="8" class="text-center text-secondary py-4">{{ emptyText }}</td>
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
import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import { useRoute } from "vue-router";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { formatInquiryDate, INQUIRY_STATUSES, inquiryPrice, inquiryStatus } from "../services/inquiries";
import { enumLabel } from "../services/labels";
import { formatSalonDateTime } from "../services/salonTime";

// The first page refreshes itself while it is open; plain polling, one request at a time.
const REFRESH_MS = 15000;

const items = ref([]);
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
// A link may open the list already filtered: /inquiries?status=NEW.
const linkedStatus = useRoute().query.status;
const statusFilter = ref(INQUIRY_STATUSES.some(({ value }) => value === linkedStatus) ? linkedStatus : "");
const savingId = ref(null);
const loading = ref(false);
const loaded = ref(false);
const forbidden = ref(false);
const error = ref("");

let active = true;
let timer = null;
let controller = null;

const filterOptions = computed(() => {
  const counts = meta.value.status_counts || {};
  const options = INQUIRY_STATUSES.map(({ value, filterLabel }) => ({
    value,
    label: filterLabel,
    total: counts[value] || 0,
  }));

  return [{ value: "", label: "Все", total: options.reduce((sum, option) => sum + option.total, 0) }, ...options];
});

const emptyText = computed(() => {
  if (!loaded.value) {
    return "Загрузка…";
  }

  return statusFilter.value ? "Заявок с этим статусом нет." : "Заявок пока нет.";
});

function isOpen(inquiry) {
  return inquiry.status === "NEW" || inquiry.status === "CONTACTED";
}

function setFilter(status) {
  statusFilter.value = status;
  load(1);
}

async function saveStatus(inquiry, status) {
  savingId.value = inquiry.id;

  try {
    await api.patch(`/site-inquiries/${inquiry.id}/status`, { status, expected_status: inquiry.status });
    pushFlash("Статус заявки сохранён");
  } catch {
    // The API client has already shown the error.
  } finally {
    savingId.value = null;
    // After an error too: another administrator may have changed the inquiry.
    load(meta.value.current_page || 1);
  }
}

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

// A new load replaces the running one, so an older answer never overwrites a new filter or status.
async function load(page) {
  if (!active || forbidden.value) {
    return;
  }

  stopTimer();
  controller?.abort();
  const current = new AbortController();
  controller = current;
  loading.value = true;
  let pageIsGone = false;

  try {
    const payload = await api.get(
      "/site-inquiries",
      { page, status: statusFilter.value },
      { silent: true, signal: current.signal }
    );

    if (controller !== current) {
      return;
    }

    items.value = payload.data || [];
    meta.value = payload.meta || meta.value;
    error.value = "";
    loaded.value = true;
    pageIsGone = meta.value.current_page > meta.value.last_page;
  } catch (exception) {
    if (controller !== current) {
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
    if (controller === current) {
      controller = null;
      loading.value = false;
      scheduleRefresh();
    }
  }

  // The only inquiry of the last page has left the filter.
  if (pageIsGone) {
    load(meta.value.last_page);
  }
}

function formatDateTime(value) {
  return value ? new Date(value).toLocaleString("ru-RU", { dateStyle: "short", timeStyle: "short" }) : "—";
}

onMounted(() => {
  load(1);
});

onBeforeUnmount(() => {
  active = false;
  stopTimer();
  controller?.abort();
  controller = null;
});
</script>

<style scoped>
.inquiry-comment {
  min-width: 200px;
  max-width: 360px;
  white-space: pre-line;
  overflow-wrap: anywhere;
}

/* Phones: every inquiry is a card, nothing to scroll sideways. */
@media (max-width: 767.98px) {
  .inquiries-table thead {
    display: none;
  }

  .inquiries-table tr {
    display: block;
    padding: 0.75rem 1rem;
    border-bottom: 1px solid var(--bs-border-color);
  }

  .inquiries-table td {
    display: block;
    max-width: none;
    padding: 0.2rem 0;
    border: 0;
    overflow-wrap: anywhere;
  }

  .inquiries-table td[data-label]::before {
    content: attr(data-label);
    display: block;
    font-size: 0.75rem;
    color: var(--bs-secondary-color);
  }
}
</style>
