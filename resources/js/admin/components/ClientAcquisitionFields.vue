<template>
  <div class="col-12">
    <div class="border rounded p-3 row g-2 mx-0">
      <h6 class="mb-1">Привлечение клиента</h6>
      <div class="col-md-6">
        <label class="form-label" :for="`${idPrefix}-cohort`">Категория клиента</label>
        <select
          :id="`${idPrefix}-cohort`"
          class="form-select"
          :value="cohort ?? ''"
          @change="$emit('update:cohort', $event.target.value || null)">
          <option value="">Не определено</option>
          <option v-for="(label, value) in cohorts" :key="value" :value="value">{{ label }}</option>
        </select>
      </div>
      <div class="col-md-6">
        <label class="form-label" :for="`${idPrefix}-source`">Первоначальный источник</label>
        <select
          :id="`${idPrefix}-source`"
          class="form-select"
          :value="source ?? ''"
          @change="$emit('update:source', $event.target.value || null)">
          <option value="">Не определено</option>
          <option v-for="(label, value) in acquisitionSources" :key="value" :value="value">{{ label }}</option>
        </select>
      </div>
      <small class="col-12 text-secondary">
        Заполняйте только если знаете историю. Повторная заявка с сайта не изменяет первоначальный источник. Эти поля не
        рассчитывают доли или выплаты.
      </small>
    </div>
  </div>
</template>
<script setup>
import { cohorts, acquisitionSources } from "../utils/clientAcquisition";
defineProps({
  idPrefix: { type: String, required: true },
  cohort: { type: String, default: null },
  source: { type: String, default: null },
});
defineEmits(["update:cohort", "update:source"]);
</script>
