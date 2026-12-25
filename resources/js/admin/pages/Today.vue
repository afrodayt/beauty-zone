<template>
  <div>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div>
        <h1 class="h4 mb-0">Сегодня{{ data ? `, ${formatDay(data.date)}` : "" }}</h1>
        <small v-if="data" class="text-secondary">
          Братислава, данные на {{ formatTime(data.generated_at) }}
          <template v-if="data.visits.scope === 'own'">· только ваши визиты</template>
        </small>
      </div>
      <button class="btn btn-sm btn-outline-secondary" type="button" :disabled="loading" @click="load">
        <span v-if="loading" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
        <i v-else class="bi bi-arrow-clockwise me-1" />
        Обновить
      </button>
    </div>

    <div v-if="failed" class="alert alert-danger" role="alert">
      {{ data ? "Не удалось обновить данные, показаны прежние." : "Не удалось загрузить данные." }}
      <button type="button" class="btn btn-sm btn-outline-danger ms-2" :disabled="loading" @click="load">
        Повторить
      </button>
    </div>

    <div v-if="!data && !failed" class="text-center text-secondary py-5" role="status">Загрузка…</div>

    <template v-if="data">
      <div class="row row-cols-2 row-cols-lg-5 g-2 g-lg-3 mb-3">
        <div v-for="card in cards" :key="card.key" class="col">
          <RouterLink :to="card.to" class="card shadow-sm h-100 text-decoration-none" :data-card="card.key">
            <div class="card-body p-3">
              <div class="fs-3 fw-semibold lh-1" :class="card.total ? '' : 'text-secondary'">
                {{ card.total ?? "—" }}
              </div>
              <div class="small text-secondary mt-1">{{ card.label }}</div>
            </div>
          </RouterLink>
        </div>
      </div>

      <div class="row g-3">
        <div :class="isAdmin ? 'col-lg-6' : 'col-12'">
          <section class="card shadow-sm" data-section="visits">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
              <span class="fw-semibold">Запланированные визиты</span>
              <RouterLink to="/calendar">Календарь</RouterLink>
            </div>
            <div v-if="data.visits.total" class="card-body border-bottom py-2 d-flex flex-wrap gap-2">
              <span
                v-for="(total, status) in data.visits.status_counts"
                :key="status"
                class="badge text-bg-light border"
                :data-status="status">
                {{ enumLabel(status) }}: {{ total }}
              </span>
            </div>
            <ul class="list-group list-group-flush">
              <li v-for="visit in data.visits.scheduled" :key="visit.id" class="list-group-item" :data-visit="visit.id">
                <div class="d-flex gap-3">
                  <div class="text-nowrap">
                    <strong>{{ formatTime(visit.starts_at) }}</strong>
                    <small class="d-block text-secondary">до {{ formatTime(visit.ends_at) }}</small>
                  </div>
                  <div class="today-text">
                    <RouterLink :to="`/visits/${visit.id}/edit`">{{ visit.title }}</RouterLink>
                    <small class="d-block text-secondary">
                      {{ [visit.master_name || "Без мастера", visit.device_name].filter(Boolean).join(" · ") }}
                    </small>
                    <span v-if="visit.is_over" class="badge text-bg-warning me-1">Время прошло, отметьте статус</span>
                    <span v-if="visit.has_conflict" class="badge text-bg-danger">Пересечение</span>
                  </div>
                </div>
              </li>
              <li v-if="!data.visits.scheduled.length" class="list-group-item text-center text-secondary py-3">
                {{ data.visits.total ? "Запланированных визитов не осталось." : "На сегодня визитов нет." }}
              </li>
            </ul>
          </section>
        </div>

        <div v-if="sections.length" class="col-lg-6 d-flex flex-column gap-3">
          <section v-for="section in sections" :key="section.key" class="card shadow-sm" :data-section="section.key">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
              <span class="fw-semibold">{{ section.title }}</span>
              <RouterLink v-if="section.total !== null" :to="section.to">Все: {{ section.total }}</RouterLink>
            </div>
            <ul class="list-group list-group-flush">
              <li v-for="row in section.rows" :key="row.id" class="list-group-item today-text">
                <div class="d-flex flex-wrap justify-content-between gap-2">
                  <RouterLink v-if="row.to" :to="row.to">{{ row.name }}</RouterLink>
                  <span v-else>{{ row.name }}</span>
                  <a v-if="row.phone" class="text-nowrap" :href="phoneToTelHref(row.phone)">{{ row.phone }}</a>
                </div>
                <small class="d-block text-secondary">{{ row.details }}</small>
              </li>
              <li v-if="!section.rows.length" class="list-group-item text-center text-secondary py-3">
                {{ section.total === null ? "Раздел пока недоступен: в базе нет его таблиц." : section.empty }}
              </li>
            </ul>
          </section>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import { api } from "../services/api";
import { formatInquiryDate } from "../services/inquiries";
import { enumLabel } from "../services/labels";
import { packageTerm } from "../services/packages";
import { phoneToTelHref } from "../services/phone";
import { formatSalonDateTime, toSalonInput } from "../services/salonTime";

const REFRESH_MS = 60000;

// Layout only: the server leaves out the sections a master may not see.
const isAdmin = window.__ADMIN_USER__?.role === "ADMIN";

const data = ref(null);
const loading = ref(false);
const failed = ref(false);
let timer = null;

const LINKS = {
  inquiries: "/inquiries?status=NEW",
  reservations: "/reservations?status=PENDING",
  expiresSoon: "/packages?state=EXPIRES_SOON",
  usedUnpaid: "/packages?state=USED_UNPAID",
};

const packageRow = (item) => ({
  id: item.id,
  name: item.client_name || `Клиент #${item.client_id}`,
  to: `/clients/${item.client_id}`,
  details: `${item.name} · осталось ${item.remaining_procedures} из ${item.total_procedures} · ${packageTerm(item)}`,
});

// A section missing from the answer is not shown; null means that its tables do not exist yet.
const sections = computed(() => {
  const { inquiries, reservations, packages } = data.value;
  const list = [];

  if (inquiries !== undefined) {
    list.push({
      key: "inquiries",
      title: "Заявки без ответа",
      label: "Новые заявки",
      to: LINKS.inquiries,
      total: inquiries.total,
      empty: "Новых заявок нет.",
      rows: inquiries.items.map((item) => ({
        ...item,
        details: `${item.service_name} · желаемая дата: ${formatInquiryDate(
          item.preferred_date
        )} · поступила ${formatSalonDateTime(item.created_at)}`,
      })),
    });
  }
  if (reservations !== undefined) {
    list.push({
      key: "reservations",
      title: "Резервы ждут подтверждения",
      label: "Новые резервы",
      to: LINKS.reservations,
      total: reservations?.total ?? null,
      empty: "Новых резервов нет.",
      rows: (reservations?.items || []).map((item) => ({
        ...item,
        details: `${item.product_title} × ${item.quantity} · поступил ${formatSalonDateTime(item.created_at)}`,
      })),
    });
  }
  if (packages !== undefined) {
    list.push(
      {
        key: "packages-expiring",
        title: "Пакеты скоро истекают",
        label: "Пакеты истекают",
        to: LINKS.expiresSoon,
        total: packages.expires_soon.total,
        empty: "Истекающих пакетов нет.",
        rows: packages.expires_soon.items.map(packageRow),
      },
      {
        key: "packages-unpaid",
        title: "Пакеты используются без оплаты",
        label: "Пакеты без оплаты",
        to: LINKS.usedUnpaid,
        total: packages.used_unpaid.total,
        empty: "Неоплаченных использованных пакетов нет.",
        rows: packages.used_unpaid.items.map(packageRow),
      }
    );
  }

  return list;
});

const cards = computed(() => [
  { key: "visits", label: "Запланировано визитов", total: data.value.visits.scheduled.length, to: "/calendar" },
  ...sections.value,
]);

function formatDay(value) {
  return value.split("-").reverse().join(".");
}

function formatTime(value) {
  return toSalonInput(value).slice(11);
}

async function load() {
  if (loading.value) {
    return;
  }
  loading.value = true;
  try {
    data.value = await api.get("/dashboard", {}, { silent: true });
    failed.value = false;
  } catch {
    failed.value = true;
  } finally {
    loading.value = false;
  }
}

// Keeps "today", the counts and the overdue marks right on a page left open.
function refresh() {
  if (!document.hidden) {
    load();
  }
}

onMounted(() => {
  load();
  timer = setInterval(refresh, REFRESH_MS);
  document.addEventListener("visibilitychange", refresh);
});

onBeforeUnmount(() => {
  clearInterval(timer);
  document.removeEventListener("visibilitychange", refresh);
});
</script>

<style scoped>
.today-text {
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
