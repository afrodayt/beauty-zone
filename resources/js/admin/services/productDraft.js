// Editable product fields and the reconciliation of an edit with a product changed meanwhile.

export const productFields = {
  title: "Название",
  description: "Описание",
  price: "Цена",
  is_published: "Показ на сайте",
};

export function formValues(item) {
  return {
    title: item?.title ?? "",
    description: item?.description ?? "",
    price: item?.price.replace(".", ",") ?? "",
    is_published: item?.is_published ?? false,
  };
}

// "50", "50,00" and "50.0" are the same price; an invalid price is compared as typed.
function priceKey(value) {
  const compact = String(value).replace(/[\s\u00a0\u202f]/g, "");
  const match = /^(\d+)(?:[.,](\d{1,2}))?$/.exec(compact);

  return match ? String(Number(match[1]) * 100 + Number((match[2] ?? "").padEnd(2, "0"))) : `typed:${value}`;
}

export function sameValue(field, a, b) {
  if (field === "price") {
    return priceKey(a) === priceKey(b);
  }
  if (typeof a === "string" && typeof b === "string") {
    // The server trims texts.
    return a.replace(/\r\n?/g, "\n").trim() === b.replace(/\r\n?/g, "\n").trim();
  }

  return a === b;
}

/*
 * base: what the admin started from, current: what is saved now, draft: what is in the form.
 * - values: the form after taking over the fields only someone else changed;
 * - updated: those fields;
 * - conflicts: fields both sides changed differently, to be decided one by one;
 * - saved: the saved product already equals the form (e.g. a repeat after a lost answer).
 */
export function reconcile(base, current, draft) {
  const values = { ...draft };
  const updated = [];
  const conflicts = [];

  Object.keys(productFields).forEach((field) => {
    if (sameValue(field, current[field], base[field]) || sameValue(field, current[field], draft[field])) {
      return;
    }
    if (sameValue(field, draft[field], base[field])) {
      values[field] = current[field];
      updated.push(field);
    } else {
      conflicts.push(field);
    }
  });

  const saved = Object.keys(productFields).every((field) => sameValue(field, current[field], draft[field]));

  return { values, updated, conflicts, saved };
}

/*
 * Moves the form to the product the server returned. The version may only advance together with this comparison:
 * a newer version with an unchecked older draft would overwrite someone else's change on the next save.
 *
 * known: the values the admin knows about. After a refused save, what the form was started from; after a
 * successful one, what was sent: anything else in the answer was changed by someone else.
 */
export function rebase(known, item, draft) {
  const base = formValues(item);
  const result = reconcile(known, base, draft);

  return {
    ...result,
    base,
    lockVersion: item.lock_version,
    conflicts: result.conflicts.map((field) => ({ field, current: base[field] })),
  };
}
