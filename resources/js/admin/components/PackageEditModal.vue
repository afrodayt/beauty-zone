<template>
  <BaseModal id="package-edit-modal" ref="modalRef" title="Срок и отмена пакета">
    <form v-if="source" id="package-edit-form" @submit.prevent="save">
      <p class="mb-3">
        <strong>{{ source.client?.full_name }}</strong>
        · {{ source.name }} · осталось {{ source.remaining_procedures }} из {{ source.total_procedures }}
      </p>
      <label class="form-label" for="package-expires">Действует до (время салона)</label>
      <input id="package-expires" v-model="expiresAt" type="datetime-local" class="form-control" />
      <div class="form-text mb-3">Пустое поле — без срока.</div>
      <div class="form-check form-switch">
        <input id="package-canceled" v-model="canceled" type="checkbox" class="form-check-input" role="switch" />
        <label class="form-check-label" for="package-canceled">Пакет отменён</label>
      </div>
      <div class="form-text">
        Из отменённого пакета нельзя списывать. История и платежи не меняются, деньги автоматически не возвращаются.
      </div>
      <div
        v-if="canceled && source.payment_state === 'UNPAID' && source.deducted_by_visits"
        class="alert alert-warning mt-3 mb-0"
        data-test="cancel-unpaid">
        Пакет не оплачен, а по нему уже списано процедур: {{ source.deducted_by_visits }}. Эти визиты не начислены на
        баланс клиента. Принять оплату отменённого пакета нельзя.
      </div>
    </form>
    <template #footer="{ close }">
      <button type="button" class="btn btn-outline-secondary" @click="close">Закрыть</button>
      <button type="submit" form="package-edit-form" class="btn btn-primary" :disabled="saving || !changed">
        Сохранить
      </button>
    </template>
  </BaseModal>
</template>

<script setup>
import { computed, ref } from "vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { salonInputToUtcIso, toSalonInput } from "../services/salonTime";
import BaseModal from "./BaseModal.vue";

const emit = defineEmits(["saved"]);

const modalRef = ref(null);
const source = ref(null);
const saving = ref(false);
const expiresAt = ref("");
const canceled = ref(false);

const termChanged = computed(() => expiresAt.value !== toSalonInput(source.value?.expires_at));
const changed = computed(() => termChanged.value || canceled.value !== (source.value?.status === "CANCELED"));

function open(item) {
  source.value = item;
  expiresAt.value = toSalonInput(item.expires_at);
  canceled.value = item.status === "CANCELED";
  modalRef.value.open();
}

async function save() {
  if (saving.value) {
    return;
  }
  // An untouched term goes back as it was, with its seconds.
  const term = termChanged.value && expiresAt.value ? salonInputToUtcIso(expiresAt.value) : null;
  if (termChanged.value && expiresAt.value && !term) {
    pushFlash("Такого времени нет: в эту ночь часы переводят вперёд. Выберите другое время.", "danger", 5000);
    return;
  }
  saving.value = true;
  try {
    await api.put(`/client-packages/${source.value.id}`, {
      revision: source.value.revision,
      expires_at: termChanged.value ? term : source.value.expires_at,
      status: canceled.value ? "CANCELED" : "ACTIVE",
    });
    pushFlash("Пакет сохранён");
    modalRef.value.close();
    emit("saved");
  } catch (error) {
    if (error.response?.status === 409) {
      modalRef.value.close();
      emit("saved");
    }
  } finally {
    saving.value = false;
  }
}

defineExpose({ open });
</script>
