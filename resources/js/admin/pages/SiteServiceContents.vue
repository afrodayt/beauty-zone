<template>
  <div class="row g-3">
    <div v-if="problem" class="col-12">
      <div
        class="alert alert-warning mb-0 d-flex flex-wrap align-items-center justify-content-between gap-2"
        role="alert">
        <span>{{ problem }}</span>
        <button v-if="!forbidden" class="btn btn-sm btn-outline-dark" type="button" :disabled="loading" @click="load">
          Проверить снова
        </button>
      </div>
    </div>

    <div v-if="loading && !current" class="col-12 text-center text-secondary">Загрузка…</div>

    <template v-if="current">
      <div class="col-12">
        <div class="alert alert-light border mb-0 small">
          Тексты на словацком для публичного сайта. Краткий текст виден в списке услуг, вверху страницы услуги и в
          описании для поисковиков, полный — в разделе «O ošetrení». Если очистить поле, на сайт вернётся исходный
          текст.
        </div>
      </div>

      <div class="col-12 col-lg-3">
        <label class="form-label small mb-1 d-lg-none" for="service-content-select">Услуга</label>
        <select id="service-content-select" v-model="currentId" class="form-select d-lg-none">
          <option v-for="row in rows" :key="row.item.id" :value="row.item.id">
            {{ row.item.name }}{{ isDirty(row) ? " (не сохранено)" : "" }}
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
            <span v-if="isDirty(row)" class="d-block small">не сохранено</span>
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
              <label class="form-label mb-1" :for="`service-content-${field.key}`">{{ field.label }}</label>
              <textarea
                :id="`service-content-${field.key}`"
                v-model="current.draft[field.key]"
                class="form-control"
                :class="{ 'is-invalid': current.errors[field.key] }"
                lang="sk"
                :rows="field.rows"
                :maxlength="limits[field.key]"
                :disabled="loading"
                :placeholder="current.item[`default_${field.key}`]"
                :aria-invalid="current.errors[field.key] ? 'true' : null"
                :aria-describedby="`service-content-${field.key}-hint`" />
              <div v-if="current.errors[field.key]" class="invalid-feedback">{{ current.errors[field.key] }}</div>
              <div class="d-flex flex-wrap justify-content-between gap-2 small text-secondary mt-1">
                <span :id="`service-content-${field.key}-hint`">
                  {{ current.draft[field.key].length }} / {{ limits[field.key] }}. {{ field.hint }}
                </span>
                <button
                  v-if="current.draft[field.key] !== current.item[`default_${field.key}`]"
                  type="button"
                  class="btn btn-sm btn-link p-0"
                  :disabled="loading"
                  @click="current.draft[field.key] = current.item[`default_${field.key}`]">
                  Вставить исходный текст
                </button>
              </div>
            </div>

            <div class="d-flex flex-wrap gap-2">
              <button class="btn btn-primary" type="submit" :disabled="loading || current.saving || !isDirty(current)">
                <span v-if="current.saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                Сохранить
              </button>
              <button
                v-if="isDirty(current) && !current.saving"
                class="btn btn-outline-secondary"
                type="button"
                @click="reset(current)">
                Отменить
              </button>
            </div>
          </div>
        </form>
      </div>

      <div class="col-12 col-md-6 col-lg-4">
        <section class="card shadow-sm" aria-labelledby="service-content-preview-title">
          <div class="card-header d-flex flex-wrap justify-content-between gap-2">
            <h2 id="service-content-preview-title" class="h6 mb-0">Предпросмотр</h2>
            <span class="small text-secondary">{{ isDirty(current) ? "Ещё не сохранено" : "Как на сайте" }}</span>
          </div>
          <div class="preview" lang="sk">
            <p class="preview__title">{{ current.item.name }}</p>
            <p class="preview__lead">{{ preview.summary }}</p>
            <p class="preview__heading">O ošetrení</p>
            <p v-for="(paragraph, index) in preview.paragraphs" :key="index" class="preview__text">{{ paragraph }}</p>
          </div>
        </section>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue";
import { onBeforeRouteLeave } from "vue-router";
import { textParagraphs } from "../../components/site/textParagraphs.js";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";

const fields = [
  { key: "summary", label: "Краткий текст (SK)", rows: 3, hint: "Одной строкой, без абзацев." },
  { key: "description", label: "Полный текст (SK)", rows: 12, hint: "Пустая строка начинает новый абзац." },
];

const rows = ref([]);
const limits = ref({ summary: 255, description: 5000 });
const currentId = ref("");
const loading = ref(false);
const forbidden = ref(false);
const problem = ref("");

const current = computed(() => rows.value.find((row) => row.item.id === currentId.value) ?? null);

const preview = computed(() => {
  const { draft, item } = current.value;

  return {
    summary: draft.summary.trim() || item.default_summary,
    paragraphs: textParagraphs(draft.description.trim() || item.default_description),
  };
});

// The fields show what the site shows now: the saved text or the default one.
function draftOf(item) {
  return {
    summary: item.summary ?? item.default_summary,
    description: item.description ?? item.default_description,
  };
}

const sameDraft = (a, b) => a.summary === b.summary && a.description === b.description;
const isDirty = (row) => !sameDraft(row.draft, draftOf(row.item));
const hasUnsaved = () => rows.value.some((row) => row.saving || isDirty(row));

function reset(row) {
  row.draft = draftOf(row.item);
  row.errors = {};
}

// 403 and 503 (no table yet) switch the editor off; returns false for any other error.
function markBlocked(exception) {
  const response = exception?.response;

  if (response?.status === 403) {
    forbidden.value = true;
    problem.value = "Нет доступа к описаниям услуг.";
  } else if (response?.status === 503 && response.data?.code === "site_service_contents_unavailable") {
    problem.value = response.data.message;
  } else {
    return false;
  }

  rows.value = [];

  return true;
}

async function load() {
  if (loading.value) {
    return;
  }

  loading.value = true;

  try {
    const payload = await api.get("/site-service-contents", {}, { silent: true });
    limits.value = payload.limits;
    rows.value = payload.services.map((item) => reactive({ item, draft: draftOf(item), errors: {}, saving: false }));
    currentId.value = current.value ? currentId.value : rows.value[0]?.item.id ?? "";
    problem.value = "";
  } catch (exception) {
    if (!markBlocked(exception)) {
      problem.value = "Не удалось загрузить описания.";
    }
  } finally {
    loading.value = false;
  }
}

async function save(row) {
  if (row.saving || !isDirty(row)) {
    return;
  }

  row.saving = true;
  row.errors = {};
  // Edits typed while the request runs are kept, not overwritten by the answer.
  const sent = { ...row.draft };

  try {
    const payload = await api.patch(
      `/site-service-contents/${encodeURIComponent(row.item.id)}`,
      { ...sent, lock_version: row.item.lock_version },
      { silent: true }
    );
    row.item = payload.data;
    if (sameDraft(row.draft, sent)) {
      row.draft = draftOf(row.item);
    }
    pushFlash(`Описание сохранено: ${row.item.name}`);
  } catch (exception) {
    const { status, data } = exception?.response ?? {};

    if (status === 422) {
      row.errors = Object.fromEntries(
        Object.entries(data?.errors ?? {}).map(([field, messages]) => [field, messages[0]])
      );
      pushFlash(row.errors.lock_version ?? "Проверьте тексты.", "danger", 5000);
    } else if (status === 409 && data?.item) {
      // Someone else saved first: this admin's text stays in the fields, the next save is based on the current version.
      row.item = data.item;
      pushFlash(
        "Это описание уже изменили в другом окне. Ваш текст остался в полях: сохраните его ещё раз " +
          "или нажмите «Отменить», чтобы увидеть текст с сайта.",
        "warning",
        12000
      );
    } else if (markBlocked(exception)) {
      pushFlash("Описание не сохранено.", "danger", 8000);
    } else {
      pushFlash("Не удалось сохранить. Попробуйте ещё раз.", "danger", 5000);
    }
  } finally {
    row.saving = false;
  }
}

onBeforeRouteLeave(() => !hasUnsaved() || window.confirm("Есть несохранённые изменения. Уйти и потерять их?"));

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
/* Close to the dark public page, not a copy of it: the exact look is behind "Открыть на сайте". */
.preview {
  padding: 1.25rem;
  border-radius: 0 0 0.375rem 0.375rem;
  background: #1c1a19;
  color: #cfc8c2;
  overflow-wrap: anywhere;
}

.preview__title,
.preview__heading {
  margin-bottom: 0.5rem;
  color: #fff;
  font-family: Georgia, serif;
  font-size: 1.5rem;
  line-height: 1.2;
}

.preview__heading {
  padding-top: 1rem;
  border-top: 1px solid #4a4440;
  font-size: 1.2rem;
}

.preview__text {
  white-space: pre-line;
}

.preview__text:last-child {
  margin-bottom: 0;
}
</style>
