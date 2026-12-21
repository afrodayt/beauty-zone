<template>
  <div class="row g-3">
    <div v-if="!blocked" class="col-12">
      <div class="alert alert-light border mb-0 small">
        Эти позиции и цены показываются на сайте в разделе «Cenník» и в форме заявки как «od … €». Уже пришедшие заявки
        сохраняют сумму на момент отправки. Позицию нельзя удалить — снимите «На сайте», чтобы скрыть её.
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

    <div v-if="!blocked" class="col-12">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Добавить позицию</div>
        <div class="card-body">
          <form class="row g-2 align-items-start" novalidate @submit.prevent="createItem">
            <div class="col-md-6 col-lg-3">
              <label class="form-label small mb-1" for="site-price-new-service">Услуга</label>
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
            <div class="col-md-6 col-lg">
              <label class="form-label small mb-1" for="site-price-new-label">
                Позиция (как на сайте, по-словацки)
              </label>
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
            <div class="col-7 col-md-4 col-lg-2">
              <label class="form-label small mb-1" for="site-price-new-price">Цена, EUR</label>
              <div class="input-group has-validation">
                <span class="input-group-text" aria-hidden="true">od</span>
                <input
                  id="site-price-new-price"
                  v-model="newItem.price"
                  type="text"
                  inputmode="decimal"
                  autocomplete="off"
                  class="form-control"
                  :class="{ 'is-invalid': newErrors.price }"
                  placeholder="45,50"
                  aria-describedby="site-price-price-hint"
                  required />
                <span class="input-group-text" aria-hidden="true">€</span>
                <div v-if="newErrors.price" class="invalid-feedback">{{ newErrors.price }}</div>
              </div>
            </div>
            <div class="col-5 col-md-3 col-lg-auto">
              <span class="form-label small mb-1 d-block" aria-hidden="true">&nbsp;</span>
              <div class="form-check new-visible">
                <input id="site-price-new-visible" v-model="newItem.visible" type="checkbox" class="form-check-input" />
                <label class="form-check-label" for="site-price-new-visible">На сайте</label>
              </div>
            </div>
            <div class="col-12 col-md-5 col-lg-auto">
              <span class="form-label small mb-1 d-none d-md-block" aria-hidden="true">&nbsp;</span>
              <button class="btn btn-success w-100 text-nowrap" type="submit" :disabled="creating || !loaded">
                <span v-if="creating" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                Добавить
              </button>
            </div>
            <p id="site-price-price-hint" class="visually-hidden">
              Только сумма в евро, например 45 или 45,50. На сайте она покажется как «od 45 €».
            </p>
          </form>
        </div>
      </div>
    </div>

    <div v-if="!blocked" class="col-12">
      <div class="card shadow-sm">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span class="fw-semibold">Цены на сайте</span>
          <button class="btn btn-sm btn-outline-secondary" type="button" :disabled="loading || blocked" @click="load">
            <span v-if="loading" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
            <i v-else class="bi bi-arrow-clockwise me-1" />
            Обновить
          </button>
          <p id="site-price-move-help" class="small text-secondary mb-0 w-100">
            Порядок внутри услуги: перетащите позицию за ручку слева, нажмите стрелку «Выше» / «Ниже» рядом с ней или
            клавиши ↑ / ↓ на ручке (Home / End — в начало / в конец). Порядок сохраняется сразу, поля позиции — кнопкой
            «Сохранить».
          </p>
        </div>

        <!-- Announces moves and order saves for screen readers. -->
        <div class="visually-hidden" aria-live="polite" aria-atomic="true">{{ announcement }}</div>

        <div v-if="!loaded" class="card-body text-center text-secondary">
          {{ loading ? "Загрузка…" : "Данные не загружены." }}
        </div>

        <div v-else class="site-prices">
          <div class="price-row price-row--head d-none d-md-grid" aria-hidden="true">
            <span />
            <span>Позиция</span>
            <span>Цена</span>
            <span class="text-center">На сайте</span>
            <span />
          </div>

          <section
            v-for="group in groups"
            :key="group.id"
            class="price-group"
            :aria-labelledby="`site-price-group-${group.id}`">
            <div class="price-group__head">
              <h2 :id="`site-price-group-${group.id}`" class="price-group__title">{{ group.name }}</h2>
              <span v-if="group.state.saving" class="small text-secondary" aria-hidden="true">
                <span class="spinner-border spinner-border-sm me-1" />
                Сохраняем порядок…
              </span>
              <a class="small ms-auto" :href="group.pricing_url" target="_blank" rel="noopener">
                Открыть в Cenník
                <i class="bi bi-box-arrow-up-right" aria-hidden="true" />
              </a>
            </div>

            <ul v-if="group.rows.length" class="price-group__list">
              <li
                v-for="(row, index) in group.rows"
                :key="row.item.id"
                class="price-row"
                :class="{
                  'row-hidden': row.item.is_hidden,
                  'row-dragging': drag.active && drag.rowId === row.item.id,
                  'row-dirty': isDirty(row),
                }"
                :data-row-id="row.item.id">
                <div class="price-row__move">
                  <button
                    :id="moveId('up', row.item.id)"
                    type="button"
                    class="move-btn"
                    :aria-label="`Выше: ${row.item.label}`"
                    :aria-disabled="index === 0 ? 'true' : null"
                    @click="moveTo(group, row, index - 1, 'up')">
                    <i class="bi bi-chevron-up" aria-hidden="true" />
                  </button>
                  <button
                    :id="moveId('handle', row.item.id)"
                    type="button"
                    class="drag-handle"
                    :aria-label="`Переместить: ${row.item.label}, позиция ${index + 1} из ${group.rows.length}`"
                    aria-describedby="site-price-move-help"
                    aria-keyshortcuts="ArrowUp ArrowDown Home End"
                    @pointerdown="startDrag($event, group, row)"
                    @keydown="onHandleKey($event, group, row)">
                    <i class="bi bi-grip-vertical" aria-hidden="true" />
                  </button>
                  <button
                    :id="moveId('down', row.item.id)"
                    type="button"
                    class="move-btn"
                    :aria-label="`Ниже: ${row.item.label}`"
                    :aria-disabled="index === group.rows.length - 1 ? 'true' : null"
                    @click="moveTo(group, row, index + 1, 'down')">
                    <i class="bi bi-chevron-down" aria-hidden="true" />
                  </button>
                </div>

                <div class="price-row__label">
                  <input
                    v-model="row.draft.label"
                    type="text"
                    maxlength="255"
                    class="form-control form-control-sm"
                    :class="{ 'is-invalid': row.errors.label }"
                    :aria-label="`Позиция: ${row.item.label}`"
                    @keydown.enter.prevent="saveRow(row)" />
                  <div v-if="row.errors.label" class="invalid-feedback">{{ row.errors.label }}</div>
                </div>

                <div class="price-row__price">
                  <div class="input-group input-group-sm has-validation">
                    <span class="input-group-text" aria-hidden="true">od</span>
                    <input
                      v-model="row.draft.price"
                      type="text"
                      inputmode="decimal"
                      autocomplete="off"
                      class="form-control"
                      :class="{ 'is-invalid': row.errors.price }"
                      :aria-label="`Цена, EUR: ${row.item.label}`"
                      aria-describedby="site-price-price-hint"
                      @keydown.enter.prevent="saveRow(row)" />
                    <span class="input-group-text" aria-hidden="true">€</span>
                    <div v-if="row.errors.price" class="invalid-feedback">{{ row.errors.price }}</div>
                  </div>
                </div>

                <div class="price-row__visible form-check form-switch">
                  <input
                    :id="`site-price-visible-${row.item.id}`"
                    v-model="row.draft.visible"
                    type="checkbox"
                    role="switch"
                    class="form-check-input"
                    :aria-label="`Показывать на сайте: ${row.item.label}`" />
                  <label class="form-check-label small d-md-none" :for="`site-price-visible-${row.item.id}`">
                    На сайте
                  </label>
                </div>

                <div class="price-row__actions">
                  <button
                    class="btn btn-sm"
                    :class="isDirty(row) ? 'btn-primary' : 'btn-outline-secondary disabled-look'"
                    type="button"
                    :aria-disabled="row.saving || !isDirty(row) ? 'true' : null"
                    :aria-label="`Сохранить: ${row.item.label}`"
                    @click="saveRow(row)">
                    <span v-if="row.saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                    Сохранить
                  </button>
                  <button
                    v-if="isDirty(row) && !row.saving"
                    class="btn btn-sm btn-link text-secondary px-1"
                    type="button"
                    :aria-label="`Отменить изменения: ${row.item.label}`"
                    @click="resetRow(row)">
                    Отменить
                  </button>
                </div>
              </li>
            </ul>
            <p v-else class="price-group__empty text-secondary small mb-0">
              Позиций нет — в Cenník услуга показывается без цены.
            </p>
          </section>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from "vue";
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
const announcement = ref("");

const emptyNewItem = { service_id: "", label: "", price: "", visible: true };
const newItem = reactive({ ...emptyNewItem });
const newErrors = ref({});

/*
 * Order per service: `shown` is what the editor shows (the admin's latest move), `saved` is the order
 * the server returned (its own sorting, never re-sorted here). Order saves and new items of one service
 * run one after another (`chain`), so an answer never overtakes another one of the same service.
 */
const orderState = reactive({});
const newState = () => ({
  shown: [],
  saved: [],
  saving: false,
  pending: false,
  lastMove: "",
  chain: Promise.resolve(),
});

function stateOf(serviceId) {
  if (!orderState[serviceId]) {
    orderState[serviceId] = newState();
  }

  return orderState[serviceId];
}

// Runs a task of one service after the ones already started for it.
function enqueue(serviceId, task) {
  const state = stateOf(serviceId);
  const run = state.chain.then(task, task);
  state.chain = run.catch(() => {});

  return run;
}

const sameIds = (a, b) => a.length === b.length && a.every((id, index) => id === b[index]);

// Pointer drag in progress: the preview order of one service until the pointer is released.
const drag = reactive({ active: false, serviceId: "", rowId: "", ids: [], pointerId: null });

const groups = computed(() => {
  const byId = new Map(rows.value.map((row) => [row.item.id, row]));

  return services.value.map((service) => {
    // Read only: the states are created by resetOrders(), never inside this computed.
    const state = orderState[service.id] ?? newState();
    const order = drag.serviceId === service.id ? drag.ids : state.shown;
    const listed = order.map((id) => byId.get(id)).filter(Boolean);
    // Safety net: an item of this service missing from the order is shown at the end.
    const rest = rows.value.filter((row) => row.item.service_id === service.id && !order.includes(row.item.id));

    return { ...service, state, rows: [...listed, ...rest] };
  });
});

const moveId = (kind, id) => `site-price-${kind}-${id}`;

function draftOf(item) {
  return {
    label: item.label,
    price: item.price.replace(".", ","),
    visible: !item.is_hidden,
  };
}

function makeRow(item) {
  return reactive({ item, draft: draftOf(item), errors: {}, saving: false });
}

function sameDraft(a, b) {
  return a.label === b.label && String(a.price).trim() === String(b.price).trim() && a.visible === b.visible;
}

function isDirty(row) {
  return !sameDraft(row.draft, draftOf(row.item));
}

// The add form counts too once something was typed into it (the chosen service alone is kept on purpose).
const newItemStarted = () => [newItem.label, newItem.price].some((value) => String(value ?? "").trim() !== "");
const orderPending = () =>
  Object.values(orderState).some((state) => state.saving || state.pending || !sameIds(state.shown, state.saved));
const hasUnsaved = () => rows.value.some(isDirty) || newItemStarted() || orderPending();

function resetRow(row) {
  row.draft = draftOf(row.item);
  row.errors = {};
}

// Laravel 422: the first message per field.
function fieldErrors(exception) {
  const errors = exception?.response?.data?.errors || {};

  return Object.fromEntries(Object.entries(errors).map(([field, messages]) => [field, messages[0]]));
}

function resetOrders() {
  for (const key of Object.keys(orderState)) {
    delete orderState[key];
  }
  // The server sends the items in display order.
  for (const service of services.value) {
    const ids = rows.value.filter((row) => row.item.service_id === service.id).map((row) => row.item.id);
    Object.assign(stateOf(service.id), { shown: [...ids], saved: [...ids] });
  }
}

async function load() {
  if (loading.value) {
    return;
  }

  // Reload replaces the table only; the add form keeps its values.
  if (orderPending()) {
    pushFlash("Подождите, пока сохранится порядок.", "warning", 4000);
    return;
  }
  if (rows.value.some(isDirty) && !window.confirm("Есть несохранённые изменения. Обновить и потерять их?")) {
    return;
  }

  loading.value = true;

  try {
    const payload = await api.get("/site-prices", {}, { silent: true });
    cancelDrag();
    services.value = payload.services || [];
    rows.value = (payload.items || []).map(makeRow);
    resetOrders();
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

  cancelDrag();
  unavailable.value = data.message;
  loaded.value = false;
  rows.value = [];

  return true;
}

/* ----- Order: keyboard, pointer drag, saving ----- */

function announce(text) {
  // Re-set even when the text repeats, so it is read again.
  announcement.value = "";
  nextTick(() => {
    announcement.value = text;
  });
}

function labelOf(id) {
  return rows.value.find((row) => row.item.id === id)?.item.label ?? "";
}

// After a move the same control of the moved row keeps the focus (Vue moves the row in the DOM).
async function focusMoved(kind, id) {
  await nextTick();
  document.getElementById(moveId(kind, id))?.focus({ preventScroll: false });
}

function moveTo(group, row, target, focusKind = "handle") {
  if (drag.serviceId) {
    return;
  }

  const ids = group.rows.map((entry) => entry.item.id);
  const from = ids.indexOf(row.item.id);
  const to = Math.max(0, Math.min(ids.length - 1, target));

  if (from === -1 || from === to) {
    return;
  }

  ids.splice(from, 1);
  ids.splice(to, 0, row.item.id);
  applyOrder(group.id, ids, `«${row.item.label}» — позиция ${to + 1} из ${ids.length}.`);
  focusMoved(focusKind, row.item.id);
}

function onHandleKey(event, group, row) {
  if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
    return;
  }

  if (event.key === "Escape" && drag.serviceId) {
    event.preventDefault();
    cancelDrag();

    return;
  }

  const index = group.rows.indexOf(row);
  const targets = { ArrowUp: index - 1, ArrowDown: index + 1, Home: 0, End: group.rows.length - 1 };

  if (!(event.key in targets) || drag.serviceId || loading.value) {
    return;
  }

  event.preventDefault();
  moveTo(group, row, targets[event.key]);
}

let dragStart = null;

function startDrag(event, group, row) {
  if (event.button !== 0 || drag.serviceId || loading.value || group.rows.length < 2) {
    return;
  }

  const list = event.currentTarget.closest("ul");
  // Row centres in page coordinates, taken once: the list is re-rendered in the preview order while dragging.
  const centres = [...list.children].map((element) => {
    const rect = element.getBoundingClientRect();

    return { id: element.dataset.rowId, centre: rect.top + window.scrollY + rect.height / 2 };
  });

  dragStart = { y: event.clientY, centres, handle: event.currentTarget };
  // No text selection in the inputs the pointer passes over, and no scroll anchoring: rows of different
  // heights change places under the pointer, and the browser would scroll the page to compensate.
  document.body.style.userSelect = "none";
  document.documentElement.style.overflowAnchor = "none";
  Object.assign(drag, {
    active: false,
    serviceId: group.id,
    rowId: row.item.id,
    ids: group.rows.map((entry) => entry.item.id),
    pointerId: event.pointerId,
  });
  event.currentTarget.setPointerCapture?.(event.pointerId);
  window.addEventListener("pointermove", onDragMove);
  window.addEventListener("pointerup", onDragEnd);
  window.addEventListener("pointercancel", cancelDrag);
  window.addEventListener("keydown", onDragKey, true);
}

function onDragMove(event) {
  if (event.pointerId !== drag.pointerId || !dragStart) {
    return;
  }

  if (!drag.active && Math.abs(event.clientY - dragStart.y) < 4) {
    return;
  }

  drag.active = true;
  event.preventDefault();

  // Scroll the page while the pointer is near the top or bottom edge.
  const edge = 48;
  if (event.clientY < edge) {
    window.scrollBy(0, -12);
  } else if (event.clientY > window.innerHeight - edge) {
    window.scrollBy(0, 12);
  }

  const y = event.clientY + window.scrollY;
  const others = dragStart.centres.filter((entry) => entry.id !== drag.rowId);
  const index = others.filter((entry) => entry.centre < y).length;
  const ids = others.map((entry) => entry.id);
  ids.splice(index, 0, drag.rowId);

  if (!sameIds(ids, drag.ids)) {
    drag.ids = ids;
  }
}

function onDragEnd(event) {
  if (event.pointerId !== drag.pointerId) {
    return;
  }

  const { serviceId, rowId, ids, active } = drag;
  const changed = active && !sameIds(ids, stateOf(serviceId).shown);
  stopDrag();

  if (changed) {
    applyOrder(serviceId, ids, `«${labelOf(rowId)}» — позиция ${ids.indexOf(rowId) + 1} из ${ids.length}.`);
  }
}

function onDragKey(event) {
  if (event.key === "Escape") {
    event.preventDefault();
    event.stopPropagation();
    cancelDrag();
  }
}

function cancelDrag() {
  if (drag.serviceId) {
    stopDrag();
  }
}

function stopDrag() {
  if (dragStart?.handle?.hasPointerCapture?.(drag.pointerId)) {
    dragStart.handle.releasePointerCapture(drag.pointerId);
  }
  window.removeEventListener("pointermove", onDragMove);
  window.removeEventListener("pointerup", onDragEnd);
  window.removeEventListener("pointercancel", cancelDrag);
  window.removeEventListener("keydown", onDragKey, true);
  dragStart = null;
  document.body.style.userSelect = "";
  document.documentElement.style.overflowAnchor = "";
  Object.assign(drag, { active: false, serviceId: "", rowId: "", ids: [], pointerId: null });
}

// Shows the new order at once and saves it; only the order is sent, unsaved fields stay as typed.
function applyOrder(serviceId, ids, moveText) {
  if (loading.value) {
    return;
  }

  const state = stateOf(serviceId);
  state.shown = ids;
  state.lastMove = moveText;
  announce(moveText);

  // One save waiting in the queue is enough: it sends whatever order is shown when its turn comes.
  if (!state.pending) {
    state.pending = true;
    enqueue(serviceId, () => saveOrder(serviceId));
  }
}

/*
 * Takes the server's order and positions; never the other fields, which have their own save and version check.
 * Items of the service the answer does not list (none expected) keep their place at the end.
 */
function takeServerOrder(serviceId, items) {
  const byId = new Map(rows.value.map((row) => [row.item.id, row]));

  for (const item of items) {
    const row = byId.get(item.id);
    if (row) {
      row.item = { ...row.item, sort_order: item.sort_order };
    } else {
      rows.value.push(makeRow(item));
    }
  }

  const ids = items.map((item) => item.id);
  const rest = rows.value
    .filter((row) => row.item.service_id === serviceId && !ids.includes(row.item.id))
    .map((row) => row.item.id);
  const state = stateOf(serviceId);
  state.saved = [...ids, ...rest];

  // The server's order differs from the one shown (409 or no answer): a drag started on the shown order
  // would send an outdated order, so it is dropped.
  if (drag.serviceId === serviceId && !sameIds(state.saved, state.shown)) {
    cancelDrag();
  }
}

async function saveOrder(serviceId) {
  const state = stateOf(serviceId);
  state.pending = false;
  const ids = [...state.shown];

  if (sameIds(ids, state.saved)) {
    return;
  }

  state.saving = true;

  try {
    const payload = await api.post(
      "/site-prices/reorder",
      { service_id: serviceId, ids, expected_ids: state.saved },
      { silent: true }
    );
    takeServerOrder(serviceId, payload.items || []);

    if (!state.pending) {
      state.shown = [...state.saved];
      // One message: the last move and that it is saved (a second message would cut the first one off).
      announce(`${state.lastMove} Порядок сохранён.`.trim());
    }
  } catch (exception) {
    const response = exception?.response;
    const data = response?.data;

    if (response?.status === 409 && Array.isArray(data?.items)) {
      takeServerOrder(serviceId, data.items);
      pushFlash(data.message, "warning", 10000);
    } else if (markUnavailable(exception)) {
      pushFlash("Порядок не сохранён: редактор цен недоступен.", "danger", 8000);
    } else if (response?.status === 403) {
      pushFlash("Нет доступа к ценам сайта.", "danger", 5000);
    } else if (response?.status === 422) {
      pushFlash(data?.message || "Порядок не сохранён. Обновите страницу.", "danger", 8000);
    } else if (!response) {
      // No answer: the order may or may not have been saved. Show what the server has now.
      await reloadServiceOrder(serviceId);
    } else {
      pushFlash("Порядок не сохранён. Попробуйте ещё раз.", "danger", 5000);
    }

    if (loaded.value) {
      state.shown = [...state.saved];
      announce("Порядок не сохранён.");
    }
  } finally {
    state.saving = false;
  }
}

async function reloadServiceOrder(serviceId) {
  try {
    const payload = await api.get("/site-prices", {}, { silent: true });
    takeServerOrder(
      serviceId,
      (payload.items || []).filter((item) => item.service_id === serviceId)
    );
    pushFlash(
      "Нет связи с сервером. Показан порядок, который сейчас сохранён на сайте — проверьте его.",
      "warning",
      10000
    );
  } catch {
    pushFlash(
      "Нет связи с сервером: порядок мог не сохраниться. Нажмите «Обновить», когда связь вернётся.",
      "danger",
      10000
    );
  }
}

/* ----- Item fields ----- */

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
        is_hidden: !sent.visible,
        lock_version: row.item.lock_version,
      },
      { silent: true }
    );
    row.item = payload.data;
    if (sameDraft(row.draft, sent)) {
      row.draft = draftOf(row.item);
    }
    pushFlash(`Сохранено: ${row.item.label} — od ${row.item.price_formatted}`);
  } catch (exception) {
    const status = exception?.response?.status;

    if (status === 422) {
      row.errors = fieldErrors(exception);
      pushFlash("Проверьте поля позиции.", "danger", 5000);
    } else if (status === 409 && exception.response.data?.item) {
      // Someone else saved first: the admin's values stay in the fields, the next save is based on the current version.
      row.item = exception.response.data.item;
      pushFlash(
        `Эту позицию уже изменили в другом окне. Сейчас на сайте: «${row.item.label}» — od ${row.item.price_formatted}${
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

  const send = () =>
    api.post(
      "/site-prices",
      {
        service_id: sent.service_id,
        label: sent.label,
        price: String(sent.price),
        is_hidden: !sent.visible,
      },
      { silent: true }
    );

  try {
    // In the queue of its service: an order save of that service never overlaps with it.
    const known = services.value.some((service) => service.id === sent.service_id);
    const payload = await (known ? enqueue(sent.service_id, send) : send());
    const item = payload.data;
    if (!rows.value.some((row) => row.item.id === item.id)) {
      rows.value.push(makeRow(item));
    }
    // The server puts a new item at the end of its service.
    const state = stateOf(item.service_id);
    state.saved = [...state.saved.filter((id) => id !== item.id), item.id];
    state.shown = [...state.shown.filter((id) => id !== item.id), item.id];
    if (drag.serviceId === item.service_id) {
      cancelDrag();
    }
    pushFlash(`Позиция добавлена: ${item.label} — od ${item.price_formatted}`);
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

onBeforeUnmount(() => {
  cancelDrag();
  window.removeEventListener("beforeunload", warnBeforeUnload);
});
</script>

<style scoped>
.new-visible {
  min-height: calc(1.5em + 0.75rem + 2px);
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding-left: 0;
}

.new-visible .form-check-input {
  margin: 0;
  float: none;
}

.site-prices {
  padding: 0 1rem 0.5rem;
}

/* One grid for the column head and every row, so the columns line up across services. */
.price-row {
  display: grid;
  grid-template-columns: 5rem minmax(0, 1fr) 11rem 5.5rem 11.5rem;
  align-items: start;
  gap: 0.5rem;
  padding: 0.35rem 0;
}

.price-row--head {
  padding-top: 0.6rem;
  color: #6c757d;
  font-size: 0.8rem;
  font-weight: 600;
}

.price-group {
  border-top: 1px solid #dee2e6;
  padding-top: 0.5rem;
}

.price-group:first-of-type {
  border-top: 0;
}

.price-group__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.25rem 0.75rem;
  padding: 0.4rem 0;
}

.price-group__title {
  margin: 0;
  font-size: 0.95rem;
  font-weight: 600;
}

.price-group__list {
  list-style: none;
  margin: 0;
  padding: 0;
}

.price-group__empty {
  padding: 0 0 0.6rem 2.5rem;
}

.price-row + .price-row {
  border-top: 1px solid #f1f3f5;
}

.price-row__move {
  display: flex;
  align-items: center;
}

.move-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 1.5rem;
  height: calc(1.5em + 0.5rem + 2px);
  padding: 0;
  border: 1px solid transparent;
  border-radius: 0.25rem;
  background: transparent;
  color: #6c757d;
  font-size: 0.8rem;
}

.move-btn:hover:not([aria-disabled="true"]) {
  background: #f1f3f5;
  color: #212529;
}

.move-btn[aria-disabled="true"] {
  opacity: 0.3;
  cursor: default;
}

.move-btn:focus-visible {
  outline: 2px solid #0d6efd;
  outline-offset: 1px;
}

.drag-handle {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2rem;
  height: calc(1.5em + 0.5rem + 2px);
  padding: 0;
  border: 1px solid transparent;
  border-radius: 0.25rem;
  background: transparent;
  color: #6c757d;
  cursor: grab;
  /* The finger drags the row instead of scrolling the page. */
  touch-action: none;
}

.drag-handle:hover {
  background: #f1f3f5;
  color: #212529;
}

.drag-handle:focus-visible {
  outline: 2px solid #0d6efd;
  outline-offset: 1px;
}

.row-dragging {
  background: #e7f1ff;
  border-radius: 0.25rem;
  box-shadow: 0 0 0 1px #9ec5fe;
}

.row-dragging .drag-handle {
  cursor: grabbing;
}

.price-row__visible {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.4rem;
  min-height: calc(1.5em + 0.5rem + 2px);
  margin: 0;
  padding-left: 0;
}

.price-row__visible .form-check-input {
  float: none;
  margin: 0;
}

.price-row__actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.25rem;
}

.disabled-look {
  opacity: 0.65;
  cursor: default;
}

.row-hidden .price-row__label .form-control,
.row-hidden .price-row__price .form-control {
  background-color: #f8f9fa;
  color: #6c757d;
}

/* Phone and small tablet: the row wraps into two lines, never a horizontal scroll. */
@media (max-width: 767.98px) {
  .site-prices {
    padding: 0 0.75rem 0.5rem;
  }

  .price-row {
    grid-template-columns: 2.5rem minmax(0, 1fr) auto;
    grid-template-areas:
      "handle label label"
      "handle price visible"
      "handle actions actions";
    row-gap: 0.4rem;
    padding: 0.6rem 0;
  }

  /* Up, handle and down stacked on the left, each a comfortable touch target. */
  .price-row__move {
    grid-area: handle;
    flex-direction: column;
    align-self: start;
  }

  .move-btn,
  .drag-handle {
    width: 2.5rem;
    height: 2.5rem;
  }

  .price-row__label {
    grid-area: label;
  }

  .price-row__price {
    grid-area: price;
  }

  .price-row__visible {
    grid-area: visible;
    justify-content: flex-start;
  }

  .price-row__actions {
    grid-area: actions;
  }

  .price-group__empty {
    padding-left: 0;
  }
}
</style>
