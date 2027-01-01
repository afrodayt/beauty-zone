<template>
  <div class="admin-main position-relative">
    <header class="sticky-top">
      <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm">
        <div class="container-fluid">
          <RouterLink class="navbar-brand d-flex align-items-center gap-2" to="/clients" @click="closeMenu">
            <img :src="logoSrc" alt="Логотип" class="brand-logo" />
            <strong>Beauté Zone</strong>
          </RouterLink>
          <button
            ref="togglerRef"
            class="navbar-toggler"
            type="button"
            data-bs-toggle="collapse"
            data-bs-target="#adminNavbar"
            aria-controls="adminNavbar"
            aria-expanded="false"
            aria-label="Переключить навигацию">
            <span class="navbar-toggler-icon" />
          </button>
          <div id="adminNavbar" ref="menuRef" class="collapse navbar-collapse">
            <div class="navbar-nav flex-wrap me-auto">
              <RouterLink
                v-for="item in navItems"
                :key="item.to"
                class="nav-link admin-nav-link me-1"
                :to="item.to"
                active-class="active"
                @click="closeMenu">
                <i class="bi me-1" :class="item.icon" />
                {{ item.label }}
              </RouterLink>
            </div>
            <div class="admin-user d-flex align-items-center gap-3 mt-3 mt-lg-0">
              <span class="admin-user-name text-white-50 small">{{ userDisplayName }}</span>
              <button type="button" class="admin-logout btn btn-danger btn-sm" @click="logout">
                <i class="bi bi-box-arrow-right me-1" />
                Выйти
              </button>
            </div>
          </div>
        </div>
      </nav>
    </header>

    <main class="container-fluid py-3">
      <div class="mb-3">
        <BreadcrumbsBar />
      </div>
      <RouterView />
    </main>
    <FlashNotifications />
  </div>
</template>

<script setup>
import { Collapse } from "bootstrap";
import { computed, onMounted, ref, watch } from "vue";
import { useRoute } from "vue-router";
import BreadcrumbsBar from "../components/BreadcrumbsBar.vue";
import FlashNotifications from "../components/FlashNotifications.vue";
import { closeMobileMenu, guardClosingMenu } from "../utils/mobileMenu";

const logoSrc = "/assets/img/logo.png";

const isAdmin = (window.__ADMIN_USER__ || {}).role === "ADMIN";

// Convenience only: access to inquiries, site prices and promotions is enforced by the server.
const navItems = [
  { to: "/today", label: "Сегодня", icon: "bi-sun" },
  ...(isAdmin
    ? [
        { to: "/inquiries", label: "Заявки", icon: "bi-inbox" },
        { to: "/prices", label: "Услуги и цены", icon: "bi-tags" },
        { to: "/promotions", label: "Акции", icon: "bi-percent" },
        { to: "/services", label: "Справочник услуг", icon: "bi-list-task" },
        { to: "/users", label: "Пользователи", icon: "bi-people-fill" },

        { to: "/packages", label: "Пакеты", icon: "bi-box-seam" },
        { to: "/products", label: "Товары", icon: "bi-bag" },
        { to: "/reservations", label: "Резервы", icon: "bi-bag-check" },
      ]
    : []),
  { to: "/clients", label: "Клиенты", icon: "bi-people" },
  { to: "/calendar", label: "Календарь", icon: "bi-calendar3" },
  { to: "/visits/new", label: "Визит", icon: "bi-journal-plus" },
  { to: "/devices", label: "Оборудование", icon: "bi-cpu" },
  ...(isAdmin ? [{ to: "/stats", label: "Отчеты", icon: "bi-bar-chart" }] : []),
  { to: "/finance", label: isAdmin ? "Финансы" : "Приём оплаты", icon: "bi-cash-stack" },
];

const userDisplayName = computed(() => {
  const user = window.__ADMIN_USER__ || {};
  const name = user.name || "Пользователь";

  return user.email ? `${name} | ${user.email}` : name;
});

const route = useRoute();
const menuRef = ref(null);
const togglerRef = ref(null);
const desktop = window.matchMedia("(min-width: 992px)"); // navbar-expand-lg

function closeMenu() {
  closeMobileMenu(menuRef.value, togglerRef.value, Collapse.getInstance(menuRef.value), desktop);
}

// Every way of closing, also the menu button itself.
onMounted(() => menuRef.value.addEventListener("hide.bs.collapse", () => guardClosingMenu(menuRef.value, desktop)));

// Links close the menu on click (also for the current page); this covers "back" (also query only) and redirects.
watch(() => route.fullPath, closeMenu);

async function logout() {
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content");

  try {
    await fetch("/admin/logout", {
      method: "POST",
      headers: {
        "X-CSRF-TOKEN": csrfToken || "",
        "X-Requested-With": "XMLHttpRequest",
        Accept: "application/json",
      },
    });
  } finally {
    window.location.href = "/admin/login";
  }
}
</script>

<style scoped>
.brand-logo {
  width: 28px;
  height: 28px;
  object-fit: contain;
}

/* A menu left open before switching to desktop must not blink when it is closed there. */
@media (min-width: 992px) {
  .navbar-collapse.collapsing {
    height: auto !important;
    overflow: visible;
    transition: none;
  }
}

/* The header is sticky, so a menu taller than the screen has to scroll on its own. */
@media (max-width: 991.98px) {
  .navbar-collapse {
    max-height: calc(100vh - 3.5rem); /* 3.5rem: the header row above the menu */
    max-height: calc(100dvh - 3.5rem);
  }

  .navbar-collapse.show {
    overflow-y: auto;
    overscroll-behavior: contain;
  }

  /* Room for focus rings inside the scrolling box. */
  .navbar-collapse > * {
    padding-inline: 0.25rem;
  }

  .admin-user {
    padding-bottom: 0.25rem;
  }

  .admin-user-name {
    min-width: 0;
    overflow-wrap: anywhere;
  }

  .admin-logout {
    flex-shrink: 0;
  }
}

.admin-nav-link {
  padding: 4px 14px !important;
  border-radius: 20px;
  color: rgba(255, 255, 255, 0.75);
  white-space: nowrap;
}

.admin-nav-link:hover {
  color: #fff;
  background: rgba(255, 255, 255, 0.08);
}

.admin-nav-link.active {
  color: #fff;
  background: rgba(255, 255, 255, 0.16);
}
</style>
