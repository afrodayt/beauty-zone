<template>
  <div class="row g-3">
    <div v-if="problem" class="col-12">
      <div
        class="alert alert-warning mb-0 d-flex flex-wrap align-items-center justify-content-between gap-2"
        role="alert">
        <span>{{ problem }}</span>
        <button
          v-if="!forbidden"
          class="btn btn-sm btn-outline-dark"
          type="button"
          :disabled="loading || saving"
          @click="load">
          Проверить снова
        </button>
      </div>
    </div>

    <div v-if="loading && !current" class="col-12 text-center text-secondary">Загрузка…</div>

    <template v-if="current">
      <div class="col-12">
        <div class="alert alert-light border mb-0 small">
          Заголовок и описание страницы на словацком: их показывают вкладка браузера, поисковики и превью ссылок. На
          самой странице они не видны. Пустое поле — используется стандартный текст, он показан серым.
        </div>
        <div class="small mt-2" :class="indexingOpen ? 'text-success' : 'text-secondary'" data-indexing>
          {{ indexingText }}
        </div>
      </div>

      <div class="col-12 col-lg-3">
        <label class="form-label small mb-1 d-lg-none" for="seo-text-select">Страница</label>
        <select id="seo-text-select" v-model="currentId" class="form-select d-lg-none">
          <option v-for="row in rows" :key="row.item.id" :value="row.item.id">
            {{ row.item.name }}{{ stateOf(row) ? ` (${stateOf(row)})` : "" }}
          </option>
        </select>
        <div class="list-group d-none d-lg-flex">
          <button
            v-for="row in rows"
            :key="row.item.id"
            type="button"
            class="list-group-item list-group-item-action"
            :class="{ active: row === current }"
            :aria-current="row === current ? 'true' : null"
            @click="currentId = row.item.id">
            {{ row.item.name }}
            <span v-if="stateOf(row)" class="d-block small">{{ stateOf(row) }}</span>
          </button>
        </div>
      </div>

      <div class="col-12 col-md-6 col-lg-5">
        <form class="card shadow-sm" novalidate @submit.prevent="save(current)">
          <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h2 class="h6 mb-0">{{ current.item.name }}</h2>
            <a class="small" :href="current.item.url" target="_blank" rel="noopener">
              Открыть на сайте
              <i class="bi bi-box-arrow-up-right" aria-hidden="true" />
            </a>
          </div>
          <div class="card-body">
            <div v-for="field in fields" :key="field.key" class="mb-3">
              <label class="form-label mb-1" :for="`seo-text-${field.key}`">{{ field.label }}</label>
              <textarea
                :id="`seo-text-${field.key}`"
                v-model="current.draft[field.key]"
                class="form-control"
                :class="{ 'is-invalid': current.errors[field.key] }"
                lang="sk"
                :rows="field.rows"
                :maxlength="limits[field.key]"
                :placeholder="current.item[`default_${field.key}`]"
                :aria-invalid="current.errors[field.key] ? 'true' : null"
                :aria-describedby="`seo-text-${field.key}-hint`" />
              <div v-if="current.errors[field.key]" class="invalid-feedback">{{ current.errors[field.key] }}</div>
              <div class="d-flex flex-wrap justify-content-between gap-2 small text-secondary mt-1">
                <span :id="`seo-text-${field.key}-hint`">
                  <span :class="{ 'text-danger': current.draft[field.key].length > field.advised }">
                    {{ current.draft[field.key].length }}
                  </span>
                  / {{ limits[field.key] }}. {{ field.hint }}
                </span>
                <button
                  v-if="!current.draft[field.key]"
                  type="button"
                  class="btn btn-sm btn-link p-0"
                  @click="current.draft[field.key] = current.item[`default_${field.key}`]">
                  Вставить стандартный текст
                </button>
              </div>

              <div
                v-if="conflicts.includes(field.key)"
                class="alert alert-warning mt-2 mb-0"
                role="group"
                :aria-labelledby="`seo-text-${field.key}-conflict`">
                <p :id="`seo-text-${field.key}-conflict`" class="fw-semibold mb-2">
                  Этот текст изменили и вы, и в другом окне. Выберите, какой оставить.
                </p>
                <p class="small mb-1">Сейчас на сайте:</p>
                <p class="conflict-text" lang="sk">{{ current.conflicts[field.key] || "Пусто: стандартный текст" }}</p>
                <p class="small mb-1">Ваш вариант (его можно править в поле выше):</p>
                <p class="conflict-text" lang="sk">{{ current.draft[field.key] || "Пусто: стандартный текст" }}</p>
                <div class="d-flex flex-wrap gap-2">
                  <button type="button" class="btn btn-sm btn-outline-dark" @click="choose(field.key, 'mine')">
                    Оставить мой текст
                  </button>
                  <button type="button" class="btn btn-sm btn-outline-dark" @click="choose(field.key, 'server')">
                    Взять текст с сайта
                  </button>
                </div>
              </div>
            </div>

            <div v-if="current.pending.length" class="alert alert-warning" role="status">
              <p class="mb-2">
                Сервер не подтвердил сохранение: отправленный текст мог уже попасть на сайт или ещё сохраняться.
                Проверьте состояние. Если оно всё ещё неизвестно, сохраните текущий текст повторно: более новая версия с
                сайта не будет перезаписана без проверки.
              </p>
              <button class="btn btn-sm btn-outline-dark" type="button" :disabled="loading || saving" @click="load">
                Проверить
              </button>
            </div>

            <div class="d-flex flex-wrap gap-2">
              <button
                class="btn btn-primary"
                type="submit"
                :disabled="loading || current.saving || !isUnsettled(current) || conflicts.length > 0">
                <span v-if="current.saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                {{ current.pending.length ? "Сохранить текущий текст" : "Сохранить" }}
              </button>
              <button
                v-if="isDirty(current) && !current.saving"
                class="btn btn-outline-secondary"
                type="button"
                @click="resetRow(current)">
                Отменить
              </button>
            </div>
            <p v-if="conflicts.length" class="small text-secondary mt-2 mb-0">
              Сохранить можно после выбора текста в каждом отмеченном поле.
            </p>
          </div>
        </form>
      </div>

      <div class="col-12 col-md-6 col-lg-4">
        <section class="card shadow-sm" aria-labelledby="seo-text-preview-title">
          <div class="card-header d-flex flex-wrap justify-content-between gap-2">
            <h2 id="seo-text-preview-title" class="h6 mb-0">Предпросмотр</h2>
            <span class="small text-secondary">{{ stateOf(current) || "как на сайте" }}</span>
          </div>
          <div class="card-body seo-preview" lang="sk">
            <p class="seo-preview__url">{{ (indexing.origin ?? "") + current.item.url }}</p>
            <p class="seo-preview__title">{{ preview.title }}</p>
            <p class="mb-0">{{ preview.description }}</p>
          </div>
          <div class="card-footer small text-secondary">Поисковик может показать другой фрагмент страницы.</div>
        </section>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from "vue";
import { onBeforeRouteLeave } from "vue-router";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import {
  cleanSeoText,
  isDirty,
  isUnsettled,
  openConflicts,
  reconcileRows,
  resetRow,
  resolveConflict,
  saveRow,
} from "../services/seoTextDraft.js";

const fields = [
  { key: "title", label: "Заголовок, title (SK)", rows: 2, advised: 60, hint: "Лучше до 60: длинный обрежут." },
  {
    key: "description",
    label: "Описание, description (SK)",
    rows: 4,
    advised: 160,
    hint: "Лучше до 160, одной строкой.",
  },
];

// Why the site is closed to search engines (App\Services\Site\SiteIndexing).
const blockedTexts = {
  environment: "Сайт закрыт от поисковиков: это не рабочий сервер.",
  disabled: "Сайт закрыт от поисковиков: индексация не включена в настройках сервера.",
  origin: "Сайт закрыт от поисковиков: в настройках сервера не указан правильный домен сайта.",
};

const rows = ref([]);
const limits = ref({ title: 100, description: 300 });
const indexing = ref({ origin: null, blocked_by: "disabled" });
const currentId = ref("");
const loading = ref(false);
const forbidden = ref(false);
const problem = ref("");

const current = computed(() => rows.value.find((row) => row.item.id === currentId.value) ?? null);
const conflicts = computed(() => (current.value ? openConflicts(current.value) : []));
const saving = computed(() => rows.value.some((row) => row.saving));

const preview = computed(() => {
  const { draft, item } = current.value;

  return {
    title: cleanSeoText(draft.title) || item.default_title,
    description: cleanSeoText(draft.description) || item.default_description,
  };
});

const indexingOpen = computed(() => indexing.value.blocked_by === null);
const indexingText = computed(() =>
  indexingOpen.value
    ? `Сайт открыт для поисковиков: ${indexing.value.origin}`
    : `${blockedTexts[indexing.value.blocked_by]} Тексты можно готовить заранее.`
);

const hasUnsaved = () => rows.value.some((row) => row.saving || isUnsettled(row));

function stateOf(row) {
  if (openConflicts(row).length) {
    return "нужно выбрать текст";
  }
  if (row.pending.length) {
    return "сохранение не подтверждено";
  }

  return isDirty(row) ? "не сохранено" : "";
}

// No access or no service right now. The rows stay: drafts are lost only when the admin discards them.
function showProblem(response, fallback) {
  forbidden.value = response?.status === 403;

  if (forbidden.value) {
    problem.value = "Нет доступа к SEO.";
  } else if (response?.status === 503) {
    problem.value =
      response.data?.code === "site_seo_texts_unavailable" ? response.data.message : "Сервер временно недоступен.";
  } else {
    problem.value = fallback;
  }
}

// Also the retry after a failure: drafts are merged with what the server has now, never replaced.
async function load() {
  // An answer older than a save in progress must not become the base of a draft.
  if (loading.value || saving.value) {
    return;
  }

  loading.value = true;

  try {
    const payload = await api.get("/site-seo-texts", {}, { silent: true });
    limits.value = payload.limits;
    indexing.value = payload.indexing;
    rows.value = reconcileRows(rows.value, payload.pages);
    currentId.value = current.value ? currentId.value : rows.value[0]?.item.id ?? "";
    problem.value = "";
    forbidden.value = false;
  } catch (exception) {
    showProblem(exception?.response, "Не удалось загрузить SEO.");
  } finally {
    loading.value = false;
  }
}

async function save(row) {
  if (loading.value) {
    return;
  }

  const { outcome, response } = await saveRow(row, async (payload) => {
    const url = `/site-seo-texts/${encodeURIComponent(row.item.id)}`;

    return (await api.patch(url, payload, { silent: true })).data;
  });

  if (outcome === "saved") {
    problem.value = "";
    forbidden.value = false;
    pushFlash(`SEO сохранено: ${row.item.name}`);
  } else if (outcome === "invalid") {
    pushFlash(row.errors.lock_version ?? "Проверьте тексты.", "danger", 5000);
  } else if (outcome === "conflict") {
    pushFlash(
      `Не сохранено: «${row.item.name}» уже изменили в другом окне. Выберите текст в отмеченных полях.`,
      "warning",
      12000
    );
  } else if (outcome === "merged") {
    pushFlash(
      `Не сохранено: «${row.item.name}» уже изменили в другом окне. Чужая правка добавлена, ваша осталась. ` +
        "Проверьте тексты и сохраните ещё раз.",
      "warning",
      12000
    );
  } else if (outcome === "recovered") {
    pushFlash(
      `«${row.item.name}»: прошлое сохранение всё-таки прошло. Текст в полях от него отличается — ` +
        "проверьте его и сохраните ещё раз.",
      "warning",
      12000
    );
  } else if (outcome === "unchanged") {
    pushFlash(`Такой текст уже сохранён: ${row.item.name}`);
  } else if (outcome === "failed" || outcome === "unknown") {
    if ([403, 503].includes(response?.status)) {
      showProblem(response);
    }
    pushFlash(
      outcome === "unknown"
        ? "Неизвестно, сохранилось ли SEO. Ваш текст остался в полях."
        : "SEO не сохранено. Ваш текст остался в полях.",
      "danger",
      8000
    );
  }
}

// The buttons disappear with the choice, so the focus goes to the field they belong to.
async function choose(field, choice) {
  resolveConflict(current.value, field, choice);
  await nextTick();
  document.getElementById(`seo-text-${field}`)?.focus();
}

onBeforeRouteLeave(
  () => !hasUnsaved() || window.confirm("Есть несохранённые или неподтверждённые изменения. Уйти со страницы?")
);

function warnBeforeUnload(event) {
  if (hasUnsaved()) {
    event.preventDefault();
    event.returnValue = "";
  }
}

onMounted(() => {
  window.addEventListener("beforeunload", warnBeforeUnload);
  load();
});

onBeforeUnmount(() => window.removeEventListener("beforeunload", warnBeforeUnload));
</script>

<style scoped>
.conflict-text {
  max-height: 14rem;
  overflow-y: auto;
  padding: 0.5rem;
  border-radius: 0.25rem;
  background: #fff;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.seo-preview {
  overflow-wrap: anywhere;
}

.seo-preview__url {
  margin-bottom: 0.25rem;
  color: #4d5156;
  font-size: 0.875rem;
}

.seo-preview__title {
  margin-bottom: 0.25rem;
  color: #1a0dab;
  font-size: 1.25rem;
  line-height: 1.3;
}
</style>
