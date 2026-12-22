/*
 * Drafts of the service texts (SiteServiceContents.vue), without Vue or HTTP so they can be tested alone.
 *
 * A row holds the server version the draft is based on (`item`), the admin's `draft` and `conflicts`:
 * fields changed both here and on the server, which wait for the admin's choice.
 */
export const TEXT_FIELDS = ["summary", "description"];

// What the site shows: the saved text or the default one.
const shownText = (item, field) => item[field] ?? item[`default_${field}`];

export function textsOf(item) {
  return Object.fromEntries(TEXT_FIELDS.map((field) => [field, shownText(item, field)]));
}

// A text as the server would store it (SiteServiceContentUpdateRequest), so that a different kind of
// spacing or an emptied field is not taken for somebody else's edit.
function normalized(field, text, item) {
  let clean = text.replace(/\r\n?/g, "\n");

  if (field === "summary") {
    clean = clean.replace(/[ \t\n]+/g, " ");
  } else {
    clean = clean.replace(/[ \t]+$/gm, "").replace(/\n{3,}/g, "\n\n");
  }

  return clean.trim() || item[`default_${field}`];
}

export function createRow(item) {
  return { item, draft: textsOf(item), conflicts: {}, errors: {}, saving: false };
}

export function isDirty(row) {
  return TEXT_FIELDS.some((field) => row.draft[field] !== shownText(row.item, field));
}

// Fields still waiting for a choice. Typing exactly the server's text settles a conflict too.
export function openConflicts(row) {
  return TEXT_FIELDS.filter((field) => field in row.conflicts && row.draft[field] !== row.conflicts[field]);
}

/*
 * Three-way merge with a newer server version, field by field:
 * unchanged here - the server's text; changed only here - the draft; changed on both sides - a conflict
 * (the draft stays in the field). The next save is based on the new version.
 */
export function reconcile(row, item) {
  for (const field of TEXT_FIELDS) {
    const server = shownText(item, field);
    const base = shownText(row.item, field);
    const mine = normalized(field, row.draft[field], item);

    if (mine === normalized(field, server, item) || mine === normalized(field, base, row.item)) {
      row.draft[field] = server;
      delete row.conflicts[field];
    } else if (server !== base) {
      row.conflicts[field] = server;
    }
    // Otherwise the server's text is the same as before: the draft and an open conflict stay.
  }

  row.item = item;
}

// A reloaded list: known rows keep their drafts; a row missing from it stays only while it has unsaved text.
export function reconcileRows(rows, items) {
  const known = new Map(rows.map((row) => [row.item.id, row]));
  const next = items.map((item) => {
    const row = known.get(item.id);
    if (!row) {
      return createRow(item);
    }

    known.delete(item.id);
    reconcile(row, item);

    return row;
  });

  return [...next, ...[...known.values()].filter(isDirty)];
}

export function resolveConflict(row, field, choice) {
  if (choice === "server") {
    row.draft[field] = row.conflicts[field];
  }
  delete row.conflicts[field];
}

export function resetRow(row) {
  row.draft = textsOf(row.item);
  row.conflicts = {};
  row.errors = {};
}

/*
 * Saves a row through `send(payload)`, which resolves with the saved item. The draft survives every failure.
 * Returns the outcome: skipped, saved, invalid, conflict (choose first), merged (check and save again),
 * unchanged (the site already has this text) or failed (with the response, if there was one).
 */
export async function saveRow(row, send) {
  if (row.saving || !isDirty(row)) {
    return { outcome: "skipped" };
  }
  if (openConflicts(row).length) {
    return { outcome: "conflict" };
  }

  row.saving = true;
  row.errors = {};
  const sent = { ...row.draft };

  try {
    const item = await send({ ...sent, lock_version: row.item.lock_version });

    // The answer is this very save; text typed meanwhile stays as a new edit of it.
    for (const field of TEXT_FIELDS) {
      if (row.draft[field] === sent[field]) {
        row.draft[field] = shownText(item, field);
      }
    }
    row.conflicts = {};
    row.item = item;

    return { outcome: "saved" };
  } catch (exception) {
    const response = exception?.response;

    if (response?.status === 422) {
      row.errors = Object.fromEntries(
        Object.entries(response.data?.errors ?? {}).map(([field, messages]) => [field, messages[0]])
      );

      return { outcome: "invalid" };
    }

    if (response?.status === 409 && response.data?.item) {
      reconcile(row, response.data.item);
      if (openConflicts(row).length) {
        return { outcome: "conflict" };
      }

      return { outcome: isDirty(row) ? "merged" : "unchanged" };
    }

    return { outcome: "failed", response };
  } finally {
    row.saving = false;
  }
}
