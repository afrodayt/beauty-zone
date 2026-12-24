<template>
  <BaseModal id="client-create-modal" title="Новый клиент" size="lg" static-backdrop ref="modalRef">
    <form class="row g-2" @submit.prevent="createClient">
      <div class="col-md-6">
        <label class="form-label">ФИО</label>
        <input v-model="form.full_name" type="text" class="form-control" required />
      </div>
      <div class="col-md-6">
        <label class="form-label">Телефон</label>
        <input v-model="form.phone" type="text" class="form-control" required />
      </div>
      <div class="col-md-6">
        <label class="form-label">Дата рождения</label>
        <input v-model="form.birth_date" type="date" class="form-control" />
      </div>
      <div class="col-md-6">
        <label class="form-label">Статус</label>
        <select v-model="form.status" class="form-select" required>
          <option v-for="status in statuses" :key="status" :value="status">
            {{ enumLabel(status) }}
          </option>
        </select>
        <div class="mt-2">
          <ClientStatusBadge :status="form.status" />
        </div>
      </div>
      <div class="col-12">
        <label class="form-label">Заметки</label>
        <textarea v-model="form.notes" class="form-control" rows="3" />
      </div>
      <ClientAcquisitionFields
        v-if="isAdmin"
        id-prefix="client-create"
        :cohort="form.cohort"
        @update:cohort="form.cohort = $event"
        :source="form.acquisition_source"
        @update:source="form.acquisition_source = $event" />
      <div v-if="errorMessage" class="col-12">
        <div class="alert alert-danger mb-0" role="alert">{{ errorMessage }}</div>
      </div>
    </form>
    <template #footer>
      <button class="btn btn-outline-secondary" type="button" :disabled="loading" @click="close">Отмена</button>
      <button class="btn btn-success" type="button" :disabled="loading" @click="createClient">
        <i class="bi bi-plus-circle me-1" />
        Создать
      </button>
    </template>
  </BaseModal>
</template>

<script setup>
import ClientAcquisitionFields from "./ClientAcquisitionFields.vue";
import { acquisitionDraft } from "../utils/clientAcquisition";
import { onBeforeUnmount, onMounted, reactive, ref } from "vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { enumLabel } from "../services/labels";
import { eventBus, events } from "../services/eventBus";
import { duplicatePhoneMessage, postSavePhoneWarning } from "../utils/clientEditing";
import BaseModal from "./BaseModal.vue";
import ClientStatusBadge from "./ClientStatusBadge.vue";

const emit = defineEmits(["created"]);

defineProps({
  statuses: {
    type: Array,
    default: () => [],
  },
});

const loading = ref(false);
const errorMessage = ref("");
const modalRef = ref(null);

const isAdmin = window.__ADMIN_USER__?.role === "ADMIN";
const form = reactive(getDefaultForm());

function getDefaultForm() {
  return {
    ...acquisitionDraft(isAdmin),
    full_name: "",
    phone: "",
    birth_date: "",
    status: "NEW",
    notes: "",
    contra_pregnancy: false,
    contra_allergy: false,
    contra_skin_damage: false,
    contra_varicose: false,
  };
}

function resetForm() {
  Object.assign(form, getDefaultForm());
}

// What the modal was last opened for; replaced by every open().
let opening = { context: null };

// prefill: known fields, e.g. the name and phone from a site inquiry. Nothing is saved until "Создать".
// context: returned with "created", so that the page can tell which of its states the client was created for.
function open(prefill = {}, context = null) {
  opening = { context };
  resetForm();
  errorMessage.value = "";
  Object.assign(form, prefill);
  modalRef.value?.open();
}

function close() {
  modalRef.value?.close();
}

async function createClient() {
  // Enter in a field gets here past the disabled button. One request at a time: "loading" always belongs to it.
  if (loading.value) {
    return;
  }

  const current = opening;
  loading.value = true;
  errorMessage.value = "";
  const draft = { ...form };
  let confirmedMatches = null;
  try {
    confirmedMatches = await api.get("/clients/phone-matches", { phone: draft.phone }, { silent: true });
    if (opening !== current || !modalRef.value?.visible) {
      return;
    }
    const message = duplicatePhoneMessage(confirmedMatches);
    if (message && !window.confirm(message)) {
      return;
    }
    if (opening !== current || !modalRef.value?.visible) {
      return;
    }
    const response = await api.post("/clients", draft, { silent: true });
    const createdClient = response?.data || response;
    if (opening === current) {
      pushFlash("Клиент создан");
      const warning = postSavePhoneWarning(response, confirmedMatches);
      if (warning) {
        pushFlash(warning, "warning", 7000);
      }
      emit("created", createdClient, current.context);
      close();
    }
  } catch (error) {
    if (opening === current) {
      errorMessage.value = error.response?.data?.message || "Не удалось проверить телефон или создать клиента.";
    }
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  eventBus.$on(events.SHOW_CLIENT_CREATE_MODAL, open);
});

onBeforeUnmount(() => {
  eventBus.$off(events.SHOW_CLIENT_CREATE_MODAL, open);
});
</script>
