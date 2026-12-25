<template>
  <BaseModal id="package-payment-modal" ref="modalRef" title="Принять оплату пакета" static-backdrop>
    <form v-if="source" id="package-payment-form" @submit.prevent="save">
      <p>
        <strong>{{ source.client?.full_name }}</strong>
        · {{ source.name }}
        <br />
        К оплате:
        <strong>{{ source.purchased_amount.toFixed(2) }} EUR</strong>
      </p>
      <fieldset class="row g-2 m-0 p-0" :disabled="intent.saving || intent.unknown">
        <div class="col-md-6">
          <label class="form-label" for="package-pay-method">Метод</label>
          <select id="package-pay-method" v-model="form.payment_method" class="form-select" required>
            <option value="">Выберите метод</option>
            <option v-for="method in ['CASH', 'CARD', 'TRANSFER']" :key="method" :value="method">
              {{ enumLabel(method) }}
            </option>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="package-pay-date">Оплачен (время салона)</label>
          <input id="package-pay-date" v-model="form.paid_at" type="datetime-local" class="form-control" required />
        </div>
        <div class="col-12">
          <label class="form-label" for="package-pay-note">Заметка</label>
          <input id="package-pay-note" v-model="form.note" type="text" class="form-control" />
        </div>
      </fieldset>
      <div class="form-text">
        Вносите только полученные деньги. Платёж попадёт в «Финансы» один раз; визиты по пакету новых платежей не
        создают.
      </div>
      <div v-if="intent.unknown && !intent.saving" class="alert alert-warning mt-3 mb-0" role="alert">
        Неизвестно, записан ли платёж. {{ unknownReason }} Нажмите «Повторить»: второй платёж не появится.
        <button type="button" class="btn btn-sm btn-outline-dark d-block mt-2" @click="acknowledge">
          Проверю по списку, сбросить форму
        </button>
      </div>
    </form>
    <template #footer="{ close }">
      <button type="button" class="btn btn-outline-secondary" :disabled="intent.saving" @click="close">Закрыть</button>
      <button type="submit" form="package-payment-form" class="btn btn-success" :disabled="intent.saving">
        {{ intent.unknown ? "Повторить" : "Записать оплату" }}
      </button>
    </template>
  </BaseModal>
</template>

<script setup>
import { reactive, ref } from "vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { enumLabel } from "../services/labels";
import { ledgerIntent, saveLedgerIntent } from "../services/ledgerIntent";
import { salonInputToUtcIso, toSalonInput } from "../services/salonTime";
import BaseModal from "./BaseModal.vue";

const emit = defineEmits(["saved"]);

const modalRef = ref(null);
const source = ref(null);
const unknownReason = ref("");
const intent = reactive(ledgerIntent());
const form = reactive({ payment_method: "", paid_at: "", note: "" });

function open(item) {
  // A payment with an unknown result is finished first, with the same key and for its own package.
  if (!intent.unknown) {
    source.value = item;
    Object.assign(form, { payment_method: "", paid_at: toSalonInput(new Date()), note: "" });
  }
  modalRef.value.open();
}

function finish() {
  modalRef.value?.close();
  emit("saved");
}

function acknowledge() {
  Object.assign(intent, ledgerIntent());
  finish();
}

async function save() {
  const paidAt = salonInputToUtcIso(form.paid_at);
  if (!paidAt) {
    pushFlash("Укажите допустимое время салона.", "danger");
    return;
  }

  let failure = null;
  const result = await saveLedgerIntent(
    intent,
    {
      client_id: source.value.client_id,
      client_package_id: source.value.id,
      visit_id: null,
      amount: source.value.purchased_amount,
      payment_method: form.payment_method,
      paid_at: paidAt,
      note: form.note || null,
    },
    (body) =>
      api.post("/payments", body, { silent: true }).catch((error) => {
        failure = error;
        throw error;
      })
  );

  if (result === "saved") {
    pushFlash("Оплата пакета записана");
    finish();
  } else if (result === "unknown") {
    unknownReason.value = failure?.response?.data?.message || "Ответ сервера не получен.";
  } else if (result === "failed") {
    pushFlash(failure.response.data?.message || "Не удалось записать оплату.", "danger", 5000);
    // Somebody else may have entered it: show the current state.
    emit("saved");
  }
}

defineExpose({ open });
</script>
