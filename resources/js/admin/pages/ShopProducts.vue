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
                class="btn btn-sm btn-outline-secondary me-1"
                type="button"
                :aria-label="`Остаток: ${item.title}`"
                @click="openStock(item)">
                Остаток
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
      <form id="shop-product-form" novalidate @submit.prevent="saveProduct">
        <div v-if="productMessage" class="alert alert-warning small" role="alert">{{ productMessage }}</div>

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
        <button class="btn btn-primary" type="submit" form="shop-product-form" :disabled="saving">
          <span v-if="saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
          Сохранить
        </button>
      </template>
    </BaseModal>

    <BaseModal id="shop-stock-modal" ref="stockModal" title="Изменить остаток" static-backdrop>
      <form v-if="stockItem" id="shop-stock-form" novalidate @submit.prevent="saveStock">
        <p class="mb-2 fw-semibold product-title">{{ stockItem.title }}</p>
        <p class="small text-secondary">
          На складе {{ stockItem.stock_quantity }}, отложено {{ stockItem.held_quantity }}, свободно
          {{ stockItem.available_quantity }}.
        </p>
        <div v-if="stockMessage" class="alert alert-warning small" role="alert">{{ stockMessage }}</div>
        <div class="mb-3">
          <label class="form-label" for="shop-stock-operation">Действие</label>
          <select id="shop-stock-operation" v-model="stock.operation" class="form-select">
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
            :class="{ 'is-invalid': stockError }" />
          <div v-if="stockError" class="invalid-feedback">{{ stockError }}</div>
        </div>
      </form>
      <template #footer="{ close }">
        <button class="btn btn-outline-secondary" type="button" :disabled="saving" @click="close">Закрыть</button>
        <button class="btn btn-primary" type="submit" form="shop-stock-form" :disabled="saving">
          <span v-if="saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
          Применить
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

const items = ref([]);
const loading = ref(false);
const loaded = ref(false);
const saving = ref(false);
const error = ref("");

const productModal = ref(null);
const photoInput = ref(null);
const editingId = ref(null);
const lockVersion = ref(null);
const photoUrl = ref(null);
const productErrors = ref({});
const productMessage = ref("");
const draft = reactive({ title: "", description: "", price: "", stock_quantity: 0, is_published: false });

const stockModal = ref(null);
const stockItem = ref(null);
const stockMessage = ref("");
const stockError = ref("");
const stock = reactive({ operation: "sale", quantity: 1 });

async function load() {
  if (loading.value) {
    return;
  }

  loading.value = true;

  try {
    const payload = await api.get("/shop-products", {}, { silent: true });
    items.value = payload.data || [];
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

function openProduct(item) {
  editingId.value = item?.id ?? null;
  lockVersion.value = item?.lock_version ?? null;
  photoUrl.value = item?.photo_url ?? null;
  productErrors.value = {};
  productMessage.value = "";
  photoInput.value.value = "";
  Object.assign(draft, {
    title: item?.title ?? "",
    description: item?.description ?? "",
    price: item?.price.replace(".", ",") ?? "",
    stock_quantity: 0,
    is_published: item?.is_published ?? false,
  });
  productModal.value.open();
}

const openCreate = () => openProduct(null);
const openEdit = (item) => openProduct(item);

async function saveProduct() {
  if (saving.value) {
    return;
  }

  saving.value = true;
  productErrors.value = {};
  productMessage.value = "";
  const file = photoInput.value.files[0];
  const { stock_quantity: stockQuantity, ...values } = draft;

  try {
    const payload = editingId.value
      ? await api.patch(
          `/shop-products/${editingId.value}`,
          { ...values, lock_version: lockVersion.value },
          { silent: true }
        )
      : await api.post("/shop-products", { ...values, stock_quantity: stockQuantity }, { silent: true });
    replaceItem(payload.data);
    // From here on the product exists: if only the photo fails, the next save updates it.
    editingId.value = payload.data.id;
    lockVersion.value = payload.data.lock_version;

    if (file && !(await uploadPhoto(file))) {
      return;
    }

    pushFlash(`Сохранено: ${payload.data.title}`);
    productModal.value.close();
  } catch (exception) {
    const response = exception?.response;

    if (response?.status === 422) {
      productErrors.value = fieldErrors(exception);
    } else if (response?.status === 409 && response.data?.item) {
      // The admin's values stay in the form; the next save is based on the current version.
      const current = response.data.item;
      replaceItem(current);
      lockVersion.value = current.lock_version;
      productMessage.value = `${response.data.message} Сейчас сохранено: «${current.title}», ${
        current.price_formatted
      }, ${current.is_published ? "опубликован" : "скрыт"}.`;
    } else if (!response && !editingId.value) {
      await load();
      productMessage.value =
        "Нет ответа от сервера: товар мог сохраниться. Прежде чем повторить, проверьте, нет ли его уже в списке.";
    } else {
      productMessage.value = failureText(exception);
    }
  } finally {
    saving.value = false;
  }
}

async function uploadPhoto(file) {
  const body = new FormData();
  body.append("photo", file);

  try {
    const payload = await api.post(`/shop-products/${editingId.value}/photo`, body, { silent: true });
    takePhoto(payload.data);

    return true;
  } catch (exception) {
    const status = exception?.response?.status;
    productErrors.value = {
      photo:
        status === 422
          ? fieldErrors(exception).photo
          : status === 413
          ? "Фото слишком большое для сервера."
          : "Фото не загрузилось. Попробуйте ещё раз.",
    };
    productMessage.value = "Данные товара сохранены, но фото — нет.";

    return false;
  }
}

// Only the photo: the other fields may have been changed by someone else and have their own version check.
function takePhoto(item) {
  photoUrl.value = item.photo_url;
  const row = items.value.find((entry) => entry.id === item.id);
  if (row) {
    row.photo_url = item.photo_url;
  }
}

async function removePhoto() {
  if (saving.value || !window.confirm("Удалить фото товара?")) {
    return;
  }

  saving.value = true;

  try {
    const payload = await api.delete(`/shop-products/${editingId.value}/photo`);
    takePhoto(payload.data);
  } catch {
    // The API client has already shown the error.
  } finally {
    saving.value = false;
  }
}

/* ----- Stock ----- */

function openStock(item) {
  stockItem.value = item;
  stockMessage.value = "";
  stockError.value = "";
  Object.assign(stock, { operation: "sale", quantity: 1 });
  stockModal.value.open();
}

async function saveStock() {
  if (saving.value) {
    return;
  }

  saving.value = true;
  stockMessage.value = "";
  stockError.value = "";

  try {
    const payload = await api.post(
      `/shop-products/${stockItem.value.id}/stock`,
      { ...stock, lock_version: stockItem.value.lock_version },
      { silent: true }
    );
    replaceItem(payload.data);
    pushFlash(`${payload.data.title}: на складе ${payload.data.stock_quantity} шт.`);
    stockModal.value.close();
  } catch (exception) {
    const response = exception?.response;

    if (response?.status === 422) {
      stockError.value = Object.values(fieldErrors(exception))[0];
    } else if (response?.status === 409 && response.data?.item) {
      replaceItem(response.data.item);
      stockItem.value = response.data.item;
      stockMessage.value = response.data.message;
    } else if (!response) {
      // The version the admin saw is sent again, so a repeat never counts twice.
      stockMessage.value = "Нет ответа от сервера. Нажмите «Применить» ещё раз — дважды изменение не применится.";
    } else {
      stockMessage.value = failureText(exception);
    }
  } finally {
    saving.value = false;
  }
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

.product-title {
  min-width: 160px;
  overflow-wrap: anywhere;
}
</style>
