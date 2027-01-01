<template>
  <SiteLayout :catalog="pageData.catalog" :current="sent ? '' : 'inquiry'" :inquiry-modal="false">
    <div class="bz-shell bz-page__inner">
      <SiteBreadcrumbs :items="breadcrumbs" />
      <header class="bz-page__head">
        <h1 class="bz-page__title">Objednať sa</h1>
        <p class="bz-page__lead">Nechajte nám kontakt a ozveme sa vám. Termín ošetrenia spolu dohodneme telefonicky.</p>
      </header>
      <InquiryForm :page-data="pageData" @sent-change="sent = $event" />
    </div>
  </SiteLayout>
</template>

<script setup>
import { ref } from "vue";
import InquiryForm from "./InquiryForm.vue";
import SiteBreadcrumbs from "./SiteBreadcrumbs.vue";
import SiteLayout from "./SiteLayout.vue";

defineProps({ pageData: { type: Object, required: true } });
const sent = ref(false);
const breadcrumbs = [{ label: "Úvod", href: "/" }, { label: "Objednať sa" }];
</script>
