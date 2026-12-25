<template>
  <div class="row g-4">
    <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div>
        <h5 class="mb-0">Карточка клиента #{{ clientId || "-" }}</h5>
        <small class="text-secondary">{{ payload.client?.full_name || "-" }}</small>
      </div>
      <div class="d-flex gap-2">
        <RouterLink class="btn btn-outline-secondary" to="/clients">
          <i class="bi bi-arrow-left me-1" />
          К списку
        </RouterLink>
        <button class="btn btn-outline-primary" type="button" :disabled="!canSave" @click="goToNewVisit">
          <i class="bi bi-journal-plus me-1" />
          Новый визит
        </button>
        <button class="btn btn-primary" type="button" :disabled="!canSave" @click="saveClient">
          <i class="bi bi-floppy me-1" />
          Сохранить
        </button>
      </div>
    </div>

    <div v-if="loading" class="col-12 py-5 text-center text-secondary">
      <div class="spinner-border spinner-border-sm me-2" role="status" />
      Загрузка данных клиента...
    </div>

    <div v-else-if="loadError" class="col-12">
      <div class="alert alert-danger" role="alert">
        {{ loadError }}
        <button type="button" class="btn btn-sm btn-outline-danger ms-2" @click="loadClient">Повторить</button>
      </div>
    </div>
    <template v-else-if="loaded">
      <div v-if="payload.client.is_archived" class="col-12">
        <div class="alert alert-secondary mb-0">
          Клиент в архиве. История сохранена; изменения и новые визиты доступны после восстановления.
        </div>
      </div>
      <div class="col-lg-5">
        <h6 class="mb-3">Данные клиента</h6>
        <form class="row g-2" @submit.prevent="saveClient">
          <fieldset class="row g-2 m-0 p-0" :disabled="saving || payload.client.is_archived">
            <div class="col-12">
              <label class="form-label">ФИО</label>
              <input v-model="form.full_name" type="text" class="form-control" required />
            </div>
            <div class="col-12">
              <label class="form-label">Телефон</label>
              <div class="input-group">
                <input v-model="form.phone" type="text" class="form-control" required />
                <a v-if="phoneLink" :href="phoneLink" class="btn btn-outline-success" title="Позвонить клиенту">
                  <i class="bi bi-telephone" />
                </a>
              </div>
            </div>
            <div class="col-md-6">
              <label class="form-label">Дата рождения</label>
              <input v-model="form.birth_date" type="date" class="form-control" />
            </div>
            <div class="col-md-6">
              <label class="form-label">Статус</label>
              <select v-model="form.status" class="form-select" required>
                <option v-for="status in statuses" :key="status" :value="status">
                  {{ enumLabel(status) }}
                </option>
              </select>
              <div class="mt-2">
                <ClientStatusBadge :status="form.status" />
              </div>
            </div>
            <div class="col-12">
              <label class="form-label">Заметки</label>
              <textarea v-model="form.notes" class="form-control" rows="3" />
            </div>
            <div class="col-12">
              <div class="form-check">
                <input
                  id="show-contra-pregnancy"
                  v-model="form.contra_pregnancy"
                  class="form-check-input"
                  type="checkbox" />
                <label class="form-check-label" for="show-contra-pregnancy">Беременность</label>
              </div>
              <div class="form-check">
                <input
                  id="show-contra-allergy"
                  v-model="form.contra_allergy"
                  class="form-check-input"
                  type="checkbox" />
                <label class="form-check-label" for="show-contra-allergy">Аллергия</label>
              </div>
              <div class="form-check">
                <input
                  id="show-contra-skin-damage"
                  v-model="form.contra_skin_damage"
                  class="form-check-input"
                  type="checkbox" />
                <label class="form-check-label" for="show-contra-skin-damage">Повреждение кожи</label>
              </div>
              <div class="form-check">
                <input
                  id="show-contra-varicose"
                  v-model="form.contra_varicose"
                  class="form-check-input"
                  type="checkbox" />
                <label class="form-check-label" for="show-contra-varicose">Варикоз</label>
              </div>
            </div>
            <ClientAcquisitionFields
              v-if="isAdmin"
              id-prefix="client-card"
              :cohort="form.cohort"
              @update:cohort="form.cohort = $event"
              :source="form.acquisition_source"
              @update:source="form.acquisition_source = $event" />
          </fieldset>
          <div v-if="saveError" class="alert alert-danger mt-2 mb-0" role="alert">
            {{ saveError }}
            <button
              v-if="conflict"
              type="button"
              class="btn btn-outline-danger btn-sm d-block mt-2"
              @click="loadClient">
              Загрузить актуальные данные (сбросить черновик)
            </button>
          </div>
        </form>
      </div>

      <div class="col-lg-7">
        <div class="card bg-light border-0">
          <div class="card-body py-3">
            <div class="row g-2 small">
              <div class="col-md-6">
                <div class="text-secondary">Баланс</div>
                <div class="fw-semibold">{{ formatMoney(payload.client?.balance_eur) }} EUR</div>
                <div class="text-secondary">Без оплат пакетов и визитов по ним</div>
                <div v-if="unpaidPackages" class="text-danger fw-semibold" data-test="unpaid">
                  Не оплачено за пакеты: {{ formatMoney(unpaidPackages) }} EUR
                </div>
                <div v-if="canceledUnpaidUses" class="text-danger fw-semibold" data-test="canceled-unpaid">
                  Списано из отменённых неоплаченных пакетов, процедур: {{ canceledUnpaidUses }}
                </div>
              </div>
              <div class="col-md-6">
                <div class="text-secondary">Последний визит</div>
                <div class="fw-semibold">{{ formatSalonDateTime(payload.client?.last_visit_at) }}</div>
              </div>
              <div class="col-md-6">
                <div class="text-secondary">Первый состоявшийся визит</div>
                <div class="fw-semibold">{{ formatSalonDateTime(payload.client?.first_visit_at) }}</div>
              </div>
              <div class="col-md-6">
                <div class="text-secondary">Состоявшихся визитов</div>
                <div class="fw-semibold">{{ payload.client?.arrived_visits_count ?? 0 }}</div>
              </div>
              <div class="col-md-6">
                <div class="text-secondary">Создан</div>
                <div class="fw-semibold">{{ formatDateTime(payload.client?.created_at) }}</div>
              </div>
              <div class="col-md-6">
                <div class="text-secondary">Обновлен</div>
                <div class="fw-semibold">{{ formatDateTime(payload.client?.updated_at) }}</div>
              </div>
            </div>
          </div>
        </div>

        <h6 class="mt-4 mb-2">Пакеты</h6>
        <ClientPackageList :packages="payload.packages" class="border rounded" />
      </div>

      <div v-if="isAdmin" class="col-12">
        <ClientLinkedInquiries
          :items="payload.inquiries"
          :meta="payload.inquiriesMeta"
          paginated
          :busy="historyBusy.inquiries"
          @page="loadHistory('inquiries', $event)" />
      </div>

      <div class="col-lg-6">
        <h6 class="mb-2">Визиты ({{ payload.history?.visits?.total ?? payload.visits.length }})</h6>
        <div class="table-responsive">
          <table class="table table-sm align-middle">
            <thead>
              <tr>
                <th>Начало</th>
                <th>Услуга</th>
                <th>Статус</th>
                <th>Сумма</th>
                <th />
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in payload.visits" :key="item.id">
                <td>{{ formatSalonDateTime(item.starts_at) }}</td>
                <td>{{ item.service?.name || "-" }}</td>
                <td>{{ enumLabel(item.visit_status) }}</td>
                <td>{{ formatMoney(item.price) }}</td>
                <td class="text-end">
                  <RouterLink class="btn btn-sm btn-outline-secondary" :to="`/visits/${item.id}/edit`">
                    <i class="bi bi-pencil-square" />
                  </RouterLink>
                </td>
              </tr>
              <tr v-if="!payload.visits.length">
                <td colspan="5" class="text-center text-secondary py-3">Нет визитов</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="payload.history?.visits" class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <button
            type="button"
            class="btn btn-sm btn-outline-secondary"
            :disabled="historyBusy.visits || payload.history.visits.current_page <= 1"
            @click="loadHistory('visits', payload.history.visits.current_page - 1)">
            Назад
          </button>
          <small class="text-secondary">
            Страница {{ payload.history.visits.current_page }} / {{ payload.history.visits.last_page }} (30 на страницу)
          </small>
          <button
            type="button"
            class="btn btn-sm btn-outline-secondary"
            :disabled="historyBusy.visits || payload.history.visits.current_page >= payload.history.visits.last_page"
            @click="loadHistory('visits', payload.history.visits.current_page + 1)">
            Вперёд
          </button>
        </div>
      </div>

      <div class="col-lg-6">
        <h6 class="mb-2">Платежи ({{ payload.history?.payments?.total ?? payload.payments.length }})</h6>
        <div class="table-responsive">
          <table class="table table-sm align-middle">
            <thead>
              <tr>
                <th>Дата</th>
                <th>Метод</th>
                <th>Сумма</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in payload.payments" :key="item.id">
                <td>{{ formatDateTime(item.paid_at) }}</td>
                <td>{{ enumLabel(item.payment_method) }}</td>
                <td>{{ formatMoney(item.amount) }}</td>
              </tr>
              <tr v-if="!payload.payments.length">
                <td colspan="3" class="text-center text-secondary py-3">Нет платежей</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="payload.history?.payments" class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <button
            type="button"
            class="btn btn-sm btn-outline-secondary"
            :disabled="historyBusy.payments || payload.history.payments.current_page <= 1"
            @click="loadHistory('payments', payload.history.payments.current_page - 1)">
            Назад
          </button>
          <small class="text-secondary">
            Страница {{ payload.history.payments.current_page }} / {{ payload.history.payments.last_page }} (30 на
            страницу)
          </small>
          <button
            type="button"
            class="btn btn-sm btn-outline-secondary"
            :disabled="
              historyBusy.payments || payload.history.payments.current_page >= payload.history.payments.last_page
            "
            @click="loadHistory('payments', payload.history.payments.current_page + 1)">
            Вперёд
          </button>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import ClientLinkedInquiries from "../components/ClientLinkedInquiries.vue";
import ClientPackageList from "../components/ClientPackageList.vue";
import ClientAcquisitionFields from "../components/ClientAcquisitionFields.vue";
import { acquisitionDraft } from "../utils/clientAcquisition";
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from "vue";
import { useRoute, useRouter } from "vue-router";
import ClientStatusBadge from "../components/ClientStatusBadge.vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { enumLabel } from "../services/labels";
import { phoneToTelHref } from "../services/phone";
import { formatSalonDateTime } from "../services/salonTime";
import { createStaleGuard } from "../services/staleGuard";
import { exactClient, listOf, duplicatePhoneMessage, postSavePhoneWarning } from "../utils/clientEditing";

const route = useRoute();
const router = useRouter();

const loading = ref(false);
const saving = ref(false);
const statuses = ref(["NEW", "ACTIVE", "LOST"]);

const payload = reactive({
  client: null,
  visits: [],
  payments: [],
  packages: [],
  history: null,
  inquiries: [],
  inquiriesMeta: null,
});

const isAdmin = window.__ADMIN_USER__?.role === "ADMIN";
const form = reactive(getDefaultForm());

const clientId = computed(() => Number(route.params.id));
const guard = createStaleGuard(() => (route.name === "client-show" ? clientId.value : null));
const loadError = ref("");
const saveError = ref("");
const conflict = ref(false);
const historyBusy = reactive({ visits: false, payments: false, inquiries: false });
const loaded = computed(() => !!payload.client && Number(payload.client.id) === clientId.value && !!form.revision);
const canSave = computed(
  () => loaded.value && !payload.client.is_archived && !loading.value && !saving.value && !conflict.value
);
const unpaidPackages = computed(() =>
  payload.packages
    .filter((item) => item.payment_state === "UNPAID" && item.current_status !== "CANCELED")
    .reduce((sum, item) => sum + item.purchased_amount, 0)
);
// Held visits that neither the package nor the balance shows as owed. The sum is not known, so none is stated.
const canceledUnpaidUses = computed(() =>
  payload.packages
    .filter((item) => item.payment_state === "UNPAID" && item.current_status === "CANCELED")
    .reduce((sum, item) => sum + item.deducted_by_visits, 0)
);
const phoneLink = computed(() => phoneToTelHref(form.phone));

function getDefaultForm() {
  return {
    revision: null,
    ...acquisitionDraft(isAdmin),
    full_name: "",
    phone: "",
    birth_date: "",
    status: "NEW",
    notes: "",
    contra_pregnancy: false,
    contra_allergy: false,
    contra_skin_damage: false,
    contra_varicose: false,
  };
}

function mapClientToForm(client) {
  const contraindications = client?.contraindications || {};

  Object.assign(form, {
    revision: client?.revision || null,
    ...acquisitionDraft(isAdmin, client),
    full_name: client?.full_name || "",
    phone: client?.phone || "",
    birth_date: client?.birth_date || "",
    status: client?.status || statuses.value[0] || "NEW",
    notes: client?.notes || "",
    contra_pregnancy: Boolean(contraindications.pregnancy),
    contra_allergy: Boolean(contraindications.allergy),
    contra_skin_damage: Boolean(contraindications.skin_damage),
    contra_varicose: Boolean(contraindications.varicose),
  });
}

function formatMoney(value) {
  return Number(value || 0).toFixed(2);
}

function formatDateTime(value) {
  if (!value) {
    return "-";
  }

  return new Date(value).toLocaleString("ru-RU");
}

async function loadMeta() {
  const response = await api.get("/meta");
  statuses.value = response.enums?.client_statuses || statuses.value;
}

function resetCard() {
  payload.client = null;
  payload.visits = [];
  payload.payments = [];
  payload.packages = [];
  payload.history = null;
  payload.inquiries = [];
  payload.inquiriesMeta = null;
  Object.assign(form, getDefaultForm());
  historyBusy.visits = false;
  historyBusy.payments = false;
  historyBusy.inquiries = false;
}
async function loadClient() {
  guard.next();
  resetCard();
  loadError.value = "";
  saveError.value = "";
  conflict.value = false;
  saving.value = false;
  loading.value = true;
  const id = clientId.value;
  const current = guard.capture();
  if (!Number.isInteger(id) || id <= 0 || route.name !== "client-show") {
    if (route.name === "client-show") {
      loadError.value = "Неверный номер клиента.";
    }
    loading.value = false;
    return;
  }

  try {
    const response = await api.get(`/clients/${id}`, {}, { silent: true });
    if (!current()) {
      return;
    }
    const client = exactClient(response, id);
    if (!client) {
      throw new Error("Wrong client response");
    }
    payload.client = client;
    payload.visits = listOf(response.visits);
    payload.payments = listOf(response.payments);
    payload.packages = listOf(response.packages);
    payload.history = response.history_meta;
    payload.inquiries = listOf(response.linked_inquiries);
    payload.inquiriesMeta = response.inquiries_meta || null;
    mapClientToForm(client);
  } catch {
    if (current()) {
      resetCard();
      loadError.value = "Не удалось загрузить актуальную карточку клиента.";
    }
  } finally {
    if (current()) {
      loading.value = false;
    }
  }
}

async function loadHistory(kind, page) {
  if (!loaded.value || historyBusy[kind]) {
    return;
  }
  const id = clientId.value;
  const current = guard.capture();
  historyBusy[kind] = true;
  try {
    const response = await api.get(`/clients/${id}`, { [`${kind}_page`]: page }, { silent: true });
    if (!current()) {
      return;
    }
    if (kind === "inquiries") {
      if (!exactClient(response, id) || !response.inquiries_meta) {
        throw new Error("Wrong inquiry history response");
      }
      payload.inquiries = listOf(response.linked_inquiries);
      payload.inquiriesMeta = response.inquiries_meta;
      return;
    }
    if (!exactClient(response, id) || !response.history_meta?.[kind]) {
      throw new Error("Wrong history response");
    }
    // Paging must not replace the ordinary edit draft or its optimistic revision.
    payload[kind] = listOf(response[kind]);
    payload.history[kind] = response.history_meta[kind];
  } catch {
    if (current()) {
      pushFlash("Не удалось загрузить историю. Повторите попытку.", "danger");
    }
  } finally {
    if (current()) {
      historyBusy[kind] = false;
    }
  }
}

async function saveClient() {
  if (!canSave.value) {
    return;
  }
  const id = clientId.value;
  const current = guard.capture();
  const draft = { ...form };
  let confirmedMatches = null;
  saving.value = true;
  saveError.value = "";
  try {
    if (draft.phone !== payload.client.phone) {
      confirmedMatches = await api.get(
        "/clients/phone-matches",
        { phone: draft.phone, exclude_id: id },
        { silent: true }
      );
      if (!current()) {
        return;
      }
      const message = duplicatePhoneMessage(confirmedMatches);
      if (message && !window.confirm(message)) {
        return;
      }
    }
    if (!current()) {
      return;
    }
    const response = await api.put(`/clients/${id}`, draft, { silent: true });
    if (!current()) {
      return;
    }
    const client = exactClient(response, id);
    if (!client) {
      conflict.value = true;
      saveError.value = "Ответ не соответствует открытой карточке. Загрузите актуальные данные.";
      return;
    }
    payload.client = client;
    mapClientToForm(client);
    const warning = postSavePhoneWarning(response, confirmedMatches);
    if (warning) {
      pushFlash(warning, "warning", 7000);
    }
    pushFlash("Клиент обновлен");
  } catch (error) {
    if (current()) {
      conflict.value = error.response?.status === 409 || error.response?.status === 404;
      saveError.value = conflict.value
        ? "Карточка изменилась или недоступна. Ваш черновик сохранён."
        : error.response?.data?.message || "Не удалось проверить номер или сохранить карточку. Повторите попытку.";
    }
  } finally {
    if (current()) {
      saving.value = false;
    }
  }
}

function goToNewVisit() {
  const id = clientId.value;

  if (!canSave.value) {
    return;
  }

  router.push({
    path: "/visits/new",
    query: { client_id: String(id) },
  });
}

watch(() => route.params.id, loadClient, { immediate: true, flush: "sync" });
onMounted(() => {
  loadMeta().catch(() => {});
});
onBeforeUnmount(() => guard.next());
</script>
