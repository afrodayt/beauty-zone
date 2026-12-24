<template>
  <div v-if="!isAdmin" class="alert alert-warning">Этот справочник доступен только администратору.</div>
  <section v-else>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div>
        <h1 class="h4 mb-1">Справочник услуг</h1>
        <p class="text-secondary mb-0">
          Услуги для записи мастеров и календаря. Публичный прайс и описания услуг на сайте здесь не меняются.
        </p>
      </div>
      <button class="btn btn-primary" :disabled="loading || !!loadError || busy" @click="startCreate">
        <i class="bi bi-plus-lg me-1" aria-hidden="true" />
        Добавить услугу
      </button>
    </div>

    <div v-if="loadError" class="alert alert-danger" role="alert">
      {{ loadError }}
      <button class="btn btn-sm btn-outline-danger ms-2" :disabled="loading" @click="load">Повторить</button>
    </div>
    <p v-else-if="loading" class="text-secondary" role="status">Загрузка услуг…</p>
    <div v-else class="row g-3">
      <div :class="formOpen ? 'col-xl-7 order-2 order-xl-1' : 'col-12'">
        <div class="card shadow-sm">
          <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span class="fw-semibold">Услуги ({{ filteredServices.length }})</span>
            <select v-model="statusFilter" aria-label="Статус услуг" class="form-select form-select-sm w-auto">
              <option value="all">Все</option>
              <option value="active">Активные</option>
              <option value="inactive">Отключённые</option>
              <option value="retired">Архив</option>
            </select>
          </div>
          <div v-if="services.some((service) => service.is_retired)" class="card-body small text-secondary py-2">
            Архивные услуги сохраняют прежние коды и историю. Восстановление возвращает услугу в отключённом состоянии.
          </div>
          <div v-if="filteredServices.length" class="table-responsive">
            <table class="table align-middle mb-0">
              <thead>
                <tr>
                  <th>Название / код</th>
                  <th>Мин.</th>
                  <th>Цена, €</th>
                  <th>Аппарат</th>
                  <th>Статус</th>
                  <th>Действия</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="service in filteredServices" :key="service.id">
                  <td>
                    <div class="fw-semibold d-flex align-items-center gap-2">
                      <span
                        class="rounded-circle border p-2"
                        :style="{ backgroundColor: service.color || '#ffffff' }" />
                      {{ service.name }}
                    </div>
                    <div class="small text-secondary">{{ service.code }}</div>
                    <div class="small text-secondary">{{ siteName(service.code) || "Внутренняя услуга" }}</div>
                  </td>
                  <td>{{ service.duration_minutes }}</td>
                  <td>{{ Number(service.base_price).toFixed(2) }}</td>
                  <td>{{ deviceName(service.required_device_id) }}</td>
                  <td>
                    <span
                      class="badge"
                      :class="service.is_active && !service.is_retired ? 'text-bg-success' : 'text-bg-secondary'">
                      {{ service.is_retired ? "Архив" : service.is_active ? "Активна" : "Отключена" }}
                    </span>
                  </td>
                  <td>
                    <button
                      v-if="service.is_retired"
                      class="btn btn-outline-secondary btn-sm"
                      :disabled="busy"
                      @click="restoreService(service)">
                      Восстановить
                    </button>
                    <button v-else class="btn btn-outline-primary btn-sm" :disabled="busy" @click="startEdit(service)">
                      Изменить
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-else class="card-body text-center text-secondary py-4">
            {{ services.length ? "Нет услуг с выбранным статусом." : "Справочник пуст. Добавьте первую услугу." }}
          </div>
        </div>
      </div>

      <div v-if="formOpen" class="col-xl-5 order-1 order-xl-2">
        <div class="card shadow-sm">
          <div class="card-header fw-semibold">{{ editingId ? "Редактирование услуги" : "Новая услуга" }}</div>
          <div class="card-body">
            <form class="row g-3" @submit.prevent="saveService">
              <fieldset class="row g-3 m-0 p-0" :disabled="busy">
                <div v-if="!editingId" class="col-12">
                  <label for="service-link" class="form-label">Связь с заявками сайта</label>
                  <select id="service-link" v-model="codeChoice" class="form-select" required @change="selectCode">
                    <option disabled value="">Выберите услугу сайта или внутреннюю</option>
                    <option v-for="service in unassignedPublicServices" :key="service.id" :value="service.id">
                      {{ service.name }} ({{ service.id }})
                    </option>
                    <option :value="INTERNAL_SERVICE">Только внутренняя услуга</option>
                  </select>
                  <div class="form-text">
                    При точном совпадении кода заявка с сайта предложит эту услугу для визита.
                  </div>
                </div>
                <div class="col-12">
                  <label for="service-code" class="form-label">Код услуги</label>
                  <input
                    id="service-code"
                    v-model="form.code"
                    class="form-control"
                    :class="{ 'is-invalid': errors.code }"
                    maxlength="50"
                    required
                    :readonly="!!editingId || codeChoice !== INTERNAL_SERVICE"
                    placeholder="internal-service" />
                  <div v-if="errors.code" class="invalid-feedback">{{ errors.code[0] }}</div>
                  <div class="form-text">
                    Код сохраняется навсегда. Для внутренней услуги используйте латиницу и дефисы.
                  </div>
                </div>
                <div class="col-12">
                  <label for="service-name" class="form-label">Название в админке</label>
                  <input
                    id="service-name"
                    v-model="form.name"
                    type="text"
                    class="form-control"
                    :class="{ 'is-invalid': errors.name }"
                    maxlength="255"
                    required />
                  <div v-if="errors.name" class="invalid-feedback">{{ errors.name[0] }}</div>
                </div>
                <div class="col-sm-6">
                  <label for="service-minutes" class="form-label">Длительность, мин.</label>
                  <input
                    id="service-minutes"
                    v-model.number="form.duration_minutes"
                    type="number"
                    min="5"
                    :max="maxDuration"
                    step="1"
                    class="form-control"
                    :class="{ 'is-invalid': errors.duration_minutes }"
                    required />
                  <div v-if="errors.duration_minutes" class="invalid-feedback">{{ errors.duration_minutes[0] }}</div>
                </div>
                <div class="col-sm-6">
                  <label for="service-price" class="form-label">Базовая цена визита, €</label>
                  <input
                    id="service-price"
                    v-model.number="form.base_price"
                    type="number"
                    min="0"
                    max="99999999.99"
                    step="0.01"
                    class="form-control"
                    :class="{ 'is-invalid': errors.base_price }"
                    required />
                  <div v-if="errors.base_price" class="invalid-feedback">{{ errors.base_price[0] }}</div>
                </div>
                <div class="col-sm-6">
                  <label for="service-color" class="form-label">Цвет в календаре</label>
                  <input id="service-color" v-model="form.color" type="color" class="form-control form-control-color" />
                </div>
                <div class="col-sm-6">
                  <label for="service-active" class="form-label">Статус</label>
                  <select id="service-active" v-model="form.is_active" class="form-select">
                    <option :value="true">Активна</option>
                    <option :value="false">Отключена</option>
                  </select>
                </div>
                <div class="col-12">
                  <p class="small text-secondary mb-2">
                    Базовая цена и длительность применяются к новым визитам. Отключение убирает услугу из выбора новых
                    визитов; существующие записи сохраняются.
                  </p>
                  <div v-if="saveError" class="alert alert-danger py-2" role="alert">
                    {{ saveError }}
                    <button
                      v-if="conflict"
                      type="button"
                      class="btn btn-sm btn-outline-danger d-block mt-2"
                      :disabled="busy"
                      @click="reloadConflictedService">
                      Загрузить актуальную версию (сбросить правки услуги)
                    </button>
                  </div>
                  <button type="submit" class="btn btn-success me-2" :disabled="busy || !!conflict">
                    {{ saving ? "Сохранение…" : "Сохранить" }}
                  </button>
                  <button type="button" class="btn btn-outline-secondary" @click="closeForm">Закрыть</button>
                </div>
              </fieldset>
            </form>
          </div>
        </div>

        <div v-if="editingId" class="card shadow-sm mt-3">
          <div class="card-header fw-semibold">Обязательный аппарат</div>
          <div class="card-body">
            <p class="small text-secondary">
              Назначается новым визитам автоматически. При закреплении аппарат получат незавершённые визиты без
              аппарата; время и уже назначенные аппараты не меняются. Пересечения будут отмечены в календаре.
            </p>
            <p class="mb-2">
              Сейчас:
              <strong>{{ deviceName(currentDeviceId) }}</strong>
            </p>
            <div class="d-flex flex-wrap align-items-end gap-2">
              <div class="flex-grow-1">
                <label for="required-device" class="form-label">Аппарат для услуги</label>
                <select id="required-device" v-model="deviceDraft" class="form-select" :disabled="busy">
                  <option :value="null">Не требуется</option>
                  <option v-for="device in devices" :key="device.id" :value="device.id">{{ device.name }}</option>
                </select>
              </div>
              <button
                class="btn btn-outline-primary"
                :disabled="busy || deviceDraft === currentDeviceId"
                @click="saveDevice">
                {{ savingDevice ? "Сохранение…" : "Назначить аппарат" }}
              </button>
            </div>
            <div v-if="deviceError" class="alert alert-danger mt-2 mb-0" role="alert">{{ deviceError }}</div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from "vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import {
  availablePublicServices,
  deviceDraftAfterOperationalRefresh,
  INTERNAL_SERVICE,
  isInternalCode,
  operationalPayload,
  operationalUpdatePayload,
} from "../utils/operationalServices";

const isAdmin = (window.__ADMIN_USER__ || {}).role === "ADMIN";
const services = ref([]);
const devices = ref([]);
const publicServices = ref([]);
const maxDuration = ref(600);
const loading = ref(false);
const loadError = ref("");
const saving = ref(false);
const savingDevice = ref(false);
const restoring = ref(false);
const busy = computed(() => saving.value || savingDevice.value || restoring.value);
const statusFilter = ref("all");
const filteredServices = computed(() =>
  statusFilter.value === "all"
    ? services.value
    : services.value.filter((service) =>
        statusFilter.value === "retired"
          ? service.is_retired
          : !service.is_retired && service.is_active === (statusFilter.value === "active")
      )
);
const unassignedPublicServices = computed(() => availablePublicServices(publicServices.value, services.value));
const formOpen = ref(false);
const editingId = ref(null);
const originalRevision = ref(null);
const conflict = ref(null);
const codeChoice = ref("");
const form = reactive({});
const errors = ref({});
const saveError = ref("");
const deviceDraft = ref(null);
const currentDeviceId = ref(null);
const deviceError = ref("");

function deviceName(id) {
  return id === null ? "Не требуется" : devices.value.find((device) => device.id === id)?.name || "Аппарат не найден";
}
function siteName(code) {
  return publicServices.value.find((service) => service.id === code)?.name;
}

async function allPages(url, params = {}) {
  const first = await api.get(url, { ...params, per_page: 100 }, { silent: true });
  const result = [...first.data];
  for (let page = 2; page <= first.meta.last_page; page++) {
    const next = await api.get(url, { ...params, per_page: 100, page }, { silent: true });
    result.push(...next.data);
  }
  return { data: result, meta: first.meta };
}
async function load() {
  loading.value = true;
  loadError.value = "";
  try {
    const [serviceData, deviceData] = await Promise.all([
      allPages("/services", { include_retired: 1 }),
      allPages("/devices"),
    ]);
    services.value = serviceData.data;
    devices.value = deviceData.data;
    publicServices.value = serviceData.meta.public_services || [];
    maxDuration.value = serviceData.meta.max_duration_minutes || 600;
  } catch {
    loadError.value = "Не удалось загрузить справочник услуг или оборудование.";
  } finally {
    loading.value = false;
  }
}
function resetErrors() {
  errors.value = {};
  saveError.value = "";
  conflict.value = null;
  deviceError.value = "";
}
function startCreate() {
  resetErrors();
  editingId.value = null;
  originalRevision.value = null;
  codeChoice.value = "";
  Object.assign(form, { code: "", name: "", color: "#b68648", duration_minutes: 60, base_price: 0, is_active: true });
  formOpen.value = true;
}
function selectCode() {
  form.code = codeChoice.value === INTERNAL_SERVICE ? "" : codeChoice.value;
  if (!form.name && siteName(form.code)) {
    form.name = siteName(form.code);
  }
  errors.value = {};
}
function startEdit(service, preserveDeviceDraft = false) {
  const nextDeviceDraft =
    preserveDeviceDraft && service.id === editingId.value
      ? deviceDraftAfterOperationalRefresh(currentDeviceId.value, deviceDraft.value, service.required_device_id)
      : service.required_device_id;
  resetErrors();
  editingId.value = service.id;
  originalRevision.value = service.revision;
  codeChoice.value = service.code;
  Object.assign(form, operationalPayload(service));
  // Existing custom/null colors are preserved unless the administrator changes them.
  currentDeviceId.value = service.required_device_id;
  deviceDraft.value = nextDeviceDraft;
  formOpen.value = true;
}
function closeForm() {
  if (busy.value) {
    return;
  }
  resetErrors();
  formOpen.value = false;
  editingId.value = null;
  originalRevision.value = null;
}
function applyRow(data) {
  services.value = [...services.value.filter((service) => service.id !== data.id), data].sort((a, b) =>
    a.name.localeCompare(b.name, "ru")
  );
}
async function saveService() {
  if (busy.value || conflict.value) {
    return;
  }
  errors.value = {};
  saveError.value = "";
  if (!editingId.value && codeChoice.value === INTERNAL_SERVICE && !isInternalCode(form.code, publicServices.value)) {
    errors.value = { code: ["Используйте уникальный внутренний код, отличный от кода услуги сайта."] };
    return;
  }
  saving.value = true;
  try {
    const response = editingId.value
      ? await api.patch(`/services/${editingId.value}`, operationalUpdatePayload(form, originalRevision.value), {
          silent: true,
        })
      : await api.post("/services", operationalPayload(form), { silent: true });
    applyRow(response.data);
    startEdit(response.data, true);
    pushFlash("Услуга сохранена");
  } catch (error) {
    if (error.response?.status === 409 && error.response.data?.data) {
      // Keep every unsaved field and the old revision until an explicit reload.
      conflict.value = error.response.data.data;
      applyRow(conflict.value);
      deviceDraft.value = deviceDraftAfterOperationalRefresh(
        currentDeviceId.value,
        deviceDraft.value,
        conflict.value.required_device_id
      );
      currentDeviceId.value = conflict.value.required_device_id;
      saveError.value = "Услуга уже изменена другим пользователем. Ваши правки пока сохранены в форме.";
      return;
    }
    errors.value = error.response?.data?.errors || {};
    saveError.value = Object.keys(errors.value).length
      ? "Проверьте поля формы."
      : "Не удалось сохранить услугу. Повторите попытку.";
  } finally {
    saving.value = false;
  }
}
async function reloadConflictedService() {
  if (!conflict.value || busy.value) {
    return;
  }
  saving.value = true;
  try {
    const { data } = await api.get(`/services/${editingId.value}`, {}, { silent: true });
    applyRow(data);
    startEdit(data, true);
    pushFlash("Актуальная версия услуги загружена");
  } catch {
    saveError.value = "Не удалось загрузить актуальную версию. Ваши правки остались в форме.";
  } finally {
    saving.value = false;
  }
}
async function restoreService(service) {
  if (busy.value || !service.is_retired) {
    return;
  }
  restoring.value = true;
  try {
    const { data, meta } = await api.post(`/services/${service.id}/restore`, {}, { silent: true });
    applyRow(data);
    statusFilter.value = "all";
    startEdit(data);
    pushFlash("Услуга восстановлена. Проверьте её настройки и статус.");
    if (meta.cleared_unavailable_device) {
      pushFlash("Недоступный аппарат отвязан. Проверьте необходимость аппарата перед включением услуги.", "warning", 0);
    }
  } catch {
    pushFlash("Не удалось восстановить услугу.", "danger");
  } finally {
    restoring.value = false;
  }
}
async function saveDevice() {
  if (busy.value || !editingId.value || deviceDraft.value === currentDeviceId.value) {
    return;
  }
  deviceError.value = "";
  savingDevice.value = true;
  try {
    const { data, meta } = await api.patch(
      `/services/${editingId.value}/required-device`,
      { required_device_id: deviceDraft.value },
      { silent: true }
    );
    // The device assignment does not overwrite unrelated unsaved form fields.
    applyRow(data);
    currentDeviceId.value = data.required_device_id;
    deviceDraft.value = data.required_device_id;
    pushFlash("Аппарат для услуги сохранён");
    if (meta.allocated_visits) {
      pushFlash(`Аппарат назначен визитам без аппарата: ${meta.allocated_visits}`, "info", 10000);
    }
    if (meta.conflicting_visits) {
      pushFlash(`Пересекающиеся визиты отмечены в календаре: ${meta.conflicting_visits}`, "warning", 0);
    }
  } catch (error) {
    deviceError.value = error.response?.data?.errors?.required_device_id?.[0] || "Не удалось назначить аппарат.";
  } finally {
    savingDevice.value = false;
  }
}
onMounted(() => {
  if (isAdmin) {
    load();
  }
});
</script>
