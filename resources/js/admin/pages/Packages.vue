<template>
  <div v-if="!isAdmin" class="alert alert-info">
    Пакетами управляет администратор. Списать процедуру можно в визите: статус «Пришел» и отметка о списании.
  </div>
  <div v-else class="row g-4">
    <div class="col-12">
      <div class="card shadow-sm">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span class="fw-semibold">Пакеты клиентов</span>
          <div class="d-flex align-items-center gap-3">
            <small class="text-secondary">Всего: {{ packages.meta?.total ?? 0 }}</small>
            <button class="btn btn-success btn-sm" type="button" @click="assignModal.open()">
              <i class="bi bi-plus-circle me-1" />
              Назначить пакет
            </button>
          </div>
        </div>
        <div class="card-body border-bottom">
          <form class="row g-2 align-items-end" @submit.prevent="loadPackages(1)">
            <div class="col-md-5">
              <label class="form-label" for="packages-search">Поиск</label>
              <input
                id="packages-search"
                v-model="filters.search"
                type="search"
                class="form-control"
                placeholder="Клиент, телефон или название" />
            </div>
            <div class="col-md-3">
              <label class="form-label" for="packages-state">Состояние</label>
              <select id="packages-state" v-model="filters.state" class="form-select" @change="setState(state)">
                <option value="">Все</option>
                <option v-for="(label, value) in stateFilters" :key="value" :value="value">{{ label }}</option>
              </select>
            </div>
            <div class="col-md-4 d-flex gap-2">
              <button class="btn btn-primary" type="submit">
                <i class="bi bi-search me-1" />
                Найти
              </button>
              <button class="btn btn-outline-secondary" type="button" @click="resetFilters">Сброс</button>
            </div>
          </form>
        </div>
        <div v-if="packages.failed" class="card-body">
          <div class="alert alert-danger mb-0" role="alert">
            Не удалось загрузить пакеты.
            <button type="button" class="btn btn-sm btn-outline-danger ms-2" @click="loadPackages()">Повторить</button>
          </div>
        </div>
        <ClientPackageList
          v-else
          :packages="packages.items"
          show-client
          :empty-text="packages.loading ? 'Загрузка…' : 'Пакетов не найдено'">
          <template #actions="{ item }">
            <template v-if="item.payment_state === 'UNPAID' && item.current_status !== 'CANCELED'">
              <small v-if="item.client?.is_archived" class="text-secondary">
                Восстановите клиента из архива, чтобы принять оплату
              </small>
              <button v-else type="button" class="btn btn-sm btn-success" @click="paymentModal.open(item)">
                Принять оплату
              </button>
            </template>
            <button type="button" class="btn btn-sm btn-outline-primary" @click="editModal.open(item)">Изменить</button>
          </template>
        </ClientPackageList>
        <div class="card-footer" v-if="packages.meta?.last_page > 1">
          <PagerBar :meta="packages.meta" :busy="packages.loading" @page="loadPackages" />
        </div>
      </div>
    </div>

    <div class="col-12">
      <div class="card shadow-sm">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span class="fw-semibold">Шаблоны</span>
          <div class="d-flex flex-wrap align-items-center gap-2">
            <select
              v-model="templateActive"
              class="form-select form-select-sm w-auto"
              aria-label="Какие шаблоны показать"
              @change="loadTemplates(1)">
              <option value="">Все шаблоны</option>
              <option value="1">Действующие</option>
              <option value="0">Отключённые</option>
            </select>
            <button class="btn btn-success btn-sm" type="button" @click="templateModal.open()">
              <i class="bi bi-plus-circle me-1" />
              Создать шаблон
            </button>
          </div>
        </div>
        <div v-if="templates.failed" class="card-body">
          <div class="alert alert-danger mb-0" role="alert">
            Не удалось загрузить шаблоны.
            <button type="button" class="btn btn-sm btn-outline-danger ms-2" @click="loadTemplates()">Повторить</button>
          </div>
        </div>
        <ul v-else class="list-group list-group-flush">
          <li
            v-for="item in templates.items"
            :key="item.id"
            class="list-group-item d-flex flex-wrap justify-content-between align-items-start gap-2"
            :data-template="item.id">
            <div class="template-main">
              <div>
                {{ item.name }}
                <span v-if="!item.is_active" class="badge text-bg-secondary ms-1">Отключён</span>
              </div>
              <small class="d-block text-secondary">
                {{ item.service ? `Услуга: ${item.service.name}` : "Старый шаблон без услуги" }} · процедур:
                {{ item.procedure_count }} · {{ formatMoney(item.price) }} EUR · {{ item.duration_days }} дн. ·
                назначено: {{ item.client_packages_count }}
              </small>
              <small v-if="item.description" class="d-block text-secondary">{{ item.description }}</small>
            </div>
            <div class="d-flex gap-2 ms-auto">
              <button type="button" class="btn btn-sm btn-outline-primary" @click="templateModal.open(item)">
                Изменить
              </button>
              <button
                type="button"
                class="btn btn-sm btn-outline-secondary"
                :disabled="toggling"
                @click="toggleTemplate(item)">
                {{ item.is_active ? "Отключить" : "Включить" }}
              </button>
            </div>
          </li>
          <li v-if="!templates.items.length" class="list-group-item text-center text-secondary py-3">
            {{ templates.loading ? "Загрузка…" : "Шаблонов нет" }}
          </li>
        </ul>
        <div class="card-footer" v-if="templates.meta?.last_page > 1">
          <PagerBar :meta="templates.meta" :busy="templates.loading" @page="loadTemplates" />
        </div>
      </div>
    </div>

    <PackageTemplateModal ref="templateModal" :services="services" @saved="loadTemplates()" />
    <PackageAssignModal ref="assignModal" :services="services" @saved="reloadAll" />
    <PackageEditModal ref="editModal" @saved="loadPackages()" />
    <PackagePaymentModal ref="paymentModal" @saved="loadPackages()" />
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from "vue";
import ClientPackageList from "../components/ClientPackageList.vue";
import PackageAssignModal from "../components/PackageAssignModal.vue";
import PackageEditModal from "../components/PackageEditModal.vue";
import PackagePaymentModal from "../components/PackagePaymentModal.vue";
import PackageTemplateModal from "../components/PackageTemplateModal.vue";
import PagerBar from "../components/PagerBar.vue";
import { useQueryFilter } from "../composables/useQueryFilter";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { PACKAGE_STATES } from "../services/packages";

const templateModal = ref(null);
const assignModal = ref(null);
const editModal = ref(null);
const paymentModal = ref(null);

// Convenience only: the server refuses a master.
const isAdmin = window.__ADMIN_USER__?.role === "ADMIN";

const services = ref([]);
const stateFilters = {
  ...Object.fromEntries(Object.entries(PACKAGE_STATES).map(([value, state]) => [value, state.label])),
  USED_UNPAID: "Использован, не оплачен",
};
const { value: state, set: setState } = useQueryFilter("state", Object.keys(stateFilters), () => {
  // A master has no list here.
  if (isAdmin) {
    loadPackages(1);
  }
});
const filters = reactive({ search: "", state });
const templateActive = ref("");
const toggling = ref(false);
const packages = reactive(emptyList());
const templates = reactive(emptyList());

function emptyList() {
  return { items: [], meta: null, loading: false, failed: false, request: 0 };
}

function formatMoney(value) {
  return Number(value || 0).toFixed(2);
}

// Only the latest answer is shown: a slow one for the previous filter must not replace it.
async function loadList(list, url, params, page) {
  const request = ++list.request;
  list.loading = true;
  list.failed = false;
  try {
    const response = await api.get(url, { ...params, page, per_page: 20 }, { silent: true });
    if (request === list.request) {
      list.items = response.data || [];
      list.meta = response.meta || null;
    }
  } catch {
    if (request === list.request) {
      list.failed = true;
    }
  } finally {
    if (request === list.request) {
      list.loading = false;
    }
  }
}

function loadPackages(page = packages.meta?.current_page || 1) {
  return loadList(packages, "/client-packages", { ...filters }, page);
}

function loadTemplates(page = templates.meta?.current_page || 1) {
  return loadList(templates, "/package-templates", { active: templateActive.value }, page);
}

function reloadAll() {
  loadPackages(1);
  loadTemplates();
}

function resetFilters() {
  filters.search = "";
  setState("");
}

async function toggleTemplate(item) {
  toggling.value = true;
  try {
    await api.put(`/package-templates/${item.id}`, {
      name: item.name,
      service_id: item.service_id,
      procedure_count: item.procedure_count,
      price: item.price,
      duration_days: item.duration_days,
      description: item.description,
      is_active: !item.is_active,
      revision: item.revision,
    });
    pushFlash(item.is_active ? "Шаблон отключён. Назначенные пакеты продолжают действовать." : "Шаблон включён");
  } catch {
    // The API client has already shown the error.
  } finally {
    toggling.value = false;
  }
  await loadTemplates();
}

onMounted(() => {
  if (!isAdmin) {
    return;
  }
  reloadAll();
  api
    .get("/meta")
    .then((response) => (services.value = response.services || []))
    .catch(() => {});
});
</script>

<style scoped>
.template-main {
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
