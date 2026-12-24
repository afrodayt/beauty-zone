import { createTextDrafts } from "./textDraft.js";

// Drafts of page titles and descriptions (SiteSeoTexts.vue). A field is empty while the default text is used:
// the default follows the service texts, so it must not be saved as if the admin had typed it.

// The same rules as in SiteSeoTextUpdateRequest: one line without invisible characters.
export function cleanSeoText(text) {
  return text
    .replace(/\p{Cf}+/gu, "")
    .replace(/[\s\p{Z}\p{Cc}]+/gu, " ")
    .trim();
}

export const { createRow, isDirty, isUnsettled, openConflicts, reconcileRows, resolveConflict, resetRow, saveRow } =
  createTextDrafts({
    fields: ["title", "description"],
    clean: (field, text) => cleanSeoText(text),
    emptyText: () => "",
    unavailableCode: "site_seo_texts_unavailable",
  });
