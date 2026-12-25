<template>
  <BaseModal id="package-assign-modal" ref="modalRef" title="Назначить пакет клиенту" size="lg" static-backdrop>
    <form id="package-assign-form" @submit.prevent="save()">
      <fieldset class="row g-2 m-0 p-0" :disabled="intent.saving || intent.unknown">
        <div class="col-12">
          <label class="form-label" for="assign-client">Клиент</label>
          <div v-if="client" class="d-flex flex-wrap align-items-center gap-2">
            <strong>{{ client.full_name }}</strong>
            <span class="text-secondary">{{ client.phone }}</span>
            <button type="button" class="btn btn-sm btn-outline-secondary" @click="clearClient">Выбрать другого</button>
          </div>
          <template v-else>
            <input
              id="assign-client"
              v-model="search"
              type="search"
              class="form-control"
              placeholder="Имя или телефон"
              autocomplete="off" />
            <div class="list-group mt-1">
              <button
                v-for="item in found"
                :key="item.id"
                type="button"
                class="list-group-item list-group-item-action"
                @click="client = item">
                {{ item.full_name }}
                <small class="text-secondary">{{ item.phone }}</small>
              </button>
            </div>
            <div class="form-text">{{ searchHint }}</div>
          </template>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="assign-template">Шаблон</label>
          <select id="assign-template" v-model="form.package_template_id" class="form-select" @change="applyTemplate">
            <option :value="null">Без шаблона</option>
            <option v-for="item in templates" :key="item.id" :value="item.id">{{ item.name }}</option>
          </select>
          <div v-if="template" class="form-text">Только на услугу: {{ template.service?.name }}.</div>
        </div>
        <div v-if="!template" class="col-md-6">
          <label class="form-label" for="assign-service">Услуга</label>
          <select id="assign-service" v-model="form.service_id" class="form-select" required>
            <option value="">Выберите услугу</option>
            <option v-for="item in services" :key="item.id" :value="item.id">{{ item.name }}</option>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="assign-name">Название</label>
          <input id="assign-name" v-model="form.name" type="text" maxlength="255" class="form-control" required />
        </div>
        <div class="col-6 col-md-3">
          <label class="form-label" for="assign-total">Всего процедур</label>
          <input
            id="assign-total"
            v-model.number="form.total_procedures"
            type="number"
            min="1"
            class="form-control"
            required />
        </div>
        <div class="col-6 col-md-3">
          <label class="form-label" for="assign-remaining">Осталось</label>
          <input
            id="assign-remaining"
            v-model.number="form.remaining_procedures"
            type="number"
            min="1"
            :max="form.total_procedures || 1"
            class="form-control"
            required />
        </div>
        <div class="col-md-6">
          <label class="form-label" for="assign-amount">Сумма пакета, EUR</label>
          <input
            id="assign-amount"
            v-model.number="form.purchased_amount"
            type="number"
            min="0"
            step="0.01"
            class="form-control"
            required />
          <div class="form-text">Пакет будет «Не оплачен», пока вы не нажмёте «Принять оплату» в списке.</div>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="assign-purchased">Дата покупки</label>
          <input
            id="assign-purchased"
            v-model="form.purchased_on"
            type="date"
            class="form-control"
            :max="salonToday()"
            required />
          <div v-if="template" class="form-text" data-test="term">
            Действует до {{ templateTerm }} включительно: {{ template.duration_days }} дн. с даты покупки.
          </div>
        </div>
        <div v-if="!template" class="col-md-6">
          <label class="form-label" for="assign-expires">Действует до (время салона)</label>
          <input id="assign-expires" v-model="form.expires_at" type="datetime-local" class="form-control" />
          <div class="form-text">Пустое поле — без срока.</div>
        </div>
      </fieldset>
      <div v-if="intent.unknown && !intent.saving" class="alert alert-warning mt-3 mb-0" role="alert">
        Неизвестно, назначен ли пакет. {{ unknownReason }} Нажмите «Повторить»: если он уже назначен, второй не
        появится.
        <button type="button" class="btn btn-sm btn-outline-dark d-block mt-2" @click="acknowledge">
          Проверю по списку, сбросить форму
        </button>
      </div>
    </form>
    <template #footer="{ close }">
      <button type="button" class="btn btn-outline-secondary" :disabled="intent.saving" @click="close">Закрыть</button>
      <button type="submit" form="package-assign-form" class="btn btn-success" :disabled="intent.saving || !client">
        {{ intent.unknown ? "Повторить" : "Назначить пакет" }}
      </button>
    </template>
  </BaseModal>
</template>

<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from "vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { ledgerIntent, saveLedgerIntent } from "../services/ledgerIntent";
import { lastValidDay } from "../services/packages";
import { loadAllPages } from "../services/pages";
import { salonInputToUtcIso, salonToday } from "../services/salonTime";
import BaseModal from "./BaseModal.vue";

defineProps({ services: { type: Array, required: true } });
const emit = defineEmits(["saved"]);

const modalRef = ref(null);
const templates = ref([]);
const client = ref(null);
const search = ref("");
const found = ref([]);
const searchHint = ref("");
const intent = reactive(ledgerIntent());
const unknownReason = ref("");
const form = reactive({});

const template = computed(() => templates.value.find((item) => item.id === form.package_template_id) || null);

const templateTerm = computed(() => lastValidDay(form.purchased_on, template.value?.duration_days));

let searchTimer = null;
let searchRequest = 0;

watch(search, (value) => {
  clearTimeout(searchTimer);
  const request = ++searchRequest;
  const text = value.trim();
  found.value = [];
  searchHint.value = text ? "Поиск…" : "";
  if (!text) {
    return;
  }
  searchTimer = setTimeout(async () => {
    try {
      const response = await api.get("/clients", { search: text, per_page: 10 }, { silent: true });
      if (request === searchRequest) {
        found.value = response.data || [];
        searchHint.value = found.value.length
          ? response.meta?.total > found.value.length
            ? "Показаны первые 10. Уточните запрос."
            : ""
          : "Клиент не найден.";
      }
    } catch {
      if (request === searchRequest) {
        searchHint.value = "Не удалось выполнить поиск. Измените запрос и попробуйте снова.";
      }
    }
  }, 300);
});
onBeforeUnmount(() => clearTimeout(searchTimer));

function clearClient() {
  client.value = null;
  search.value = "";
}

function reset() {
  clearClient();
  Object.assign(form, {
    package_template_id: null,
    service_id: "",
    purchased_on: salonToday(),
    name: "",
    total_procedures: 10,
    remaining_procedures: 10,
    purchased_amount: 0,
    expires_at: "",
  });
}

function acknowledge() {
  Object.assign(intent, ledgerIntent());
  reset();
  modalRef.value.close();
  emit("saved");
}

function open() {
  // An assignment with an unknown result is finished first, with the same key.
  if (!intent.unknown) {
    reset();
  }
  modalRef.value.open();
  loadAllPages(api.get, "/package-templates", { active: 1 })
    // An old template without a service can no longer be sold.
    .then((items) => (templates.value = items.filter((item) => item.service_id)))
    .catch(() => {});
}

function applyTemplate() {
  if (!template.value) {
    return;
  }
  // Both come from the template on the server.
  form.service_id = "";
  form.expires_at = "";
  form.name = template.value.name;
  form.total_procedures = template.value.procedure_count;
  form.remaining_procedures = template.value.procedure_count;
  form.purchased_amount = template.value.price;
}

async function save(allowDuplicate = false) {
  const expiresAt = form.expires_at ? salonInputToUtcIso(form.expires_at) : null;
  if (form.expires_at && !expiresAt) {
    pushFlash("Такого времени нет: в эту ночь часы переводят вперёд. Выберите другое время.", "danger", 5000);
    return;
  }

  let failure = null;
  const result = await saveLedgerIntent(
    intent,
    { ...form, client_id: client.value.id, expires_at: expiresAt, allow_duplicate: allowDuplicate },
    (body) =>
      api.post("/client-packages", body, { silent: true }).catch((error) => {
        failure = error;
        throw error;
      })
  );

  if (result === "saved") {
    pushFlash("Пакет назначен клиенту");
    modalRef.value?.close();
    emit("saved");
  } else if (result === "unknown") {
    unknownReason.value = failure?.response?.data?.message || "Ответ сервера не получен.";
  } else if (result === "failed") {
    const data = failure.response.data;
    const duplicate = data?.errors?.allow_duplicate?.[0];
    if (!duplicate) {
      pushFlash(data?.message || "Не удалось назначить пакет.", "danger", 5000);
    } else if (window.confirm(`${duplicate}\n\nНазначить ещё один такой же пакет?`)) {
      await save(true);
    }
  }
}

defineExpose({ open });
</script>
