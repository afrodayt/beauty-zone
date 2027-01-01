import { createRouter as createVueRouter, createWebHashHistory } from "vue-router";
import AdminLayout from "./layouts/AdminLayout.vue";
import ClientsList from "./pages/ClientsList.vue";
import ClientShow from "./pages/ClientShow.vue";
import VisitForm from "./pages/VisitForm.vue";
import CalendarView from "./pages/CalendarView.vue";
import Packages from "./pages/Packages.vue";
import Devices from "./pages/Devices.vue";
import Stats from "./pages/Stats.vue";
import Finance from "./pages/Finance.vue";
import Today from "./pages/Today.vue";
import Users from "./pages/Users.vue";
import SiteInquiries from "./pages/SiteInquiries.vue";
import OperationalServices from "./pages/OperationalServices.vue";
import SitePrices from "./pages/SitePrices.vue";
import SitePromotions from "./pages/SitePromotions.vue";
import SiteSeoTexts from "./pages/SiteSeoTexts.vue";
import SiteServiceContents from "./pages/SiteServiceContents.vue";
import SiteServices from "./pages/SiteServices.vue";
import ShopProducts from "./pages/ShopProducts.vue";
import ShopReservations from "./pages/ShopReservations.vue";

export function createRouter() {
  return createVueRouter({
    history: createWebHashHistory(),
    routes: [
      {
        path: "/",
        component: AdminLayout,
        children: [
          { path: "", redirect: "/clients" },
          { path: "/today", name: "today", component: Today, meta: { breadcrumb: "Сегодня" } },
          { path: "/clients", name: "clients", component: ClientsList, meta: { breadcrumb: "Клиенты" } },
          { path: "/clients/:id", name: "client-show", component: ClientShow, meta: { breadcrumb: "Клиент" } },
          { path: "/visits/new", name: "visit-create", component: VisitForm, meta: { breadcrumb: "Новый визит" } },
          {
            path: "/visits/:id/edit",
            name: "visit-edit",
            component: VisitForm,
            meta: { breadcrumb: "Редактирование визита" },
          },
          { path: "/calendar", name: "calendar", component: CalendarView, meta: { breadcrumb: "Календарь" } },
          { path: "/packages", name: "packages", component: Packages, meta: { breadcrumb: "Пакеты" } },
          { path: "/devices", name: "devices", component: Devices, meta: { breadcrumb: "Оборудование" } },
          {
            path: "/users",
            name: "users",
            component: Users,
            meta: { breadcrumb: "Пользователи" },
            // Convenience only; the server enforces the authorization on every account API request.
            beforeEnter: () => (window.__ADMIN_USER__?.role === "ADMIN" ? true : { name: "clients" }),
          },
          { path: "/inquiries", name: "inquiries", component: SiteInquiries, meta: { breadcrumb: "Заявки" } },
          {
            path: "/prices",
            component: SiteServices,
            meta: { breadcrumb: "Услуги и цены" },
            children: [
              { path: "", name: "site-prices", component: SitePrices },
              { path: "descriptions", name: "site-service-contents", component: SiteServiceContents },
              { path: "seo", name: "site-seo-texts", component: SiteSeoTexts },
            ],
          },
          {
            path: "/promotions",
            name: "site-promotions",
            component: SitePromotions,
            meta: { breadcrumb: "Акции" },
            beforeEnter: () => (window.__ADMIN_USER__?.role === "ADMIN" ? true : { name: "clients" }),
          },
          {
            path: "/services",
            name: "operational-services",
            component: OperationalServices,
            meta: { breadcrumb: "Справочник услуг" },
          },
          {
            path: "/products",
            name: "shop-products",
            component: ShopProducts,
            meta: { breadcrumb: "Товары" },
            beforeEnter: () => (window.__ADMIN_USER__?.role === "ADMIN" ? true : { name: "clients" }),
          },
          {
            path: "/reservations",
            name: "shop-reservations",
            component: ShopReservations,
            meta: { breadcrumb: "Резервы" },
            beforeEnter: () => (window.__ADMIN_USER__?.role === "ADMIN" ? true : { name: "clients" }),
          },
          {
            path: "/stats",
            name: "stats",
            component: Stats,
            meta: { breadcrumb: "Отчеты" },
            beforeEnter: () => (window.__ADMIN_USER__?.role === "ADMIN" ? true : { name: "clients" }),
          },
          {
            path: "/finance",
            name: "finance",
            component: Finance,
            meta: { breadcrumb: window.__ADMIN_USER__?.role === "ADMIN" ? "Финансы" : "Приём оплаты" },
          },
        ],
      },
      {
        path: "/:pathMatch(.*)*",
        redirect: "/clients",
      },
    ],
  });
}
