/*
 * Drafts of the service texts (SiteServiceContents.vue), without Vue or HTTP so they can be tested alone.
 *
 * A row holds the server version the draft is based on (`item`), the admin's `draft` and `conflicts`:
 * fields changed both here and on the server, which wait for the admin's choice. `pending` lists the texts
 * of saves with an unknown outcome (the answer was lost): any of them may be on the site already, so `item`
 * cannot be trusted until a newer version arrives or a conditional save succeeds.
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
  return { item, draft: textsOf(item), conflicts: {}, pending: [], errors: {}, saving: false };
}

export function isDirty(row) {
  return TEXT_FIELDS.some((field) => row.draft[field] !== shownText(row.item, field));
}

// Not safe to leave: unsaved text, or a save that may or may not have reached the site.
export function isUnsettled(row) {
  return isDirty(row) || row.pending.length > 0;
}

// Fields still waiting for a choice. Typing exactly the server's text settles a conflict too.
export function openConflicts(row) {
  return TEXT_FIELDS.filter((field) => field in row.conflicts && row.draft[field] !== row.conflicts[field]);
}

/*
 * Three-way merge with a newer server version, field by field:
 * unchanged here - the server's text; changed only here - the draft; changed on both sides - a conflict
 * (the draft stays in the field). The next save is based on the new version.
 *
 * After a save with an unknown outcome the server's text may be that very save: then it is not somebody
 * else's edit, and a draft that differs from it - also one put back to the old text - is a later edit.
 */
export function reconcile(row, item) {
  for (const field of TEXT_FIELDS) {
    const server = shownText(item, field);
    const base = shownText(row.item, field);
    const mine = normalized(field, row.draft[field], item);
    const same = (text) => normalized(field, text, item) === normalized(field, server, item);
    const sent = row.pending.map((texts) => texts[field]);
    const untouched =
      mine === normalized(field, base, row.item) && sent.every((text) => normalized(field, text, item) === mine);

    if (same(row.draft[field]) || untouched) {
      row.draft[field] = server;
      delete row.conflicts[field];
    } else if (server !== base && !sent.some(same)) {
      row.conflicts[field] = server;
    }
    // Otherwise the server's text is the same as before or sent from here: the draft and an open conflict stay.
  }

  // A GET at the same version cannot prove that a timed-out request will not commit later.
  // Only advancement of the version rules out every earlier conditional write.
  if (item.lock_version > row.item.lock_version) {
    row.pending = [];
  }
  row.item = item;
}

// Whether this server version is exactly one of the saves with an unknown outcome.
function isPendingSave(row, item) {
  return row.pending.some((texts) =>
    TEXT_FIELDS.every((field) => normalized(field, texts[field], item) === shownText(item, field))
  );
}

// A reloaded list: known rows keep their drafts; a row missing from it stays only while unsettled.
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

  return [...next, ...[...known.values()].filter(isUnsettled)];
}

export function resolveConflict(row, field, choice) {
  if (choice === "server") {
    row.draft[field] = row.conflicts[field];
  }
  delete row.conflicts[field];
}

// Discards the draft only: a save with an unknown outcome still has to be checked.
export function resetRow(row) {
  row.draft = textsOf(row.item);
  row.conflicts = {};
  row.errors = {};
}

// No answer, or a server/proxy error that may have come after the commit. The editor's own 503 comes before it.
function isUnknownOutcome(response) {
  return !response || (response.status >= 500 && response.data?.code !== "site_service_contents_unavailable");
}

/*
 * Saves a row through `send(payload)`, which resolves with the saved item. The draft survives every failure.
 * Returns the outcome: skipped, saved, invalid, conflict (choose first), merged (check and save again),
 * recovered (an earlier save without an answer did succeed; the draft is a newer edit), unchanged (the site
 * already has this text), unknown (may be saved or not) or failed; the last two with the response, if any.
 */
export async function saveRow(row, send) {
  if (row.saving || !isUnsettled(row)) {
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
    // This save matched the old version, so no earlier one had succeeded, and none can any more.
    row.pending = [];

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
      const recovered = isPendingSave(row, response.data.item);
      reconcile(row, response.data.item);
      if (openConflicts(row).length) {
        return { outcome: "conflict" };
      }
      if (!isDirty(row)) {
        return { outcome: "unchanged" };
      }

      return { outcome: recovered ? "recovered" : "merged" };
    }

    if (isUnknownOutcome(response)) {
      row.pending.push(sent);

      return { outcome: "unknown", response };
    }

    return { outcome: "failed", response };
  } finally {
    row.saving = false;
  }
}
