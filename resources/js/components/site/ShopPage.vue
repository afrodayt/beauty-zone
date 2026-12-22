<template>
  <SiteLayout :catalog="catalog" current="shop">
    <div class="bz-shell bz-page__inner">
      <SiteBreadcrumbs :items="breadcrumbs" />
      <header class="bz-page__head">
        <h1 class="bz-page__title">Kozmetika</h1>
        <p class="bz-page__lead">
          Vyberte si produkt a pošlite nám žiadosť o rezerváciu. Ozveme sa vám a dohodneme osobný odber v salóne.
        </p>
      </header>

      <p v-if="!products.length" class="bz-notice">Momentálne tu nemáme žiadne produkty.</p>

      <ul v-else class="bz-shop">
        <li v-for="product in products" :key="product.id" class="bz-card">
          <div class="bz-card__media bz-shop__media">
            <img v-if="product.photoUrl" :src="product.photoUrl" :alt="product.title" loading="lazy" />
            <span v-else class="bz-shop__no-photo">Bez fotografie</span>
          </div>
          <h2 class="bz-card__title bz-shop__title">{{ product.title }}</h2>
          <p v-if="product.description" class="bz-shop__text">{{ product.description }}</p>
          <div class="bz-shop__foot">
            <p class="bz-shop__price">{{ product.priceFormatted }}</p>
            <p class="bz-shop__status" :class="{ 'is-out': !product.available }">
              {{ product.available ? "Dostupné" : "Nedostupné" }}
            </p>
          </div>
          <button
            v-if="product.available"
            type="button"
            class="bz-btn bz-btn--gold"
            :aria-label="`Rezervovať: ${product.title}`"
            @click="openFor(product)">
            Rezervovať
          </button>
        </li>
      </ul>
    </div>

    <dialog
      ref="dialogEl"
      class="bz-shop-dialog"
      aria-labelledby="bz-shop-dialog-title"
      @cancel="onDialogCancel"
      @close="onDialogClose">
      <div v-if="selected" class="bz-shop-dialog__body">
        <template v-if="sent">
          <h2 id="bz-shop-dialog-title" ref="titleEl" class="bz-inquiry-done__title" tabindex="-1">
            Žiadosť sme prijali, rezervácia ešte nie je potvrdená
          </h2>
          <p class="bz-inquiry-done__text">
            Na číslo
            <span class="bz-nowrap">{{ sent.phone }}</span>
            sa vám ozveme, keď overíme dostupnosť. Produkt je rezervovaný až po našom potvrdení.
          </p>
          <dl class="bz-inquiry-done__summary">
            <div>
              <dt>Produkt</dt>
              <dd>{{ sent.productTitle }}</dd>
            </div>
            <div>
              <dt>Počet kusov</dt>
              <dd>{{ sent.quantity }} × {{ sent.priceFormatted }}</dd>
            </div>
            <div>
              <dt>Spolu</dt>
              <dd>{{ sent.totalFormatted }}</dd>
            </div>
          </dl>
          <button type="button" class="bz-btn bz-btn--gold" @click="closeDialog">Zavrieť</button>
        </template>

        <form v-else class="bz-inquiry" novalidate autocomplete="off" @submit.prevent="submit">
          <div>
            <h2 id="bz-shop-dialog-title" ref="titleEl" class="bz-inquiry-done__title" tabindex="-1">
              Rezervácia: {{ selected.title }}
            </h2>
            <p class="bz-inquiry__note">Cena za kus: {{ selected.priceFormatted }}. Platba a odber v salóne.</p>
          </div>

          <div
            v-if="alert"
            ref="alertEl"
            class="bz-inquiry__alert"
            :class="{ 'is-price': change }"
            role="alert"
            tabindex="-1">
            <p class="bz-inquiry__alert-text">{{ alert }}</p>
            <template v-if="change">
              <p class="bz-inquiry__alert-text">
                Pôvodne {{ change.from }}, teraz
                <strong>{{ `${change.to}.` }}</strong>
              </p>
              <button type="button" class="bz-btn bz-btn--gold bz-inquiry__confirm" @click="confirmChange">
                Potvrdiť zmenu a odoslať
              </button>
            </template>
          </div>

          <!-- Locked while a request is on its way, so the confirmation matches what was sent. -->
          <fieldset class="bz-inquiry__fields" :disabled="sending">
            <div v-for="field in fields" :key="field.id" class="bz-field">
              <label class="bz-field__label" :for="`bz-shop-${field.id}`">
                {{ field.label }}
                <span class="bz-field__req" aria-hidden="true">*</span>
              </label>
              <input
                :id="`bz-shop-${field.id}`"
                v-model="form[field.id]"
                class="bz-input"
                required
                v-bind="field.attrs"
                :aria-invalid="errors[field.id] ? 'true' : null"
                :aria-describedby="describedBy(field)"
                @input="errors[field.id] = null" />
              <p v-if="field.hint" :id="`bz-shop-${field.id}-hint`" class="bz-field__hint">{{ field.hint }}</p>
              <p v-if="errors[field.id]" :id="`bz-shop-${field.id}-error`" class="bz-field__error">
                {{ errors[field.id] }}
              </p>
            </div>
          </fieldset>

          <p class="bz-inquiry__note">
            Odoslaním žiadosti ešte nie je produkt rezervovaný. Rezerváciu vám potvrdí salón.
          </p>

          <div class="bz-inquiry__actions">
            <button
              v-if="selected.available"
              ref="submitButton"
              type="submit"
              class="bz-btn bz-btn--gold bz-btn--lg"
              :class="{ 'is-busy': sending }"
              :aria-disabled="sending ? 'true' : null">
              {{ sending ? "Odosielame…" : "Odoslať žiadosť" }}
            </button>
            <button type="button" class="bz-inquiry__secondary" :disabled="sending" @click="closeDialog">
              Zavrieť
            </button>
          </div>
        </form>
      </div>
    </dialog>
  </SiteLayout>
</template>

<script setup>
import axios from "axios";
import { nextTick, onBeforeUnmount, reactive, ref } from "vue";
import SiteBreadcrumbs from "./SiteBreadcrumbs.vue";
import SiteLayout from "./SiteLayout.vue";

const props = defineProps({
  pageData: { type: Object, required: true },
});

const REQUEST_TIMEOUT_MS = 15000;

const catalog = props.pageData.catalog;
const config = props.pageData.shop;
const breadcrumbs = [{ label: "Úvod", href: "/" }, { label: "Kozmetika" }];

// Local state: the server may report a new price or that a product is no longer available.
const products = reactive(config.products);

const fields = [
  {
    id: "quantity",
    label: "Počet kusov",
    attrs: { type: "number", inputmode: "numeric", min: 1, max: config.quantityMax, step: 1 },
  },
  { id: "name", label: "Meno", attrs: { type: "text", autocomplete: "name", maxlength: 100 } },
  {
    id: "phone",
    label: "Telefón",
    hint: "S predvoľbou krajiny, napr. +421 912 345 678.",
    attrs: { type: "tel", inputmode: "tel", autocomplete: "tel", maxlength: 30 },
  },
];

const form = reactive({ quantity: 1, name: "", phone: "" });
const selected = ref(null);
const sending = ref(false);
const sent = ref(null);
const alert = ref("");
// { from, to } while the visitor has to confirm a changed price or title.
const change = ref(null);
const errors = reactive({});

const dialogEl = ref(null);
const titleEl = ref(null);
const alertEl = ref(null);
const submitButton = ref(null);

function describedBy(field) {
  const ids = [];
  if (field.hint) {
    ids.push(`bz-shop-${field.id}-hint`);
  }
  if (errors[field.id]) {
    ids.push(`bz-shop-${field.id}-error`);
  }
  return ids.length ? ids.join(" ") : null;
}

function clearMessages() {
  alert.value = "";
  change.value = null;
  fields.forEach((field) => {
    errors[field.id] = null;
  });
}

/* ----- Dialog ----- */

async function showDialog() {
  if (!dialogEl.value.open) {
    dialogEl.value.showModal();
    document.documentElement.classList.add("bz-scroll-lock");
  }
  await nextTick();
  titleEl.value?.focus();
}

async function openFor(product) {
  // A request on its way keeps the dialog for its own product.
  if (!sending.value && selected.value !== product) {
    selected.value = product;
    form.quantity = 1;
    clearMessages();
  }
  await nextTick();
  await showDialog();
}

function closeDialog() {
  if (!sending.value) {
    dialogEl.value.close();
  }
}

function onDialogCancel(event) {
  if (sending.value) {
    event.preventDefault();
  }
}

function onDialogClose() {
  document.documentElement.classList.remove("bz-scroll-lock");
  if (sent.value) {
    sent.value = null;
    selected.value = null;
  }
}

onBeforeUnmount(() => document.documentElement.classList.remove("bz-scroll-lock"));

/* ----- Attempt key ----- */

// One idempotency key per product until its request is saved, as in the order form (InquiryPage.vue): after a
// lost answer the request may already be saved, and the same key then returns it instead of a second one.
// Only the key and its time are kept in sessionStorage (to survive a reload), for 30 minutes from the last send.
const ATTEMPT_TTL_MS = 30 * 60 * 1000;
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const attemptKeys = new Map();
const storageName = (productId) => `bz-shop-attempt-${productId}`;

function storedKey(productId) {
  try {
    const [key, savedAt] = (window.sessionStorage.getItem(storageName(productId)) ?? "").split("|");
    const age = Date.now() - Number(savedAt);
    return UUID_PATTERN.test(key) && age >= 0 && age < ATTEMPT_TTL_MS ? key : null;
  } catch {
    return null; // storage blocked: the key lives in memory only
  }
}

function attemptKey(productId) {
  const key = attemptKeys.get(productId) ?? storedKey(productId) ?? newKey();
  attemptKeys.set(productId, key);
  try {
    window.sessionStorage.setItem(storageName(productId), `${key}|${Date.now()}`);
  } catch {
    // storage blocked: the key lives in memory only
  }
  return key;
}

function finishAttempt(productId) {
  attemptKeys.delete(productId);
  try {
    window.sessionStorage.removeItem(storageName(productId));
  } catch {
    // storage blocked: nothing stored
  }
}

// crypto.randomUUID() needs HTTPS; getRandomValues() does not.
function newKey() {
  const bytes = window.crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/* ----- Sending ----- */

async function submit() {
  if (sending.value || !selected.value.available) {
    return;
  }
  if (change.value) {
    // The change is confirmed only with the button next to it, never by a repeated submit.
    alertEl.value?.focus();
    return;
  }
  await send();
}

async function confirmChange() {
  if (!sending.value) {
    await send();
  }
}

// Same normalization as the server, to show the number as it was saved.
function normalizedPhone(phone) {
  const compact = phone.replace(/\([\s\u00a0\u202f]*0[\s\u00a0\u202f]*\)/g, "").replace(/[\s\u00a0\u202f\-()./]+/g, "");
  return compact.startsWith("00") ? `+${compact.slice(2)}` : compact;
}

async function send(refreshSessionOn419 = true) {
  const product = selected.value;
  const phone = form.phone;

  // The fields get disabled below: keep focus on the submit button instead of losing it.
  submitButton.value?.focus({ preventScroll: true });
  sending.value = true;
  clearMessages();

  try {
    const response = await axios.post(
      config.submitUrl,
      {
        idempotency_key: attemptKey(product.id),
        product_id: product.id,
        // What the visitor sees; the server compares it with the current product.
        expected_price_cents: product.priceCents,
        expected_title: product.title,
        quantity: form.quantity,
        name: form.name,
        phone,
      },
      { timeout: REQUEST_TIMEOUT_MS, headers: { Accept: "application/json" } }
    );
    if (response.data?.code !== "received" || !response.data.reservation?.productTitle) {
      // Not the answer of this endpoint (e.g. a proxy page): the result is unknown, the key is kept.
      throw new Error("Unexpected answer");
    }
    finishAttempt(product.id);
    sent.value = { ...response.data.reservation, phone: normalizedPhone(phone) };
    sending.value = false;
    await showDialog();
  } catch (error) {
    if (error.response?.status === 419 && refreshSessionOn419 && (await refreshSession())) {
      // Nothing was processed; retry once with a fresh session, keeping what the visitor typed.
      await send(false);
      return;
    }
    sending.value = false;
    showError(error.response, product);
    await showDialog();
    alertEl.value?.focus();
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

function showError(response, product) {
  const status = response?.status;
  const data = response?.data ?? {};

  if (status === 422 && data.errors) {
    const { product_id: unavailable, ...others } = data.errors;
    const general = [];
    Object.entries(others).forEach(([key, messages]) => {
      if (fields.some((field) => field.id === key)) {
        errors[key] = messages[0];
      } else {
        general.push(messages[0]);
      }
    });
    if (unavailable) {
      // Hidden or sold out meanwhile: the card and the form stop offering it.
      product.available = false;
      general.unshift(unavailable[0]);
    }
    alert.value = general[0] ?? "Skontrolujte, prosím, vyznačené polia.";
    return;
  }
  if (status === 409 && data.code === "product_changed") {
    const label = (item) => `${item.title} – ${item.priceFormatted}`;
    const from = label(product);
    Object.assign(product, data.product);
    change.value = { from, to: label(product) };
    alert.value = data.message;
    return;
  }
  if (status === 409 && data.code === "idempotency_conflict") {
    // Saved earlier with other data: the visitor's next submit is a new request.
    finishAttempt(product.id);
    alert.value = data.message;
    return;
  }
  if (status === 419) {
    alert.value =
      "Platnosť stránky vypršala. Skúste žiadosť odoslať znova – dvakrát sa neuloží. Skontrolujte aj, či máte povolené cookies.";
    return;
  }
  if (status === 429) {
    alert.value = "Príliš veľa pokusov za krátky čas. Počkajte minútu a skúste to znova.";
    return;
  }
  // Timeout, lost connection or server error: the request may have been saved; the key is kept.
  alert.value =
    "Nevieme, či žiadosť prišla. Údaje zostali vo formulári – odošlite ju znova. Ak sme ju už prijali, druhýkrát sa neuloží.";
}
</script>

<style scoped>
.bz-shop {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 260px), 1fr));
  gap: 40px 24px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.bz-shop__media {
  display: flex;
  align-items: center;
  justify-content: center;
  aspect-ratio: 1;
}

.bz-shop__no-photo {
  color: var(--bz-on-dark-muted);
  font-size: 0.9rem;
}

.bz-shop__title {
  font-size: 1.25rem;
  overflow-wrap: anywhere;
}

.bz-shop__text {
  margin: 0 0 14px;
  color: var(--bz-on-dark-muted);
  font-size: 0.95rem;
  line-height: 1.5;
  white-space: pre-line;
  overflow-wrap: anywhere;
}

/* Prices and buttons of one row line up at the bottom of the cards. */
.bz-shop__foot {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: 4px 12px;
  margin: auto 0 14px;
}

.bz-shop__price,
.bz-shop__status {
  margin: 0;
}

.bz-shop__price {
  color: #fff;
  font-size: 1.2rem;
  font-weight: 700;
}

.bz-shop__status {
  color: var(--bz-cta);
  font-size: 0.9rem;
  font-weight: 600;
}

.bz-shop__status.is-out {
  color: var(--bz-on-dark-muted);
}

.bz-shop-dialog {
  width: min(100% - 24px, 560px);
  max-height: calc(100dvh - 24px);
  padding: 0;
  overflow-y: auto;
  border: 1px solid rgba(245, 240, 234, 0.2);
  border-radius: 8px;
  background: var(--bz-dark);
  color: var(--bz-on-dark);
}

.bz-shop-dialog::backdrop {
  background: rgba(0, 0, 0, 0.65);
}

.bz-shop-dialog__body {
  padding: 24px;
  overflow-wrap: anywhere;
}

@media (max-width: 479.98px) {
  .bz-shop-dialog__body {
    padding: 20px 16px;
  }
}
</style>
