<template>
  <div class="card shadow-sm">
    <div class="card-header fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span>Товары на сайте</span>
      <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-sm btn-outline-secondary" type="button" :disabled="loading" @click="load">
          <span v-if="loading" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
          <i v-else class="bi bi-arrow-clockwise me-1" />
          Обновить
        </button>
        <button class="btn btn-sm btn-success" type="button" :disabled="!loaded" @click="openCreate">
          Добавить товар
        </button>
      </div>
    </div>

    <div v-if="error" class="alert alert-danger rounded-0 mb-0" role="alert">{{ error }}</div>

    <p class="small text-secondary px-3 pt-3 mb-2">
      Свободно = на складе − отложено по подтверждённым резервам. Новая заявка товар не откладывает, пока её не
      подтвердили. Товар нельзя удалить — снимите его с публикации.
    </p>

    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead>
          <tr>
            <th>Фото</th>
            <th>Название</th>
            <th>Цена</th>
            <th class="text-end">На складе</th>
            <th class="text-end">Отложено</th>
            <th class="text-end">Свободно</th>
            <th>На сайте</th>
            <th />
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in items" :key="item.id">
            <td>
              <img v-if="item.photo_url" :src="item.photo_url" alt="" class="product-photo" />
              <span v-else class="text-secondary small">Нет</span>
            </td>
            <td class="product-title">{{ item.title }}</td>
            <td class="text-nowrap">{{ item.price_formatted }}</td>
            <td class="text-end">{{ item.stock_quantity }}</td>
            <td class="text-end">{{ item.held_quantity }}</td>
            <td class="text-end fw-semibold">{{ item.available_quantity }}</td>
            <td>
              <span class="badge" :class="item.is_published ? 'text-bg-success' : 'text-bg-secondary'">
                {{ item.is_published ? "Опубликован" : "Скрыт" }}
              </span>
            </td>
            <td class="text-end text-nowrap">
              <button
                class="btn btn-sm me-1"
                :class="unknownIds.includes(item.id) ? 'btn-warning' : 'btn-outline-secondary'"
                type="button"
                :aria-label="`${unknownIds.includes(item.id) ? 'Проверить остаток' : 'Остаток'}: ${item.title}`"
                @click="openStock(item)">
                {{ unknownIds.includes(item.id) ? "Проверить остаток" : "Остаток" }}
              </button>
              <button
                class="btn btn-sm btn-outline-primary"
                type="button"
                :aria-label="`Изменить: ${item.title}`"
                @click="openEdit(item)">
                Изменить
              </button>
            </td>
          </tr>
          <tr v-if="!items.length && !error">
            <td colspan="8" class="text-center text-secondary py-4">
              {{ loaded ? "Товаров пока нет." : "Загрузка…" }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <BaseModal
      id="shop-product-modal"
      ref="productModal"
      :title="editingId ? 'Изменить товар' : 'Новый товар'"
      static-backdrop>
      <!-- inert while saving: nothing typed meanwhile can get lost when the answer arrives. -->
      <form id="shop-product-form" novalidate :inert="saving" @submit.prevent="saveProduct">
        <div v-if="productMessage" class="alert alert-warning small" role="alert">{{ productMessage }}</div>

        <div v-for="conflict in conflicts" :key="conflict.field" class="alert alert-danger small" role="alert">
          <p class="fw-semibold mb-1">{{ productFields[conflict.field] }}: изменено и вами, и в другом окне</p>
          <p class="conflict-value mb-1">Сейчас сохранено: {{ conflict.current || "пусто" }}</p>
          <p class="conflict-value mb-2">У вас: {{ draft[conflict.field] || "пусто" }}</p>
          <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-sm btn-outline-dark" type="button" @click="resolveConflict(conflict, true)">
              Взять сохранённое
            </button>
            <button class="btn btn-sm btn-outline-dark" type="button" @click="resolveConflict(conflict, false)">
              Оставить моё
            </button>
          </div>
        </div>

        <div class="mb-3">
          <label class="form-label" for="shop-product-title">Название (как на сайте, по-словацки)</label>
          <input
            id="shop-product-title"
            v-model="draft.title"
            type="text"
            maxlength="150"
            class="form-control"
            :class="{ 'is-invalid': productErrors.title }" />
          <div v-if="productErrors.title" class="invalid-feedback">{{ productErrors.title }}</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="shop-product-description">Описание (по-словацки)</label>
          <textarea
            id="shop-product-description"
            v-model="draft.description"
            rows="4"
            maxlength="2000"
            class="form-control"
            :class="{ 'is-invalid': productErrors.description }"></textarea>
          <div v-if="productErrors.description" class="invalid-feedback">{{ productErrors.description }}</div>
        </div>
        <div class="row g-3 mb-3">
          <div class="col-sm-6">
            <label class="form-label" for="shop-product-price">Цена, EUR</label>
            <input
              id="shop-product-price"
              v-model="draft.price"
              type="text"
              inputmode="decimal"
              autocomplete="off"
              placeholder="45,50"
              class="form-control"
              :class="{ 'is-invalid': productErrors.price }" />
            <div v-if="productErrors.price" class="invalid-feedback">{{ productErrors.price }}</div>
          </div>
          <div v-if="!editingId" class="col-sm-6">
            <label class="form-label" for="shop-product-stock">На складе, шт.</label>
            <input
              id="shop-product-stock"
              v-model="draft.stock_quantity"
              type="number"
              min="0"
              step="1"
              class="form-control"
              :class="{ 'is-invalid': productErrors.stock_quantity }" />
            <div v-if="productErrors.stock_quantity" class="invalid-feedback">{{ productErrors.stock_quantity }}</div>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="shop-product-photo">Фото (JPG, PNG или WebP, до 5 МБ)</label>
          <div v-if="photoUrl" class="d-flex align-items-center gap-3 mb-2">
            <img :src="photoUrl" alt="Текущее фото" class="product-photo" />
            <button class="btn btn-sm btn-outline-danger" type="button" :disabled="saving" @click="removePhoto">
              Удалить фото
            </button>
          </div>
          <input
            id="shop-product-photo"
            ref="photoInput"
            type="file"
            accept="image/jpeg,image/png,image/webp"
            class="form-control"
            :class="{ 'is-invalid': productErrors.photo }" />
          <div v-if="productErrors.photo" class="invalid-feedback">{{ productErrors.photo }}</div>
        </div>
        <div class="form-check form-switch">
          <input
            id="shop-product-published"
            v-model="draft.is_published"
            type="checkbox"
            role="switch"
            class="form-check-input" />
          <label class="form-check-label" for="shop-product-published">Показывать на сайте</label>
        </div>
      </form>
      <template #footer="{ close }">
        <button class="btn btn-outline-secondary" type="button" :disabled="saving" @click="close">Закрыть</button>
        <button
          class="btn btn-primary"
          type="submit"
          form="shop-product-form"
          :disabled="saving || conflicts.length > 0 || createUnknown">
          <span v-if="saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
          Сохранить
        </button>
      </template>
    </BaseModal>

    <BaseModal id="shop-stock-modal" ref="stockModal" title="Изменить остаток" static-backdrop>
      <form v-if="stockItem" id="shop-stock-form" novalidate :inert="saving" @submit.prevent="saveStock">
        <p class="mb-2 fw-semibold product-title">{{ stockItem.title }}</p>
        <p class="small text-secondary">
          На складе {{ stockItem.stock_quantity }}, отложено {{ stockItem.held_quantity }}, свободно
          {{ stockItem.available_quantity }}.
        </p>
        <div v-if="stockMessage" class="alert alert-warning small" role="alert">{{ stockMessage }}</div>
        <div class="mb-3">
          <label class="form-label" for="shop-stock-operation">Действие</label>
          <select
            id="shop-stock-operation"
            v-model="stock.operation"
            class="form-select"
            :disabled="stockUnknown !== null">
            <option value="sale">Продажа в салоне (−)</option>
            <option value="restock">Поступление (+)</option>
            <option value="count">Пересчёт: указать точный остаток</option>
          </select>
        </div>
        <div>
          <label class="form-label" for="shop-stock-quantity">
            {{ stock.operation === "count" ? "Всего на складе, шт. (вместе с отложенными)" : "Количество, шт." }}
          </label>
          <input
            id="shop-stock-quantity"
            v-model="stock.quantity"
            type="number"
            min="0"
            step="1"
            class="form-control"
            :class="{ 'is-invalid': stockError }"
            :disabled="stockUnknown !== null" />
          <div v-if="stockError" class="invalid-feedback">{{ stockError }}</div>
        </div>
      </form>
      <template #footer="{ close }">
        <button class="btn btn-outline-secondary" type="button" :disabled="saving" @click="close">Закрыть</button>
        <button class="btn btn-primary" type="submit" form="shop-stock-form" :disabled="saving">
          <span v-if="saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
          {{ stockUnknown ? "Узнать результат" : "Применить" }}
        </button>
      </template>
    </BaseModal>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from "vue";
import BaseModal from "../components/BaseModal.vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { formValues, productFields, rebase } from "../services/productDraft";
import { StockNotStoredError, createStockAttempts, newKey, stockOutcome } from "../services/stockAttempts";

const items = ref([]);
const loading = ref(false);
const loaded = ref(false);
const saving = ref(false);
const error = ref("");

const productModal = ref(null);
const photoInput = ref(null);
const editingId = ref(null);
const lockVersion = ref(null);
// The saved values the form was started from or last reconciled with.
const base = ref(formValues(null));
// The photo shown in the form: replaced or removed only while it is still the saved one.
const photoUrl = ref(null);
const photoId = ref(null);
const productErrors = ref({});
const productMessage = ref("");
const createUnknown = ref(false);
// Fields changed both here and elsewhere: [{ field, current }]. Nothing is saved until each one is decided.
const conflicts = ref([]);
const draft = reactive({ title: "", description: "", price: "", stock_quantity: 0, is_published: false });

const stockModal = ref(null);
const stockItem = ref(null);
const stockMessage = ref("");
const stockError = ref("");
const stock = reactive({ operation: "sale", quantity: 1 });
// The sent change shown in the form whose result is not known, or null. It can only be checked, not edited.
const stockUnknown = ref(null);
const unknownIds = ref([]);
// Read on every use: with blocked storage even window.localStorage itself throws, which the service handles.
const stockAttempts = createStockAttempts(
  {
    getItem: (name) => window.localStorage.getItem(name),
    setItem: (name, value) => window.localStorage.setItem(name, value),
    removeItem: (name) => window.localStorage.removeItem(name),
  },
  newKey
);

function refreshUnknown() {
  unknownIds.value = items.value
    .map((item) => item.id)
    .filter((id) => {
      try {
        return stockAttempts.unknown(id) !== null;
      } catch {
        // Not readable: there may be an unknown change, the form explains what to do.
        return true;
      }
    });
}

async function load() {
  if (loading.value) {
    return;
  }

  loading.value = true;

  try {
    const payload = await api.get("/shop-products", {}, { silent: true });
    items.value = payload.data || [];
    refreshUnknown();
    error.value = "";
    loaded.value = true;
  } catch (exception) {
    const response = exception?.response;
    error.value =
      response?.status === 403
        ? "Нет доступа к товарам."
        : response?.data?.code === "shop_unavailable"
        ? response.data.message
        : "Не удалось загрузить товары. Нажмите «Обновить».";
  } finally {
    loading.value = false;
  }
}

function replaceItem(item) {
  const index = items.value.findIndex((entry) => entry.id === item.id);

  if (index === -1) {
    items.value.push(item);
  } else {
    items.value[index] = item;
  }
}

// Laravel 422: the first message per field.
function fieldErrors(exception) {
  return Object.fromEntries(
    Object.entries(exception.response.data?.errors || {}).map(([field, messages]) => [field, messages[0]])
  );
}

function failureText(exception) {
  return exception?.response?.data?.code === "shop_unavailable"
    ? exception.response.data.message
    : "Не удалось сохранить. Попробуйте ещё раз.";
}

/* ----- Product ----- */

/*
 * Bases the next save on the returned product, after comparing it with what the admin knows and with the form.
 * Returns true when the form shows exactly what is saved; otherwise the admin has to look at it again.
 * The photo is not taken over: it has its own check.
 */
function moveTo(item, known, message) {
  const result = rebase(known, item, { ...draft });
  replaceItem(item);
  editingId.value = item.id;
  lockVersion.value = result.lockVersion;
  base.value = result.base;
  Object.assign(draft, result.values);
  conflicts.value = result.conflicts;

  if (!result.saved) {
    productMessage.value = [
      message,
      result.updated.length
        ? `В форму взяты новые значения: ${result.updated.map((field) => productFields[field]).join(", ")}.`
        : "",
      result.conflicts.length ? "Выберите значение для полей ниже." : "Проверьте форму и сохраните ещё раз.",
      photoInput.value.files.length ? "Выбранное фото ещё не загружено." : "",
    ]
      .filter(Boolean)
      .join(" ");
  }

  return result.saved;
}

function openProduct(item) {
  createUnknown.value = false;
  editingId.value = item?.id ?? null;
  lockVersion.value = item?.lock_version ?? null;
  base.value = formValues(item);
  photoUrl.value = item?.photo_url ?? null;
  photoId.value = item?.photo_id ?? null;
  productErrors.value = {};
  productMessage.value = "";
  conflicts.value = [];
  photoInput.value.value = "";
  Object.assign(draft, { ...formValues(item), stock_quantity: 0 });
  productModal.value.open();
}

const openCreate = () => openProduct(null);
const openEdit = (item) => openProduct(item);

async function saveProduct() {
  if (saving.value || conflicts.value.length || createUnknown.value) {
    return;
  }

  saving.value = true;
  productErrors.value = {};
  productMessage.value = "";
  const file = photoInput.value.files[0];
  const { stock_quantity: stockQuantity, ...values } = draft;

  try {
    const item = editingId.value
      ? await updateProduct(values)
      : (await api.post("/shop-products", { ...values, stock_quantity: stockQuantity }, { silent: true })).data;

    if (!item) {
      if (!editingId.value) {
        createUnknown.value = true;
        await load();
        productMessage.value =
          "Результат создания неизвестен. Закройте форму, обновите и проверьте список товаров перед новой попыткой.";
      }
      return;
    }

    // From here on the product exists: if only the photo fails, the next save updates it. The answer is compared
    // with what was sent, so that a change made by someone else right after this save is shown, not overwritten.
    if (!moveTo(item, values, "Ваши данные сохранены, но сразу после этого товар изменили в другом окне.")) {
      return;
    }

    if (file && !(await uploadPhoto(file))) {
      return;
    }

    pushFlash(`Сохранено: ${item.title}`);
    productModal.value.close();
  } catch (exception) {
    const response = exception?.response;

    if (response?.status === 422) {
      productErrors.value = fieldErrors(exception);
    } else if ((!response || response.status >= 500) && !editingId.value) {
      createUnknown.value = true;
      await load();
      productMessage.value =
        "Товар мог сохраниться. Повтор из этой формы заблокирован: закройте её, обновите и проверьте список товаров перед новой попыткой.";
    } else if (!response) {
      productMessage.value =
        "Нет ответа от сервера: изменения могли сохраниться. Сохраните ещё раз — чужие изменения не будут затёрты.";
    } else {
      productMessage.value = failureText(exception);
    }
  } finally {
    saving.value = false;
  }
}

/*
 * Returns the saved product, or null when it was changed meanwhile and the admin has to look at the form again:
 * fields only the other side changed are taken over, fields changed on both sides wait for a decision.
 */
async function updateProduct(values) {
  try {
    const payload = await api.patch(
      `/shop-products/${editingId.value}`,
      { ...values, lock_version: lockVersion.value },
      { silent: true }
    );

    return payload.data;
  } catch (exception) {
    const response = exception?.response;

    if (response?.status !== 409 || !response.data?.item) {
      throw exception;
    }

    // Already saved as it is in the form, e.g. a repeat after a lost answer: goes on as a successful save.
    return moveTo(response.data.item, base.value, response.data.message) ? response.data.item : null;
  }
}

function resolveConflict(conflict, takeCurrent) {
  if (takeCurrent) {
    draft[conflict.field] = conflict.current;
  }
  conflicts.value = conflicts.value.filter((entry) => entry.field !== conflict.field);

  if (!conflicts.value.length) {
    productMessage.value = "Ещё не сохранено: проверьте форму и нажмите «Сохранить».";
  }
}

async function uploadPhoto(file) {
  const body = new FormData();
  body.append("photo", file);
  body.append("expected_photo", photoId.value ?? "");

  try {
    const payload = await api.post(`/shop-products/${editingId.value}/photo`, body, { silent: true });
    takePhoto(payload.data);

    return true;
  } catch (exception) {
    const response = exception?.response;
    productMessage.value = "Данные товара сохранены, но фото — нет.";

    if (response?.status === 409 && response.data?.item) {
      takePhoto(response.data.item);
      productErrors.value = {
        photo: `${response.data.message} Если нужен выбранный файл, сохраните ещё раз; если нет — закройте форму.`,
      };
    } else if (response?.status === 422) {
      const errors = fieldErrors(exception);
      productErrors.value = { photo: errors.photo ?? errors.expected_photo };
    } else if (response?.status === 413) {
      productErrors.value = { photo: "Фото слишком большое для сервера." };
    } else if (!response) {
      productMessage.value = "Данные товара сохранены.";
      productErrors.value = {
        photo: "Нет ответа от сервера: фото могло загрузиться. Закройте форму и обновите список.",
      };
    } else {
      productErrors.value = { photo: "Фото не загрузилось. Попробуйте ещё раз." };
    }

    return false;
  }
}

// Only the photo: the other fields may have been changed by someone else and have their own version check.
function takePhoto(item) {
  photoUrl.value = item.photo_url;
  photoId.value = item.photo_id;
  const row = items.value.find((entry) => entry.id === item.id);
  if (row) {
    row.photo_url = item.photo_url;
    row.photo_id = item.photo_id;
  }
}

async function removePhoto() {
  if (saving.value || !window.confirm("Удалить фото товара?")) {
    return;
  }

  saving.value = true;

  try {
    const expected = encodeURIComponent(photoId.value);
    const payload = await api.delete(`/shop-products/${editingId.value}/photo?expected_photo=${expected}`);
    takePhoto(payload.data);
  } catch (exception) {
    // The API client has already shown the error. A photo replaced meanwhile is kept and shown.
    if (exception?.response?.status === 409 && exception.response.data?.item) {
      takePhoto(exception.response.data.item);
    }
  } finally {
    saving.value = false;
  }
}

/* ----- Stock ----- */

function openStock(item) {
  stockItem.value = item;
  stockMessage.value = "";
  stockError.value = "";
  stockUnknown.value = null;
  Object.assign(stock, { operation: "sale", quantity: 1 });

  try {
    const unknown = stockAttempts.unknown(item.id);
    if (unknown) {
      showUnknown(unknown);
    }
  } catch (exception) {
    showNotStored(exception);
  }

  stockModal.value.open();
}

// Without a stored key a repeat could count twice, so nothing is sent until the browser can keep it.
function showNotStored(exception) {
  if (!(exception instanceof StockNotStoredError)) {
    throw exception;
  }

  const reason = "браузер не может надёжно сохранить данные сайта, а без этого повтор может быть посчитан дважды.";
  stockMessage.value = stockUnknown.value
    ? `Проверка не отправлена: ${reason} Результат изменения ниже всё ещё неизвестен — не вводите его заново ` +
      "ни здесь, ни в другом браузере. Разрешите сайту хранить данные или освободите место на диске, затем " +
      "нажмите «Узнать результат»."
    : `Ничего не отправлено: ${reason} Обновление страницы не поможет. Разрешите сайту хранить данные, ` +
      "освободите место на диске или откройте админку в другом браузере. Затем сверьте остаток и введите " +
      "изменение. Если результат прошлого изменения этого товара остался неизвестен, сначала пересчитайте товар.";
}

function showUnknown(body) {
  stockUnknown.value = body;
  Object.assign(stock, { operation: body.operation, quantity: body.quantity });
  stockMessage.value =
    "Результат неизвестен: изменение ниже отправлено, но понятного ответа нет. Остаток выше может быть устаревшим. " +
    "Новое изменение можно ввести только после проверки. «Узнать результат» не посчитает его второй раз; " +
    "если оно не дошло до сервера, оно применится сейчас.";
}

// Another tab has sent or finished a change since this form was opened: nothing is sent from here.
async function showOtherTab(productId) {
  try {
    const unknown = stockAttempts.unknown(productId);
    if (unknown) {
      showUnknown(unknown);
      return;
    }
  } catch (exception) {
    showNotStored(exception);
    return;
  }

  stockUnknown.value = null;
  stock.quantity = "";
  stockMessage.value =
    "Ничего не отправлено: результат этого изменения уже получен в другой вкладке или данные сайта в браузере " +
    "очищены. Изменение могло примениться. Сверьте остаток и только затем, если нужно, введите новое.";
  saving.value = true;
  await load();
  stockItem.value = items.value.find((item) => item.id === productId) ?? stockItem.value;
  saving.value = false;
}

async function saveStock() {
  if (saving.value) {
    return;
  }

  stockError.value = "";
  const productId = stockItem.value.id;
  let body;

  try {
    // An unknown change is sent again exactly as it was, never with the current form or version.
    body = stockAttempts.begin(
      productId,
      { ...stock, lock_version: stockItem.value.lock_version },
      stockUnknown.value?.idempotency_key
    );
  } catch (exception) {
    showNotStored(exception);
    return;
  }

  if (!body) {
    await showOtherTab(productId);
    return;
  }

  saving.value = true;
  stockMessage.value = "";
  let response;

  try {
    response = { status: 200, data: await api.post(`/shop-products/${productId}/stock`, body, { silent: true }) };
  } catch (exception) {
    response = exception?.response;
  }

  const outcome = stockOutcome(response);
  stockAttempts.settle(productId, outcome, body.idempotency_key);
  saving.value = false;

  if (outcome === "unknown") {
    showUnknown(body);
    refreshUnknown();
    return;
  }

  const { data } = response;
  stockUnknown.value = null;

  if (outcome === "done") {
    const { stock_before: before, stock_after: after, replayed } = data.adjustment;
    replaceItem(data.data);
    pushFlash(
      replayed
        ? `${data.data.title}: изменение уже было применено (${before} → ${after}), второй раз не посчитано. ` +
            `Сейчас на складе ${data.data.stock_quantity} шт.`
        : `${data.data.title}: на складе ${data.data.stock_quantity} шт.`,
      "success",
      replayed ? 8000 : 3000
    );
    stockModal.value.close();
  } else if (data.item) {
    replaceItem(data.item);
    stockItem.value = data.item;
    stockMessage.value = data.message;
    if (outcome === "rejected") {
      // Based on an outdated stock: the quantity has to be entered again.
      stock.quantity = "";
    }
  } else {
    stockError.value = Object.values(data.errors)[0][0];
  }

  refreshUnknown();
}

onMounted(load);
</script>

<style scoped>
.product-photo {
  width: 56px;
  height: 56px;
  object-fit: cover;
  border-radius: 0.25rem;
}

.conflict-value {
  white-space: pre-line;
  overflow-wrap: anywhere;
}

.product-title {
  min-width: 160px;
  overflow-wrap: anywhere;
}
</style>
