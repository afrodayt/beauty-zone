<template>
  <div class="row g-4">
    <div v-if="isAdmin" class="col-12">
      <div class="card shadow-sm">
        <div class="card-body">
          <div class="row g-2 align-items-end">
            <div class="col-md-3">
              <label class="form-label">С</label>
              <input v-model="filters.from" type="date" class="form-control" />
            </div>
            <div class="col-md-3">
              <label class="form-label">По</label>
              <input v-model="filters.to" type="date" class="form-control" />
            </div>
            <div class="col-md-3">
              <button class="btn btn-primary" type="button" @click="loadFinance">
                <i class="bi bi-arrow-repeat me-1" />
                Обновить
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div v-if="loaded && appliedPeriod" class="col-12 small fw-semibold">
      Период данных: {{ appliedPeriod.from }} — {{ appliedPeriod.to }}
    </div>
    <div v-if="isAdmin" class="col-12 small text-secondary">
      Показатели по всему салону, по фактически внесённым оплатам и расходам. Это не расчёт прибыли или долей. Оплата
      пакета входит один раз, когда получена; визиты по пакету новых поступлений не создают. Старые записи с методом
      «Пакет» остаются в суммах как были.
    </div>
    <div class="col-md-3" v-for="card in isAdmin ? cards : []" :key="card.label">
      <div class="card shadow-sm h-100">
        <div class="card-body">
          <p class="text-secondary mb-1">{{ card.label }}</p>
          <h4 class="mb-0">{{ card.value }}</h4>
        </div>
      </div>
    </div>

    <div class="col-lg-5">
      <div class="card shadow-sm mb-4">
        <div class="card-header fw-semibold">Добавить платеж</div>
        <div class="card-body">
          <p v-if="isAdmin" class="small text-secondary">
            Оплату пакета принимайте в разделе «Пакеты», чтобы она не попала в баланс клиента как аванс.
          </p>
          <div v-if="metaFailed" class="alert alert-warning small">
            Не удалось загрузить список клиентов.
            <button class="btn btn-sm btn-outline-secondary ms-2" type="button" @click="loadPaymentForm">
              Обновить
            </button>
          </div>
          <form class="row g-2" @submit.prevent="createPayment">
            <fieldset class="row g-2 m-0 p-0" :disabled="paymentIntent.saving || paymentIntent.unknown">
              <div class="col-12">
                <label class="form-label">Клиент</label>
                <select v-model.number="paymentForm.client_id" class="form-select" required>
                  <option value="">Выберите клиента</option>
                  <option v-for="client in meta.clients" :key="client.id" :value="client.id">
                    {{ client.full_name }} · {{ client.phone }}
                  </option>
                </select>
              </div>
              <div class="col-6">
                <label class="form-label">Сумма, EUR</label>
                <input
                  v-model.number="paymentForm.amount"
                  type="number"
                  min="0.01"
                  step="0.01"
                  class="form-control"
                  required />
              </div>
              <div class="col-6">
                <label class="form-label">Метод</label>
                <select v-model="paymentForm.payment_method" class="form-select" required>
                  <option v-for="method in moneyMethods" :key="method" :value="method">
                    {{ enumLabel(method) }}
                  </option>
                </select>
              </div>
              <div class="col-12">
                <label class="form-label">Дата оплаты (время салона)</label>
                <input v-model="paymentForm.paid_at" type="datetime-local" class="form-control" required />
              </div>
              <div class="col-12">
                <label class="form-label">Заметка</label>
                <textarea v-model="paymentForm.note" class="form-control" rows="2" />
              </div>
            </fieldset>
            <div class="col-12">
              <button class="btn btn-success" type="submit" :disabled="paymentIntent.saving">
                {{ paymentIntent.unknown ? "Повторить тот же платёж" : "Сохранить платеж" }}
              </button>
              <p v-if="paymentIntent.unknown" class="small text-warning mt-2">
                Сохранение не подтверждено. Повтор безопасен и не добавит дубликат.
              </p>
              <!-- A new tab keeps the unconfirmed payment here while the master checks the card. -->
              <RouterLink
                v-if="!isAdmin && paymentIntent.unknown"
                class="btn btn-sm btn-link"
                :to="`/clients/${paymentIntent.pending.client_id}`"
                target="_blank">
                Проверить в карточке клиента
              </RouterLink>
              <button
                v-if="paymentIntent.unknown"
                class="btn btn-sm btn-outline-secondary"
                type="button"
                @click="acknowledgeIntent(paymentIntent)">
                Проверено вручную
              </button>
            </div>
          </form>
        </div>
      </div>

      <div v-if="isAdmin" class="card shadow-sm">
        <div class="card-header fw-semibold">Добавить расход</div>
        <div class="card-body">
          <form class="row g-2" @submit.prevent="createExpense">
            <fieldset class="row g-2 m-0 p-0" :disabled="expenseIntent.saving || expenseIntent.unknown">
              <div class="col-6">
                <label class="form-label">Тип</label>
                <select v-model="expenseForm.type" class="form-select" required>
                  <option v-for="type in meta.enums.expense_types" :key="type" :value="type">
                    {{ enumLabel(type) }}
                  </option>
                </select>
              </div>
              <div class="col-6">
                <label class="form-label">Сумма, EUR</label>
                <input
                  v-model.number="expenseForm.amount"
                  type="number"
                  min="0.01"
                  step="0.01"
                  class="form-control"
                  required />
              </div>
              <div class="col-12">
                <label class="form-label">Дата</label>
                <input v-model="expenseForm.date" type="date" class="form-control" required />
              </div>
              <div class="col-12">
                <label class="form-label">Заметка</label>
                <textarea v-model="expenseForm.note" class="form-control" rows="2" />
              </div>
            </fieldset>
            <div class="col-12">
              <button class="btn btn-success" type="submit" :disabled="expenseIntent.saving">
                {{ expenseIntent.unknown ? "Повторить тот же расход" : "Сохранить расход" }}
              </button>
              <p v-if="expenseIntent.unknown" class="small text-warning mt-2">
                Сохранение не подтверждено. Повтор безопасен и не добавит дубликат.
              </p>
              <button
                v-if="expenseIntent.unknown"
                class="btn btn-sm btn-outline-secondary"
                type="button"
                @click="acknowledgeIntent(expenseIntent)">
                Проверено вручную
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div v-if="isAdmin" class="col-lg-7">
      <div class="card shadow-sm mb-4">
        <div class="card-header fw-semibold">Платежи — показано {{ payments.length }} из {{ paymentTotal }}</div>
        <div class="table-responsive">
          <table class="table mb-0">
            <thead>
              <tr>
                <th>Клиент</th>
                <th>Оплачен</th>
                <th>Метод</th>
                <th>Сумма</th>
                <th>Заметка</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in payments" :key="item.id">
                <td>{{ item.client?.full_name || item.client_id }}</td>
                <td>{{ formatSalonDateTime(item.paid_at) }}</td>
                <td>{{ enumLabel(item.payment_method) }}</td>
                <td>{{ formatMoney(item.amount) }}</td>
                <td>
                  {{
                    [item.client_package_id && `Пакет #${item.client_package_id}`, item.note]
                      .filter(Boolean)
                      .join(" · ") || "-"
                  }}
                </td>
              </tr>
              <tr v-if="!payments.length">
                <td colspan="5" class="text-center text-secondary py-3">
                  {{ loaded ? "Нет платежей" : "Данные не загружены" }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Расходы — показано {{ expenses.length }} из {{ expenseTotal }}</div>
        <div class="table-responsive">
          <table class="table mb-0">
            <thead>
              <tr>
                <th>Дата</th>
                <th>Тип</th>
                <th>Сумма</th>
                <th>Заметка</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in expenses" :key="item.id">
                <td>{{ item.date }}</td>
                <td>{{ enumLabel(item.type) }}</td>
                <td>{{ formatMoney(item.amount) }}</td>
                <td>{{ item.note || "-" }}</td>
              </tr>
              <tr v-if="!expenses.length">
                <td colspan="4" class="text-center text-secondary py-3">
                  {{ loaded ? "Нет расходов" : "Данные не загружены" }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, onBeforeUnmount, reactive, ref } from "vue";
import { onBeforeRouteLeave } from "vue-router";
import { ledgerIntent, saveLedgerIntent } from "../services/ledgerIntent";
import { salonToday, salonInputToUtcIso, formatSalonDateTime } from "../services/salonTime";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { enumLabel } from "../services/labels";

const today = salonToday();
const firstDay = `${today.slice(0, 8)}01`;

const filters = reactive({
  from: firstDay,
  to: today,
});

const summary = reactive({
  revenue: 0,
  expenses: 0,
  profit: 0,
  average_check: 0,
});

const loaded = ref(false);
const appliedPeriod = ref(null);
const paymentIntent = reactive(ledgerIntent());
const expenseIntent = reactive(ledgerIntent());
const paymentTotal = ref(0);
const expenseTotal = ref(0);
let requestNumber = 0;
const payments = ref([]);
const expenses = ref([]);

const meta = reactive({
  clients: [],
  enums: {
    payment_methods: ["CASH", "CARD", "TRANSFER", "PACKAGE"],
    expense_types: ["RENT", "SALARY", "SUPPLIES", "MARKETING", "OTHER"],
  },
});

const paymentForm = reactive({
  client_id: "",
  visit_id: null,
  amount: 0,
  payment_method: "CASH",
  paid_at: "",
  note: "",
});

const expenseForm = reactive({
  type: "OTHER",
  amount: 0,
  date: today,
  note: "",
});

const isAdmin = window.__ADMIN_USER__?.role === "ADMIN";
const checkPlace = isAdmin ? "журнал" : "карточку клиента";

// "Package" is not money received; the server refuses it for new payments.
const moneyMethods = computed(() => meta.enums.payment_methods.filter((method) => method !== "PACKAGE"));

const cards = computed(() => [
  { label: "Получено оплат", value: !loaded.value ? "—" : `${formatMoney(summary.revenue)} EUR` },
  { label: "Расходы", value: !loaded.value ? "—" : `${formatMoney(summary.expenses)} EUR` },
  { label: "Разница оплат и расходов", value: !loaded.value ? "—" : `${formatMoney(summary.profit)} EUR` },
  { label: "Средняя оплата", value: !loaded.value ? "—" : `${formatMoney(summary.average_check)} EUR` },
]);

function formatMoney(value) {
  return Number(value || 0).toFixed(2);
}

async function loadMeta() {
  const payload = await api.get("/meta");
  meta.clients = payload.clients || [];
  meta.enums = payload.enums || meta.enums;
}

let metaRequest = null;

function ensureMeta() {
  metaRequest ??= loadMeta().catch((exception) => {
    metaRequest = null;
    throw exception;
  });

  return metaRequest;
}

function listOf(value) {
  return Array.isArray(value) ? value : value?.data || [];
}

const metaFailed = ref(false);

// A master has no reports to load, only the client list for the payment form.
async function loadPaymentForm() {
  metaFailed.value = false;
  try {
    await ensureMeta();
  } catch {
    metaFailed.value = true;
  }
}

async function loadFinance() {
  if (!isAdmin) {
    return;
  }
  const request = ++requestNumber;
  const period = { ...filters };
  loaded.value = false;
  payments.value = [];
  expenses.value = [];
  paymentTotal.value = 0;
  expenseTotal.value = 0;
  try {
    await ensureMeta();
    const payload = await api.get("/finance", period);
    if (request !== requestNumber) {
      return;
    }
    Object.assign(summary, payload.summary);
    payments.value = listOf(payload.payments);
    expenses.value = listOf(payload.expenses);
    paymentTotal.value = payload.payments_total;
    expenseTotal.value = payload.expenses_total;
    appliedPeriod.value = payload.period;
    loaded.value = true;
  } catch {
    // The global API handler shows the error; don't present stale numbers as current results.
  }
}

async function createPayment() {
  const paid_at = salonInputToUtcIso(paymentForm.paid_at);
  if (!paid_at) {
    pushFlash("Укажите допустимое время салона.", "danger");
    return;
  }
  const outcome = await saveLedgerIntent(paymentIntent, { ...paymentForm, paid_at }, (body) =>
    api.post("/payments", body)
  );
  if (outcome === "saved") {
    Object.assign(paymentForm, { client_id: "", visit_id: null, amount: 0, note: "", paid_at: "" });
    pushFlash("Платеж сохранен");
    await loadFinance();
  }
}

async function createExpense() {
  const outcome = await saveLedgerIntent(expenseIntent, { ...expenseForm }, (body) => api.post("/expenses", body));
  if (outcome === "saved") {
    Object.assign(expenseForm, { amount: 0, note: "" });
    pushFlash("Расход сохранен");
    await loadFinance();
  }
}

function acknowledgeIntent(state) {
  if (
    state.saving ||
    !window.confirm(
      `Проверьте ${checkPlace} и убедитесь, что исход операции известен. Закрыть это предупреждение без новой записи?`
    )
  ) {
    return;
  }
  state.pending = null;
  state.unknown = false;
  if (state === paymentIntent) {
    Object.assign(paymentForm, { client_id: "", visit_id: null, amount: 0, note: "", paid_at: "" });
  } else {
    Object.assign(expenseForm, { amount: 0, note: "" });
  }
}

const unresolved = () => paymentIntent.saving || paymentIntent.unknown || expenseIntent.saving || expenseIntent.unknown;
onBeforeRouteLeave(
  () =>
    !unresolved() ||
    window.confirm(
      `Сохранение ещё не подтверждено. Сначала проверьте ${checkPlace} или повторите ту же операцию. Уйти?`
    )
);
function beforeUnload(event) {
  if (unresolved()) {
    event.preventDefault();
    event.returnValue = "";
  }
}
onBeforeUnmount(() => window.removeEventListener("beforeunload", beforeUnload));

onMounted(async () => {
  window.addEventListener("beforeunload", beforeUnload);
  await (isAdmin ? loadFinance() : loadPaymentForm());
});
</script>
