<template>
  <section v-if="sent" class="bz-inquiry-done" aria-labelledby="bz-inquiry-done-title">
    <h2 id="bz-inquiry-done-title" ref="doneHeading" class="bz-inquiry-done__title" tabindex="-1">
      Ďakujeme, žiadosť sme prijali
    </h2>
    <p class="bz-inquiry-done__text">
      Ozveme sa vám na číslo
      <span class="bz-nowrap">{{ sent.phone }}</span>
      a spolu dohodneme termín. Termín je potvrdený až po dohode s nami.
    </p>
    <dl class="bz-inquiry-done__summary">
      <div>
        <dt>Služba</dt>
        <dd>{{ sent.serviceName }}</dd>
      </div>
      <div v-if="sent.priceLabel">
        <dt>Položka cenníka</dt>
        <dd>{{ sent.priceLabel }} – {{ fromPrice(sent.priceFormatted) }}</dd>
      </div>
      <div v-if="sent.preferredDate">
        <dt>Preferovaný dátum</dt>
        <dd>{{ formatDate(sent.preferredDate) }}</dd>
      </div>
    </dl>
    <div class="bz-inquiry-done__actions">
      <a class="bz-btn bz-btn--gold" href="/">Späť na úvod</a>
      <button type="button" class="bz-inquiry__secondary" @click="startOver">Odoslať ďalšiu žiadosť</button>
    </div>
  </section>

  <form v-else class="bz-inquiry" novalidate autocomplete="off" @submit.prevent="submit">
    <!--
      autocomplete="off": the browser must not refill the fields on Back/Forward, because it does so
      without telling Vue (the form would show one service and send another). Name and phone keep
      their own autofill hints.
    -->
    <div
      v-if="unknownNotice || shownAlert || withdrawnNotice || priceChange"
      id="bz-inquiry-alert"
      ref="alertEl"
      class="bz-inquiry__alert"
      :class="{ 'is-price': priceChange }"
      role="alert"
      tabindex="-1">
      <!-- Kept apart from the other messages, so none of them hides another. -->
      <p v-if="unknownNotice" class="bz-inquiry__alert-text">{{ unknownNotice }}</p>
      <p v-if="withdrawnNotice" class="bz-inquiry__alert-text">{{ withdrawnNotice }}</p>
      <p v-if="shownAlert" class="bz-inquiry__alert-text">{{ shownAlert.text }}</p>
      <!-- Shown next to any other message, e.g. about a request with an unknown outcome. -->
      <template v-if="priceChange">
        <p v-if="shownAlert?.kind !== 'price'" class="bz-inquiry__alert-text">
          Vybraná položka cenníka sa medzitým zmenila.
        </p>
        <p v-if="priceChange.labelChanged" class="bz-inquiry__alert-text">
          Pôvodne {{ priceChange.fromLabel }} – {{ priceChange.from }}, teraz
          <strong>{{ `${priceChange.label} – ${priceChange.to}.` }}</strong>
        </p>
        <p v-else class="bz-inquiry__alert-text">
          {{ priceChange.label }}: pôvodne {{ priceChange.from }}, teraz
          <strong>{{ `${priceChange.to}.` }}</strong>
        </p>
        <button type="button" class="bz-btn bz-btn--gold bz-inquiry__confirm" @click="confirmPrice">
          {{ priceChange.labelChanged ? "Potvrdiť zmenu a odoslať" : "Potvrdiť novú sumu a odoslať" }}
        </button>
      </template>
      <template v-if="shownAlert">
        <ul v-if="shownAlert.links.length" class="bz-inquiry__alert-list">
          <li v-for="link in shownAlert.links" :key="link.field">
            <a :href="`#${fieldId(link.field)}`" @click.prevent="focusField(link.field)">{{ link.text }}</a>
          </li>
        </ul>
        <p v-if="shownAlert.note" class="bz-inquiry__alert-text">{{ shownAlert.note }}</p>
      </template>
    </div>

    <!-- Locked while a request is on its way, so the confirmation matches what was sent. -->
    <fieldset class="bz-inquiry__fields" :disabled="sending">
      <div class="bz-inquiry__date">
        <p class="bz-field__label">
          Preferovaný dátum
          <span class="bz-field__req" aria-hidden="true">*</span>
        </p>
        <ClusteredDateCalendar
          :id="fieldId('date')"
          ref="calendar"
          :model-value="form.date"
          :service-id="form.serviceId"
          :min="config.dateMin"
          :max="config.dateMax"
          :availability-url="config.availabilityUrl"
          :retry-date="retryDate"
          :invalid="!!errors.date"
          :disabled="sending"
          :described-by="describedBy('date', true)"
          @update:model-value="onDateSelected"
          @invalidated="onDateUnavailable" />
        <p :id="hintId('date')" class="bz-field__hint">
          Vyberte dostupný deň. Termín potvrdíme telefonicky, presný čas dohodneme spolu.
        </p>
        <p v-if="errors.date" :id="errorId('date')" class="bz-field__error">{{ errors.date }}</p>
        <details v-if="legacyRetry && form.serviceId" class="bz-availability__retry">
          <summary>Opakovať predchádzajúcu žiadosť</summary>
          <p class="bz-field__hint">
            Ak ste už odoslali žiadosť bez potvrdenia, môžete zadať pôvodný dátum na overenie doručenia. Nie je to nový
            dostupný termín. Uveďte aj ostatné pôvodné údaje.
          </p>
          <label class="bz-field__label" for="bz-inquiry-retry-date">Pôvodný dátum</label>
          <input
            id="bz-inquiry-retry-date"
            class="bz-input"
            type="date"
            :value="retryDate"
            @input="onRetryDate($event.target.value)" />
        </details>
      </div>
      <div class="bz-inquiry__details">
        <p class="bz-inquiry__legend">
          Polia označené
          <span aria-hidden="true">*</span>
          sú povinné.
        </p>

        <div class="bz-field">
          <label class="bz-field__label" :for="fieldId('service')">
            Služba
            <span class="bz-field__req" aria-hidden="true">*</span>
          </label>
          <select
            :id="fieldId('service')"
            v-model="form.serviceId"
            class="bz-input"
            required
            :aria-invalid="errors.service ? 'true' : null"
            :aria-describedby="describedBy('service', !!form.serviceId && !priceItems.length)"
            @change="onServiceChange">
            <option value="" disabled>Vyberte službu</option>
            <option v-for="service in services" :key="service.id" :value="service.id">
              {{ service.name }}
            </option>
          </select>
          <p v-if="form.serviceId && !priceItems.length" :id="hintId('service')" class="bz-field__hint">
            Cenu tejto služby vám povieme pri dohodnutí termínu.
          </p>
          <p v-if="errors.service" :id="errorId('service')" class="bz-field__error">{{ errors.service }}</p>
        </div>

        <div v-if="priceItems.length" class="bz-field">
          <label class="bz-field__label" :for="fieldId('price')">Položka cenníka</label>
          <select
            :id="fieldId('price')"
            v-model="form.priceId"
            class="bz-input"
            :aria-invalid="errors.price ? 'true' : null"
            :aria-describedby="describedBy('price', true)"
            @change="onPriceChange">
            <option value="">Bez konkrétnej položky</option>
            <option v-for="item in priceItems" :key="item.id" :value="item.id">
              {{ item.label }} – {{ fromPrice(item.priceFormatted)
              }}{{ item.promotion ? ` (akcia, bežne ${fromPrice(item.promotion.regularPriceFormatted)})` : "" }}
            </option>
          </select>
          <p v-if="selectedPrice?.promotion" class="bz-inquiry__promo" aria-live="polite">
            <PriceAmount :item="selectedPrice" />
            <span class="bz-promo-terms">{{ promoTerms }}</span>
          </p>
          <p :id="hintId('price')" class="bz-field__hint">Nepovinné. Rozsah ošetrenia môžeme dohodnúť aj spolu.</p>
          <p v-if="errors.price" :id="errorId('price')" class="bz-field__error">{{ errors.price }}</p>
        </div>

        <div class="bz-field">
          <label class="bz-field__label" :for="fieldId('name')">
            Meno
            <span class="bz-field__req" aria-hidden="true">*</span>
          </label>
          <input
            :id="fieldId('name')"
            v-model="form.name"
            class="bz-input"
            type="text"
            autocomplete="name"
            maxlength="100"
            required
            :aria-invalid="errors.name ? 'true' : null"
            :aria-describedby="describedBy('name', false)"
            @input="clearError('name')" />
          <p v-if="errors.name" :id="errorId('name')" class="bz-field__error">{{ errors.name }}</p>
        </div>

        <div class="bz-field">
          <label class="bz-field__label" :for="fieldId('phone')">
            Telefón
            <span class="bz-field__req" aria-hidden="true">*</span>
          </label>
          <input
            :id="fieldId('phone')"
            v-model="form.phone"
            class="bz-input"
            type="tel"
            inputmode="tel"
            autocomplete="tel"
            maxlength="30"
            required
            :aria-invalid="errors.phone ? 'true' : null"
            :aria-describedby="describedBy('phone', true)"
            @input="clearError('phone')" />
          <p :id="hintId('phone')" class="bz-field__hint">S predvoľbou krajiny, napr. +421 912 345 678.</p>
          <p v-if="errors.phone" :id="errorId('phone')" class="bz-field__error">{{ errors.phone }}</p>
        </div>

        <div class="bz-field">
          <label class="bz-field__label" :for="fieldId('comment')">Poznámka</label>
          <textarea
            :id="fieldId('comment')"
            v-model="form.comment"
            class="bz-input bz-input--area"
            rows="4"
            :maxlength="config.commentMax"
            :aria-invalid="errors.comment ? 'true' : null"
            :aria-describedby="describedBy('comment', true)"
            @input="clearError('comment')"></textarea>
          <p :id="hintId('comment')" class="bz-field__hint">Nepovinné.</p>
          <p v-if="errors.comment" :id="errorId('comment')" class="bz-field__error">{{ errors.comment }}</p>
        </div>
      </div>
    </fieldset>

    <p class="bz-inquiry__note">Odoslaním žiadosti si termín ešte nerezervujete. Ozveme sa vám a termín dohodneme.</p>

    <div class="bz-inquiry__actions">
      <button
        ref="submitButton"
        type="submit"
        class="bz-btn bz-btn--gold bz-btn--lg"
        :aria-disabled="sending ? 'true' : null"
        :class="{ 'is-busy': sending }">
        {{ submitLabel }}
      </button>
      <p class="bz-inquiry__status" role="status">{{ sending ? "Odosielame žiadosť…" : "" }}</p>
    </div>
  </form>
</template>

<script setup>
import { clearInquiryAttempt, prepareInquiryAttempt, readInquiryAttempt } from "./inquiryAttempt.js";
import axios from "axios";
import { computed, nextTick, reactive, ref, shallowRef } from "vue";
import ClusteredDateCalendar from "./ClusteredDateCalendar.vue";

import PriceAmount from "./PriceAmount.vue";
import { formatDate, fromPrice, prefersReducedMotion, promoTerms } from "./pageData.js";

const props = defineProps({
  pageData: { type: Object, required: true },
});

const emit = defineEmits(["sent-change"]);

const REQUEST_TIMEOUT_MS = 15000;
const withdrawnNote = "Vybraná položka cenníka už nie je dostupná. Žiadosť môžete odoslať bez nej.";
const withdrawnServiceNote = "Vybraná služba už nie je dostupná. Vyberte, prosím, inú službu a deň.";
const genericError = "Žiadosť sa nepodarilo odoslať. Údaje zostali vo formulári, skúste to o chvíľu znova.";

// The modal window replaces the list when it loads the current catalog again.
const services = shallowRef(props.pageData.catalog.services);
const config = props.pageData.inquiry;

// Cenník items per service (amounts from the server). The server may later report a new amount
// or a withdrawn item. The homepage passes reactive items and shows the same changes in its promotions.
const pricesByService = reactive(
  Object.fromEntries((props.pageData.prices ?? []).map((entry) => [entry.serviceId, entry.items]))
);

const emptyForm = { serviceId: "", priceId: "", name: "", phone: "", date: "", comment: "" };
const form = reactive({ ...emptyForm, serviceId: config.serviceId ?? "", priceId: config.priceId ?? "" });

const sending = ref(false);
const sent = ref(null);
const errors = ref({});
// { kind: "fields" | "error" | "price" | "withdrawn", text, note? }; field links come from the current errors.
const alert = ref(null);
const priceChange = ref(null);
// A choice that disappeared from the current catalog or Cenník; shown next to any other message.
const withdrawnNotice = ref(null);
// A request that may have been saved. Stays until the server tells its outcome or the visitor starts over.
const unknownNotice = ref(null);
const alertEl = ref(null);
const doneHeading = ref(null);
const submitButton = ref(null);
const calendar = ref(null);
const unresolvedDate = ref(null);
const retryDate = computed(() =>
  unresolvedDate.value?.serviceId === form.serviceId && unresolvedDate.value?.date === form.date
    ? unresolvedDate.value.date
    : ""
);

const priceItems = computed(() => pricesByService[form.serviceId] ?? []);
const selectedPrice = computed(() => priceItems.value.find((item) => item.id === form.priceId) ?? null);
const submitLabel = computed(() => (sending.value ? "Odosielame…" : "Odoslať žiadosť"));

// Form fields and the request keys the server reports errors for.
const serverFields = {
  service_id: "service",
  price_id: "price",
  name: "name",
  phone: "phone",
  preferred_date: "date",
  comment: "comment",
};
const fieldOrder = ["service", "price", "name", "phone", "date", "comment"];

const shownAlert = computed(() => {
  if (!alert.value) {
    return null;
  }
  const links = fieldOrder
    .filter((field) => errors.value[field])
    .map((field) => ({ field, text: errors.value[field] }));
  // A summary of field errors goes away once the visitor has corrected every listed field.
  if (alert.value.kind === "fields" && !links.length) {
    // Every field is fixed: only a general problem (if any) is left to show.
    return alert.value.note ? { kind: "error", text: alert.value.note, links: [] } : null;
  }
  return { ...alert.value, links: alert.value.kind === "fields" ? links : [] };
});

const fieldId = (field) => `bz-inquiry-${field}`;
const hintId = (field) => `${fieldId(field)}-hint`;
const errorId = (field) => `${fieldId(field)}-error`;

function describedBy(field, hasHint) {
  const ids = [];
  if (hasHint) {
    ids.push(hintId(field));
  }
  if (errors.value[field]) {
    ids.push(errorId(field));
  }
  return ids.length ? ids.join(" ") : null;
}

function clearError(field) {
  if (errors.value[field]) {
    const rest = { ...errors.value };
    delete rest[field];
    errors.value = rest;
  }
}

// A new choice replaces messages about the previous one (its new amount, or its withdrawn item).
function dropPriceQuestion() {
  priceChange.value = null;
  withdrawnNotice.value = null;
  if (["price", "withdrawn"].includes(alert.value?.kind)) {
    alert.value = null;
  }
}

function onServiceChange() {
  clearError("service");
  clearError("price");
  dropPriceQuestion();
  if (!priceItems.value.some((item) => item.id === form.priceId)) {
    form.priceId = "";
  }
}

function onDateSelected(date) {
  form.date = date;
  clearError("date");
}

function onRetryDate(date) {
  if (!legacyRetry.value || !form.serviceId) {
    return;
  }
  form.date = date;
  unresolvedDate.value = { serviceId: form.serviceId, date };
  clearError("date");
}

function onDateUnavailable(date) {
  if (form.date !== date) {
    return;
  }
  form.date = "";
  errors.value = { ...errors.value, date: "Tento deň už nie je dostupný. Vyberte iný zelený deň." };
  if (!alert.value || alert.value.kind === "fields") {
    alert.value = { kind: "fields", text: "Vyberte, prosím, iný dostupný dátum." };
  }
}

function onPriceChange() {
  clearError("price");
  dropPriceQuestion();
}

function noteWithdrawnItem() {
  dropPriceQuestion();
  clearError("price");
  withdrawnNotice.value = withdrawnNote;
}

// The date belongs to the service, so it goes too. Contact fields and the attempt key stay.
function noteWithdrawnService() {
  form.serviceId = "";
  form.priceId = "";
  form.date = "";
  dropPriceQuestion();
  clearError("service");
  clearError("price");
  clearError("date");
  withdrawnNotice.value = withdrawnServiceNote;
}

// The current catalog and price list, loaded again by the modal window. Typed values and a pending price question
// on a still offered item stay; a new amount or label of the chosen item asks a question of its own.
// Returns true when the visitor's choice had to be removed.
function updatePrices(freshPrices, freshServices) {
  if (sending.value) {
    return false;
  }
  // What the visitor has seen, copied before the price list is replaced.
  const previous = selectedPrice.value && { ...selectedPrice.value };
  services.value = freshServices;
  const fresh = Object.fromEntries(freshPrices.map((entry) => [entry.serviceId, entry.items]));
  for (const serviceId of Object.keys(pricesByService)) {
    if (!(serviceId in fresh)) {
      delete pricesByService[serviceId];
    }
  }
  Object.assign(pricesByService, fresh);

  if (form.serviceId && !freshServices.some((service) => service.id === form.serviceId)) {
    noteWithdrawnService();
    return true;
  }
  const item = selectedPrice.value;
  if (form.priceId && !item) {
    form.priceId = "";
    noteWithdrawnItem();
    return true;
  }
  if (priceChange.value) {
    // The question must name the amount that its button would send.
    Object.assign(priceChange.value, {
      label: item.label,
      to: fromPrice(item.priceFormatted),
      labelChanged: item.label !== priceChange.value.fromLabel,
    });
    // Back to what the visitor has seen: there is nothing left to confirm.
    if (item.label === priceChange.value.fromLabel && item.priceCents === priceChange.value.fromCents) {
      priceChange.value = null;
      if (alert.value?.kind === "price") {
        alert.value = null;
      }
    }
  } else if (previous && (item.priceCents !== previous.priceCents || item.label !== previous.label)) {
    priceChange.value = {
      fromLabel: previous.label,
      fromCents: previous.priceCents,
      label: item.label,
      from: fromPrice(previous.priceFormatted),
      to: fromPrice(item.priceFormatted),
      labelChanged: item.label !== previous.label,
    };
  }
  return false;
}

// A promotion picked next to the form: the same as choosing both in the lists, so everything already typed stays.
// The modal window passes undefined for a link without an item and null for an item that is no longer offered.
async function choose(serviceId, priceId) {
  if (sent.value) {
    await startOver();
  }
  // A request on its way must match its confirmation: then the form is only shown.
  if (!sending.value) {
    // The modal window passes an empty service for a link to a service that is no longer offered.
    if (!serviceId) {
      noteWithdrawnService();
      await focusAlert();
      return;
    }
    const keptId = form.serviceId === serviceId ? form.priceId : "";
    const nextId = priceId === undefined ? keptId : priceId ?? "";
    // The same choice again keeps its messages, including a question about a new amount.
    if (form.serviceId !== serviceId || form.priceId !== nextId) {
      form.priceId = nextId;
      form.serviceId = serviceId;
      onServiceChange();
    }
    if (priceId === null) {
      noteWithdrawnItem();
    }
    await nextTick();
  }
  const field = document.getElementById(fieldId("price")) ?? submitButton.value;
  field?.scrollIntoView({ block: "center", behavior: prefersReducedMotion() ? "instant" : "smooth" });
  field?.focus({ preventScroll: true });
}

defineExpose({ choose, updatePrices, focusAlert, sending });

function focusField(field) {
  document.getElementById(fieldId(field))?.focus();
}

// While the mobile menu is open, focus stays in it (its focus trap); the result is visible after closing.
function mobileMenuOpen() {
  const menu = document.getElementById("bz-mobile-menu");
  return !!menu && menu.getClientRects().length > 0;
}

async function focusAlert() {
  await nextTick();
  if (!mobileMenuOpen()) {
    alertEl.value?.focus();
  }
}

// Persist only the opaque UUID, without a lifetime. If storage is unavailable or
// corrupted, do not risk creating a new duplicate after reload; contact the salon.
let attemptKey = null;
try {
  attemptKey = readInquiryAttempt(window.sessionStorage);
} catch {
  // The actual submit checks storage again and displays a contact fallback on failure.
}
const legacyRetry = ref(!!attemptKey);

function currentAttemptKey() {
  attemptKey = prepareInquiryAttempt(window.sessionStorage, attemptKey, newKey);
  return attemptKey;
}

function finishAttempt() {
  try {
    clearInquiryAttempt(window.sessionStorage, attemptKey);
  } catch {
    // A definitive response can still be displayed. A later POST must re-check storage.
  }
  attemptKey = null;
  legacyRetry.value = false;
}

function newKey() {
  const bytes = window.crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function requestBody() {
  return {
    service_id: form.serviceId,
    price_id: selectedPrice.value?.id ?? null,
    // The amount and label the visitor sees; the server compares them with the current item.
    expected_price_cents: selectedPrice.value?.priceCents ?? null,
    expected_price_label: selectedPrice.value?.label ?? null,
    name: form.name,
    phone: form.phone,
    preferred_date: form.date || null,
    comment: form.comment || null,
  };
}

// Same normalization as the server (SiteInquiryRequest), to show the number as it was saved.
function normalizedPhone(phone) {
  const compact = phone.replace(/\([\s\u00a0\u202f]*0[\s\u00a0\u202f]*\)/g, "").replace(/[\s\u00a0\u202f\-()./]+/g, "");
  return compact.startsWith("00") ? `+${compact.slice(2)}` : compact;
}

async function submit() {
  if (sending.value) {
    return;
  }
  if (priceChange.value) {
    // The new amount is confirmed only with the button next to it, never by a repeated submit.
    await focusAlert();
    return;
  }
  await send();
}

async function confirmPrice() {
  if (sending.value) {
    return;
  }
  priceChange.value = null;
  await send();
}

async function send(refreshSessionOn419 = true) {
  // A new inquiry needs a date. An unresolved legacy key may still be replayed by the server.
  if (!form.date && !legacyRetry.value) {
    errors.value = { ...errors.value, date: "Vyberte dostupný deň v kalendári." };
    alert.value = { kind: "fields", text: "Skontrolujte, prosím, vyznačené polia:" };
    await focusAlert();
    return;
  }
  const body = requestBody();
  let key;
  try {
    key = currentAttemptKey();
  } catch {
    alert.value = {
      kind: "error",
      text: "Nie je možné bezpečne odoslať žiadosť. Mohla už byť prijatá. Skontrolujte nastavenia prehliadača alebo nás, prosím, kontaktujte telefonicky.",
    };
    await focusAlert();
    return;
  }
  unresolvedDate.value = { serviceId: body.service_id, date: body.preferred_date || "" };

  // The fields get disabled and the message (with its confirm button) goes away below: keep focus
  // on the submit button instead of losing it.
  if (document.activeElement?.closest(".bz-inquiry__fields, .bz-inquiry__alert")) {
    submitButton.value?.focus({ preventScroll: true });
  }
  sending.value = true;
  alert.value = null;
  withdrawnNotice.value = null;
  errors.value = {};

  try {
    const response = await axios.post(
      config.submitUrl,
      { idempotency_key: key, ...body },
      { timeout: REQUEST_TIMEOUT_MS, headers: { Accept: "application/json" } }
    );
    const data = response.data;
    if (![200, 201].includes(response.status) || data?.code !== "received" || !isInquirySummary(data.inquiry)) {
      // Not the answer of this endpoint (e.g. a proxy page): treat it as unknown and keep the key.
      throw Object.assign(new Error("Unexpected answer"), { unexpectedAnswer: true });
    }
    finishAttempt();
    unresolvedDate.value = null;
    unknownNotice.value = null;
    emit("sent-change", true);
    sent.value = { ...data.inquiry, phone: normalizedPhone(body.phone) };
    sending.value = false;
    await nextTick();
    if (!mobileMenuOpen()) {
      doneHeading.value?.focus();
    }
  } catch (error) {
    if (error.response?.status === 419 && refreshSessionOn419 && (await refreshSession())) {
      // Nothing was processed; retry once with a fresh session, keeping what the visitor typed.
      await send(false);
      return;
    }
    sending.value = false;
    showError(error, body);
    if (error.response?.status === 422 && error.response?.data?.errors?.preferred_date) {
      // The final POST is authoritative. Refresh the same week, keeping every other field.
      unresolvedDate.value = null;
      legacyRetry.value = false;
      if (form.date === body.preferred_date) {
        form.date = "";
      }
      await nextTick();
      calendar.value?.refresh(body.preferred_date);
    }
    await focusAlert();
  }
}

// An expired session (419) gets a new session and XSRF cookie by loading the page again.
async function refreshSession() {
  try {
    await axios.get(window.location.href, { timeout: REQUEST_TIMEOUT_MS, headers: { Accept: "text/html" } });
    return true;
  } catch {
    return false;
  }
}

function showError(error, body) {
  const response = error.response;
  const data = response?.data ?? {};
  const status = response?.status;

  // Saved earlier with other data: the visitor's next submit is a new request.
  if (status === 409 && data.code === "idempotency_conflict") {
    finishAttempt();
    unresolvedDate.value = null;
  }

  // These come after the server has looked the key up. Other answers (including a format error in the
  // contact fields) say nothing about an earlier request with an unknown outcome.
  if (
    (status === 409 && ["idempotency_conflict", "price_changed"].includes(data.code)) ||
    (status === 422 && ["service_id", "price_id", "preferred_date"].some((field) => data.errors?.[field]))
  ) {
    unknownNotice.value = null;
  }

  if (status === 422 && data.errors) {
    applyFieldErrors(data.errors, body);
    return;
  }
  if (status === 409 && data.code === "price_changed") {
    applyNewPrice(data.price, data.message, body);
    return;
  }
  const clearAnswers = {
    // Idempotency conflict: the request was saved earlier with other data.
    409: data.message,
    // Retrying is safe (same key); reloading would lose what was typed.
    419: "Platnosť stránky vypršala a nepodarilo sa ju obnoviť. Skúste žiadosť odoslať znova – dvakrát sa neuloží. Ak to nepomôže, skontrolujte, či máte povolené cookies.",
    429: "Príliš veľa pokusov za krátky čas. Počkajte minútu a skúste to znova.",
  };
  if (clearAnswers[status]) {
    alert.value = { kind: "error", text: clearAnswers[status] };
    return;
  }

  // Timeout, lost connection or server error: the request may have been saved; the key is kept.
  const cause =
    response || error.unexpectedAnswer ? "Pri odosielaní nastala chyba" : "Spojenie zlyhalo alebo trvalo príliš dlho";
  unknownNotice.value =
    `${cause}, preto nevieme, či žiadosť prišla. Údaje zostali vo formulári – odošlite ju znova. ` +
    "Ak sme ju už prijali, druhýkrát sa neuloží.";
}

function applyFieldErrors(serverErrors, body) {
  const fieldErrors = {};
  let general = null;
  for (const [key, messages] of Object.entries(serverErrors)) {
    const field = serverFields[key];
    const message = Array.isArray(messages) ? messages[0] : String(messages);
    if (field) {
      fieldErrors[field] = message;
    } else {
      general = message;
    }
  }

  // The item that was sent is no longer offered: drop it from that service's choice.
  let note = null;
  if (fieldErrors.price && body.price_id) {
    const remaining = pricesByService[body.service_id] ?? [];
    const withdrawn = remaining.findIndex((item) => item.id === body.price_id);
    if (withdrawn !== -1) {
      remaining.splice(withdrawn, 1);
    }
    if (form.priceId === body.price_id) {
      form.priceId = "";
    }
    priceChange.value = null;
    if (!remaining.length) {
      // Nothing left to pick: the visitor can simply send the request without an item.
      delete fieldErrors.price;
      note = withdrawnNote;
      if (!general && !Object.keys(fieldErrors).length) {
        alert.value = { kind: "withdrawn", text: note };
        return;
      }
    }
  }

  errors.value = fieldErrors;
  if (!Object.keys(fieldErrors).length) {
    // Nothing to correct in the fields (e.g. the last item was withdrawn): a plain message.
    alert.value = { kind: "error", text: general ?? note ?? genericError };
    return;
  }
  // A general problem stays in the summary until the next answer, even when the fields are fixed.
  alert.value = {
    kind: "fields",
    text: "Skontrolujte, prosím, vyznačené polia:",
    note: [general, note].filter(Boolean).join(" ") || null,
  };
}

function applyNewPrice(price, message, body) {
  const item = (pricesByService[body.service_id] ?? []).find((entry) => entry.id === price.id);
  if (!item) {
    alert.value = { kind: "error", text: message };
    return;
  }
  priceChange.value = {
    fromLabel: item.label,
    fromCents: item.priceCents,
    label: price.label,
    from: fromPrice(item.priceFormatted),
    to: fromPrice(price.priceFormatted),
    labelChanged: item.label !== price.label,
  };
  Object.assign(item, {
    label: price.label,
    priceCents: price.priceCents,
    priceFormatted: price.priceFormatted,
    // A promotion may have started, changed or ended: without one the item shows only its regular price.
    promotion: price.promotion ?? null,
  });
  alert.value = { kind: "price", text: message };
}

async function startOver() {
  Object.assign(form, emptyForm);
  sent.value = null;
  unresolvedDate.value = null;
  emit("sent-change", false);
  alert.value = null;
  errors.value = {};
  priceChange.value = null;
  withdrawnNotice.value = null;
  unknownNotice.value = null;
  await nextTick();
  focusField("service");
}

// The confirmation shown to the visitor, as SiteInquiryController sends it.
function isInquirySummary(value) {
  const optionalString = (field) => field === null || typeof field === "string";
  return (
    value !== null &&
    typeof value === "object" &&
    !Array.isArray(value) &&
    typeof value.serviceName === "string" &&
    value.serviceName !== "" &&
    optionalString(value.priceLabel) &&
    optionalString(value.priceFormatted) &&
    (value.preferredDate === null ||
      (typeof value.preferredDate === "string" && /^\d{4}-\d{2}-\d{2}$/.test(value.preferredDate)))
  );
}
</script>
