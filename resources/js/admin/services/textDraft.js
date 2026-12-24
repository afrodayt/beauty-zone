/*
 * Drafts of public texts edited in the admin (service descriptions, SEO), without Vue or HTTP so they can be tested alone.
 *
 * A row holds the server version the draft is based on (`item`), the admin's `draft` and `conflicts`:
 * fields changed both here and on the server, which wait for the admin's choice. `pending` lists the texts
 * of saves with an unknown outcome (the answer was lost): any of them may be on the site already, so `item`
 * cannot be trusted until a newer version arrives or a conditional save succeeds.
 *
 * Options:
 * - fields: names of the text fields;
 * - clean(field, text): the text as the server would store it, "" when empty, so that a different kind of
 *   spacing or an emptied field is not taken for somebody else's edit;
 * - emptyText(item, field): what stands in the field while nothing is saved;
 * - unavailableCode: code of the editor's own 503, sent before anything is saved.
 */
export function createTextDrafts({ fields, clean, emptyText, unavailableCode }) {
  const shownText = (item, field) => item[field] ?? emptyText(item, field);

  function textsOf(item) {
    return Object.fromEntries(fields.map((field) => [field, shownText(item, field)]));
  }

  const normalized = (field, text, item) => clean(field, text) || emptyText(item, field);

  function createRow(item) {
    return { item, draft: textsOf(item), conflicts: {}, pending: [], errors: {}, saving: false };
  }

  function isDirty(row) {
    return fields.some((field) => row.draft[field] !== shownText(row.item, field));
  }

  // Not safe to leave: unsaved text, or a save that may or may not have reached the site.
  function isUnsettled(row) {
    return isDirty(row) || row.pending.length > 0;
  }

  // Fields still waiting for a choice. Typing exactly the server's text settles a conflict too.
  function openConflicts(row) {
    return fields.filter((field) => field in row.conflicts && row.draft[field] !== row.conflicts[field]);
  }

  /*
   * Three-way merge with a newer server version, field by field:
   * unchanged here - the server's text; changed only here - the draft; changed on both sides - a conflict
   * (the draft stays in the field). The next save is based on the new version.
   *
   * After a save with an unknown outcome the server's text may be that very save: then it is not somebody
   * else's edit, and a draft that differs from it - also one put back to the old text - is a later edit.
   */
  function reconcile(row, item) {
    for (const field of fields) {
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
      fields.every((field) => normalized(field, texts[field], item) === shownText(item, field))
    );
  }

  // A reloaded list: known rows keep their drafts; a row missing from it stays only while unsettled.
  function reconcileRows(rows, items) {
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

  function resolveConflict(row, field, choice) {
    if (choice === "server") {
      row.draft[field] = row.conflicts[field];
    }
    delete row.conflicts[field];
  }

  // Discards the draft only: a save with an unknown outcome still has to be checked.
  function resetRow(row) {
    row.draft = textsOf(row.item);
    row.conflicts = {};
    row.errors = {};
  }

  // No answer, or a server/proxy error that may have come after the commit. The editor's own 503 comes before it.
  function isUnknownOutcome(response) {
    return !response || (response.status >= 500 && response.data?.code !== unavailableCode);
  }

  /*
   * Saves a row through `send(payload)`, which resolves with the saved item. The draft survives every failure.
   * Returns the outcome: skipped, saved, invalid, conflict (choose first), merged (check and save again),
   * recovered (an earlier save without an answer did succeed; the draft is a newer edit), unchanged (the site
   * already has this text), unknown (may be saved or not) or failed; the last two with the response, if any.
   */
  async function saveRow(row, send) {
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
      for (const field of fields) {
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

  return {
    createRow,
    isDirty,
    isUnsettled,
    openConflicts,
    reconcile,
    reconcileRows,
    resolveConflict,
    resetRow,
    saveRow,
  };
}
