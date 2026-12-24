<template>
  <div class="row g-4">
    <div class="col-lg-4">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Добавить оборудование</div>
        <div class="card-body">
          <form class="row g-2" @submit.prevent="createDevice">
            <div class="col-12">
              <label class="form-label">Название</label>
              <input v-model="form.name" type="text" class="form-control" required />
            </div>
            <div class="col-12">
              <label class="form-label">Дата покупки</label>
              <input v-model="form.purchased_at" type="date" class="form-control" />
            </div>
            <div class="col-12">
              <label class="form-label">Стоимость, EUR</label>
              <input v-model.number="form.cost" type="number" min="0" step="0.01" class="form-control" required />
            </div>
            <div class="col-12">
              <label class="form-label">Заметка</label>
              <textarea v-model="form.note" rows="2" class="form-control" />
            </div>
            <div class="col-12">
              <button class="btn btn-success" type="submit">Создать оборудование</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div class="col-lg-8">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Оборудование</div>
        <div class="table-responsive">
          <table class="table mb-0">
            <thead>
              <tr>
                <th>#</th>
                <th>Название</th>
                <th>Куплено</th>
                <th>Стоимость</th>
                <th>Заметка</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in devices" :key="item.id">
                <td>{{ item.id }}</td>
                <td>{{ item.name }}</td>
                <td>{{ item.purchased_at || "-" }}</td>
                <td>{{ formatMoney(item.cost) }}</td>
                <td>{{ item.note || "-" }}</td>
              </tr>
              <tr v-if="!devices.length">
                <td colspan="5" class="text-center text-secondary py-3">Оборудования пока нет.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="card shadow-sm mt-4">
        <div class="card-header fw-semibold">Обязательный аппарат для услуги</div>
        <div class="card-body small text-secondary">
          Закреплённый аппарат назначается визиту автоматически, и два визита на нём не могут пересекаться по времени.
          Для услуг без аппарата оставьте «Не требуется». При закреплении аппарат получат и незавершённые визиты этой
          услуги, у которых аппарата нет; время визитов и уже назначенные аппараты не меняются.
        </div>
        <div class="table-responsive">
          <table class="table align-middle mb-0">
            <thead>
              <tr>
                <th>Услуга</th>
                <th>Длительность, мин</th>
                <th>Аппарат</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="service in services" :key="service.id">
                <td>{{ service.name }}</td>
                <td>{{ service.duration_minutes }}</td>
                <td>
                  <select
                    :value="service.required_device_id ?? ''"
                    class="form-select form-select-sm"
                    :aria-label="`Аппарат для услуги ${service.name}`"
                    :disabled="!isAdmin || savingServiceId !== null"
                    @change="saveRequiredDevice(service, $event.target.value)">
                    <option value="">Не требуется</option>
                    <option v-for="item in devices" :key="item.id" :value="item.id">{{ item.name }}</option>
                  </select>
                </td>
              </tr>
              <tr v-if="!services.length">
                <td colspan="3" class="text-center text-secondary py-3">Услуг пока нет.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from "vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";

const isAdmin = (window.__ADMIN_USER__ || {}).role === "ADMIN";
const devices = ref([]);
const services = ref([]);
const savingServiceId = ref(null);
const form = reactive({
  name: "",
  purchased_at: "",
  cost: 0,
  note: "",
});

function formatMoney(value) {
  return Number(value || 0).toFixed(2);
}

async function loadDevices() {
  const payload = await api.get("/devices", { per_page: 100 });
  devices.value = payload.data || [];
}

async function createDevice() {
  await api.post("/devices", form);
  pushFlash("Оборудование создано");
  form.name = "";
  form.purchased_at = "";
  form.cost = 0;
  form.note = "";
  await loadDevices();
}

async function loadServices() {
  const payload = await api.get("/services", { per_page: 200 });
  services.value = payload.data || [];
}

// The list always shows what is saved: the row changes only from the server's answer, so after an error the
// select goes back to the previous device, and nothing has to be reloaded before the page is usable again.
async function saveRequiredDevice(service, value) {
  savingServiceId.value = service.id;
  try {
    const { data, meta } = await api.patch(`/services/${service.id}/required-device`, {
      required_device_id: value === "" ? null : Number(value),
    });
    service.required_device_id = data.required_device_id;
    pushFlash("Аппарат для услуги сохранён");

    if (meta.allocated_visits) {
      pushFlash(`Аппарат назначен визитам без аппарата: ${meta.allocated_visits}`, "info", 10000);
    }
    if (meta.conflicting_visits) {
      pushFlash(
        `На этом аппарате пересекаются визиты: ${meta.conflicting_visits}. Они отмечены в календаре.`,
        "warning",
        0
      );
    }
  } catch {
    // The API client has already shown the error.
  } finally {
    savingServiceId.value = null;
  }
}

onMounted(async () => {
  await loadDevices();
  await loadServices();
});
</script>
