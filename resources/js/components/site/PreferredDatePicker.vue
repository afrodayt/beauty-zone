<template>
  <div class="bz-date-field">
    <!--
      The package reads `centered` only when it is created (a later change leaves the menu empty), so a
      switch between phone and wider layouts creates the picker again.
    -->
    <VueDatePicker
      :key="narrow ? 'centered' : 'floating'"
      ref="picker"
      class="bz-datepicker"
      :model-value="modelValue || null"
      model-type="yyyy-MM-dd"
      :formats="formats"
      :locale="sk"
      :week-start="WeekStart.Monday"
      :time-config="timeConfig"
      :min-date="minDate"
      :max-date="maxDate"
      prevent-min-max-navigation
      :start-date="minDate"
      auto-apply
      dark
      :centered="narrow"
      :floating="floating"
      :config="pickerConfig"
      :disabled="disabled"
      placeholder="DD.MM.RRRR"
      :input-attrs="inputAttrs"
      :aria-labels="ariaLabels"
      @keydown.capture="onFieldKeydown"
      @focusin="onFocusIn"
      @open="onOpen"
      @closed="onClosed"
      @cleared="onCleared"
      @update-month-year="onMonthChange"
      @update:model-value="update">
      <!--
        Own header instead of the package's month and year lists (their keyboard handling loses focus):
        previous / month and year / next. aria-disabled (not disabled), so a focused button keeps focus.
      -->
      <template #month-year="{ month, year, handleMonthYearChange, isDisabled }">
        <div class="bz-datepicker__head">
          <button
            type="button"
            class="bz-datepicker__nav"
            aria-label="Predchádzajúci mesiac"
            :aria-disabled="isDisabled(false) ? 'true' : null"
            @click="isDisabled(false) || handleMonthYearChange(false, true)">
            <span aria-hidden="true">‹</span>
          </button>
          <p class="bz-datepicker__title" aria-live="polite">{{ monthTitle(month, year) }}</p>
          <button
            type="button"
            class="bz-datepicker__nav"
            aria-label="Nasledujúci mesiac"
            :aria-disabled="isDisabled(true) ? 'true' : null"
            @click="isDisabled(true) || handleMonthYearChange(true, true)">
            <span aria-hidden="true">›</span>
          </button>
        </div>
      </template>
    </VueDatePicker>
    <!--
      Phone: the page behind the centred calendar is dimmed and cannot be tapped. A tap on it closes the
      calendar on its click (not on pointerdown, see pickerConfig), so the tap never reaches the page; it
      does not take focus either (it goes back to the field).
    -->
    <div
      v-if="narrow && menuOpen"
      class="bz-datepicker__backdrop"
      aria-hidden="true"
      @mousedown.prevent
      @click="closeFromBackdrop"></div>
  </div>
</template>

<script setup>
// The preferred date of an inquiry: a wish, not a booking. The value is the exact calendar day as
// "YYYY-MM-DD" (or "" for none). The picker parses and formats it with date-fns in the browser's local
// time, so a day never shifts through UTC; min/max come from the server (Europe/Bratislava) as the
// same strings and are turned into local dates here.
import { VueDatePicker, WeekStart } from "@vuepic/vue-datepicker";
import "@vuepic/vue-datepicker/dist/main.css";
import { sk } from "date-fns/locale/sk";
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue";

const props = defineProps({
  modelValue: { type: String, default: "" },
  id: { type: String, required: true },
  min: { type: String, default: null },
  max: { type: String, default: null },
  describedBy: { type: String, default: null },
  invalid: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
});

const emit = defineEmits(["update:modelValue"]);

const DAY_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/;
const CELL_ID = /^dp-(\d{4}-\d{2}-\d{2})$/;

// "2026-12-24" -> local midnight of that day (never new Date("2026-12-24"), which is UTC midnight).
function localDay(value) {
  const match = DAY_PATTERN.exec(value ?? "");
  return match ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])) : undefined;
}

// Local date -> "2026-12-24", as the package names its day cells ("dp-2026-12-24").
function dayString(date) {
  const pad = (number) => String(number).padStart(2, "0");
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

const minDate = computed(() => localDay(props.min));
const maxDate = computed(() => localDay(props.max));

const formats = { input: "dd.MM.yyyy", preview: "dd.MM.yyyy" };
const timeConfig = { enableTimePicker: false };
// Wider screens: the calendar opens under the field, aligned with the form's left edge. Never above it:
// there the package re-creates the menu when its height changes (a 4-week month), which resets the month
// on show and drops focus (14.1.0). onOpen scrolls it into view instead.
const floating = { placement: "bottom-start", flip: false };

const monthNames = new Intl.DateTimeFormat("sk-SK", { month: "long" });
// 11, 2026 -> "december 2026"
const monthTitle = (month, year) => `${monthNames.format(new Date(year, month, 1))} ${year}`;

const inputAttrs = computed(() => ({
  id: props.id,
  clearable: true,
  autocomplete: "off",
  state: props.invalid ? false : undefined,
}));

const dayLabel = new Intl.DateTimeFormat("sk-SK", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
const weekDays = ["pondelok", "utorok", "streda", "štvrtok", "piatok", "sobota", "nedeľa"];

const ariaLabels = {
  toggleOverlay: "Prepnúť výber",
  menu: "Kalendár na výber dátumu",
  input: "Preferovaný dátum",
  openYearsOverlay: "Vybrať rok",
  openMonthsOverlay: "Vybrať mesiac",
  nextMonth: "Nasledujúci mesiac",
  prevMonth: "Predchádzajúci mesiac",
  nextYear: "Nasledujúci rok",
  prevYear: "Predchádzajúci rok",
  day: (day) => dayLabel.format(day.value),
  // The header starts on Monday (week-start above).
  weekDay: (index) => weekDays[index] ?? "",
  clearInput: "Vymazať dátum",
  calendarIcon: "Otvoriť kalendár",
  monthPicker: (overlay) => (overlay ? "Výber mesiaca" : "Mesiac"),
  yearPicker: (overlay) => (overlay ? "Výber roka" : "Rok"),
};

function update(value) {
  // Only a whole calendar day goes to the form; clearing gives "".
  emit("update:modelValue", typeof value === "string" && DAY_PATTERN.test(value) ? value : "");
}

const picker = ref(null);

// --- Keyboard -------------------------------------------------------------------------------------
// The package's own arrow keys in the day grid change the month and lose focus (14.1.0), and every day
// is a Tab stop. The grid works like a date picker dialog instead: one day is in the Tab order, arrows
// move by day/week, Home/End to the week's Monday/Sunday, PageUp/PageDown by month, always within
// min/max. Enter or Space picks the day (the package's own cell handler); Escape closes.

const input = () => document.getElementById(props.id);
const menu = () => picker.value?.dpWrapMenuRef?.()?.value ?? null;
const cells = () => [...(menu()?.querySelectorAll(".dp--calendar-item") ?? [])];
const cellDay = (element) => CELL_ID.exec(element?.id ?? "")?.[1] ?? null;
// A day of the month on show (not a neighbouring month's day at the edge of the grid).
const shownCell = (day) => cells().find((cell) => cellDay(cell) === day && !cell.querySelector(".dp--cell-offset"));

let openedByKey = false;
let wanted = null; // the day that should get focus once its month is on show

function clamp(date) {
  if (minDate.value && date < minDate.value) {
    return minDate.value;
  }
  if (maxDate.value && date > maxDate.value) {
    return maxDate.value;
  }
  return date;
}

// Only one day in the Tab order: the given one, else the chosen day, today or the first day on show.
function rove(cell = null) {
  const all = cells();
  const target =
    cell ??
    all.find((item) => item.getAttribute("aria-selected") === "true") ??
    all.find((item) => item.querySelector(".dp--today")) ??
    all.find((item) => !item.hasAttribute("aria-disabled") && !item.querySelector(".dp--cell-offset"));
  all.forEach((item) => item.setAttribute("tabindex", item === target ? "0" : "-1"));
}

function focusDay(date) {
  const day = dayString(clamp(date));
  const cell = shownCell(day);
  if (cell) {
    wanted = null;
    rove(cell);
    cell.focus({ preventScroll: true });
    return;
  }
  // Another month: show it, then focus the day (onMonthChange).
  wanted = day;
  const target = localDay(day);
  picker.value?.setMonthYear({ month: target.getMonth(), year: target.getFullYear() });
}

const moves = {
  ArrowLeft: (date) => addDays(date, -1),
  ArrowRight: (date) => addDays(date, 1),
  ArrowUp: (date) => addDays(date, -7),
  ArrowDown: (date) => addDays(date, 7),
  Home: (date) => addDays(date, -((date.getDay() + 6) % 7)),
  End: (date) => addDays(date, 6 - ((date.getDay() + 6) % 7)),
  PageUp: (date) => addMonths(date, -1),
  PageDown: (date) => addMonths(date, 1),
};

function addDays(date, days) {
  return new Date(date.getFullYear(), date.getMonth(), date.getDate() + days);
}

// The same day of another month, or its last day (31 January -> 28 February).
function addMonths(date, months) {
  const lastDay = new Date(date.getFullYear(), date.getMonth() + months + 1, 0).getDate();
  return new Date(date.getFullYear(), date.getMonth() + months, Math.min(date.getDate(), lastDay));
}

const pickerConfig = {
  // The package closes on pointerdown outside the calendar; a tap on the phone backdrop closes it on
  // click instead (closeFromBackdrop), so that the click does not land on the page under it.
  onClickOutside(validate, event) {
    if (!event?.target?.classList?.contains("bz-datepicker__backdrop")) {
      picker.value?.closeMenu();
    }
  },
  // Runs before the package handles a key in the open calendar; false skips the package.
  onInternalKeydown(event) {
    const day = cellDay(event.target);
    const move = moves[event.key];
    if (!day || !move || event.altKey || event.ctrlKey || event.metaKey) {
      return true;
    }
    event.preventDefault();
    event.stopPropagation();
    focusDay(move(localDay(day)));
    return false;
  },
};

// On the field: Enter (the package) and also Space or ArrowDown open the calendar with focus on a day.
// When it is already open (e.g. by mouse), Space or ArrowDown move focus into it.
function onFieldKeydown(event) {
  if (event.target !== input() || props.disabled) {
    return;
  }
  const open = input().getAttribute("aria-expanded") === "true";
  if (event.key === "Enter") {
    openedByKey = true;
  } else if (event.key === " " || event.key === "ArrowDown") {
    event.preventDefault();
    if (open) {
      focusDay(localDay(props.modelValue) ?? minDate.value ?? new Date());
    } else {
      openedByKey = true;
      picker.value?.openMenu();
    }
  }
}

function onFocusIn(event) {
  if (cellDay(event.target)) {
    rove(event.target);
  }
}

// Waits for the package to render the days (it shows the menu a frame or two after "open").
async function whenCellsShown() {
  for (let frame = 0; frame < 10 && !cells().length; frame++) {
    await new Promise((resolve) => requestAnimationFrame(resolve));
  }
  await nextTick();
}

const menuOpen = ref(false);

function closeFromBackdrop() {
  picker.value?.closeMenu();
}

async function onOpen() {
  const byKey = openedByKey;
  openedByKey = false;
  wanted = null;
  menuOpen.value = true;
  await whenCellsShown();
  rove();
  if (byKey) {
    focusDay(localDay(props.modelValue) ?? minDate.value ?? new Date());
  }
  if (!narrow.value) {
    // Always under the field (no flip): bring all of it into view when the field is low on the screen,
    // once the package has placed it and its opening slide (0.1 s) is over.
    await new Promise((resolve) => setTimeout(resolve, 150));
    picker.value?.$el?.querySelector(".dp--menu")?.scrollIntoView({ block: "nearest" });
  }
}

async function onMonthChange() {
  await nextTick();
  await new Promise((resolve) => requestAnimationFrame(resolve));
  const cell = wanted && shownCell(wanted);
  if (cell) {
    wanted = null;
    rove(cell);
    cell.focus({ preventScroll: true });
  } else {
    rove();
  }
}

// Closing removes the calendar, and clearing removes the clear button: focus that was in them would fall
// to the page. It goes back to the field (not when it has already moved elsewhere, e.g. by Tab).
function keepFocusInField() {
  const active = document.activeElement;
  const field = input();
  const root = picker.value?.$el;
  if (field && (!active || active === document.body || (active !== field && root?.contains(active)))) {
    field.focus({ preventScroll: true });
  }
}

function onClosed() {
  openedByKey = false;
  wanted = null;
  menuOpen.value = false;
  // After the key that closed it: the package also handles "keypress" on the field, so the Enter that
  // picked a day would open the calendar again if the field had focus already.
  setTimeout(keepFocusInField);
}

async function onCleared() {
  await nextTick();
  keepFocusInField();
}

// --- Layout and field attributes ------------------------------------------------------------------

// On a phone the calendar opens in the middle of the screen (no room next to the field). Known before the
// first render, so the picker is created in the right mode.
const narrowQuery = window.matchMedia("(max-width: 599.98px)");
const narrow = ref(narrowQuery.matches);
// The new picker starts closed; focus that was in the old one goes to the new field.
async function onNarrowChange() {
  const hadFocus = !!picker.value?.$el?.contains(document.activeElement);
  menuOpen.value = false;
  narrow.value = narrowQuery.matches;
  await nextTick();
  if (hadFocus) {
    input()?.focus({ preventScroll: true });
  }
}

// The picker renders its own input, without aria-describedby: link it to the field's hint and error.
function syncDescribedBy() {
  const element = input();
  if (!element) {
    return;
  }
  if (props.describedBy) {
    element.setAttribute("aria-describedby", props.describedBy);
  } else {
    element.removeAttribute("aria-describedby");
  }
}

// Also after the picker is created again (its input is a new element).
watch(
  () => [props.describedBy, narrow.value],
  () => nextTick(syncDescribedBy)
);

onMounted(() => {
  narrowQuery.addEventListener("change", onNarrowChange);
  syncDescribedBy();
});

onBeforeUnmount(() => {
  narrowQuery.removeEventListener("change", onNarrowChange);
});
</script>
