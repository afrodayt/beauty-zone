<template>
  <BaseModal id="package-template-modal" ref="modalRef" :title="source ? 'Изменить шаблон' : 'Новый шаблон'">
    <form id="package-template-form" class="row g-2" @submit.prevent="save">
      <div v-if="source" class="col-12 small text-secondary">
        Уже назначенные пакеты не изменятся: у них свои название, количество процедур, сумма и срок.
      </div>
      <div class="col-12">
        <label class="form-label" for="template-name">Название</label>
        <input id="template-name" v-model="form.name" type="text" maxlength="255" class="form-control" required />
      </div>
      <div class="col-md-6">
        <label class="form-label" for="template-service">Услуга</label>
        <select id="template-service" v-model="form.service_id" class="form-select" required :disabled="serviceLocked">
          <option value="">
            {{ source && !source.service_id ? "Без услуги (старый шаблон)" : "Выберите услугу" }}
          </option>
          <option v-if="retiredService" :value="retiredService.id">{{ retiredService.name }} (отключена)</option>
          <option v-for="service in services" :key="service.id" :value="service.id">{{ service.name }}</option>
        </select>
        <div class="form-text">
          {{
            serviceLocked
              ? "Шаблон уже назначен клиентам, услугу менять нельзя."
              : "Пакет действует только на эту услугу."
          }}
        </div>
      </div>
      <div class="col-md-6">
        <label class="form-label" for="template-count">Количество процедур</label>
        <input
          id="template-count"
          v-model.number="form.procedure_count"
          type="number"
          min="1"
          class="form-control"
          required />
      </div>
      <div class="col-md-6">
        <label class="form-label" for="template-price">Цена, EUR</label>
        <input
          id="template-price"
          v-model.number="form.price"
          type="number"
          min="0"
          step="0.01"
          class="form-control"
          required />
      </div>
      <div class="col-md-6">
        <label class="form-label" for="template-days">Срок (дней с даты покупки)</label>
        <input
          id="template-days"
          v-model.number="form.duration_days"
          type="number"
          min="1"
          max="3650"
          class="form-control"
          required />
      </div>
      <div class="col-12">
        <label class="form-label" for="template-description">Описание</label>
        <textarea id="template-description" v-model="form.description" class="form-control" rows="2" />
      </div>
    </form>
    <template #footer="{ close }">
      <button type="button" class="btn btn-outline-secondary" @click="close">Закрыть</button>
      <button type="submit" form="package-template-form" class="btn btn-success" :disabled="saving">
        {{ source ? "Сохранить" : "Создать шаблон" }}
      </button>
    </template>
  </BaseModal>
</template>

<script setup>
import { computed, reactive, ref } from "vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import BaseModal from "./BaseModal.vue";

const props = defineProps({ services: { type: Array, required: true } });
const emit = defineEmits(["saved"]);

const modalRef = ref(null);
const source = ref(null);
const saving = ref(false);
const form = reactive({});

const serviceLocked = computed(() => Boolean(source.value?.client_packages_count));
const retiredService = computed(() => {
  const service = source.value?.service;
  return service && !props.services.some((item) => item.id === service.id) ? service : null;
});

function open(template = null) {
  source.value = template;
  Object.assign(form, {
    name: template?.name || "",
    // An empty string, not null: Vue drops a null option value and "required" would then pass.
    service_id: template?.service_id ?? "",
    procedure_count: template?.procedure_count ?? 10,
    price: template?.price ?? 0,
    duration_days: template?.duration_days ?? 90,
    description: template?.description || "",
  });
  modalRef.value.open();
}

async function save() {
  if (saving.value) {
    return;
  }
  saving.value = true;
  try {
    if (source.value) {
      await api.put(`/package-templates/${source.value.id}`, { ...form, revision: source.value.revision });
    } else {
      await api.post("/package-templates", form);
    }
    pushFlash(source.value ? "Шаблон сохранён" : "Шаблон создан");
    modalRef.value.close();
    emit("saved");
  } catch (error) {
    // The message has been shown; an outdated form can only be opened again.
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
