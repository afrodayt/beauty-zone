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
          Тексты на словацком для публичного сайта. Краткий текст виден в списке услуг, вверху страницы услуги и в
          описании для поисковиков (если на вкладке «SEO» не задано другое), полный — в разделе «O ošetrení». Если
          очистить поле, на сайт вернётся исходный текст.
        </div>
      </div>

      <div class="col-12 col-lg-3">
        <label class="form-label small mb-1 d-lg-none" for="service-content-select">Услуга</label>
        <select id="service-content-select" v-model="currentId" class="form-select d-lg-none">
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
              <label class="form-label mb-1" :for="`service-content-${field.key}`">{{ field.label }}</label>
              <textarea
                :id="`service-content-${field.key}`"
                v-model="current.draft[field.key]"
                class="form-control"
                :class="{ 'is-invalid': current.errors[field.key] }"
                lang="sk"
                :rows="field.rows"
                :maxlength="limits[field.key]"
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
                  @click="current.draft[field.key] = current.item[`default_${field.key}`]">
                  Вставить исходный текст
                </button>
              </div>

              <div
                v-if="conflicts.includes(field.key)"
                class="alert alert-warning mt-2 mb-0"
                role="group"
                :aria-labelledby="`service-content-${field.key}-conflict`">
                <p :id="`service-content-${field.key}-conflict`" class="fw-semibold mb-2">
                  Этот текст изменили и вы, и в другом окне. Выберите, какой оставить.
                </p>
                <p class="small mb-1">Сейчас на сайте:</p>
                <p class="conflict-text" lang="sk">{{ current.conflicts[field.key] }}</p>
                <p class="small mb-1">Ваш вариант (его можно править в поле выше):</p>
                <p class="conflict-text" lang="sk">{{ current.draft[field.key] || "Пусто: будет исходный текст" }}</p>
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
        <section class="card shadow-sm" aria-labelledby="service-content-preview-title">
          <div class="card-header d-flex flex-wrap justify-content-between gap-2">
            <h2 id="service-content-preview-title" class="h6 mb-0">Предпросмотр</h2>
            <span class="small text-secondary">{{ stateOf(current) || "как на сайте" }}</span>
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
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from "vue";
import { onBeforeRouteLeave } from "vue-router";
import { textParagraphs } from "../../components/site/textParagraphs.js";
import { api } from "../services/api";
import { pushFlash } from "../services/flash";
import {
  isDirty,
  isUnsettled,
  openConflicts,
  reconcileRows,
  resetRow,
  resolveConflict,
  saveRow,
} from "../services/serviceContentDraft.js";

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
const conflicts = computed(() => (current.value ? openConflicts(current.value) : []));
const saving = computed(() => rows.value.some((row) => row.saving));

const preview = computed(() => {
  const { draft, item } = current.value;

  return {
    summary: draft.summary.trim() || item.default_summary,
    paragraphs: textParagraphs(draft.description.trim() || item.default_description),
  };
});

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
    problem.value = "Нет доступа к описаниям услуг.";
  } else if (response?.status === 503) {
    problem.value =
      response.data?.code === "site_service_contents_unavailable"
        ? response.data.message
        : "Сервер временно недоступен.";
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
    const payload = await api.get("/site-service-contents", {}, { silent: true });
    limits.value = payload.limits;
    rows.value = reconcileRows(rows.value, payload.services);
    currentId.value = current.value ? currentId.value : rows.value[0]?.item.id ?? "";
    problem.value = "";
    forbidden.value = false;
  } catch (exception) {
    showProblem(exception?.response, "Не удалось загрузить описания.");
  } finally {
    loading.value = false;
  }
}

async function save(row) {
  if (loading.value) {
    return;
  }

  const { outcome, response } = await saveRow(row, async (payload) => {
    const url = `/site-service-contents/${encodeURIComponent(row.item.id)}`;

    return (await api.patch(url, payload, { silent: true })).data;
  });

  if (outcome === "saved") {
    problem.value = "";
    forbidden.value = false;
    pushFlash(`Описание сохранено: ${row.item.name}`);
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
        ? "Неизвестно, сохранилось ли описание. Ваш текст остался в полях."
        : "Описание не сохранено. Ваш текст остался в полях.",
      "danger",
      8000
    );
  }
}

// The buttons disappear with the choice, so the focus goes to the field they belong to.
async function choose(field, choice) {
  resolveConflict(current.value, field, choice);
  await nextTick();
  document.getElementById(`service-content-${field}`)?.focus();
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
