import "./bootstrap";
import { createApp, h } from "vue";

import InquiryPage from "./components/site/InquiryPage.vue";
import PricingPage from "./components/site/PricingPage.vue";
import ServiceCatalogPage from "./components/site/ServiceCatalogPage.vue";
import ServiceDetailPage from "./components/site/ServiceDetailPage.vue";
import ShopPage from "./components/site/ShopPage.vue";
import { readPageData } from "./components/site/pageData.js";

// Public pages besides the homepage (which stays on app.js). Laravel tells which one via page data.
const pages = {
  services: ServiceCatalogPage,
  service: ServiceDetailPage,
  pricing: PricingPage,
  inquiry: InquiryPage,
  shop: ShopPage,
};

const pageData = readPageData();
const page = pages[pageData.page];

if (page) {
  createApp({ render: () => h(page, { pageData }) }).mount("#app");
}
