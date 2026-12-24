<template>
  <div
    :id="id"
    class="bz-availability"
    tabindex="-1"
    :aria-invalid="invalid ? 'true' : null"
    :aria-describedby="describedBy">
    <div class="bz-availability__heading">
      <button
        type="button"
        class="bz-availability__nav"
        aria-label="Predchádzajúci týždeň"
        :disabled="disabled || !canPrev"
        @click="moveWeek(-7)">
        <span aria-hidden="true">‹</span>
      </button>
      <p class="bz-availability__range" aria-live="polite">{{ rangeLabel }}</p>
      <button
        type="button"
        class="bz-availability__nav"
        aria-label="Nasledujúci týždeň"
        :disabled="disabled || !canNext"
        @click="moveWeek(7)">
        <span aria-hidden="true">›</span>
      </button>
    </div>
    <div class="bz-availability__week" role="group" aria-label="Preferovaný deň návštevy" :aria-busy="loading">
      <div v-for="(day, index) in days" :key="day" class="bz-availability__column">
        <span class="bz-availability__weekday" aria-hidden="true">{{ weekdays[index] }}</span>
        <button
          type="button"
          class="bz-availability__day"
          :class="{ 'is-available': availableSet.has(day), 'is-selected': modelValue === day }"
          :disabled="disabled || loading || !availableSet.has(day)"
          :aria-label="dayLabel(day)"
          :aria-pressed="modelValue === day"
          @click="emit('update:modelValue', day)">
          <span>{{ Number(day.slice(-2)) }}</span>
        </button>
      </div>
    </div>
    <p v-if="modelValue" class="bz-availability__selection">
      Vybraný deň:
      <strong>{{ fullDate(modelValue) }}</strong>
      <span v-if="modelValue === retryDate && !availableSet.has(modelValue) && mondayOf(modelValue) === week">
        — dátum z predchádzajúceho pokusu, žiadosť môžete odoslať znova na overenie doručenia.
      </span>
    </p>
    <div class="bz-availability__message" role="status" aria-live="polite">
      <template v-if="!serviceId">Najprv vyberte službu vo formulári.</template>
      <template v-else-if="loading">Načítavame dostupné dni…</template>
      <template v-else-if="failed">
        Dostupnosť sa nepodarilo načítať.
        <button type="button" class="bz-inquiry__secondary" :disabled="disabled" @click="refresh()">
          Skúsiť znova
        </button>
      </template>
      <template v-else-if="!dates.length">
        Na tento týždeň nie sú dostupné dni. Skúste ďalší týždeň alebo nám zavolajte.
      </template>
      <template v-else>
        <span class="bz-availability__dot" aria-hidden="true"></span>
        Zelené dni sú dostupné.
      </template>
    </div>
    <p v-if="serviceId && !loading && (failed || !dates.length)" class="bz-field__hint">
      Kontakt:
      <a :href="contact.phoneHref">{{ contact.phone }}</a>
    </p>
  </div>
</template>

<script setup>
import axios from "axios";
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { contact } from "./pageData.js";
import {
  addDays,
  mondayOf,
  daysOfWeek,
  availabilityDates,
  availabilityRequests,
  unavailableSelection,
} from "./inquiryAvailability.js";

const props = defineProps({
  id: { type: String, required: true },
  modelValue: { type: String, default: "" },
  serviceId: { type: String, default: "" },
  min: { type: String, required: true },
  max: { type: String, required: true },
  availabilityUrl: { type: String, required: true },
  retryDate: { type: String, default: "" },
  describedBy: { type: String, default: null },
  invalid: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
});
const emit = defineEmits(["update:modelValue", "invalidated"]);
const week = ref(mondayOf(props.modelValue || props.min));
const minimum = ref(props.min);
const maximum = ref(props.max);
const dates = ref([]);
const loading = ref(false);
const failed = ref(false);
const requests = availabilityRequests();
const weekdays = ["Po", "Ut", "St", "Št", "Pi", "So", "Ne"];
const days = computed(() => daysOfWeek(week.value));
const availableSet = computed(() => new Set(dates.value));
const canPrev = computed(() => !!week.value && week.value > mondayOf(minimum.value));
const canNext = computed(() => !!week.value && week.value < mondayOf(maximum.value));
const formatter = new Intl.DateTimeFormat("sk-SK", { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" });
const dayFormatter = new Intl.DateTimeFormat("sk-SK", {
  weekday: "long",
  day: "numeric",
  month: "long",
  year: "numeric",
  timeZone: "UTC",
});
const fullDate = (date) => formatter.format(new Date(`${date}T00:00:00Z`));
const rangeLabel = computed(() => (days.value.length ? `${fullDate(days.value[0])} – ${fullDate(days.value[6])}` : ""));

function dayLabel(day) {
  const label = dayFormatter.format(new Date(`${day}T00:00:00Z`));
  return `${label}, ${availableSet.value.has(day) ? "dostupný" : "nedostupný"}`;
}

function moveWeek(delta) {
  if ((delta < 0 && !canPrev.value) || (delta > 0 && !canNext.value)) {
    return;
  }
  week.value = addDays(week.value, delta);
}

async function load() {
  const current = requests.begin();
  dates.value = [];
  failed.value = false;
  if (!props.serviceId || !week.value) {
    loading.value = false;
    return;
  }
  const requestedWeek = week.value;
  const service = props.serviceId;
  loading.value = true;
  try {
    const { data } = await axios.get(props.availabilityUrl, {
      params: { service_id: service, week: requestedWeek },
      timeout: 15000,
      headers: { Accept: "application/json" },
    });
    if (!current() || service !== props.serviceId || requestedWeek !== week.value) {
      return;
    }
    if (mondayOf(data?.today)) {
      minimum.value = data.today;
    }
    if (mondayOf(data?.max_date)) {
      maximum.value = data.max_date;
    }
    dates.value = availabilityDates(data, requestedWeek, minimum.value, maximum.value);
    if (
      unavailableSelection({
        selected: props.modelValue,
        week: requestedWeek,
        dates: dates.value,
        retryDate: props.retryDate,
      })
    ) {
      emit("invalidated", props.modelValue);
    }
  } catch {
    if (current()) {
      failed.value = true;
      dates.value = [];
    }
  } finally {
    if (current()) {
      loading.value = false;
    }
  }
}

function refresh(date = props.modelValue) {
  const candidate = mondayOf(date);
  const selectedWeek =
    candidate && candidate >= mondayOf(minimum.value) && candidate <= mondayOf(maximum.value)
      ? candidate
      : mondayOf(minimum.value);
  if (selectedWeek && selectedWeek !== week.value) {
    week.value = selectedWeek;
  } else {
    load();
  }
}

watch(
  [() => props.serviceId, week],
  ([service], previous) => {
    if (previous?.length && service !== previous[0]) {
      const selectedWeek = mondayOf(props.modelValue);
      const target = selectedWeek || mondayOf(minimum.value);
      if (target !== week.value) {
        week.value = target;
        return;
      }
    }
    load();
  },
  { immediate: true }
);
onBeforeUnmount(() => requests.cancel());
defineExpose({ refresh });
</script>
