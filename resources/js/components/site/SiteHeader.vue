<template>
  <header ref="headerRef" class="bz-header" @keydown="onHeaderKeydown">
    <div class="bz-shell bz-header__bar">
      <a class="bz-brand" href="/" aria-label="Beauty Zone – úvodná stránka">
        <span class="bz-brand__mark" aria-hidden="true">
          <img :src="logoSrc" alt="" width="132" height="96" />
        </span>
        <span class="bz-brand__name">Beauty Zone</span>
      </a>

      <nav class="bz-nav" aria-label="Hlavné menu">
        <ul class="bz-nav__list">
          <li>
            <a
              class="bz-nav__link"
              :class="{ 'is-active': current === 'home' }"
              href="/"
              :aria-current="current === 'home' ? 'page' : null">
              Úvod
            </a>
          </li>
          <li
            ref="dropdownRef"
            class="bz-dropdown"
            @focusout="onDropdownFocusout"
            @pointerenter="onDropdownPointerenter"
            @pointerleave="onDropdownPointerleave">
            <button
              ref="dropdownButtonRef"
              type="button"
              class="bz-nav__link bz-dropdown__toggle"
              :class="{ 'is-active': current === 'services' }"
              :aria-expanded="isServicesOpen ? 'true' : 'false'"
              aria-controls="bz-services-menu"
              @click="onServicesClick">
              Služby
              <span class="bz-chevron" aria-hidden="true"></span>
            </button>
            <div v-show="isServicesOpen" id="bz-services-menu" ref="servicesMenuRef" class="bz-dropdown__menu">
              <ul class="bz-dropdown__list">
                <li
                  v-for="category in serviceMenu"
                  :key="category.id"
                  class="bz-dropdown__group"
                  @pointerenter="onCategoryPointerenter(category.id, $event)">
                  <button
                    type="button"
                    class="bz-dropdown__item bz-dropdown__category"
                    :class="{ 'is-open': openCategory === category.id }"
                    :aria-expanded="openCategory === category.id ? 'true' : 'false'"
                    :aria-controls="`bz-services-${category.id}`"
                    @click="toggleCategory(category.id)">
                    {{ category.label }}
                    <span class="bz-caret-right" aria-hidden="true"></span>
                  </button>
                  <ul
                    v-show="openCategory === category.id"
                    :id="`bz-services-${category.id}`"
                    class="bz-submenu"
                    :aria-label="category.label">
                    <li v-for="item in category.items" :key="item.id">
                      <a
                        class="bz-dropdown__item"
                        :href="item.href"
                        :aria-current="isCurrentPage(item.href) ? 'page' : null"
                        @click="closeServices(false)">
                        {{ item.label }}
                      </a>
                    </li>
                  </ul>
                </li>
              </ul>
              <a
                class="bz-dropdown__item bz-dropdown__all"
                :href="servicesUrl"
                :aria-current="isCurrentPage(servicesUrl) ? 'page' : null"
                @click="closeServices(false)">
                Všetky služby
              </a>
            </div>
          </li>
          <li v-for="item in navLinks" :key="item.id">
            <a
              class="bz-nav__link"
              :class="{ 'is-active': current === item.id }"
              :href="item.href"
              :aria-current="current === item.id ? 'page' : null">
              {{ item.label }}
            </a>
          </li>
        </ul>
      </nav>

      <a
        class="bz-btn bz-btn--gold bz-header__cta"
        :href="ctaLink"
        :aria-current="current === 'inquiry' ? 'page' : null"
        @click="closeMobile(false)">
        Objednať sa
      </a>

      <button
        ref="burgerRef"
        type="button"
        class="bz-burger"
        :aria-expanded="isMobileOpen ? 'true' : 'false'"
        aria-controls="bz-mobile-menu"
        :aria-label="isMobileOpen ? 'Zavrieť menu' : 'Otvoriť menu'"
        @click="toggleMobile">
        <span class="bz-burger__line" aria-hidden="true"></span>
        <span class="bz-burger__line" aria-hidden="true"></span>
        <span class="bz-burger__line" aria-hidden="true"></span>
      </button>
    </div>

    <nav v-show="isMobileOpen" id="bz-mobile-menu" ref="mobileMenuRef" class="bz-mobile" aria-label="Mobilné menu">
      <ul class="bz-mobile__list">
        <li>
          <a
            class="bz-mobile__link"
            :class="{ 'is-active': current === 'home' }"
            href="/"
            :aria-current="current === 'home' ? 'page' : null"
            @click="closeMobile(false)">
            Úvod
          </a>
        </li>
        <li>
          <button
            type="button"
            class="bz-mobile__link bz-mobile__toggle"
            :class="{ 'is-active': current === 'services' }"
            :aria-expanded="isMobileServicesOpen ? 'true' : 'false'"
            aria-controls="bz-mobile-services"
            @click="isMobileServicesOpen = !isMobileServicesOpen">
            Služby
            <span class="bz-chevron" aria-hidden="true"></span>
          </button>
          <div v-show="isMobileServicesOpen" id="bz-mobile-services" class="bz-mobile__services">
            <ul class="bz-mobile__sublist">
              <li v-for="category in serviceMenu" :key="category.id">
                <button
                  type="button"
                  class="bz-mobile__subtoggle"
                  :aria-expanded="openMobileCategories.includes(category.id) ? 'true' : 'false'"
                  :aria-controls="`bz-mobile-services-${category.id}`"
                  @click="toggleMobileCategory(category.id)">
                  {{ category.label }}
                  <span class="bz-chevron" aria-hidden="true"></span>
                </button>
                <ul
                  v-show="openMobileCategories.includes(category.id)"
                  :id="`bz-mobile-services-${category.id}`"
                  class="bz-mobile__items">
                  <li v-for="item in category.items" :key="item.id">
                    <a
                      class="bz-mobile__sublink"
                      :href="item.href"
                      :aria-current="isCurrentPage(item.href) ? 'page' : null"
                      @click="closeMobile(false)">
                      {{ item.label }}
                    </a>
                  </li>
                </ul>
              </li>
            </ul>
            <a
              class="bz-mobile__sublink bz-mobile__all"
              :href="servicesUrl"
              :aria-current="isCurrentPage(servicesUrl) ? 'page' : null"
              @click="closeMobile(false)">
              Všetky služby
            </a>
          </div>
        </li>
        <li v-for="item in navLinks" :key="item.id">
          <a
            class="bz-mobile__link"
            :class="{ 'is-active': current === item.id }"
            :href="item.href"
            :aria-current="current === item.id ? 'page' : null"
            @click="closeMobile(false)">
            {{ item.label }}
          </a>
        </li>
      </ul>
      <a
        class="bz-btn bz-btn--gold bz-mobile__cta"
        :href="ctaLink"
        :aria-current="current === 'inquiry' ? 'page' : null"
        @click="closeMobile(false)">
        Objednať sa
      </a>
    </nav>
  </header>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue";

const props = defineProps({
  // [{ id, label, items: [{ id, label, href }] }] – categories from the server catalog
  serviceMenu: { type: Array, required: true },
  navLinks: { type: Array, required: true },
  ctaHref: { type: String, required: true },
  servicesUrl: { type: String, required: true },
  // "home" | "services" | "pricing" | "inquiry"
  current: { type: String, default: "" },
});

const logoSrc = "/images/beautyzone/logo-feather.png";

// On the order form the CTA points to the form itself instead of reloading it (and losing what was typed).
const ctaLink = computed(() => (props.current === "inquiry" ? "#obsah" : props.ctaHref));

// Hover intent: delay before the panel closes and before another category replaces the open one.
const HOVER_CLOSE_DELAY = 250;
const HOVER_SWITCH_DELAY = 150;

const headerRef = ref(null);
const dropdownRef = ref(null);
const dropdownButtonRef = ref(null);
const servicesMenuRef = ref(null);
const burgerRef = ref(null);
const mobileMenuRef = ref(null);

const isServicesOpen = ref(false);
const openCategory = ref(null);
const isMobileOpen = ref(false);
const isMobileServicesOpen = ref(false);
const openMobileCategories = ref([]);

// Opened by mouse hover only: closes again when the pointer leaves. A click pins it open.
let openedByHover = false;
// The open category was opened by hover: a click on it keeps it open instead of closing it.
let categoryOpenedByHover = false;
let closeTimer = null;
let switchTimer = null;

const desktopQuery = window.matchMedia("(min-width: 992px)");

function isCurrentPage(href) {
  return href === window.location.pathname;
}

// Keyboard focus wins over the mouse: hover must not hide the item that has keyboard focus.
function hasKeyboardFocusIn(element) {
  const active = document.activeElement;
  return !!element && !!active && element.contains(active) && active.matches(":focus-visible");
}

// Switching category by hover would hide the open submenu: blocked only if keyboard focus is in it.
function isOpenSubmenuKeyboardFocused() {
  return (
    openCategory.value !== null && hasKeyboardFocusIn(document.getElementById(`bz-services-${openCategory.value}`))
  );
}

function clearHoverTimers() {
  clearTimeout(closeTimer);
  clearTimeout(switchTimer);
  closeTimer = null;
  switchTimer = null;
}

function openServices(byHover) {
  clearHoverTimers();
  openedByHover = byHover;
  openCategory.value = null;
  isServicesOpen.value = true;
}

function closeServices(returnFocus) {
  clearHoverTimers();
  isServicesOpen.value = false;
  openCategory.value = null;
  openedByHover = false;
  if (returnFocus) {
    dropdownButtonRef.value?.focus({ preventScroll: true });
  }
}

function onServicesClick() {
  if (!isServicesOpen.value) {
    openServices(false);
  } else if (openedByHover) {
    openedByHover = false;
  } else {
    closeServices(false);
  }
}

function toggleCategory(id) {
  clearTimeout(switchTimer);
  openedByHover = false;
  if (openCategory.value === id && categoryOpenedByHover) {
    categoryOpenedByHover = false;
    return;
  }
  categoryOpenedByHover = false;
  openCategory.value = openCategory.value === id ? null : id;
}

function onDropdownPointerenter(event) {
  if (event.pointerType !== "mouse") {
    return;
  }
  clearTimeout(closeTimer);
  if (!isServicesOpen.value) {
    openServices(true);
  }
}

function onDropdownPointerleave(event) {
  if (event.pointerType !== "mouse") {
    return;
  }
  // A category crossed on the way out must not open after the pointer has left.
  clearTimeout(switchTimer);
  if (!openedByHover) {
    return;
  }
  closeTimer = setTimeout(() => {
    if (!openedByHover) {
      return;
    }
    if (hasKeyboardFocusIn(servicesMenuRef.value)) {
      openedByHover = false;
      return;
    }
    closeServices(false);
  }, HOVER_CLOSE_DELAY);
}

function onCategoryPointerenter(id, event) {
  if (event.pointerType !== "mouse" || isOpenSubmenuKeyboardFocused()) {
    return;
  }
  clearTimeout(switchTimer);
  if (openCategory.value === null) {
    openCategory.value = id;
    categoryOpenedByHover = true;
  } else if (openCategory.value !== id) {
    switchTimer = setTimeout(() => {
      if (isOpenSubmenuKeyboardFocused()) {
        return;
      }
      openCategory.value = id;
      categoryOpenedByHover = true;
    }, HOVER_SWITCH_DELAY);
  }
}

function onDropdownFocusout(event) {
  if (!dropdownRef.value?.contains(event.relatedTarget)) {
    closeServices(false);
  }
}

function toggleMobile() {
  isMobileOpen.value = !isMobileOpen.value;
}

function closeMobile(returnFocus) {
  isMobileOpen.value = false;
  if (returnFocus) {
    burgerRef.value?.focus({ preventScroll: true });
  }
}

function toggleMobileCategory(id) {
  const open = openMobileCategories.value;
  openMobileCategories.value = open.includes(id) ? open.filter((item) => item !== id) : [...open, id];
}

watch(isMobileServicesOpen, (open) => {
  if (!open) {
    openMobileCategories.value = [];
  }
});

watch(isMobileOpen, async (open) => {
  document.documentElement.classList.toggle("bz-scroll-lock", open);
  if (!open) {
    isMobileServicesOpen.value = false;
    return;
  }
  await nextTick();
  const panel = mobileMenuRef.value;
  if (panel) {
    panel.scrollTop = 0;
    panel.querySelector("a, button")?.focus({ preventScroll: true });
  }
});

function getFocusable() {
  const selector = 'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])';
  return Array.from(headerRef.value?.querySelectorAll(selector) ?? []).filter((el) => el.offsetParent !== null);
}

function onHeaderKeydown(event) {
  if (event.key !== "Tab" || !isMobileOpen.value) {
    return;
  }
  const focusable = getFocusable();
  if (!focusable.length) {
    return;
  }
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault();
    first.focus();
  }
}

function onDocumentKeydown(event) {
  if (event.key !== "Escape") {
    return;
  }
  if (isServicesOpen.value) {
    const dropdown = dropdownRef.value;
    const focusInside = dropdown?.contains(document.activeElement);
    if (openCategory.value !== null && focusInside) {
      // Escape steps back one level: close the open category, focus its button.
      const button = dropdown.querySelector(`[aria-controls="bz-services-${openCategory.value}"]`);
      clearTimeout(switchTimer);
      openCategory.value = null;
      button?.focus({ preventScroll: true });
    } else {
      // Return focus to the toggle only if it was inside the menu (not for a hover-opened menu).
      closeServices(focusInside);
    }
  } else if (isMobileOpen.value) {
    closeMobile(true);
  }
}

function onDocumentPointerdown(event) {
  if (isServicesOpen.value && !dropdownRef.value?.contains(event.target)) {
    closeServices(false);
  }
}

function onBreakpointChange(event) {
  if (event.matches) {
    isMobileOpen.value = false;
  } else {
    closeServices(false);
  }
}

onMounted(() => {
  document.addEventListener("keydown", onDocumentKeydown);
  document.addEventListener("pointerdown", onDocumentPointerdown);
  desktopQuery.addEventListener("change", onBreakpointChange);
});

onBeforeUnmount(() => {
  clearHoverTimers();
  document.removeEventListener("keydown", onDocumentKeydown);
  document.removeEventListener("pointerdown", onDocumentPointerdown);
  desktopQuery.removeEventListener("change", onBreakpointChange);
  document.documentElement.classList.remove("bz-scroll-lock");
});
</script>
