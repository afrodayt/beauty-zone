<template>
  <BaseModal
    id="client-delete-modal"
    title="Архивирование клиента"
    size="sm"
    static-backdrop
    ref="modalRef"
    @closed="handleModalClosed">
    <p class="mb-2">
      Переместить в архив клиента
      <strong>{{ clientName || `#${selectedClientId}` }}</strong>
      ?
    </p>
    <p class="text-secondary small">
      История и платежи сохранятся. Клиента можно восстановить из архива. Предстоящий визит нужно сначала отменить или
      перенести.
    </p>
    <div v-if="errorMessage" class="alert alert-danger mb-0" role="alert">{{ errorMessage }}</div>

    <template #footer>
      <button class="btn btn-outline-secondary" type="button" :disabled="loading" @click="close">Отмена</button>
      <button class="btn btn-danger" type="button" :disabled="loading || !selectedClientId" @click="deleteClient">
        <i class="bi bi-archive me-1" />
        Архивировать
      </button>
    </template>
  </BaseModal>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from "vue";
import BaseModal from "./BaseModal.vue";
import { api } from "../services/api";
import { eventBus, events } from "../services/eventBus";
import { pushFlash } from "../services/flash";

const emit = defineEmits(["deleted"]);

const modalRef = ref(null);
const loading = ref(false);
const errorMessage = ref("");
let generation = 0;
const selectedClientId = ref(null);
const clientName = ref("");

function open(clientId, fullName = "") {
  generation++;
  loading.value = false;
  errorMessage.value = "";
  selectedClientId.value = clientId;
  clientName.value = fullName;
  modalRef.value?.open();
}

function close() {
  modalRef.value?.close();
}

function handleOpenEvent(eventPayload) {
  const clientId = Number(eventPayload?.clientId ?? eventPayload);

  if (!Number.isInteger(clientId) || clientId <= 0) {
    return;
  }

  open(clientId, String(eventPayload?.clientName || "").trim());
}

async function deleteClient() {
  if (!selectedClientId.value || loading.value) {
    return;
  }

  const id = selectedClientId.value;
  const current = generation;
  loading.value = true;
  errorMessage.value = "";
  try {
    await api.delete(`/clients/${id}`);
    if (current === generation) {
      pushFlash("Клиент архивирован");
      emit("deleted", id);
      close();
    }
  } catch (error) {
    if (current === generation) {
      errorMessage.value = error.response?.data?.message || "Не удалось архивировать клиента.";
    }
  } finally {
    if (current === generation) {
      loading.value = false;
    }
  }
}

function handleModalClosed() {
  generation++;
  loading.value = false;
  errorMessage.value = "";
  selectedClientId.value = null;
  clientName.value = "";
}

onMounted(() => {
  eventBus.$on(events.SHOW_CLIENT_DELETE_MODAL, handleOpenEvent);
});

onBeforeUnmount(() => {
  generation++;
  eventBus.$off(events.SHOW_CLIENT_DELETE_MODAL, handleOpenEvent);
});
</script>
