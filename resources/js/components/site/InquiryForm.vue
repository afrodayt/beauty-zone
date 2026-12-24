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
      v-if="shownAlert"
      id="bz-inquiry-alert"
      ref="alertEl"
      class="bz-inquiry__alert"
      :class="{ 'is-price': shownAlert.kind === 'price' }"
      role="alert"
      tabindex="-1">
      <p class="bz-inquiry__alert-text">{{ shownAlert.text }}</p>
      <template v-if="shownAlert.kind === 'price' && priceChange">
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
      <ul v-if="shownAlert.links.length" class="bz-inquiry__alert-list">
        <li v-for="link in shownAlert.links" :key="link.field">
          <a :href="`#${fieldId(link.field)}`" @click.prevent="focusField(link.field)">{{ link.text }}</a>
        </li>
      </ul>
      <p v-if="shownAlert.note" class="bz-inquiry__alert-text">{{ shownAlert.note }}</p>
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
            <option v-for="service in catalog.services" :key="service.id" :value="service.id">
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
              {{ item.label }} – {{ fromPrice(item.priceFormatted) }}
            </option>
          </select>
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
import axios from "axios";
import { computed, nextTick, reactive, ref } from "vue";
import ClusteredDateCalendar from "./ClusteredDateCalendar.vue";

import { fromPrice } from "./pageData.js";

const props = defineProps({
  pageData: { type: Object, required: true },
});

const emit = defineEmits(["sent-change"]);

const REQUEST_TIMEOUT_MS = 15000;
const genericError = "Žiadosť sa nepodarilo odoslať. Údaje zostali vo formulári, skúste to o chvíľu znova.";

const catalog = props.pageData.catalog;
const config = props.pageData.inquiry;

// Cenník items per service (amounts from the server). The server may later report a new amount
// or a withdrawn item, so this is local state.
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

// One idempotency key per request until it is saved. The server reserves a key only by saving it, so
// the key is reused after every failure: after a lost answer the request may already be saved, and a
// later 422/419/429 does not tell either way. The next submit then gets the saved request (200) or,
// for changed data, 409 idempotency_conflict, never a duplicate. A new key only after 200/201 or
// that conflict. The key (only the key and its time, no form data) is also kept in sessionStorage,
// so that it survives a reload of this tab while the request is unresolved. After ATTEMPT_TTL_MS it
// is no longer reused: a form opened much later is treated as a new request.
const ATTEMPT_STORAGE = "bz-inquiry-attempt";
const ATTEMPT_TTL_MS = 30 * 60 * 1000;
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

function storedKey() {
  try {
    const [key, savedAt] = (window.sessionStorage.getItem(ATTEMPT_STORAGE) ?? "").split("|");
    const age = Date.now() - Number(savedAt);
    return UUID_PATTERN.test(key) && age >= 0 && age < ATTEMPT_TTL_MS ? key : null;
  } catch {
    return null; // storage blocked: the key lives in memory only
  }
}

function storeKey(key) {
  try {
    window.sessionStorage.setItem(ATTEMPT_STORAGE, `${key}|${Date.now()}`);
  } catch {
    // storage blocked: the key lives in memory only
  }
}

// Removes the stored key only if it is this form's: an older copy of the page (e.g. restored from
// the back/forward cache) must not drop the key of a newer unresolved request.
function forgetKey(key) {
  try {
    if (window.sessionStorage.getItem(ATTEMPT_STORAGE)?.split("|")[0] === key) {
      window.sessionStorage.removeItem(ATTEMPT_STORAGE);
    }
  } catch {
    // storage blocked: nothing stored
  }
}

let attemptKey = storedKey();
// A reload remembers only the idempotency key, not client/contact data. If a day became unavailable
// the visitor can explicitly re-enter the original date to replay the same key.
const legacyRetry = ref(!!attemptKey);

// The stored time is renewed on every send, so the 30 minutes count from the last send (a reload right
// after a lost answer must find the key). A newer attempt's key stored by another copy of the page is not
// overwritten by an older one.
function currentAttemptKey() {
  if (!attemptKey) {
    attemptKey = newKey();
    storeKey(attemptKey);
  } else {
    const stored = storedKey();
    if (!stored || stored === attemptKey) {
      storeKey(attemptKey);
    }
  }
  return attemptKey;
}

function finishAttempt() {
  forgetKey(attemptKey);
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
  const key = currentAttemptKey();
  unresolvedDate.value = { serviceId: body.service_id, date: body.preferred_date || "" };

  // The fields get disabled and the message (with its confirm button) goes away below: keep focus
  // on the submit button instead of losing it.
  if (document.activeElement?.closest(".bz-inquiry__fields, .bz-inquiry__alert")) {
    submitButton.value?.focus({ preventScroll: true });
  }
  sending.value = true;
  alert.value = null;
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
  alert.value = {
    kind: "error",
    text:
      `${cause}, preto nevieme, či žiadosť prišla. Údaje zostali vo formulári – odošlite ju znova. ` +
      "Ak sme ju už prijali, druhýkrát sa neuloží.",
  };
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
    const remaining = (pricesByService[body.service_id] ?? []).filter((item) => item.id !== body.price_id);
    pricesByService[body.service_id] = remaining;
    if (form.priceId === body.price_id) {
      form.priceId = "";
    }
    priceChange.value = null;
    if (!remaining.length) {
      // Nothing left to pick: the visitor can simply send the request without an item.
      delete fieldErrors.price;
      note = "Vybraná položka cenníka už nie je dostupná. Žiadosť môžete odoslať bez nej.";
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
    label: price.label,
    from: fromPrice(item.priceFormatted),
    to: fromPrice(price.priceFormatted),
    labelChanged: item.label !== price.label,
  };
  Object.assign(item, { label: price.label, priceCents: price.priceCents, priceFormatted: price.priceFormatted });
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

// "2026-12-24" -> "24. 12. 2026" (Slovak format).
function formatDate(value) {
  const [year, month, day] = value.split("-").map(Number);
  return `${day}. ${month}. ${year}`;
}
</script>
