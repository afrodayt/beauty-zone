import { createTextDrafts } from "./textDraft.js";

// Drafts of the service texts (SiteServiceContents.vue). The fields always hold what the site shows:
// the saved text or the default one.

// The same rules as in SiteServiceContentUpdateRequest.
function clean(field, text) {
  const unix = text.replace(/\r\n?/g, "\n");

  return (
    field === "summary" ? unix.replace(/[ \t\n]+/g, " ") : unix.replace(/[ \t]+$/gm, "").replace(/\n{3,}/g, "\n\n")
  ).trim();
}

export const {
  createRow,
  isDirty,
  isUnsettled,
  openConflicts,
  reconcile,
  reconcileRows,
  resolveConflict,
  resetRow,
  saveRow,
} = createTextDrafts({
  fields: ["summary", "description"],
  clean,
  emptyText: (item, field) => item[`default_${field}`],
  unavailableCode: "site_service_contents_unavailable",
});
