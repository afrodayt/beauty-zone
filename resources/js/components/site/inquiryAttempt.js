const STORAGE_KEY = "bz-inquiry-attempt";
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

// A legacy record was UUID|timestamp. Never expire an unresolved UUID; the timestamp
// was not evidence that the server did not commit. Invalid or unavailable storage
// is not evidence that there is no earlier attempt either.
export function readInquiryAttempt(storage) {
  const value = storage.getItem(STORAGE_KEY);
  if (value === null) {
    return null;
  }
  const [key, time, ...extra] = value.split("|");
  if (!UUID_PATTERN.test(key) || extra.length || (time !== undefined && !/^\d+$/.test(time))) {
    throw new Error("Unrecognised inquiry attempt state");
  }
  return key;
}

// A POST can follow only a successful write + read-back of its opaque key. An older
// open form must not silently replace another unresolved key in the same tab.
export function prepareInquiryAttempt(storage, current, generate) {
  const stored = readInquiryAttempt(storage);
  if (current && stored && current !== stored) {
    throw new Error("Another inquiry attempt exists");
  }
  const key = current || stored || generate();
  if (!UUID_PATTERN.test(key)) {
    throw new Error("Invalid inquiry attempt key");
  }
  storage.setItem(STORAGE_KEY, key);
  if (readInquiryAttempt(storage) !== key) {
    throw new Error("Inquiry attempt storage failed");
  }
  return key;
}

export function clearInquiryAttempt(storage, current) {
  if (readInquiryAttempt(storage) === current) {
    storage.removeItem(STORAGE_KEY);
  }
}
