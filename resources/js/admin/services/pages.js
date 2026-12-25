// Every page of a list, for a choice where nothing may be missing. The server gives at most 100 rows at a time.
export async function loadAllPages(get, url, params = {}) {
  const rows = new Map();
  let last = 1;
  for (let page = 1; page <= last; page += 1) {
    const response = await get(url, { ...params, page, per_page: 100 });
    // A row added meanwhile shifts the pages, so one may come twice.
    (response.data || []).forEach((row) => rows.set(row.id, row));
    last = response.meta?.last_page || 1;
  }
  return [...rows.values()];
}
