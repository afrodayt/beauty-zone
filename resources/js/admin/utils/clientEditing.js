// A response for the wrong client, or an old server without edit protection,
// must never make a form writable.
export function exactClient(response, expectedId) {
  const client = response?.client?.data || response?.client || response?.data || null;
  return Number(client?.id) === Number(expectedId) &&
    typeof client?.revision === "string" &&
    client.revision.length === 64
    ? client
    : null;
}

export function listOf(value) {
  return Array.isArray(value) ? value : value?.data || [];
}

export function duplicatePhoneMessage(matches) {
  if (!matches?.total) {
    return "";
  }
  return `Найдено карточек с таким номером: ${matches.total}${
    matches.archived ? ` (в архиве: ${matches.archived})` : ""
  }. Общий семейный номер допустим. Продолжить без объединения карточек?`;
}

/** Server count is authoritative; another contact can appear between preflight and save. */
export function postSavePhoneWarning(response, previouslyConfirmed) {
  const matches = response?.meta?.phone_matches;
  if (
    !matches?.total ||
    (matches.total <= (previouslyConfirmed?.total || 0) &&
      (matches.archived || 0) <= (previouslyConfirmed?.archived || 0))
  ) {
    return "";
  }
  return `Карточка сохранена. Найдены другие карточки с этим номером: ${matches.total}${
    matches.archived ? ` (в архиве: ${matches.archived})` : ""
  }. Карточки не объединены.`;
}
