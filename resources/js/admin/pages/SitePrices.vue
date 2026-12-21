<template>
  <div class="row g-4">
    <div v-if="!blocked" class="col-12">
      <div class="alert alert-light border mb-0 small">
        Эти позиции и цены показываются на сайте в разделе «Cenník» и в форме заявки. Уже пришедшие заявки сохраняют
        сумму на момент отправки. Позицию нельзя удалить — снимите «На сайте», чтобы скрыть её.
      </div>
    </div>

    <div v-if="unavailable" class="col-12">
      <div
        class="alert alert-warning mb-0 d-flex flex-wrap align-items-center justify-content-between gap-2"
        role="alert">
        <span>{{ unavailable }}</span>
        <button class="btn btn-sm btn-outline-dark" type="button" :disabled="loading" @click="load">
          Проверить снова
        </button>
      </div>
    </div>

    <div v-if="error" class="col-12">
      <div class="alert alert-danger mb-0" role="alert">{{ error }}</div>
    </div>

    <div v-if="!blocked" class="col-xl-4">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Добавить позицию</div>
        <div class="card-body">
          <form class="row g-2" novalidate @submit.prevent="createItem">
            <div class="col-12">
              <label class="form-label" for="site-price-new-service">Услуга</label>
              <select
                id="site-price-new-service"
                v-model="newItem.service_id"
                class="form-select"
                :class="{ 'is-invalid': newErrors.service_id }"
                required>
                <option value="" disabled>Выберите услугу</option>
                <option v-for="service in services" :key="service.id" :value="service.id">{{ service.name }}</option>
              </select>
              <div v-if="newErrors.service_id" class="invalid-feedback">{{ newErrors.service_id }}</div>
            </div>
            <div class="col-12">
              <label class="form-label" for="site-price-new-label">Позиция (как на сайте, по-словацки)</label>
              <input
                id="site-price-new-label"
                v-model="newItem.label"
                type="text"
                maxlength="255"
                class="form-control"
                :class="{ 'is-invalid': newErrors.label }"
                placeholder="Napríklad: Horná pera"
                required />
              <div v-if="newErrors.label" class="invalid-feedback">{{ newErrors.label }}</div>
            </div>
            <div class="col-sm-6">
              <label class="form-label" for="site-price-new-price">Цена, EUR</label>
              <input
                id="site-price-new-price"
                v-model="newItem.price"
                type="text"
                inputmode="decimal"
                autocomplete="off"
                class="form-control"
                :class="{ 'is-invalid': newErrors.price }"
                aria-describedby="site-price-new-price-hint"
                required />
              <div v-if="newErrors.price" class="invalid-feedback">{{ newErrors.price }}</div>
              <div id="site-price-new-price-hint" class="form-text">Например: 45 или 45,50</div>
            </div>
            <div class="col-sm-6">
              <label class="form-label" for="site-price-new-order">Порядок</label>
              <input
                id="site-price-new-order"
                v-model="newItem.sort_order"
                type="number"
                min="0"
                step="1"
                class="form-control"
                :class="{ 'is-invalid': newErrors.sort_order }"
                aria-describedby="site-price-new-order-hint" />
              <div v-if="newErrors.sort_order" class="invalid-feedback">{{ newErrors.sort_order }}</div>
              <div id="site-price-new-order-hint" class="form-text">Пусто — в конец списка</div>
            </div>
            <div class="col-12">
              <div class="form-check">
                <input id="site-price-new-visible" v-model="newItem.visible" type="checkbox" class="form-check-input" />
                <label class="form-check-label" for="site-price-new-visible">Показывать на сайте</label>
              </div>
            </div>
            <div class="col-12">
              <button class="btn btn-success" type="submit" :disabled="creating || !loaded">
                <span v-if="creating" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                Добавить позицию
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div v-if="!blocked" class="col-xl-8">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span>Цены на сайте</span>
          <button class="btn btn-sm btn-outline-secondary" type="button" :disabled="loading || blocked" @click="load">
            <span v-if="loading" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
            <i v-else class="bi bi-arrow-clockwise me-1" />
            Обновить
          </button>
        </div>

        <div v-if="!loaded" class="card-body text-center text-secondary">
          {{ loading ? "Загрузка…" : "Данные не загружены." }}
        </div>

        <div v-else class="table-responsive position-relative">
          <table class="table align-middle mb-0 site-prices-table">
            <thead>
              <tr>
                <th>Позиция</th>
                <th class="col-price">Цена, EUR</th>
                <th class="col-order">Порядок</th>
                <th class="text-center">На сайте</th>
                <th><span class="visually-hidden">Действия</span></th>
              </tr>
            </thead>
            <tbody v-for="group in groups" :key="group.id">
              <tr class="table-light">
                <th colspan="5" scope="rowgroup">
                  <div class="d-flex flex-wrap justify-content-between gap-2">
                    <span>{{ group.name }}</span>
                    <a class="small fw-normal" :href="group.pricing_url" target="_blank" rel="noopener">
                      Открыть в Cenník
                      <i class="bi bi-box-arrow-up-right" aria-hidden="true" />
                    </a>
                  </div>
                </th>
              </tr>
              <tr v-for="row in group.rows" :key="row.item.id" :class="{ 'row-hidden': row.item.is_hidden }">
                <td>
                  <input
                    v-model="row.draft.label"
                    type="text"
                    maxlength="255"
                    class="form-control form-control-sm"
                    :class="{ 'is-invalid': row.errors.label }"
                    :aria-label="`Позиция: ${row.item.label}`"
                    @keydown.enter.prevent="saveRow(row)" />
                  <div v-if="row.errors.label" class="invalid-feedback">{{ row.errors.label }}</div>
                </td>
                <td>
                  <input
                    v-model="row.draft.price"
                    type="text"
                    inputmode="decimal"
                    autocomplete="off"
                    class="form-control form-control-sm"
                    :class="{ 'is-invalid': row.errors.price }"
                    :aria-label="`Цена, EUR: ${row.item.label}`"
                    @keydown.enter.prevent="saveRow(row)" />
                  <div v-if="row.errors.price" class="invalid-feedback">{{ row.errors.price }}</div>
                  <small v-else class="text-secondary">
                    {{ row.item.is_hidden ? "Скрыта, цена" : "На сайте" }}: {{ row.item.price_formatted }}
                  </small>
                </td>
                <td>
                  <input
                    v-model="row.draft.sort_order"
                    type="number"
                    min="0"
                    step="1"
                    class="form-control form-control-sm"
                    :class="{ 'is-invalid': row.errors.sort_order }"
                    :aria-label="`Порядок: ${row.item.label}`"
                    @keydown.enter.prevent="saveRow(row)" />
                  <div v-if="row.errors.sort_order" class="invalid-feedback">{{ row.errors.sort_order }}</div>
                </td>
                <td class="text-center">
                  <input
                    v-model="row.draft.visible"
                    type="checkbox"
                    class="form-check-input"
                    :aria-label="`Показывать на сайте: ${row.item.label}`" />
                </td>
                <td class="text-end text-nowrap">
                  <button
                    class="btn btn-sm"
                    :class="isDirty(row) ? 'btn-primary' : 'btn-outline-secondary disabled-look'"
                    type="button"
                    :aria-disabled="row.saving || !isDirty(row) ? 'true' : null"
                    @click="saveRow(row)">
                    <span v-if="row.saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                    Сохранить
                  </button>
                  <button
                    v-if="isDirty(row) && !row.saving"
                    class="btn btn-sm btn-link text-secondary"
                    type="button"
                    @click="resetRow(row)">
                    Отменить
                  </button>
                </td>
              </tr>
              <tr v-if="!group.rows.length">
                <td colspan="5" class="text-secondary small">Позиций нет — в Cenník услуга показывается без цены.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue";
import { onBeforeRouteLeave } from "vue-router";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";

const services = ref([]);
const rows = ref([]);
const loading = ref(false);
const loaded = ref(false);
const forbidden = ref(false);
// Message from the server while the site_prices table does not exist yet (old schema): the editor is off.
const unavailable = ref("");
const blocked = computed(() => forbidden.value || unavailable.value !== "");
const creating = ref(false);
const error = ref("");

const emptyNewItem = { service_id: "", label: "", price: "", sort_order: "", visible: true };
const newItem = reactive({ ...emptyNewItem });
const newErrors = ref({});

const groups = computed(() =>
  services.value.map((service) => ({
    ...service,
    rows: rows.value
      .filter((row) => row.item.service_id === service.id)
      .sort((a, b) => a.item.sort_order - b.item.sort_order || a.item.id.localeCompare(b.item.id)),
  }))
);

function draftOf(item) {
  return {
    label: item.label,
    price: item.price.replace(".", ","),
    sort_order: item.sort_order,
    visible: !item.is_hidden,
  };
}

function makeRow(item) {
  return reactive({ item, draft: draftOf(item), errors: {}, saving: false });
}

function sameDraft(a, b) {
  return (
    a.label === b.label &&
    String(a.price).trim() === String(b.price).trim() &&
    String(a.sort_order) === String(b.sort_order) &&
    a.visible === b.visible
  );
}

function isDirty(row) {
  return !sameDraft(row.draft, draftOf(row.item));
}

// The add form counts too once something was typed into it (the chosen service alone is kept on purpose).
const newItemStarted = () =>
  [newItem.label, newItem.price, newItem.sort_order].some((value) => String(value ?? "").trim() !== "");
const hasUnsaved = () => rows.value.some(isDirty) || newItemStarted();

function resetRow(row) {
  row.draft = draftOf(row.item);
  row.errors = {};
}

// Laravel 422: the first message per field.
function fieldErrors(exception) {
  const errors = exception?.response?.data?.errors || {};

  return Object.fromEntries(Object.entries(errors).map(([field, messages]) => [field, messages[0]]));
}

function toOrder(value) {
  return value === "" || value === null ? null : Number(value);
}

async function load() {
  if (loading.value) {
    return;
  }

  // Unsaved edits would be lost by a reload.
  // Reload replaces the table only; the add form keeps its values.
  if (rows.value.some(isDirty) && !window.confirm("Есть несохранённые изменения. Обновить и потерять их?")) {
    return;
  }

  loading.value = true;

  try {
    const payload = await api.get("/site-prices", {}, { silent: true });
    services.value = payload.services || [];
    rows.value = (payload.items || []).map(makeRow);
    error.value = "";
    unavailable.value = "";
    loaded.value = true;
  } catch (exception) {
    if (markUnavailable(exception)) {
      error.value = "";
    } else if (exception?.response?.status === 403) {
      forbidden.value = true;
      loaded.value = false;
      rows.value = [];
      error.value = "Нет доступа к ценам сайта.";
    } else {
      error.value = "Не удалось загрузить цены. Нажмите «Обновить».";
    }
  } finally {
    loading.value = false;
  }
}

// 503 site_prices_unavailable: nothing was saved; the editor is switched off with the server's explanation.
function markUnavailable(exception) {
  const data = exception?.response?.data;

  if (exception?.response?.status !== 503 || data?.code !== "site_prices_unavailable") {
    return false;
  }

  unavailable.value = data.message;
  loaded.value = false;
  rows.value = [];

  return true;
}

async function saveRow(row) {
  // The button stays focusable (aria-disabled), so a click or Enter on it may arrive here while nothing is to save.
  if (row.saving || !isDirty(row)) {
    return;
  }

  row.saving = true;
  row.errors = {};
  // What is being sent: edits typed while the request runs are kept, not overwritten by the answer.
  const sent = { ...row.draft };

  try {
    const payload = await api.patch(
      `/site-prices/${encodeURIComponent(row.item.id)}`,
      {
        label: sent.label,
        price: String(sent.price),
        sort_order: toOrder(sent.sort_order),
        is_hidden: !sent.visible,
        lock_version: row.item.lock_version,
      },
      { silent: true }
    );
    row.item = payload.data;
    if (sameDraft(row.draft, sent)) {
      row.draft = draftOf(row.item);
    }
    pushFlash(`Сохранено: ${row.item.label} — ${row.item.price_formatted}`);
  } catch (exception) {
    const status = exception?.response?.status;

    if (status === 422) {
      row.errors = fieldErrors(exception);
      pushFlash("Проверьте поля позиции.", "danger", 5000);
    } else if (status === 409 && exception.response.data?.item) {
      // Someone else saved first: the admin's values stay in the fields, the next save is based on the current version.
      row.item = exception.response.data.item;
      pushFlash(
        `Эту позицию уже изменили в другом окне. Сейчас на сайте: «${row.item.label}» — ${row.item.price_formatted}${
          row.item.is_hidden ? " (скрыта)" : ""
        }. Ваши значения остались в полях: проверьте и сохраните ещё раз или нажмите «Отменить».`,
        "warning",
        12000
      );
    } else if (markUnavailable(exception)) {
      pushFlash("Не сохранено: редактор цен недоступен.", "danger", 8000);
    } else if (status === 403) {
      pushFlash("Нет доступа к ценам сайта.", "danger", 5000);
    } else {
      pushFlash("Не удалось сохранить. Попробуйте ещё раз.", "danger", 5000);
    }
  } finally {
    row.saving = false;
  }
}

async function createItem() {
  if (creating.value) {
    return;
  }

  creating.value = true;
  newErrors.value = {};
  // What is being sent: values typed while the request runs are not cleared by the answer.
  const sent = { ...newItem };

  try {
    const payload = await api.post(
      "/site-prices",
      {
        service_id: sent.service_id,
        label: sent.label,
        price: String(sent.price),
        sort_order: toOrder(sent.sort_order),
        is_hidden: !sent.visible,
      },
      { silent: true }
    );
    rows.value.push(makeRow(payload.data));
    pushFlash(`Позиция добавлена: ${payload.data.label} — ${payload.data.price_formatted}`);
    if (Object.keys(sent).every((field) => sent[field] === newItem[field])) {
      Object.assign(newItem, { ...emptyNewItem, service_id: newItem.service_id });
    }
  } catch (exception) {
    const status = exception?.response?.status;

    if (status === 422) {
      newErrors.value = fieldErrors(exception);
    } else if (markUnavailable(exception)) {
      pushFlash("Не добавлено: редактор цен недоступен.", "danger", 8000);
    } else if (status === 403) {
      pushFlash("Нет доступа к ценам сайта.", "danger", 5000);
    } else {
      pushFlash("Не удалось добавить позицию. Попробуйте ещё раз.", "danger", 5000);
    }
  } finally {
    creating.value = false;
  }
}

// Unsaved edits are not lost silently when leaving the page.
onBeforeRouteLeave(() => !hasUnsaved() || window.confirm("Есть несохранённые изменения. Уйти и потерять их?"));

function warnBeforeUnload(event) {
  if (hasUnsaved()) {
    event.preventDefault();
    event.returnValue = "";
  }
}

onMounted(() => {
  window.addEventListener("beforeunload", warnBeforeUnload);
  load();
});

onBeforeUnmount(() => window.removeEventListener("beforeunload", warnBeforeUnload));
</script>

<style scoped>
.site-prices-table {
  min-width: 640px;
}

.site-prices-table .col-price {
  width: 150px;
}

.site-prices-table .col-order {
  width: 100px;
}

.disabled-look {
  opacity: 0.65;
  cursor: default;
}

.row-hidden td {
  background: #f8f9fa;
  color: #6c757d;
}
</style>
