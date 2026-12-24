<template>
  <div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span class="fw-semibold">Рабочий график: {{ user.name }}</span>
      <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="saving" @click="$emit('close')">
        Закрыть
      </button>
    </div>
    <div class="card-body">
      <p class="small text-secondary">
        Часы указаны по местному времени салона (Братислава). Без недельного графика мастер доступен в любое время,
        кроме заданных исключений. Существующие визиты не перемещаются и не отменяются.
      </p>
      <form @submit.prevent="save">
        <fieldset :disabled="saving">
          <div class="form-check mb-3">
            <input id="master-weekly-enabled" v-model="draft.restricted" type="checkbox" class="form-check-input" />
            <label for="master-weekly-enabled" class="form-check-label fw-semibold">Ограничивать по дням недели</label>
          </div>
          <div v-if="draft.restricted" class="mb-3">
            <div v-for="(row, index) in draft.days" :key="index" class="row g-2 align-items-center mb-2">
              <div class="col-12 col-sm-4">
                <div class="form-check">
                  <input :id="`master-day-${index}`" v-model="row.working" type="checkbox" class="form-check-input" />
                  <label :for="`master-day-${index}`" class="form-check-label">{{ WEEKDAYS[index] }}</label>
                </div>
              </div>
              <div class="col-6 col-sm-4">
                <label :for="`master-start-${index}`" class="form-label small">Начало</label>
                <input
                  :id="`master-start-${index}`"
                  v-model="row.start"
                  type="time"
                  class="form-control"
                  :required="row.working"
                  :disabled="!row.working" />
              </div>
              <div class="col-6 col-sm-4">
                <label :for="`master-end-${index}`" class="form-label small">Окончание</label>
                <input
                  :id="`master-end-${index}`"
                  v-model="row.end"
                  type="time"
                  class="form-control"
                  :required="row.working"
                  :disabled="!row.working" />
              </div>
            </div>
          </div>
          <div class="border-top pt-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
              <h2 class="h6 mb-0">Исключения: выходные, отпуск, другие часы</h2>
              <button
                type="button"
                class="btn btn-sm btn-outline-primary"
                :disabled="draft.exceptions.length >= 100"
                @click="addException">
                Добавить период
              </button>
            </div>
            <p class="small text-secondary">
              Даты включительно. Исключения заменяют недельный график; периоды не должны пересекаться. До 366 дней в
              одном периоде.
            </p>
            <p v-if="!draft.exceptions.length" class="small text-secondary">Исключений пока нет.</p>
            <div v-for="(row, index) in draft.exceptions" :key="index" class="border rounded p-2 mb-2">
              <div class="row g-2">
                <div class="col-6 col-md-3">
                  <label :for="`exception-from-${index}`" class="form-label small">С даты</label>
                  <input :id="`exception-from-${index}`" v-model="row.from" type="date" class="form-control" required />
                </div>
                <div class="col-6 col-md-3">
                  <label :for="`exception-to-${index}`" class="form-label small">По дату</label>
                  <input
                    :id="`exception-to-${index}`"
                    v-model="row.to"
                    type="date"
                    class="form-control"
                    :min="row.from"
                    required />
                </div>
                <div class="col-12 col-md-3">
                  <label :for="`exception-type-${index}`" class="form-label small">Тип</label>
                  <select :id="`exception-type-${index}`" v-model="row.type" class="form-select">
                    <option value="closed">Выходной</option>
                    <option value="hours">Другие часы</option>
                  </select>
                </div>
                <div class="col-12 col-md-3 d-flex align-items-end">
                  <button
                    type="button"
                    class="btn btn-outline-danger btn-sm"
                    @click="draft.exceptions.splice(index, 1)">
                    Удалить период
                  </button>
                </div>
                <template v-if="row.type === 'hours'">
                  <div class="col-6 col-md-3">
                    <label :for="`exception-start-${index}`" class="form-label small">Начало</label>
                    <input
                      :id="`exception-start-${index}`"
                      v-model="row.start"
                      type="time"
                      class="form-control"
                      required />
                  </div>
                  <div class="col-6 col-md-3">
                    <label :for="`exception-end-${index}`" class="form-label small">Окончание</label>
                    <input :id="`exception-end-${index}`" v-model="row.end" type="time" class="form-control" required />
                  </div>
                </template>
              </div>
            </div>
          </div>
          <p class="small text-secondary mt-3">
            Смена должна начинаться и заканчиваться в одну местную дату. Ночные смены не поддерживаются. В день перевода
            часов неоднозначную или отсутствующую границу смены нужно заменить корректным исключением.
          </p>
          <div v-if="error" class="alert alert-danger py-2" role="alert">
            {{ error }}
            <button
              v-if="conflict"
              type="button"
              class="btn btn-sm btn-outline-danger d-block mt-2"
              @click="apply(conflict)">
              Загрузить актуальный график (сбросить черновик)
            </button>
          </div>
          <button type="submit" class="btn btn-primary" :disabled="saving || !!conflict">
            {{ saving ? "Сохранение…" : "Сохранить график" }}
          </button>
        </fieldset>
      </form>
    </div>
  </div>
</template>

<script setup>
import { computed, reactive, ref, watch } from "vue";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import { salonToday } from "../services/salonTime";
import { scheduleDraft, schedulePayload, WEEKDAYS } from "../utils/masterSchedule";

const props = defineProps({ user: { type: Object, required: true } });
const emit = defineEmits(["close", "dirty", "busy", "updated"]);
const draft = reactive(scheduleDraft(props.user));
const original = ref(JSON.stringify(schedulePayload(draft)));
const saving = ref(false);
const error = ref("");
const conflict = ref(null);
const dirty = computed(() => JSON.stringify(schedulePayload(draft)) !== original.value);
watch(dirty, (value) => emit("dirty", value), { immediate: true });
watch(saving, (value) => emit("busy", value));

function addException() {
  const date = salonToday();
  draft.exceptions.push({ from: date, to: date, type: "closed", start: "09:00", end: "18:00" });
}
function apply(user) {
  Object.assign(draft, scheduleDraft(user));
  original.value = JSON.stringify(schedulePayload(draft));
  error.value = "";
  conflict.value = null;
}
async function save() {
  if (saving.value || conflict.value) {
    return;
  }
  saving.value = true;
  error.value = "";
  try {
    const { data } = await api.patch(`/users/${props.user.id}/schedule`, schedulePayload(draft), { silent: true });
    apply(data);
    emit("updated", data);
    pushFlash("График мастера сохранён");
  } catch (failure) {
    if (failure.response?.status === 409 && failure.response.data?.data) {
      conflict.value = failure.response.data.data;
      emit("updated", conflict.value);
      error.value = "График изменился в другом окне. Ваш черновик сохранён.";
    } else {
      const validation = Object.values(failure.response?.data?.errors || {}).flat();
      error.value = validation[0] || failure.response?.data?.message || "Не удалось сохранить график.";
    }
  } finally {
    saving.value = false;
  }
}
</script>
