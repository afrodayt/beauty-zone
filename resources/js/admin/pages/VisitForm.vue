<template>
  <div class="row g-4">
    <div class="col-lg-8">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">
          {{ isEdit ? "Редактирование визита" : "Создание визита" }}
        </div>
        <div class="card-body">
          <form class="row g-3" @submit.prevent="submitVisit">
            <div class="col-md-6">
              <label class="form-label">Клиент</label>
              <select v-model.number="form.client_id" class="form-select" required>
                <option value="">Выберите клиента</option>
                <option v-for="client in meta.clients" :key="client.id" :value="client.id">
                  {{ client.full_name }} ({{ client.phone }})
                </option>
              </select>
              <div v-if="selectedClientPhoneLink" class="mt-2">
                <a :href="selectedClientPhoneLink" class="btn btn-sm btn-outline-success">
                  <i class="bi bi-telephone me-1" />
                  Позвонить: {{ selectedClient?.phone }}
                </a>
              </div>
            </div>
            <div class="col-md-6">
              <label class="form-label">Услуга</label>
              <select v-model.number="form.service_id" class="form-select" required>
                <option value="">Выберите услугу</option>
                <option v-for="service in meta.services" :key="service.id" :value="service.id">
                  {{ service.name }}
                </option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label">Мастер</label>
              <select v-model.number="form.master_id" class="form-select">
                <option value="">Без мастера</option>
                <option v-for="master in meta.masters" :key="master.id" :value="master.id">
                  {{ master.name }}
                </option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label">Оборудование</label>
              <select v-model.number="form.device_id" class="form-select" :disabled="deviceLocked">
                <option value="">Без оборудования</option>
                <option v-for="device in deviceOptions" :key="device.id" :value="device.id">
                  {{ device.name }}
                </option>
              </select>
              <div v-if="deviceLocked" class="form-text">Аппарат закреплён за услугой.</div>
              <div v-else-if="requiredDeviceId" class="form-text">
                Визит записан на другой аппарат. Он сохранится, пока вы не выберете закреплённый.
              </div>
            </div>
            <div class="col-md-4">
              <label class="form-label">Зона</label>
              <input v-model="form.zone" type="text" class="form-control" required />
            </div>
            <div class="col-md-6">
              <label class="form-label">Начало (время салона, Братислава)</label>
              <input v-model="form.starts_at" type="datetime-local" class="form-control" required />
            </div>
            <div class="col-md-3">
              <label class="form-label">Цена, EUR</label>
              <input v-model.number="form.price" type="number" min="0" step="0.01" class="form-control" required />
            </div>
            <div class="col-md-3">
              <label class="form-label">Метод оплаты</label>
              <select v-model="form.payment_method" class="form-select" required>
                <option v-for="method in meta.enums.payment_methods" :key="method" :value="method">
                  {{ enumLabel(method) }}
                </option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label">Статус визита</label>
              <select v-model="form.visit_status" class="form-select" required>
                <option v-for="status in meta.enums.visit_statuses" :key="status" :value="status">
                  {{ enumLabel(status) }}
                </option>
              </select>
            </div>
            <div class="col-md-8">
              <label class="form-label">Комментарий мастера</label>
              <input v-model="form.master_comment" type="text" class="form-control" />
            </div>
            <div class="col-12 form-check">
              <input id="deduct" v-model="form.deduct_from_package" class="form-check-input" type="checkbox" />
              <label class="form-check-label" for="deduct">Списывать из пакета</label>
            </div>
            <div class="col-md-6" v-if="form.deduct_from_package">
              <label class="form-label">Пакет клиента</label>
              <select v-model.number="form.client_package_id" class="form-select">
                <option value="">Выберите пакет</option>
                <option v-for="item in filteredPackages" :key="item.id" :value="item.id">
                  {{ item.name }} ({{ item.remaining_procedures }} осталось)
                </option>
              </select>
            </div>
            <div class="col-12 d-flex gap-2">
              <button class="btn btn-primary" type="submit">{{ isEdit ? "Сохранить" : "Создать" }}</button>
              <RouterLink class="btn btn-outline-secondary" to="/calendar">Перейти в календарь</RouterLink>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div class="col-lg-4">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Правила и заметки</div>
        <div class="card-body small text-secondary">
          <ul class="mb-0">
            <li>Время визита указывается по Братиславе, даже если на устройстве другой часовой пояс.</li>
            <li>Один мастер и один аппарат не могут быть заняты двумя визитами одновременно.</li>
            <li>Длительность берётся из услуги при записи и меняется только при смене услуги.</li>
            <li>Визиты встык разрешены.</li>
            <li>Отменённые визиты и неявки время не занимают.</li>
            <li>Если включено списание пакета, списывается одна процедура.</li>
            <li>Суммы хранятся как DECIMAL(10,2) в EUR.</li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from "vue";
import { useRoute, useRouter } from "vue-router";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { enumLabel } from "../services/labels";
import { phoneToTelHref } from "../services/phone";
import { salonInputToUtcIso, toSalonInput } from "../services/salonTime";

const route = useRoute();
const router = useRouter();

const meta = reactive({
  clients: [],
  services: [],
  devices: [],
  masters: [],
  active_packages: [],
  enums: {
    visit_statuses: ["SCHEDULED", "ARRIVED", "CANCELED", "NO_SHOW"],
    payment_methods: ["CASH", "CARD", "TRANSFER", "PACKAGE"],
  },
});

const form = reactive({
  client_id: "",
  service_id: "",
  device_id: "",
  master_id: "",
  client_package_id: "",
  zone: "Тело",
  starts_at: "",
  price: 0,
  payment_method: "CASH",
  visit_status: "SCHEDULED",
  master_comment: "",
  deduct_from_package: false,
});

const isEdit = computed(() => Boolean(route.params.id));

const filteredPackages = computed(() =>
  meta.active_packages.filter((item) => Number(item.client_id) === Number(form.client_id))
);

const selectedClient = computed(
  () => meta.clients.find((client) => Number(client.id) === Number(form.client_id)) || null
);
const selectedClientPhoneLink = computed(() => phoneToTelHref(selectedClient.value?.phone));

// The visit as it was opened for editing.
const savedVisit = ref(null);

function requiredDeviceOf(serviceId) {
  return meta.services.find((service) => service.id === serviceId)?.required_device_id || null;
}

const requiredDeviceId = computed(() => requiredDeviceOf(form.service_id));

// The device the visit was booked with; it stays the visit's own until the service is changed.
const savedDeviceId = computed(() =>
  savedVisit.value?.service_id === form.service_id ? savedVisit.value.device_id : null
);

const deviceLocked = computed(
  () => Boolean(requiredDeviceId.value) && (!savedDeviceId.value || savedDeviceId.value === requiredDeviceId.value)
);

const deviceOptions = computed(() => {
  const options = requiredDeviceId.value
    ? meta.devices.filter((device) => [requiredDeviceId.value, savedDeviceId.value].includes(device.id))
    : [...meta.devices];

  if (savedDeviceId.value && !options.some((device) => device.id === savedDeviceId.value)) {
    options.push({ id: savedDeviceId.value, name: "Удалённый аппарат" });
  }

  return options;
});

// Mirrors the server: another service brings its required device, going back restores the visit's own one. The
// device of the previous mapped service is cleared, so that brows picked after laser do not keep the laser busy.
watch(
  () => form.service_id,
  (next, previous) => {
    if (savedVisit.value?.service_id === next) {
      form.device_id = savedVisit.value.device_id || "";
    } else if (requiredDeviceOf(next)) {
      form.device_id = requiredDeviceOf(next);
    } else if (requiredDeviceOf(previous)) {
      form.device_id = "";
    }
  }
);

function startsAtUtc() {
  const savedStartsAt = savedVisit.value?.starts_at;

  // An untouched time is sent back as it was: in the hour repeated in autumn the input alone is ambiguous.
  if (savedStartsAt && toSalonInput(savedStartsAt) === form.starts_at) {
    return savedStartsAt;
  }

  return salonInputToUtcIso(form.starts_at);
}

async function loadMeta() {
  const response = await api.get("/meta");
  meta.clients = response.clients || [];
  meta.services = response.services || [];
  meta.devices = response.devices || [];
  meta.masters = response.masters || [];
  meta.active_packages = response.active_packages || [];
  meta.enums = response.enums || meta.enums;
}

async function loadVisit() {
  if (!isEdit.value) {
    if (route.query.client_id) {
      form.client_id = Number(route.query.client_id);
    }
    return;
  }

  const { data: visit } = await api.get(`/visits/${route.params.id}`);
  savedVisit.value = visit;
  Object.assign(form, {
    client_id: visit.client_id,
    service_id: visit.service_id,
    device_id: visit.device_id || "",
    master_id: visit.master_id || "",
    client_package_id: visit.client_package_id || "",
    zone: visit.zone,
    starts_at: toSalonInput(visit.starts_at),
    price: Number(visit.price),
    payment_method: visit.payment_method,
    visit_status: visit.visit_status,
    master_comment: visit.master_comment || "",
    deduct_from_package: Boolean(visit.deduct_from_package),
  });
}

async function submitVisit() {
  const startsAt = startsAtUtc();

  if (!startsAt) {
    pushFlash("Такого времени нет: в эту ночь часы переводят на час вперёд. Выберите другое время.", "danger", 5000);
    return;
  }

  const payload = { ...form, starts_at: startsAt };

  if (!payload.deduct_from_package) {
    payload.client_package_id = null;
  }

  if (isEdit.value) {
    await api.put(`/visits/${route.params.id}`, payload);
    pushFlash("Визит обновлен");
  } else {
    await api.post("/visits", payload);
    pushFlash("Визит создан");
  }

  await router.push({
    path: "/clients",
    query: {
      edit_client_id: String(form.client_id),
    },
  });
}

onMounted(async () => {
  await loadMeta();
  await loadVisit();
});
</script>
