<template>
  <div>
    <nav class="nav nav-tabs mb-3" aria-label="Услуги и цены">
      <RouterLink class="nav-link" exact-active-class="active" :to="{ name: 'site-prices' }">Цены</RouterLink>
      <RouterLink class="nav-link" exact-active-class="active" :to="{ name: 'site-service-contents' }">
        Описания
      </RouterLink>
      <RouterLink class="nav-link" exact-active-class="active" :to="{ name: 'site-seo-texts' }">SEO</RouterLink>
    </nav>
    <RouterView />
  </div>
</template>
