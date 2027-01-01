<template>
  <div class="row g-4">
    <div class="col-lg-8">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">
          {{ isEdit ? "Редактирование визита" : "Создание визита" }}
        </div>
        <div class="card-body">
          <div v-if="inquiryId && !inquiry" class="alert mb-0" :class="inquiryError ? 'alert-danger' : 'alert-light'">
            {{ inquiryError || "Загрузка заявки…" }}
            <RouterLink to="/inquiries" class="alert-link">К заявкам</RouterLink>
          </div>
          <div v-if="inquiry" class="alert alert-info">
            <div class="fw-semibold">
              Заявка с сайта
              <span class="badge ms-1" :class="inquiryStatus(inquiry.status).badge">
                {{ inquiryStatus(inquiry.status).label }}
              </span>
            </div>
            <div>
              {{ inquiry.name }},
              <a :href="phoneToTelHref(inquiry.phone)" class="alert-link">{{ inquiry.phone }}</a>
            </div>
            <div>
              {{ [inquiry.service_name, inquiryPrice(inquiry)].filter(Boolean).join(" — ") }}
            </div>
            <div>Желаемая дата: {{ formatInquiryDate(inquiry.preferred_date) }}</div>
            <div v-if="inquiry.comment" class="inquiry-comment">Комментарий: {{ inquiry.comment }}</div>
            <hr class="my-2" />
            <div v-if="inquiryOpen" class="small">
              Это черновик: визит появится только после кнопки «Создать». Клиенту ничего не отправляется.
            </div>
            <div v-else-if="inquiry.status === 'CLOSED'">
              Заявка закрыта. Чтобы записать клиента, верните её в работу.
              <RouterLink to="/inquiries" class="alert-link">К списку заявок</RouterLink>
            </div>
            <div v-else>
              <template v-if="inquiry.visit && !inquiry.visit.deleted">
                Визит по заявке уже создан: {{ formatSalonDateTime(inquiry.visit.starts_at) }},
                {{ enumLabel(inquiry.visit.visit_status) }}.
                <RouterLink :to="`/visits/${inquiry.visit.id}/edit`" class="alert-link">Открыть визит</RouterLink>
              </template>
              <template v-else>Визит по заявке был создан и удалён.</template>
              Второй визит из этой заявки не создаётся.
            </div>
          </div>
          <form v-if="!inquiryId || inquiryOpen" class="row g-3" @submit.prevent="submitVisit">
            <div class="col-md-6">
              <label class="form-label" for="visit-client">Клиент</label>
              <select id="visit-client" v-model.number="form.client_id" class="form-select" required>
                <option value="">Выберите клиента</option>
                <option
                  v-if="legacyClient"
                  :value="legacyClient.id"
                  :disabled="legacyClient.is_archived && form.client_id !== legacyClient.id">
                  {{ legacyClient.full_name || "Прежний клиент" }}{{ legacyClient.is_archived ? " (архив)" : "" }}
                </option>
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
              <div v-if="inquiry" class="mt-2">
                <div v-if="clientHint" class="form-text mt-0">{{ clientHint }}</div>
                <div class="d-flex flex-wrap gap-2 mt-1">
                  <template v-if="!form.client_id">
                    <button
                      v-for="client in draft.clients"
                      :key="client.id"
                      type="button"
                      class="btn btn-sm btn-outline-primary"
                      @click="form.client_id = client.id">
                      {{ client.full_name }} ({{ client.phone }})
                    </button>
                  </template>
                  <button type="button" class="btn btn-sm btn-outline-secondary" @click="openClientModal">
                    Создать клиента из заявки
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-6">
              <label class="form-label" for="visit-service">Услуга</label>
              <select
                id="visit-service"
                v-model.number="form.service_id"
                class="form-select"
                required
                @change="applyManualPrice">
                <option value="">Выберите услугу</option>
                <option
                  v-if="savedVisit && !meta.services.some((service) => service.id === savedVisit.service_id)"
                  :value="savedVisit.service_id">
                  {{ savedVisit.service?.name || "Услуга" }} (отключена)
                </option>
                <option v-for="service in meta.services" :key="service.id" :value="service.id">
                  {{ service.name }}
                </option>
              </select>
              <div v-if="inquiry && !draft.service_id" class="form-text">
                Для «{{ inquiry.service_name }}» нет однозначной услуги в справочнике. Выберите её вручную.
              </div>
            </div>
            <div class="col-md-4">
              <label class="form-label" for="visit-master">Мастер</label>
              <select
                id="visit-master"
                v-model.number="form.master_id"
                class="form-select"
                :required="Boolean(inquiry)">
                <option value="">{{ inquiry ? "Выберите мастера" : "Без мастера" }}</option>
                <option v-if="legacyMaster" :value="legacyMaster.id" :disabled="form.master_id !== legacyMaster.id">
                  {{ legacyMaster.name }} (недоступен для новой записи)
                </option>
                <option v-for="master in selectableMasters" :key="master.id" :value="master.id">
                  {{ master.name }}
                </option>
              </select>
              <div v-if="legacyMaster && form.master_id === legacyMaster.id" class="form-text">
                Историческое назначение можно оставить при обычных правках. Для переноса выберите доступного мастера.
              </div>
              <div v-else-if="masterUnavailableHint" class="form-text">{{ masterUnavailableHint }}</div>
            </div>
            <div class="col-md-4">
              <label class="form-label" for="visit-device">Оборудование</label>
              <select id="visit-device" v-model.number="form.device_id" class="form-select" :disabled="deviceLocked">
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
              <label class="form-label" for="visit-zone">Зона</label>
              <input id="visit-zone" v-model="form.zone" type="text" class="form-control" required />
            </div>
            <div class="col-md-6">
              <label class="form-label" for="visit-starts-at">Начало (время салона, Братислава)</label>
              <input
                id="visit-starts-at"
                v-model="form.starts_at"
                type="datetime-local"
                class="form-control"
                required />
              <div class="form-text">При записи и переносе проверяются график и исключения назначенного мастера.</div>
            </div>
            <div class="col-md-3">
              <label class="form-label" for="visit-price">Цена, EUR</label>
              <input
                id="visit-price"
                v-model.number="form.price"
                type="number"
                min="0"
                step="0.01"
                class="form-control"
                required />
              <div v-if="inquiry && draft.price !== null" class="form-text">
                Перенесена цена, которую клиент подтвердил в заявке, в том числе акционная. Её можно изменить.
              </div>
              <div v-else-if="inquiry" class="form-text">
                В заявке нет цены. Введите её вручную (0 — бесплатный визит).
              </div>
              <div v-if="deducting && !keptOldDeduction" class="form-text">
                Стоимость услуги для отчётов. С баланса клиента не спишется.
              </div>
            </div>
            <div class="col-md-3">
              <label class="form-label" for="visit-payment">Метод оплаты</label>
              <select
                id="visit-payment"
                v-model="form.payment_method"
                class="form-select"
                required
                :disabled="deducting">
                <option v-for="method in paymentMethods" :key="method" :value="method">
                  {{ enumLabel(method) }}
                </option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label" for="visit-status">Статус визита</label>
              <select id="visit-status" v-model="form.visit_status" class="form-select" required>
                <option v-for="status in visitStatuses" :key="status" :value="status">
                  {{ enumLabel(status) }}
                </option>
              </select>
            </div>
            <div class="col-md-8">
              <label class="form-label" for="visit-comment">Комментарий мастера</label>
              <input id="visit-comment" v-model="form.master_comment" type="text" class="form-control" />
            </div>
            <div v-if="canDeduct" class="col-12 form-check">
              <input id="deduct" v-model="form.deduct_from_package" class="form-check-input" type="checkbox" />
              <label class="form-check-label" for="deduct">Списать процедуру из пакета</label>
            </div>
            <div class="col-md-6" v-if="deducting">
              <label class="form-label" for="visit-package">Пакет клиента</label>
              <select id="visit-package" v-model.number="form.client_package_id" class="form-select" required>
                <option value="">Выберите пакет</option>
                <option v-if="chargedPackage" :value="chargedPackage.id">
                  {{ chargedPackage.name }} (уже списан этим визитом{{
                    chargedPackage.payment_state === "UNPAID" ? ", не оплачен" : ""
                  }})
                </option>
                <option v-for="item in filteredPackages" :key="item.id" :value="item.id">
                  {{ packageOption(item) }}
                </option>
              </select>
              <div v-if="packageHint" class="form-text">{{ packageHint }}</div>
            </div>
            <div v-if="willReturn" class="col-12">
              <div class="alert alert-warning py-2 mb-0">
                При сохранении процедура вернётся в пакет. Списание и возврат останутся в истории, деньги не
                возвращаются.
              </div>
            </div>
            <div v-if="conflict" class="col-12">
              <div class="alert alert-danger mb-0" role="alert" data-test="conflict">
                {{ conflict }}
                <button type="button" class="btn btn-sm btn-outline-danger d-block mt-2" @click="loadVisit">
                  Открыть актуальный визит
                </button>
              </div>
            </div>
            <div class="col-12 d-flex gap-2">
              <button class="btn btn-primary" type="submit" :disabled="saving || Boolean(conflict)">
                {{ isEdit ? "Сохранить" : "Создать" }}
              </button>
              <RouterLink v-if="inquiry" class="btn btn-outline-secondary" to="/inquiries">Отмена</RouterLink>
              <RouterLink v-else class="btn btn-outline-secondary" to="/calendar">Перейти в календарь</RouterLink>
            </div>
          </form>
        </div>
      </div>
      <ClientCreateModal :statuses="meta.enums.client_statuses" @created="handleClientCreated" />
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
            <li>Из пакета списывается одна процедура, только если клиент пришёл и отмечено списание.</li>
            <li>Отмена, неявка, снятая отметка или удаление визита возвращают процедуру; история сохраняется.</li>
            <li>Визит по пакету не уменьшает баланс клиента и не требует второй оплаты.</li>
            <li>Суммы хранятся как DECIMAL(10,2) в EUR.</li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from "vue";
import { useRoute, useRouter } from "vue-router";
import ClientCreateModal from "../components/ClientCreateModal.vue";
import { api } from "../services/api";
import { eventBus, events } from "../services/eventBus";
import { pushFlash } from "../services/flash";
import { formatInquiryDate, inquiryPrice, inquiryStatus } from "../services/inquiries";
import { enumLabel } from "../services/labels";
import { packageFits, packageTerm } from "../services/packages";
import { loadAllPages } from "../services/pages";
import { phoneToTelHref } from "../services/phone";
import { formatSalonDateTime, salonInputToUtcIso, toSalonInput } from "../services/salonTime";
import { createStaleGuard } from "../services/staleGuard";
import { eligibleMasters } from "../utils/masterBooking";

const route = useRoute();
const router = useRouter();

// Every async step below captures the form it was started for and changes nothing once that form is gone.
const formGuard = createStaleGuard(() => `${route.params.id || ""}|${route.query.inquiry || ""}`);

const meta = reactive({
  clients: [],
  services: [],
  devices: [],
  masters: [],
  enums: {
    client_statuses: ["NEW", "ACTIVE", "LOST"],
    visit_statuses: ["SCHEDULED", "ARRIVED", "CANCELED", "NO_SHOW"],
    payment_methods: ["CASH", "CARD", "TRANSFER", "PACKAGE"],
  },
});

function getDefaultForm() {
  return {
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
  };
}

const form = reactive(getDefaultForm());
const saving = ref(false);

const isEdit = computed(() => Boolean(route.params.id));

// Draft from a site inquiry: the address holds only its id, the data comes from the admin-only API.
const inquiryId = computed(() => (isEdit.value ? "" : String(route.query.inquiry || "")));
const inquiry = ref(null);
const draft = ref({ client_id: null, service_id: null, price: null, clients: [] });
const inquiryError = ref("");

const inquiryOpen = computed(() => ["NEW", "CONTACTED"].includes(inquiry.value?.status));

const clientHint = computed(() => {
  if (form.client_id) {
    return form.client_id === draft.value.client_id
      ? "Клиент найден по телефону из заявки. Его карточка не изменяется."
      : "";
  }

  return draft.value.clients.length
    ? "Возможно, это один из клиентов с похожим номером. Проверьте, прежде чем создавать нового:"
    : "Клиента с этим телефоном не найдено. Выберите из списка или создайте нового.";
});

// A visit booked from an inquiry has to take the time.
const visitStatuses = computed(() =>
  inquiry.value
    ? meta.enums.visit_statuses.filter((status) => ["SCHEDULED", "ARRIVED"].includes(status))
    : meta.enums.visit_statuses
);

// The visit as it was opened for editing.
const savedVisit = ref(null);
// Somebody else saved it since: the draft stays on the screen, but only the current version can be edited.
const conflict = ref("");

// Usable packages of the chosen client. The common list in /meta is limited and may miss them.
const clientPackages = ref([]);
const packagesState = ref("idle");
let packagesRequest = 0;

// The package this visit has already taken a procedure from: it may be used up or expired by now.
const chargedPackage = computed(() => {
  const visit = savedVisit.value;
  return visit?.package_redemption &&
    visit.client_package &&
    visit.client_id === form.client_id &&
    visit.service_id === form.service_id
    ? visit.client_package
    : null;
});

// A new deduction is only for a client who has arrived.
const filteredPackages = computed(() =>
  (form.visit_status === "ARRIVED" ? clientPackages.value : []).filter(
    (item) => item.id !== chargedPackage.value?.id && packageFits(item, form.client_id, form.service_id)
  )
);

const packageHint = computed(() => {
  if (!form.client_id || !form.service_id) {
    return "Сначала выберите клиента и услугу.";
  }
  if (packagesState.value === "failed") {
    return "Не удалось загрузить пакеты клиента.";
  }
  if (chargedPackage.value || filteredPackages.value.length) {
    return "";
  }
  return packagesState.value === "ready"
    ? "У клиента нет действующего пакета на выбранную услугу."
    : "Загрузка пакетов…";
});

// Before the current rule a procedure could be taken from a visit in any status. That very deduction stays while the
// status, client and service do.
const canDeduct = computed(
  () =>
    form.visit_status === "ARRIVED" ||
    Boolean(chargedPackage.value && savedVisit.value.visit_status === form.visit_status)
);
const deducting = computed(() => canDeduct.value && form.deduct_from_package);
// Taken before the current accounting: such a visit stays charged as it was until its status changes.
const keptOldDeduction = computed(() => {
  const redemption = savedVisit.value?.package_redemption;
  return Boolean(redemption && !redemption.covers_charge && savedVisit.value.visit_status === form.visit_status);
});
const willReturn = computed(() => Boolean(savedVisit.value?.package_redemption) && !deducting.value);

// "Package" comes with the deduction; otherwise it is offered only to a visit already saved with it.
const paymentMethods = computed(() =>
  meta.enums.payment_methods.filter(
    (method) =>
      method !== "PACKAGE" ||
      deducting.value ||
      (savedVisit.value?.payment_method === "PACKAGE" && !savedVisit.value.package_redemption)
  )
);
watch(deducting, (value) => {
  if (value) {
    // An old deduction keeps the method it was saved with.
    form.payment_method = keptOldDeduction.value ? savedVisit.value.payment_method : "PACKAGE";
  } else if (form.payment_method === "PACKAGE" && !paymentMethods.value.includes("PACKAGE")) {
    // Chosen by the administrator again: how the client pays is not known here.
    form.payment_method = "";
  }
});

function packageOption(item) {
  const unpaid = item.payment_state === "UNPAID" ? ", не оплачен" : "";
  return `${item.name} (осталось ${item.remaining_procedures}, ${packageTerm(item)}${unpaid})`;
}

async function loadClientPackages() {
  const request = ++packagesRequest;
  clientPackages.value = [];
  if (!deducting.value || !form.client_id || !form.service_id) {
    packagesState.value = "idle";
    return;
  }

  packagesState.value = "loading";
  try {
    const items = await loadAllPages(api.get, "/client-packages", {
      client_id: form.client_id,
      service_id: form.service_id,
      state: "ACTIVE",
    });
    if (request === packagesRequest) {
      clientPackages.value = items;
      packagesState.value = "ready";
    }
  } catch {
    if (request === packagesRequest) {
      packagesState.value = "failed";
    }
  }
}

const selectedClient = computed(
  () =>
    meta.clients.find((client) => Number(client.id) === Number(form.client_id)) ||
    (Number(legacyClient.value?.id) === Number(form.client_id) ? legacyClient.value : null)
);
const selectedClientPhoneLink = computed(() => phoneToTelHref(selectedClient.value?.phone));

watch([() => form.client_id, () => form.service_id, deducting], loadClientPackages);
// A package of another client or service must not stay selected unseen.
watch([filteredPackages, chargedPackage], () => {
  const known = [chargedPackage.value, ...filteredPackages.value].some((item) => item?.id === form.client_package_id);
  if (form.client_package_id && !known) {
    form.client_package_id = "";
  }
});
const legacyClient = computed(() => {
  const client = savedVisit.value?.client;
  return client && !meta.clients.some((item) => item.id === client.id) ? client : null;
});
const selectableMasters = computed(() =>
  !form.service_id || meta.services.some((service) => service.id === form.service_id)
    ? eligibleMasters(meta.masters, form.service_id)
    : []
);
const legacyMaster = computed(() => {
  const historical = savedVisit.value;
  return historical?.master_id &&
    historical.service_id === form.service_id &&
    !selectableMasters.value.some((master) => master.id === historical.master_id)
    ? { id: historical.master_id, name: historical.master?.name || "Прежний мастер" }
    : null;
});
const masterUnavailableHint = ref("");
watch(
  () => form.service_id,
  () => {
    masterUnavailableHint.value = "";
    if (
      form.master_id &&
      !selectableMasters.value.some((master) => master.id === form.master_id) &&
      legacyMaster.value?.id !== form.master_id
    ) {
      form.master_id = "";
      masterUnavailableHint.value = "Прежний мастер не выполняет выбранную услугу. Выберите доступного мастера.";
    }
  }
);

function applyManualPrice() {
  if (!isEdit.value && !inquiryId.value) {
    form.price = Number(meta.services.find((service) => service.id === form.service_id)?.base_price ?? 0);
  }
}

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
  meta.enums = response.enums || meta.enums;
}

// One load for the page, whatever is opened meanwhile: it replaces the client list, so it has to come before the
// clients added by an inquiry. A failed one is repeated for the next form.
let metaRequest = null;

function ensureMeta() {
  metaRequest ??= loadMeta().catch((exception) => {
    metaRequest = null;
    throw exception;
  });

  return metaRequest;
}

function addClients(clients) {
  const known = new Set(meta.clients.map((client) => client.id));
  meta.clients.push(...clients.filter((client) => !known.has(client.id)));
}

// Only reads: opening or leaving the draft changes neither the inquiry nor the calendar.
async function loadInquiry(isCurrent) {
  try {
    const payload = await api.get(`/site-inquiries/${encodeURIComponent(inquiryId.value)}`, {}, { silent: true });

    if (!isCurrent()) {
      return;
    }

    draft.value = payload.draft;
    // The form's client list is limited, the matching clients may be outside it.
    addClients(payload.draft.clients);
    Object.assign(form, {
      client_id: payload.draft.client_id || "",
      service_id: payload.draft.service_id || "",
      // No confirmed price stays blank: zero is a free visit and has to be typed in.
      price: payload.draft.price ?? "",
      // Not known from the inquiry: chosen by the administrator, no default.
      zone: "",
    });
    inquiry.value = payload.data;
  } catch (exception) {
    if (isCurrent()) {
      inquiryError.value =
        exception?.response?.status === 403 ? "Нет доступа к заявкам." : "Не удалось загрузить заявку.";
    }
  }
}

// After a failed save: the inquiry may be booked already (lost answer, another administrator). The draft stays.
async function refreshInquiry(isCurrent) {
  try {
    const { data } = await api.get(`/site-inquiries/${encodeURIComponent(inquiryId.value)}`, {}, { silent: true });

    if (isCurrent()) {
      inquiry.value = data;
    }
  } catch {
    // The error of the save itself has already been shown.
  }
}

function openClientModal() {
  eventBus.$emit(
    events.SHOW_CLIENT_CREATE_MODAL,
    { full_name: inquiry.value.name, phone: inquiry.value.phone },
    formGuard.capture()
  );
}

function handleClientCreated(client, isCurrent) {
  if (!isCurrent()) {
    return;
  }

  addClients([client]);
  form.client_id = client.id;
}

// Opened from a client card: that client may be outside the limited list of the form.
async function selectClient(id, isCurrent) {
  if (!meta.clients.some((client) => client.id === id)) {
    try {
      const { client } = await api.get(`/clients/${id}`, {}, { silent: true });
      if (!isCurrent() || client.is_archived) {
        return;
      }
      addClients([client]);
    } catch {
      return;
    }
  }
  form.client_id = id;
}

async function loadVisit() {
  const isCurrent = formGuard.capture();

  try {
    await ensureMeta();
  } catch {
    // The API client has already shown the error.
    if (isCurrent() && inquiryId.value) {
      inquiryError.value = "Не удалось загрузить заявку.";
    }
    return;
  }

  if (!isCurrent()) {
    return;
  }

  if (inquiryId.value) {
    await loadInquiry(isCurrent);
    return;
  }

  if (!isEdit.value) {
    if (route.query.client_id) {
      await selectClient(Number(route.query.client_id), isCurrent);
    }
    return;
  }

  let visit;

  try {
    ({ data: visit } = await api.get(`/visits/${route.params.id}`, {}, { silent: true }));
  } catch {
    if (isCurrent()) {
      pushFlash("Не удалось загрузить визит. Обновите страницу.", "danger", 5000);
    }
    return;
  }

  if (!isCurrent()) {
    return;
  }

  savedVisit.value = visit;
  conflict.value = "";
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
  if (saving.value) {
    return;
  }

  const startsAt = startsAtUtc();

  if (!startsAt) {
    pushFlash("Такого времени нет: в эту ночь часы переводят на час вперёд. Выберите другое время.", "danger", 5000);
    return;
  }

  const payload = { ...form, starts_at: startsAt };

  payload.deduct_from_package = deducting.value;
  if (!payload.deduct_from_package) {
    payload.client_package_id = null;
  }

  const isCurrent = formGuard.capture();
  const editing = isEdit.value;
  saving.value = true;

  try {
    if (inquiryId.value) {
      await saveInquiryVisit(payload, isCurrent);
      return;
    }

    if (editing) {
      await api.put(`/visits/${route.params.id}`, { ...payload, revision: savedVisit.value?.revision });
    } else {
      await api.post("/visits", payload);
    }
  } catch (error) {
    if (!editing || error.response?.status !== 409) {
      throw error;
    }
    if (isCurrent()) {
      conflict.value = error.response.data?.message || "Визит уже изменён. Откройте актуальную версию.";
    }
    return;
  } finally {
    // The next form has its own saving state.
    if (isCurrent()) {
      saving.value = false;
    }
  }

  // Saved, but the administrator is already elsewhere: do not take them away from there.
  if (!isCurrent()) {
    return;
  }

  pushFlash(editing ? "Визит обновлен" : "Визит создан");
  if (selectedClient.value?.is_archived) {
    // Historical visits remain editable; a master must not be sent to a hidden archived client card.
    await router.push(window.__ADMIN_USER__?.role === "ADMIN" ? `/clients/${form.client_id}` : "/calendar");
    return;
  }
  await router.push({
    path: "/clients",
    query: {
      edit_client_id: String(form.client_id),
    },
  });
}

// The visit and the inquiry's BOOKED status are saved by the server together or not at all.
async function saveInquiryVisit(payload, isCurrent) {
  try {
    await api.post(`/site-inquiries/${inquiry.value.id}/visit`, payload);
  } catch (exception) {
    if (isCurrent() && exception?.response?.status !== 422) {
      await refreshInquiry(isCurrent);
    }
    return;
  }

  if (isCurrent()) {
    pushFlash("Визит создан, заявка записана");
    await router.push("/inquiries");
  }
}

// Both visit pages share this component, so the router keeps it when only the visit or the inquiry changes:
// the draft of one inquiry must not stay in the form of another visit.
watch([() => route.params.id, () => route.query.inquiry], async () => {
  formGuard.next();

  if (!["visit-create", "visit-edit"].includes(route.name)) {
    return;
  }

  saving.value = false;
  savedVisit.value = null;
  conflict.value = "";
  masterUnavailableHint.value = "";
  inquiry.value = null;
  inquiryError.value = "";
  Object.assign(form, getDefaultForm());
  await loadVisit();
});

onMounted(loadVisit);

// The watcher above no longer runs when the page itself is left.
onBeforeUnmount(formGuard.next);
</script>

<style scoped>
.inquiry-comment {
  white-space: pre-line;
  overflow-wrap: anywhere;
}
</style>
