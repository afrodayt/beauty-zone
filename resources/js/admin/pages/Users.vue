<template>
  <div class="row g-4">
    <div class="col-12">
      <div class="card shadow-sm">
        <div class="card-body">
          <div class="row g-2 align-items-end">
            <div class="col-md-3">
              <label class="form-label">Поиск</label>
              <input
                v-model="filters.search"
                type="text"
                class="form-control"
                placeholder="Имя или e-mail"
                @keyup.enter="loadUsers(1)" />
            </div>
            <div class="col-md-3">
              <label class="form-label">Роль</label>
              <select v-model="filters.role" class="form-select">
                <option value="">Все роли</option>
                <option v-for="role in roles" :key="role" :value="role">
                  {{ enumLabel(role) }}
                </option>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label">Доступность записи</label>
              <select v-model="filters.bookable" class="form-select">
                <option value="">Все аккаунты</option>
                <option value="1">Доступны для записи</option>
                <option value="0">Недоступны</option>
              </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
              <button class="btn btn-primary" type="button" :disabled="loading" @click="loadUsers(1)">
                <i class="bi bi-search me-1" />
                Применить
              </button>
              <button class="btn btn-outline-secondary" type="button" :disabled="loading" @click="resetFilters">
                Сброс
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div v-if="bookingUser" class="col-12">
      <div class="card shadow-sm">
        <div class="card-header d-flex justify-content-between align-items-center gap-2">
          <span class="fw-semibold">Настройки мастера: {{ bookingUser.name }}</span>
          <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="bookingBusy" @click="closeBooking">
            Закрыть
          </button>
        </div>
        <div class="card-body">
          <p class="text-secondary small">
            Доступность записи не меняет роль или права аккаунта. Уже существующие визиты и их история сохраняются. «Все
            услуги» включает новые активные услуги автоматически.
          </p>
          <form @submit.prevent="saveBooking">
            <fieldset :disabled="bookingBusy">
              <div class="form-check mb-3">
                <input id="master-bookable" v-model="settings.is_bookable" type="checkbox" class="form-check-input" />
                <label for="master-bookable" class="form-check-label fw-semibold">Доступен для новых записей</label>
              </div>
              <div class="d-flex flex-wrap gap-3 mb-2">
                <div class="form-check">
                  <input
                    id="master-all"
                    v-model="settings.all_services"
                    :value="true"
                    name="qualification-mode"
                    type="radio"
                    class="form-check-input" />
                  <label for="master-all" class="form-check-label">Все услуги</label>
                </div>
                <div class="form-check">
                  <input
                    id="master-specific"
                    v-model="settings.all_services"
                    :value="false"
                    name="qualification-mode"
                    type="radio"
                    class="form-check-input" />
                  <label for="master-specific" class="form-check-label">Выбранные услуги</label>
                </div>
              </div>
              <div v-if="optionsLoading" class="text-secondary mb-2">Загрузка услуг…</div>
              <div v-else-if="optionsError" class="alert alert-warning py-2">
                {{ optionsError }}
                <button type="button" class="btn btn-sm btn-outline-secondary ms-2" @click="loadServiceOptions">
                  Повторить
                </button>
              </div>
              <div v-else-if="!settings.all_services" class="mb-3">
                <p v-if="!serviceOptions.length" class="small text-secondary">
                  Активных услуг пока нет. Добавьте их в «Справочник услуг».
                </p>
                <div class="row g-2">
                  <div v-for="service in serviceOptions" :key="service.id" class="col-sm-6 col-lg-4">
                    <div class="form-check">
                      <input
                        :id="`qualification-${service.id}`"
                        v-model="settings.service_ids"
                        :value="service.id"
                        type="checkbox"
                        class="form-check-input" />
                      <label :for="`qualification-${service.id}`" class="form-check-label">{{ service.name }}</label>
                    </div>
                  </div>
                </div>
                <div v-if="unavailableQualifications.length" class="alert alert-light border mt-2 py-2 small">
                  Ранее выбранные отключённые/архивные услуги: {{ unavailableQualifications.length }}. Для новых визитов
                  они не используются.
                  <button
                    type="button"
                    class="btn btn-sm btn-outline-secondary ms-2"
                    @click="removeUnavailableQualifications">
                    Убрать из выбора
                  </button>
                </div>
              </div>
              <div v-if="bookingError" class="alert alert-danger py-2" role="alert">
                {{ bookingError }}
                <button
                  v-if="bookingConflict"
                  type="button"
                  class="btn btn-sm btn-outline-danger d-block mt-2"
                  @click="reloadBookingConflict">
                  Загрузить актуальные настройки (сбросить черновик)
                </button>
              </div>
              <button
                type="submit"
                class="btn btn-primary"
                :disabled="bookingBusy || optionsLoading || !!optionsError || !!bookingConflict">
                {{ bookingBusy ? "Сохранение…" : "Сохранить настройки мастера" }}
              </button>
            </fieldset>
          </form>
        </div>
      </div>
    </div>

    <div v-if="scheduleUser" class="col-12">
      <MasterScheduleEditor
        :key="scheduleUser.id"
        :user="scheduleUser"
        @close="closeSchedule"
        @dirty="scheduleDirty = $event"
        @busy="scheduleBusy = $event"
        @updated="updateUserRow" />
    </div>

    <div class="col-lg-4">
      <div class="card shadow-sm h-100">
        <div class="card-header fw-semibold">Новый пользователь</div>
        <div class="card-body">
          <form class="row g-2" @submit.prevent="createUser">
            <div class="col-12">
              <label class="form-label">Имя</label>
              <input v-model="form.name" type="text" class="form-control" required />
            </div>
            <div class="col-12">
              <label class="form-label">E-mail</label>
              <input v-model="form.email" type="email" class="form-control" required />
            </div>
            <div class="col-12">
              <label class="form-label">Роль</label>
              <select v-model="form.role" class="form-select" required>
                <option v-for="role in roles" :key="role" :value="role">
                  {{ enumLabel(role) }}
                </option>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label">Пароль</label>
              <input
                v-model="form.password"
                type="password"
                autocomplete="new-password"
                class="form-control"
                required />
              <div class="form-text">
                Не менее 12 символов и не более 72 байт (латиницей — 72 символа, кириллицей — 36), не только пробелы.
              </div>
            </div>
            <div class="col-12">
              <button class="btn btn-success" type="submit" :disabled="loading">
                <i class="bi bi-person-plus me-1" />
                Добавить
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div class="col-lg-8">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
          <span>Пользователи</span>
          <small class="text-secondary">Всего: {{ meta.total || users.length }}</small>
        </div>
        <div class="table-responsive">
          <table class="table align-middle mb-0">
            <thead>
              <tr>
                <th>#</th>
                <th>Имя</th>
                <th>E-mail</th>
                <th>Роль</th>
                <th>Доступность записи</th>
                <th>Действия</th>
                <th>Создан</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="user in users" :key="user.id">
                <td>{{ user.id }}</td>
                <td>{{ user.name }}</td>
                <td>{{ user.email }}</td>
                <td>
                  <span class="badge text-bg-light">{{ enumLabel(user.role) }}</span>
                </td>
                <td>
                  <span class="badge" :class="user.is_bookable ? 'text-bg-success' : 'text-bg-secondary'">
                    {{ user.is_bookable ? "Доступен" : "Недоступен" }}
                  </span>
                  <div class="small text-secondary">
                    {{ user.all_services ? "Все услуги" : "Выбранные: " + user.service_ids.length }}
                  </div>
                  <div class="small text-secondary">
                    {{ user.weekly_schedule === null ? "График: без ограничений" : "График: по дням" }}
                    <span v-if="user.schedule_exceptions.length">
                      · исключений: {{ user.schedule_exceptions.length }}
                    </span>
                  </div>
                </td>
                <td>
                  <div class="d-flex flex-wrap gap-1">
                    <button
                      class="btn btn-outline-primary btn-sm"
                      type="button"
                      :disabled="bookingBusy || optionsLoading || scheduleBusy"
                      @click="openBooking(user)">
                      Настроить мастера
                    </button>
                    <button
                      class="btn btn-outline-secondary btn-sm"
                      type="button"
                      :disabled="bookingBusy || optionsLoading || scheduleBusy"
                      @click="openSchedule(user)">
                      График
                    </button>
                  </div>
                </td>
                <td>{{ formatDateTime(user.created_at) }}</td>
              </tr>
              <tr v-if="!users.length">
                <td colspan="7" class="text-center text-secondary py-4">Пользователи не найдены.</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="card-footer d-flex justify-content-between">
          <button
            class="btn btn-sm btn-outline-secondary"
            type="button"
            :disabled="meta.current_page <= 1"
            @click="loadUsers(meta.current_page - 1)">
            Назад
          </button>
          <small class="text-secondary">Страница {{ meta.current_page || 1 }} / {{ meta.last_page || 1 }}</small>
          <button
            class="btn btn-sm btn-outline-secondary"
            type="button"
            :disabled="meta.current_page >= meta.last_page"
            @click="loadUsers(meta.current_page + 1)">
            Вперед
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from "vue";
import MasterScheduleEditor from "../components/MasterScheduleEditor.vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { enumLabel } from "../services/labels";
import { bookingDraft, bookingPayload } from "../utils/masterBooking";

const loading = ref(false);
const roles = ref(["ADMIN", "MASTER"]);
const users = ref([]);
const meta = ref({
  current_page: 1,
  last_page: 1,
  total: 0,
});

const filters = reactive({
  search: "",
  role: "",
  bookable: "",
});

const form = reactive({
  name: "",
  email: "",
  role: "MASTER",
  password: "",
});

const scheduleUser = ref(null);
const scheduleDirty = ref(false);
const scheduleBusy = ref(false);
const bookingUser = ref(null);
const settings = reactive({});
const originalSettings = ref("");
const bookingBusy = ref(false);
const bookingConflict = ref(null);
const bookingError = ref("");
const serviceOptions = ref([]);
const optionsLoading = ref(false);
const optionsError = ref("");
const unavailableQualifications = computed(() =>
  (settings.service_ids || []).filter((id) => !serviceOptions.value.some((service) => service.id === id))
);
const dirtySettings = computed(
  () => bookingUser.value && JSON.stringify(bookingPayload(settings)) !== originalSettings.value
);

function removeUnavailableQualifications() {
  settings.service_ids = settings.service_ids.filter((id) => !unavailableQualifications.value.includes(id));
}
async function loadServiceOptions() {
  optionsLoading.value = true;
  optionsError.value = "";
  try {
    const first = await api.get("/services", { active: 1, per_page: 100 }, { silent: true });
    const data = [...first.data];
    for (let page = 2; page <= first.meta.last_page; page++) {
      const next = await api.get("/services", { active: 1, per_page: 100, page }, { silent: true });
      data.push(...next.data);
    }
    serviceOptions.value = data;
  } catch {
    optionsError.value = "Не удалось загрузить активные услуги.";
  } finally {
    optionsLoading.value = false;
  }
}
function applyBooking(user) {
  bookingUser.value = user;
  Object.assign(settings, bookingDraft(user));
  originalSettings.value = JSON.stringify(bookingPayload(settings));
  bookingError.value = "";
  bookingConflict.value = null;
}
function mayDiscardBooking() {
  return !dirtySettings.value || window.confirm("Сбросить несохранённые настройки мастера?");
}
function mayDiscardSchedule() {
  return !scheduleDirty.value || window.confirm("Сбросить несохранённый рабочий график?");
}
function clearSchedule() {
  scheduleUser.value = null;
  scheduleDirty.value = false;
  scheduleBusy.value = false;
}
function closeSchedule() {
  if (!scheduleBusy.value && mayDiscardSchedule()) {
    clearSchedule();
  }
}
function openSchedule(user) {
  if (bookingBusy.value || optionsLoading.value || scheduleBusy.value || scheduleUser.value?.id === user.id) {
    return;
  }
  if (!mayDiscardBooking() || !mayDiscardSchedule()) {
    return;
  }
  bookingUser.value = null;
  bookingConflict.value = null;
  bookingError.value = "";
  clearSchedule();
  scheduleUser.value = user;
}
async function openBooking(user) {
  if (
    bookingBusy.value ||
    optionsLoading.value ||
    scheduleBusy.value ||
    !mayDiscardBooking() ||
    !mayDiscardSchedule()
  ) {
    return;
  }
  clearSchedule();
  applyBooking(user);
  await loadServiceOptions();
}
function closeBooking() {
  if (bookingBusy.value || !mayDiscardBooking()) {
    return;
  }
  bookingUser.value = null;
  bookingConflict.value = null;
  bookingError.value = "";
}
function updateUserRow(user) {
  users.value = users.value.map((row) => (row.id === user.id ? user : row));
}
function reloadBookingConflict() {
  if (!bookingConflict.value) {
    return;
  }
  applyBooking(bookingConflict.value);
  loadServiceOptions();
}
async function saveBooking() {
  if (!bookingUser.value || bookingBusy.value || optionsLoading.value || optionsError.value || bookingConflict.value) {
    return;
  }
  bookingBusy.value = true;
  bookingError.value = "";
  try {
    const { data } = await api.patch(`/users/${bookingUser.value.id}/booking`, bookingPayload(settings), {
      silent: true,
    });
    updateUserRow(data);
    applyBooking(data);
    pushFlash("Настройки мастера сохранены");
    // Filtering by the previous availability must not keep an ineligible row in view.
    if (filters.bookable !== "") {
      await loadUsers(1);
    }
  } catch (error) {
    if (error.response?.status === 409 && error.response.data?.data) {
      bookingConflict.value = error.response.data.data;
      updateUserRow(bookingConflict.value);
      bookingError.value = "Настройки изменились в другом окне. Ваш черновик не перезаписан.";
    } else {
      bookingError.value =
        error.response?.data?.errors?.service_ids?.[0] ||
        error.response?.data?.message ||
        "Не удалось сохранить настройки мастера.";
    }
  } finally {
    bookingBusy.value = false;
  }
}

function formatDateTime(value) {
  if (!value) {
    return "-";
  }

  return new Date(value).toLocaleString("ru-RU");
}

async function loadUsers(page = 1) {
  loading.value = true;
  try {
    const payload = await api.get("/users", {
      ...filters,
      page,
    });
    users.value = payload.data || [];
    meta.value = payload.meta || meta.value;
  } finally {
    loading.value = false;
  }
}

async function createUser() {
  if (loading.value) {
    return;
  }
  loading.value = true;
  try {
    await api.post("/users", form);
    pushFlash("Пользователь добавлен");
    Object.assign(form, {
      name: "",
      email: "",
      role: "MASTER",
      password: "",
    });
    await loadUsers(1);
  } finally {
    loading.value = false;
  }
}

function resetFilters() {
  filters.search = "";
  filters.role = "";
  filters.bookable = "";
  loadUsers(1);
}

onMounted(() => {
  loadUsers(1);
});
</script>
