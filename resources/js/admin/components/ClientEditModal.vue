<template>
  <BaseModal
    id="client-edit-modal"
    title="Редактирование клиента"
    size="xl"
    static-backdrop
    ref="modalRef"
    @closed="handleModalClosed">
    <div v-if="loading" class="py-5 text-center text-secondary">
      <div class="spinner-border spinner-border-sm me-2" role="status" />
      Загрузка данных клиента...
    </div>

    <div v-else-if="loadError" class="alert alert-danger" role="alert">
      {{ loadError }}
      <button class="btn btn-sm btn-outline-danger ms-2" type="button" @click="loadClient(selectedClientId)">
        Повторить
      </button>
    </div>
    <div v-else-if="!loaded" class="text-secondary">Клиент не выбран.</div>

    <div v-else class="row g-4">
      <div v-if="payload.client.is_archived" class="col-12">
        <div class="alert alert-secondary mb-0">
          Клиент в архиве. История доступна для просмотра. Для записи восстановите карточку.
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
                <input id="contra_pregnancy" v-model="form.contra_pregnancy" class="form-check-input" type="checkbox" />
                <label class="form-check-label" for="contra_pregnancy">Беременность</label>
              </div>
              <div class="form-check">
                <input id="contra_allergy" v-model="form.contra_allergy" class="form-check-input" type="checkbox" />
                <label class="form-check-label" for="contra_allergy">Аллергия</label>
              </div>
              <div class="form-check">
                <input
                  id="contra_skin_damage"
                  v-model="form.contra_skin_damage"
                  class="form-check-input"
                  type="checkbox" />
                <label class="form-check-label" for="contra_skin_damage">Повреждение кожи</label>
              </div>
              <div class="form-check">
                <input id="contra_varicose" v-model="form.contra_varicose" class="form-check-input" type="checkbox" />
                <label class="form-check-label" for="contra_varicose">Варикоз</label>
              </div>
            </div>
            <ClientAcquisitionFields
              v-if="isAdmin"
              id-prefix="client-modal"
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
              @click="loadClient(selectedClientId)">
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
        <div class="table-responsive">
          <table class="table table-sm align-middle">
            <thead>
              <tr>
                <th>Название</th>
                <th>Осталось</th>
                <th>До</th>
                <th>Статус</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in payload.packages" :key="item.id">
                <td>{{ item.name }}</td>
                <td>{{ item.remaining_procedures }} / {{ item.total_procedures }}</td>
                <td>{{ formatDateTime(item.expires_at) }}</td>
                <td>{{ enumLabel(item.status) }}</td>
              </tr>
              <tr v-if="!payload.packages.length">
                <td colspan="4" class="text-center text-secondary py-3">Нет пакетов</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-if="isAdmin" class="col-12">
        <ClientLinkedInquiries :items="payload.inquiries" :meta="payload.inquiriesMeta" />
      </div>

      <div class="col-lg-6">
        <h6 class="mb-2">
          Визиты — последние {{ payload.visits.length }} из
          {{ payload.history?.visits?.total ?? payload.visits.length }}
        </h6>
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
      </div>

      <div class="col-lg-6">
        <h6 class="mb-2">
          Платежи — последние {{ payload.payments.length }} из
          {{ payload.history?.payments?.total ?? payload.payments.length }}
        </h6>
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
      </div>
    </div>

    <template #footer>
      <button class="btn btn-outline-secondary" type="button" :disabled="!loaded || saving" @click="goToFullCard">
        Полная история
      </button>
      <button class="btn btn-outline-primary" type="button" :disabled="!canSave" @click="goToNewVisit">
        <i class="bi bi-journal-plus me-1" />
        Новый визит
      </button>
      <button class="btn btn-outline-secondary" type="button" :disabled="saving" @click="close">Закрыть</button>
      <button class="btn btn-primary" type="button" :disabled="!canSave" @click="saveClient">
        <i class="bi bi-floppy me-1" />
        Сохранить
      </button>
    </template>
  </BaseModal>
</template>

<script setup>
import ClientLinkedInquiries from "./ClientLinkedInquiries.vue";
import ClientAcquisitionFields from "./ClientAcquisitionFields.vue";
import { acquisitionDraft } from "../utils/clientAcquisition";
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue";
import { useRouter } from "vue-router";
import BaseModal from "./BaseModal.vue";
import ClientStatusBadge from "./ClientStatusBadge.vue";
import { api } from "../services/api";
import { eventBus, events } from "../services/eventBus";
import { pushFlash } from "../services/flash";
import { enumLabel } from "../services/labels";
import { phoneToTelHref } from "../services/phone";
import { formatSalonDateTime } from "../services/salonTime";
import { createStaleGuard } from "../services/staleGuard";
import { exactClient, listOf, duplicatePhoneMessage, postSavePhoneWarning } from "../utils/clientEditing";

const props = defineProps({
  statuses: {
    type: Array,
    default: () => [],
  },
});

const emit = defineEmits(["updated"]);

const router = useRouter();
const modalRef = ref(null);
const loading = ref(false);
const saving = ref(false);
const selectedClientId = ref(null);
let pendingVisitClientId = null;
let pendingFullCardId = null;
const guard = createStaleGuard(() => selectedClientId.value);
const loadError = ref("");
const saveError = ref("");
const conflict = ref(false);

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
const phoneLink = computed(() => phoneToTelHref(form.phone));
const loaded = computed(
  () => !!payload.client && Number(payload.client.id) === selectedClientId.value && !!form.revision
);
const canSave = computed(
  () =>
    loaded.value &&
    !payload.client.is_archived &&
    !loading.value &&
    !saving.value &&
    !conflict.value &&
    !!modalRef.value?.visible
);

function getDefaultForm() {
  return {
    revision: null,
    ...acquisitionDraft(isAdmin),
    full_name: "",
    phone: "",
    birth_date: "",
    status: props.statuses[0] || "NEW",
    notes: "",
    contra_pregnancy: false,
    contra_allergy: false,
    contra_skin_damage: false,
    contra_varicose: false,
  };
}

function resetForm() {
  Object.assign(form, getDefaultForm());
}

function resetPayload() {
  payload.client = null;
  payload.visits = [];
  payload.payments = [];
  payload.packages = [];
  payload.history = null;
  payload.inquiries = [];
  payload.inquiriesMeta = null;
}

function mapClientToForm(client) {
  const contraindications = client?.contraindications || {};

  Object.assign(form, {
    revision: client?.revision || null,
    ...acquisitionDraft(isAdmin, client),
    full_name: client?.full_name || "",
    phone: client?.phone || "",
    birth_date: client?.birth_date || "",
    status: client?.status || props.statuses[0] || "NEW",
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

async function loadClient(clientId) {
  if (!clientId || selectedClientId.value !== clientId) {
    return;
  }
  guard.next();
  const current = guard.capture();
  resetForm();
  resetPayload();
  loadError.value = "";
  saveError.value = "";
  conflict.value = false;
  saving.value = false;
  loading.value = true;
  try {
    const response = await api.get(`/clients/${clientId}`, {}, { silent: true });
    if (!current() || !modalRef.value?.visible) {
      return;
    }
    const client = exactClient(response, clientId);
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
      loadError.value = "Не удалось загрузить актуальную карточку клиента.";
      resetForm();
      resetPayload();
    }
  } finally {
    if (current()) {
      loading.value = false;
    }
  }
}

function open(clientId) {
  pendingVisitClientId = null;
  pendingFullCardId = null;
  selectedClientId.value = clientId;
  modalRef.value?.open();
  loadClient(clientId);
}

function close() {
  guard.next();
  modalRef.value?.close();
}

function handleOpenEvent(eventPayload) {
  const clientId = Number(eventPayload?.clientId ?? eventPayload);

  if (!Number.isInteger(clientId) || clientId <= 0) {
    return;
  }

  open(clientId);
}

async function saveClient() {
  if (!canSave.value) {
    return;
  }

  const id = selectedClientId.value;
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
      if (!current() || !modalRef.value?.visible) {
        return;
      }
      const message = duplicatePhoneMessage(confirmedMatches);
      if (message && !window.confirm(message)) {
        return;
      }
    }
    if (!current() || !modalRef.value?.visible) {
      return;
    }
    const response = await api.put(`/clients/${id}`, draft, { silent: true });
    if (!current() || !modalRef.value?.visible) {
      return;
    }
    const client = exactClient(response, id);
    if (!client) {
      conflict.value = true;
      saveError.value = "Ответ не соответствует открытой карточке. Загрузите актуальные данные.";
      return;
    }
    payload.client = client;
    pushFlash("Клиент обновлен");
    const warning = postSavePhoneWarning(response, confirmedMatches);
    if (warning) {
      pushFlash(warning, "warning", 7000);
    }
    emit("updated");
    close();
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
  if (!canSave.value) {
    return;
  }

  // Leave only after Bootstrap has hidden the modal (handleModalClosed): navigating away during the hide
  // transition unmounts the page mid-animation and leaves <body> scroll-locked ("modal-open").
  pendingVisitClientId = selectedClientId.value;
  close();
}

function goToFullCard() {
  if (!loaded.value || saving.value) {
    return;
  }
  pendingFullCardId = selectedClientId.value;
  close();
}

function handleModalClosed() {
  guard.next();
  selectedClientId.value = null;
  loading.value = false;
  saving.value = false;
  conflict.value = false;
  resetForm();
  resetPayload();

  if (pendingVisitClientId !== null) {
    const clientId = pendingVisitClientId;
    pendingVisitClientId = null;
    router.push({ path: "/visits/new", query: { client_id: String(clientId) } });
  } else if (pendingFullCardId !== null) {
    const clientId = pendingFullCardId;
    pendingFullCardId = null;
    router.push(`/clients/${clientId}`);
  }
}

onMounted(() => {
  eventBus.$on(events.SHOW_CLIENT_EDIT_MODAL, handleOpenEvent);
});

onBeforeUnmount(() => {
  guard.next();
  eventBus.$off(events.SHOW_CLIENT_EDIT_MODAL, handleOpenEvent);
});
</script>
