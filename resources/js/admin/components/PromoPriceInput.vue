<template>
  <div>
    <div class="d-flex gap-1">
      <select
        v-model="mode"
        class="form-select promo-mode"
        :class="{ 'form-select-sm': small }"
        :aria-label="`${label}: способ`"
        :disabled="disabled"
        @change="onMode">
        <option v-for="option in MODES" :key="option.id" :value="option.id">{{ option.label }}</option>
      </select>
      <div class="input-group" :class="{ 'input-group-sm': small }">
        <span v-if="mode === 'price'" class="input-group-text" aria-hidden="true">od</span>
        <input
          :id="id"
          v-model="value"
          type="text"
          inputmode="decimal"
          autocomplete="off"
          class="form-control"
          :class="{ 'is-invalid': invalid, 'is-conflict': conflict }"
          :placeholder="mode === 'percent' ? '20' : mode === 'price' ? '39,90' : '5'"
          :aria-describedby="mode === 'price' ? null : `${id}-result`"
          :disabled="disabled"
          @input="emitPrice" />
        <span class="input-group-text" aria-hidden="true">{{ mode === "percent" ? "%" : "€" }}</span>
      </div>
    </div>
    <div v-if="mode !== 'price'" :id="`${id}-result`" class="small text-secondary mt-1" data-test="promo-result">
      {{ result }}
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue";
import { centsToInput, promoCents } from "../services/promotions";

// The model is always the final promotion price ("39,90"): a percent or an amount is only a way to enter it.
const props = defineProps({
  id: { type: String, required: true },
  label: { type: String, default: "Акционная цена" },
  modelValue: { type: String, default: "" },
  regularCents: { type: Number, default: null },
  small: { type: Boolean, default: false },
  invalid: { type: Boolean, default: false },
  conflict: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
});
const emit = defineEmits(["update:modelValue"]);

const MODES = [
  { id: "price", label: "Цена" },
  { id: "percent", label: "Скидка, %" },
  { id: "amount", label: "Скидка, €" },
];

const mode = ref("price");
const value = ref(props.modelValue);

function computedPrice() {
  if (mode.value === "price") {
    return value.value;
  }
  const cents = props.regularCents === null ? null : promoCents(mode.value, value.value, props.regularCents);

  return cents === null ? "" : centsToInput(cents);
}

const result = computed(() => {
  if (props.regularCents === null) {
    return "Сначала выберите позицию.";
  }
  const price = computedPrice();
  if (price) {
    return `Акционная цена: od ${price} €`;
  }

  return mode.value === "percent"
    ? "Целое число от 1 до 99; цена должна остаться больше нуля."
    : "Скидка должна быть больше нуля и меньше обычной цены.";
});

const emitPrice = () => emit("update:modelValue", computedPrice());

function onMode() {
  // Back to "price" keeps the calculated price; a discount starts empty.
  value.value = mode.value === "price" ? props.modelValue : "";
  emitPrice();
}

// Set from outside (saved version taken, form cleared): show it as a price.
watch(
  () => props.modelValue,
  (price) => {
    if (price !== computedPrice()) {
      mode.value = "price";
      value.value = price;
    }
  }
);

// The regular price changed or another item was chosen: the same discount gives another price.
watch(
  () => props.regularCents,
  () => {
    if (mode.value !== "price") {
      emitPrice();
    }
  }
);
</script>

<style scoped>
.promo-mode {
  flex: 0 0 7.25rem;
  width: 7.25rem;
}

.is-conflict {
  border-color: #fd7e14;
  box-shadow: 0 0 0 0.15rem rgba(253, 126, 20, 0.2);
}
</style>
