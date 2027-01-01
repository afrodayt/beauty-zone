<template>
  <div class="card shadow-sm">
    <div class="card-header fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span>Резервы товаров</span>
      <div class="d-flex flex-wrap align-items-center gap-2">
        <select
          v-model="status"
          class="form-select form-select-sm w-auto"
          aria-label="Статус"
          @change="setStatus(status)">
          <option value="">Все статусы</option>
          <option v-for="(view, value) in statuses" :key="value" :value="value">{{ view.label }}</option>
        </select>
        <button
          class="btn btn-sm btn-outline-secondary"
          type="button"
          :disabled="loading"
          @click="load(meta.current_page)">
          <span v-if="loading" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
          <i v-else class="bi bi-arrow-clockwise me-1" />
          Обновить
        </button>
      </div>
    </div>

    <div v-if="error" class="alert alert-danger rounded-0 mb-0" role="alert">{{ error }}</div>

    <p class="small text-secondary px-3 pt-3 mb-2">
      Резерв ни к чему не обязывает клиента: отказ бесплатный, покупка и оплата только в салоне. Клиенту ничего не
      отправляется автоматически — свяжитесь с ним сами. Срок самовывоза только напоминает: резерв не отменяется сам.
    </p>

    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead>
          <tr>
            <th>Поступила</th>
            <th>Клиент</th>
            <th>Товар</th>
            <th>Статус</th>
            <th>Самовывоз до</th>
            <th />
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in items" :key="item.id">
            <td class="text-nowrap">{{ formatDateTime(item.created_at) }}</td>
            <td class="reservation-text">
              <div>{{ item.name }}</div>
              <a class="text-nowrap" :href="`tel:${item.phone}`">{{ item.phone }}</a>
            </td>
            <td class="reservation-text">
              <div>{{ item.product_title }}</div>
              <small class="text-secondary">
                {{ item.quantity }} × {{ item.price_formatted }} = {{ item.total_formatted }}
              </small>
              <div v-if="item.price_changed && isOpen(item)" class="small text-danger">
                Цена изменилась: сейчас {{ item.current_price_formatted }}
              </div>
              <div v-if="item.status === 'PENDING'" class="small text-secondary">
                Свободно сейчас: {{ item.available_quantity }} шт.
              </div>
            </td>
            <td>
              <span class="badge" :class="statuses[item.status].badge">{{ statuses[item.status].label }}</span>
            </td>
            <td class="text-nowrap">
              {{ formatDate(item.pickup_until) }}
              <div v-if="item.pickup_overdue" class="small text-danger">Срок прошёл</div>
              <button
                v-if="item.status === 'CONFIRMED'"
                class="btn btn-sm btn-link p-0 d-block"
                type="button"
                :disabled="acting"
                @click="openModal(item, 'pickup')">
                Изменить срок
              </button>
            </td>
            <td class="text-end">
              <div class="d-flex flex-wrap justify-content-end gap-1">
                <button
                  v-if="item.next_statuses.includes('CONFIRMED')"
                  class="btn btn-sm btn-success"
                  type="button"
                  :disabled="acting"
                  @click="openModal(item, 'confirm')">
                  Подтвердить
                </button>
                <button
                  v-if="item.next_statuses.includes('HANDED_OVER')"
                  class="btn btn-sm btn-primary"
                  type="button"
                  :disabled="acting"
                  @click="handOver(item)">
                  Выдать
                </button>
                <button
                  v-if="item.next_statuses.includes('CANCELLED')"
                  class="btn btn-sm btn-outline-danger"
                  type="button"
                  :disabled="acting"
                  @click="cancel(item)">
                  Отменить
                </button>
              </div>
            </td>
          </tr>
          <tr v-if="!items.length && !error">
            <td colspan="6" class="text-center text-secondary py-4">
              {{ loaded ? "Резервов нет." : "Загрузка…" }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="card-footer d-flex justify-content-between align-items-center">
      <button
        class="btn btn-sm btn-outline-secondary"
        type="button"
        :disabled="loading || meta.current_page <= 1"
        @click="load(meta.current_page - 1)">
        Назад
      </button>
      <small class="text-secondary">Страница {{ meta.current_page }} / {{ meta.last_page }}</small>
      <button
        class="btn btn-sm btn-outline-secondary"
        type="button"
        :disabled="loading || meta.current_page >= meta.last_page"
        @click="load(meta.current_page + 1)">
        Вперед
      </button>
    </div>

    <BaseModal
      id="shop-reservation-modal"
      ref="modal"
      :title="mode === 'confirm' ? 'Подтвердить резерв' : 'Срок самовывоза'"
      static-backdrop>
      <form v-if="selected" id="shop-reservation-form" novalidate @submit.prevent="submitModal">
        <p class="mb-1 fw-semibold reservation-text">{{ selected.product_title }} — {{ selected.quantity }} шт.</p>
        <p class="small text-secondary">{{ selected.name }}, {{ selected.phone }}</p>
        <div v-if="message" class="alert alert-danger small" role="alert">{{ message }}</div>
        <template v-if="mode === 'confirm'">
          <div v-if="selected.price_changed" class="alert alert-warning small">
            Цена изменилась после заявки. Клиент видел {{ selected.price_formatted }}, сейчас
            {{ selected.current_price_formatted }}. Согласуйте цену с клиентом до подтверждения. В резерве останется
            цена из заявки.
          </div>
          <div v-if="selected.current_title !== selected.product_title" class="alert alert-warning small">
            Товар переименован: сейчас «{{ selected.current_title }}».
          </div>
          <p class="small">
            Свободно {{ selected.available_quantity }} шт. После подтверждения {{ selected.quantity }} шт. будет
            отложено.
          </p>
        </template>
        <label class="form-label" for="shop-reservation-pickup">Самовывоз до (необязательно)</label>
        <input
          id="shop-reservation-pickup"
          v-model="pickupUntil"
          type="date"
          class="form-control"
          :class="{ 'is-invalid': pickupError }" />
        <div v-if="pickupError" class="invalid-feedback">{{ pickupError }}</div>
      </form>
      <template #footer="{ close }">
        <button class="btn btn-outline-secondary" type="button" :disabled="acting" @click="close">
          {{ pickupConflict ? "Оставить сохранённый" : "Закрыть" }}
        </button>
        <button class="btn btn-success" type="submit" form="shop-reservation-form" :disabled="acting">
          <span v-if="acting" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
          {{ mode === "confirm" ? "Подтвердить" : pickupConflict ? "Заменить моим" : "Сохранить" }}
        </button>
      </template>
    </BaseModal>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue";
import BaseModal from "../components/BaseModal.vue";
import { useQueryFilter } from "../composables/useQueryFilter";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";

const statuses = {
  PENDING: { label: "Новая заявка", badge: "text-bg-warning" },
  CONFIRMED: { label: "Подтверждён", badge: "text-bg-success" },
  HANDED_OVER: { label: "Выдан", badge: "text-bg-primary" },
  CANCELLED: { label: "Отменён", badge: "text-bg-secondary" },
};

const items = ref([]);
const meta = ref({ current_page: 1, last_page: 1 });
const { value: status, set: setStatus } = useQueryFilter("status", Object.keys(statuses), () => load(1));
const loading = ref(false);
const loaded = ref(false);
const error = ref("");
const acting = ref(false);

const modal = ref(null);
const mode = ref("confirm");
const selected = ref(null);
const pickupUntil = ref("");
const pickupError = ref("");
// Someone else changed the date meanwhile: the admin sees both dates and chooses.
const pickupConflict = ref(false);
const message = ref("");

const isOpen = (item) => item.next_statuses.length > 0;

// Only the latest load is shown: a filter change must not be overwritten by a slower earlier answer.
let lastLoad = 0;

async function load(page = 1) {
  const current = ++lastLoad;
  loading.value = true;

  try {
    const payload = await api.get("/shop-reservations", { page, status: status.value }, { silent: true });

    if (current !== lastLoad) {
      return;
    }

    // The page emptied meanwhile (its last row left the filter): show the last page that exists.
    const lastPage = payload.meta?.last_page;
    if (lastPage > 0 && lastPage < page) {
      return load(lastPage);
    }

    items.value = payload.data || [];
    meta.value = payload.meta || meta.value;
    error.value = "";
    loaded.value = true;
  } catch (exception) {
    if (current !== lastLoad) {
      return;
    }

    const response = exception?.response;
    if (response?.status === 403) {
      items.value = [];
    }
    error.value =
      response?.status === 403
        ? "Нет доступа к резервам."
        : response?.data?.code === "shop_unavailable"
        ? response.data.message
        : "Не удалось загрузить резервы. Нажмите «Обновить».";
  } finally {
    if (current === lastLoad) {
      loading.value = false;
    }
  }
}

/*
 * Sends one action and reloads the list (free units of other requests change too). Returns the failed
 * response, or null when the server confirmed the action: success is never shown without its answer.
 */
async function act(request, successText) {
  acting.value = true;

  try {
    await request();
    pushFlash(successText);

    return null;
  } catch (exception) {
    return (
      exception?.response ?? {
        status: 0,
        data: { message: "Нет ответа от сервера: действие могло выполниться. Проверьте статус в списке." },
      }
    );
  } finally {
    acting.value = false;
    load(meta.value.current_page);
  }
}

function openModal(item, newMode) {
  selected.value = item;
  mode.value = newMode;
  pickupUntil.value = item.pickup_until ?? "";
  pickupError.value = "";
  pickupConflict.value = false;
  message.value = "";
  modal.value.open();
}

async function submitModal() {
  if (acting.value) {
    return;
  }

  pickupError.value = "";
  message.value = "";
  const url = `/shop-reservations/${selected.value.id}`;
  const pickup = pickupUntil.value || null;

  const failed =
    mode.value === "confirm"
      ? await act(
          () =>
            api.post(
              `${url}/confirm`,
              { seen_price_cents: selected.value.current_price_cents, pickup_until: pickup },
              { silent: true }
            ),
          "Резерв подтверждён, товар отложен. Сообщите клиенту."
        )
      : await act(
          () =>
            api.patch(
              `${url}/pickup`,
              { pickup_until: pickup, lock_version: selected.value.lock_version },
              { silent: true }
            ),
          "Срок сохранён."
        );

  if (!failed) {
    modal.value.close();
    return;
  }

  if (failed.status === 422 && failed.data?.errors?.pickup_until) {
    pickupError.value = failed.data.errors.pickup_until[0];
    return;
  }

  message.value = failed.data?.message || "Не удалось выполнить действие. Попробуйте ещё раз.";

  if (failed.status === 409 && failed.data?.item) {
    selected.value = failed.data.item;
    const expected = mode.value === "confirm" ? "PENDING" : "CONFIRMED";
    if (failed.data.code === "pickup_changed") {
      pickupConflict.value = true;
      message.value += ` Сейчас сохранено: ${formatDate(selected.value.pickup_until)}, у вас: ${formatDate(pickup)}.`;
    } else if (selected.value.status !== expected) {
      // Nothing left to do here: the list shows the current state.
      pushFlash(message.value, "warning", 8000);
      modal.value.close();
    }
  }
}

async function runFromList(url, payload, successText) {
  if (acting.value) {
    return;
  }

  const failed = await act(() => api.post(url, payload, { silent: true }), successText);

  if (failed) {
    pushFlash(failed.data?.message || "Не удалось выполнить действие. Попробуйте ещё раз.", "warning", 8000);
  }
}

async function handOver(item) {
  const question =
    `Выдать клиенту «${item.product_title}», ${item.quantity} шт.? Цена по заявке: ${item.total_formatted}. ` +
    "Товар спишется со склада, отменить выдачу нельзя.";

  if (window.confirm(question)) {
    await runFromList(`/shop-reservations/${item.id}/hand-over`, {}, "Товар выдан и списан со склада.");
  }
}

async function cancel(item) {
  const question =
    item.status === "CONFIRMED"
      ? "Отменить подтверждённый резерв? Отложенный товар снова станет свободным."
      : "Отменить заявку?";

  if (window.confirm(question)) {
    await runFromList(`/shop-reservations/${item.id}/cancel`, { seen_status: item.status }, "Резерв отменён.");
  }
}

function formatDateTime(value) {
  return value ? new Date(value).toLocaleString("ru-RU", { dateStyle: "short", timeStyle: "short" }) : "—";
}

// A calendar date without time: shown as is, no time zone shift.
function formatDate(value) {
  return value ? value.split("-").reverse().join(".") : "—";
}

onMounted(() => load(1));
</script>

<style scoped>
.reservation-text {
  min-width: 160px;
  overflow-wrap: anywhere;
}
</style>
