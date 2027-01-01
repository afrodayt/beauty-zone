<template>
  <dialog
    ref="dialog"
    class="bz-modal"
    aria-labelledby="bz-modal-title"
    @keydown.esc.prevent="close"
    @cancel.prevent="close"
    @close="onClose">
    <div class="bz-modal__head">
      <h2 id="bz-modal-title" class="bz-modal__title">Objednať sa</h2>
      <button
        ref="closeButton"
        type="button"
        class="bz-modal__close"
        aria-label="Zavrieť"
        :aria-disabled="inquiryForm?.sending ? 'true' : null"
        @click="close">
        <span aria-hidden="true">×</span>
      </button>
    </div>
    <div class="bz-modal__body">
      <p v-if="state === 'loading'" role="status">Načítavame formulár…</p>
      <div v-else-if="state === 'failed'" role="alert">
        <p>Formulár sa nepodarilo načítať.</p>
        <p>
          <button type="button" class="bz-inquiry__secondary" @click="retry">Skúsiť znova</button>
        </p>
        <p>
          <!-- With something already typed the page opens in a new tab ("opener" keeps the attempt key). -->
          <a class="bz-arrow-link" :href="href" :target="formData ? '_blank' : null" :rel="formData ? 'opener' : null">
            Otvoriť formulár na samostatnej stránke
          </a>
        </p>
        <p>
          Kontakt:
          <a class="bz-arrow-link" :href="contact.phoneHref">{{ contact.phone }}</a>
        </p>
      </div>
      <!-- Stays mounted once loaded: closing the window keeps everything typed. -->
      <div v-if="formData" v-show="state === 'ready'">
        <InquiryForm ref="inquiryForm" :page-data="formData" />
      </div>
    </div>
  </dialog>
</template>

<script setup>
import axios from "axios";
import { nextTick, onBeforeUnmount, onMounted, ref, shallowRef } from "vue";
import InquiryForm from "./InquiryForm.vue";
import { contact, ctaHref, isPlainClick } from "./pageData.js";

const dialog = ref(null);
const closeButton = ref(null);
const inquiryForm = ref(null);
const formData = shallowRef(null);
const state = ref("loading");
const href = ref(ctaHref);
let trigger = null;
let requestNumber = 0;
let pending = null;

// An answer for a closed window or an older click must not touch the form.
function cancelLoad() {
  requestNumber++;
  pending?.abort();
}

async function load() {
  cancelLoad();
  const current = requestNumber;
  pending = new AbortController();
  const url = new URL(href.value, window.location.href);
  state.value = "loading";
  try {
    const { data } = await axios.get(`${ctaHref}/formular${url.search}`, {
      timeout: 15000,
      headers: { Accept: "application/json" },
      signal: pending.signal,
    });
    if (current !== requestNumber || !dialog.value.open) {
      return;
    }
    if (!data?.inquiry || !Array.isArray(data.catalog?.services) || !Array.isArray(data.prices)) {
      throw new Error("Unexpected answer");
    }
    const mounted = !!formData.value;
    formData.value ??= data;
    // A form that already holds typed values takes over the current catalog, prices and the choice of the link.
    const withdrawn = mounted && inquiryForm.value.updatePrices(data.prices, data.catalog.services);
    state.value = "ready";
    await nextTick();
    if (current === requestNumber) {
      // A new form already holds a valid choice: only a missing price item of a valid service needs its notice.
      const missingPrice = data.inquiry.serviceId && url.searchParams.has("polozka") && !data.inquiry.priceId;
      if (url.searchParams.has("sluzba") && (mounted || missingPrice)) {
        await inquiryForm.value.choose(
          data.inquiry.serviceId ?? "",
          url.searchParams.has("polozka") ? data.inquiry.priceId : undefined
        );
      } else if (withdrawn) {
        await inquiryForm.value.focusAlert();
      }
    }
  } catch {
    if (current === requestNumber) {
      state.value = "failed";
    }
  }
}

// The retry button disappears with the failure message: keep the focus in the window, also if loading fails again.
function retry() {
  closeButton.value.focus();
  load();
}

// Every plain click on a link to the order page opens the window instead. The link itself stays as it is
// for a new tab, search engines and a browser without <dialog>; the order page keeps its own form.
function onDocumentClick(event) {
  const link = event.target.closest?.("a[href]");
  if (!link || !isPlainClick(event) || link.target || link.hasAttribute("download")) {
    return;
  }
  const url = new URL(link.href, window.location.href);
  if (
    url.origin !== window.location.origin ||
    url.pathname !== ctaHref ||
    dialog.value.contains(link) ||
    typeof dialog.value.showModal !== "function"
  ) {
    return;
  }
  event.preventDefault();
  trigger = link;
  href.value = url.pathname + url.search;
  dialog.value.showModal();
  load();
}

// The window stays while a request is on its way, so the visitor sees its answer.
function close() {
  if (!inquiryForm.value?.sending) {
    dialog.value.close();
  }
}

function onClose() {
  // A browser may close a dialog despite the cancelled Escape (e.g. when it is pressed twice).
  if (inquiryForm.value?.sending) {
    dialog.value.showModal();
    return;
  }
  // The event is queued: the window may already be open again, with its own request.
  if (dialog.value.open) {
    return;
  }
  cancelLoad();
  // A link in the mobile menu is hidden by now: the menu button takes the focus instead.
  const target = trigger?.getClientRects().length ? trigger : document.querySelector(".bz-burger");
  target?.focus({ preventScroll: true });
}

onMounted(() => document.addEventListener("click", onDocumentClick));
onBeforeUnmount(() => document.removeEventListener("click", onDocumentClick));
</script>
