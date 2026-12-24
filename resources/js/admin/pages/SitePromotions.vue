<template>
  <div class="row g-3">
    <div v-if="unavailable" class="col-12">
      <div
        class="alert alert-warning mb-0 d-flex flex-wrap align-items-center justify-content-between gap-2"
        role="alert">
        <span>{{ unavailable }}</span>
        <button class="btn btn-sm btn-outline-dark" type="button" :disabled="loading" @click="load()">
          Проверить снова
        </button>
      </div>
    </div>

    <div v-if="error" class="col-12">
      <div class="alert alert-danger mb-0" role="alert">{{ error }}</div>
    </div>

    <div v-if="!blocked" class="col-12">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Новая акция</div>
        <div class="card-body">
          <form class="row g-2 align-items-start" novalidate @submit.prevent="createPromotion">
            <div class="col-12 col-lg-4">
              <label class="form-label small mb-1" for="promo-new-item">Позиция прайса</label>
              <select
                id="promo-new-item"
                v-model="newPromo.price_id"
                class="form-select"
                :class="{ 'is-invalid': newErrors.price_id }"
                :disabled="newLocked"
                required>
                <option value="" disabled>Выберите позицию</option>
                <optgroup v-for="group in priceGroups" :key="group.id" :label="group.name">
                  <option v-for="price in group.items" :key="price.id" :value="price.id">
                    {{ price.label }} — od {{ price.price_formatted }}
                  </option>
                </optgroup>
              </select>
              <div v-if="newErrors.price_id" class="invalid-feedback">{{ newErrors.price_id }}</div>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
              <label class="form-label small mb-1" for="promo-new-price">Акционная цена или скидка</label>
              <PromoPriceInput
                id="promo-new-price"
                :key="createdCount"
                v-model="newPromo.promo_price"
                :regular-cents="selectedPrice?.price_cents ?? null"
                :invalid="!!newErrors.promo_price"
                :disabled="newLocked" />
              <div v-if="newErrors.promo_price" class="invalid-feedback d-block">{{ newErrors.promo_price }}</div>
            </div>
            <div class="col-6 col-sm-3 col-lg-2">
              <label class="form-label small mb-1" for="promo-new-start">Начало</label>
              <input
                id="promo-new-start"
                v-model="newPromo.starts_on"
                type="date"
                class="form-control"
                :class="{ 'is-invalid': newErrors.starts_on }"
                :min="today"
                :max="maxEnd"
                :disabled="newLocked"
                required />
              <div v-if="newErrors.starts_on" class="invalid-feedback">{{ newErrors.starts_on }}</div>
            </div>
            <div class="col-6 col-sm-3 col-lg-2">
              <label class="form-label small mb-1" for="promo-new-end">Окончание (последний день)</label>
              <input
                id="promo-new-end"
                v-model="newPromo.ends_on"
                type="date"
                class="form-control"
                :class="{ 'is-invalid': newErrors.ends_on }"
                :min="newPromo.starts_on || today"
                :max="maxEnd"
                :disabled="newLocked"
                required />
              <div v-if="newErrors.ends_on" class="invalid-feedback">{{ newErrors.ends_on }}</div>
            </div>
            <div class="col-12 col-lg-1">
              <span class="form-label small mb-1 d-none d-lg-block" aria-hidden="true">&nbsp;</span>
              <button
                class="btn btn-success w-100 text-nowrap"
                type="submit"
                :disabled="creating || loading || !loaded">
                <span v-if="creating" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                {{ attempt ? "Повторить" : "Создать" }}
              </button>
            </div>
            <div v-if="attempt && !creating" class="col-12">
              <div class="alert alert-warning py-2 px-3 small mb-0" role="alert" data-test="create-unknown">
                Ответ сервера не получен: неизвестно, создана ли акция. Нажмите «Повторить» — если она уже создана,
                вторая не появится.
              </div>
            </div>
            <div class="col-12">
              <p class="small text-secondary mb-0" data-test="new-summary">{{ newSummary }}</p>
              <p v-for="warning in newWarnings" :key="warning" class="small text-warning-emphasis mb-0">
                <i class="bi bi-exclamation-triangle me-1" aria-hidden="true" />
                {{ warning }}
              </p>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div v-if="!blocked" class="col-12">
      <div class="card shadow-sm">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span class="fw-semibold">Акции</span>
          <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="form-check form-switch mb-0">
              <input id="promo-show-past" v-model="showPast" class="form-check-input" type="checkbox" role="switch" />
              <label class="form-check-label small" for="promo-show-past">Выключенные и завершённые</label>
            </div>
            <button
              class="btn btn-sm btn-outline-secondary"
              type="button"
              :disabled="loading || writing"
              @click="load()">
              <span v-if="loading" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
              <i v-else class="bi bi-arrow-clockwise me-1" />
              Обновить
            </button>
          </div>
          <p class="small text-secondary mb-0 w-100">
            Идущая акция сразу видна на сайте: на главной, в Cenníku, на странице услуги и в форме заявки. Цена
            действует по дню отправки заявки, визит может быть позже. В новый визит, созданный из заявки, переносится
            подтверждённая клиентом цена, в том числе акционная; до сохранения визита её можно изменить. Уже созданные
            визиты, оплаты и пакеты акция не меняет. Время салона ({{ timezone }}): акция действует с 00:00 первого дня
            до 23:59:59 последнего. Обычная цена берётся из «Услуги и цены»; при её изменении акционная цена остаётся
            прежней, а если обычная станет не выше акционной, акция не применяется. У позиции может быть только одна
            идущая или запланированная акция.
          </p>
        </div>

        <div v-if="!loaded" class="card-body text-center text-secondary">
          {{ loading ? "Загрузка…" : "Данные не загружены." }}
        </div>
        <div v-else-if="!shownRows.length" class="card-body text-center text-secondary">
          {{ rows.length ? "Идущих и запланированных акций нет." : "Акций пока нет." }}
        </div>

        <ul v-else class="promo-list">
          <li class="promo-row promo-row--head d-none d-lg-grid" aria-hidden="true">
            <span>Позиция</span>
            <span>Обычная → акционная</span>
            <span>Период</span>
            <span>Статус</span>
            <span />
          </li>
          <li
            v-for="row in shownRows"
            :key="row.item.id"
            class="promo-row"
            :class="{ 'promo-row--muted': isPast(row.item) }"
            :data-promo-id="row.item.id">
            <div class="promo-row__item">
              <div class="fw-semibold">{{ row.item.label }}</div>
              <div class="small text-secondary">{{ row.item.service_name || row.item.service_id }}</div>
            </div>
            <div class="promo-row__price" data-test="price">
              <template v-if="row.item.applicable">
                <s class="text-secondary">od {{ row.item.regular_price_formatted }}</s>
                <span class="mx-1" aria-hidden="true">→</span>
                <strong>od {{ row.item.promo_price_formatted }}</strong>
                <span class="small text-secondary ms-1">(−{{ row.item.discount_percent }} %)</span>
              </template>
              <!-- Not applicable: the regular price is what counts; the promotion price is shown as not in effect. -->
              <template v-else>
                <strong>od {{ row.item.regular_price_formatted }}</strong>
                <span class="small text-secondary ms-1">обычная</span>
                <div class="small text-secondary">
                  акционная
                  <s>od {{ row.item.promo_price_formatted }}</s>
                  не применяется
                </div>
              </template>
            </div>
            <div class="promo-row__period small">
              {{ formatDate(row.item.starts_on) }} 00:00 — {{ formatDate(row.item.ends_on) }} 23:59:59
            </div>
            <div class="promo-row__state">
              <span class="badge" :class="stateBadge(row.item)" data-test="state">{{ stateLabel(row.item) }}</span>
            </div>
            <div class="promo-row__actions">
              <button
                v-if="row.editing || canEdit(row.item)"
                class="btn btn-sm btn-outline-primary"
                type="button"
                :disabled="row.busy"
                :aria-expanded="row.editing ? 'true' : 'false'"
                :aria-label="`${row.editing ? 'Закрыть' : 'Изменить'} акцию: ${row.item.label}`"
                @click="toggleEdit(row)">
                {{ row.editing ? "Закрыть" : "Изменить" }}
              </button>
              <button
                v-if="row.item.is_enabled && row.item.state !== 'ended'"
                class="btn btn-sm btn-outline-danger"
                type="button"
                :disabled="row.busy"
                :aria-label="`Выключить акцию: ${row.item.label}`"
                @click="setEnabled(row, false)">
                Выключить
              </button>
              <button
                v-if="!row.item.is_enabled && !periodEnded(row.item)"
                class="btn btn-sm btn-outline-success"
                type="button"
                :disabled="row.busy"
                :aria-label="`Включить акцию: ${row.item.label}`"
                @click="setEnabled(row, true)">
                Включить
              </button>
            </div>

            <div v-if="row.item.warnings.length || row.notice" class="promo-row__warnings">
              <p v-for="warning in row.item.warnings" :key="warning" class="small text-warning-emphasis mb-0">
                <i class="bi bi-exclamation-triangle me-1" aria-hidden="true" />
                {{ warning }}
              </p>
              <div
                v-if="row.notice"
                class="alert alert-warning py-1 px-2 small mt-1 mb-0 d-flex align-items-start gap-2"
                role="alert"
                data-test="notice">
                <span class="flex-grow-1">{{ row.notice }}</span>
                <button type="button" class="btn-close btn-sm" aria-label="Скрыть сообщение" @click="row.notice = ''" />
              </div>
            </div>

            <form v-if="row.editing" class="promo-row__edit row g-2" novalidate @submit.prevent="saveRow(row)">
              <div v-for="field in FIELDS" :key="field.key" :class="field.col">
                <label class="form-label small mb-1" :for="`promo-${row.item.id}-${field.key}`">
                  {{ field.label }}
                </label>
                <PromoPriceInput
                  v-if="field.key === 'promo_price'"
                  :id="`promo-${row.item.id}-${field.key}`"
                  v-model="row.draft.promo_price"
                  :regular-cents="row.item.regular_price_cents"
                  small
                  :invalid="!!row.errors.promo_price"
                  :conflict="'promo_price' in row.conflicts"
                  :disabled="row.busy" />
                <div>
                  <input
                    v-if="field.key !== 'promo_price'"
                    :id="`promo-${row.item.id}-${field.key}`"
                    v-model="row.draft[field.key]"
                    type="date"
                    autocomplete="off"
                    class="form-control form-control-sm"
                    :class="{ 'is-invalid': row.errors[field.key], 'is-conflict': field.key in row.conflicts }"
                    :min="field.key === 'ends_on' ? today : null"
                    :max="maxEnd"
                    :disabled="row.busy" />
                  <div v-if="row.errors[field.key]" class="invalid-feedback d-block">{{ row.errors[field.key] }}</div>
                </div>
                <div
                  v-if="field.key in row.conflicts"
                  class="promo-conflict small mt-1"
                  role="group"
                  :aria-label="`Конфликт: ${field.label}`"
                  :data-test="`conflict-${field.key}`">
                  В другом окне сохранено:
                  <strong>{{ showValue(field.key, row.conflicts[field.key]) }}</strong>
                  .
                  <span class="d-inline-flex flex-wrap gap-2">
                    <button
                      type="button"
                      class="btn btn-link btn-sm p-0"
                      @click="resolveConflict(row, field.key, true)">
                      Взять сохранённое
                    </button>
                    <button
                      type="button"
                      class="btn btn-link btn-sm p-0"
                      @click="resolveConflict(row, field.key, false)">
                      Оставить моё
                    </button>
                  </span>
                </div>
              </div>
              <div v-if="row.errors.general" class="col-12">
                <div class="alert alert-danger py-1 px-2 small mb-0" role="alert">{{ row.errors.general }}</div>
              </div>
              <div class="col-12 d-flex flex-wrap align-items-center gap-2">
                <button
                  class="btn btn-sm btn-primary"
                  type="submit"
                  :disabled="row.busy || !isDirty(row) || hasConflicts(row) || !canEdit(row.item)">
                  <span v-if="row.busy" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                  Сохранить
                </button>
                <button
                  class="btn btn-sm btn-link text-secondary"
                  type="button"
                  :disabled="row.busy"
                  @click="closeEdit(row)">
                  Отменить
                </button>
                <span v-if="hasConflicts(row)" class="small text-secondary">
                  Выберите значение для полей, изменённых в другом окне.
                </span>
                <span v-else-if="!canEdit(row.item)" class="small text-secondary">
                  Акция закончилась — сохранить изменения нельзя.
                </span>
              </div>
            </form>
          </li>
        </ul>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue";
import { onBeforeRouteLeave } from "vue-router";
import PromoPriceInput from "../components/PromoPriceInput.vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { createOutcome, toCents } from "../services/promotions";
import { newKey } from "../services/stockAttempts";

const STATES = {
  active: { label: "Идёт сейчас", badge: "text-bg-success" },
  scheduled: { label: "Запланирована", badge: "text-bg-primary" },
  disabled: { label: "Выключена", badge: "text-bg-secondary" },
  ended: { label: "Завершилась", badge: "text-bg-light border" },
};

// Editable fields of a promotion, in form order.
const FIELDS = [
  { key: "promo_price", label: "Акционная цена или скидка", col: "col-12 col-md-4" },
  { key: "starts_on", label: "Начало", col: "col-6 col-md-4" },
  { key: "ends_on", label: "Окончание (последний день)", col: "col-6 col-md-4" },
];
const FIELD_KEYS = FIELDS.map((field) => field.key);

// A reload a little after the salon's midnight, when states can change.
const BOUNDARY_DELAY_MS = 1500;
const MAX_TIMER_MS = 2 ** 31 - 1;

const prices = ref([]);
const rows = ref([]);
const today = ref("");
const maxEnd = ref("");
const nextBoundary = ref(null);
const timezone = ref("Europe/Bratislava");
const loading = ref(false);
const loaded = ref(false);
const forbidden = ref(false);
const unavailable = ref("");
const error = ref("");
const creating = ref(false);
const showPast = ref(false);
const blocked = computed(() => forbidden.value || unavailable.value !== "");
// A write is running: a reload now could replace the rows its answer is meant for.
const writing = computed(() => creating.value || rows.value.some((row) => row.busy));

const emptyPromo = { price_id: "", promo_price: "", starts_on: "", ends_on: "" };
const newPromo = reactive({ ...emptyPromo });
// A created promotion starts the discount field anew: a percent left there would silently apply to the next item.
const createdCount = ref(0);
const newErrors = ref({});
// The exact "create" request whose result is unknown; only it may be sent until the server answers.
const attempt = ref(null);
const newLocked = computed(() => creating.value || attempt.value !== null);

// The badge tells whether the promotion counts now, not only where it is in time.
function stateLabel(item) {
  if (item.state === "active" && !item.applies_now) {
    return "Идёт, но не применяется";
  }

  return STATES[item.state]?.label ?? item.state;
}

function stateBadge(item) {
  if (item.state === "active" && !item.applies_now) {
    return "text-bg-warning";
  }

  return STATES[item.state]?.badge ?? "text-bg-secondary";
}

// "2027-03-01" → "01.03.2027"; the dates are salon days, never converted between time zones.
function formatDate(date) {
  const [year, month, day] = String(date || "").split("-");

  return day ? `${day}.${month}.${year}` : "";
}

function formatCents(cents) {
  const decimals = cents % 100 === 0 ? 0 : 2;

  return `${(cents / 100).toLocaleString("sk-SK", {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  })}\u00a0€`;
}

function showValue(field, value) {
  if (field === "promo_price") {
    const cents = toCents(value);

    return cents === null ? value : `od ${formatCents(cents)}`;
  }

  return formatDate(value);
}

// "99,9", "99.90" and "99,90" are the same price.
function sameValue(field, a, b) {
  if (field === "promo_price") {
    const left = toCents(a);
    const right = toCents(b);

    return left !== null && right !== null ? left === right : String(a ?? "").trim() === String(b ?? "").trim();
  }

  return a === b;
}

const priceGroups = computed(() => {
  const groups = [];
  // Hidden items cannot get a promotion.
  for (const price of prices.value.filter((entry) => !entry.is_hidden)) {
    let group = groups.find((entry) => entry.id === price.service_id);
    if (!group) {
      group = { id: price.service_id, name: price.service_name, items: [] };
      groups.push(group);
    }
    group.items.push(price);
  }

  return groups;
});

const selectedPrice = computed(() => prices.value.find((price) => price.id === newPromo.price_id) || null);

const newSummary = computed(() => {
  const price = selectedPrice.value;
  if (!price) {
    return "Выберите позицию: её обычная цена берётся из прайса и повторно не вводится.";
  }

  const parts = [`Обычная цена: od ${price.price_formatted}.`];
  const promo = toCents(newPromo.promo_price);
  if (promo !== null && promo > 0 && promo < price.price_cents) {
    const percent = Math.floor(((price.price_cents - promo) * 100) / price.price_cents);
    parts.push(`Акционная: od ${formatCents(promo)} (−${percent} %).`);
  }
  if (newPromo.starts_on && newPromo.ends_on) {
    parts.push(
      `Действует с ${formatDate(newPromo.starts_on)} 00:00 по ${formatDate(newPromo.ends_on)} 23:59:59 (время салона).`
    );
  }

  return parts.join(" ");
});

const newWarnings = computed(() => {
  const price = selectedPrice.value;
  const warnings = [];
  if (!price) {
    return warnings;
  }
  const promo = toCents(newPromo.promo_price);
  if (promo !== null && promo >= price.price_cents) {
    warnings.push(`Акционная цена должна быть ниже обычной (od ${price.price_formatted}).`);
  }
  if (price.is_hidden) {
    warnings.push("Позицию только что скрыли на сайте — акцию по ней создать нельзя.");
  }
  const open = rows.value.find(
    (row) => row.item.price_id === price.id && row.item.is_enabled && row.item.state !== "ended"
  );
  if (open) {
    warnings.push(
      `У позиции уже есть акция (${stateLabel(open.item).toLowerCase()}): ${formatDate(
        open.item.starts_on
      )} — ${formatDate(open.item.ends_on)}. Вторую одновременно создать нельзя.`
    );
  }

  return warnings;
});

const periodEnded = (item) => item.ends_on < today.value;
const isPast = (item) => item.state === "disabled" || item.state === "ended";
const canEdit = (item) => item.state !== "ended" && !periodEnded(item);
// A row with an open form or an unread message stays visible whatever the filter says.
const shownRows = computed(() =>
  rows.value.filter((row) => showPast.value || !isPast(row.item) || row.editing || row.notice)
);

function draftOf(item) {
  return { promo_price: item.promo_price.replace(".", ","), starts_on: item.starts_on, ends_on: item.ends_on };
}

/*
 * A row: `item` is the promotion as the server last returned it; `base` is the version the form's values
 * were started from (or last reconciled with); `draft` is what the form shows; `conflicts` holds, per field,
 * the value saved elsewhere while the admin had changed the same field differently.
 */
function makeRow(item) {
  return reactive({
    item,
    base: draftOf(item),
    draft: draftOf(item),
    conflicts: {},
    editing: false,
    errors: {},
    notice: "",
    busy: false,
  });
}

const rowById = (id) => rows.value.find((row) => row.item.id === id) || null;
const hasConflicts = (row) => Object.keys(row.conflicts).length > 0;
const isDirty = (row) => FIELD_KEYS.some((key) => !sameValue(key, row.draft[key], row.base[key]));

/*
 * Takes a newer version of the promotion into a row without losing what the admin typed:
 * a field the admin has not touched takes the saved value; a field the admin changed keeps the admin's value;
 * if the same field was also changed elsewhere to something else, the admin decides (resolveConflict).
 * Returns the fields that now need a decision.
 */
function syncRow(row, item) {
  const saved = draftOf(item);
  row.item = item;

  if (!row.editing) {
    Object.assign(row, { base: saved, draft: { ...saved }, conflicts: {} });

    return [];
  }

  const conflicts = { ...row.conflicts };
  for (const key of FIELD_KEYS) {
    const mine = row.draft[key];
    if (sameValue(key, mine, row.base[key])) {
      row.draft[key] = saved[key];
      delete conflicts[key];
    } else if (!sameValue(key, saved[key], row.base[key]) && !sameValue(key, saved[key], mine)) {
      conflicts[key] = saved[key];
    } else if (sameValue(key, saved[key], mine)) {
      delete conflicts[key];
    }
  }
  row.base = saved;
  row.conflicts = conflicts;

  return Object.keys(conflicts);
}

function resolveConflict(row, key, takeSaved) {
  if (takeSaved) {
    row.draft[key] = row.conflicts[key];
  }
  const conflicts = { ...row.conflicts };
  delete conflicts[key];
  row.conflicts = conflicts;
  if (!hasConflicts(row) && row.errors.general) {
    row.errors = { ...row.errors, general: undefined };
  }
}

const newStarted = () => [newPromo.promo_price, newPromo.starts_on, newPromo.ends_on].some((value) => value !== "");
const hasUnsaved = () =>
  newStarted() ||
  attempt.value !== null ||
  rows.value.some((row) => row.editing && (isDirty(row) || hasConflicts(row)));

// Laravel 422: the first message per field; messages of other fields go to `general`.
function fieldErrors(exception, fields) {
  const errors = exception?.response?.data?.errors || {};
  const result = {};
  for (const [field, messages] of Object.entries(errors)) {
    const key = fields.includes(field) ? field : "general";
    result[key] = result[key] ? `${result[key]} ${messages[0]}` : messages[0];
  }

  return result;
}

/*
 * Loads the list. Rows that are being edited keep their form: the new data is merged into them (syncRow).
 * Not while a save runs, so that no answer arrives for a row that was replaced.
 */
async function load({ quiet = false } = {}) {
  if (loading.value) {
    return;
  }
  if (writing.value) {
    if (!quiet) {
      pushFlash("Подождите, пока закончится сохранение.", "warning", 4000);
    }

    return;
  }

  loading.value = true;
  try {
    const payload = await api.get("/site-promotions", {}, { silent: true });
    prices.value = payload.prices || [];
    const changedWhileEditing = [];
    rows.value = (payload.items || []).map((item) => {
      const row = rowById(item.id);
      if (!row) {
        return makeRow(item);
      }
      if (syncRow(row, item).length) {
        changedWhileEditing.push(row);
      }

      return row;
    });
    for (const row of changedWhileEditing) {
      row.notice = "Пока вы редактировали, акцию изменили в другом окне. Выберите значения для отмеченных полей.";
    }
    today.value = payload.today;
    maxEnd.value = payload.max_end;
    timezone.value = payload.timezone || timezone.value;
    scheduleBoundaryReload(payload.next_boundary, payload.now);
    unavailable.value = "";
    error.value = "";
    loaded.value = true;
  } catch (exception) {
    const response = exception?.response;
    if (response?.status === 503 && response.data?.code === "site_promotions_unavailable") {
      unavailable.value = response.data.message;
      loaded.value = false;
      error.value = "";
    } else if (response?.status === 403) {
      forbidden.value = true;
      loaded.value = false;
      rows.value = [];
      error.value = "Нет доступа к акциям.";
    } else if (!quiet || !loaded.value) {
      error.value = "Не удалось загрузить акции. Нажмите «Обновить».";
    }
  } finally {
    loading.value = false;
  }
}

/* ----- The salon's midnight: states change, the list reloads itself ----- */

let boundaryTimer = null;

/*
 * The wait is the server's own distance to its next midnight, counted from when the answer arrived: the browser's
 * clock may be wrong, so only differences of it are used (a clock ahead would otherwise reload in a loop).
 */
function scheduleBoundaryReload(boundary, serverNow) {
  window.clearTimeout(boundaryTimer);
  const distance = Date.parse(boundary) - Date.parse(serverNow);
  if (!Number.isFinite(distance)) {
    nextBoundary.value = null;

    return;
  }
  const wait = Math.min(Math.max(distance, 0) + BOUNDARY_DELAY_MS, MAX_TIMER_MS);
  nextBoundary.value = Date.now() + wait;
  boundaryTimer = window.setTimeout(reloadAfterBoundary, wait);
}

function reloadAfterBoundary() {
  if (writing.value || loading.value) {
    boundaryTimer = window.setTimeout(reloadAfterBoundary, 5000);

    return;
  }
  load({ quiet: true });
}

// Timers of a hidden tab are delayed: catch up when it is shown again.
function onVisibility() {
  if (!document.hidden && nextBoundary.value && Date.now() >= nextBoundary.value) {
    reloadAfterBoundary();
  }
}

/* ----- Writes ----- */

// The server refused because the promotion has ended meanwhile: the shown states are outdated, reload them.
const refusedAsEnded = (exception) => Boolean(exception?.response?.data?.errors?.promotion);

function commonFailure(exception, what) {
  const response = exception?.response;
  const status = response?.status;
  if (status === 503 && response.data?.code === "site_promotions_unavailable") {
    unavailable.value = response.data.message;
    loaded.value = false;
    pushFlash(`${what}: раздел акций недоступен.`, "danger", 8000);
  } else if (status === 409 && response.data?.code === "busy") {
    pushFlash(response.data.message, "warning", 10000);
  } else if (status === 403) {
    pushFlash("Нет доступа к акциям.", "danger", 5000);
  } else if (status === 404) {
    pushFlash(`${what}: акция не найдена. Обновите страницу.`, "danger", 6000);
  } else if (!status || status >= 500) {
    // The save may have gone through; repeating it is safe (the server recognises it).
    pushFlash(
      "Ответ сервера не получен: неизвестно, сохранено ли. Нажмите ещё раз — повтор безопасен.",
      "warning",
      10000
    );
  } else {
    pushFlash(`${what}. Обновите страницу и попробуйте ещё раз.`, "danger", 6000);
  }
}

// 409: the regular price is not the one the discount was set for. Nothing was saved.
function takeRegularPrice(data) {
  prices.value = prices.value.map((price) => (price.id === data.price.id ? data.price : price));
  pushFlash(data.message, "warning", 10000);
}

// 409 stale: another window saved first. The row takes the saved version; the form keeps what the admin changed.
function takeStale(row, data, what) {
  const conflicts = syncRow(row, data.item);
  let message = data.message;
  if (data.code === "regular_price_changed") {
    takeRegularPrice(data);
    row.notice = message;

    return;
  }
  if (row.editing) {
    message = conflicts.length
      ? `${what}: эту акцию уже изменили в другом окне. Поля, которые вы не меняли, обновлены; для отмеченных полей выберите значение и сохраните ещё раз.`
      : `${what}: эту акцию уже изменили в другом окне. Поля, которые вы не меняли, обновлены, ваши изменения остались в форме — проверьте и сохраните ещё раз.`;
  }
  row.notice = message;
  pushFlash(message, "warning", 10000);
}

async function createPromotion() {
  if (creating.value || loading.value) {
    return;
  }
  creating.value = true;
  newErrors.value = {};
  const wasUnknown = attempt.value !== null;
  // Stored before sending: a repeat is exactly the same request with the same key.
  attempt.value ??= {
    ...newPromo,
    promo_price: newPromo.promo_price.trim(),
    expected_regular_price_cents: selectedPrice.value?.price_cents ?? 0,
    idempotency_key: newKey(),
  };

  try {
    const payload = await api.post("/site-promotions", attempt.value, { silent: true });
    const existing = rowById(payload.data.id);
    if (existing) {
      syncRow(existing, payload.data);
    } else {
      rows.value = [makeRow(payload.data), ...rows.value];
    }
    pushFlash(
      `Акция создана: ${payload.data.label} — od ${payload.data.promo_price_formatted}, ${formatDate(
        payload.data.starts_on
      )} — ${formatDate(payload.data.ends_on)}.`
    );
    attempt.value = null;
    Object.assign(newPromo, { ...emptyPromo });
    createdCount.value++;
  } catch (exception) {
    const response = exception?.response;
    if (createOutcome(response, wasUnknown) === "refused") {
      attempt.value = null;
    }
    if (response?.status === 409 && response.data?.code === "regular_price_changed") {
      takeRegularPrice(response.data);
    } else if (response?.status === 409 && response.data?.code === "key_used") {
      pushFlash(response.data.message, "warning", 10000);
    } else if (response?.status === 422) {
      newErrors.value = fieldErrors(exception, ["price_id", "promo_price", "starts_on", "ends_on"]);
      if (newErrors.value.general) {
        pushFlash(newErrors.value.general, "danger", 8000);
      }
    } else {
      commonFailure(exception, "Акция не создана");
    }
  } finally {
    creating.value = false;
  }
}

function openEdit(row) {
  Object.assign(row, { base: draftOf(row.item), draft: draftOf(row.item), conflicts: {}, errors: {}, editing: true });
}

// Closing a form with changes asks first; the values are lost only when the admin agrees.
function closeEdit(row) {
  if (
    (isDirty(row) || hasConflicts(row)) &&
    !window.confirm(`Закрыть форму «${row.item.label}» и потерять изменения?`)
  ) {
    return;
  }
  Object.assign(row, { draft: draftOf(row.item), base: draftOf(row.item), conflicts: {}, errors: {}, editing: false });
}

function toggleEdit(row) {
  if (row.editing) {
    closeEdit(row);
  } else {
    openEdit(row);
  }
}

async function saveRow(row) {
  if (row.busy || !isDirty(row) || hasConflicts(row) || !canEdit(row.item)) {
    return;
  }
  row.busy = true;
  row.errors = {};
  row.notice = "";
  const id = row.item.id;
  // The fields are locked while the request runs; `sent` is what the server gets.
  const sent = { ...row.draft };
  let refresh = false;

  try {
    const payload = await api.patch(
      `/site-promotions/${id}`,
      {
        ...sent,
        promo_price: String(sent.promo_price).trim(),
        expected_regular_price_cents: row.item.regular_price_cents,
        lock_version: row.item.lock_version,
      },
      { silent: true }
    );
    const current = rowById(id) || row;
    const saved = draftOf(payload.data);
    current.item = payload.data;
    if (FIELD_KEYS.every((key) => sameValue(key, current.draft[key], sent[key]))) {
      Object.assign(current, { base: saved, draft: { ...saved }, conflicts: {}, editing: false });
    } else {
      // Should not happen (the fields are locked), but a value typed after sending is never thrown away.
      current.base = saved;
      current.notice = "Сохранено. Значения, изменённые после отправки, остались в форме.";
    }
    pushFlash(`Сохранено: ${current.item.label} — od ${current.item.promo_price_formatted}`);
  } catch (exception) {
    const current = rowById(id) || row;
    const response = exception?.response;
    if (response?.status === 422) {
      current.errors = fieldErrors(exception, FIELD_KEYS);
      refresh = refusedAsEnded(exception);
    } else if (response?.status === 409 && response.data?.item) {
      takeStale(current, response.data, "Не сохранено");
    } else {
      commonFailure(exception, "Не сохранено");
    }
  } finally {
    (rowById(id) || row).busy = false;
  }
  if (refresh) {
    load({ quiet: true });
  }
}

async function setEnabled(row, enabled) {
  if (row.busy) {
    return;
  }
  const item = row.item;
  const keepsForm = row.editing && isDirty(row) ? " Несохранённые изменения в форме останутся." : "";
  if (
    !enabled &&
    !window.confirm(
      `Выключить акцию «${item.label}» (od ${item.promo_price_formatted}, ${formatDate(item.starts_on)} — ${formatDate(
        item.ends_on
      )})? Она сразу перестанет действовать и освободит позицию для другой акции.${keepsForm}`
    )
  ) {
    return;
  }

  const id = item.id;
  let refresh = false;
  row.busy = true;
  try {
    const payload = await api.post(
      `/site-promotions/${id}/${enabled ? "enable" : "disable"}`,
      { lock_version: item.lock_version, expected_regular_price_cents: item.regular_price_cents },
      { silent: true }
    );
    const current = rowById(id) || row;
    // The form stays open with its values; only the version and the state change.
    syncRow(current, payload.data);
    pushFlash(enabled ? `Акция включена: ${current.item.label}` : `Акция выключена: ${current.item.label}`);
  } catch (exception) {
    const current = rowById(id) || row;
    const response = exception?.response;
    if (response?.status === 409 && response.data?.item) {
      takeStale(current, response.data, enabled ? "Не включено" : "Не выключено");
    } else if (response?.status === 422) {
      const messages = Object.values(response.data?.errors || {}).map((list) => list[0]);
      const message = messages.join(" ") || response.data?.message;
      current.notice = message;
      pushFlash(message, "danger", 10000);
      refresh = refusedAsEnded(exception);
    } else {
      commonFailure(exception, enabled ? "Акция не включена" : "Акция не выключена");
    }
  } finally {
    (rowById(id) || row).busy = false;
  }
  if (refresh) {
    load({ quiet: true });
  }
}

onBeforeRouteLeave(() => !hasUnsaved() || window.confirm("Есть несохранённые изменения. Уйти и потерять их?"));

function warnBeforeUnload(event) {
  if (hasUnsaved()) {
    event.preventDefault();
    event.returnValue = "";
  }
}

onMounted(() => {
  window.addEventListener("beforeunload", warnBeforeUnload);
  document.addEventListener("visibilitychange", onVisibility);
  load();
});

onBeforeUnmount(() => {
  window.clearTimeout(boundaryTimer);
  window.removeEventListener("beforeunload", warnBeforeUnload);
  document.removeEventListener("visibilitychange", onVisibility);
});
</script>

<style scoped>
.promo-list {
  list-style: none;
  margin: 0;
  padding: 0 1rem 0.5rem;
}

/* One grid for the head and every row, so the columns line up. */
.promo-row {
  display: grid;
  grid-template-columns: minmax(0, 1.4fr) minmax(0, 1.2fr) minmax(0, 1.3fr) 8.5rem 13rem;
  grid-template-areas:
    "item price period state actions"
    "warnings warnings warnings warnings warnings"
    "edit edit edit edit edit";
  align-items: center;
  gap: 0.25rem 0.75rem;
  padding: 0.6rem 0;
}

.promo-row + .promo-row {
  border-top: 1px solid #f1f3f5;
}

.promo-row--head {
  padding-top: 0.75rem;
  color: #6c757d;
  font-size: 0.8rem;
  font-weight: 600;
}

.promo-row--muted .promo-row__item,
.promo-row--muted .promo-row__price,
.promo-row--muted .promo-row__period {
  color: #6c757d;
}

.promo-row__item {
  grid-area: item;
  min-width: 0;
  overflow-wrap: anywhere;
}

.promo-row__price {
  grid-area: price;
}

.promo-row__period {
  grid-area: period;
}

.promo-row__state {
  grid-area: state;
}

.promo-row__actions {
  grid-area: actions;
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
  justify-content: flex-end;
}

.promo-row__warnings {
  grid-area: warnings;
}

.promo-row__edit {
  grid-area: edit;
  margin: 0.25rem 0 0;
  padding: 0.5rem 0.25rem;
  background: #f8f9fa;
  border-radius: 0.375rem;
}

.promo-row__edit :deep(.is-conflict) {
  border-color: #fd7e14;
  box-shadow: 0 0 0 0.15rem rgba(253, 126, 20, 0.2);
}

.promo-conflict {
  color: #8a4b08;
}

.promo-row__warnings:empty {
  display: none;
}

/* Tablet and phone: each promotion is a small card, never a horizontal scroll. */
@media (max-width: 991.98px) {
  .promo-list {
    padding: 0 0.75rem 0.5rem;
  }

  .promo-row {
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas:
      "item state"
      "price price"
      "period period"
      "warnings warnings"
      "actions actions"
      "edit edit";
    align-items: start;
    row-gap: 0.35rem;
  }

  .promo-row__actions {
    justify-content: flex-start;
  }

  .promo-row__actions .btn {
    min-height: 2.25rem;
  }
}
</style>
