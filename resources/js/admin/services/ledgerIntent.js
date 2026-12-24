export function uuid() {
  const bytes = window.crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 15) | 64;
  bytes[8] = (bytes[8] & 63) | 128;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
  return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join("-");
}

export function ledgerIntent() {
  return { saving: false, pending: null, unknown: false };
}

/** Retry the exact immutable intent; even edits and repeated clicks cannot create a second entry. */
export async function saveLedgerIntent(state, body, send, makeKey = uuid) {
  if (state.saving) {
    return "busy";
  }
  state.pending ??= { ...body, idempotency_key: makeKey() };
  state.saving = true;
  try {
    await send(state.pending);
    state.pending = null;
    state.unknown = false;
    return "saved";
  } catch (error) {
    const status = error?.response?.status;
    state.unknown ||= !status || status >= 500;
    if (!state.unknown) {
      state.pending = null;
    }
    return state.unknown ? "unknown" : "failed";
  } finally {
    state.saving = false;
  }
}
